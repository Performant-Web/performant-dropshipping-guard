<?php
/**
 * Copy diagnostics and Site Health info: SPEC §8 F5, CORE C8.
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests;

use Performant\DropshippingGuard\Admin\Screen;
use Performant\DropshippingGuard\Core\Events;
use Performant\DropshippingGuard\Jobs\CheckJob;
use Performant\DropshippingGuard\OrderChecker;
use Performant\DropshippingGuard\Settings;
use Performant\DropshippingGuard\Status;
use WP_UnitTestCase;

/**
 * Covers the diagnostics in src/Status.php and the foot in src/Admin/Screen.php.
 */
class DiagnosticsTest extends WP_UnitTestCase {

	/**
	 * Lab order IDs by name.
	 *
	 * @var array<string,int>
	 */
	private array $orders = array();

	public function set_up() {
		parent::set_up();
		\WC_Install::create_roles();
		wp_roles()->for_site();
		foreach ( wc_get_orders( array( 'limit' => -1 ) ) as $left ) {
			$left->delete( true );
		}
		\GuardLab::store();
		\GuardLab::products();
		$this->orders = \GuardOrders::orders();
		$this->cogs( true );
		delete_option( CheckJob::STATE );
		Events::clear();
		Status::reset();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
	}

	public function tear_down() {
		$this->cogs( true );
		\GuardOrders::teardown();
		\GuardLab::teardown();
		Status::reset();
		unset( $_GET['tab'], $_GET['diagnostics'] );
		parent::tear_down();
	}

	private function cogs( bool $on ): void {
		wc_get_container()->get( \Automattic\WooCommerce\Internal\Features\FeaturesController::class )->change_feature_enable( 'cost_of_goods_sold', $on );
	}

	private function checked(): void {
		\Performant\DropshippingGuard\Cli::run_check( null );
		foreach ( array( 'A below cost', 'B under min', 'C ok' ) as $name ) {
			$order = wc_get_order( $this->orders[ $name ] );
			$order->set_status( 'processing' );
			$order->save();
			OrderChecker::check( wc_get_order( $this->orders[ $name ] ) );
		}
		Status::reset();
	}

	public function test_labels_and_counts(): void {
		$this->checked();
		$d = Status::diagnostics();
		$this->assertSame(
			array( 'Plugin', 'WordPress', 'PHP', 'Database', 'Web server', 'Site', 'Multisite', 'WooCommerce', 'Cost of Goods Sold', 'Prices entered with tax', 'Decimals', 'Minimum margin', 'Daily check', 'Keep data', 'Shipping counted', 'Fees counted', 'Extra cost rules', 'Currency rates', 'List columns', 'Products per status', 'Orders per status', 'Last full check', 'Checked', 'Skipped', 'Error', 'Job', 'Job runner', 'Next daily check', 'Active plugins', 'Theme', 'Status header' ),
			array_keys( $d )
		);
		$this->assertStringContainsString( 'below_cost: 2', $d['Products per status'] );
		$this->assertStringContainsString( 'under_min: 1', $d['Products per status'] );
		$this->assertStringContainsString( 'sale_below_cost: 1', $d['Products per status'] );
		$this->assertStringContainsString( 'no_cost: 1', $d['Products per status'] );
		$this->assertStringContainsString( 'below_cost: 1', $d['Orders per status'] );
		$this->assertStringContainsString( 'under_min: 1', $d['Orders per status'] );
		$this->assertStringContainsString( 'ok: 1', $d['Orders per status'] );
		$this->assertSame( 'on', $d['Cost of Goods Sold'] );
		$this->cogs( false );
		$this->assertSame( 'off', Status::diagnostics()['Cost of Goods Sold'] );
	}

	public function test_v02_settings_lines_hold_no_rate_value(): void {
		$d = Status::diagnostics();
		$this->assertSame( array( 'off', 'off', '0', 'none', 'on' ), array( $d['Shipping counted'], $d['Fees counted'], $d['Extra cost rules'], $d['Currency rates'], $d['List columns'] ) );
		$saved = Settings::save(
			array(
				'ship_in'     => true,
				'columns'     => false,
				'extra_rules' => array(
					array(
						'scope'   => 'all',
						'percent' => '2.9',
					),
				),
				'rates'       => array( 'EUR' => '1.4567' ),
			)
		);
		$this->assertNotWPError( $saved );
		$d = Status::diagnostics();
		$this->assertSame( array( 'on', 'off', '1', 'EUR', 'off' ), array( $d['Shipping counted'], $d['Fees counted'], $d['Extra cost rules'], $d['Currency rates'], $d['List columns'] ) );
		$this->assertStringNotContainsString( '1.4567', Status::diagnostics_text() );
	}

	public function test_text_holds_nothing_about_a_customer(): void {
		$order = wc_get_order( $this->orders['A below cost'] );
		$order->set_billing_email( 'jane.buyer@example.org' );
		$order->set_billing_first_name( 'Janette' );
		$order->set_billing_address_1( '12 Hidden Lane' );
		$order->save();
		Events::failure( 'order_check_error', array( 'order' => $this->orders['A below cost'] ) );
		$text = Status::diagnostics_text();
		foreach ( array( 'jane.buyer', 'Janette', 'Hidden Lane' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $text );
		}
		$this->assertStringContainsString( 'Log (last 20 lines):', $text );
		preg_match_all( '#https?://[^\s,]+#', $text, $m );
		$home = wp_parse_url( home_url() );
		foreach ( $m[0] as $url ) {
			$this->assertSame( $home['scheme'] . '://' . $home['host'], $url );
		}
	}

	public function test_foot_builds_the_block_only_on_request(): void {
		$_GET['tab'] = 'settings';
		$queries     = 0;
		$count       = static function ( $q ) use ( &$queries ) {
			++$queries;
			return $q;
		};
		add_filter( 'query', $count );
		ob_start();
		Screen::render();
		$plain = (string) ob_get_clean();
		remove_filter( 'query', $count );
		$this->assertLessThanOrEqual( 10, $queries );
		$this->assertStringNotContainsString( 'textarea', $plain );
		$this->assertStringContainsString( 'diagnostics=1#perfguard-diagnostics', $plain );

		$_GET['diagnostics'] = '1';
		ob_start();
		Screen::render();
		$full = (string) ob_get_clean();
		$this->assertStringContainsString( '<label for="perfguard-diagnostics">', $full );
		$this->assertStringContainsString( '<textarea id="perfguard-diagnostics"', $full );
		$this->assertStringContainsString( esc_textarea( 'Cost of Goods Sold: on' ), $full );
	}

	public function test_site_health_section(): void {
		$info = apply_filters( 'debug_information', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own hook.
		$this->assertArrayHasKey( 'performant-dropshipping-guard', $info );
		$fields = $info['performant-dropshipping-guard']['fields'];
		$labels = array_column( $fields, 'label' );
		$this->assertSame( array_merge( array_keys( Status::diagnostics() ), array( 'Recent log' ) ), $labels );
	}
}
