<?php
/**
 * Settings: defaults, validation, saving and changed-field detection (SPEC §8 F5).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests;

use Performant\DropshippingGuard\Settings;
use WP_UnitTestCase;

/**
 * Covers Settings.
 */
class SettingsTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		delete_option( 'perfguard_settings' );
		delete_option( 'perfguard_keep_data' );
	}

	public function test_defaults_with_nothing_stored() {
		$this->assertSame(
			array(
				'min_margin' => '0',
				'daily'      => true,
			),
			Settings::get()
		);
		$this->assertFalse( Settings::keep_data() );
		$this->assertSame( 0.0, Settings::min_margin() );
		$this->assertTrue( Settings::daily() );
	}

	public function test_get_drops_unknown_keys() {
		update_option(
			'perfguard_settings',
			array(
				'min_margin' => '12',
				'other'      => 'x',
			)
		);
		$this->assertSame(
			array(
				'min_margin' => '12',
				'daily'      => true,
			),
			Settings::get()
		);
	}

	/**
	 * An invalid margin is refused and nothing is saved.
	 *
	 * @dataProvider invalid_margins
	 *
	 * @param mixed $value Input.
	 */
	public function test_invalid_margin_is_refused_and_nothing_saved( $value ) {
		$result = Settings::save(
			array(
				'min_margin' => $value,
				'daily'      => false,
			)
		);
		$this->assertWPError( $result );
		$this->assertSame( 'perfguard_invalid', $result->get_error_code() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
		$this->assertSame( 'min_margin', $result->get_error_data()['field'] );
		$this->assertFalse( get_option( 'perfguard_settings' ) );
	}

	/**
	 * Invalid inputs.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public function invalid_margins(): array {
		return array(
			'above'      => array( '95.01' ),
			'negative'   => array( '-1' ),
			'3 decimals' => array( '20.123' ),
			'empty'      => array( '' ),
			'exponent'   => array( '1e1' ),
			'comma'      => array( '20,5' ),
			'array'      => array( array( 1 ) ),
		);
	}

	public function test_change_is_reported_then_same_value_writes_nothing() {
		Settings::add_defaults();
		$this->assertSame( array( 'min_margin' ), Settings::save( array( 'min_margin' => '20' ) ) );
		$this->assertSame( '20', Settings::get()['min_margin'] );

		$writes = 0;
		add_filter(
			'query',
			static function ( $sql ) use ( &$writes ) {
				if ( preg_match( '/^\s*(UPDATE|INSERT|REPLACE)\b.*perfguard_settings/is', $sql ) ) {
					++$writes;
				}
				return $sql;
			}
		);
		$this->assertSame( array(), Settings::save( array( 'min_margin' => '20.00' ) ) );
		$this->assertSame( 0, $writes );
	}

	/**
	 * Equal values store the same string.
	 *
	 * @dataProvider equal_margins
	 *
	 * @param mixed $value Input.
	 */
	public function test_margin_is_normalised( $value ) {
		Settings::save( array( 'min_margin' => $value ) );
		$this->assertSame( '20.5', Settings::get()['min_margin'] );
	}

	/**
	 * Inputs meaning 20.5.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public function equal_margins(): array {
		return array(
			'string'     => array( '20.5' ),
			'trailing'   => array( '20.50' ),
			'float'      => array( 20.5 ),
			'whitespace' => array( ' 20.5 ' ),
		);
	}

	public function test_95_is_accepted() {
		$this->assertSame( array( 'min_margin' ), Settings::save( array( 'min_margin' => '95' ) ) );
		$this->assertSame( 95.0, Settings::min_margin() );
	}

	public function test_daily_change_is_reported() {
		$this->assertSame( array( 'daily' ), Settings::save( array( 'daily' => false ) ) );
		$this->assertFalse( Settings::daily() );
	}

	/**
	 * Boolean fields store the value their input means, including strings and ints from the REST route.
	 *
	 * The opposite value is saved first, so a stored value that did not change would fail the test.
	 *
	 * @dataProvider boolean_inputs
	 *
	 * @param string $field    Field name: daily or keep_data.
	 * @param mixed  $value    Input.
	 * @param bool   $expected Stored value the input means.
	 */
	public function test_boolean_fields_accept_strings_and_ints( $field, $value, $expected ) {
		Settings::save( array( $field => ! $expected ) );
		Settings::save( array( $field => $value ) );
		$stored = 'daily' === $field ? Settings::daily() : Settings::keep_data();
		$this->assertSame( $expected, $stored );
	}

	/**
	 * Each boolean field with the inputs that mean false, and the inputs that mean true.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public function boolean_inputs(): array {
		return array(
			'daily false string'     => array( 'daily', 'false', false ),
			'daily zero string'      => array( 'daily', '0', false ),
			'daily zero int'         => array( 'daily', 0, false ),
			'daily empty string'     => array( 'daily', '', false ),
			'daily false bool'       => array( 'daily', false, false ),
			'daily true string'      => array( 'daily', 'true', true ),
			'daily one string'       => array( 'daily', '1', true ),
			'daily one int'          => array( 'daily', 1, true ),
			'daily true bool'        => array( 'daily', true, true ),
			'keep_data false string' => array( 'keep_data', 'false', false ),
			'keep_data zero string'  => array( 'keep_data', '0', false ),
			'keep_data zero int'     => array( 'keep_data', 0, false ),
			'keep_data empty string' => array( 'keep_data', '', false ),
			'keep_data false bool'   => array( 'keep_data', false, false ),
			'keep_data true string'  => array( 'keep_data', 'true', true ),
			'keep_data one string'   => array( 'keep_data', '1', true ),
			'keep_data one int'      => array( 'keep_data', 1, true ),
			'keep_data true bool'    => array( 'keep_data', true, true ),
		);
	}

	public function test_keep_data_leaves_settings_unwritten() {
		$this->assertSame( array( 'keep_data' ), Settings::save( array( 'keep_data' => true ) ) );
		$this->assertTrue( Settings::keep_data() );
		$this->assertFalse( get_option( 'perfguard_settings' ) );
		$this->assertSame( array(), Settings::save( array( 'keep_data' => true ) ) );
	}

	public function test_add_defaults_keeps_existing_settings() {
		$existing = array(
			'min_margin' => '35',
			'daily'      => false,
		);
		update_option( 'perfguard_settings', $existing );
		Settings::add_defaults();
		$this->assertSame( $existing, get_option( 'perfguard_settings' ) );
	}

	public function test_add_defaults_writes_defaults_without_autoload() {
		global $wpdb;
		Settings::add_defaults();
		$this->assertSame(
			array(
				'min_margin' => '0',
				'daily'      => true,
			),
			get_option( 'perfguard_settings' )
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reads the autoload flag, which the options API does not expose.
		$autoload = $wpdb->get_var( "SELECT autoload FROM {$wpdb->options} WHERE option_name = 'perfguard_settings'" );
		$this->assertContains( $autoload, array( 'no', 'off' ) );
	}

	private function money_rule(): array {
		return array(
			'scope'   => 'all',
			'fixed'   => '0.30',
			'percent' => '2.90',
		);
	}

	private function gateway( string $id ): array {
		return $this->rule(
			array(
				'scope' => 'gateway',
				'id'    => $id,
			)
		);
	}

	private function rule( array $over = array() ): array {
		return $over + array(
			'scope'   => 'all',
			'id'      => '',
			'fixed'   => '0',
			'percent' => '1',
			'of'      => 'total',
		);
	}

	public function test_v01_array_gives_v02_defaults() {
		$v01 = array(
			'min_margin' => '12',
			'daily'      => false,
		);
		update_option( Settings::OPTION, $v01 );
		$this->assertSame( $v01, Settings::get() );
		$this->assertFalse( Settings::ship_in() );
		$this->assertFalse( Settings::fees_in() );
		$this->assertTrue( Settings::columns() );
		$this->assertSame( array(), Settings::extra_rules() );
		$this->assertSame( array(), Settings::rates() );
	}

	public function v02_invalid() {
		$many = array_fill( 0, 21, $this->rule() );
		return array(
			'21 rules'       => array( array( 'extra_rules' => $many ), 'extra_rules' ),
			'percent 100.01' => array( array( 'extra_rules' => array( $this->rule( array( 'percent' => '100.01' ) ) ) ), 'extra_rules.0.percent' ),
			'fixed -1'       => array( array( 'extra_rules' => array( $this->rule( array( 'fixed' => '-1' ) ) ) ), 'extra_rules.0.fixed' ),
			'both zero'      => array( array( 'extra_rules' => array( $this->rule( array( 'percent' => '0' ) ) ) ), 'extra_rules.0' ),
			'Stripe'         => array( array( 'extra_rules' => array( $this->gateway( 'Stripe' ) ) ), 'extra_rules.0.id' ),
			'my gateway'     => array( array( 'extra_rules' => array( $this->gateway( 'my gateway' ) ) ), 'extra_rules.0.id' ),
			'all with id'    => array( array( 'extra_rules' => array( $this->rule( array( 'id' => 'x' ) ) ) ), 'extra_rules.0.id' ),
			'of shipping'    => array( array( 'extra_rules' => array( $this->rule( array( 'of' => 'shipping' ) ) ) ), 'extra_rules.0.of' ),
			'rate 0'         => array( array( 'rates' => array( 'EUR' => '0' ) ), 'rates.EUR' ),
			'rate -1'        => array( array( 'rates' => array( 'EUR' => '-1' ) ), 'rates.EUR' ),
			'7 decimals'     => array( array( 'rates' => array( 'EUR' => '1.1234567' ) ), 'rates.EUR' ),
			'own currency'   => array( array( 'rates' => array( 'USD' => '1.2' ) ), 'rates.USD' ),
			'unknown code'   => array( array( 'rates' => array( 'XXX' => '1.2' ) ), 'rates.XXX' ),
			'not a list'     => array( array( 'extra_rules' => 'x' ), 'extra_rules' ),
		);
	}

	/**
	 * Each invalid input is refused with its path.
	 *
	 * @dataProvider v02_invalid
	 * @param array  $input Input.
	 * @param string $path  Expected field path.
	 */
	public function test_v02_invalid_is_refused_with_path( $input, $path ) {
		$v01 = array(
			'min_margin' => '5',
			'daily'      => true,
		);
		update_option( 'woocommerce_currency', 'USD' );
		update_option( Settings::OPTION, $v01 );
		$before = get_option( Settings::OPTION );
		$result = Settings::save( $input );
		$this->assertWPError( $result );
		$this->assertSame( 'perfguard_invalid', $result->get_error_code() );
		$this->assertSame( $path, $result->get_error_data()['field'] );
		$this->assertSame( $before, get_option( Settings::OPTION ) );
	}

	public function test_too_many_rates_refused() {
		update_option( 'woocommerce_currency', 'USD' );
		$rates = array();
		foreach ( array_slice( array_keys( get_woocommerce_currencies() ), 0, 22 ) as $code ) {
			$rates[ $code ] = '1.5';
		}
		$result = Settings::save( array( 'rates' => $rates ) );
		$this->assertWPError( $result );
		$this->assertSame( 'rates', $result->get_error_data()['field'] );
	}

	public function test_v02_valid_save_then_same_values_change_nothing() {
		$v01 = array(
			'min_margin' => '5',
			'daily'      => false,
		);
		update_option( 'woocommerce_currency', 'USD' );
		update_option( Settings::OPTION, $v01 );
		$input = array(
			'ship_in'     => true,
			'fees_in'     => true,
			'columns'     => false,
			'extra_rules' => array( $this->money_rule() ),
			'rates'       => array( 'EUR' => '1.450000' ),
		);
		$this->assertSame( array( 'ship_in', 'fees_in', 'columns', 'extra_rules', 'rates' ), Settings::save( $input ) );
		$this->assertSame( '0.3', Settings::extra_rules()[0]['fixed'] );
		$this->assertSame( '2.9', Settings::extra_rules()[0]['percent'] );
		$this->assertSame( array( 'EUR' => 1.45 ), Settings::rates() );
		$this->assertSame( $v01, Settings::get() );
		$this->assertTrue( Settings::ship_in() && Settings::fees_in() && ! Settings::columns() );

		$saved = Settings::stored_rates()['EUR']['saved'];
		$this->assertGreaterThan( 0, $saved );
		$stored = get_option( Settings::OPTION );
		$this->assertSame( array(), Settings::save( $input ) );
		$this->assertSame( $saved, Settings::stored_rates()['EUR']['saved'] );
		$this->assertSame( $stored, get_option( Settings::OPTION ) );
	}

	public function test_saving_one_key_keeps_the_others() {
		Settings::save( array( 'ship_in' => true ) );
		Settings::save( array( 'min_margin' => '10' ) );
		$this->assertTrue( Settings::ship_in() );
		$this->assertSame( '10', Settings::get()['min_margin'] );
	}
}
