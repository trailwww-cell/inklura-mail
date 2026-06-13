<?php
/**
 * Plugin bootstrap: wires the feature modules (Mailer, Log, Settings, Updater).
 *
 * @package Inklura\Mail
 */

namespace Inklura\Mail;

defined( 'ABSPATH' ) || exit;

/**
 * Singleton orchestrator.
 *
 * Each feature module is a small class exposing register(). The Mailer always
 * registers (it gates itself on the "enabled" setting); the admin UI modules
 * (Settings) only boot for admin/CLI requests; the Updater boots for
 * normal-plugin installs in admin/CLI/cron. Every bext call fails open.
 */
final class Plugin {

	const SETTINGS_OPTION = 'inklura_mail_settings';
	const NETWORK_OPTION  = 'inklura_mail_network_settings';
	/** Legacy (v0.1.0) option-backed log; migrated into the custom table now. */
	const LOG_OPTION = 'inklura_mail_log';

	/** @var Plugin|null */
	private static $instance = null;

	/** @var array<string,object> Booted module instances, keyed by slug. */
	private $modules = array();

	/** @var array<string,mixed>|null Per-request settings cache. */
	private $settings = null;

	/** @var array<string,mixed>|null Per-request network-settings cache. */
	private $network = null;

	/** @var bool */
	private $booted = false;

	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {}

	// ---------------------------------------------------------------------
	// Activation / new-site hooks (static; called before boot)
	// ---------------------------------------------------------------------

