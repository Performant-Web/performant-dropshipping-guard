<?php
/**
 * The plugin's three settings (SPEC §8 F5, §9).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard;

use WP_Error;

/**
 * Defaults, reading, validating and saving the settings, and reporting which changed.
 */
final class Settings {

	public const OPTION      = 'perfguard_settings';
	public const KEEP_OPTION = 'perfguard_keep_data';

	private const DEFAULTS = array(
		'min_margin' => '0',
		'daily'      => true,
	);

	/**
	 * Stored values over the defaults; unknown keys dropped.
	 *
	 * @return array{min_margin: string, daily: bool}
	 */
	public static function get(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? array_intersect_key( $stored, self::DEFAULTS ) : array();
		$all    = array_merge( self::DEFAULTS, $stored );
		return array(
			'min_margin' => (string) $all['min_margin'],
			'daily'      => (bool) $all['daily'],
		);
	}

	/**
	 * Minimum margin, in percent.
	 */
	public static function min_margin(): float {
		return (float) self::get()['min_margin'];
	}

	/**
	 * Whether every product is checked each day.
	 */
	public static function daily(): bool {
		return self::get()['daily'];
	}

	/**
	 * Whether data is kept when the plugin is deleted.
	 */
	public static function keep_data(): bool {
		return '1' === (string) get_option( self::KEEP_OPTION, '0' );
	}

	/**
	 * Write the defaults only when absent, so a reactivation keeps the owner's settings (SPEC §14).
	 */
	public static function add_defaults(): void {
		add_option( self::OPTION, self::DEFAULTS, '', false );
	}

	/**
	 * Check the given fields. Absent fields are left out of the result.
	 *
	 * @param array<string, mixed> $input Fields: min_margin, daily, keep_data.
	 * @return array<string, mixed>|WP_Error Normalised values, or perfguard_invalid naming the field.
	 */
	public static function validate( array $input ) {
		$out = array();
		if ( array_key_exists( 'min_margin', $input ) ) {
			$margin = self::normalise_margin( $input['min_margin'] );
			if ( null === $margin ) {
				return new WP_Error(
					'perfguard_invalid',
					'Minimum margin must be a number from 0 to 95, with up to 2 decimals.',
					array(
						'status' => 400,
						'field'  => 'min_margin',
					)
				);
			}
			$out['min_margin'] = $margin;
		}
		foreach ( array( 'daily', 'keep_data' ) as $field ) {
			if ( array_key_exists( $field, $input ) ) {
				$out[ $field ] = wp_validate_boolean( $input[ $field ] );
			}
		}
		return $out;
	}

	/**
	 * Validate and save. Nothing is saved when any field is invalid, or when nothing changed.
	 *
	 * @param array<string, mixed> $input Fields: min_margin, daily, keep_data.
	 * @return string[]|WP_Error Names of the changed fields, in the order min_margin, daily, keep_data.
	 */
	public static function save( array $input ) {
		$new = self::validate( $input );
		if ( is_wp_error( $new ) ) {
			return $new;
		}
		$old     = self::get();
		$changed = array();
		if ( isset( $new['min_margin'] ) && (float) $new['min_margin'] !== (float) $old['min_margin'] ) {
			$changed[] = 'min_margin';
		}
		if ( isset( $new['daily'] ) && $new['daily'] !== $old['daily'] ) {
			$changed[] = 'daily';
		}
		if ( isset( $new['keep_data'] ) && self::keep_data() !== $new['keep_data'] ) {
			$changed[] = 'keep_data';
		}

		if ( array_intersect( $changed, array( 'min_margin', 'daily' ) ) ) {
			update_option(
				self::OPTION,
				array(
					'min_margin' => $new['min_margin'] ?? $old['min_margin'],
					'daily'      => $new['daily'] ?? $old['daily'],
				),
				false
			);
		}
		if ( in_array( 'keep_data', $changed, true ) ) {
			update_option( self::KEEP_OPTION, $new['keep_data'] ? '1' : '0', false );
		}
		return $changed;
	}

	/**
	 * Two decimals with trailing zeros and point removed, or null when not a valid margin.
	 *
	 * @param mixed $value Raw input.
	 */
	private static function normalise_margin( $value ): ?string {
		if ( ! is_string( $value ) && ! is_int( $value ) && ! is_float( $value ) ) {
			return null;
		}
		$text = trim( (string) $value );
		if ( 1 !== preg_match( '/^\d{1,2}(\.\d{1,2})?$/', $text ) || 95 < (float) $text ) {
			return null;
		}
		$text = number_format( (float) $text, 2, '.', '' );
		$text = rtrim( rtrim( $text, '0' ), '.' );
		return '' === $text ? '0' : $text;
	}
}
