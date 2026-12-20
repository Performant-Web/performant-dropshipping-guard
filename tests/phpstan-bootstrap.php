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
