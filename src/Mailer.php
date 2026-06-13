<?php
/**
 * The email bridge: route wp_mail through bext's managed email send.
 *
 * Hooks `pre_wp_mail` (WP 5.7+): on a successful bext send we short-circuit
 * (return true); otherwise we return $short (null) so WordPress's native
 * wp_mail runs as a fallback. Every path fails OPEN — if bext can't take the
 * work, nothing is lost.
 *
 * Adapted from bext-wp's SDK bridge (send_mail / parse_headers /
 * build_attachments).
 *
 * @package Inklura\Mail
 */

namespace Inklura\Mail;

defined( 'ABSPATH' ) || exit;

class Mailer {

	/** @var Plugin */
	private $plugin;

	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	public function register(): void {
		// From name / email overrides are independent of routing — they apply to
		// native wp_mail too, so register them whenever configured.
		add_filter( 'wp_mail_from', array( $this, 'filter_from' ), 99 );
		add_filter( 'wp_mail_from_name', array( $this, 'filter_from_name' ), 99 );

		if ( ! $this->plugin->routing_enabled() ) {
			return;
		}
		// pre_wp_mail (WP 5.7+): return non-null to short-circuit wp_mail.
		add_filter( 'pre_wp_mail', array( $this, 'send_mail' ), 10, 2 );
	}

	/**
	 * Override the From email address (wp_mail_from filter).
	 *
	 * @param string $from Current From email.
	 * @return string
	 */
	public function filter_from( $from ) {
		$override = trim( (string) $this->plugin->resolved( 'from_email', '' ) );
		if ( '' !== $override && is_email( $override ) ) {
			return $override;
		}
		return $from;
	}

	/**
	 * Override the From name (wp_mail_from_name filter).
	 *
	 * @param string $name Current From name.
	 * @return string
	 */
	public function filter_from_name( $name ) {
		$override = trim( (string) $this->plugin->resolved( 'from_name', '' ) );
		if ( '' !== $override ) {
			return $override;
		}
		return $name;
	}

	/**
	 * Build the email/send payload from wp_mail $atts. Exposed (public) so it can
	 * be unit-tested directly. Returns null when there are no recipients.
	 *
	 * @param array $atts to, subject, message, headers, attachments.
	 * @return array<string,mixed>|null
	 */
	public function build_payload( array $atts ) {
		$to = isset( $atts['to'] ) ? $atts['to'] : array();
		if ( is_string( $to ) ) {
			$to = array_map( 'trim', explode( ',', $to ) );
		}
		$to = array_values( array_filter( (array) $to ) );
		if ( empty( $to ) ) {
			return null;
		}

		$headers = $this->parse_headers( isset( $atts['headers'] ) ? $atts['headers'] : array() );
		$message = (string) ( isset( $atts['message'] ) ? $atts['message'] : '' );
		$is_html = isset( $headers['content-type'] ) && false !== stripos( $headers['content-type'], 'text/html' );

		$payload = array(
			'to'      => $to,
			'subject' => (string) ( isset( $atts['subject'] ) ? $atts['subject'] : '' ),
		);
		if ( $is_html ) {
			$payload['html'] = $message;
		} else {
			$payload['text'] = $message;
		}
		if ( ! empty( $headers['reply-to'] ) ) {
			$payload['reply_to'] = $headers['reply-to'];
		}

		// From: header on the message wins; otherwise apply the configured override.
		if ( ! empty( $headers['from'] ) ) {
			$payload['from'] = $headers['from'];
		} else {
			$from = $this->configured_from();
			if ( '' !== $from ) {
				$payload['from'] = $from;
			}
		}

		if ( ! empty( $headers['cc'] ) ) {
			$payload['cc'] = array_values( array_filter( array_map( 'trim', explode( ',', $headers['cc'] ) ) ) );
		}
		if ( ! empty( $headers['bcc'] ) ) {
			$payload['bcc'] = array_values( array_filter( array_map( 'trim', explode( ',', $headers['bcc'] ) ) ) );
		}

		return $payload;
	}

