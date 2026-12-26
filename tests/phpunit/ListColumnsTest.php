<?php
/**
 * ListColumns: SPEC §8 F10.
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound,WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound,WordPress.NamingConventions.ValidHookName.UseUnderscores,WordPress.DB.DirectDatabaseQuery,Generic.Files.OneObjectStructurePerFile,WordPress.Files.FileName

use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;
use Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer;
use Performant\DropshippingGuard\Admin\ListColumns;
use Performant\DropshippingGuard\Jobs\CheckJob;
use Performant\DropshippingGuard\OrderChecker;
use Performant\DropshippingGuard\ProductChecker;
use Performant\DropshippingGuard\Settings;
use Performant\DropshippingGuard\Status;
use WC_Order;
use WP_Query;
use WP_UnitTestCase;

/**
 * A query that counts as the main query, so pre_get_posts treats it as the list's.
 */
class MainQuery extends WP_Query {
	// phpcs:ignore Generic.Commenting.DocComment.MissingShort
	public function is_main_query() {
		return true;
	}
}

/**
 * Covers src/Admin/ListColumns.php.
 */
class ListColumnsTest extends WP_UnitTestCase {

	/**
	 * Lab product IDs by name.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	public function set_up() {
		parent::set_up();
		\WC_Install::create_roles();
		wp_roles()->for_site();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		delete_option( CheckJob::STATE );
		\GuardLab::store();
		$this->ids = \GuardLab::products();
		foreach ( $this->ids as $id ) {
			ProductChecker::check( $id );
		}
		Status::reset();
	}

	public function tear_down() {
		remove_all_filters( 'manage_edit-product_columns' );
		remove_all_filters( 'manage_edit-shop_order_columns' );
		remove_all_filters( 'manage_woocommerce_page_wc-orders_columns' );
		remove_all_filters( 'posts_clauses' );
		remove_all_actions( 'pre_get_posts' );
		\GuardOrders::teardown();
		\GuardLab::teardown();
		Status::reset();
		parent::tear_down();
	}

	private function cell( string $name ): string {
		return html_entity_decode( wp_strip_all_tags( ListColumns::product_html( $this->ids[ $name ] ) ) );
	}

	public function test_product_cells(): void {
		$this->assertSame( 'Below cost −10.00%', $this->cell( 'Below cost tee' ) );
		$this->assertStringStartsWith( 'Under your minimum', $this->cell( 'Thin margin mug' ) );
		$this->assertStringStartsWith( 'Sale below cost', $this->cell( 'Sale poster' ) );
		$this->assertStringStartsWith( 'Below cost', $this->cell( 'Free sample' ) );
		$this->assertStringStartsWith( 'OK', $this->cell( 'Good hoodie' ) );
		$this->assertSame( 'No cost', $this->cell( 'No cost cap' ) );
		$this->assertStringStartsWith( '—', $this->cell( 'Draft tee' ) );
		foreach ( array_keys( $this->ids ) as $name ) {
			if ( 'Variable' === substr( $name, 0, 8 ) ) {
				$this->assertStringStartsWith( '—', $this->cell( $name ) );
			}
		}
		$this->assertStringContainsString( 'title="', ListColumns::product_html( $this->ids['Below cost tee'] ) );
	}

	/**
	 * The ids of the published simple lab products in the order a sorted main query returns them.
	 *
	 * @param string $order asc or desc.
	 * @return array{ids:int[],found:int}
	 */
	private function sorted( string $order ): array {
		ListColumns::hook();
		$query = new MainQuery();
		$args  = array(
			'post_type'      => 'product',
			'post_status'    => 'publish',
			'posts_per_page' => 50,
			'orderby'        => ListColumns::COLUMN,
			'order'          => $order,
			'fields'         => 'ids',
		);
		$query->query( $args );
		return array(
			'ids'   => array_map( 'intval', $query->posts ),
			'found' => (int) $query->found_posts,
		);
	}

