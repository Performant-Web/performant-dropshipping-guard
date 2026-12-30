<?php
/**
 * Test only: `up` creates the lab orders, checks rows A and C as processing and prints their IDs, space separated; `down` removes them.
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
foreach ( array( 'A below cost', 'C ok' ) as $perfguard_name ) {
	$perfguard_o = wc_get_order( $perfguard_ids[ $perfguard_name ] );
	$perfguard_o->set_status( 'processing' );
	$perfguard_o->save();
	Performant\DropshippingGuard\OrderChecker::check( $perfguard_o->get_id() );
}
echo (int) $perfguard_ids['A below cost'] . ' ' . (int) $perfguard_ids['C ok']; // phpcs:ignore WordPress.Security.EscapeOutput
