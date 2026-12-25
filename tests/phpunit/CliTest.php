<?php
/**
 * Cli: SPEC §8 F6 outputs and exit codes.
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests;

use Performant\DropshippingGuard\Cli;
use Performant\DropshippingGuard\Core\Events;
use Performant\DropshippingGuard\Core\Jobs;
use Performant\DropshippingGuard\Jobs\CheckJob;
use Performant\DropshippingGuard\Status;
use WP_UnitTestCase;

/**
 * Covers src/Cli.php through its run_*() methods.
 */
class CliTest extends WP_UnitTestCase {

	/**
	 * Lab product IDs by name.
	 *
	 * @var array<string,int>
	 */
	private array $products = array();

	/**
	 * Lab order IDs by name.
	 *
	 * @var array<string,int>
	 */
	private array $orders = array();

	/**
	 * Outside requests seen.
	 *
	 * @var int
	 */
	private int $http = 0;

	public function set_up() {
		parent::set_up();
		foreach ( wc_get_orders( array( 'limit' => -1 ) ) as $left ) {
			$left->delete( true );
		}
		\GuardLab::store();
		$this->products = \GuardLab::products();
		$this->orders   = \GuardOrders::orders();
		$this->cogs( true );
		delete_option( CheckJob::STATE );
		Events::clear();
		Status::reset();
		$this->http = 0;
		add_filter(
			'pre_http_request',
			function ( $pre ) {
				++$this->http;
				return $pre;
			}
		);
	}

	public function tear_down() {
		$this->cogs( true );
		remove_all_filters( 'perfguard_order_line_cost' );
		\GuardOrders::teardown();
		\GuardLab::teardown();
		Status::reset();
		parent::tear_down();
	}

	private function cogs( bool $on ): void {
		wc_get_container()->get( \Automattic\WooCommerce\Internal\Features\FeaturesController::class )->change_feature_enable( 'cost_of_goods_sold', $on );
	}

	private function processing( string $name ): int {
		$id    = $this->orders[ $name ];
		$order = wc_get_order( $id );
		$order->set_status( 'processing' );
		$order->save();
		return $id;
	}

	private function names( array $result ): array {
		return array_column( $result['items'], 'name' );
	}

	public function test_check_with_cogs_off_and_bad_arguments(): void {
		$this->cogs( false );
		$r = Cli::run_check( null );
		$this->assertSame( 1, $r['code'] );
		$this->assertStringContainsString( 'Cost of Goods Sold is off', $r['messages'][0] );
		$this->assertSame( 1, Cli::run_check( $this->products['Below cost tee'] )['code'] );
		$this->cogs( true );

		$r = Cli::run_products( array( 'status' => 'nope' ) );
		$this->assertSame( 2, $r['code'] );
		foreach ( array( 'no_cost', 'below_cost', 'sale_below_cost', 'under_min', 'ok' ) as $slug ) {
			$this->assertStringContainsString( $slug, $r['messages'][0] );
		}
		$this->assertSame( 2, Cli::run_products( array( 'format' => 'xml' ) )['code'] );
		$this->assertSame( 2, Cli::run_orders( array( 'status' => 'nope' ) )['code'] );
		$this->assertSame( 2, Cli::run_orders( array( 'format' => 'xml' ) )['code'] );
	}

	public function test_check_order_with_cogs_off_exits_1(): void {
		$id = $this->processing( 'A below cost' );
		$this->cogs( false );
		$this->assertSame( 1, Cli::run_check_order( (string) $id )['code'] );
	}

	public function test_check_product_without_a_value_exits_2(): void {
		foreach ( array( true, '', '0', 'abc' ) as $value ) {
			$this->assertSame( 2, Cli::run_check_args( array( 'product' => $value ) )['code'], wp_json_encode( $value ) );
		}
	}

