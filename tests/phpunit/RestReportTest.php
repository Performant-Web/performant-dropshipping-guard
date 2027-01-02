<?php
/**
 * Rest: GET /report, the margin sums by order date (SPEC F11).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests;

use Performant\DropshippingGuard\OrderChecker;
use WP_REST_Request;
use WP_UnitTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery

/**
 * Covers GET /report of src/Rest.php and src/Admin/AnalyticsReport.php.
 */
class RestReportTest extends WP_UnitTestCase {

	/**
	 * Lab order IDs by name.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	public function set_up() {
		parent::set_up();
		\GuardLab::store();
		$this->cogs( true );
		\WC_Install::create_roles();
		wp_roles()->for_site();
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		$this->ids = array_slice( \GuardOrders::orders(), 0, 6, true );
		$day       = 10;
		foreach ( $this->ids as $id ) {
			$order = wc_get_order( $id );
			$order->set_status( 'processing' );
			$order->set_date_created( '2026-11-' . $day . ' 12:00:00' );
			$order->save();
			OrderChecker::check( $id );
			++$day;
		}
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( "DELETE m FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.post_name LIKE 'bulk-order-%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE post_name LIKE 'bulk-order-%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$this->cogs( true );
		\GuardOrders::teardown();
		\GuardLab::teardown();
		parent::tear_down();
	}

	private function cogs( bool $on ): void {
		wc_get_container()->get( \Automattic\WooCommerce\Internal\Features\FeaturesController::class )->change_feature_enable( 'cost_of_goods_sold', $on );
	}

	private function call( array $params ) {
		$request = new WP_REST_Request( 'GET', '/performant-guard/v1/report' );
		foreach ( $params as $k => $v ) {
			$request->set_param( $k, $v );
		}
		return rest_do_request( $request );
	}

	private function lab(): array {
		return $this->call(
			array(
				'after'  => '2026-11-10',
				'before' => '2026-11-15',
			)
		)->get_data();
	}

	private function meta( int $id, string $key ) {
		return wc_get_order( $id )->get_meta( $key, true, 'edit' );
	}

	public function test_sums_equal_the_stored_values(): void {
		$exp = array(
			'checked'                => 0,
			'flagged'                => 0,
			'not_checked_for_margin' => 0,
			'revenue'                => 0.0,
			'cost'                   => 0.0,
			'margin'                 => 0.0,
		);
		foreach ( $this->ids as $id ) {
			$status = $this->meta( $id, '_perfguard_status' );
			if ( in_array( $status, array( 'no_cost', 'other_currency' ), true ) ) {
				++$exp['not_checked_for_margin'];
				continue;
			}
			++$exp['checked'];
			$exp['flagged'] += in_array( $status, array( 'below_cost', 'under_min' ), true ) ? 1 : 0;
			foreach ( array( 'revenue', 'cost', 'margin' ) as $k ) {
				$exp[ $k ] += (float) $this->meta( $id, '_perfguard_' . $k );
			}
		}
		$data = $this->lab();
		$t    = $data['totals'];
		$this->assertGreaterThan( 0, $exp['not_checked_for_margin'] );
		$this->assertGreaterThan( 0, $exp['flagged'] );
		$this->assertSame( $exp['checked'], $t['checked'] );
		$this->assertSame( $exp['flagged'], $t['flagged'] );
		$this->assertSame( $exp['not_checked_for_margin'], $t['not_checked_for_margin'] );
		$this->assertSame( number_format( $exp['revenue'], 2, '.', '' ), $t['revenue'] );
		$this->assertSame( number_format( $exp['cost'], 2, '.', '' ), $t['cost'] );
		$this->assertSame( number_format( $exp['margin'], 2, '.', '' ), $t['margin'] );
		$this->assertSame( number_format( round( $exp['margin'] / $exp['revenue'] * 100, 2 ), 2, '.', '' ), $t['margin_pct'] );
		$this->assertSame( get_option( 'woocommerce_currency' ), $data['currency'] );
		$this->assertFalse( $data['empty'] );
		$this->assertNull( $data['notice'] );
		$this->assertCount( 6, $data['days'] );
		$this->assertSame( '2026-11-10', $data['days'][0]['date'] );
		foreach ( array( 'checked', 'flagged', 'not_checked_for_margin' ) as $k ) {
			$this->assertSame( $t[ $k ], array_sum( array_column( $data['days'], $k ) ), $k );
		}
		foreach ( array( 'revenue', 'cost', 'margin' ) as $k ) {
			$this->assertEqualsWithDelta( (float) $t[ $k ], array_sum( array_map( 'floatval', array_column( $data['days'], $k ) ) ), 0.001, $k );
		}
	}

	public function test_orders_on_the_same_second_come_back_in_id_order(): void {
		$this->assert_ties_in_id_order();
		$this->on_hpos(
			function () {
				$this->assert_ties_in_id_order();
			}
		);
	}

	private function assert_ties_in_id_order(): void {
		$ids = array_values( $this->ids );
		$day = new \DateTimeImmutable( '2026-11-12 09:30:00', wp_timezone() );
		foreach ( array( $ids[0], $ids[1] ) as $id ) {
			$order = wc_get_order( $id );
			$order->set_date_created( $day->getTimestamp() );
			$order->save();
		}
		$pair   = array( min( $ids[0], $ids[1] ), max( $ids[0], $ids[1] ) );
		$method = perfguard_accessible( new \ReflectionMethod( \Performant\DropshippingGuard\Admin\AnalyticsReport::class, 'orders' ) );
		$found  = array();
		foreach ( $method->invoke( null, $day->getTimestamp(), $day->getTimestamp() + 3600 ) as $order ) {
			if ( in_array( $order->get_id(), $pair, true ) ) {
				$found[] = $order->get_id();
			}
		}
		$this->assertSame( $pair, $found );
	}

	public function test_range_length(): void {
		$r = $this->call(
			array(
				'after'  => '2026-01-01',
				'before' => '2026-04-03',
			)
		);
		$this->assertSame( 400, $r->get_status() );
		$this->assertSame( 'perfguard_range_too_large', $r->get_data()['code'] );
		$this->assertSame( 'Choose a shorter range (92 days or 5,000 orders at most).', $r->get_data()['message'] );
		$r = $this->call(
			array(
				'after'  => '2026-01-01T00:00:00',
				'before' => '2026-04-02T00:00:00',
			)
		);
		$this->assertSame( 200, $r->get_status() );
		$this->assertCount( 92, $r->get_data()['days'] );
	}

	public function test_5001_orders_are_too_many(): void {
		global $wpdb;
		$rows = array();
		for ( $i = 0; $i < 5001; $i++ ) {
			$rows[] = $wpdb->prepare( '(%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s)', 1, '2026-10-05 10:00:00', '2026-10-05 10:00:00', '', 'Bulk ' . $i, '', 'wc-processing', 'open', 'closed', 'bulk-order-' . $i, '', '', '', 'shop_order' );
		}
		foreach ( array_chunk( $rows, 500 ) as $chunk ) {
			$wpdb->query( "INSERT INTO {$wpdb->posts} (post_author, post_date, post_date_gmt, post_content, post_title, post_excerpt, post_status, comment_status, ping_status, post_name, to_ping, pinged, post_content_filtered, post_type) VALUES " . implode( ',', $chunk ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		$wpdb->query( "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) SELECT ID, '_perfguard_status', 'ok' FROM {$wpdb->posts} WHERE post_name LIKE 'bulk-order-%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$this->assertSame( '', $wpdb->last_error );
		wp_cache_set_posts_last_changed();
		$r = $this->call(
			array(
				'after'  => '2026-10-01',
				'before' => '2026-10-31',
			)
		);
		$this->assertSame( 400, $r->get_status() );
		$this->assertSame( 'perfguard_range_too_large', $r->get_data()['code'] );
	}

	public function test_invalid_dates(): void {
		foreach ( array(
			array( '2026-11-15', '2026-11-10' ),
			array( 'not-a-date', '2026-11-10' ),
			array( '2026-11-10', '2026-02-31' ),
		) as $pair ) {
			$r = $this->call(
				array(
					'after'  => $pair[0],
					'before' => $pair[1],
				)
			);
			$this->assertSame( 400, $r->get_status(), implode( ' ', $pair ) );
			$this->assertSame( 'perfguard_invalid', $r->get_data()['code'] );
		}
		$this->assertSame( 400, $this->call( array( 'after' => '2026-11-10' ) )->get_status() );
	}

	public function test_refund_and_delete_after_the_check(): void {
		$before = $this->lab();
		$id     = $this->ids['C ok'];
		$order  = wc_get_order( $id );
		wc_create_refund(
			array(
				'order_id' => $id,
				'amount'   => 10,
			)
		);
		$this->assertSame( $before['totals'], $this->lab()['totals'] );
		wc_get_order( $this->ids['A below cost'] )->delete( true );
		$after = $this->lab()['totals'];
		$this->assertSame( $before['totals']['checked'] - 1, $after['checked'] );
		$this->assertSame( $before['totals']['flagged'] - 1, $after['flagged'] );
		unset( $order );
	}

	public function test_empty_range(): void {
		$data = $this->call(
			array(
				'after'  => '2025-01-01',
				'before' => '2025-01-03',
			)
		)->get_data();
		$this->assertTrue( $data['empty'] );
		$this->assertSame( 0, $data['totals']['checked'] );
		$this->assertSame( '0.00', $data['totals']['revenue'] );
		$this->assertNull( $data['totals']['margin_pct'] );
		$this->assertCount( 3, $data['days'] );
	}

	public function test_cogs_off_still_reports_with_a_notice(): void {
		$on = $this->lab();
		$this->cogs( false );
		$off = $this->lab();
		$this->assertSame( 'Checks are paused while Cost of Goods Sold is off.', $off['notice'] );
		$this->assertSame( $on['totals'], $off['totals'] );
	}

	public function test_permissions(): void {
		$params = array(
			'after'  => '2026-11-10',
			'before' => '2026-11-15',
		);
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->call( $params )->get_status() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->call( $params )->get_status() );
	}

	public function test_budget_and_no_http(): void {
		global $wpdb;
		$http = 0;
		add_filter(
			'pre_http_request',
			static function () use ( &$http ) {
				++$http;
				return new \WP_Error( 'blocked' );
			}
		);
		$this->lab(); // Warm the options.
		$wpdb->queries = array();
		$this->lab();
		$ours = 0;
		foreach ( $wpdb->queries as $q ) {
			if ( false !== strpos( (string) $q[2], 'Performant\\DropshippingGuard\\' ) ) {
				++$ours;
			}
		}
		$this->assertLessThanOrEqual( 8, $ours );
		$this->assertSame( 0, $http );
	}

	public function test_hpos_gives_the_same_response(): void {
		$posts = $this->lab();
		$this->on_hpos(
			function () use ( $posts ) {
				$this->assertEquals( $posts['totals'], $this->lab()['totals'] );
				$this->assertEquals( $posts['days'], $this->lab()['days'] );
			}
		);
	}

	/**
	 * Run $body with HPOS on, on freshly made orders; the posts orders are deleted first.
	 *
	 * @param callable $body The checks to run with HPOS on.
	 */
	private function on_hpos( callable $body ): void {
		foreach ( wc_get_orders( array( 'limit' => -1 ) ) as $left ) {
			$left->delete( true );
		}
		update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'yes' );
		wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class )->create_database_tables();
		update_option( 'woocommerce_custom_orders_table_enabled', 'yes' );
		try {
			$this->set_up_orders_again();
			$body();
		} finally {
			update_option( 'woocommerce_custom_orders_table_enabled', 'no' );
			update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		}
	}

	private function set_up_orders_again(): void {
		$this->ids = array_slice( \GuardOrders::orders(), 0, 6, true );
		$day       = 10;
		foreach ( $this->ids as $id ) {
			$order = wc_get_order( $id );
			$order->set_status( 'processing' );
			$order->set_date_created( '2026-11-' . $day . ' 12:00:00' );
			$order->save();
			OrderChecker::check( $id );
			++$day;
		}
	}
}
