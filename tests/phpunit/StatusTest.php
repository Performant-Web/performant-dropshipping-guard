<?php
/**
 * Status: SPEC §8 F5 header and counts.
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests;

use Performant\DropshippingGuard\Jobs\CheckJob;
use Performant\DropshippingGuard\Settings;
use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;
use Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer;
use Performant\DropshippingGuard\Status;
use WP_UnitTestCase;

/**
 * Covers src/Status.php.
 */
class StatusTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		$this->cogs( true );
		delete_option( CheckJob::STATE );
		delete_option( Settings::OPTION );
		// Orders other tests left behind would skew the counts.
		foreach ( wc_get_orders( array( 'limit' => -1 ) ) as $left ) {
			$left->delete( true );
		}
		Status::reset();
	}

	public function tear_down() {
		$this->cogs( true );
		Status::reset();
		parent::tear_down();
	}

	private function cogs( bool $on ): void {
		wc_get_container()->get( \Automattic\WooCommerce\Internal\Features\FeaturesController::class )->change_feature_enable( 'cost_of_goods_sold', $on );
	}

	private function stored( string $slug, int $n = 1, string $post_status = 'publish' ): void {
		for ( $i = 0; $i < $n; $i++ ) {
			$id = self::factory()->post->create(
				array(
					'post_type'   => 'product',
					'post_status' => $post_status,
				)
			);
			update_post_meta( $id, '_perfguard_status', $slug );
		}
		Status::reset();
	}

	private function texts( array $header ): array {
		return array_column( $header['parts'], 'text' );
	}

	public function test_cogs_off_is_red_with_the_features_link(): void {
		$this->cogs( false );
		$h = Status::header();
		$this->assertSame( 'red', $h['colour'] );
		$this->assertStringStartsWith( 'Cost of Goods Sold is off in WooCommerce', $h['parts'][0]['text'] );
		$this->assertSame( admin_url( 'admin.php?page=wc-settings&tab=advanced&section=features' ), $h['parts'][0]['url'] );
	}

	public function test_below_cost_is_red(): void {
		$this->stored( 'below_cost' );
		$h = Status::header();
		$this->assertSame( 'red', $h['colour'] );
		$this->assertSame( array( '1 product is priced below cost.' ), $this->texts( $h ) );
		$this->assertStringContainsString( 'view=below_cost', $h['parts'][0]['url'] );
	}

	public function test_skipped_is_amber(): void {
		update_option( CheckJob::STATE, array( 'skipped' => 3 ), false );
		$h = Status::header();
		$this->assertSame( 'amber', $h['colour'] );
		$this->assertSame( 'The last full check skipped 3 products that could not be read. See the log in Copy diagnostics.', $h['parts'][0]['text'] );
		$this->assertNull( $h['parts'][0]['url'] );
	}

	public function test_sale_and_under_min_are_amber_parts(): void {
		$this->stored( 'sale_below_cost', 3 );
		$this->stored( 'under_min', 12 );
		$h = Status::header();
		$this->assertSame( 'amber', $h['colour'] );
		$this->assertSame( array( '3 scheduled sales are below cost.', '12 products are under your minimum margin.' ), $this->texts( $h ) );
	}

	public function test_no_cost_is_amber(): void {
		$this->stored( 'no_cost', 2 );
		$h = Status::header();
		$this->assertSame( 'amber', $h['colour'] );
		$this->assertSame( array( '2 products have no cost, so they can\'t be checked.' ), $this->texts( $h ) );
		$this->assertStringContainsString( 'view=no_cost', $h['parts'][0]['url'] );
	}

	public function test_all_ok_is_green_with_minimum_and_date(): void {
		$this->stored( 'ok', 2 );
		update_option( Settings::OPTION, array( 'min_margin' => '20' ), false );
		$last = time();
		update_option( CheckJob::STATE, array( 'last_full' => $last ), false );
		$h    = Status::header();
		$date = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $last );
		$this->assertSame( 'green', $h['colour'] );
		$this->assertSame( "2 products checked, all above cost and your 20% minimum. Last full check $date.", $h['parts'][0]['text'] );
	}

	public function test_green_line_shows_a_decimal_minimum(): void {
		$this->stored( 'ok', 2 );
		update_option( Settings::OPTION, array( 'min_margin' => '12.5' ), false );
		$h = Status::header();
		$this->assertSame( 'green', $h['colour'] );
		$this->assertStringContainsString( 'your 12.5% minimum', $h['parts'][0]['text'] );
	}

	public function test_nothing_stored_is_grey(): void {
		$h = Status::header();
		$this->assertSame( 'grey', $h['colour'] );
		$this->assertSame( array( 'No products checked yet.' ), $this->texts( $h ) );
		$this->assertSame( 'check_all', $h['button'] );
	}

	public function test_higher_line_wins(): void {
		$this->stored( 'below_cost' );
		$this->stored( 'no_cost' );
		$this->assertSame( 'red', Status::header()['colour'] );
		$this->assertStringContainsString( 'priced below cost', Status::header()['parts'][0]['text'] );
		$this->cogs( false );
		$this->assertStringStartsWith( 'Cost of Goods Sold is off', Status::header()['parts'][0]['text'] );
	}

	public function test_counts_ignore_unpublished_and_run_one_query(): void {
		$this->stored( 'below_cost', 1, 'draft' );
		$this->stored( 'below_cost', 1, 'trash' );
		$this->stored( 'ok', 2 );
		$queries = 0;
		$filter  = static function ( $sql ) use ( &$queries ) {
			if ( false !== strpos( $sql, '_perfguard_status' ) ) {
				++$queries;
			}
			return $sql;
		};
		add_filter( 'query', $filter );
		$counts = Status::product_counts();
		Status::product_counts();
		remove_filter( 'query', $filter );
		$this->assertSame( 1, $queries );
		$this->assertSame( 0, $counts['below_cost'] );
		$this->assertSame( 2, $counts['ok'] );
		$this->assertSame( 0, $counts['no_cost'] );
	}

	private function order( string $slug, bool $reviewed = false ): void {
		$order = wc_create_order();
		$order->update_meta_data( '_perfguard_status', $slug );
		if ( $reviewed ) {
			$order->update_meta_data( '_perfguard_reviewed', '1' );
		}
		$order->save();
		$order->save_meta_data();
		Status::reset();
	}

	private function assert_order_lines(): void {
		$this->order( 'below_cost' );
		$this->order( 'below_cost' );
		$this->order( 'below_cost', true );
		$this->order( 'ok' );
		$h = Status::header();
		$this->assertSame( 'red', $h['colour'] );
		$this->assertSame( '2 orders were sold below cost and are waiting for your review.', $h['parts'][0]['text'] );
		$this->assertStringContainsString( 'tab=orders&view=waiting', $h['parts'][0]['url'] );
		$this->assertSame( 2, Status::snapshot()['order_counts']['below_cost'] );
		$this->stored( 'below_cost' );
		$this->assertStringContainsString( 'priced below cost', Status::header()['parts'][0]['text'] );
	}

	public function test_order_lines_with_posts_storage(): void {
		$this->assert_order_lines();
	}

	public function test_order_lines_with_hpos(): void {
		// Never skipped: HPOS is part of WooCommerce, so a missing class is a failure here.
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'yes' );
		wc_get_container()->get( DataSynchronizer::class )->create_database_tables();
		update_option( 'woocommerce_custom_orders_table_enabled', 'yes' );
		try {
			$this->assertTrue( wc_get_container()->get( CustomOrdersTableController::class )->custom_orders_table_usage_is_enabled(), 'HPOS must be on for this test.' );
			$this->assert_order_lines();
		} finally {
			update_option( 'woocommerce_custom_orders_table_enabled', 'no' );
			update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		}
	}

	public function test_under_min_order_is_an_amber_part_after_products(): void {
		$this->stored( 'sale_below_cost', 3 );
		$this->order( 'under_min' );
		$h = Status::header();
		$this->assertSame( 'amber', $h['colour'] );
		$this->assertCount( 2, $h['parts'] );
		$this->assertSame( '1 order is under your minimum margin.', $h['parts'][1]['text'] );
		$this->assertStringContainsString( 'view=waiting', $h['parts'][1]['url'] );
	}

	public function test_only_an_under_min_order_is_one_part(): void {
		$this->order( 'under_min' );
		$this->assertCount( 1, Status::header()['parts'] );
	}

	public function test_reviewed_and_ok_orders_count_zero_and_header_is_green(): void {
		$this->stored( 'ok' );
		$this->order( 'below_cost', true );
		$this->order( 'under_min', true );
		$this->order( 'ok' );
		$this->assertSame(
			array(
				'below_cost' => 0,
				'under_min'  => 0,
			),
			Status::order_counts()
		);
		$this->assertSame( 'green', Status::header()['colour'] );
	}

	public function test_header_runs_two_order_queries_or_none(): void {
		$this->order( 'ok' );
		$n     = 0;
		$probe = static function ( $q ) use ( &$n ) {
			++$n;
			return $q;
		};
		add_filter( 'woocommerce_order_query_args', $probe );
		Status::header();
		$this->assertSame( 2, $n );
		$n = 0;
		$this->stored( 'below_cost' );
		Status::header();
		remove_filter( 'woocommerce_order_query_args', $probe );
		$this->assertSame( 0, $n );
	}
}