	/**
	 * pre_wp_mail handler. Returns true on a successful bext send, or $short
	 * (null) to let WordPress's own wp_mail run as a fallback.
	 *
	 * @param null|bool $short Short-circuit value (null by default).
	 * @param array     $atts  to, subject, message, headers, attachments.
	 * @return null|bool
	 */
	public function send_mail( $short, $atts ) {
		$atts = is_array( $atts ) ? $atts : array();
		try {
			$payload = $this->build_payload( $atts );
			if ( null === $payload ) {
				return $short;
			}

			// Bound attachment size: base64 inflates by ~33% and is held in memory.
			// If the total is large, fall back to native wp_mail (which streams from
			// disk) rather than risk an uncatchable OOM on this request.
			$atts_in   = isset( $atts['attachments'] ) ? $atts['attachments'] : array();
			$max_bytes = (int) apply_filters( 'inklura/inklura-mail/max_attachment_bytes', 15 * 1024 * 1024 );
			if ( $this->attachments_total_bytes( $atts_in ) > $max_bytes ) {
				/** Fires when bext send is skipped and WP falls back. */
				do_action( 'inklura/inklura-mail/fallback', 'attachments-too-large', $atts );
				$this->log( $payload, 'wp', false, 'attachments-too-large' );
				return $short;
			}
			$attachments = $this->build_attachments( $atts_in );
			if ( ! empty( $attachments ) ) {
				$payload['attachments'] = $attachments;
			}

			$res = $this->sdk_request( '/__bext/sdk/email/send', $payload );
			if ( is_array( $res ) && 200 === $res['code'] ) {
				$decoded = json_decode( $res['body'], true );
				if ( is_array( $decoded ) && ! empty( $decoded['ok'] ) ) {
					$this->log( $payload, 'bext', true, '' );
					return true; // Delivered by bext.
				}
			}
			// bext couldn't take it (no SMTP config, error, unreachable). Surface
			// the reason and fall back so nothing is silently dropped.
			$reason = $this->describe_failure( $res );
			do_action( 'inklura/inklura-mail/fallback', $res, $payload );
			$this->log( $payload, 'wp', false, $reason );
		} catch ( \Throwable $e ) {
			do_action( 'inklura/inklura-mail/fallback', $e, $atts );
			$this->log_raw( $atts, 'wp', false, 'exception: ' . $e->getMessage() );
		}
		return $short; // null → WordPress sends it the normal way.
	}

	// ---------------------------------------------------------------------
	// Transport
	// ---------------------------------------------------------------------

