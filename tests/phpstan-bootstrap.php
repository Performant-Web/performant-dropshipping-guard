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

		/**
		 * Base-location rates of a tax class.
		 *
		 * @param string $tax_class Class slug.
		 * @return array<int, array<string, mixed>>
		 */
		public static function get_base_tax_rates( $tax_class = '' ) {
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

		/**
		 * Stub.
		 *
		 * @return string
		 */
		public function get_status() {
			return '';
		}

		/**
		 * Stub.
		 *
		 * @return bool
		 */
		public function is_type($type) {
			return false;
		}

		/**
		 * Stub.
		 *
		 * @return int
		 */
		public function get_parent_id() {
			return 0;
		}

		/**
		 * Stub.
		 *
		 * @return string
		 */
		public function get_price($context = 'view') {
			return '';
		}

		/**
		 * Stub.
		 *
		 * @return string
		 */
		public function get_sale_price($context = 'view') {
			return '';
		}

		/**
		 * Stub.
		 *
		 * @return bool
		 */
		public function is_taxable() {
			return false;
		}

		/**
		 * Stub.
		 *
		 * @return string
		 */
		public function get_tax_class($context = 'view') {
			return '';
		}

		/**
		 * Stub.
		 *
		 * @return int
		 */
		public function get_id() {
			return 0;
		}

		/**
		 * Stub.
		 *
		 * @return bool
		 */
		public function meta_exists($key = '') {
			return false;
		}

		/**
		 * Stub.
		 *
		 */
		public function delete_meta_data($key) {
		}

		/**
		 * Stub.
		 *
		 * @return mixed
		 */
		public function get_meta($key = '', $single = true, $context = 'view') {
			return null;
		}

		/**
		 * Stub.
		 *
		 */
		public function update_meta_data($key, $value) {
		}

		/**
		 * Stub.
		 *
		 */
		public function save_meta_data() {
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

if ( ! function_exists( 'wc_get_product' ) ) {
	/**
	 * Stub, for PHPStan only.
	 *
	 * @param int $id Product ID.
	 * @return WC_Product|false
	 */
	function wc_get_product( $id ) { // phpcs:ignore Universal.Files.SeparateFunctionsFromOO
		return false;
	}
}

if ( ! function_exists( 'wc_prices_include_tax' ) ) {
	/**
	 * Stub, for PHPStan only.
	 *
	 * @return bool
	 */
	function wc_prices_include_tax() { // phpcs:ignore Universal.Files.SeparateFunctionsFromOO
		return false;
	}
}
