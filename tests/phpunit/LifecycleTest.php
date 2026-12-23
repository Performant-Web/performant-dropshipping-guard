<?php
/**
 * Lifecycle: requirement check, schema version, deactivation and uninstall.
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests;

use Performant\DropshippingGuard\Lifecycle;
use Performant\DropshippingGuard\Requirements;
use WP_UnitTestCase;

/**
 * Covers Lifecycle.
 */
class LifecycleTest extends WP_UnitTestCase {

	private const OPTIONS = array( 'perfguard_settings', 'perfguard_keep_data', 'perfguard_version', 'perfguard_state', 'perfguard_pending', 'perfguard_events', 'perfguard_jobs', 'perfguard_joblock_check' );
	private const META    = array( '_perfguard_status', '_perfguard_price_ex', '_perfguard_cost', '_perfguard_margin_pct', '_perfguard_sort', '_perfguard_revenue', '_perfguard_margin', '_perfguard_checked', '_perfguard_reviewed' );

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
