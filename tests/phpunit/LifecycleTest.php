<?php
/**
 * Lifecycle: requirement check, schema version, deactivation and uninstall.
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests;

use Performant\DropshippingGuard\Lifecycle;
use Performant\DropshippingGuard\Requirements;
use Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer;
use WP_UnitTestCase;

/**
 * Covers Lifecycle.
 */
class LifecycleTest extends WP_UnitTestCase {

	private const PER_PAGE = array( 'perfguard_products_per_page', 'perfguard_orders_per_page' );

	private const OPTIONS = array( 'perfguard_settings', 'perfguard_keep_data', 'perfguard_version', 'perfguard_state', 'perfguard_pending', 'perfguard_events', 'perfguard_jobs', 'perfguard_joblock_check' );
	private const META    = array( '_perfguard_status', '_perfguard_price_ex', '_perfguard_cost', '_perfguard_margin_pct', '_perfguard_sort', '_perfguard_revenue', '_perfguard_margin', '_perfguard_checked', '_perfguard_reviewed', '_perfguard_extra_order' );

	public function tear_down() {
		Lifecycle::stub_wc_version( false );
		parent::tear_down();
	}

	public function test_unmet_woocommerce_registers_only_the_notice() {
		Lifecycle::stub_wc_version( '10.2.0' );
		remove_all_actions( 'before_woocommerce_init' );
		remove_all_actions( 'admin_init' );
		$this->assertFalse( Lifecycle::boot() );
		$this->assertNotFalse( has_action( 'admin_notices', array( Requirements::class, 'render_notice' ) ) );
		$this->assertFalse( has_action( 'before_woocommerce_init', array( Lifecycle::class, 'declare_compatibility' ) ) );
		$this->assertFalse( has_action( 'admin_init', array( Lifecycle::class, 'add_privacy_text' ) ) );
	}

	public function test_supported_woocommerce_registers_the_declarations() {
		Lifecycle::stub_wc_version( '10.3.0' );
		$this->assertTrue( Lifecycle::boot() );
		$this->assertNotFalse( has_action( 'before_woocommerce_init', array( Lifecycle::class, 'declare_compatibility' ) ) );
	}

	public function test_activate_writes_the_schema_version_once_without_requests() {
		Lifecycle::stub_wc_version( '10.3.0' );
		delete_option( 'perfguard_version' );
		$requests = 0;
		add_filter(
			'pre_http_request',
			static function ( $pre ) use ( &$requests ) {
				++$requests;
				return $pre;
			}
		);
		Lifecycle::activate();
		$this->assertSame( '1', get_option( 'perfguard_version' ) );
		$this->assertArrayHasKey( 'perfguard_version', wp_load_alloptions() );
		update_option( 'perfguard_version', '1' );
		Lifecycle::activate();
		$this->assertSame( '1', get_option( 'perfguard_version' ) );
		$this->assertSame( 0, $requests );
	}

	public function test_activate_writes_nothing_when_woocommerce_is_unmet() {
		Lifecycle::stub_wc_version( null );
		delete_option( 'perfguard_version' );
		Lifecycle::activate();
		$this->assertFalse( get_option( 'perfguard_version' ) );
	}

	public function test_current_version_costs_no_query() {
		global $wpdb;
		update_option( 'perfguard_version', '1' );
		wp_load_alloptions();
		$before = $wpdb->num_queries;
		Lifecycle::maybe_upgrade();
		$this->assertSame( $before, $wpdb->num_queries );
	}

	public function test_deactivate_keeps_everything() {
		$id = self::factory()->post->create();
		$this->seed( $id );
		Lifecycle::deactivate();
		$this->assertSeeded( $id, true );
	}

	public function test_deactivate_unschedules_the_daily_check_and_keeps_its_options(): void {
		Lifecycle::stub_wc_version( '10.3.0' );
		Lifecycle::activate();
		update_option( 'perfguard_settings', array( 'daily' => true ) );
		$this->assertNotFalse( wp_next_scheduled( 'perfguard_daily_check' ) );

		Lifecycle::deactivate();

		$this->assertFalse( wp_next_scheduled( 'perfguard_daily_check' ) );
		$this->assertSame( array( 'daily' => true ), get_option( 'perfguard_settings' ) );
		$this->assertSame( '1', get_option( 'perfguard_version' ) );
	}

