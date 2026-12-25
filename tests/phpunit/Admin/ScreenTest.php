<?php
/**
 * Screen: SPEC §8 F5 shell, menu and assets.
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests\Admin;

use Performant\DropshippingGuard\Admin\Screen;
use Performant\DropshippingGuard\Jobs\CheckJob;
use Performant\DropshippingGuard\Plugin;
use Performant\DropshippingGuard\Rest;
use Performant\DropshippingGuard\Settings;
use Performant\DropshippingGuard\Status;
use WP_UnitTestCase;

/**
 * Covers src/Admin/Screen.php.
 */
class ScreenTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		\WC_Install::create_roles();
		wp_roles()->for_site();
		$this->cogs( true );
		delete_option( CheckJob::STATE );
		delete_option( Settings::OPTION );
		Status::reset();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
	}

	public function tear_down() {
		CheckJob::cancel();
		$this->cogs( true );
		Status::reset();
		unset( $_GET['tab'] );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	private function cogs( bool $on ): void {
		wc_get_container()->get( \Automattic\WooCommerce\Internal\Features\FeaturesController::class )->change_feature_enable( 'cost_of_goods_sold', $on );
	}

	private function render( string $tab = '' ): string {
		if ( '' !== $tab ) {
			$_GET['tab'] = $tab;
		}
		ob_start();
		Screen::render();
		return (string) ob_get_clean();
	}

	public function test_manager_gets_the_submenu_and_subscriber_does_not(): void {
		global $submenu, $menu;
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );
		$menu    = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		add_menu_page( 'WooCommerce', 'WooCommerce', 'read', 'woocommerce', '__return_null' );
		Screen::add_menu();
		$slugs = wp_list_pluck( $submenu['woocommerce'] ?? array(), 2 );
		$this->assertContains( 'performant-dropshipping-guard', $slugs );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertFalse( current_user_can( Rest::capability() ) );
	}

	public function test_header_class_follows_status_and_tabs_show(): void {
		$this->cogs( false );
		$html = $this->render();
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( 'tab=products', $html );
		$this->assertStringContainsString( 'tab=settings', $html );
		$this->assertStringNotContainsString( 'data-perfguard-progress', $html );

		$this->cogs( true );
		Status::reset();
		$this->assertStringContainsString( 'notice-info', $this->render() );
	}

	public function test_progress_line_only_while_a_check_runs(): void {
		\GuardLab::store();
		\GuardLab::products();
		$this->assertStringNotContainsString( 'data-perfguard-progress', $this->render() );
		CheckJob::request_full();
		$this->assertStringContainsString( 'Checking products:', $this->render() );
		CheckJob::cancel();
		\GuardLab::teardown();
	}

	/**
	 * The unit tests call the callbacks directly, so only this one notices a missing boot hook.
	 */
	public function test_boot_hooks_the_menu_and_the_assets(): void {
		// register() hooks only in the admin.
		set_current_screen( 'dashboard' );
		remove_action( 'admin_menu', array( Screen::class, 'add_menu' ), 60 );
		remove_action( 'admin_enqueue_scripts', array( Screen::class, 'enqueue' ) );
		( new \ReflectionProperty( Plugin::class, 'booted' ) )->setValue( null, false );

		Plugin::boot();

		$this->assertNotFalse( has_action( 'admin_menu', array( Screen::class, 'add_menu' ) ) );
		$this->assertNotFalse( has_action( 'admin_enqueue_scripts', array( Screen::class, 'enqueue' ) ) );
	}

	public function test_assets_load_only_on_our_screen(): void {
		Screen::add_menu();
		$hook = get_plugin_page_hookname( Screen::SLUG, 'woocommerce' );
		foreach ( array( 'index.php', 'edit.php', 'edit.php?post_type=product' ) as $other ) {
			Screen::enqueue( $other );
			$this->assertFalse( wp_script_is( 'perfguard-admin', 'enqueued' ), $other );
		}
		Screen::enqueue( $hook );
		$this->assertTrue( wp_script_is( 'perfguard-admin', 'enqueued' ) );
		$this->assertTrue( wp_style_is( 'perfguard-admin', 'enqueued' ) );
	}

	public function test_settings_tab_stays_within_the_query_budget(): void {
		$queries = 0;
		$count   = static function ( $q ) use ( &$queries ) {
			++$queries;
			return $q;
		};
		add_filter( 'query', $count );
		$html = $this->render( 'settings' );
		remove_filter( 'query', $count );
		$this->assertStringContainsString( 'Minimum margin (%)', $html );
		$this->assertStringContainsString( 'Keep data when the plugin is deleted', $html );
		// Zero would mean the counter saw nothing, so the budget could not fail.
		$this->assertGreaterThan( 0, $queries );
		$this->assertLessThanOrEqual( 10, $queries );
	}

	public function test_assets_stay_within_their_size_budgets(): void {
		$dir = dirname( __DIR__, 3 ) . '/assets/';
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertLessThanOrEqual( 4096, strlen( (string) gzencode( (string) file_get_contents( $dir . 'admin.js' ) ) ) );
		$this->assertLessThanOrEqual( 2048, strlen( (string) gzencode( (string) file_get_contents( $dir . 'admin.css' ) ) ) );
		// phpcs:enable
	}
}
