<?php
/**
 * AnalyticsReport: SPEC §8 F11, the menu item and the script.
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests\Admin;

use Performant\DropshippingGuard\Admin\AnalyticsReport;
use WP_UnitTestCase;

/**
 * Covers the registration half of src/Admin/AnalyticsReport.php.
 */
class AnalyticsReportTest extends WP_UnitTestCase {

	private const SCREEN = 'woocommerce_page_wc-admin';

	public function set_up() {
		parent::set_up();
		\WC_Install::create_roles();
		wp_roles()->for_site();
		delete_option( 'woocommerce_analytics_enabled' );
		wp_dequeue_script( 'perfguard-analytics' );
		wp_deregister_script( 'perfguard-analytics' );
	}

	public function tear_down() {
		delete_option( 'woocommerce_analytics_enabled' );
		wp_dequeue_script( 'perfguard-analytics' );
		wp_deregister_script( 'perfguard-analytics' );
		parent::tear_down();
	}

	private function as_role( string $role ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
	}

	private function paths(): array {
		return wp_list_pluck( (array) AnalyticsReport::menu_items( array() ), 'path' );
	}

	public function test_administrator_gets_the_menu_item_and_the_script_on_analytics(): void {
		$this->as_role( 'administrator' );
		$this->assertSame( array( '/analytics/perfguard-margin' ), $this->paths() );
		AnalyticsReport::enqueue( self::SCREEN );
		$this->assertTrue( wp_script_is( 'perfguard-analytics', 'enqueued' ) );
		$deps = wp_scripts()->registered['perfguard-analytics']->deps;
		$this->assertContains( 'wc-components', $deps );
		$this->assertContains( 'wc-date', $deps );
	}

	public function test_subscriber_gets_neither(): void {
		$this->as_role( 'subscriber' );
		$this->assertSame( array(), $this->paths() );
		AnalyticsReport::enqueue( self::SCREEN );
		$this->assertFalse( wp_script_is( 'perfguard-analytics', 'enqueued' ) );
	}

	/**
	 * No script on a screen other than Analytics.
	 *
	 * @dataProvider other_screens
	 * @param string $hook Screen hook suffix.
	 */
	public function test_no_script_on_another_screen( string $hook ): void {
		$this->as_role( 'administrator' );
		AnalyticsReport::enqueue( $hook );
		$this->assertFalse( wp_script_is( 'perfguard-analytics', 'enqueued' ) );
	}

	public function other_screens(): array {
		return array(
			'our screen'    => array( 'woocommerce_page_perfguard' ),
			'products list' => array( 'edit.php' ),
			'dashboard'     => array( 'index.php' ),
		);
	}

	public function test_nothing_is_added_when_analytics_is_off(): void {
		$this->as_role( 'administrator' );
		update_option( 'woocommerce_analytics_enabled', 'no' );
		$this->assertSame( array(), $this->paths() );
		AnalyticsReport::enqueue( self::SCREEN );
		$this->assertFalse( wp_script_is( 'perfguard-analytics', 'enqueued' ) );
	}

	public function test_a_filter_value_that_is_not_a_list_passes_through(): void {
		$this->as_role( 'administrator' );
		$this->assertSame( 'x', AnalyticsReport::menu_items( 'x' ) );
	}
}
