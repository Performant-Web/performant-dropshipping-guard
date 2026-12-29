<?php
/**
 * OrderRules: SPEC §8 F3 worked examples and result table.
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests\Rules;

use InvalidArgumentException;
use Performant\DropshippingGuard\Rules\OrderRules;
use WP_UnitTestCase;

/**
 * Covers src/Rules/OrderRules.php.
 */
class OrderRulesTest extends WP_UnitTestCase {

	/**
	 * Facts for a CAD store and a CAD order, with overrides.
	 *
	 * @param array $o Overrides.
	 * @phpstan-param array<string, mixed> $o
	 * @return array<string, mixed>
	 */
	private function in( array $o ): array {
		return $o + array(
			'lines'          => array(),
			'order_currency' => 'CAD',
			'store_currency' => 'CAD',
			'min_margin'     => 20.0,
			'decimals'       => 2,
		);
	}

	/**
	 * A EUR order in a CAD store, with one line.
	 *
	 * @return array<string, mixed>
	 */
	private function in_eur(): array {
		return $this->in(
			array(
				'lines'          => array( $this->line( 1, 50.0, 10.0 ) ),
				'order_currency' => 'EUR',
			)
		);
	}

	/**
	 * One product line.
	 *
	 * @param int   $id      Item id.
	 * @param float $revenue Line revenue.
	 * @param float $cost    Line cost.
	 * @return array<string, mixed>
	 */
	private function line( int $id, float $revenue, float $cost ): array {
		return array(
			'item_id' => $id,
			'revenue' => $revenue,
			'cost'    => $cost,
		);
	}

	/**
	 * The worked-examples table (SPEC §8 F3, minimum 20, 2 decimals).
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public function rows(): array {
		return array(
			array( array( $this->line( 1, 40.0, 36.0 ), $this->line( 2, 15.0, 18.0 ) ), 55.0, 54.0, 1.0, 1.82, 'below_cost' ),
			array( array( $this->line( 1, 50.0, 45.0 ) ), 50.0, 45.0, 5.0, 10.0, 'under_min' ),
			array( array( $this->line( 1, 50.0, 30.0 ) ), 50.0, 30.0, 20.0, 40.0, 'ok' ),
			array( array( $this->line( 1, 50.0, 30.0 ), $this->line( 2, 20.0, 0.0 ) ), 50.0, 30.0, 20.0, 40.0, 'ok' ),
			array( array( $this->line( 1, 0.0, 18.0 ) ), 0.0, 18.0, -18.0, null, 'below_cost' ),
		);
	}

	/**
	 * Each worked example gives its sums, margin % and status.
	 *
	 * @dataProvider rows
	 * @param array      $lines   Lines.
	 * @param float      $r       Revenue.
	 * @param float      $c       Cost.
	 * @param float      $m       Margin.
	 * @param float|null $pct     Margin %.
	 * @param string     $status  Status.
	 */
	public function test_worked_examples( array $lines, float $r, float $c, float $m, ?float $pct, string $status ): void {
		$out = OrderRules::evaluate( $this->in( array( 'lines' => $lines ) ) );
		$this->assertSame( $status, $out['status'] );
		$this->assertSame( $r, $out['revenue'] );
		$this->assertSame( $c, $out['cost'] );
		$this->assertSame( $m, $out['margin'] );
		$this->assertSame( $pct, $out['margin_pct'] );
	}

	/**
	 * The line without cost is marked, the line below cost is marked.
	 */
	public function test_lines_are_marked(): void {
		$lines = array( $this->line( 1, 40.0, 36.0 ), $this->line( 2, 15.0, 18.0 ), $this->line( 3, 20.0, 0.0 ) );
		$out   = OrderRules::evaluate( $this->in( array( 'lines' => $lines ) ) );
		$this->assertFalse( $out['lines'][0]['without_cost'] );
		$this->assertFalse( $out['lines'][0]['below'] );
		$this->assertFalse( $out['lines'][1]['without_cost'] );
		$this->assertTrue( $out['lines'][1]['below'] );
		$this->assertTrue( $out['lines'][2]['without_cost'] );
		$this->assertFalse( $out['lines'][2]['below'] );
	}

