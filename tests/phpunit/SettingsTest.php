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
}
