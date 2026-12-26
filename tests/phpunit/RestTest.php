<?php
/**
 * Rest: SPEC §9 routes under performant-guard/v1.
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests;

use Performant\DropshippingGuard\Jobs\CheckJob;
use Performant\DropshippingGuard\Settings;
use Performant\DropshippingGuard\Status;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Covers src/Rest.php.
 */
class RestTest extends WP_UnitTestCase {

	/**
	 * Lab product IDs by name.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	public function set_up() {
		parent::set_up();
		\GuardLab::store();
		$this->ids = \GuardLab::products();
		$this->cogs( true );
		delete_option( Settings::OPTION );
		delete_option( CheckJob::STATE );
		// The test database may hold roles from before WooCommerce's install.
		\WC_Install::create_roles();
		wp_roles()->for_site();
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
	}

	public function tear_down() {
		CheckJob::cancel();
		$this->cogs( true );
		Status::reset();
		\GuardLab::teardown();
		parent::tear_down();
	}

	private function cogs( bool $on ): void {
		wc_get_container()->get( \Automattic\WooCommerce\Internal\Features\FeaturesController::class )->change_feature_enable( 'cost_of_goods_sold', $on );
	}

	private function call( string $method, string $path, array $params = array() ) {
		$request = new WP_REST_Request( $method, '/performant-guard/v1' . $path );
		foreach ( $params as $k => $v ) {
			$request->set_param( $k, $v );
		}
		return rest_do_request( $request );
	}

	private function routes(): array {
		$id = $this->ids['Below cost tee'];
		return array(
			array( 'POST', '/check' ),
			array( 'POST', '/check/cancel' ),
			array( 'POST', "/products/$id/check" ),
			array( 'GET', '/status' ),
			array( 'POST', '/settings' ),
		);
	}

	public function test_subscriber_gets_403_and_logged_out_401(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		foreach ( $this->routes() as $r ) {
			$this->assertSame( 403, $this->call( $r[0], $r[1] )->get_status(), $r[1] );
		}
		wp_set_current_user( 0 );
		foreach ( $this->routes() as $r ) {
			$this->assertSame( 401, $this->call( $r[0], $r[1] )->get_status(), $r[1] );
		}
	}

	public function test_shop_manager_gets_2xx(): void {
		foreach ( $this->routes() as $r ) {
			$status = $this->call( $r[0], $r[1] )->get_status();
			$this->assertGreaterThanOrEqual( 200, $status, $r[1] );
			$this->assertLessThan( 300, $status, $r[1] );
		}
	}

	public function test_invalid_margin_is_400_and_saves_nothing(): void {
		foreach ( array( '95.01', '-1' ) as $bad ) {
			$res  = $this->call( 'POST', '/settings', array( 'min_margin' => $bad ) );
			$data = $res->get_data();
			$this->assertSame( 400, $res->get_status() );
			$this->assertSame( 'perfguard_invalid', $data['code'] );
			$this->assertSame( 'min_margin', $data['data']['field'] );
			$this->assertFalse( get_option( Settings::OPTION ) );
		}
	}

	public function test_valid_rules_save_without_a_check(): void {
		$rule = array(
			'scope'   => 'gateway',
			'id'      => 'stripe',
			'percent' => '2.9',
		);
		$res  = $this->call( 'POST', '/settings', array( 'extra_rules' => array( $rule ) ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( array( 'extra_rules' ), $res->get_data()['changed'] );
		$this->assertFalse( $res->get_data()['check_started'] );
		$this->assertNull( CheckJob::progress() );
		$this->assertCount( 1, $res->get_data()['settings']['extra_rules'] );
	}

	public function test_invalid_rule_names_its_path(): void {
		$ok   = array(
			'scope'   => 'all',
			'percent' => '1',
		);
		$rows = array( $ok, $ok, $ok, array_merge( $ok, array( 'percent' => '100.01' ) ) );
		$res  = $this->call( 'POST', '/settings', array( 'extra_rules' => $rows ) );
		$this->assertSame( 400, $res->get_status() );
		$this->assertSame( 'extra_rules.3.percent', $res->get_data()['data']['field'] );
		$this->assertFalse( get_option( Settings::OPTION ) );
	}

	public function test_margin_change_starts_a_check_and_same_value_does_not(): void {
		$res  = $this->call( 'POST', '/settings', array( 'min_margin' => '20' ) );
		$data = $res->get_data();
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( '20', Settings::get()['min_margin'] );
		$this->assertTrue( $data['check_started'] );
		$this->assertNotNull( CheckJob::progress() );

		CheckJob::cancel();
		$res  = $this->call( 'POST', '/settings', array( 'min_margin' => '20' ) );
		$data = $res->get_data();
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( array(), $data['changed'] );
		$this->assertFalse( $data['check_started'] );
		$this->assertNull( CheckJob::progress() );
	}

	public function test_product_check_not_found_cases(): void {
		foreach ( array( 'Guard variable tee', 'Guard bundle', 'Guard link' ) as $name ) {
			$res = $this->call( 'POST', '/products/' . $this->ids[ $name ] . '/check' );
			$this->assertSame( 404, $res->get_status(), $name );
			$this->assertSame( 'perfguard_not_found', $res->get_data()['code'] );
		}
		$this->assertSame( 404, $this->call( 'POST', '/products/999999999/check' )->get_status() );
	}

	public function test_product_check_writes_and_cogs_off_is_409(): void {
		$id  = $this->ids['Below cost tee'];
		$res = $this->call( 'POST', "/products/$id/check" );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame( 'below_cost', $res->get_data()['status'] );
		$this->assertSame( 'below_cost', get_post_meta( $id, '_perfguard_status', true ) );

		delete_post_meta( $id, '_perfguard_status' );
		$this->cogs( false );
		$res = $this->call( 'POST', "/products/$id/check" );
		$this->assertSame( 409, $res->get_status() );
		$this->assertSame( 'perfguard_cogs_off', $res->get_data()['code'] );
		$this->assertFalse( metadata_exists( 'post', $id, '_perfguard_status' ) );
	}

	public function test_check_and_cancel(): void {
		$this->cogs( false );
		$this->assertSame( 409, $this->call( 'POST', '/check' )->get_status() );
		$this->cogs( true );
		$res = $this->call( 'POST', '/check' );
		$this->assertSame( 200, $res->get_status() );
		$this->assertTrue( $res->get_data()['started'] );
		$this->assertTrue( $this->call( 'POST', '/check/cancel' )->get_data()['cancelled'] );
		$this->assertFalse( $this->call( 'POST', '/check/cancel' )->get_data()['cancelled'] );
	}

	public function test_status_keys(): void {
		$data = $this->call( 'GET', '/status' )->get_data();
		$this->assertArrayHasKey( 'header', $data );
		$this->assertArrayHasKey( 'counts', $data );
		$this->assertArrayHasKey( 'progress', $data );
	}

	public function test_capability_filter(): void {
		add_filter(
			'perfguard_capability',
			static fn() => 'edit_shop_orders'
		);
		$user = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_userdata( $user )->add_cap( 'edit_shop_orders' );
		wp_set_current_user( $user );
		$this->assertSame( 200, $this->call( 'GET', '/status' )->get_status() );
	}
}
