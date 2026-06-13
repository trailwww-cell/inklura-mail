<?php
/**
 * Retry on transient failure.
 *
 * When a bext send fails transiently (timeout, 5xx, 429, unreachable) the Mailer
 * still falls open to native wp_mail immediately, but it also hands the original
 * payload here so we can re-attempt the bext path shortly after — useful when
 * bext was momentarily busy / restarting, so subsequent mail keeps flowing
 * through it instead of permanently falling back.
 *
 * Two scheduling backends, in order of preference:
 *
 *   1. bext queue — if reachable, we push onto a per-app queue with a delay; the
 *      bext dispatcher re-delivers it to our REST callback. This is the most
 *      robust (survives PHP/process churn) and uses bext's own retry/backoff.
 *   2. wp-cron single event — always available; WordPress fires our hook after
 *      the delay on the next request. The standard fallback.
 *
 * A max-attempts cap (default 3 total tries) stops a permanently-broken endpoint
 * from looping forever. Backoff grows with the attempt number. Every path fails
 * open: a retry that can't be scheduled is simply dropped (the message was
 * already delivered via wp_mail).
 *
 * @package Inklura\Mail
 */

namespace Inklura\Mail;

defined( 'ABSPATH' ) || exit;

class Retry {

	/** wp-cron hook fired to run a queued retry. */
	const CRON_HOOK = 'inklura_mail_retry';

	/** Default cap on TOTAL attempts (initial + retries). */
	const DEFAULT_MAX_ATTEMPTS = 3;

	/** Hard ceiling so a filter can't create a runaway. */
	const ATTEMPTS_CEILING = 10;

	/** bext queue name (per-app scoped on the bext side). */
	const QUEUE_NAME = 'inklura-mail-retry';

	/** @var Plugin */
	private $plugin;

	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	public function register(): void {
		add_action( self::CRON_HOOK, array( $this, 'run_cron_retry' ), 10, 1 );
		// REST callback the bext queue dispatcher POSTs retries back to.
		add_action( 'rest_api_init', array( $this, 'register_rest' ) );
	}