	/**
	 * An order in another currency is not checked, whatever its lines.
	 */
	public function test_other_currency_is_not_checked(): void {
		$in  = $this->in_eur();
		$out = OrderRules::evaluate( $in );
		$this->assertSame( 'other_currency', $out['status'] );
		$this->assertNull( $out['revenue'] );
		$this->assertNull( $out['cost'] );
		$this->assertNull( $out['margin'] );
		$this->assertNull( $out['margin_pct'] );
	}

	/**
	 * No product line at all is no cost, as is a line with cost 0.
	 */
	public function test_no_cost_when_no_line_has_cost(): void {
		$this->assertSame( 'no_cost', OrderRules::evaluate( $this->in( array() ) )['status'] );
		$out = OrderRules::evaluate( $this->in( array( 'lines' => array( $this->line( 1, 50.0, 0.0 ) ) ) ) );
		$this->assertSame( 'no_cost', $out['status'] );
		$this->assertNotSame( 'ok', $out['status'] );
		$this->assertNull( $out['margin'] );
	}

	/**
	 * SPEC §12 edge case: an order with only a fee line has no product cost, so it is no_cost with R and C empty.
	 */
	public function test_fee_only_order_is_no_cost(): void {
		$in  = $this->in(
			array(
				'lines'         => array(),
				'extra_revenue' => array( 10.0 ),
			)
		);
		$out = OrderRules::evaluate( $in );
		$this->assertSame( 'no_cost', $out['status'] );
		$this->assertNull( $out['revenue'] );
		$this->assertNull( $out['cost'] );
		$this->assertNull( $out['margin'] );
		$this->assertNull( $out['margin_pct'] );
	}

	/**
	 * A cost that rounds to 0 is without cost.
	 */
	public function test_cost_rounding_to_zero_is_without_cost(): void {
		$out = OrderRules::evaluate( $this->in( array( 'lines' => array( $this->line( 1, 50.0, 0.001 ) ) ) ) );
		$this->assertSame( 'no_cost', $out['status'] );
		$this->assertTrue( $out['lines'][0]['without_cost'] );
	}

	/**
	 * A missing input key throws.
	 */
	public function test_missing_key_throws(): void {
		$in = $this->in( array() );
		unset( $in['min_margin'] );
		$this->expectException( InvalidArgumentException::class );
		OrderRules::evaluate( $in );
	}

	/**
	 * Each key products_revenue() reads is required, as evaluate() requires it.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function products_revenue_keys(): array {
		return array(
			'lines'          => array( 'lines' ),
			'order_currency' => array( 'order_currency' ),
			'store_currency' => array( 'store_currency' ),
			'decimals'       => array( 'decimals' ),
		);
	}

	/**
	 * A missing input key throws in products_revenue() too, with evaluate()'s message.
	 *
	 * @dataProvider products_revenue_keys
	 * @param string $key Key to omit.
	 */
	public function test_products_revenue_missing_key_throws( string $key ): void {
		$in = $this->in( array( 'lines' => array( $this->line( 1, 50.0, 30.0 ) ) ) );
		unset( $in[ $key ] );
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( "Missing input key: $key" );
		OrderRules::products_revenue( $in );
	}

	/**
	 * Fix texts for the result table.
	 */
	public function test_fix_texts(): void {
		$in    = $this->in_eur();
		$other = OrderRules::evaluate( $in );
		$this->assertSame( 'Costs are in CAD; this order is in EUR. Add a rate for EUR in Settings, then press Check again.', OrderRules::fix( $other, 20.0, 'EUR', 'CAD' ) );

		$under = OrderRules::evaluate( $this->in( array( 'lines' => array( $this->line( 1, 50.0, 45.0 ) ) ) ) );
		$this->assertSame( 'Margin 10.00%, under your 20.00% minimum.', OrderRules::fix( $under, 20.0, 'CAD', 'CAD' ) );

		$below = OrderRules::evaluate( $this->in( array( 'lines' => array( $this->line( 1, 15.0, 18.0 ) ) ) ) );
		$this->assertSame( "Check the supplier's price before you place this order. The lines below cost are marked.", OrderRules::fix( $below, 20.0, 'CAD', 'CAD' ) );

		$ok = OrderRules::evaluate( $this->in( array( 'lines' => array( $this->line( 1, 50.0, 30.0 ) ) ) ) );
		$this->assertSame( '', OrderRules::fix( $ok, 20.0, 'CAD', 'CAD' ) );
	}

