<?php
/**
 * Test-only: the leftover scan of QUALITY §3.1 for tests/e2e/org/lifecycle.spec.ts. Run with
 * `wp eval-file <this file>`, with the plugin inactive or uninstalled: it uses no plugin code.
 *
 * Prints a JSON list of what still carries our prefix, each as `<where>:<name>`: options and network
 * options, user, post and HPOS order meta keys, cron hooks on any site, Action Scheduler groups, tables, and an
 * uploads folder.
 *
 * @package Performant\DropshippingGuard
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.NamingConventions.PrefixAllGlobals -- a test-only scan.

global $wpdb;
$perfguard_like  = '%' . $wpdb->esc_like( 'perfguard' ) . '%';
$perfguard_found = array();
$perfguard_scan  = static function ( string $where, string $sql ) use ( $wpdb, &$perfguard_found ) {
	foreach ( (array) $wpdb->get_col( $sql ) as $name ) {
		$perfguard_found[] = $where . ':' . $name;
	}
};

$perfguard_sites = is_multisite() ? get_sites(
	array(
		'fields' => 'ids',
		'number' => 0,
	)
) : array( get_current_blog_id() );
foreach ( $perfguard_sites as $perfguard_site ) {
	if ( is_multisite() ) {
		switch_to_blog( (int) $perfguard_site );
	}
	$perfguard_scan( 'option', $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $perfguard_like ) );
	$perfguard_scan( 'postmeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $perfguard_like ) );
	wp_cache_delete( 'cron', 'options' );
	foreach ( (array) _get_cron_array() as $perfguard_hooks ) {
		foreach ( array_keys( (array) $perfguard_hooks ) as $perfguard_hook ) {
			if ( false !== strpos( (string) $perfguard_hook, 'perfguard' ) ) {
				$perfguard_found[] = 'cron:' . $perfguard_hook;
			}
		}
	}
	// Tables named with this site's prefix: the database also holds other installs' (Plugin Check's `wp_pc_`).
	$perfguard_scan( 'table', $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'perfguard' ) . '%' ) );
	$perfguard_groups = $wpdb->prefix . 'actionscheduler_groups';
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $perfguard_groups ) ) ) ) {
		$perfguard_scan( 'actionscheduler_group', $wpdb->prepare( "SELECT slug FROM {$perfguard_groups} WHERE slug LIKE %s", $perfguard_like ) );
	}
	if ( is_multisite() ) {
		restore_current_blog();
	}
}
if ( is_multisite() ) {
	$perfguard_scan( 'sitemeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $perfguard_like ) );
}
$perfguard_scan( 'usermeta', $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $perfguard_like ) );
foreach ( (array) glob( wp_upload_dir( null, false )['basedir'] . '/*perfguard*' ) as $perfguard_path ) {
	$perfguard_found[] = 'uploads:' . basename( (string) $perfguard_path );
}

$perfguard_found = array_values( array_unique( $perfguard_found ) );
sort( $perfguard_found );
echo wp_json_encode( $perfguard_found );
