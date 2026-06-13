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

		// Default Reply-To (optional). Validated like From email.
		$reply_to = isset( $input['reply_to'] ) ? sanitize_text_field( wp_unslash( $input['reply_to'] ) ) : '';
		$reply_to = trim( $reply_to );
		if ( '' !== $reply_to && ! is_email( $reply_to ) ) {
			add_settings_error(
				Plugin::SETTINGS_OPTION,
				'reply_to_invalid',
				__( 'The Reply-To email address is not valid; it was ignored.', 'inklura-mail' ),
				'error'
			);
			$reply_to = '';
		}
		$out['reply_to'] = '' === $reply_to ? '' : sanitize_email( $reply_to );

		// Max log rows (capped table size). Empty/0 → default.
		$max_rows = isset( $input['max_log_rows'] ) ? (int) $input['max_log_rows'] : 0;
		if ( $max_rows > 0 ) {
			$max_rows = max( Log::MIN_MAX_ENTRIES, min( Log::MAX_MAX_ENTRIES, $max_rows ) );
		} else {
			$max_rows = 0; // 0 = use default.
		}
		$out['max_log_rows'] = $max_rows;

		// Max retry attempts (total tries including the first). Empty/0 → default.
		$max_attempts = isset( $input['max_attempts'] ) ? (int) $input['max_attempts'] : 0;
		if ( $max_attempts > 0 ) {
			$max_attempts = max( 1, min( Retry::ATTEMPTS_CEILING, $max_attempts ) );
		} else {
			$max_attempts = 0; // 0 = use default.
		}
		$out['max_attempts'] = $max_attempts;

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
		$from_name    = isset( $s['from_name'] ) ? (string) $s['from_name'] : '';
		$from_email   = isset( $s['from_email'] ) ? (string) $s['from_email'] : '';
		$reply_to     = isset( $s['reply_to'] ) ? (string) $s['reply_to'] : '';
		$app_id       = isset( $s['app_id'] ) ? (string) $s['app_id'] : '';
		$app_eff      = $this->plugin->app_id();
		$max_log_rows = isset( $s['max_log_rows'] ) ? (int) $s['max_log_rows'] : 0;
		$max_attempts = isset( $s['max_attempts'] ) ? (int) $s['max_attempts'] : 0;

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
						<th scope="row"><?php esc_html_e( 'Default Reply-To', 'inklura-mail' ); ?></th>
						<td>
							<input type="email" class="regular-text" name="<?php echo esc_attr( Plugin::SETTINGS_OPTION ); ?>[reply_to]" value="<?php echo esc_attr( $reply_to ); ?>" />
							<p class="description"><?php esc_html_e( 'Optional. Added as the Reply-To address when a message does not set its own Reply-To header.', 'inklura-mail' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Capture mail log', 'inklura-mail' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( Plugin::SETTINGS_OPTION ); ?>[log_enabled]" value="1" <?php checked( $log_on ); ?> />
								<?php esc_html_e( 'Record sends in the Mail Log (searchable, paginated)', 'inklura-mail' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Max log rows', 'inklura-mail' ); ?></th>
						<td>
							<input type="number" class="small-text" min="<?php echo esc_attr( (string) Log::MIN_MAX_ENTRIES ); ?>" max="<?php echo esc_attr( (string) Log::MAX_MAX_ENTRIES ); ?>" name="<?php echo esc_attr( Plugin::SETTINGS_OPTION ); ?>[max_log_rows]" value="<?php echo esc_attr( $max_log_rows > 0 ? (string) $max_log_rows : '' ); ?>" placeholder="<?php echo esc_attr( (string) Log::DEFAULT_MAX_ENTRIES ); ?>" />
							<p class="description">
								<?php
								printf(
									/* translators: %d: default number of log rows. */
									esc_html__( 'Oldest rows beyond this count are pruned automatically. Leave blank for the default (%d).', 'inklura-mail' ),
									(int) Log::DEFAULT_MAX_ENTRIES
								);
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Max send attempts', 'inklura-mail' ); ?></th>
						<td>
							<input type="number" class="small-text" min="1" max="<?php echo esc_attr( (string) Retry::ATTEMPTS_CEILING ); ?>" name="<?php echo esc_attr( Plugin::SETTINGS_OPTION ); ?>[max_attempts]" value="<?php echo esc_attr( $max_attempts > 0 ? (string) $max_attempts : '' ); ?>" placeholder="<?php echo esc_attr( (string) Retry::DEFAULT_MAX_ATTEMPTS ); ?>" />
							<p class="description">
								<?php
								printf(
									/* translators: %d: default number of attempts. */
									esc_html__( 'Total tries (initial + retries) when bext fails transiently. WordPress always delivers immediately as a fallback; retries just give bext another chance. Leave blank for the default (%d).', 'inklura-mail' ),
									(int) Retry::DEFAULT_MAX_ATTEMPTS
								);
								?>
							</p>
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

		$log = $this->log_module();
		if ( ! $log ) {
			echo '<div class="wrap"><h1>' . esc_html__( 'Inklura Mail — Mail Log', 'inklura-mail' ) . '</h1><p>' . esc_html__( 'The mail log is unavailable.', 'inklura-mail' ) . '</p></div>';
			return;
		}

		// A single id in the query string switches to the detail view.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$detail_id = isset( $_GET['entry'] ) ? (int) $_GET['entry'] : 0;
		if ( $detail_id > 0 ) {
			$this->render_log_detail( $log, $detail_id );
			return;
		}

		// Read + sanitize filter/pagination state. Read-only navigation; no nonce.
		$search   = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$status   = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$via      = isset( $_GET['via'] ) ? sanitize_key( wp_unslash( $_GET['via'] ) ) : '';
		$paged    = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( ! in_array( $status, array( Log::STATUS_OK, Log::STATUS_FAIL, Log::STATUS_FALLBACK ), true ) ) {
			$status = '';
		}
		if ( ! in_array( $via, array( 'bext', 'wp' ), true ) ) {
			$via = '';
		}

		$per_page   = 25;
		$filter     = array(
			'search'   => $search,
			'status'   => $status,
			'via'      => $via,
			'per_page' => $per_page,
			'page'     => $paged,
		);
		$total      = $log->count( $filter );
		$entries    = $log->query( $filter );
		$total_pages = (int) ceil( $total / $per_page );
		$stats      = $log->stats_last_7_days();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Inklura Mail — Mail Log', 'inklura-mail' ); ?></h1>

			<?php if ( isset( $_GET['cleared'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Mail log cleared.', 'inklura-mail' ); ?></p></div>
			<?php endif; ?>

			<?php if ( ! $this->plugin->logging_enabled() ) : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'Logging is currently disabled. New sends will not be recorded.', 'inklura-mail' ); ?></p></div>
			<?php endif; ?>

			<h2 style="margin-top:1em;"><?php esc_html_e( 'Last 7 days', 'inklura-mail' ); ?></h2>
			<div style="display:flex;gap:12px;flex-wrap:wrap;margin:8px 0 18px;">
				<?php
				$this->stat_card( __( 'Sent', 'inklura-mail' ), (int) $stats['ok'], '#1a7f37' );
				$this->stat_card( __( 'Fallback', 'inklura-mail' ), (int) $stats['fallback'], '#996800' );
				$this->stat_card( __( 'Failed', 'inklura-mail' ), (int) $stats['fail'], '#b32d2e' );
				$this->stat_card( __( 'Total', 'inklura-mail' ), (int) $stats['total'], '#2271b1' );
				?>
			</div>

			<form method="get" action="" style="margin:12px 0;">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::LOG_SLUG ); ?>" />
				<p class="search-box">
					<label class="screen-reader-text" for="im-log-search"><?php esc_html_e( 'Search log', 'inklura-mail' ); ?></label>
					<input type="search" id="im-log-search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Recipient or subject…', 'inklura-mail' ); ?>" />
					<select name="status">
						<option value=""><?php esc_html_e( 'Any status', 'inklura-mail' ); ?></option>
						<option value="<?php echo esc_attr( Log::STATUS_OK ); ?>" <?php selected( $status, Log::STATUS_OK ); ?>><?php esc_html_e( 'Sent', 'inklura-mail' ); ?></option>
						<option value="<?php echo esc_attr( Log::STATUS_FALLBACK ); ?>" <?php selected( $status, Log::STATUS_FALLBACK ); ?>><?php esc_html_e( 'Fallback', 'inklura-mail' ); ?></option>
						<option value="<?php echo esc_attr( Log::STATUS_FAIL ); ?>" <?php selected( $status, Log::STATUS_FAIL ); ?>><?php esc_html_e( 'Failed', 'inklura-mail' ); ?></option>
					</select>
					<select name="via">
						<option value=""><?php esc_html_e( 'Any transport', 'inklura-mail' ); ?></option>
						<option value="bext" <?php selected( $via, 'bext' ); ?>>bext</option>
						<option value="wp" <?php selected( $via, 'wp' ); ?>>WordPress</option>
					</select>
					<?php submit_button( __( 'Filter', 'inklura-mail' ), 'secondary', '', false ); ?>
					<?php if ( '' !== $search || '' !== $status || '' !== $via ) : ?>
						<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::LOG_SLUG ) ); ?>"><?php esc_html_e( 'Reset', 'inklura-mail' ); ?></a>
					<?php endif; ?>
				</p>
			</form>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:12px 0;">
				<input type="hidden" name="action" value="inklura_mail_clear_log" />
				<?php wp_nonce_field( 'inklura_mail_clear_log' ); ?>
				<?php submit_button( __( 'Clear log', 'inklura-mail' ), 'delete', 'submit', false ); ?>
				<span class="description" style="margin-left:8px;">
					<?php
					printf(
						/* translators: %d: number of matching rows. */
						esc_html( _n( '%d entry', '%d entries', (int) $total, 'inklura-mail' ) ),
						(int) $total
					);
					?>
				</span>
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
						<th></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $entries ) ) : ?>
						<tr><td colspan="7"><?php esc_html_e( 'No matching sends.', 'inklura-mail' ); ?></td></tr>
					<?php else : ?>
						<?php
						foreach ( $entries as $e ) :
							$id      = isset( $e['id'] ) ? (int) $e['id'] : 0;
							$time    = isset( $e['created_at'] ) ? (int) $e['created_at'] : 0;
							$to      = isset( $e['recipient'] ) ? (string) $e['recipient'] : '';
							$subject = isset( $e['subject'] ) ? (string) $e['subject'] : '';
							$rvia    = ( isset( $e['via'] ) && 'bext' === $e['via'] ) ? 'bext' : 'wp';
							$rstatus = isset( $e['status'] ) ? (string) $e['status'] : Log::STATUS_FAIL;
							$note    = isset( $e['note'] ) ? (string) $e['note'] : '';
							$detail  = admin_url( 'admin.php?page=' . self::LOG_SLUG . '&entry=' . $id );
							?>
							<tr>
								<td><?php echo esc_html( $this->format_time( $time ) ); ?></td>
								<td><?php echo esc_html( $to ); ?></td>
								<td><a href="<?php echo esc_url( $detail ); ?>"><?php echo esc_html( '' === $subject ? __( '(no subject)', 'inklura-mail' ) : $subject ); ?></a></td>
								<td><?php echo 'bext' === $rvia ? '<span class="dashicons dashicons-cloud" aria-hidden="true"></span> bext' : esc_html__( 'WordPress', 'inklura-mail' ); ?></td>
								<td><?php $this->status_badge( $rstatus ); ?></td>
								<td><?php echo esc_html( $note ); ?></td>
								<td><a class="button button-small" href="<?php echo esc_url( $detail ); ?>"><?php esc_html_e( 'Details', 'inklura-mail' ); ?></a></td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>

			<?php if ( $total_pages > 1 ) : ?>
				<div class="tablenav"><div class="tablenav-pages" style="margin:10px 0;">
					<?php
					// Base carries the filter args; the page number is appended via
					// `format` so paginate_links' %#% placeholder survives intact
					// (add_query_arg would url-encode it).
					$base = add_query_arg(
						array(
							'page'   => self::LOG_SLUG,
							's'      => $search,
							'status' => $status,
							'via'    => $via,
						),
						admin_url( 'admin.php' )
					);
					echo wp_kses_post(
						paginate_links(
							array(
								'base'      => $base . '%_%',
								'format'    => '&paged=%#%',
								'current'   => $paged,
								'total'     => $total_pages,
								'prev_text' => '&laquo;',
								'next_text' => '&raquo;',
							)
						)
					);
					?>
				</div></div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render a single log entry's detail view.
	 *
	 * @param Log $log
	 * @param int $id
	 */
	private function render_log_detail( Log $log, int $id ): void {
		$row      = $log->get( $id );
		$back_url = admin_url( 'admin.php?page=' . self::LOG_SLUG );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Inklura Mail — Log Entry', 'inklura-mail' ); ?></h1>
			<p><a href="<?php echo esc_url( $back_url ); ?>">&larr; <?php esc_html_e( 'Back to the log', 'inklura-mail' ); ?></a></p>
			<?php if ( null === $row ) : ?>
				<div class="notice notice-error inline"><p><?php esc_html_e( 'That log entry no longer exists.', 'inklura-mail' ); ?></p></div>
			<?php else : ?>
				<table class="widefat striped" style="max-width:760px;">
					<tbody>
						<tr><th style="width:160px;"><?php esc_html_e( 'Time', 'inklura-mail' ); ?></th><td><?php echo esc_html( $this->format_time( (int) $row['created_at'] ) ); ?></td></tr>
						<tr><th><?php esc_html_e( 'To', 'inklura-mail' ); ?></th><td><?php echo esc_html( (string) $row['recipient'] ); ?></td></tr>
						<tr><th><?php esc_html_e( 'Subject', 'inklura-mail' ); ?></th><td><?php echo esc_html( (string) $row['subject'] ); ?></td></tr>
						<tr><th><?php esc_html_e( 'Via', 'inklura-mail' ); ?></th><td><?php echo 'bext' === $row['via'] ? esc_html__( 'bext managed email', 'inklura-mail' ) : esc_html__( 'WordPress (native)', 'inklura-mail' ); ?></td></tr>
						<tr><th><?php esc_html_e( 'Status', 'inklura-mail' ); ?></th><td><?php $this->status_badge( (string) $row['status'] ); ?></td></tr>
						<tr><th><?php esc_html_e( 'Attempts', 'inklura-mail' ); ?></th><td><?php echo esc_html( (string) (int) $row['attempts'] ); ?></td></tr>
						<tr><th><?php esc_html_e( 'Note', 'inklura-mail' ); ?></th><td><?php echo '' === (string) $row['note'] ? '<em>' . esc_html__( '(none)', 'inklura-mail' ) . '</em>' : esc_html( (string) $row['note'] ); ?></td></tr>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Echo a coloured status badge.
	 *
	 * @param string $status One of Log::STATUS_*.
	 */
	private function status_badge( string $status ): void {
		if ( Log::STATUS_OK === $status ) {
			echo '<span style="color:#1a7f37;">&#10003; ' . esc_html__( 'Sent', 'inklura-mail' ) . '</span>';
		} elseif ( Log::STATUS_FALLBACK === $status ) {
			echo '<span style="color:#996800;">&#8631; ' . esc_html__( 'Fallback', 'inklura-mail' ) . '</span>';
		} else {
			echo '<span style="color:#b32d2e;">&#10007; ' . esc_html__( 'Failed', 'inklura-mail' ) . '</span>';
		}
	}

	/**
	 * Echo a small stat card.
	 *
	 * @param string $label
	 * @param int    $value
	 * @param string $color Hex colour for the number.
	 */
	private function stat_card( string $label, int $value, string $color ): void {
		echo '<div style="border:1px solid #c3c4c7;background:#fff;border-radius:4px;padding:10px 16px;min-width:90px;">';
		echo '<div style="font-size:22px;font-weight:600;color:' . esc_attr( $color ) . ';">' . esc_html( number_format_i18n( $value ) ) . '</div>';
		echo '<div style="color:#646970;">' . esc_html( $label ) . '</div>';
		echo '</div>';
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
		$rows = $log->query( array( 'per_page' => 1 ) );
		if ( empty( $rows ) ) {
			return $fallback;
		}
		$first = $rows[0];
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
