<?php
/**
 * ProductRules: SPEC §8 F1 worked examples.
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests\Rules;

use InvalidArgumentException;
use Performant\DropshippingGuard\Rules\ProductRules;
use WP_UnitTestCase;

/**
 * Covers src/Rules/ProductRules.php.
 */
class ProductRulesTest extends WP_UnitTestCase {

	/**
	 * Facts for the 13% store, with overrides.
	 *
	 * @param array $o Overrides.
	 * @phpstan-param array<string, mixed> $o
	 * @return array<string, mixed>
	 */
	private function in( array $o ): array {
		return $o + array(
			'published'    => true,
			'price'        => '30',
			'sale_price'   => '',
			'cost'         => 18.0,
			'min_margin'   => 0.0,
			'includes_tax' => false,
			'taxable'      => true,
			'rates'        => array(
				1 => array(
					'rate'     => 13.0,
					'label'    => 'HST',
					'shipping' => 'yes',
					'compound' => 'no',
				),
			),
			'decimals'     => 2,
		);
	}

	/**
	 * The worked-examples table: price, sale, cost, minimum, incl. tax, status, price excl. tax, margin %, suggested.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public function rows(): array {
		return array(
			'below cost'     => array( '20', '', 22.0, 0.0, false, 'below_cost', 20.0, -10.0, 22.0 ),
			'under min tax'  => array( '25', '', 18.0, 20.0, true, 'under_min', 22.12, 18.63, 25.43 ),
			'ok tax'         => array( '25.43', '', 18.0, 20.0, true, 'ok', 22.5, 20.0, null ),
			'under min'      => array( '25', '', 18.0, 30.0, false, 'under_min', 25.0, 28.0, 25.72 ),
			'sale'           => array( '30', '15', 18.0, 0.0, false, 'sale_below_cost', 30.0, 40.0, null ),
			'below and sale' => array( '20', '15', 22.0, 0.0, false, 'below_cost', 20.0, -10.0, 22.0 ),
			'no cost'        => array( '30', '', 0.0, 20.0, false, 'no_cost', 30.0, null, null ),
			'price 0'        => array( '0', '', 5.0, 20.0, false, 'below_cost', 0.0, null, 6.25 ),
			'suggestion'     => array( '25.45', '', 18.01, 20.0, true, 'ok', 22.52, 20.03, null ),
		);
	}

	/**
	 * Each worked example.
	 *
	 * @dataProvider rows
	 * @param string     $price     Price.
	 * @param string     $sale      Sale price.
	 * @param float      $cost      Cost.
	 * @param float      $min       Minimum margin.
	 * @param bool       $incl      Prices include tax.
	 * @param string     $status    Status.
	 * @param float      $price_ex  Price excl. tax.
	 * @param float|null $pct       Margin %.
	 * @param float|null $suggested Suggested.
	 */
	public function test_worked_examples( string $price, string $sale, float $cost, float $min, bool $incl, string $status, float $price_ex, ?float $pct, ?float $suggested ): void {
		$r = ProductRules::evaluate(
			$this->in(
				array(
					'price'        => $price,
					'sale_price'   => $sale,
					'cost'         => $cost,
					'min_margin'   => $min,
					'includes_tax' => $incl,
				)
			)
		);
		$this->assertSame( $status, $r['status'] );
		$this->assertEqualsWithDelta( $price_ex, $r['price_ex'], 0.0001 );
		$this->assertSame( $pct, $r['margin_pct'] );
		$this->assertSame( $suggested, $r['suggested'] );
		if ( '0' === $price ) {
			$this->assertSame( -999999.0, $r['sort'] );
		}
	}

	public function test_no_cost_is_never_ok(): void {
		foreach ( array( '0', '1', '999' ) as $price ) {
			$r = ProductRules::evaluate(
				$this->in(
					array(
						'price' => $price,
						'cost'  => 0.0,
					)
				)
			);
			$this->assertSame( 'no_cost', $r['status'] );
		}
	}

	public function test_not_for_sale(): void {
		$this->assertSame( 'not_for_sale', ProductRules::evaluate( $this->in( array( 'price' => '' ) ) )['status'] );
		$this->assertSame( 'not_for_sale', ProductRules::evaluate( $this->in( array( 'published' => false ) ) )['status'] );
		$r = ProductRules::evaluate(
			$this->in(
				array(
					'price' => '0',
					'cost'  => 5.0,
				)
			)
		);
		$this->assertSame( 'below_cost', $r['status'] );
	}

	public function test_sale_equal_to_price_is_ignored(): void {
		foreach ( array( '30', '30.00' ) as $sale ) {
			$r = ProductRules::evaluate(
				$this->in(
					array(
						'sale_price' => $sale,
						'cost'       => 30.0,
					)
				)
			);
			$this->assertSame( 'ok', $r['status'] );
		}
	}

	public function test_sort_is_clamped(): void {
		// Margin % is at most 100, so only the lower clamp is reachable from real facts.
		$r = ProductRules::evaluate(
			$this->in(
				array(
					'price' => '0.01',
					'cost'  => 1000000.0,
				)
			)
		);
		$this->assertSame( -999998.0, $r['sort'] );
	}

	public function test_missing_key_throws(): void {
		$this->expectException( InvalidArgumentException::class );
		ProductRules::evaluate( array() );
	}

	public function test_labels_and_fix(): void {
		$this->assertSame( 'Under your minimum', ProductRules::label( 'under_min' ) );
		$this->assertSame( '', ProductRules::fix( ProductRules::evaluate( $this->in( array() ) ), 0.0 ) );
		update_option( 'woocommerce_currency', 'CAD' );
		update_option( 'woocommerce_currency_pos', 'left' );
		$r = ProductRules::evaluate(
			$this->in(
				array(
					'price' => '20',
					'cost'  => 22.0,
				)
			)
		);
		$this->assertSame( 'The price excl. tax is $20.00, below the cost of $22.00. Break-even price: $22.00.', ProductRules::fix( $r, 0.0 ) );
	}

	/**
	 * The CAD store the fix texts are checked against (2 decimals, symbol on the left).
	 */
	private function use_cad_store(): void {
		update_option( 'woocommerce_currency', 'CAD' );
		update_option( 'woocommerce_currency_pos', 'left' );
	}

	public function test_fix_no_cost_text(): void {
		$r = ProductRules::evaluate( $this->in( array( 'cost' => 0.0 ) ) );
		$this->assertSame( 'no_cost', $r['status'] );
		$this->assertSame( 'Enter a Cost of goods for this product (General tab) or this variation.', ProductRules::fix( $r, 0.0 ) );
	}

	public function test_fix_sale_below_cost_text(): void {
		$this->use_cad_store();
		$r = ProductRules::evaluate(
			$this->in(
				array(
					'price'      => '30',
					'sale_price' => '15',
					'cost'       => 18.0,
				)
			)
		);
		$this->assertSame( 'sale_below_cost', $r['status'] );
		$this->assertSame( 'A scheduled sale price of $15.00 is below the cost of $18.00.', ProductRules::fix( $r, 0.0 ) );
	}

	public function test_fix_under_min_text(): void {
		$this->use_cad_store();
		$r = ProductRules::evaluate(
			$this->in(
				array(
					'price'      => '25',
					'cost'       => 18.0,
					'min_margin' => 30.0,
				)
			)
		);
		$this->assertSame( 'under_min', $r['status'] );
		// The % signs are escaped in the format string; each number must be followed by exactly one %.
		$this->assertSame( 'Margin 28.00%. Price for a 30.00% margin: $25.72.', ProductRules::fix( $r, 30.0 ) );
	}
}
