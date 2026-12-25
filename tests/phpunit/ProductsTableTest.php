<?php
/**
 * ProductsTable: SPEC §8 F2.
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests;

use Performant\DropshippingGuard\Admin\ProductsTable;
use Performant\DropshippingGuard\Jobs\CheckJob;
use Performant\DropshippingGuard\ProductChecker;
use Performant\DropshippingGuard\Status;
use WP_UnitTestCase;

/**
 * Covers src/Admin/ProductsTable.php.
 */
class ProductsTableTest extends WP_UnitTestCase {

	/**
	 * Lab product IDs by name.
	 *
	 * @var array<string,int>
	 */
	private array $ids = array();

	/**
	 * Extra product a test adds to the lab; deleted in tear_down().
	 *
	 * @var int
	 */
	private int $extra_id = 0;

	public function set_up() {
		parent::set_up();
		\WC_Install::create_roles();
		wp_roles()->for_site();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		delete_option( CheckJob::STATE );
		\GuardLab::store();
		$this->ids = \GuardLab::products();
		Status::reset();
	}

	public function tear_down() {
		unset( $_GET['view'] );
		if ( $this->extra_id ) {
			wc_get_product( $this->extra_id )->delete( true );
			$this->extra_id = 0;
		}
		$this->cogs( true );
		\GuardLab::teardown();
		Status::reset();
		parent::tear_down();
	}

	private function cogs( bool $on ): void {
		wc_get_container()->get( \Automattic\WooCommerce\Internal\Features\FeaturesController::class )->change_feature_enable( 'cost_of_goods_sold', $on );
	}

	private function check_all(): void {
		foreach ( $this->ids as $id ) {
			ProductChecker::check( $id );
		}
		Status::reset();
	}

	/**
	 * The names the table shows for the lab products with these keys, read from the product objects
	 * so that no separator is typed here (a variation shows as WooCommerce names it).
	 *
	 * @param string[] $keys Keys of $this->ids.
	 * @return list<string>
	 */
	private function names_of( array $keys ): array {
		return array_map( fn( string $key ) => wc_get_product( $this->ids[ $key ] )->get_name(), $keys );
	}

	/**
	 * Adds a product whose suggested price has a fraction of a cent: 10.01 / 0.8 = 12.5125, so the
	 * suggestion is 12.52 when rounded up and 12.51 (under the 20% floor) when rounded down.
	 */
	private function add_rounding_tee(): void {
		$product = new \WC_Product_Simple();
		$product->set_name( 'Rounding tee' );
		$product->set_sku( \GuardLab::SKU_PREFIX . 'ROUNDING-TEE' );
		$product->set_status( 'publish' );
		$product->set_regular_price( '11.00' );
		$product->set_cogs_value( 10.01 );
		$this->extra_id = $product->save();
		ProductChecker::check( $this->extra_id );
		Status::reset();
	}

	/**
	 * Render the tab for a view and return the HTML.
	 *
	 * @param string $view View key.
	 */
	private function tab( string $view = '' ): string {
		if ( '' !== $view ) {
			$_GET['view'] = $view;
		}
		ob_start();
		ProductsTable::render_tab();
		return (string) ob_get_clean();
	}

	/**
	 * Product names in the order the rows appear.
	 *
	 * @param string $html Tab HTML.
	 * @return list<string>
	 */
	private function names( string $html ): array {
		preg_match_all( '#<strong><a [^>]*>(.*?)</a></strong>#', $html, $m );
		return array_map( 'html_entity_decode', $m[1] );
	}

	public function test_needs_attention_is_in_the_documented_order() {
		$this->check_all();
		$this->assertSame( array( 'Free sample', 'Below cost tee', 'Thin margin mug', 'Sale poster' ), $this->names( $this->tab() ) );
	}

