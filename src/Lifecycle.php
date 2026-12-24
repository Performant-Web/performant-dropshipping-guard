<?php
/**
 * Requirements, compatibility declarations, activation, migrations, privacy text and uninstall.
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard;

use Performant\DropshippingGuard\Core\Jobs;
use Performant\DropshippingGuard\Jobs\CheckJob;
use Performant\DropshippingGuard\Jobs\DailyCheck;

/**
 * The plugin's lifecycle (SPEC §9, §11, §13, §14).
 */
final class Lifecycle {

	public const SCHEMA         = 1;
	public const VERSION_OPTION = 'perfguard_version';
	public const KEEP_OPTION    = 'perfguard_keep_data';

	/**
	 * Options kept when "Keep data" is on.
	 */
	private const KEPT_OPTIONS = array( 'perfguard_settings', 'perfguard_version', 'perfguard_events' );

	/**
	 * Options removed always.
	 */
	private const OPTIONS = array( 'perfguard_keep_data', 'perfguard_state', 'perfguard_pending', 'perfguard_jobs', 'perfguard_joblock_check' );

	private const META_KEYS = array(
		'_perfguard_status',
		'_perfguard_price_ex',
		'_perfguard_cost',
		'_perfguard_margin_pct',
		'_perfguard_sort',
		'_perfguard_revenue',
		'_perfguard_margin',
		'_perfguard_checked',
		'_perfguard_reviewed',
	);

	private const BATCH          = 10000;
	private const SITES_PER_PAGE = 100;
	private const WALK_SECONDS   = 20;

	/**
	 * WooCommerce's order caches: the order data (with its meta) and the meta cache (OrdersTableDataStore).
	 */
	private const ORDER_CACHE_GROUPS = array( 'orders_data', 'orders' );

	private const CRON_HOOKS = array( 'perfguard_job_check', 'perfguard_daily_check' );

	/**
	 * Test seam: a stubbed WooCommerce version (string, or null for "not loaded"); false means no stub.
	 *
	 * @var string|false|null
	 */
	private static $wc_version_stub = false;

	/**
	 * Replace the detected WooCommerce version. Tests only; false removes the stub.
	 *
	 * @param string|false|null $version Version, null for "not loaded", false for no stub.
	 */
	public static function stub_wc_version( $version ): void {
		self::$wc_version_stub = $version;
	}

	/**
	 * Whether WooCommerce is loaded at a supported version.
	 */
	public static function requirements_met(): bool {
		return array() === Requirements::woocommerce_unmet( self::wc_version() );
	}

	/**
	 * Run on plugins_loaded. Returns false, with only the notice registered, when WooCommerce is unsupported.
	 */
	public static function boot(): bool {
		if ( ! self::requirements_met() ) {
			add_action( 'admin_notices', array( Requirements::class, 'render_notice' ) );
			return false;
		}
		add_action( 'before_woocommerce_init', array( self::class, 'declare_compatibility' ) );
		add_action( 'admin_init', array( self::class, 'add_privacy_text' ) );
		self::maybe_upgrade();
		return true;
	}

