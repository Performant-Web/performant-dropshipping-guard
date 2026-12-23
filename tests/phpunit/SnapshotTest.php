<?php
/**
 * Must never 1: the plugin writes only its own meta (SPEC §6.1, §12).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests;

use Performant\DropshippingGuard\ProductChecker;
use WP_UnitTestCase;

/**
 * Product flows leave every lab product unchanged but for our keys.
 */
class SnapshotTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'GuardLab' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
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
}
