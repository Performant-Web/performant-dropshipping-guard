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
		public function get_name() {
			return '';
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
	 * @param float               $price Price.
	 * @param array<string,mixed> $args  Arguments.
	 * @return string
	 */
	function wc_price( $price, $args = array() ) { // phpcs:ignore Universal.Files.SeparateFunctionsFromOO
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

if ( ! class_exists( 'WC_Order_Item_Product' ) ) {
	/**
	 * Stub of an order line, for PHPStan only.
	 */
	class WC_Order_Item_Product { // phpcs:ignore Generic.Files.OneObjectStructurePerFile,Universal.Files.SeparateFunctionsFromOO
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
		 * @return string
		 */
		public function get_total() {
			return '0';
		}

		/**
		 * Stub.
		 *
		 * @return float
		 */
		public function get_cogs_value() {
			return 0.0;
		}
	}
}

if ( ! class_exists( 'WC_Order' ) ) {
	/**
	 * Stub of the order class, for PHPStan only.
	 */
	class WC_Order { // phpcs:ignore Generic.Files.OneObjectStructurePerFile,Universal.Files.SeparateFunctionsFromOO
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
		 * @return string
		 */
		public function get_type() {
			return '';
		}

		/**
		 * Stub.
		 *
		 * @return \WC_DateTime|null
		 */
		public function get_date_created() {
			return null;
		}

		/**
		 * Stub.
		 *
		 * @return string
		 */
		public function get_edit_order_url() {
			return '';
		}

		/**
		 * Stub.
		 *
		 * @return string
		 */
		public function get_order_number() {
			return '';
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
		 * @return string
		 */
		public function get_formatted_order_total() {
			return '';
		}

		/**
		 * Stub.
		 *
		 * @return string
		 */
		public function get_currency() {
			return '';
		}

		/**
		 * Stub.
		 *
		 * @param string $type Item type.
		 * @return array<int, object>
		 */
		public function get_items( $type = 'line_item' ) {
			return array();
		}

		/**
		 * Stub.
		 *
		 * @param string $key     Key.
		 * @param bool   $single  Single.
		 * @param string $context Context.
		 * @return mixed
		 */
		public function get_meta( $key = '', $single = true, $context = 'view' ) {
			return '';
		}

		/**
		 * Stub.
		 *
		 * @param string $key   Key.
		 * @param mixed  $value Value.
		 */
		public function update_meta_data( $key, $value ) {}

		/**
		 * Stub.
		 *
		 * @param string $key Key.
		 */
		public function delete_meta_data( $key ) {}

		/**
		 * Stub.
		 */
		public function save_meta_data() {}
	}
}

if ( ! function_exists( 'wc_get_order' ) ) {
	/**
	 * Stub, for PHPStan only.
	 *
	 * @param int $id Order ID.
	 * @return WC_Order|false
	 */
	function wc_get_order( $id ) { // phpcs:ignore Universal.Files.SeparateFunctionsFromOO
		return false;
	}
}

if ( ! class_exists( 'WC_DateTime' ) ) {
	/**
	 * Stub of WooCommerce's date class, for PHPStan only.
	 */
	class WC_DateTime extends DateTime { // phpcs:ignore Generic.Files.OneObjectStructurePerFile,Universal.Files.SeparateFunctionsFromOO
	}
}

if ( ! function_exists( 'wc_get_orders' ) ) {
	/**
	 * Stub, for PHPStan only.
	 *
	 * @param array<string,mixed> $args Query arguments.
	 * @return mixed
	 */
	function wc_get_orders( $args ) { // phpcs:ignore Universal.Files.SeparateFunctionsFromOO
		return array();
	}
}

if ( ! function_exists( 'wc_format_datetime' ) ) {
	/**
	 * Stub, for PHPStan only.
	 *
	 * @param WC_DateTime $date   Date.
	 * @param string      $format Format.
	 * @return string
	 */
	function wc_format_datetime( $date, $format = '' ) { // phpcs:ignore Universal.Files.SeparateFunctionsFromOO
		return '';
	}
}

if ( ! function_exists( 'wc_get_order_status_name' ) ) {
	/**
	 * Stub, for PHPStan only.
	 *
	 * @param string $status Status.
	 * @return string
	 */
	function wc_get_order_status_name( $status ) { // phpcs:ignore Universal.Files.SeparateFunctionsFromOO
		return '';
	}
}

if ( ! class_exists( 'WP_CLI' ) ) {
	/**
	 * Stub of WP-CLI, for PHPStan only.
	 */
	class WP_CLI { // phpcs:ignore Generic.Files.OneObjectStructurePerFile,Universal.Files.SeparateFunctionsFromOO,PEAR.NamingConventions.ValidClassName.Invalid,Generic.Classes.OpeningBraceSameLine
		/**
		 * Register a command.
		 *
		 * @param string $name Name.
		 * @param mixed  $cb   Callable.
		 * @param array  $args Args.
		 */
		public static function add_command( $name, $cb, $args = array() ) {}

		/**
		 * Print an error.
		 *
		 * @param string $m    Message.
		 * @param mixed  $exit Whether to exit.
		 */
		public static function error( $m, $exit = true ) {}

		/**
		 * Print a line.
		 *
		 * @param string $m Message.
		 */
		public static function log( $m ) {}

		/**
		 * Exit.
		 *
		 * @param int $code Code.
		 */
		public static function halt( $code ) {}
	}
}