	public function test_other_views_and_exclusions() {
		$this->check_all();
		$this->assertSame( array( 'No cost cap' ), $this->names( $this->tab( 'no_cost' ) ) );
		// The parent variable product is not a row in the OK view; its three variations are.
		$this->assertEqualsCanonicalizing(
			$this->names_of( array( 'Good hoodie', 'Inherits', 'Own cost', 'Additive' ) ),
			$this->names( $this->tab( 'ok' ) )
		);
		$all = array();
		foreach ( array( 'attention', 'below_cost', 'sale_below_cost', 'under_min', 'no_cost', 'ok' ) as $view ) {
			$all = array_merge( $all, $this->names( $this->tab( $view ) ) );
		}
		foreach ( $this->names_of( array( 'Draft tee', 'Trashed tee', 'Guard bundle', 'Guard link', 'Guard variable tee' ) ) as $name ) {
			$this->assertNotContains( $name, $all );
		}
	}

	public function test_suggested_prices_and_fix_lines() {
		$this->check_all();
		$html = $this->tab();
		$this->assertMatchesRegularExpression( '#Thin margin mug.*?Margin 10\.00%\. Price for a 20\.00% margin: .*?56\.25#s', $html );
		$this->assertMatchesRegularExpression( '#Below cost tee.*?Break-even price: .*?22\.00.*?27\.50#s', $html );

		$this->add_rounding_tee();
		$html = $this->tab();
		$this->assertMatchesRegularExpression( '#Rounding tee.*?Margin 9\.00%\. Price for a 20\.00% margin: .*?12\.52#s', $html );
		$this->assertStringNotContainsString( '12.51', $html );
	}

	public function test_counts_match_status_and_evaluate_writes_nothing() {
		$this->check_all();
		$counts = Status::product_counts();
		$html   = $this->tab();
		$this->assertStringContainsString( '(' . ( $counts['below_cost'] + $counts['sale_below_cost'] + $counts['under_min'] ) . ')', $html );
		$this->assertStringContainsString( 'Below cost <span class="count">(' . $counts['below_cost'] . ')', $html );

		$writes = 0;
		$filter = static function ( $sql ) use ( &$writes ) {
			if ( preg_match( '/^\s*(INSERT|UPDATE|DELETE|REPLACE)/i', $sql ) ) {
				++$writes;
			}
			return $sql;
		};
		add_filter( 'query', $filter );
		ProductChecker::evaluate( wc_get_product( $this->ids['Thin margin mug'] ) );
		remove_filter( 'query', $filter );
		$this->assertSame( 0, $writes );
	}

	public function test_states() {
		$this->assertStringContainsString( 'No products checked yet.', $this->tab() );

		$this->check_all();
		$this->cogs( false );
		$this->assertStringContainsString( 'Results stored before Cost of Goods Sold was turned off. Checks are paused while it is off.', $this->tab() );
		update_option( CheckJob::STATE, array( 'last_full' => 1700000000 ) );
		$this->assertStringContainsString( 'Results from ' . wp_date( get_option( 'date_format' ), 1700000000 ) . '. Checks are paused', $this->tab() );
		$this->cogs( true );

		foreach ( array( 'Free sample', 'Below cost tee', 'Thin margin mug', 'Sale poster' ) as $name ) {
			update_post_meta( $this->ids[ $name ], '_perfguard_status', 'ok' );
		}
		Status::reset();
		$html = $this->tab();
		$this->assertStringContainsString( 'Nothing here.', $html );
		$this->assertStringContainsString( 'Every checked product is above cost and your minimum margin.', $html );
	}

	public function test_the_tab_stays_inside_the_query_budget() {
		$this->check_all();
		// Cold post caches, as on a fresh page load; options and the user are loaded by WordPress before our code runs.
		foreach ( $this->ids as $id ) {
			clean_post_cache( $id );
		}
		get_option( 'perfguard_jobs' );
		Status::reset();
		global $wpdb;
		$before = $wpdb->num_queries;
		$this->tab();
		$this->assertLessThanOrEqual( 15, $wpdb->num_queries - $before );
	}
}