	/**
	 * Plugin activation: create the mail-log table for the current blog, or for
	 * every blog when network-activated on multisite.
	 *
	 * @param bool $network_wide True when network-activated.
	 */
	public static function on_activate( $network_wide = false ): void {
		$plugin = self::instance();
		if ( is_multisite() && $network_wide ) {
			$site_ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);
			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				$plugin->flush_settings_cache();
				$plugin->install_log_table();
				restore_current_blog();
			}
			$plugin->flush_settings_cache();
			return;
		}
		$plugin->install_log_table();
	}

	/**
	 * When a new site is created on a network, provision its log table.
	 *
	 * @param mixed $new_site WP_Site (5.1+) or site id.
	 */
	public static function on_new_site( $new_site ): void {
		if ( ! is_multisite() ) {
			return;
		}
		$site_id = is_object( $new_site ) && isset( $new_site->blog_id ) ? (int) $new_site->blog_id : (int) $new_site;
		if ( $site_id <= 0 ) {
			return;
		}
		$plugin = self::instance();
		switch_to_blog( $site_id );
		$plugin->flush_settings_cache();
		$plugin->install_log_table();
		restore_current_blog();
		$plugin->flush_settings_cache();
	}

	/** Create (or upgrade) the current blog's log table via the Log module. */
	public function install_log_table(): void {
		if ( ! class_exists( Log::class ) ) {
			return;
		}
		$log = new Log( $this );
		$log->maybe_install();
	}

	/**
	 * Module instance accessor.
	 *
	 * @param string $slug Module slug, e.g. 'mailer'.
	 * @return object|null
	 */
	public function module( string $slug ) {
		return isset( $this->modules[ $slug ] ) ? $this->modules[ $slug ] : null;
	}

	/**
	 * Boot everything. Safe to call once; subsequent calls no-op.
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		// Master kill switch (wp-config: define('INKLURA_MAIL_ENABLE', false);).
		if ( defined( 'INKLURA_MAIL_ENABLE' ) && ! INKLURA_MAIL_ENABLE ) {
			return;
		}

		// Multisite: per-request settings are blog-scoped, so reset them whenever
		// code switches the current blog.
		if ( is_multisite() ) {
			add_action(
				'switch_blog',
				function () {
					$this->flush_settings_cache();
				}
			);
		}

		$want_admin_ui = is_admin() || ( defined( 'WP_CLI' ) && WP_CLI );

		// The Mailer is always booted; it self-gates on the enabled() setting and
		// only registers its pre_wp_mail hook when routing is on. The Log is needed
		// by the Mailer (to record sends) and by the admin UI; the Retry module is
		// always booted so its wp-cron hook + REST callback fire on the front-end
		// (cron/REST requests are not admin requests).
		$this->boot_module( 'log', Log::class );
		$this->boot_module( 'retry', Retry::class );
		$this->boot_module( 'mailer', Mailer::class );

		// Ensure the log table exists / is migrated. Cheap (version-gated) and only
		// where it matters: admin, CLI, cron — not the anonymous front-end hot path.
		if ( $want_admin_ui || ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) ) {
			$log = $this->module( 'log' );
			if ( $log instanceof Log ) {
				$log->maybe_install();
			}
		}

		if ( $want_admin_ui ) {
			$this->boot_module( 'settings', Settings::class );
			if ( is_multisite() && is_super_admin() ) {
				$this->boot_module( 'network', Network::class );
			}
		}

		// Auto-updates for normal-plugin installs only. Needed in admin/CLI and
		// during cron update checks — not on the anonymous front-end hot path.
		if ( ! INKLURA_MAIL_IS_MU && ( $want_admin_ui || ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) ) ) {
			$this->boot_module( 'updater', Updater::class );
		}

		/**
		 * Fires after Inklura Mail has booted all enabled modules.
		 *
		 * @param Plugin $plugin The plugin instance.
		 */
		do_action( 'inklura/inklura-mail/booted', $this );
	}

	/**
	 * Instantiate a module, call register(), and track it.
	 *
	 * @param string $slug  Module slug.
	 * @param string $class Fully-qualified class name.
	 */
	private function boot_module( string $slug, string $class ): void {
		if ( ! class_exists( $class ) ) {
			return;
		}
		$module = new $class( $this );
		if ( method_exists( $module, 'register' ) ) {
			$module->register();
		}
		$this->modules[ $slug ] = $module;
	}

	// ---------------------------------------------------------------------
	// Settings (single source of truth, cached per-request, multisite-aware)
	// ---------------------------------------------------------------------

	/** @return array<string,mixed> The stored per-blog settings. */
	public function settings(): array {
		if ( null === $this->settings ) {
			$opt            = get_option( self::SETTINGS_OPTION, array() );
			$this->settings = is_array( $opt ) ? $opt : array();
		}
		return $this->settings;
	}

	/** @return array<string,mixed> Network-wide settings (empty on single-site). */
	public function network_settings(): array {
		if ( null === $this->network ) {
			if ( is_multisite() ) {
				$opt           = get_site_option( self::NETWORK_OPTION, array() );
				$this->network = is_array( $opt ) ? $opt : array();
			} else {
				$this->network = array();
			}
		}
		return $this->network;
	}

	/** Are network defaults enforced over per-site settings? (multisite only) */
	public function network_enforced(): bool {
		$n = $this->network_settings();
		return is_multisite() && ! empty( $n['_enforce'] );
	}

	/**
	 * Resolve a setting with multisite layering:
	 *   network(enforced) > site > network(default) > built-in default.
	 * On single-site this is exactly "site > default".
	 *
	 * @param string $key
	 * @param mixed  $default
	 * @return mixed
	 */
	public function resolved( string $key, $default = null ) {
		$site_all = $this->settings();
		$site     = array_key_exists( $key, $site_all ) ? $site_all[ $key ] : null;

		if ( ! is_multisite() ) {
			return null === $site ? $default : $site;
		}

		$net_all = $this->network_settings();
		$net     = array_key_exists( $key, $net_all ) ? $net_all[ $key ] : null;

		if ( $this->network_enforced() && null !== $net ) {
			return $net;
		}
		if ( null !== $site ) {
			return $site;
		}
		if ( null !== $net ) {
			return $net;
		}
		return $default;
	}

	public function resolved_bool( string $key, bool $default ): bool {
		$v = $this->resolved( $key, null );
		return null === $v ? $default : (bool) $v;
	}

	/** Invalidate the per-request caches (after a save or a switch_to_blog). */
	public function flush_settings_cache(): void {
		$this->settings = null;
		$this->network  = null;
	}

	// ---------------------------------------------------------------------
	// Derived configuration
	// ---------------------------------------------------------------------

	/** Is bext email routing enabled? (off by default; fails open regardless.) */
	public function routing_enabled(): bool {
		if ( defined( 'INKLURA_MAIL_DISABLE' ) && INKLURA_MAIL_DISABLE ) {
			return false;
		}
		$on = $this->resolved_bool( 'enabled', false );

		/**
		 * Filter whether wp_mail is routed through bext.
		 *
		 * @param bool $on Whether routing is enabled.
		 */
		return (bool) apply_filters( 'inklura/inklura-mail/routing_enabled', $on );
	}

	/** Is logging of sends enabled? (on by default.) */
	public function logging_enabled(): bool {
		return $this->resolved_bool( 'log_enabled', true );
	}

	/** Canonical host of the current site (lowercased). */
	public function canonical_host(): string {
		$host = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		return $host ? strtolower( (string) $host ) : '';
	}

	/** Install base path; "/" for root installs, "/blog/" for subdirectory. */
	public function home_path(): string {
		$p = wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$p = is_string( $p ) ? trim( $p, '/' ) : '';
		return '' === $p ? '/' : '/' . $p . '/';
	}

	/**
	 * The X-Bext-App-Id for this blog.
	 *
	 * Constant > setting > host. Subdirectory multisite blogs share a host, so
	 * disambiguate them by path (host-path) — subdomain multisite and single-site
	 * already have a unique host.
	 */
	public function app_id(): string {
		if ( defined( 'INKLURA_MAIL_APP_ID' ) && INKLURA_MAIL_APP_ID ) {
			return (string) INKLURA_MAIL_APP_ID;
		}
		$s = (string) $this->resolved( 'app_id', '' );
		if ( '' !== $s ) {
			return $s;
		}
		$host = $this->canonical_host();
		if ( is_multisite() && ! is_subdomain_install() ) {
			$path = trim( $this->home_path(), '/' );
			if ( '' !== $path ) {
				return $host . '-' . str_replace( '/', '-', $path );
			}
		}
		return $host;
	}

	/** Base origin for bext loopback calls. */
	public function endpoint_base(): string {
		$base = 'http://127.0.0.1';
		if ( defined( 'INKLURA_MAIL_ENDPOINT' ) && INKLURA_MAIL_ENDPOINT ) {
			$base = (string) INKLURA_MAIL_ENDPOINT;
		}

		/**
		 * Filter the bext loopback endpoint base (no trailing slash).
		 *
		 * @param string $base Endpoint base, e.g. http://127.0.0.1.
		 */
		return untrailingslashit( (string) apply_filters( 'inklura/inklura-mail/endpoint_base', $base ) );
	}
}
