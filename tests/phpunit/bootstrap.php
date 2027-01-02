<?php
/**
 * PHPUnit bootstrap: loads the WordPress test suite (wp-env tests-cli sets WP_TESTS_DIR) and the plugin.
 *
 * @package Performant\DropshippingGuard
 */

$perfguard_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $perfguard_tests_dir ) {
	$perfguard_tests_dir = '/wordpress-phpunit';
}

if ( ! file_exists( $perfguard_tests_dir . '/includes/functions.php' ) ) {
	fwrite( STDERR, "WordPress test suite not found in {$perfguard_tests_dir}. Run the tests inside wp-env (see CLAUDE.md).\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.Security.EscapeOutput.OutputNotEscaped
	exit( 1 );
}

// The WordPress test suite reads this exact name.
define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__, 2 ) . '/vendor/yoast/phpunit-polyfills' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound

require_once $perfguard_tests_dir . '/includes/functions.php';
require_once __DIR__ . '/accessible.php';

// WooCommerce (bin/dev up with WOOCOMMERCE=on). Without it the run exits below, after the WordPress suite has loaded.
$perfguard_woocommerce = dirname( __DIR__, 3 ) . '/woocommerce/woocommerce.php';

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $perfguard_woocommerce ) {
		if ( file_exists( $perfguard_woocommerce ) ) {
			require $perfguard_woocommerce;
		}
		require dirname( __DIR__, 2 ) . '/performant-dropshipping-guard.php';
	}
);

// WooCommerce's tables in the test database, as its own test suite creates them.
tests_add_filter(
	'setup_theme',
	static function () {
		if ( class_exists( 'WC_Install' ) ) {
			WC_Install::install();
			// The HPOS tables too, here before any test: one made inside a test is a temporary table, and MySQL
			// can't use a temporary table twice in one query, as the HPOS order queries do (issue #230).
			wc_get_container()->get( Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class )->create_database_tables();
			// Headers are already sent in a test run: no session cookie at logout.
			add_filter( 'woocommerce_set_cookie_enabled', '__return_false' );
		}
	}
);

require $perfguard_tests_dir . '/includes/bootstrap.php';

// get_plugin_data() for the header tests.
require_once ABSPATH . 'wp-admin/includes/plugin.php';

// Every class under test needs WooCommerce (SPEC §11). Fail the run here rather than skip each test: a skip is green in CI.
if ( ! class_exists( 'WooCommerce' ) ) {
	fwrite( STDERR, "WooCommerce is not loaded, and the PHPUnit suite needs it (SPEC §11). Start the dev site with WOOCOMMERCE=on (bin/dev up).\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.Security.EscapeOutput.OutputNotEscaped
	exit( 1 );
}

// The guard lab (SPEC §12).
require_once __DIR__ . '/../fixtures/guard/GuardLab.php';
require_once __DIR__ . '/../fixtures/guard/GuardOrders.php';
