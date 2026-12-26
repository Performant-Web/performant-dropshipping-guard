<?php
/**
 * The Settings tab's form (SPEC §8 F5, F7 to F10, §9a).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Admin;

use Performant\DropshippingGuard\Settings;

/**
 * Renders the Settings tab on the server; assets/admin.js adds and removes rows and posts the form.
 */
final class SettingsForm {

	private const MAX_ROWS = 20;

	/**
	 * The form.
	 */
	public static function render(): void {
		$settings = Settings::all();
		echo '<form data-perfguard-settings>';
		self::general( $settings );
		self::profit( $settings );
		self::rules( $settings['extra_rules'] );
		self::currencies( $settings['rates'] );
		self::columns( $settings );
		echo '<p class="submit"><button type="submit" class="button button-primary">' . esc_html__( 'Save changes', 'performant-dropshipping-guard' ) . '</button></p>';
		echo '</form>';
	}

	/**
	 * Minimum margin and the daily check.
	 *
	 * @param array<string, mixed> $settings Settings.
	 */
	private static function general( array $settings ): void {
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="perfguard-min-margin">' . esc_html__( 'Minimum margin (%)', 'performant-dropshipping-guard' ) . '</label></th><td>';
		echo '<input type="number" id="perfguard-min-margin" name="min_margin" min="0" max="95" step="0.01" class="small-text" value="' . esc_attr( $settings['min_margin'] ) . '">';
		echo '<p class="description">' . esc_html__( '0 means no minimum. Products and orders under it are listed for you to look at.', 'performant-dropshipping-guard' ) . '</p></td></tr>';
		self::checkbox_row( 'daily', __( 'Check all products every day', 'performant-dropshipping-guard' ), __( 'Check all products every day', 'performant-dropshipping-guard' ), (bool) $settings['daily'] );
		echo '</tbody></table>';
	}

	/**
	 * A row with one checkbox.
	 *
	 * @param string $name    Field name.
	 * @param string $heading Row heading.
	 * @param string $label   Checkbox label.
	 * @param bool   $on      Checked.
	 * @param string $help    Optional description.
	 */
	private static function checkbox_row( string $name, string $heading, string $label, bool $on, string $help = '' ): void {
		echo '<tr><th scope="row">' . esc_html( $heading ) . '</th><td><label>';
		echo '<input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . checked( $on, true, false ) . '> ' . esc_html( $label ) . '</label>';
		if ( '' !== $help ) {
			echo '<p class="description">' . esc_html( $help ) . '</p>';
		}
		echo '</td></tr>';
	}

	/**
	 * Order profit (F8).
	 *
	 * @param array<string, mixed> $settings Settings.
	 */
	private static function profit( array $settings ): void {
		echo '<h2>' . esc_html__( 'Order profit', 'performant-dropshipping-guard' ) . '</h2><table class="form-table" role="presentation"><tbody>';
		self::checkbox_row( 'ship_in', __( 'Shipping', 'performant-dropshipping-guard' ), __( 'Count shipping charged as revenue', 'performant-dropshipping-guard' ), (bool) $settings['ship_in'] );
		self::checkbox_row( 'fees_in', __( 'Fees', 'performant-dropshipping-guard' ), __( 'Count fees charged as revenue', 'performant-dropshipping-guard' ), (bool) $settings['fees_in'], __( 'Taxes are never counted.', 'performant-dropshipping-guard' ) );
		echo '</tbody></table>';
	}

	/**
	 * Extra costs (F7).
	 *
	 * @param list<array<string, string>> $rules Stored rules.
	 */
	private static function rules( array $rules ): void {
		echo '<h2>' . esc_html__( 'Extra costs', 'performant-dropshipping-guard' ) . '</h2>';
		echo '<div data-perfguard-list="rules"><p class="description" data-perfguard-empty' . ( $rules ? ' hidden' : '' ) . '>';
		echo esc_html__( 'No extra costs. Add a rule for payment fees or supplier shipping.', 'performant-dropshipping-guard' ) . '</p>';
		foreach ( $rules as $rule ) {
			self::rule_row( $rule );
		}
		echo '</div>';
		self::add_button( 'rules', __( 'Add a rule', 'performant-dropshipping-guard' ), __( 'You can have up to 20 rules.', 'performant-dropshipping-guard' ), count( $rules ) );
		echo '<template data-perfguard-tpl="rules">';
		self::rule_row( array() );
		echo '</template>';
	}