	public function test_maybe_setup_sets_the_site_up_once_and_upgrade_does_not(): void {
		Lifecycle::stub_wc_version( '10.3.0' );
		delete_option( 'perfguard_version' );
		delete_option( 'perfguard_settings' );
		wp_clear_scheduled_hook( 'perfguard_daily_check' );
		wc_get_container()->get( \Automattic\WooCommerce\Internal\Features\FeaturesController::class )->change_feature_enable( 'cost_of_goods_sold', true );

		Lifecycle::maybe_upgrade();
		$this->assertFalse( get_option( 'perfguard_version' ) );

		Lifecycle::maybe_setup();
		$this->assertSame( '1', get_option( 'perfguard_version' ) );
		$settings = get_option( 'perfguard_settings' );
		$this->assertIsArray( $settings );
		$this->assertNotFalse( wp_next_scheduled( 'perfguard_daily_check' ) );
		$progress = \Performant\DropshippingGuard\Jobs\CheckJob::progress();
		$this->assertSame( 'full', $progress['kind'] ?? null );

		Lifecycle::maybe_setup();
		$this->assertSame( $settings, get_option( 'perfguard_settings' ) );
		$this->assertCount( 1, array_filter( (array) _get_cron_array(), static fn( $e ) => isset( $e['perfguard_daily_check'] ) ) );
	}

	public function test_uninstall_removes_everything() {
		$id = self::factory()->post->create();
		$this->seed( $id );
		wp_schedule_event( time() + 3600, 'daily', 'perfguard_job_check' );
		wp_schedule_event( time() + 3600, 'daily', 'perfguard_daily_check' );
		Lifecycle::uninstall();
		$this->assertSeeded( $id, false );
		$this->assertFalse( wp_next_scheduled( 'perfguard_job_check' ) );
		$this->assertFalse( wp_next_scheduled( 'perfguard_daily_check' ) );
	}

	public function test_uninstall_deletes_the_per_page_user_meta_of_every_user(): void {
		$users = $this->seed_per_page();
		Lifecycle::uninstall();
		foreach ( $users as $user ) {
			foreach ( self::PER_PAGE as $key ) {
				$this->assertFalse( metadata_exists( 'user', $user, $key ), $key );
			}
		}
	}

	public function test_uninstall_with_keep_data_keeps_the_per_page_user_meta(): void {
		$users = $this->seed_per_page();
		update_option( 'perfguard_keep_data', '1' );
		Lifecycle::uninstall();
		foreach ( $users as $user ) {
			foreach ( self::PER_PAGE as $key ) {
				$this->assertSame( '50', get_user_meta( $user, $key, true ), $key );
			}
		}
	}

	/**
	 * Two users with both row counts saved, as core's set_screen_options() saves them: under the bare key.
	 *
	 * @return int[] The user ids.
	 */
	private function seed_per_page(): array {
		$users = array( self::factory()->user->create(), self::factory()->user->create() );
		foreach ( $users as $user ) {
			foreach ( self::PER_PAGE as $key ) {
				update_user_meta( $user, $key, 50 );
			}
		}
		return $users;
	}

	public function test_uninstall_deletes_our_scheduled_actions_and_our_group(): void {
		global $wpdb;
		if ( ! function_exists( 'as_enqueue_async_action' ) || ! did_action( 'action_scheduler_init' ) ) {
			$this->markTestSkipped( 'Action Scheduler is not initialised in this run.' );
		}
		as_enqueue_async_action( 'perfguard_job_check', array(), 'perfguard' );
		as_enqueue_async_action( 'other_plugin_hook', array(), 'other_plugin' );
		$groups = $wpdb->prefix . 'actionscheduler_groups';
		$this->assertSame( 'perfguard', $wpdb->get_var( "SELECT slug FROM {$groups} WHERE slug = 'perfguard'" ) ); // phpcs:ignore WordPress.DB

		Lifecycle::uninstall();

		$this->assertNull( $wpdb->get_var( "SELECT slug FROM {$groups} WHERE slug = 'perfguard'" ), 'our group is gone' ); // phpcs:ignore WordPress.DB
		$this->assertNotEmpty( as_get_scheduled_actions( array( 'group' => 'other_plugin' ), 'ids' ), 'another plugin\'s action stays' );
	}

