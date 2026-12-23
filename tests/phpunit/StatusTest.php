<?php
/**
 * Status: SPEC §8 F5 header and counts.
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests;

use Performant\DropshippingGuard\Jobs\CheckJob;
use Performant\DropshippingGuard\Settings;
use Performant\DropshippingGuard\Status;
use WP_UnitTestCase;

/**
 * Covers src/Status.php.
 */
class StatusTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'GuardLab' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		$this->cogs( true );
		delete_option( CheckJob::STATE );
		delete_option( Settings::OPTION );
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
}
