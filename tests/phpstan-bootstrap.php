<?php
/**
 * Constants PHPStan can't see (defined by WordPress at runtime).
 *
 * @package Performant\DropshippingGuard
 */

define( 'WP_UNINSTALL_PLUGIN', 'performant-dropshipping-guard/performant-dropshipping-guard.php' );

if ( ! class_exists( 'WC_Tax' ) ) {
	/**
	 * Stub of the WooCommerce tax class, for PHPStan only.
	 */
	class WC_Tax { // phpcs:ignore Generic.Files.OneObjectStructurePerFile,Universal.Files.SeparateFunctionsFromOO
		/**
		 * Tax per rate id.
		 *
		 * @param float $price         Price.
		 * @param array $rates         Rates.
		 * @param bool  $price_includes_tax Whether the price includes tax.
		 * @return array<int, float>
		 */
		public static function calc_tax( $price, $rates, $price_includes_tax = false ) {
			return array();
		}

		/**
		 * Tax per rate id on a tax-exclusive price.
		 *
		 * @param float $price Price.
		 * @param array $rates Rates.
		 * @return array<int, float>
		 */
		public static function calc_exclusive_tax( $price, $rates ) {
			return array();
		}
	}
}

if ( ! class_exists( 'WC_Product' ) ) {
	/**
	 * Stub of the WooCommerce product class, for PHPStan only.
	 */
	class WC_Product { // phpcs:ignore Generic.Files.OneObjectStructurePerFile,Universal.Files.SeparateFunctionsFromOO
		/**
		 * Cost including inheritance.
		 *
		 * @return float
		 */
		public function get_cogs_total_value() {
			return 0.0;
		}
	}
}

if ( ! function_exists( 'wc_get_price_decimals' ) ) {
	/**
	 * Stub, for PHPStan only.
	 *
	 * @return int
	 */
	function wc_get_price_decimals() { // phpcs:ignore Universal.Files.SeparateFunctionsFromOO
		return 2;
	}
}

if ( ! function_exists( 'wc_price' ) ) {
	/**
	 * Stub, for PHPStan only.
	 *
	 * @param float $price Price.
	 * @return string
	 */
	function wc_price( $price ) { // phpcs:ignore Universal.Files.SeparateFunctionsFromOO
		return (string) $price;
	}
}