	/**
	 * The add button and its limit message.
	 *
	 * @param string $name  List name.
	 * @param string $label Button label.
	 * @param string $limit Limit message.
	 * @param int    $count Rows now.
	 */
	private static function add_button( string $name, string $label, string $limit, int $count ): void {
		$full = $count >= self::MAX_ROWS;
		echo '<p><button type="button" class="button" data-perfguard-add="' . esc_attr( $name ) . '"' . disabled( $full, true, false ) . '>' . esc_html( $label ) . '</button> ';
		echo '<span class="description" data-perfguard-limit="' . esc_attr( $name ) . '"' . ( $full ? '' : ' hidden' ) . '>' . esc_html( $limit ) . '</span></p>';
	}

	/**
	 * One extra cost rule; an empty array is the blank row of the template.
	 *
	 * @param array<string, string> $rule Stored rule.
	 */
	private static function rule_row( array $rule ): void {
		$rule  = $rule + array(
			'scope'   => 'all',
			'id'      => '',
			'fixed'   => '',
			'percent' => '',
			'of'      => 'total',
		);
		$scope = $rule['scope'];
		$step  = (string) ( 1 / ( 10 ** wc_get_price_decimals() ) );
		echo '<div class="perfguard-row" data-perfguard-row>';
		self::select(
			array(
				'all'      => __( 'Every order', 'performant-dropshipping-guard' ),
				'gateway'  => __( 'Payment gateway', 'performant-dropshipping-guard' ),
				'shipping' => __( 'Shipping method', 'performant-dropshipping-guard' ),
			),
			$scope,
			'scope',
			__( 'Applies to', 'performant-dropshipping-guard' )
		);
		$missing = self::id_selects( $scope, $rule['id'] );
		echo '<label>' . esc_html__( 'Fixed', 'performant-dropshipping-guard' ) . ' <input type="number" data-f="fixed" min="0" step="' . esc_attr( $step ) . '" class="small-text" value="' . esc_attr( $rule['fixed'] ) . '"></label> ';
		echo '<label>' . esc_html__( 'Percent', 'performant-dropshipping-guard' ) . ' <input type="number" data-f="percent" min="0" step="0.01" class="small-text" value="' . esc_attr( $rule['percent'] ) . '"></label> ';
		echo '<label>' . esc_html__( 'Of', 'performant-dropshipping-guard' ) . ' ';
		self::select(
			array(
				'total'    => __( 'Order total', 'performant-dropshipping-guard' ),
				'products' => __( 'Product revenue', 'performant-dropshipping-guard' ),
			),
			$rule['of'],
			'of'
		);
		echo '</label> <button type="button" class="button-link" data-perfguard-remove>' . esc_html__( 'Remove', 'performant-dropshipping-guard' ) . '</button>';
		if ( $missing ) {
			echo ' <span class="perfguard-missing">' . esc_html__( 'Not found in WooCommerce', 'performant-dropshipping-guard' ) . '</span>';
		}
		echo '</div>';
	}

	/**
	 * The gateway and shipping-method selects; only the one matching the scope is shown.
	 *
	 * A stored id that WooCommerce no longer has stays selectable and is flagged, so the
	 * merchant can see the rule is dead and remove it.
	 *
	 * @param string $scope Stored scope.
	 * @param string $id    Stored id.
	 * @return bool Whether the stored id is missing from WooCommerce.
	 */
	private static function id_selects( string $scope, string $id ): bool {
		$missing = false;
		foreach ( array(
			'gateway'  => self::gateways(),
			'shipping' => self::shipping_methods(),
		) as $kind => $options ) {
			$mine = $kind === $scope;
			if ( $mine && '' !== $id && ! isset( $options[ $id ] ) ) {
				/* translators: %s: the id of a payment gateway or shipping method. */
				$options[ $id ] = sprintf( __( '%s (Not found in WooCommerce)', 'performant-dropshipping-guard' ), $id );
				$missing        = true;
			}
			self::select( $options, $mine ? $id : '', 'id', 'gateway' === $kind ? __( 'Payment gateway', 'performant-dropshipping-guard' ) : __( 'Shipping method', 'performant-dropshipping-guard' ), $kind, ! $mine );
		}
		return $missing;
	}