	/**
	 * Tell WooCommerce the plugin works with its order tables (HPOS) and the cart and checkout blocks
	 * (STANDARDS §7.3).
	 */
	public static function declare_compatibility(): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', PERFGUARD_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', PERFGUARD_FILE, true );
		}
	}

	/**
	 * Activation (SPEC §14). No request, no notice. Network activation sets up only the site the request runs
	 * on and walks no other site (SPEC §11): the others are set up on first use.
	 *
	 * @param bool $network_wide Whether activated for the whole network (unused: the same either way).
	 */
	public static function activate( $network_wide = false ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- the hook passes it.
		if ( ! Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) || ! self::requirements_met() ) {
			return;
		}
		self::setup_site();
	}

	/**
	 * Set up the current site: the version, the default settings, the daily schedule and, with Cost of Goods
	 * Sold on, a first full check (SPEC §14).
	 */
	public static function setup_site(): void {
		add_option( self::VERSION_OPTION, (string) self::SCHEMA, '', true );
		Settings::add_defaults();
		DailyCheck::schedule();
		// The job is registered on plugins_loaded, which has passed in the activation request.
		CheckJob::register();
		// A WP_Error (Cost of Goods Sold off) is fine: nothing starts (SPEC §14).
		CheckJob::request_full();
	}

	/**
	 * Set the site up the first time our screen opens or a WP-CLI command runs there (SPEC §11). The version
	 * option is autoloaded: no query once set.
	 */
	public static function maybe_setup(): void {
		if ( get_option( self::VERSION_OPTION ) || ! self::requirements_met() ) {
			return;
		}
		self::setup_site();
	}

	/**
	 * Deactivation keeps every option and meta key (SPEC §14) and stops the check job and its schedules. On a
	 * network it walks the sites that were set up, 100 at a time, stopping to start new sites after 20 seconds.
	 *
	 * @param bool $network_wide Whether deactivated for the whole network.
	 */
	public static function deactivate( $network_wide = false ): void {
		if ( ! $network_wide || ! is_multisite() ) {
			self::stop_site();
			return;
		}
		$started = microtime( true );
		$offset  = 0;
		do {
			$ids = get_sites(
				array(
					'fields'  => 'ids',
					'number'  => self::SITES_PER_PAGE,
					'offset'  => $offset,
					'orderby' => 'id',
				)
			);
			foreach ( $ids as $id ) {
				if ( microtime( true ) - $started > self::WALK_SECONDS ) {
					return;
				}
				switch_to_blog( (int) $id );
				if ( get_option( self::VERSION_OPTION ) ) {
					self::stop_site();
				}
				restore_current_blog();
			}
			$offset += self::SITES_PER_PAGE;
			$full    = count( $ids ) === self::SITES_PER_PAGE;
		} while ( $full );
	}

	/**
	 * Stop the check job and the schedules on the current site.
	 */
	private static function stop_site(): void {
		CheckJob::register();
		CheckJob::cancel();
		Jobs::unschedule_all();
		DailyCheck::unschedule();
		wp_clear_scheduled_hook( DailyCheck::HOOK );
	}

	/**
	 * Run the ordered migrations when the stored schema is older. The option is autoloaded: no query when
	 * current. A site that was never set up stays that way: setting the version is setup_site()'s (SPEC §11).
	 */
	public static function maybe_upgrade(): void {
		$stored = (int) get_option( self::VERSION_OPTION, 0 );
		if ( 0 === $stored || $stored >= self::SCHEMA ) {
			return;
		}
		// No migrations in v0.1: it is the first version.
		update_option( self::VERSION_OPTION, (string) self::SCHEMA, true );
	}

	/**
	 * Suggested privacy policy text (CORE C13). No exporter or eraser: nothing about customers is stored.
	 */
	public static function add_privacy_text(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content(
			'Performant Dropshipping Guard',
			wp_kses_post(
				'<p>' . __( 'Performant Dropshipping Guard stores cost and margin figures about your products and orders in your site\'s database. It stores nothing about your customers and contacts no outside service.', 'performant-dropshipping-guard' ) . '</p>'
			)
		);
	}

	/**
	 * Remove what the plugin created (SPEC §14), keeping data when "Keep data" is on. On a network it walks
	 * the sites 100 at a time; each site reads its own "Keep data".
	 */
	public static function uninstall(): void {
		if ( ! is_multisite() ) {
			self::uninstall_site();
			return;
		}
		$offset = 0;
		do {
			$ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => self::SITES_PER_PAGE,
					'offset' => $offset,
				)
			);
			foreach ( $ids as $id ) {
				switch_to_blog( (int) $id );
				self::uninstall_site();
				restore_current_blog();
			}
			$offset += self::SITES_PER_PAGE;
			$full    = count( $ids ) === self::SITES_PER_PAGE;
		} while ( $full );
	}

	/**
	 * The uninstall work for the current site.
	 */
	private static function uninstall_site(): void {
		$keep = (bool) get_option( self::KEEP_OPTION, false );

		foreach ( self::CRON_HOOKS as $hook ) {
			wp_unschedule_hook( $hook );
		}
		self::delete_scheduled_actions();
		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}
		if ( $keep ) {
			return;
		}
		foreach ( self::KEPT_OPTIONS as $option ) {
			delete_option( $option );
		}
		foreach ( self::META_KEYS as $key ) {
			delete_post_meta_by_key( $key );
		}
		self::delete_hpos_meta();
	}

	/**
	 * Delete our Action Scheduler actions, of every status (an empty `status` is no filter: the default, passed
	 * so a change of default cannot leave completed or failed actions behind), and then our group, so nothing
	 * with our prefix stays behind (QUALITY §3.1). Action Scheduler has no call to delete a group, so its one
	 * row goes with a prepared delete on its slug, and only when no action of ours is left (bounded: 100 at a time, 100 times).
	 * Without Action Scheduler loaded there is nothing to ask, and nothing is touched.
	 */
	private static function delete_scheduled_actions(): void {
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! class_exists( 'ActionScheduler' ) || ! did_action( 'action_scheduler_init' ) ) {
			return;
		}
		for ( $page = 0; $page < 100; $page++ ) {
			$ids = as_get_scheduled_actions(
				array(
					'group'    => 'perfguard',
					'status'   => '',
					'per_page' => 100,
				),
				'ids'
			);
			if ( ! $ids ) {
				global $wpdb;
				$wpdb->delete( $wpdb->prefix . 'actionscheduler_groups', array( 'slug' => 'perfguard' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Action Scheduler cannot delete a group.
				return;
			}
			foreach ( $ids as $id ) {
				\ActionScheduler::store()->delete_action( (string) $id );
			}
		}
	}

	/**
	 * Delete our rows from the HPOS order meta table, when it exists (WooCommerce may be inactive), 10,000 at
	 * a time (SPEC §14), then drop WooCommerce's cached order data, which the direct delete leaves stale.
	 */
	private static function delete_hpos_meta(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'wc_orders_meta';
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a one-off lookup at uninstall.
			return;
		}
		$marks = implode( ', ', array_fill( 0, count( self::META_KEYS ), '%s' ) );
		$args  = array_merge( array( $table ), self::META_KEYS, array( self::BATCH ) );
		do {
			// %i quotes the computed table name; the keys and the limit are prepared.
			$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE meta_key IN ({$marks}) LIMIT %d", $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- uninstall's direct delete (SPEC §14).
		} while ( self::BATCH === $deleted );

		// Never wp_cache_flush(): it would empty other plugins' caches (SPEC §15 question 5).
		if ( wp_cache_supports( 'flush_group' ) ) {
			foreach ( self::ORDER_CACHE_GROUPS as $group ) {
				wp_cache_flush_group( $group );
			}
		}
	}

	/**
	 * The WooCommerce version, or null when it is not loaded.
	 */
	private static function wc_version(): ?string {
		if ( false !== self::$wc_version_stub ) {
			return self::$wc_version_stub;
		}
		return defined( 'WC_VERSION' ) ? WC_VERSION : null;
	}
}