	public function test_orders_same_date_newest_id_first(): void {
		$ids  = array_values( $this->orders );
		$when = new \WC_DateTime( '2026-01-01 10:00:00' );
		// First move every order to processing and check it, then give them all the same date.
		foreach ( array_keys( $this->orders ) as $name ) {
			\Performant\DropshippingGuard\OrderChecker::check( wc_get_order( $this->processing( $name ) ) );
		}
		foreach ( $ids as $id ) {
			$order = wc_get_order( $id );
			$order->set_date_created( $when );
			$order->save();
		}
		$got = array_map( 'intval', array_column( Cli::run_orders( array() )['items'], 'id' ) );
		$exp = $ids;
		rsort( $exp );
		$this->assertSame( $exp, $got );
	}

	public function test_orders_unreviewed_with_hpos(): void {
		$this->assertTrue( class_exists( \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class ), 'The dev image must have WooCommerce with HPOS.' );
		// Orders made on the posts storage are out of sync, so start clean and make them with HPOS on.
		foreach ( wc_get_orders( array( 'limit' => -1 ) ) as $left ) {
			$left->delete( true );
		}
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'yes' );
		wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class )->create_database_tables();
		update_option( 'woocommerce_custom_orders_table_enabled', 'yes' );
		try {
			$this->orders = \GuardOrders::orders();
			foreach ( array( 'A below cost', 'B under min' ) as $name ) {
				\Performant\DropshippingGuard\OrderChecker::check( wc_get_order( $this->processing( $name ) ) );
			}
			$order = wc_get_order( $this->orders['A below cost'] );
			$order->update_meta_data( '_perfguard_reviewed', (string) time() );
			$order->save_meta_data();
			$ids = array_map( 'intval', array_column( Cli::run_orders( array( 'unreviewed' => true ) )['items'], 'id' ) );
			$this->assertSame( array( $this->orders['B under min'] ), $ids );
		} finally {
			update_option( 'woocommerce_custom_orders_table_enabled', 'no' );
			update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		}
	}

	public function test_full_check_checks_every_product(): void {
		$r = Cli::run_check( null );
		$this->assertSame( 0, $r['code'] );
		$this->assertSame( array( 'no_cost', 'below_cost' ), array_slice( array_column( $r['items'], 'status' ), 1, 2 ) );
		$this->assertCount( 6, $r['items'] );
		foreach ( array( 'Free sample', 'Below cost tee', 'Thin margin mug', 'Sale poster', 'Good hoodie', 'No cost cap', 'Inherits', 'Own cost', 'Additive' ) as $name ) {
			$this->assertNotSame( '', (string) get_post_meta( $this->products[ $name ], '_perfguard_status', true ), $name );
		}
	}

	public function test_full_check_cancels_a_background_run(): void {
		CheckJob::request_full();
		$this->assertTrue( Jobs::running( CheckJob::JOB ) );
		$r = Cli::run_check( null );
		$this->assertContains( 'A background check was running. It was cancelled, and this check runs here.', $r['messages'] );
		$this->assertSame( 0, $r['code'] );
		$state = get_option( CheckJob::STATE );
		$this->assertGreaterThan( 0, $state['last_full'] );
	}

	public function test_check_one_product(): void {
		foreach ( array( 'Guard variable tee', 'Guard bundle' ) as $name ) {
			$r = Cli::run_check( $this->products[ $name ] );
			$this->assertSame( 2, $r['code'], $name );
			$this->assertSame( '', (string) get_post_meta( $this->products[ $name ], '_perfguard_status', true ) );
		}
		$this->assertSame( 2, Cli::run_check( 999999999 )['code'] );
		$r = Cli::run_check( $this->products['Below cost tee'] );
		$this->assertSame( 0, $r['code'] );
		$this->assertSame( 'below_cost', $r['items'][0]['status'] );
	}

	public function test_products_lists_in_the_views_order(): void {
		Cli::run_check( null );
		$this->assertSame(
			array( 'Free sample', 'Below cost tee', 'Thin margin mug', 'Sale poster' ),
			$this->names( Cli::run_products( array() ) )
		);
		$this->assertSame( array( 'No cost cap' ), $this->names( Cli::run_products( array( 'status' => 'no_cost' ) ) ) );
		$this->cogs( false );
		$r = Cli::run_products( array() );
		$this->assertSame( 0, $r['code'] );
		$this->assertSame( 'Checks are paused while Cost of Goods Sold is off.', $r['messages'][0] );
		$this->assertCount( 4, $r['items'] );
	}

	public function test_check_order(): void {
		$id = $this->processing( 'A below cost' );
		$r  = Cli::run_check_order( (string) $id );
		$this->assertSame( 0, $r['code'] );
		$row = $r['items'][0];
		$this->assertSame( 'below_cost', $row['status'] );
		$this->assertSame( '55.00', $row['revenue'] );
		$this->assertSame( '54.00', $row['cost'] );
		$this->assertSame( '1.82', $row['margin_pct'] );

		$pending = $this->orders['B under min'];
		$this->assertSame( 2, Cli::run_check_order( (string) $pending )['code'] );
		$this->assertSame( '', (string) wc_get_order( $pending )->get_meta( '_perfguard_status', true, 'edit' ) );
		$refund = wc_create_refund(
			array(
				'order_id' => $this->orders['C ok'],
				'amount'   => 1,
			)
		);
		$this->assertSame( 2, Cli::run_check_order( (string) $refund->get_id() )['code'] );
		$this->assertSame( 2, Cli::run_check_order( '999999999' )['code'] );
		$this->assertSame( 0, $this->http );
	}

	public function test_check_order_failure_is_logged(): void {
		$id = $this->processing( 'C ok' );
		add_filter(
			'perfguard_order_line_cost',
			static function () {
				throw new \RuntimeException( 'x' );
			}
		);
		$r = Cli::run_check_order( (string) $id );
		$this->assertSame( 1, $r['code'] );
		$entries = array_filter( Events::recent(), static fn( $e ) => 'order_check_error' === ( $e['code'] ?? '' ) );
		$this->assertCount( 1, $entries );
		$this->assertSame( $id, (int) ( array_values( $entries )[0]['context']['id'] ?? 0 ) );
	}

	public function test_orders_unreviewed_and_fields(): void {
		foreach ( array( 'A below cost', 'B under min', 'C ok' ) as $name ) {
			\Performant\DropshippingGuard\OrderChecker::check( wc_get_order( $this->processing( $name ) ) );
		}
		$r = Cli::run_orders( array( 'unreviewed' => true ) );
		$this->assertSame( 0, $r['code'] );
		$ids = array_map( 'intval', array_column( $r['items'], 'id' ) );
		$this->assertEqualsCanonicalizing( array( $this->orders['A below cost'], $this->orders['B under min'] ), $ids );
		$this->assertSame(
			array( 'id', 'number', 'date', 'order_status', 'status', 'revenue', 'cost', 'margin', 'margin_pct', 'reviewed' ),
			array_keys( $r['items'][0] )
		);

		$order = wc_get_order( $this->orders['A below cost'] );
		$order->update_meta_data( '_perfguard_reviewed', (string) time() );
		$order->save_meta_data();
		$ids = array_map( 'intval', array_column( Cli::run_orders( array( 'unreviewed' => true ) )['items'], 'id' ) );
		$this->assertSame( array( $this->orders['B under min'] ), $ids );
		$this->assertCount( 3, Cli::run_orders( array() )['items'] );
		$this->assertSame( 0, $this->http );
	}

	public function test_nothing_is_written_to_the_store(): void {
		$before = \GuardLab::snapshot();
		Cli::run_products( array() );
		Cli::run_orders( array() );
		Cli::run_check_order( '999999999' );
		$this->assertEquals( $before, \GuardLab::snapshot() );
	}
}
