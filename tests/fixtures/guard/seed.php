<?php
/**
 * `bin/dev wp eval-file tests/fixtures/guard/seed.php up|down`: the guard lab for Playwright specs.
 *
 * @package Performant\DropshippingGuard
 */

require_once __DIR__ . '/GuardLab.php';

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
$perfguard_action = isset( $args[0] ) ? $args[0] : 'up';

if ( 'down' === $perfguard_action ) {
	GuardLab::teardown();
} else {
	GuardLab::store();
	GuardLab::products();
}