	/** Register the REST route that the bext queue dispatcher calls back. */
	public function register_rest(): void {
		if ( ! function_exists( 'register_rest_route' ) ) {
			return;
		}
		register_rest_route(
			'inklura-mail/v1',
			'/retry',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'rest_retry' ),
				// The bext dispatcher calls over loopback with a shared secret; this
				// endpoint never accepts public input. Auth is the secret check below.
				'permission_callback' => array( $this, 'rest_permission' ),
			)
		);
	}

	/**
	 * Permission gate for the queue callback: require the shared secret header
	 * (also accepted as a query arg, since some dispatchers can't set headers).
	 * The secret is derived from wp_salt so it's stable per-site without storage.
	 *
	 * @param \WP_REST_Request|mixed $request
	 * @return bool
	 */
	public function rest_permission( $request ): bool {
		$provided = '';
		if ( is_object( $request ) && method_exists( $request, 'get_header' ) ) {
			$provided = (string) $request->get_header( 'x-inklura-retry-secret' );
			if ( '' === $provided && method_exists( $request, 'get_param' ) ) {
				$provided = (string) $request->get_param( 'secret' );
			}
		}
		$expected = $this->callback_secret();
		return '' !== $expected && '' !== $provided && hash_equals( $expected, $provided );
	}

	/**
	 * REST callback: the bext dispatcher delivers {id, queue, payload, attempts}.
	 * Our payload is {email, attempt, app_id}. Run the attempt; ack with 200.
	 *
	 * @param \WP_REST_Request|mixed $request
	 * @return \WP_REST_Response|array
	 */
	public function rest_retry( $request ) {
		$body = is_object( $request ) && method_exists( $request, 'get_json_params' ) ? $request->get_json_params() : array();
		$body = is_array( $body ) ? $body : array();

		// bext wraps our message under "payload"; tolerate a flat shape too.
		$inner = isset( $body['payload'] ) && is_array( $body['payload'] ) ? $body['payload'] : $body;
		$email = isset( $inner['email'] ) && is_array( $inner['email'] ) ? $inner['email'] : array();
		$attempt = isset( $inner['attempt'] ) ? (int) $inner['attempt'] : 2;

		if ( ! empty( $email ) ) {
			$this->run_attempt( $email, $attempt );
		}
		// Always 200 so the dispatcher acks (we manage our own retry/backoff).
		if ( class_exists( '\WP_REST_Response' ) ) {
			return new \WP_REST_Response( array( 'ok' => true ), 200 );
		}
		return array( 'ok' => true );
	}

	/**
	 * Stable per-site secret for the queue callback (no storage needed). Derived
	 * from wp_salt so it can't be guessed and rotates with the site's salts.
	 *
	 * @return string
	 */
	public function callback_secret(): string {
		if ( ! function_exists( 'wp_hash' ) ) {
			return '';
		}
		return wp_hash( 'inklura-mail-retry-callback|' . $this->plugin->app_id() );
	}

	/** Public URL the bext dispatcher should POST retries to. */
	private function callback_url(): string {
		if ( ! function_exists( 'rest_url' ) ) {
			return '';
		}
		return add_query_arg( 'secret', rawurlencode( $this->callback_secret() ), rest_url( 'inklura-mail/v1/retry' ) );
	}

	/** The effective max-attempts cap (setting/filter), clamped. */
	public function max_attempts(): int {
		$cap = (int) $this->plugin->resolved( 'max_attempts', self::DEFAULT_MAX_ATTEMPTS );
		if ( $cap < 1 ) {
			$cap = self::DEFAULT_MAX_ATTEMPTS;
		}
		$cap = (int) apply_filters( 'inklura/inklura-mail/max_attempts', $cap );
		if ( $cap < 1 ) {
			$cap = 1;
		}
		if ( $cap > self::ATTEMPTS_CEILING ) {
			$cap = self::ATTEMPTS_CEILING;
		}
		return $cap;
	}

	/**
	 * Whether another attempt is allowed given the attempt that just FAILED.
	 * Pure; unit-tested. $failed_attempt is 1-based: 1 = the initial send failed,
	 * so a 2nd attempt is allowed iff max_attempts >= 2.
	 *
	 * @param int $failed_attempt The attempt number that just failed (1-based).
	 * @param int $max            Max total attempts.
	 * @return bool
	 */
	public function should_retry( int $failed_attempt, int $max ): bool {
		if ( $failed_attempt < 1 ) {
			$failed_attempt = 1;
		}
		return $failed_attempt < $max;
	}

	/**
	 * Backoff (seconds) before the next attempt. Pure; unit-tested. Grows with
	 * the just-failed attempt number: 60s, 300s, 900s, ... capped.
	 *
	 * @param int $failed_attempt The attempt number that just failed (1-based).
	 * @return int
	 */
	public function backoff_seconds( int $failed_attempt ): int {
		if ( $failed_attempt < 1 ) {
			$failed_attempt = 1;
		}
		$schedule = array( 1 => 60, 2 => 300, 3 => 900, 4 => 1800 );
		$delay    = isset( $schedule[ $failed_attempt ] ) ? $schedule[ $failed_attempt ] : 3600;

		/**
		 * Filter the retry backoff (seconds).
		 *
		 * @param int $delay          Computed delay.
		 * @param int $failed_attempt The attempt number that just failed.
		 */
		$delay = (int) apply_filters( 'inklura/inklura-mail/retry_backoff', $delay, $failed_attempt );
		return max( 1, $delay );
	}

	/**
	 * Schedule a retry for a payload whose attempt #$failed_attempt just failed.
	 * Returns true when a retry was scheduled (queue or cron), false otherwise
	 * (cap reached or nothing available).
	 *
	 * @param array<string,mixed> $payload        The email/send payload.
	 * @param int                 $failed_attempt The attempt number that failed (1-based).
	 * @param string              $reason         Failure reason (for logging).
	 * @return bool
	 */
	public function schedule( array $payload, int $failed_attempt, string $reason ): bool {
		$max = $this->max_attempts();
		if ( ! $this->should_retry( $failed_attempt, $max ) ) {
			return false;
		}
		$delay        = $this->backoff_seconds( $failed_attempt );
		$next_attempt = $failed_attempt + 1;

		// Prefer the bext queue when reachable (most robust); else wp-cron.
		if ( $this->push_to_queue( $payload, $next_attempt, $delay ) ) {
			return true;
		}
		return $this->schedule_cron( $payload, $next_attempt, $delay );
	}

	// ---------------------------------------------------------------------
	// wp-cron backend
	// ---------------------------------------------------------------------

	/**
	 * Schedule a wp-cron single event carrying the payload + attempt number.
	 *
	 * @param array<string,mixed> $payload
	 * @param int                 $attempt The attempt this event represents (1-based).
	 * @param int                 $delay   Seconds from now.
	 * @return bool
	 */
	private function schedule_cron( array $payload, int $attempt, int $delay ): bool {
		if ( ! function_exists( 'wp_schedule_single_event' ) ) {
			return false;
		}
		$args = array(
			array(
				'payload' => $payload,
				'attempt' => $attempt,
			),
		);
		$ok = wp_schedule_single_event( time() + $delay, self::CRON_HOOK, $args );
		// WP 5.1+ returns false/WP_Error on failure (e.g. duplicate within 10 min).
		return ( true === $ok ) || ( null === $ok );
	}

	/**
	 * wp-cron callback: re-attempt the bext send. On a transient failure, reschedule
	 * (up to the cap). On success or permanent failure, stop. The message was
	 * already delivered via wp_mail on the original request, so a hard stop here
	 * just means "bext still can't take it" — nothing is lost.
	 *
	 * @param array{payload:array,attempt:int} $job
	 */
	public function run_cron_retry( $job ): void {
		if ( ! is_array( $job ) || empty( $job['payload'] ) || ! is_array( $job['payload'] ) ) {
			return;
		}
		$payload = $job['payload'];
		$attempt = isset( $job['attempt'] ) ? (int) $job['attempt'] : 2;
		$this->run_attempt( $payload, $attempt );
	}

	// ---------------------------------------------------------------------
	// bext-queue backend
	// ---------------------------------------------------------------------

	/**
	 * Push the retry onto the bext queue with a delay. Returns true only when the
	 * queue accepted it. Fails open (returns false) on any error so the caller
	 * falls back to wp-cron.
	 *
	 * @param array<string,mixed> $payload
	 * @param int                 $attempt
	 * @param int                 $delay
	 * @return bool
	 */
	private function push_to_queue( array $payload, int $attempt, int $delay ): bool {
		/**
		 * Filter whether to use the bext queue for retries (vs. wp-cron only).
		 *
		 * @param bool $use Default true.
		 */
		if ( ! apply_filters( 'inklura/inklura-mail/use_bext_queue', true ) ) {
			return false;
		}
		$mailer = $this->plugin->module( 'mailer' );
		if ( ! ( $mailer instanceof Mailer ) ) {
			return false;
		}
		$callback = $this->callback_url();
		if ( '' === $callback ) {
			return false; // No REST URL → dispatcher has nowhere to call back.
		}
		try {
			// Ensure the dispatcher knows where to deliver this queue's messages.
			// Idempotent on the bext side (INSERT OR REPLACE), once per request.
			if ( ! $this->register_worker( $mailer, $callback ) ) {
				return false;
			}
			$body = array(
				'queue'   => self::QUEUE_NAME,
				'payload' => array(
					'email'   => $payload,
					'attempt' => $attempt,
					'app_id'  => $this->plugin->app_id(),
				),
				'delay'   => $delay,
			);
			$res = $mailer->sdk_request( '/__bext/sdk/queue/push', $body );
			if ( is_array( $res ) && isset( $res['code'] ) && (int) $res['code'] >= 200 && (int) $res['code'] < 300 ) {
				return true;
			}
		} catch ( \Throwable $e ) {
			return false; // Fall open to wp-cron.
		}
		return false;
	}

	/**
	 * Register (or refresh) the bext queue worker for our retry queue, pointing it
	 * at the REST callback. Done at most once per request (in-process guard) since
	 * the bext side is idempotent. Returns true on a 2xx.
	 *
	 * @param Mailer $mailer
	 * @param string $callback_url
	 * @return bool
	 */
	private function register_worker( Mailer $mailer, string $callback_url ): bool {
		static $registered = false;
		if ( $registered ) {
			return true;
		}
		$res = $mailer->sdk_request(
			'/__bext/sdk/queue/worker/register',
			array(
				'queue'        => self::QUEUE_NAME,
				'handler_url'  => $callback_url,
				'max_attempts' => 1, // We own retry/backoff; the dispatcher shouldn't.
			)
		);
		$ok = is_array( $res ) && isset( $res['code'] ) && (int) $res['code'] >= 200 && (int) $res['code'] < 300;
		if ( $ok ) {
			$registered = true;
		}
		return $ok;
	}

	// ---------------------------------------------------------------------
	// Shared attempt runner
	// ---------------------------------------------------------------------

	/**
	 * Execute one retry attempt and, on a transient failure, reschedule within the
	 * cap. Records the outcome in the log.
	 *
	 * @param array<string,mixed> $payload
	 * @param int                 $attempt This attempt number (1-based).
	 */
	public function run_attempt( array $payload, int $attempt ): void {
		$mailer = $this->plugin->module( 'mailer' );
		if ( ! ( $mailer instanceof Mailer ) ) {
			return;
		}
		$result = $mailer->attempt_send( $payload );

		if ( ! empty( $result['ok'] ) ) {
			$this->log( $payload, 'bext', Log::STATUS_OK, sprintf( 'retry #%d succeeded', $attempt ), $attempt );
			return;
		}

		$reason = isset( $result['reason'] ) ? (string) $result['reason'] : 'unknown';

		// Transient + under the cap → reschedule the next attempt.
		if ( ! empty( $result['transient'] ) && $this->should_retry( $attempt, $this->max_attempts() ) ) {
			$rescheduled = $this->schedule( $payload, $attempt, $reason );
			$note        = $rescheduled
				? sprintf( 'retry #%d failed (%s), rescheduled', $attempt, $reason )
				: sprintf( 'retry #%d failed (%s)', $attempt, $reason );
			$this->log( $payload, 'bext', Log::STATUS_FAIL, $note, $attempt );
			return;
		}

		// Permanent, or cap reached: give up (already delivered via wp_mail).
		$this->log( $payload, 'bext', Log::STATUS_FAIL, sprintf( 'retry #%d failed, giving up (%s)', $attempt, $reason ), $attempt );
	}

	/**
	 * Record a retry outcome in the mail log.
	 *
	 * @param array<string,mixed> $payload
	 * @param string              $via
	 * @param string              $status  One of Log::STATUS_*.
	 * @param string              $note
	 * @param int                 $attempt
	 */
	private function log( array $payload, string $via, string $status, string $note, int $attempt ): void {
		if ( ! $this->plugin->logging_enabled() ) {
			return;
		}
		$mod = $this->plugin->module( 'log' );
		if ( ! ( $mod instanceof Log ) ) {
			return;
		}
		$to = isset( $payload['to'] ) ? (array) $payload['to'] : array();
		$mod->record(
			array(
				'to'       => implode( ', ', array_map( 'strval', $to ) ),
				'subject'  => (string) ( isset( $payload['subject'] ) ? $payload['subject'] : '' ),
				'via'      => $via,
				'status'   => $status,
				'note'     => $note,
				'attempts' => $attempt,
			)
		);
	}
}
