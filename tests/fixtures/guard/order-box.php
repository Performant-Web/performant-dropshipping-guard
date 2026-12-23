<?php
/**
 * Test only: `up` creates the lab orders, checks row A as processing and prints its ID; `down` removes them.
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
$perfguard_o   = wc_get_order( $perfguard_ids['A below cost'] );
$perfguard_o->set_status( 'processing' );
$perfguard_o->save();
Performant\DropshippingGuard\OrderChecker::check( $perfguard_o->get_id() );
echo $perfguard_o->get_id(); // phpcs:ignore WordPress.Security.EscapeOutput
