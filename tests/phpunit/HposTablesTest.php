<?php
/**
 * The test bootstrap creates WooCommerce's HPOS tables as real tables (issue #230).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests;

use WP_UnitTestCase;

/**
 * Covers tests/phpunit/bootstrap.php.
 *
 * A table created inside a test is a temporary table. MySQL, unlike MariaDB, can't use one temporary table
 * twice in a query, as WooCommerce's HPOS order queries do, so these must exist before any test starts.
 */
class HposTablesTest extends WP_UnitTestCase {

	public function test_hpos_tables_are_real_tables(): void {
		global $wpdb;
		foreach ( array( 'wc_orders', 'wc_orders_meta', 'wc_order_addresses', 'wc_order_operational_data' ) as $name ) {
			$table = $wpdb->prefix . $name;
			// SHOW TABLES lists real tables only, never temporary ones.
			$this->assertSame( $table, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ), $name ); // phpcs:ignore WordPress.DB
		}
	}
}
