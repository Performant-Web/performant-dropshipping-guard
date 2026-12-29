<?php
/**
 * Test-only query log for the conflict spec (#184, SPEC §12 Must never 7). tests/ never ships (.distignore).
 *
 * tests/e2e/conflict.spec.ts copies this file into the tests site's wp-content/mu-plugins and removes it
 * afterwards. While it is there, every request (the browser's, WP-CLI's, WP-Cron's and Action Scheduler's,
 * since the full check runs in the background) saves its queries, and at the end appends to
 * wp-content/perfguard-conflict-queries.jsonl each query whose call stack passes through our namespace:
 * { "sql": "...", "caller": "..." } per line. The spec reads the file and looks for the other plugins' keys.
 *
 * @package Performant\DropshippingGuard
 */

// wpdb checks SAVEQUERIES on each query, so every query from here on is saved with its caller.
if ( ! defined( 'SAVEQUERIES' ) ) {
	define( 'SAVEQUERIES', true );
}

add_action(
	'shutdown',
	static function () {
		// Registered now, it runs after every other shutdown callback, the plugin's own included.
		register_shutdown_function( 'perfguard_conflict_record' );
	},
	PHP_INT_MAX
);

/**
 * Append this request's queries that came from our plugin to the log.
 */
function perfguard_conflict_record(): void {
	global $wpdb;
	$lines = '';
	foreach ( (array) $wpdb->queries as $query ) {
		$caller = (string) ( $query[2] ?? '' );
		if ( false === strpos( $caller, 'Performant\\DropshippingGuard' ) ) {
			continue;
		}
		$lines .= wp_json_encode(
			array(
				'sql'    => (string) $query[0],
				'caller' => $caller,
			)
		) . "\n";
	}
	if ( '' === $lines ) {
		return;
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test-only log, written after WordPress has shut down.
	file_put_contents( WP_CONTENT_DIR . '/perfguard-conflict-queries.jsonl', $lines, FILE_APPEND | LOCK_EX );
}
