<?php
/**
 * Must never 1: the plugin writes only its own meta (SPEC §6.1, §12).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests;

use Performant\DropshippingGuard\OrderChecker;
use Performant\DropshippingGuard\ProductChecker;
use Performant\DropshippingGuard\Settings;
use WP_UnitTestCase;

/**
 * Product flows leave every lab product unchanged but for our keys.
 */
class SnapshotTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		\GuardLab::store();
	}

	public function tear_down() {
		\GuardLab::teardown();
		parent::tear_down();
	}

	public function test_checking_every_lab_item_changes_nothing_else(): void {
		$ids    = \GuardLab::products();
		$before = \GuardLab::snapshot();
		foreach ( $ids as $id ) {
			ProductChecker::check( $id );
		}
		$this->assertEquals( $before, \GuardLab::snapshot() );
	}

	public function test_v2_order_checks_change_nothing_else(): void {
		update_option(
			Settings::OPTION,
			array(
				'ship_in'     => true,
				'fees_in'     => true,
				'extra_rules' => array(
					array(
						'scope'   => 'all',
						'id'      => '',
						'fixed'   => '1.00',
						'percent' => '2',
						'of'      => 'total',
					),
				),
				'rates'       => array(
					'EUR' => array(
						'rate'  => '1.45',
						'saved' => 1,
					),
				),
			)
		);
		$ids    = \GuardOrders::orders();
		$before = \GuardLab::snapshot();
		foreach ( $ids as $id ) {
			OrderChecker::check( $id );
		}
		$this->assertEquals( $before, \GuardLab::snapshot() );
		foreach ( $ids as $id ) {
			foreach ( wc_get_order( $id )->get_meta_data() as $m ) {
				$this->assertMatchesRegularExpression( '/^_perfguard_(lab_order|status|checked|revenue|cost|margin|margin_pct)$|^(?!_perfguard_)/', $m->key );
			}
		}
		\GuardOrders::teardown();
	}
}
