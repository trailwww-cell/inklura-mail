<?php
/**
 * Multisite network-admin defaults page.
 *
 * Lets a super admin set network-wide defaults for Inklura Mail, optionally
 * enforcing them over per-site settings. Per-blog logs and settings remain
 * separate; these are only the fallback/override layer resolved by
 * Plugin::resolved().
 *
 * @package Inklura\Mail
 */

namespace Inklura\Mail;

defined( 'ABSPATH' ) || exit;

class Network {

	const MENU_SLUG  = 'inklura-mail-network';
	const CAPABILITY = 'manage_network_options';

	/** @var Plugin */
	private $plugin;

	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	public function register(): void {
		if ( ! is_multisite() ) {
			return;
		}
		add_action( 'network_admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_post_inklura_mail_network_save', array( $this, 'handle_save' ) );
	}

	public function add_menu(): void {
		add_menu_page(
			__( 'Inklura Mail', 'inklura-mail' ),
			__( 'Inklura Mail', 'inklura-mail' ),
			self::CAPABILITY,
			self::MENU_SLUG,
			array( $this, 'render_page' ),
			'dashicons-email-alt',
			81
		);
	}

	public function render_page(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'inklura-mail' ) );
		}

		$n          = $this->plugin->network_settings();
		$enforce    = ! empty( $n['_enforce'] );
		$enabled    = ! empty( $n['enabled'] );
		$log_on     = ! array_key_exists( 'log_enabled', $n ) ? true : ! empty( $n['log_enabled'] );
		$from_name  = isset( $n['from_name'] ) ? (string) $n['from_name'] : '';
		$from_email = isset( $n['from_email'] ) ? (string) $n['from_email'] : '';
		$reply_to   = isset( $n['reply_to'] ) ? (string) $n['reply_to'] : '';
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Inklura Mail — Network Defaults', 'inklura-mail' ); ?></h1>
			<p class="description"><?php esc_html_e( 'Defaults applied to every site on the network. Individual sites can override these unless "Enforce" is enabled.', 'inklura-mail' ); ?></p>

			<?php if ( isset( $_GET['saved'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Network defaults saved.', 'inklura-mail' ); ?></p></div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( network_admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="inklura_mail_network_save" />
				<?php wp_nonce_field( 'inklura_mail_network_save' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Enforce network defaults', 'inklura-mail' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="_enforce" value="1" <?php checked( $enforce ); ?> />
								<?php esc_html_e( 'Override per-site settings with these defaults', 'inklura-mail' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Route email through bext', 'inklura-mail' ); ?></th>
						<td><label><input type="checkbox" name="enabled" value="1" <?php checked( $enabled ); ?> /> <?php esc_html_e( 'Enabled by default', 'inklura-mail' ); ?></label></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'From name', 'inklura-mail' ); ?></th>
						<td><input type="text" class="regular-text" name="from_name" value="<?php echo esc_attr( $from_name ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'From email', 'inklura-mail' ); ?></th>
						<td><input type="email" class="regular-text" name="from_email" value="<?php echo esc_attr( $from_email ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Default Reply-To', 'inklura-mail' ); ?></th>
						<td><input type="email" class="regular-text" name="reply_to" value="<?php echo esc_attr( $reply_to ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Capture mail log', 'inklura-mail' ); ?></th>
						<td><label><input type="checkbox" name="log_enabled" value="1" <?php checked( $log_on ); ?> /> <?php esc_html_e( 'Record recent sends by default', 'inklura-mail' ); ?></label></td>
					</tr>
				</table>
				<?php submit_button( __( 'Save network defaults', 'inklura-mail' ) ); ?>
			</form>
		</div>
		<?php
	}

	public function handle_save(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'inklura-mail' ) );
		}
		check_admin_referer( 'inklura_mail_network_save' );

		$from_email = isset( $_POST['from_email'] ) ? sanitize_text_field( wp_unslash( $_POST['from_email'] ) ) : '';
		$from_email = trim( $from_email );
		if ( '' !== $from_email && ! is_email( $from_email ) ) {
			$from_email = '';
		}

		$reply_to = isset( $_POST['reply_to'] ) ? sanitize_text_field( wp_unslash( $_POST['reply_to'] ) ) : '';
		$reply_to = trim( $reply_to );
		if ( '' !== $reply_to && ! is_email( $reply_to ) ) {
			$reply_to = '';
		}

		$out = array(
			'_enforce'    => empty( $_POST['_enforce'] ) ? 0 : 1,
			'enabled'     => empty( $_POST['enabled'] ) ? 0 : 1,
			'log_enabled' => empty( $_POST['log_enabled'] ) ? 0 : 1,
			'from_name'   => isset( $_POST['from_name'] ) ? sanitize_text_field( wp_unslash( $_POST['from_name'] ) ) : '',
			'from_email'  => '' === $from_email ? '' : sanitize_email( $from_email ),
			'reply_to'    => '' === $reply_to ? '' : sanitize_email( $reply_to ),
		);
		update_site_option( Plugin::NETWORK_OPTION, $out );
		$this->plugin->flush_settings_cache();

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'  => self::MENU_SLUG,
					'saved' => '1',
				),
				network_admin_url( 'admin.php' )
			)
		);
		exit;
	}
}
