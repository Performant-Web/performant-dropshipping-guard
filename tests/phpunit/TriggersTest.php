<?php
/**
 * Listeners triggers: SPEC §8 F1 When it runs (tax rates, settings, the Cost of Goods Sold switch).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests;

use Automattic\WooCommerce\Internal\Features\FeaturesController;
use Performant\DropshippingGuard\Core\Jobs;
use Performant\DropshippingGuard\Jobs\CheckJob;
use Performant\DropshippingGuard\Listeners;
use WC_Tax;
use WP_UnitTestCase;

/**
 * Covers Listeners::register_triggers() and flush_triggers().
 */
class TriggersTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'GuardLab' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
		update_option( 'perfguard_version', '1' );
		Jobs::use_runner( 'wp-cron' );
		CheckJob::register();
		\GuardLab::store();
		Listeners::flush();
		Listeners::flush_triggers();
		$this->clear_runs();
	}

	public function tear_down() {
		Listeners::flush_triggers();
		$this->clear_runs();
		\GuardLab::teardown();
		parent::tear_down();
	}

	private function clear_runs(): void {
		delete_option( 'perfguard_jobs' );
		delete_option( 'perfguard_state' );
		delete_option( 'perfguard_pending' );
	}

	private function cogs( bool $on ): void {
		wc_get_container()->get( FeaturesController::class )->change_feature_enable( 'cost_of_goods_sold', $on );
	}

	private function started(): bool {
		Listeners::flush_triggers();
		return Jobs::running( CheckJob::JOB ) && 'full' === CheckJob::progress()['kind'];
	}

	private function rate(): array {
		return array(
			'tax_rate_country' => 'CA',
			'tax_rate_state'   => '',
			'tax_rate'         => '5.0000',
			'tax_rate_name'    => 'Trigger',
			'tax_rate_class'   => '',
		);
	}

	public function test_adding_a_tax_rate_starts_a_full_run(): void {
		WC_Tax::_insert_tax_rate( $this->rate() );
		$this->assertTrue( $this->started() );
	}

	public function test_updating_a_tax_rate_starts_a_full_run(): void {
		$id = WC_Tax::_insert_tax_rate( $this->rate() );
		Listeners::flush_triggers();
		$this->clear_runs();
		WC_Tax::_update_tax_rate( $id, array( 'tax_rate' => '7.0000' ) + $this->rate() );
		$this->assertTrue( $this->started() );
	}

	public function test_deleting_a_tax_rate_starts_a_full_run(): void {
		$id = WC_Tax::_insert_tax_rate( $this->rate() );
		Listeners::flush_triggers();
		$this->clear_runs();
		WC_Tax::_delete_tax_rate( $id );
		$this->assertTrue( $this->started() );
	}

	public function test_each_setting_starts_a_run_when_changed_and_not_when_the_same(): void {
		$values = array(
			'woocommerce_prices_include_tax' => 'yes',
			'woocommerce_calc_taxes'         => 'no',
			'woocommerce_price_num_decimals' => '3',
			'woocommerce_default_country'    => 'DE',
			'woocommerce_currency'           => 'EUR',
		);
		foreach ( $values as $name => $value ) {
			$this->clear_runs();
			update_option( $name, $value );
			$this->assertTrue( $this->started(), $name . ' changed' );
			$this->clear_runs();
			update_option( $name, $value );
			$this->assertFalse( $this->started(), $name . ' unchanged' );
		}
	}

	public function test_one_request_with_many_changes_requests_one_check(): void {
		WC_Tax::_insert_tax_rate( $this->rate() );
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		Listeners::flush_triggers();
		$this->assertTrue( Jobs::running( CheckJob::JOB ) );
		$state = get_option( CheckJob::STATE, array() );
		$this->assertEmpty( $state['restart'] ?? false, 'a second request would set restart' );
	}

	public function test_cogs_off_starts_nothing_and_on_starts_a_run(): void {
		$this->cogs( false );
		$this->assertFalse( $this->started() );
		$this->cogs( true );
		$this->assertTrue( $this->started() );
	}

	public function test_nothing_starts_without_perfguard_version(): void {
		delete_option( 'perfguard_version' );
		WC_Tax::_insert_tax_rate( $this->rate() );
		update_option( 'woocommerce_currency', 'JPY' );
		$this->assertFalse( $this->started() );
	}
}