	/**
	 * POST a JSON payload to a bext SDK endpoint over loopback with the
	 * X-Bext-App-Id header. Returns ['code'=>int,'body'=>string] or a WP_Error.
	 *
	 * @param string $path    e.g. '/__bext/sdk/email/send'.
	 * @param array  $payload JSON-encodable body.
	 * @return array|\WP_Error
	 */
	private function sdk_request( string $path, array $payload ) {
		$headers = array(
			'Content-Type'  => 'application/json',
			'X-Bext-App-Id' => $this->plugin->app_id(),
			'Host'          => $this->plugin->canonical_host(),
		);

		/**
		 * Filter the request timeout (seconds) for the bext email send call.
		 *
		 * @param int $timeout Seconds.
		 */
		$timeout = (int) apply_filters( 'inklura/inklura-mail/request_timeout', 8 );

		$res = wp_remote_post(
			$this->plugin->endpoint_base() . $path,
			array(
				'method'      => 'POST',
				'timeout'     => max( 1, $timeout ),
				'blocking'    => true,
				'redirection' => 0,
				'headers'     => $headers,
				'body'        => wp_json_encode( $payload ),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return array(
			'code' => (int) wp_remote_retrieve_response_code( $res ),
			'body' => (string) wp_remote_retrieve_body( $res ),
		);
	}

	/**
	 * Human-readable failure reason from an sdk_request result.
	 *
	 * @param array|\WP_Error|mixed $res
	 * @return string
	 */
	private function describe_failure( $res ): string {
		if ( is_wp_error( $res ) ) {
			return 'transport: ' . $res->get_error_message();
		}
		if ( is_array( $res ) ) {
			$code    = isset( $res['code'] ) ? (int) $res['code'] : 0;
			$decoded = isset( $res['body'] ) ? json_decode( (string) $res['body'], true ) : null;
			if ( is_array( $decoded ) && ! empty( $decoded['error'] ) ) {
				return 'http ' . $code . ': ' . sanitize_text_field( (string) $decoded['error'] );
			}
			return 'http ' . $code;
		}
		return 'unknown';
	}

	// ---------------------------------------------------------------------
	// From / headers / attachments helpers
	// ---------------------------------------------------------------------

	/** The configured From header value ("Name <email>" / "email" / ""). */
	private function configured_from(): string {
		$email = trim( (string) $this->plugin->resolved( 'from_email', '' ) );
		$name  = trim( (string) $this->plugin->resolved( 'from_name', '' ) );
		if ( '' === $email || ! is_email( $email ) ) {
			return '';
		}
		if ( '' !== $name ) {
			return sprintf( '%s <%s>', $name, $email );
		}
		return $email;
	}

	/**
	 * Normalize wp_mail headers (string or array) into a lowercase-keyed map.
	 *
	 * @param string|string[] $headers Raw headers.
	 * @return array<string,string>
	 */
	private function parse_headers( $headers ): array {
		$out = array();
		if ( empty( $headers ) ) {
			return $out;
		}
		if ( is_string( $headers ) ) {
			$headers = preg_split( "/\r\n|\n|\r/", $headers );
		}
		foreach ( (array) $headers as $line ) {
			$line = (string) $line;
			if ( false === strpos( $line, ':' ) ) {
				continue;
			}
			list( $name, $value ) = explode( ':', $line, 2 );
			$out[ strtolower( trim( $name ) ) ] = trim( $value );
		}
		return $out;
	}

	/**
	 * Total on-disk size of the given attachment paths (readable ones only).
	 *
	 * @param string|string[] $attachments File paths.
	 */
	private function attachments_total_bytes( $attachments ): int {
		$total = 0;
		foreach ( (array) $attachments as $path ) {
			$path = (string) $path;
			if ( '' !== $path && @is_readable( $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$size   = @filesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$total += is_int( $size ) ? $size : 0;
			}
		}
		return $total;
	}

	/**
	 * Read attachment files and base64-encode them for the email/send API.
	 *
	 * @param string|string[] $attachments File paths.
	 * @return array<int,array{filename:string,content_type:string,content_base64:string}>
	 */
	private function build_attachments( $attachments ): array {
		$out = array();
		foreach ( (array) $attachments as $path ) {
			$path = (string) $path;
			if ( '' === $path || ! @is_readable( $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				continue;
			}
			$data = @file_get_contents( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( false === $data ) {
				continue;
			}
			$out[] = array(
				'filename'       => basename( $path ),
				'content_type'   => $this->guess_mime( $path ),
				'content_base64' => base64_encode( $data ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			);
		}
		return $out;
	}

	/**
	 * Best-effort MIME type for an attachment path.
	 *
	 * @param string $path
	 * @return string
	 */
	private function guess_mime( string $path ): string {
		if ( function_exists( 'mime_content_type' ) ) {
			$mime = @mime_content_type( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( is_string( $mime ) && '' !== $mime ) {
				return $mime;
			}
		}
		if ( function_exists( 'wp_check_filetype' ) ) {
			$ft = wp_check_filetype( $path );
			if ( ! empty( $ft['type'] ) ) {
				return (string) $ft['type'];
			}
		}
		return 'application/octet-stream';
	}

	// ---------------------------------------------------------------------
	// Logging
	// ---------------------------------------------------------------------

	/**
	 * Record a send into the mail log (if logging + a Log module are available).
	 *
	 * @param array  $payload The email/send payload (has to/subject).
	 * @param string $via     'bext' | 'wp'.
	 * @param bool   $ok      Whether the send succeeded.
	 * @param string $note    Optional failure reason / note.
	 */
	private function log( array $payload, string $via, bool $ok, string $note ): void {
		$log = $this->log_module();
		if ( null === $log || ! $this->plugin->logging_enabled() ) {
			return;
		}
		$to = isset( $payload['to'] ) ? (array) $payload['to'] : array();
		$log->record(
			array(
				'to'      => implode( ', ', array_map( 'strval', $to ) ),
				'subject' => (string) ( isset( $payload['subject'] ) ? $payload['subject'] : '' ),
				'via'     => $via,
				'ok'      => $ok,
				'note'    => $note,
			)
		);
	}

	/**
	 * Log directly from raw $atts (used in the exception path where building the
	 * payload may have failed).
	 *
	 * @param array  $atts
	 * @param string $via
	 * @param bool   $ok
	 * @param string $note
	 */
	private function log_raw( array $atts, string $via, bool $ok, string $note ): void {
		$log = $this->log_module();
		if ( null === $log || ! $this->plugin->logging_enabled() ) {
			return;
		}
		$to = isset( $atts['to'] ) ? $atts['to'] : array();
		if ( is_array( $to ) ) {
			$to = implode( ', ', array_map( 'strval', $to ) );
		}
		$log->record(
			array(
				'to'      => (string) $to,
				'subject' => (string) ( isset( $atts['subject'] ) ? $atts['subject'] : '' ),
				'via'     => $via,
				'ok'      => $ok,
				'note'    => $note,
			)
		);
	}

	/** @return Log|null */
	private function log_module() {
		$mod = $this->plugin->module( 'log' );
		return ( $mod instanceof Log ) ? $mod : null;
	}
}
