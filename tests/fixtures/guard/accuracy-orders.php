<?php
/**
 * Test only: `up` creates the lab orders, checks rows A to F (the F3 worked examples and the EUR order) and prints their IDs as JSON; `down` removes them.
 *
 * The v0.2 orders stay pending, so they are not counted. Used by tests/e2e/accuracy-counts.spec.ts.
 *
 * @package Performant\DropshippingGuard
 */

require_once __DIR__ . '/GuardLab.php';
require_once __DIR__ . '/GuardOrders.php';

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
$perfguard_action = isset( $args[0] ) ? $args[0] : 'up';

if ( 'down' === $perfguard_action ) {
	GuardOrders::teardown();
	return;
}
$perfguard_ids = GuardOrders::orders();
foreach ( array( 'A below cost', 'B under min', 'C ok', 'D line no cost', 'E free line', 'F other currency' ) as $perfguard_name ) {
	$perfguard_o = wc_get_order( $perfguard_ids[ $perfguard_name ] );
	$perfguard_o->set_status( 'processing' );
	$perfguard_o->save();
	Performant\DropshippingGuard\OrderChecker::check( $perfguard_o->get_id() );
}
echo wp_json_encode( $perfguard_ids ); // phpcs:ignore WordPress.Security.EscapeOutput