	public function test_uninstall_deletes_our_actions_of_every_status_and_our_group(): void {
		$this->assert_uninstall_deletes_every_status( false );
	}

	public function test_uninstall_with_keep_data_still_deletes_our_actions_of_every_status(): void {
		$this->assert_uninstall_deletes_every_status( true );
	}

	/**
	 * One pending, one complete and one failed action in our group, one in another plugin's group: uninstall
	 * leaves none of ours and not our group row, whether or not "Keep data" is ticked (SPEC §14).
	 *
	 * @param bool $keep_data Whether "Keep data" is ticked.
	 */
	private function assert_uninstall_deletes_every_status( bool $keep_data ): void {
		global $wpdb;
		if ( ! function_exists( 'as_schedule_single_action' ) || ! did_action( 'action_scheduler_init' ) ) {
			$this->markTestSkipped( 'Action Scheduler is not initialised in this run.' );
		}
		$store   = \ActionScheduler::store();
		$pending = as_schedule_single_action( time() + 3600, 'perfguard_job_check', array( 'pending' ), 'perfguard' );
		$done    = as_schedule_single_action( time() + 3600, 'perfguard_job_check', array( 'complete' ), 'perfguard' );
		$failed  = as_schedule_single_action( time() + 3600, 'perfguard_job_check', array( 'failed' ), 'perfguard' );
		$other   = as_schedule_single_action( time() + 3600, 'other_plugin_hook', array(), 'other_plugin' );
		$store->mark_complete( $done );
		$store->mark_failure( $failed );
		$this->assertSame( \ActionScheduler_Store::STATUS_COMPLETE, $store->get_status( $done ) );
		$this->assertSame( \ActionScheduler_Store::STATUS_FAILED, $store->get_status( $failed ) );
		if ( $keep_data ) {
			update_option( 'perfguard_keep_data', '1' );
		}

		Lifecycle::uninstall();

		$actions = $wpdb->prefix . 'actionscheduler_actions';
		$groups  = $wpdb->prefix . 'actionscheduler_groups';
		foreach ( array( $pending, $done, $failed ) as $id ) {
			$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SELECT action_id FROM %i WHERE action_id = %d', $actions, $id ) ), "our action {$id} is gone" ); // phpcs:ignore WordPress.DB
		}
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SELECT slug FROM %i WHERE slug = %s', $groups, 'perfguard' ) ), 'our group is gone' ); // phpcs:ignore WordPress.DB
		$this->assertSame( (string) $other, $wpdb->get_var( $wpdb->prepare( 'SELECT action_id FROM %i WHERE action_id = %d', $actions, $other ) ), 'another plugin\'s action stays' ); // phpcs:ignore WordPress.DB
	}

	public function test_uninstall_with_keep_data_keeps_settings_and_meta() {
		$id = self::factory()->post->create();
		$this->seed( $id );
		update_option( 'perfguard_keep_data', '1' );
		Lifecycle::uninstall();
		foreach ( array( 'perfguard_settings', 'perfguard_version', 'perfguard_events' ) as $option ) {
			$this->assertNotFalse( get_option( $option ), $option );
		}
		foreach ( array( 'perfguard_state', 'perfguard_pending', 'perfguard_jobs', 'perfguard_keep_data', 'perfguard_joblock_check' ) as $option ) {
			$this->assertFalse( get_option( $option ), $option );
		}
		foreach ( self::META as $key ) {
			$this->assertSame( 'x', get_post_meta( $id, $key, true ), $key );
		}
	}

