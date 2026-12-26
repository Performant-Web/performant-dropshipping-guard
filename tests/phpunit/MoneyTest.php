<?php
/**
 * Money: SPEC §8 F1 arithmetic.
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests;

use InvalidArgumentException;
use Performant\DropshippingGuard\Money;
use WP_UnitTestCase;

/**
 * Covers src/Money.php.
 */
class MoneyTest extends WP_UnitTestCase {

	/**
	 * 13% base rates.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function hst(): array {
		return array(
			1 => array(
				'rate'     => 13.0,
				'label'    => 'HST',
				'shipping' => 'yes',
				'compound' => 'no',
			),
		);
	}

	/**
	 * Run one worked example.
	 *
	 * @param float $price Price.
	 * @param float $cost  Cost.
	 * @param float $min   Minimum margin %.
	 * @param bool  $incl  Prices include tax.
	 * @return array<int, float|null>
	 */
	private function row( float $price, float $cost, float $min, bool $incl ): array {
		$ex = Money::price_ex( $price, $incl, true, $this->hst(), 2 );
		$mg = Money::margin( $ex, $cost, 2 );
		return array( $ex, Money::margin_pct( $ex, $mg ), Money::suggested( $cost, $min, $incl, true, $this->hst(), 2 ) );
	}

	public function test_worked_examples() {
		$this->assertSame( array( 20.0, -10.0, 22.0 ), $this->row( 20.0, 22.0, 0, false ) );
		$this->assertSame( array( 22.12, 18.63, 25.43 ), $this->row( 25.0, 18.0, 20, true ) );
		$this->assertSame( array( 22.5, 20.0, 25.43 ), $this->row( 25.43, 18.0, 20, true ) );
		$this->assertSame( array( 25.0, 28.0, 25.72 ), $this->row( 25.0, 18.0, 30, false ) );
		$this->assertSame( array( 0.0, null, 6.25 ), $this->row( 0.0, 5.0, 20, false ) );
		$this->assertSame( array( 22.52, 20.03 ), array_slice( $this->row( 25.45, 18.01, 20, true ), 0, 2 ) );
		$this->assertSame( 25.45, Money::suggested( 18.01, 20, true, true, $this->hst(), 2 ) );
	}

	public function test_sweep_never_below_margin() {
		for ( $i = 0; $i <= 28571; $i++ ) {
			$cost = ( 1 + 7 * $i ) / 100;
			if ( $cost > 2000 ) {
				break;
			}
			$price = Money::suggested( $cost, 20, true, true, $this->hst(), 2 );
			$ex    = Money::price_ex( $price, true, true, $this->hst(), 2 );
			$mg    = Money::margin( $ex, $cost, 2 );
			$this->assertGreaterThan( 0, $mg, "cost $cost" );
			$this->assertGreaterThanOrEqual( 20.0, Money::margin_pct( $ex, $mg ), "cost $cost" );
		}
	}

	public function test_untaxed_zero_rate_and_compound() {
		$this->assertSame( 25.0, Money::price_ex( 25.0, true, false, $this->hst(), 2 ) );
		$zero = array(
			1 => array(
				'rate'     => 0.0,
				'label'    => 'Zero',
				'shipping' => 'yes',
				'compound' => 'no',
			),
		);
		$this->assertSame( 25.0, Money::price_ex( 25.0, true, true, $zero, 2 ) );
		$compound = array(
			1 => array(
				'rate'     => 5.0,
				'label'    => 'A',
				'shipping' => 'yes',
				'compound' => 'no',
			),
			2 => array(
				'rate'     => 8.0,
				'label'    => 'B',
				'shipping' => 'yes',
				'compound' => 'yes',
			),
		);
		$this->assertSame( 88.18, Money::price_ex( 100.0, true, true, $compound, 2 ) );
	}

	public function test_rounding_and_format() {
		$this->assertSame( 22.5, Money::round_up( 22.5, 2 ) );
		$this->assertSame( 22.51, Money::round_up( 22.501, 2 ) );
		$this->assertSame( '0.00', Money::format( -0.001, 2 ) );
		$this->assertSame( '22.50', Money::format( 22.5, 2 ) );
	}

	public function test_margin_out_of_range_throws() {
		$this->expectException( InvalidArgumentException::class );
		Money::suggested( 10, 96, true, true, $this->hst(), 2 );
	}

	public function test_convert() {
		$this->assertSame( 58.0, Money::convert( 40.0, 1.45, 2 ) );
		$this->assertSame( 0.01, Money::convert( 0.01, 1.234567, 2 ) );
		$this->assertSame( 0.13, Money::convert( 0.1, 1.25, 2 ) );
	}
}
