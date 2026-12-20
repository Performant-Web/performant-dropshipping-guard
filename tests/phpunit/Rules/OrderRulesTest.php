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
	 * Fix texts for the result table.
	 */
	public function test_fix_texts(): void {
		$in    = $this->in_eur();
		$other = OrderRules::evaluate( $in );
		$this->assertSame( 'Costs are in CAD; this order is in EUR.', OrderRules::fix( $other, 20.0, 'EUR', 'CAD' ) );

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
}
