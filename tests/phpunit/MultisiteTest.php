<?php
/**
 * Multisite: first-use setup of a network site and the network deactivation walk (SPEC §11, §14).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests;

use Automattic\WooCommerce\Internal\Features\FeaturesController;
use Performant\DropshippingGuard\Cli;
use Performant\DropshippingGuard\Core\Jobs;
use Performant\DropshippingGuard\Jobs\CheckJob;
use Performant\DropshippingGuard\Lifecycle;
use WP_UnitTestCase;

/**
 * Covers Lifecycle on a network.
 */
class MultisiteTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		Lifecycle::stub_wc_version( '10.3.0' );
		Jobs::use_runner( 'wp-cron' );
		CheckJob::register();
	}

	public function tear_down() {
		Lifecycle::stub_wc_version( false );
		parent::tear_down();
	}

	private function cogs( bool $on ): void {
		wc_get_container()->get( FeaturesController::class )->change_feature_enable( 'cost_of_goods_sold', $on );
	}

	/**
	 * Whether the current site has any of our setup.
	 *
	 * @return array<string,bool>
	 */
	private function state(): array {
		return array(
			'version'  => false !== get_option( 'perfguard_version' ),
			'settings' => false !== get_option( 'perfguard_settings' ),
			'daily'    => false !== wp_next_scheduled( 'perfguard_daily_check' ),
		);
	}

	private function state_of( int $site ): array {
		switch_to_blog( $site );
		$state = $this->state();
		restore_current_blog();
		return $state;
	}

	public function test_network_activation_sets_up_only_the_current_site_and_a_screen_open_sets_up_one_more(): void {
		$none = array(
			'version'  => false,
			'settings' => false,
			'daily'    => false,
		);
		$this->cogs( true );
		Lifecycle::activate( true );
		$this->assertSame( '1', get_option( 'perfguard_version' ) );

		$site2 = self::factory()->blog->create();
		$site3 = self::factory()->blog->create();
		$this->assertSame( $none, $this->state_of( $site2 ) );

		switch_to_blog( $site2 );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		grant_super_admin( $admin );
		\Performant\DropshippingGuard\Admin\Screen::add_menu();
		$hook = get_plugin_page_hookname( \Performant\DropshippingGuard\Admin\Screen::SLUG, 'woocommerce' );
		do_action( "load-{$hook}" ); // phpcs:ignore WordPress.NamingConventions -- WordPress's own load- hook.
		$this->assertTrue( $this->state()['version'] );
		restore_current_blog();

		$this->assertSame(
			array(
				'version'  => true,
				'settings' => true,
				'daily'    => true,
			),
			$this->state_of( $site2 )
		);
		$this->assertSame( $none, $this->state_of( $site3 ) );
	}

	public function test_an_unset_site_ignores_a_product_save(): void {
		$site = self::factory()->blog->create();
		switch_to_blog( $site );
		\GuardLab::store();
		$ids = \GuardLab::products();
		$p   = wc_get_product( $ids['Below cost tee'] );
		$p->set_regular_price( '1.00' );
		$p->save();
		\Performant\DropshippingGuard\Listeners::flush();
		$this->assertSame( '', (string) get_post_meta( $ids['Below cost tee'], '_perfguard_status', true ) );
		$this->assertEmpty( get_post_meta( $ids['Below cost tee'], '_perfguard_price_ex', true ) );
		\GuardLab::teardown();
		restore_current_blog();
	}

	public function test_a_cli_command_sets_an_unset_site_up_first(): void {
		$site = self::factory()->blog->create();
		switch_to_blog( $site );
		$this->assertFalse( get_option( 'perfguard_version' ) );
		Cli::run_products( array() );
		$this->assertSame( '1', get_option( 'perfguard_version' ) );
		restore_current_blog();
	}

	public function test_network_deactivation_stops_every_set_up_site_and_keeps_options(): void {
		$this->cogs( true );
		$sites = array( self::factory()->blog->create(), self::factory()->blog->create() );
		foreach ( $sites as $site ) {
			switch_to_blog( $site );
			$this->cogs( true );
			self::factory()->post->create( array( 'post_type' => 'product' ) );
			Lifecycle::setup_site();
			$this->assertNotFalse( wp_next_scheduled( 'perfguard_daily_check' ) );
			$this->assertNotNull( CheckJob::progress() );
			restore_current_blog();
		}

		Lifecycle::deactivate( true );

		foreach ( $sites as $site ) {
			switch_to_blog( $site );
			$this->assertFalse( wp_next_scheduled( 'perfguard_daily_check' ) );
			$this->assertNull( CheckJob::progress() );
			$this->assertNotFalse( get_option( 'perfguard_settings' ) );
			$this->assertSame( '1', get_option( 'perfguard_version' ) );
			restore_current_blog();
		}
	}

	public function test_a_single_site_deactivation_on_a_network_leaves_the_other_sites_alone(): void {
		$this->cogs( true );
		$sites = array( self::factory()->blog->create(), self::factory()->blog->create() );
		foreach ( $sites as $site ) {
			switch_to_blog( $site );
			$this->cogs( true );
			Lifecycle::setup_site();
			restore_current_blog();
		}

		Lifecycle::deactivate( false );

		foreach ( $sites as $site ) {
			switch_to_blog( $site );
			$this->assertNotFalse( wp_next_scheduled( 'perfguard_daily_check' ) );
			$this->assertNotFalse( get_option( 'perfguard_settings' ) );
			$this->assertSame( '1', get_option( 'perfguard_version' ) );
			restore_current_blog();
		}
	}

	public function test_a_site_without_woocommerce_gets_only_the_notice_and_no_setup(): void {
		$site = self::factory()->blog->create();
		switch_to_blog( $site );
		Lifecycle::stub_wc_version( null );
		remove_all_actions( 'before_woocommerce_init' );
		remove_all_actions( 'admin_init' );
		$this->assertFalse( Lifecycle::boot() );
		$this->assertFalse( has_action( 'before_woocommerce_init', array( Lifecycle::class, 'declare_compatibility' ) ) );
		$this->assertFalse( has_action( 'admin_init', array( Lifecycle::class, 'add_privacy_text' ) ) );
		Lifecycle::maybe_setup();
		$this->assertSame(
			array(
				'version'  => false,
				'settings' => false,
				'daily'    => false,
			),
			$this->state()
		);
		restore_current_blog();
	}
}
