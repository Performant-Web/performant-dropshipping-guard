<?php
/**
 * ExtraCosts: SPEC §8 F7 worked examples and edge cases.
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests\Rules;

use Performant\DropshippingGuard\Rules\ExtraCosts;
use WP_UnitTestCase;

/**
 * Covers src/Rules/ExtraCosts.php.
 */
class ExtraCostsTest extends WP_UnitTestCase {

	/**
	 * A stored rule, as Settings::extra_rules() returns it.
	 *
	 * @param string $scope   all, gateway or shipping.
	 * @param string $id      Gateway or shipping method id; '' for all.
	 * @param string $fixed   Fixed amount.
	 * @param string $percent Percent.
	 * @param string $of      total or products.
	 * @return array<string, string>
	 */
	private function rule( string $scope, string $id, string $fixed, string $percent, string $of = 'total' ): array {
		return array(
			'scope'   => $scope,
			'id'      => $id,
			'fixed'   => $fixed,
			'percent' => $percent,
			'of'      => $of,
		);
	}

	/**
	 * An order's figures, with overrides.
	 *
	 * @param array $o Overrides.
	 * @phpstan-param array<string, mixed> $o
	 * @return array<string, mixed>
	 */
	private function order( array $o = array() ): array {
		return $o + array(
			'gateway'  => '',
			'shipping' => array(),
			'total'    => 0.0,
			'products' => 0.0,
		);
	}

	/**
	 * F7's first criterion: a Stripe rule on a paid Stripe order.
	 */
	public function test_gateway_rule_on_matching_gateway(): void {
		$rules = array( $this->rule( 'gateway', 'stripe', '0.30', '2.9' ) );
		$order = $this->order(
			array(
				'gateway' => 'stripe',
				'total'   => 50.0,
			)
		);

		$this->assertSame( 1.75, ExtraCosts::amount( $rules, $order, 2 ) );
	}

	/**
	 * A gateway rule does not apply to an order paid another way.
	 */
	public function test_gateway_rule_ignores_other_gateway(): void {
		$rules = array( $this->rule( 'gateway', 'stripe', '0.30', '2.9' ) );
		$order = $this->order(
			array(
				'gateway' => 'paypal',
				'total'   => 50.0,
			)
		);

		$this->assertSame( 0.0, ExtraCosts::amount( $rules, $order, 2 ) );
	}

	/**
	 * An "all" rule applies to every order, whatever its gateway or shipping.
	 */
	public function test_all_rule_applies_to_every_order(): void {
		$rules = array( $this->rule( 'all', '', '4.00', '0' ) );

		$this->assertSame( 4.0, ExtraCosts::amount( $rules, $this->order(), 2 ) );
		$order = $this->order(
			array(
				'gateway'  => 'stripe',
				'shipping' => array( 'flat_rate' ),
			)
		);

		$this->assertSame( 4.0, ExtraCosts::amount( $rules, $order, 2 ) );
	}

	/**
	 * A shipping rule applies to an order with that method, not to one without it.
	 */
	public function test_shipping_rule_matches_method(): void {
		$rules = array( $this->rule( 'shipping', 'flat_rate', '2.00', '0' ) );

		$this->assertSame( 2.0, ExtraCosts::amount( $rules, $this->order( array( 'shipping' => array( 'flat_rate' ) ) ), 2 ) );
		$this->assertSame( 0.0, ExtraCosts::amount( $rules, $this->order( array( 'shipping' => array( 'local_pickup' ) ) ), 2 ) );
	}

	/**
	 * Two shipping lines of the same method: the rule is applied once.
	 */
	public function test_shipping_rule_applied_once_for_repeated_method(): void {
		$rules = array( $this->rule( 'shipping', 'flat_rate', '2.00', '0' ) );
		$order = $this->order( array( 'shipping' => array( 'flat_rate', 'flat_rate' ) ) );

		$this->assertSame( 2.0, ExtraCosts::amount( $rules, $order, 2 ) );
	}

	/**
	 * A percentage rule on an order whose total is 0 leaves the fixed part only.
	 */
	public function test_percent_on_zero_total_keeps_fixed_part(): void {
		$rules = array( $this->rule( 'all', '', '1.00', '10' ) );

		$this->assertSame( 1.0, ExtraCosts::amount( $rules, $this->order( array( 'total' => 0.0 ) ), 2 ) );
	}

	/**
	 * "of products" uses the product revenue R, not the order total.
	 */
	public function test_of_products_uses_products_base(): void {
		$rules = array( $this->rule( 'all', '', '0', '10', 'products' ) );
		$order = $this->order(
			array(
				'total'    => 100.0,
				'products' => 40.0,
			)
		);

		$this->assertSame( 4.0, ExtraCosts::amount( $rules, $order, 2 ) );
	}

	/**
	 * Two applying rules: each is rounded, then the amounts are summed and rounded.
	 */
	public function test_applying_rules_sum_their_rounded_amounts(): void {
		$rules = array(
			$this->rule( 'gateway', 'stripe', '0.30', '2.9' ),
			$this->rule( 'all', '', '1.00', '0' ),
		);
		$order = $this->order(
			array(
				'gateway' => 'stripe',
				'total'   => 50.0,
			)
		);

		$this->assertSame( 2.75, ExtraCosts::amount( $rules, $order, 2 ) );
	}

	/**
	 * Half up on a rule's own amount: 2.5% of 0.10 is 0.0025, which rounds to 0.00.
	 */
	public function test_rounding_is_half_up_per_rule(): void {
		$rules = array( $this->rule( 'all', '', '0', '2.5' ) );
		$order = $this->order( array( 'total' => 0.10 ) );

		$this->assertSame( 0.0, ExtraCosts::amount( $rules, $order, 2 ) );
	}

	/**
	 * Half up on a fixed amount: 0.005 becomes 0.01.
	 */
	public function test_rounding_is_half_up_on_fixed_amount(): void {
		$rules = array( $this->rule( 'all', '', '0.005', '0' ) );

		$this->assertSame( 0.01, ExtraCosts::amount( $rules, $this->order(), 2 ) );
	}

	/**
	 * No rules, or none matching: 0.0.
	 */
	public function test_no_rule_applies_gives_zero(): void {
		$order = $this->order(
			array(
				'gateway' => 'stripe',
				'total'   => 50.0,
			)
		);

		$this->assertSame( 0.0, ExtraCosts::amount( array(), $order, 2 ) );
		$this->assertSame( 0.0, ExtraCosts::sum( array(), $order, 2 ) );
		$this->assertSame( 0.0, ExtraCosts::amount( array( $this->rule( 'shipping', 'flat_rate', '2', '0' ) ), $order, 2 ) );
	}

	/**
	 * A rule that outlives its gateway still applies to an order that carries its id.
	 */
	public function test_rule_for_removed_gateway_still_applies(): void {
		$rules = array( $this->rule( 'gateway', 'gone_gateway', '1.50', '0' ) );

		$this->assertSame( 1.5, ExtraCosts::amount( $rules, $this->order( array( 'gateway' => 'gone_gateway' ) ), 2 ) );
	}

	/**
	 * The total of the rounded per-rule amounts: the figure the filter sees before rounding.
	 */
	public function test_sum_is_total_of_rounded_amounts(): void {
		$rules = array(
			$this->rule( 'gateway', 'stripe', '0.30', '2.9' ),
			$this->rule( 'all', '', '1.00', '0' ),
		);
		$order = $this->order(
			array(
				'gateway' => 'stripe',
				'total'   => 50.0,
			)
		);

		$this->assertSame( 2.75, ExtraCosts::sum( $rules, $order, 2 ) );
	}
}
