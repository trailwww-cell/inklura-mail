<?php
/**
 * Mail log: a capped ring buffer of recent sends, stored per-blog in an option.
 *
 * Each entry: { time:int, to:string, subject:string, via:'bext'|'wp',
 * ok:bool, note:string }. Capped at ~50 newest-first so the option stays small.
 *
 * @package Inklura\Mail
 */

namespace Inklura\Mail;

defined( 'ABSPATH' ) || exit;

class Log {

	const MAX_ENTRIES = 50;

	/** @var Plugin */
	private $plugin;

	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/** No hooks of its own; it's a service used by the Mailer + admin pages. */
	public function register(): void {}

	/**
	 * Record one send. Newest entries are prepended; the list is capped.
	 *
	 * @param array{to:string,subject:string,via:string,ok:bool,note:string} $entry
	 */
	public function record( array $entry ): void {
		$cap = (int) apply_filters( 'inklura/inklura-mail/log_max_entries', self::MAX_ENTRIES );
		$cap = $cap > 0 ? $cap : self::MAX_ENTRIES;

		$row = array(
			'time'    => time(),
			'to'      => $this->truncate( sanitize_text_field( (string) ( isset( $entry['to'] ) ? $entry['to'] : '' ) ), 200 ),
			'subject' => $this->truncate( sanitize_text_field( (string) ( isset( $entry['subject'] ) ? $entry['subject'] : '' ) ), 200 ),
			'via'     => ( isset( $entry['via'] ) && 'bext' === $entry['via'] ) ? 'bext' : 'wp',
			'ok'      => ! empty( $entry['ok'] ),
			'note'    => $this->truncate( sanitize_text_field( (string) ( isset( $entry['note'] ) ? $entry['note'] : '' ) ), 200 ),
		);

		$entries = $this->entries();
		array_unshift( $entries, $row );
		if ( count( $entries ) > $cap ) {
			$entries = array_slice( $entries, 0, $cap );
		}
		update_option( Plugin::LOG_OPTION, $entries, false );
	}

	/**
	 * All recorded entries, newest first.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function entries(): array {
		$opt = get_option( Plugin::LOG_OPTION, array() );
		return is_array( $opt ) ? array_values( $opt ) : array();
	}

	/** Remove all log entries. */
	public function clear(): void {
		delete_option( Plugin::LOG_OPTION );
	}

	/**
	 * Truncate a string to a maximum length (multibyte-safe when possible).
	 *
	 * @param string $s
	 * @param int    $len
	 * @return string
	 */
	private function truncate( string $s, int $len ): string {
		if ( function_exists( 'mb_strlen' ) ) {
			if ( mb_strlen( $s ) <= $len ) {
				return $s;
			}
			return mb_substr( $s, 0, $len - 1 ) . "\xE2\x80\xA6";
		}
		if ( strlen( $s ) <= $len ) {
			return $s;
		}
		return substr( $s, 0, $len - 1 ) . '...';
	}
}
