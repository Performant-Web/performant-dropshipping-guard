<?php
/**
 * Product and status hooks into the checker and the pending set (SPEC §8 F1 When it runs).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard;

use Performant\DropshippingGuard\Core\Events;
use Performant\DropshippingGuard\Jobs\Pending;
use Throwable;

/**
 * Hooks only collect IDs. At the end of the request flush() checks the first one inline and hands the rest to
 * the pending set, so a request checks at most one item inline. Acting at shutdown matters because
 * transition_post_status fires before WooCommerce has saved the price and cost meta.
 */
final class Listeners {

	/**
	 * IDs collected this request, in order, as keys.
	 *
	 * @var array<int, true>
	 */
	private static array $queue = array();

	/**
	 * Whether flush() is running; hooks ignore new IDs meanwhile.
	 *
	 * @var bool
	 */
	private static bool $flushing = false;

	/**
	 * Whether the shutdown hook is registered.
	 *
	 * @var bool
	 */
	private static bool $scheduled = false;

	/**
	 * Register the product hooks.
	 */
	public static function register(): void {
		foreach ( array( 'woocommerce_new_product', 'woocommerce_update_product', 'woocommerce_new_product_variation', 'woocommerce_update_product_variation' ) as $hook ) {
			add_action( $hook, array( self::class, 'on_save' ) );
		}
		add_action( 'transition_post_status', array( self::class, 'on_transition' ), 10, 3 );
		foreach ( self::check_statuses() as $status ) {
			add_action( 'woocommerce_order_status_' . $status, array( self::class, 'order_status' ), 10, 2 );
		}
	}

	/**
	 * The order statuses that trigger a check, without the wc- prefix (SPEC §8 F3).
	 *
	 * @return list<string>
	 */
	public static function check_statuses(): array {
		$statuses = apply_filters( 'perfguard_check_statuses', array( 'processing', 'on-hold', 'completed' ) );
		return array_values( array_filter( (array) $statuses, 'is_string' ) );
	}

	/**
	 * An order reached a checked status: check it once, inline. Never throws, so checkout is never blocked.
	 *
	 * @param int         $order_id Order ID.
	 * @param object|null $order    The order, when WooCommerce passes it.
	 */
	public static function order_status( $order_id, $order = null ): void {
		$order_id = (int) $order_id;
		try {
			if ( ! get_option( 'perfguard_version' ) || ! Cogs::enabled() ) {
				return;
			}
			if ( ! $order instanceof \WC_Order ) {
				$order = wc_get_order( $order_id );
			}
			if ( ! $order instanceof \WC_Order || 'shop_order' !== $order->get_type() ) {
				return;
			}
			if ( '' !== (string) $order->get_meta( '_perfguard_status', true, 'edit' ) ) {
				return;
			}
			OrderChecker::check( $order );
		} catch ( Throwable $e ) {
			// The class only: a message could carry customer data (SPEC §6.6).
			Events::failure(
				'order_check_error',
				array(
					'order' => $order_id,
					'class' => get_class( $e ),
				)
			);
		}
	}

	/**
	 * A product or variation was saved.
	 *
	 * @param int $id Product or variation ID.
	 */
	public static function on_save( $id ): void {
		self::collect( (int) $id );
	}

	/**
	 * A post changed status.
	 *
	 * @param string   $new_status New status.
	 * @param string   $old_status Old status.
	 * @param \WP_Post $post       The post.
	 */
	public static function on_transition( $new_status, $old_status, $post ): void {
		if ( $new_status === $old_status ) {
			return;
		}
		if ( in_array( $post->post_type, array( 'product', 'product_variation' ), true ) ) {
			self::collect( (int) $post->ID );
		}
	}

	/**
	 * Check the first collected item inline, queue the rest. Safe to call twice.
	 */
	public static function flush(): void {
		$ids         = array_keys( self::$queue );
		self::$queue = array();
		if ( array() === $ids || self::$flushing ) {
			return;
		}
		self::$flushing = true;
		try {
			if ( Cogs::enabled() ) {
				$first = array_shift( $ids );
				ProductChecker::check( $first );
				if ( array() !== $ids ) {
					Pending::add( $ids );
				}
			}
		} catch ( Throwable $e ) {
			Events::failure( 'product_check_error', array( 'id' => (int) ( $first ?? 0 ) ) );
		} finally {
			self::$flushing = false;
		}
	}

	/**
	 * Add an item, or a variable product's variations, to this request's list.
	 *
	 * @param int $id Product or variation ID.
	 */
	private static function collect( int $id ): void {
		if ( $id <= 0 || self::$flushing || ! get_option( 'perfguard_version' ) || ! Cogs::enabled() ) {
			return;
		}
		$type = get_post_type( $id );
		if ( 'product_variation' !== $type && 'product' !== $type ) {
			return;
		}
		$ids = array( $id );
		if ( 'product' === $type ) {
			$product = wc_get_product( $id );
			if ( $product && $product->is_type( 'variable' ) && method_exists( $product, 'get_children' ) ) {
				$ids = $product->get_children();
			}
		}
		foreach ( $ids as $item ) {
			self::$queue[ (int) $item ] = true;
		}
		if ( ! self::$scheduled ) {
			self::$scheduled = true;
			add_action( 'shutdown', array( self::class, 'flush' ), 1 );
		}
	}
}