	public function test_declare_compatibility_declares_both_features() {
		if ( ! class_exists( \Automattic\WooCommerce\Internal\Features\FeaturesController::class ) || ! function_exists( 'wc_get_container' ) ) {
			$this->markTestSkipped( 'WooCommerce is not loaded.' );
		}
		Lifecycle::stub_wc_version( '10.3.0' );
		Lifecycle::boot();
		do_action( 'before_woocommerce_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hook, fired to run the declaration.
		$controller = wc_get_container()->get( \Automattic\WooCommerce\Internal\Features\FeaturesController::class );
		$basename   = plugin_basename( PERFGUARD_FILE );
		foreach ( array( 'custom_order_tables', 'cart_checkout_blocks' ) as $feature ) {
			$this->assertContains( $basename, $controller->get_compatible_plugins_for_feature( $feature )['compatible'], $feature );
		}
	}

	public function test_uninstall_deletes_our_hpos_meta_and_only_ours(): void {
		$table = $this->hpos_table();
		$this->insert_meta( $table, 1, self::META );
		$this->insert_meta( $table, 2, array_merge( self::META, array( '_other_key' ) ) );
		Lifecycle::uninstall();
		$this->assertSame( array( '_other_key' => 1 ), $this->meta_counts( $table ) );
	}

	public function test_uninstall_deletes_hpos_meta_in_batches_of_10000(): void {
		global $wpdb;
		$table = $this->hpos_table();
		$wpdb->query( "INSERT INTO {$table} (order_id, meta_key, meta_value) SELECT 1, '_perfguard_status', 'x' FROM (SELECT 1 FROM {$wpdb->options} LIMIT 1) a" ); // phpcs:ignore WordPress.DB
		$rows = 1;
		while ( $rows < 10001 ) {
			$take = min( $rows, 10001 - $rows );
			$wpdb->query( "INSERT INTO {$table} (order_id, meta_key, meta_value) SELECT order_id + {$rows}, meta_key, meta_value FROM {$table} LIMIT {$take}" ); // phpcs:ignore WordPress.DB
			$rows += $take;
		}
		$this->assertSame( 10001, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) ); // phpcs:ignore WordPress.DB
		$log = array();
		$spy = static function ( $sql ) use ( &$log ) {
			$log[] = $sql;
			return $sql;
		};
		add_filter( 'query', $spy );
		Lifecycle::uninstall();
		remove_filter( 'query', $spy );
		$deletes = array_filter(
			$log,
			static function ( $sql ) use ( $table ) {
				return 0 === strpos( $sql, 'DELETE FROM `' . $table . '`' );
			}
		);
		$this->assertCount( 2, $deletes );
		$this->assertSame( array(), $this->meta_counts( $table ) );
	}

	public function test_uninstall_without_the_hpos_table_still_removes_the_rest(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'wc_orders_meta';
		$this->create_real_tables();
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB
		add_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$id = self::factory()->post->create();
		$this->seed( $id );
		$wpdb->save_queries = true;
		$wpdb->queries      = array();
		Lifecycle::uninstall();
		$wpdb->save_queries = false;
		foreach ( (array) $wpdb->queries as $q ) {
			$this->assertStringNotContainsString( 'DELETE FROM `' . $table . '`', $q[0] );
		}
		$this->assertSeeded( $id, false );
		$this->create_real_tables();
	}

	public function test_uninstall_with_keep_data_keeps_hpos_meta(): void {
		$table = $this->hpos_table();
		$this->insert_meta( $table, 1, self::META );
		update_option( 'perfguard_keep_data', '1' );
		Lifecycle::uninstall();
		$this->assertCount( count( self::META ), $this->meta_counts( $table ) );
	}