	/**
	 * Print a select.
	 *
	 * @param array<string, string> $options Value to label.
	 * @param string                $value   Selected value.
	 * @param string                $field   The data-f name.
	 * @param string                $label   Accessible name.
	 * @param string                $kind    Optional data-kind.
	 * @param bool                  $hidden  Whether hidden.
	 */
	private static function select( array $options, string $value, string $field, string $label = '', string $kind = '', bool $hidden = false ): void {
		echo '<select data-f="' . esc_attr( $field ) . '"' . ( '' === $label ? '' : ' aria-label="' . esc_attr( $label ) . '"' );
		echo ( '' === $kind ? '' : ' data-kind="' . esc_attr( $kind ) . '"' ) . ( $hidden ? ' hidden' : '' ) . '>';
		foreach ( $options as $key => $text ) {
			echo '<option value="' . esc_attr( (string) $key ) . '"' . selected( (string) $key, $value, false ) . '>' . esc_html( $text ) . '</option>';
		}
		echo '</select> ';
	}

	/**
	 * Every registered payment gateway: id to title (read from WooCommerce, not stored).
	 *
	 * @return array<string, string>
	 */
	private static function gateways(): array {
		$out = array();
		// @phpstan-ignore function.notFound
		foreach ( WC()->payment_gateways()->payment_gateways() as $id => $gateway ) {
			$out[ (string) $id ] = wp_strip_all_tags( $gateway->get_method_title() ) . ' (' . $id . ')';
		}
		return $out;
	}

	/**
	 * Every shipping method: id to title.
	 *
	 * @return array<string, string>
	 */
	private static function shipping_methods(): array {
		$out = array();
		// @phpstan-ignore function.notFound
		foreach ( WC()->shipping()->get_shipping_methods() as $id => $method ) {
			$out[ (string) $id ] = wp_strip_all_tags( $method->get_method_title() ) . ' (' . $id . ')';
		}
		return $out;
	}

	/**
	 * Currencies (F9).
	 *
	 * @param array<string, array{rate: string, saved: int}> $rates Stored rows.
	 */
	private static function currencies( array $rates ): void {
		$own = (string) get_option( 'woocommerce_currency' );
		echo '<h2>' . esc_html__( 'Currencies', 'performant-dropshipping-guard' ) . '</h2><div data-perfguard-list="rates">';
		foreach ( $rates as $code => $row ) {
			self::rate_row( (string) $code, $row, $own );
		}
		echo '</div>';
		self::add_button( 'rates', __( 'Add a currency', 'performant-dropshipping-guard' ), __( 'You can have up to 20 currencies.', 'performant-dropshipping-guard' ), count( $rates ) );
		echo '<template data-perfguard-tpl="rates">';
		self::rate_row( '', array(), $own );
		echo '</template>';
	}

	/**
	 * One currency row; an empty code is the blank row of the template.
	 *
	 * @param string                            $code Currency code.
	 * @param array{rate?: string, saved?: int} $row  Stored row.
	 * @param string                            $own  The store's currency.
	 */
	private static function rate_row( string $code, array $row, string $own ): void {
		$options = array();
		foreach ( get_woocommerce_currencies() as $c => $name ) { // @phpstan-ignore function.notFound
			if ( $c !== $own ) {
				$options[ $c ] = $c . ' - ' . $name;
			}
		}
		echo '<div class="perfguard-row" data-perfguard-row>';
		self::select( $options, $code, 'code', __( 'Currency', 'performant-dropshipping-guard' ) );
		echo '<label>' . esc_html__( 'Rate', 'performant-dropshipping-guard' ) . ' <input type="number" data-f="rate" min="0" step="0.000001" class="small-text" value="' . esc_attr( $row['rate'] ?? '' ) . '"></label> ';
		/* translators: %s: the store's currency code. */
		echo '<span class="description">' . esc_html( sprintf( __( 'How many %s one unit is worth', 'performant-dropshipping-guard' ), $own ) ) . '</span> ';
		if ( ! empty( $row['saved'] ) ) {
			/* translators: %s: a date. */
			echo '<span class="description">' . esc_html( sprintf( __( 'Saved %s', 'performant-dropshipping-guard' ), wp_date( (string) get_option( 'date_format' ), $row['saved'] ) ) ) . '</span> ';
		}
		echo '<button type="button" class="button-link" data-perfguard-remove>' . esc_html__( 'Remove', 'performant-dropshipping-guard' ) . '</button></div>';
	}

	/**
	 * List columns (F10).
	 *
	 * @param array<string, mixed> $settings Settings.
	 */
	private static function columns( array $settings ): void {
		echo '<h2>' . esc_html__( 'List columns', 'performant-dropshipping-guard' ) . '</h2><table class="form-table" role="presentation"><tbody>';
		self::checkbox_row( 'columns', __( 'Margin column', 'performant-dropshipping-guard' ), __( "Show a Margin column in WooCommerce's lists", 'performant-dropshipping-guard' ), (bool) $settings['columns'] );
		echo '</tbody></table>';
	}
}