	/**
	 * Labels for every slug; flagged statuses.
	 */
	public function test_labels_and_flags(): void {
		$this->assertSame( 'Not checked: other currency', OrderRules::label( 'other_currency' ) );
		$this->assertSame( 'No cost recorded', OrderRules::label( 'no_cost' ) );
		$this->assertSame( 'Sold below cost', OrderRules::label( 'below_cost' ) );
		$this->assertSame( 'Under your minimum', OrderRules::label( 'under_min' ) );
		$this->assertSame( 'OK', OrderRules::label( 'ok' ) );

		$this->assertTrue( OrderRules::is_flagged( 'below_cost' ) );
		$this->assertTrue( OrderRules::is_flagged( 'under_min' ) );
		$this->assertFalse( OrderRules::is_flagged( 'ok' ) );
		$this->assertFalse( OrderRules::is_flagged( 'no_cost' ) );
		$this->assertFalse( OrderRules::is_flagged( null ) );
	}

	public function test_rate_converts_line_revenue_not_cost(): void {
		$base = array(
			'lines'          => array( $this->line( 1, 40.0, 50.0 ) ),
			'order_currency' => 'EUR',
		);
		$in   = $this->in( $base + array( 'rate' => 1.45 ) );
		$out  = OrderRules::evaluate( $in );
		$this->assertSame( 58.0, $out['revenue'] );
		$this->assertSame( 58.0, $out['lines'][0]['revenue'] );
		$this->assertSame( 'under_min', $out['status'] );
		$this->assertSame( 'ok', OrderRules::evaluate( array( 'min_margin' => 0.0 ) + $in )['status'] );
		$this->assertSame( 58.0, OrderRules::products_revenue( $in ) );

		$none = $this->in( $base );
		$this->assertNull( OrderRules::products_revenue( $none ) );
		$this->assertSame( 'other_currency', OrderRules::evaluate( $none )['status'] );
	}

	public function test_extra_revenue_adds_to_r_only(): void {
		$lines = array( 'lines' => array( $this->line( 1, 50.0, 30.0 ) ) );
		$out   = OrderRules::evaluate( $this->in( $lines + array( 'extra_revenue' => array( 8.0 ) ) ) );
		$this->assertSame( 58.0, $out['revenue'] );
		$this->assertSame( 30.0, $out['cost'] );
		$this->assertSame( 28.0, $out['margin'] );
		$this->assertSame( 48.28, $out['margin_pct'] );
		$out = OrderRules::evaluate( $this->in( $lines + array( 'extra_revenue' => array( -5.0 ) ) ) );
		$this->assertSame( 45.0, $out['revenue'] );
		$out = OrderRules::evaluate( $this->in( array( 'extra_revenue' => array( 8.0 ) ) ) );
		$this->assertSame( 'no_cost', $out['status'] );
	}

	public function test_extra_cost(): void {
		$lines = array( 'lines' => array( $this->line( 1, 20.0, 17.0 ) ) );
		$out   = OrderRules::evaluate( $this->in( $lines + array( 'extra_cost' => 4.0 ) ) );
		$this->assertSame( -1.0, $out['margin'] );
		$this->assertSame( 'below_cost', $out['status'] );
		$this->assertTrue( $out['extra_only'] );
		$this->assertSame( 'Extra costs take this order below cost.', OrderRules::fix( $out, 20.0, 'CAD', 'CAD' ) );

		$none = array( 'lines' => array( $this->line( 1, 20.0, 0.0 ) ) );
		$out  = OrderRules::evaluate( $this->in( $none + array( 'extra_cost' => 4.0 ) ) );
		$this->assertSame( 'no_cost', $out['status'] );
		$this->assertNull( $out['cost'] );

		$ok  = array( 'lines' => array( $this->line( 1, 50.0, 30.0 ) ) );
		$out = OrderRules::evaluate( $this->in( $ok + array( 'extra_cost' => 1.75 ) ) );
		$this->assertSame( 31.75, $out['cost'] );
		$this->assertSame( 18.25, $out['margin'] );
		$this->assertSame( 36.5, $out['margin_pct'] );
		$this->assertFalse( $out['extra_only'] );
	}
}