	public function test_uninstall_leaves_no_stale_order_meta_in_the_cache(): void {
		$this->hpos_table();
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'yes' );
		update_option( 'woocommerce_custom_orders_table_enabled', 'yes' );
		try {
			$order = wc_create_order();
			$order->update_meta_data( '_perfguard_status', 'below_cost' );
			$order->save();
			$id = $order->get_id();
			$this->assertSame( 'below_cost', wc_get_order( $id )->get_meta( '_perfguard_status' ) ); // Now cached.
			Lifecycle::uninstall();
			$this->assertSame( '', wc_get_order( $id )->get_meta( '_perfguard_status' ) );
		} finally {
			\GuardOrders::teardown();
			update_option( 'woocommerce_custom_orders_table_enabled', 'no' );
			update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		}
	}

	/**
	 * Create the HPOS tables as real tables: the test suite's temporary ones are invisible to SHOW TABLES.
	 */
	private function create_real_tables(): void {
		global $wpdb;
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		foreach ( array( 'wc_orders', 'wc_orders_meta', 'wc_order_addresses', 'wc_order_operational_data' ) as $name ) {
			$wpdb->query( 'DROP TEMPORARY TABLE IF EXISTS ' . $wpdb->prefix . $name ); // phpcs:ignore WordPress.DB
		}
		wc_get_container()->get( DataSynchronizer::class )->create_database_tables();
		add_filter( 'query', array( $this, '_create_temporary_tables' ) );
		add_filter( 'query', array( $this, '_drop_temporary_tables' ) );
	}

	/**
	 * Create the HPOS tables and return the meta table's name, emptied.
	 */
	private function hpos_table(): string {
		global $wpdb;
		if ( ! class_exists( DataSynchronizer::class ) ) {
			$this->markTestSkipped( 'HPOS is not available.' );
		}
		$this->create_real_tables();
		$wpdb->query( 'DELETE FROM ' . $wpdb->prefix . 'wc_orders_meta' ); // phpcs:ignore WordPress.DB
		return $wpdb->prefix . 'wc_orders_meta';
	}

	/**
	 * Insert one row per key.
	 *
	 * @param string   $table    Meta table.
	 * @param int      $order_id Order ID.
	 * @param string[] $keys     Meta keys.
	 */
	private function insert_meta( string $table, int $order_id, array $keys ): void {
		global $wpdb;
		foreach ( $keys as $key ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB
				$table,
				array(
					'order_id'   => $order_id,
					'meta_key'   => $key, // phpcs:ignore WordPress.DB.SlowDBQuery
					'meta_value' => 'x', // phpcs:ignore WordPress.DB.SlowDBQuery
				)
			);
		}
	}

	/**
	 * Count our rows by key.
	 *
	 * @param string $table Meta table.
	 * @return array<string,int> Row count by meta_key.
	 */
	private function meta_counts( string $table ): array {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( "SELECT meta_key, COUNT(*) AS n FROM {$table} GROUP BY meta_key" ) as $row ) { // phpcs:ignore WordPress.DB
			$out[ $row->meta_key ] = (int) $row->n;
		}
		return $out;
	}

	public function test_uninstall_walks_every_site_of_a_network(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$start = get_current_blog_id();
		$sites = array( $start, self::factory()->blog->create(), self::factory()->blog->create() );
		foreach ( $sites as $i => $site ) {
			switch_to_blog( $site );
			$post = self::factory()->post->create();
			$this->seed( $post );
			update_option( 'perfguard_keep_data', 1 === $i ? '1' : '' );
			$posts[ $site ] = $post;
			restore_current_blog();
		}
		$users = $this->seed_per_page();
		Lifecycle::uninstall();
		// User meta is network-wide: one site keeping its data keeps the row counts.
		$this->assertSame( '50', get_user_meta( $users[0], self::PER_PAGE[0], true ) );
		foreach ( $sites as $i => $site ) {
			switch_to_blog( $site );
			if ( 1 === $i ) {
				$this->assertNotFalse( get_option( 'perfguard_settings' ) );
				$this->assertSame( 'x', get_post_meta( $posts[ $site ], '_perfguard_status', true ) );
			} else {
				$this->assertSeeded( $posts[ $site ], false );
			}
			restore_current_blog();
		}
		$this->assertSame( $start, get_current_blog_id() );
	}

	private function seed( int $post_id ): void {
		foreach ( self::OPTIONS as $option ) {
			update_option( $option, 'perfguard_keep_data' === $option ? '' : 'x' );
		}
		foreach ( self::META as $key ) {
			update_post_meta( $post_id, $key, 'x' );
		}
	}

	private function assertSeeded( int $post_id, bool $present ): void {
		foreach ( self::OPTIONS as $option ) {
			$this->assertSame( $present, ( false !== get_option( $option ) ), $option );
		}
		foreach ( self::META as $key ) {
			$this->assertSame( $present, metadata_exists( 'post', $post_id, $key ), $key );
		}
	}
}
