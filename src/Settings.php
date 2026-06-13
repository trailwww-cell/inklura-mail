<?php
/**
 * Admin UI: the settings page, the mail-log page, the "Send test email"
 * handler, and the "Clear log" handler.
 *
 * @package Inklura\Mail
 */

namespace Inklura\Mail;

defined( 'ABSPATH' ) || exit;

class Settings {

	const MENU_SLUG     = 'inklura-mail';
	const LOG_SLUG      = 'inklura-mail-log';
	const CAPABILITY    = 'manage_options';
	const SETTINGS_PAGE = 'inklura_mail_settings_group';

	/** @var Plugin */
	private $plugin;

	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );

		// Form handlers (admin-post.php).
		add_action( 'admin_post_inklura_mail_test', array( $this, 'handle_test_email' ) );
		add_action( 'admin_post_inklura_mail_clear_log', array( $this, 'handle_clear_log' ) );

		// Settings-page convenience link on the Plugins screen.
		add_filter( 'plugin_action_links_' . plugin_basename( INKLURA_MAIL_FILE ), array( $this, 'action_links' ) );
	}

	/**
	 * @param array $links
	 * @return array
	 */
	public function action_links( $links ) {
		$url  = admin_url( 'admin.php?page=' . self::MENU_SLUG );
		$link = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'inklura-mail' ) . '</a>';
		array_unshift( $links, $link );
		return $links;
	}

	public function add_menu(): void {
		add_menu_page(
			__( 'Inklura Mail', 'inklura-mail' ),
			__( 'Inklura Mail', 'inklura-mail' ),
			self::CAPABILITY,
			self::MENU_SLUG,
			array( $this, 'render_settings_page' ),
			'dashicons-email-alt',
			81
		);
		add_submenu_page(
			self::MENU_SLUG,
			__( 'Settings', 'inklura-mail' ),
			__( 'Settings', 'inklura-mail' ),
			self::CAPABILITY,
			self::MENU_SLUG,
			array( $this, 'render_settings_page' )
		);
		add_submenu_page(
			self::MENU_SLUG,
			__( 'Mail Log', 'inklura-mail' ),
			__( 'Mail Log', 'inklura-mail' ),
			self::CAPABILITY,
			self::LOG_SLUG,
			array( $this, 'render_log_page' )
		);
	}

	public function register_settings(): void {
		register_setting(
			self::SETTINGS_PAGE,
			Plugin::SETTINGS_OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => array(),
			)
		);
	}

	/**
	 * Sanitize the settings array before it's stored.
	 *
	 * @param mixed $input
	 * @return array<string,mixed>
	 */
	public function sanitize( $input ): array {
		$input = is_array( $input ) ? $input : array();
		$out   = array();

		$out['enabled']     = empty( $input['enabled'] ) ? 0 : 1;
		$out['log_enabled'] = empty( $input['log_enabled'] ) ? 0 : 1;

		$from_name = isset( $input['from_name'] ) ? sanitize_text_field( wp_unslash( $input['from_name'] ) ) : '';
		$out['from_name'] = $from_name;

		$from_email = isset( $input['from_email'] ) ? sanitize_text_field( wp_unslash( $input['from_email'] ) ) : '';
		$from_email = trim( $from_email );
		if ( '' !== $from_email && ! is_email( $from_email ) ) {
			add_settings_error(
				Plugin::SETTINGS_OPTION,
				'from_email_invalid',
				__( 'The From email address is not valid; it was ignored.', 'inklura-mail' ),
				'error'
			);
			$from_email = '';
		}
		$out['from_email'] = '' === $from_email ? '' : sanitize_email( $from_email );

		$app_id        = isset( $input['app_id'] ) ? sanitize_text_field( wp_unslash( $input['app_id'] ) ) : '';
		$out['app_id'] = trim( $app_id );

		// Flush the cache so the same request reflects the new values.
		$this->plugin->flush_settings_cache();

		return $out;
	}

	// ---------------------------------------------------------------------
	// Settings page
	// ---------------------------------------------------------------------

	public function render_settings_page(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'inklura-mail' ) );
		}

		$s          = $this->plugin->settings();
		$enabled    = ! empty( $s['enabled'] );
		$log_on     = ! array_key_exists( 'log_enabled', $s ) ? true : ! empty( $s['log_enabled'] );
		$from_name  = isset( $s['from_name'] ) ? (string) $s['from_name'] : '';
		$from_email = isset( $s['from_email'] ) ? (string) $s['from_email'] : '';
		$app_id     = isset( $s['app_id'] ) ? (string) $s['app_id'] : '';
		$app_eff    = $this->plugin->app_id();

		$enforced = $this->plugin->network_enforced();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Inklura Mail', 'inklura-mail' ); ?></h1>
			<p class="description">
				<?php esc_html_e( 'Route WordPress email (wp_mail) through the bext managed email send service. If bext cannot deliver a message, WordPress sends it the normal way (fail-open).', 'inklura-mail' ); ?>
			</p>

			<?php settings_errors( Plugin::SETTINGS_OPTION ); ?>
			<?php $this->maybe_show_test_notice(); ?>

			<?php if ( $enforced ) : ?>
				<div class="notice notice-info inline">
					<p><?php esc_html_e( 'Some settings are enforced network-wide by the network administrator and may override the values below.', 'inklura-mail' ); ?></p>
				</div>
			<?php endif; ?>

			<form method="post" action="options.php">
				<?php settings_fields( self::SETTINGS_PAGE ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Route email through bext', 'inklura-mail' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( Plugin::SETTINGS_OPTION ); ?>[enabled]" value="1" <?php checked( $enabled ); ?> />
								<?php esc_html_e( 'Send WordPress mail via bext managed email', 'inklura-mail' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'When off, WordPress sends mail normally. When on, mail goes to bext first and falls back to WordPress on any failure.', 'inklura-mail' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'From name', 'inklura-mail' ); ?></th>
						<td>
							<input type="text" class="regular-text" name="<?php echo esc_attr( Plugin::SETTINGS_OPTION ); ?>[from_name]" value="<?php echo esc_attr( $from_name ); ?>" />
							<p class="description"><?php esc_html_e( 'Optional. Overrides the default WordPress From name (via the wp_mail_from_name filter).', 'inklura-mail' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'From email', 'inklura-mail' ); ?></th>
						<td>
							<input type="email" class="regular-text" name="<?php echo esc_attr( Plugin::SETTINGS_OPTION ); ?>[from_email]" value="<?php echo esc_attr( $from_email ); ?>" />
							<p class="description"><?php esc_html_e( 'Optional. Overrides the default WordPress From address (via the wp_mail_from filter).', 'inklura-mail' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Capture mail log', 'inklura-mail' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( Plugin::SETTINGS_OPTION ); ?>[log_enabled]" value="1" <?php checked( $log_on ); ?> />
								<?php esc_html_e( 'Record recent sends (capped at 50) in the Mail Log', 'inklura-mail' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'App ID override', 'inklura-mail' ); ?></th>
						<td>
							<input type="text" class="regular-text" name="<?php echo esc_attr( Plugin::SETTINGS_OPTION ); ?>[app_id]" value="<?php echo esc_attr( $app_id ); ?>" placeholder="<?php echo esc_attr( $app_eff ); ?>" />
							<p class="description">
								<?php
								printf(
									/* translators: %s: the effective X-Bext-App-Id value. */
									esc_html__( 'Optional. The X-Bext-App-Id sent to bext. Leave blank to auto-detect (currently: %s).', 'inklura-mail' ),
									'<code>' . esc_html( $app_eff ) . '</code>'
								);
								?>
							</p>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>

			<hr />

			<h2><?php esc_html_e( 'Send a test email', 'inklura-mail' ); ?></h2>
			<p class="description">
				<?php
				$admin_email = get_option( 'admin_email' );
				printf(
					/* translators: %s: admin email address. */
					esc_html__( 'Sends a test message to the site admin (%s) using the current settings.', 'inklura-mail' ),
					'<code>' . esc_html( (string) $admin_email ) . '</code>'
				);
				?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="inklura_mail_test" />
				<?php wp_nonce_field( 'inklura_mail_test' ); ?>
				<?php submit_button( __( 'Send test email', 'inklura-mail' ), 'secondary', 'submit', false ); ?>
			</form>
		</div>
		<?php
	}

	/** Show the result of a just-completed test send (from the redirect query). */
	private function maybe_show_test_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['inklura_mail_test'] ) ) {
			return;
		}
		$status = sanitize_key( wp_unslash( $_GET['inklura_mail_test'] ) );
		$via    = isset( $_GET['via'] ) ? sanitize_key( wp_unslash( $_GET['via'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( 'sent' === $status ) {
			$msg = ( 'bext' === $via )
				? __( 'Test email sent via bext.', 'inklura-mail' )
				: __( 'Test email sent via WordPress.', 'inklura-mail' );
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $msg ) . '</p></div>';
		} elseif ( 'failed' === $status ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'Test email failed to send. Check your WordPress mail configuration.', 'inklura-mail' ) . '</p></div>';
		}
	}

	// ---------------------------------------------------------------------
	// Mail log page
	// ---------------------------------------------------------------------

	public function render_log_page(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'inklura-mail' ) );
		}

		$log     = $this->log_module();
		$entries = $log ? $log->entries() : array();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Inklura Mail — Mail Log', 'inklura-mail' ); ?></h1>

			<?php if ( isset( $_GET['cleared'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Mail log cleared.', 'inklura-mail' ); ?></p></div>
			<?php endif; ?>

			<?php if ( ! $this->plugin->logging_enabled() ) : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'Logging is currently disabled. New sends will not be recorded.', 'inklura-mail' ); ?></p></div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:12px 0;">
				<input type="hidden" name="action" value="inklura_mail_clear_log" />
				<?php wp_nonce_field( 'inklura_mail_clear_log' ); ?>
				<?php submit_button( __( 'Clear log', 'inklura-mail' ), 'delete', 'submit', false ); ?>
			</form>

			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Time', 'inklura-mail' ); ?></th>
						<th><?php esc_html_e( 'To', 'inklura-mail' ); ?></th>
						<th><?php esc_html_e( 'Subject', 'inklura-mail' ); ?></th>
						<th><?php esc_html_e( 'Via', 'inklura-mail' ); ?></th>
						<th><?php esc_html_e( 'Status', 'inklura-mail' ); ?></th>
						<th><?php esc_html_e( 'Note', 'inklura-mail' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $entries ) ) : ?>
						<tr><td colspan="6"><?php esc_html_e( 'No sends recorded yet.', 'inklura-mail' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $entries as $e ) : ?>
							<?php
							$time    = isset( $e['time'] ) ? (int) $e['time'] : 0;
							$to      = isset( $e['to'] ) ? (string) $e['to'] : '';
							$subject = isset( $e['subject'] ) ? (string) $e['subject'] : '';
							$via     = ( isset( $e['via'] ) && 'bext' === $e['via'] ) ? 'bext' : 'wp';
							$ok      = ! empty( $e['ok'] );
							$note    = isset( $e['note'] ) ? (string) $e['note'] : '';
							?>
							<tr>
								<td><?php echo esc_html( $this->format_time( $time ) ); ?></td>
								<td><?php echo esc_html( $to ); ?></td>
								<td><?php echo esc_html( $subject ); ?></td>
								<td>
									<?php if ( 'bext' === $via ) : ?>
										<span class="dashicons dashicons-cloud" aria-hidden="true"></span> bext
									<?php else : ?>
										WordPress
									<?php endif; ?>
								</td>
								<td>
									<?php if ( $ok ) : ?>
										<span style="color:#1a7f37;">&#10003; <?php esc_html_e( 'OK', 'inklura-mail' ); ?></span>
									<?php else : ?>
										<span style="color:#b32d2e;">&#10007; <?php esc_html_e( 'Fail', 'inklura-mail' ); ?></span>
									<?php endif; ?>
								</td>
								<td><?php echo esc_html( $note ); ?></td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Format a timestamp using the site's configured date/time format + timezone.
	 *
	 * @param int $time Unix timestamp.
	 * @return string
	 */
	private function format_time( int $time ): string {
		if ( $time <= 0 ) {
			return '';
		}
		$fmt = get_option( 'date_format', 'Y-m-d' ) . ' ' . get_option( 'time_format', 'H:i' );
		if ( function_exists( 'wp_date' ) ) {
			return (string) wp_date( $fmt, $time );
		}
		return (string) date_i18n( $fmt, $time );
	}

	// ---------------------------------------------------------------------
	// Handlers (admin-post.php; nonce + capability protected)
	// ---------------------------------------------------------------------

	public function handle_test_email(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'inklura-mail' ) );
		}
		check_admin_referer( 'inklura_mail_test' );

		$to      = (string) get_option( 'admin_email' );
		$blog    = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
		$subject = sprintf(
			/* translators: %s: site name. */
			__( '[%s] Inklura Mail test', 'inklura-mail' ),
			$blog
		);
		$body = sprintf(
			/* translators: 1: site name, 2: date/time. */
			__( "This is a test email from Inklura Mail on \"%1\$s\".\n\nIf you received this, email delivery is working.\n\nSent: %2\$s", 'inklura-mail' ),
			$blog,
			$this->format_time( time() )
		);

		$sent = wp_mail( $to, $subject, $body );

		// The Mailer records each send (when routing is on) with the correct "via".
		// Read it back to tell the user which path delivered the test; default to
		// 'wp' when routing is off / logging is disabled.
		$via = $this->latest_log_via( 'wp' );

		$args = array(
			'page'              => self::MENU_SLUG,
			'inklura_mail_test' => $sent ? 'sent' : 'failed',
			'via'               => $via,
		);
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Read the "via" of the most recent log entry (the Mailer records the test
	 * send), defaulting to $fallback when logging is off or empty.
	 *
	 * @param string $fallback
	 * @return string
	 */
	private function latest_log_via( string $fallback ): string {
		$log = $this->log_module();
		if ( null === $log ) {
			return $fallback;
		}
		$entries = $log->entries();
		if ( empty( $entries ) ) {
			return $fallback;
		}
		$first = $entries[0];
		return ( isset( $first['via'] ) && 'bext' === $first['via'] ) ? 'bext' : 'wp';
	}

	public function handle_clear_log(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'inklura-mail' ) );
		}
		check_admin_referer( 'inklura_mail_clear_log' );

		$log = $this->log_module();
		if ( $log ) {
			$log->clear();
		}
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'    => self::LOG_SLUG,
					'cleared' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/** @return Log|null */
	private function log_module() {
		$mod = $this->plugin->module( 'log' );
		return ( $mod instanceof Log ) ? $mod : null;
	}
}