	public function test_sort_ascending_lists_worst_first_and_loses_nothing(): void {
		$none  = new WP_Query(
			array(
				'post_type'      => 'product',
				'post_status'    => 'publish',
				'posts_per_page' => 50,
				'fields'         => 'ids',
			)
		);
		$asc   = $this->sorted( 'asc' );
		$names = array_map( static fn( $id ) => get_the_title( $id ), $asc['ids'] );
		$this->assertSame( (int) $none->found_posts, $asc['found'] );
		$this->assertCount( count( $none->posts ), $asc['ids'] );
		$this->assertSame( array( 'Free sample', 'Below cost tee', 'Thin margin mug' ), array_slice( $names, 0, 3 ) );
		$keys   = array_map( static fn( $id ) => get_post_meta( $id, '_perfguard_sort', true ), $asc['ids'] );
		$with   = array_values( array_filter( $keys, static fn( $k ) => '' !== $k ) );
		$sorted = $with;
		sort( $sorted, SORT_NUMERIC );
		$this->assertSame( $sorted, $with );
		$this->assertSame( array_fill( 0, count( $keys ) - count( $with ), '' ), array_slice( $keys, count( $with ) ), 'No result is last.' );
	}

	public function test_sort_descending_keeps_products_without_a_result_last(): void {
		$desc   = $this->sorted( 'desc' );
		$keys   = array_map( static fn( $id ) => get_post_meta( $id, '_perfguard_sort', true ), $desc['ids'] );
		$with   = array_values( array_filter( $keys, static fn( $k ) => '' !== $k ) );
		$sorted = $with;
		rsort( $sorted, SORT_NUMERIC );
		$this->assertSame( $sorted, $with );
		$this->assertSame( array_fill( 0, count( $keys ) - count( $with ), '' ), array_slice( $keys, count( $with ) ), 'No result is last.' );
		$this->assertNotEmpty( $with );
		$this->assertLessThan( count( $keys ), count( $with ) );
	}

	/**
	 * How many published products carry no sort key.
	 */
	private function without_result_count(): int {
		$count = 0;
		foreach ( $this->sorted( 'asc' )['ids'] as $id ) {
			if ( '' === (string) get_post_meta( $id, '_perfguard_sort', true ) ) {
				++$count;
			}
		}
		return $count;
	}

