<?php
/**
 * Uninstall. Delegates to Lifecycle::uninstall() (SPEC §14).
 *
 * @package Performant\DropshippingGuard
 */

// This file must parse on old PHP, as the bootstrap does: no PHP 8 syntax here.

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/src/Requirements.php';

if ( ! Performant\DropshippingGuard\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	return;
}

require_once __DIR__ . '/src/Lifecycle.php';
Performant\DropshippingGuard\Lifecycle::uninstall();
