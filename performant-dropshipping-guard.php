<?php
/**
 * Plugin Name:       Performant Dropshipping Guard
 * Description:       Warns you when a product or an order sells below what your supplier charges you, using WooCommerce's own cost field. Nothing leaves your site.
 * Version:           0.1.0
 * Requires at least: 6.8
 * Requires PHP:      8.0
 * Requires Plugins:  woocommerce
 * WC requires at least: 10.3
 * WC tested up to:     11.4.1
 * Author:            Performant
 * Author URI:        https://performantweb.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       performant-dropshipping-guard
 *
 * @package Performant\DropshippingGuard
 */

// This file must parse on old PHP so the requirement check can run: no PHP 8 syntax here.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PERFGUARD_VERSION', '0.1.0' );
define( 'PERFGUARD_FILE', __FILE__ );
define( 'PERFGUARD_DIR', __DIR__ );

require_once __DIR__ . '/src/Requirements.php';

if ( ! Performant\DropshippingGuard\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	// The message is translated at display time (translations can't load this early), on the Plugins screen only.
	add_action( 'admin_notices', array( 'Performant\\DropshippingGuard\\Requirements', 'render_notice' ) );
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\DropshippingGuard\Autoloader::register( __DIR__ . '/src' );

add_action( 'plugins_loaded', array( Performant\DropshippingGuard\Plugin::class, 'boot' ) );

register_activation_hook( __FILE__, array( Performant\DropshippingGuard\Lifecycle::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Performant\DropshippingGuard\Lifecycle::class, 'deactivate' ) );