	public function test_sort_with_5000_products_lists_all(): void {
		global $wpdb;
		$before = $this->sorted( 'asc' )['found'];
		$rows   = array();
		for ( $i = 0; $i < 5000 - $before; $i++ ) {
			$rows[] = $wpdb->prepare( '(%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s)', 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00', '', 'Bulk ' . $i, '', 'publish', 'open', 'closed', 'bulk-' . $i, '', '', '', 'product' );
		}
		foreach ( array_chunk( $rows, 500 ) as $chunk ) {
			$wpdb->query( "INSERT INTO {$wpdb->posts} (post_author, post_date, post_date_gmt, post_content, post_title, post_excerpt, post_status, comment_status, ping_status, post_name, to_ping, pinged, post_content_filtered, post_type) VALUES " . implode( ',', $chunk ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		$this->assertSame( '', $wpdb->last_error );
		// Direct inserts do not invalidate WP_Query's cache of the identical query.
		wp_cache_set_posts_last_changed();
		$sorted = $this->sorted( 'asc' );
		$this->assertSame( 5000, $sorted['found'] );
		$this->assertCount( 50, $sorted['ids'] );
		$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE post_name LIKE 'bulk-%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	public function test_hooking_reads_no_option(): void {
		$reads = 0;
		$count = static function ( $value ) use ( &$reads ) {
			++$reads;
			return $value;
		};
		add_filter( 'pre_option_' . Settings::OPTION, $count );
		ListColumns::hook();
		remove_filter( 'pre_option_' . Settings::OPTION, $count );
		$this->assertSame( 0, $reads, 'hook() runs on every admin request and must not read our option (SPEC §10)' );
	}

	public function test_columns_off_or_without_the_capability_hooks_nothing(): void {
		// The setting is read when a list asks for its columns, not on every admin request (SPEC §10: +0 queries on other screens).
		Settings::save( array( 'columns' => false ) );
		ListColumns::hook();
		$base = array(
			'name'        => 'Name',
			'price'       => 'Price',
			'order_total' => 'Total',
		);
		$this->assertSame( $base, apply_filters( 'manage_edit-product_columns', $base ) );
		$this->assertSame( $base, apply_filters( 'manage_edit-shop_order_columns', $base ) );
		$this->assertSame( $base, apply_filters( 'manage_woocommerce_page_wc-orders_columns', $base ) );
		$this->assertSame( array(), apply_filters( 'manage_edit-product_sortable_columns', array() ) );
		Settings::save( array( 'columns' => true ) );
		remove_all_filters( 'manage_edit-product_columns' );
		remove_all_filters( 'manage_edit-shop_order_columns' );
		remove_all_filters( 'manage_woocommerce_page_wc-orders_columns' );
		remove_all_filters( 'manage_edit-product_sortable_columns' );

		$caps = array(
			'read'             => true,
			'edit_shop_orders' => true,
			'edit_products'    => true,
		);
		add_role( 'perfguard_test_editor', 'Test editor', $caps );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'perfguard_test_editor' ) ) );
		ListColumns::hook();
		remove_role( 'perfguard_test_editor' );
		$this->assertFalse( has_filter( 'manage_edit-product_columns' ) );
		$this->assertFalse( has_filter( 'manage_edit-shop_order_columns' ) );
	}

	public function test_columns_are_added_after_price(): void {
		ListColumns::hook();
		$base    = array(
			'name'  => 'Name',
			'price' => 'Price',
			'date'  => 'Date',
		);
		$columns = apply_filters( 'manage_edit-product_columns', $base );
		$this->assertSame( array( 'name', 'price', ListColumns::COLUMN, 'date' ), array_keys( $columns ) );
		$sortable = apply_filters( 'manage_edit-product_sortable_columns', array() );
		$this->assertArrayHasKey( ListColumns::COLUMN, $sortable );
	}

	/**
	 * Count the queries of ours that run while $render runs: those whose call stack passes through our namespace (SPEC §10).
	 *
	 * @param callable $render What to run.
	 */
	private function queries_of_ours( callable $render ): int {
		$count = 0;
		$tally = static function ( $q ) use ( &$count ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_wp_debug_backtrace_summary -- Test only: finds who issued the query.
			foreach ( wp_debug_backtrace_summary( null, 0, false ) as $frame ) {
				if ( str_starts_with( (string) $frame, 'Performant\\DropshippingGuard\\' ) && ! str_contains( (string) $frame, '\\Tests\\' ) ) {
					++$count;
					break;
				}
			}
			return $q;
		};
		add_filter( 'query', $tally );
		try {
			$render();
		} finally {
			remove_filter( 'query', $tally );
		}
		return $count;
	}

	public function test_product_rows_make_no_query_of_ours(): void {
		ListColumns::hook();
		$this->assertLessThanOrEqual( 2, $this->queries_of_ours( $this->product_rows() ) );
	}

	public function test_product_rows_make_no_query_with_columns_off(): void {
		Settings::save( array( 'columns' => false ) );
		ListColumns::hook();
		$this->assertSame( 0, $this->queries_of_ours( $this->product_rows() ) );
	}

	private function product_rows(): callable {
		$query = new WP_Query(
			array(
				'post_type'      => 'product',
				'post_status'    => 'publish',
				'posts_per_page' => 20,
			)
		);
		return static function () use ( $query ) {
			foreach ( $query->posts as $post ) {
				ob_start();
				do_action( 'manage_product_posts_custom_column', ListColumns::COLUMN, $post->ID );
				ob_end_clean();
			}
		};
	}

	/**
	 * Twenty lab orders, half of them checked, loaded as the list's own query loads them.
	 *
	 * @return WC_Order[]
	 */
	private function twenty_orders(): array {
		$ids = array_values( \GuardOrders::orders() );
		$ids = array_merge( $ids, array_values( \GuardOrders::orders() ) );
		$ids = array_slice( $ids, 0, 20 );
		$this->assertCount( 20, $ids );
		foreach ( array_slice( $ids, 0, 10 ) as $id ) {
			$order = wc_get_order( $id );
			$order->set_status( 'processing' );
			$order->save();
			OrderChecker::check( $id );
		}
		return array_map( 'wc_get_order', $ids );
	}

	/**
	 * Render the 20 order cells through the list's own action for the storage.
	 *
	 * @param bool $hpos Whether HPOS is the storage.
	 */
	private function render_orders( bool $hpos ): callable {
		$orders = $this->twenty_orders();
		return static function () use ( $orders, $hpos ) {
			foreach ( $orders as $order ) {
				ob_start();
				if ( $hpos ) {
					do_action( 'manage_woocommerce_page_wc-orders_custom_column', ListColumns::COLUMN, $order );
				} else {
					do_action( 'manage_shop_order_posts_custom_column', ListColumns::COLUMN, $order->get_id() );
				}
				ob_end_clean();
			}
		};
	}

	/**
	 * Run $test with the storage in place, and put it back.
	 *
	 * @param bool     $hpos Whether HPOS is the storage.
	 * @param callable $test Receives nothing.
	 */
	private function with_storage( bool $hpos, callable $test ): void {
		if ( $hpos ) {
			if ( ! class_exists( CustomOrdersTableController::class ) ) {
				$this->markTestSkipped( 'HPOS is not available.' );
			}
			update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
			wc_get_container()->get( DataSynchronizer::class )->create_database_tables();
			update_option( 'woocommerce_custom_orders_table_enabled', 'yes' );
		}
		\GuardOrders::teardown();
		try {
			$test();
		} finally {
			\GuardOrders::teardown();
			update_option( 'woocommerce_custom_orders_table_enabled', 'no' );
			update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		}
	}

	public function test_order_rows_stay_within_the_budget_on_hpos(): void {
		$this->with_storage(
			true,
			function () {
				$render = $this->render_orders( true );
				ListColumns::hook();
				$this->assertLessThanOrEqual( 2, $this->queries_of_ours( $render ) );
			}
		);
	}

	public function test_order_rows_stay_within_the_budget_on_posts_storage(): void {
		$this->with_storage(
			false,
			function () {
				$render = $this->render_orders( false );
				ListColumns::hook();
				$this->assertLessThanOrEqual( 2, $this->queries_of_ours( $render ) );
			}
		);
	}

	public function test_order_rows_make_no_query_with_columns_off(): void {
		Settings::save( array( 'columns' => false ) );
		foreach ( array( true, false ) as $hpos ) {
			$this->with_storage(
				$hpos,
				function () use ( $hpos ) {
					$render = $this->render_orders( $hpos );
					ListColumns::hook();
					$this->assertSame( 0, $this->queries_of_ours( $render ) );
				}
			);
		}
	}

	public function test_orders_cell_with_every_storage(): void {
		$by_storage = array( 'posts' => $this->order_cells( false, false ) );
		if ( class_exists( CustomOrdersTableController::class ) ) {
			$by_storage['hpos'] = $this->order_cells( true, false );
			$by_storage['sync'] = $this->order_cells( true, true );
			$this->assertSame( $by_storage['posts'], $by_storage['hpos'] );
			$this->assertSame( $by_storage['posts'], $by_storage['sync'] );
		}
		$cells = $by_storage['posts'];
		$this->assertStringStartsWith( 'Sold below cost', $cells['below'] );
		$this->assertStringContainsString( 'Reviewed', $cells['below'] );
		$this->assertSame( 'Not checked', $cells['unchecked'] );
	}

	/**
	 * Cells of a checked and an unchecked order under a storage mode.
	 *
	 * @param bool $hpos Whether HPOS is the storage.
	 * @param bool $sync Whether compatibility sync is on.
	 * @return array<string,string>
	 */
	private function order_cells( bool $hpos, bool $sync ): array {
		\GuardOrders::teardown();
		if ( $hpos ) {
			update_option( 'woocommerce_custom_orders_table_data_sync_enabled', $sync ? 'yes' : 'no' );
			wc_get_container()->get( DataSynchronizer::class )->create_database_tables();
			update_option( 'woocommerce_custom_orders_table_enabled', 'yes' );
		}
		try {
			$ids = \GuardOrders::orders();
			$a   = wc_get_order( $ids['A below cost'] );
			$a->set_status( 'processing' );
			$a->save();
			\Performant\DropshippingGuard\OrderChecker::check( $ids['A below cost'] );
			$a = wc_get_order( $ids['A below cost'] );
			$a->update_meta_data( '_perfguard_reviewed', (string) time() );
			$a->save_meta_data();
			ListColumns::hook();
			$out = array(
				'below'     => wp_strip_all_tags( ListColumns::order_html( wc_get_order( $ids['A below cost'] ) ) ),
				'unchecked' => wp_strip_all_tags( ListColumns::order_html( wc_get_order( $ids['B under min'] ) ) ),
			);
			ob_start();
			do_action( $hpos ? 'manage_woocommerce_page_wc-orders_custom_column' : 'manage_shop_order_posts_custom_column', ListColumns::COLUMN, $hpos ? wc_get_order( $ids['A below cost'] ) : $ids['A below cost'] );
			$printed = wp_strip_all_tags( (string) ob_get_clean() );
			$this->assertSame( $out['below'], $printed );
			return $out;
		} finally {
			\GuardOrders::teardown();
			update_option( 'woocommerce_custom_orders_table_enabled', 'no' );
			update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
		}
	}
}
