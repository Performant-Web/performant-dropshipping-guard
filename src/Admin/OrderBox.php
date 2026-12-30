<?php
/**
 * The Margin box on the order edit screen (SPEC §8 F4).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Admin;

use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;
use Performant\DropshippingGuard\Listeners;
use Performant\DropshippingGuard\Money;
use Performant\DropshippingGuard\OrderChecker;
use Performant\DropshippingGuard\Rest;
use Performant\DropshippingGuard\Rules\OrderRules;
use Performant\DropshippingGuard\Settings;
use WC_Order;
use WC_Order_Item_Product;
use WP_Post;

/**
 * Renders the stored result of an order beside its items; assets/admin.js sends the buttons to the routes.
 */
final class OrderBox {

	public const ID = 'perfguard-margin';

	/**
	 * Hook the box (admin requests only).
	 */
	public static function register(): void {
		if ( is_admin() ) {
			add_action( 'add_meta_boxes', array( self::class, 'add' ) );
		}
	}

	/**
	 * The order edit screen's id in the storage mode in use.
	 */
	public static function screen_id(): string {
		if ( ! function_exists( 'wc_get_container' ) || ! function_exists( 'wc_get_page_screen_id' ) || ! class_exists( CustomOrdersTableController::class ) ) {
			return 'shop_order';
		}
		$hpos = wc_get_container()->get( CustomOrdersTableController::class )->custom_orders_table_usage_is_enabled();
		return $hpos ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
	}

	/**
	 * Whether the current screen is the order edit screen and the user may see our box.
	 */
	public static function is_order_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return null !== $screen && self::screen_id() === $screen->id && current_user_can( Rest::capability() );
	}

	/**
	 * Register the box, for users with the capability only.
	 */
	public static function add(): void {
		if ( ! current_user_can( Rest::capability() ) ) {
			return;
		}
		add_meta_box( self::ID, __( 'Margin', 'performant-dropshipping-guard' ), array( self::class, 'render' ), self::screen_id(), 'normal', 'default' );
	}

	/**
	 * Print the box.
	 *
	 * @param WP_Post|WC_Order $post_or_order The post (posts storage) or the order (HPOS).
	 */
	public static function render( $post_or_order ): void {
		$order = $post_or_order instanceof WP_Post ? wc_get_order( $post_or_order->ID ) : $post_or_order;
		if ( ! $order instanceof WC_Order || 'shop_order' !== $order->get_type() ) {
			return;
		}
		echo '<div class="perfguard-box">';
		$status = (string) $order->get_meta( '_perfguard_status', true, 'edit' );
		if ( '' === $status ) {
			self::unchecked( $order );
		} else {
			self::checked( $order, $status );
		}
		echo '</div>';
	}

	/**
	 * Whether the order's status is one that is checked.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function checkable( WC_Order $order ): bool {
		// The PHPStan stub of WC_Order lacks has_status().
		return (bool) $order->has_status( Listeners::check_statuses() ); // @phpstan-ignore method.notFound
	}

	/**
	 * An order with no result yet.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function unchecked( WC_Order $order ): void {
		echo '<p>' . esc_html__( 'Not checked yet. Orders are checked when they become Processing, On hold or Completed.', 'performant-dropshipping-guard' ) . '</p>';
		if ( self::checkable( $order ) ) {
			self::extra_field( $order );
			self::button( $order, 'check', __( 'Check now', 'performant-dropshipping-guard' ) );
		}
	}

	/**
	 * An order with a stored result.
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $status Stored status slug.
	 */
	private static function checked( WC_Order $order, string $status ): void {
		$meta    = static fn( string $key ): string => (string) $order->get_meta( $key, true, 'edit' );
		$current = OrderChecker::evaluate( $order );
		$fix     = OrderRules::fix(
			array(
				'status'     => $status,
				'margin_pct' => $meta( '_perfguard_margin_pct' ),
				'extra_only' => Rest::is_extra_only( $status, $current['lines'] ),
			),
			Settings::min_margin(),
			$order->get_currency(),
			(string) get_option( 'woocommerce_currency' )
		);
		echo '<p><strong>' . esc_html( OrderRules::label( $status ) ) . '</strong></p>';
		if ( '' !== $fix ) {
			echo '<p class="perfguard-fix">' . esc_html( $fix ) . '</p>';
		}

		if ( 'other_currency' !== $status ) {
			self::lines( $order, $current['lines'] );
		}
		if ( ! in_array( $status, array( 'other_currency', 'no_cost' ), true ) ) {
			self::totals( $meta );
			self::extra_rows( $order, $current['lines'], $meta );
			if ( self::changed( $current, $meta ) ) {
				echo '<p class="perfguard-changed">' . esc_html__( 'Items or settings changed since the check. Press Check again.', 'performant-dropshipping-guard' ) . '</p>';
			}
		}
		self::extra_field( $order );
		$date = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $meta( '_perfguard_checked' ) );
		/* translators: %s: date and time. */
		echo '<p>' . esc_html( sprintf( __( 'Checked %s', 'performant-dropshipping-guard' ), (string) $date ) ) . '</p>';

		if ( self::checkable( $order ) ) {
			self::button( $order, 'check', __( 'Check again', 'performant-dropshipping-guard' ) );
		}
		if ( OrderRules::is_flagged( $status ) ) {
			self::review( $order, $meta( '_perfguard_reviewed' ) );
		}
	}

	/**
	 * Whether the items now give other sums than the stored ones.
	 *
	 * @param array    $current evaluate() result.
	 * @phpstan-param array<string, mixed> $current
	 * @param callable $meta    Stored meta reader.
	 */
	private static function changed( array $current, callable $meta ): bool {
		if ( null === $current['revenue'] ) {
			return true;
		}
		$d = wc_get_price_decimals();
		return Money::format( (float) $current['revenue'], $d ) !== $meta( '_perfguard_revenue' )
			|| Money::format( (float) $current['cost'], $d ) !== $meta( '_perfguard_cost' );
	}

	/**
	 * One row per product line, from the order's items each time.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $lines evaluate() lines.
	 * @phpstan-param array<int, array<string, mixed>> $lines
	 */
	private static function lines( WC_Order $order, array $lines ): void {
		$items = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( $item instanceof WC_Order_Item_Product ) {
				$items[ $item->get_id() ] = $item;
			}
		}
		$d = wc_get_price_decimals();
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Item', 'performant-dropshipping-guard' ), __( 'Quantity', 'performant-dropshipping-guard' ), __( 'Revenue', 'performant-dropshipping-guard' ), __( 'Cost', 'performant-dropshipping-guard' ), __( 'Margin', 'performant-dropshipping-guard' ) ) as $head ) {
			echo '<th>' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $lines as $line ) {
			$item = $items[ $line['item_id'] ] ?? null;
			if ( null === $item ) {
				continue;
			}
			echo '<tr><td>' . esc_html( (string) $item->get_name() ); // @phpstan-ignore method.notFound
			if ( $line['below'] ) {
				echo ' <span class="perfguard-below">' . esc_html__( 'Below cost', 'performant-dropshipping-guard' ) . '</span>';
			}
			echo '</td><td>' . esc_html( (string) $item->get_quantity() ) . '</td>'; // @phpstan-ignore method.notFound
			echo '<td>' . self::price( $line['revenue'] ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by price().
			if ( $line['without_cost'] ) {
				echo '<td>' . esc_html__( 'No cost recorded', 'performant-dropshipping-guard' ) . '</td><td></td>';
			} else {
				echo '<td>' . self::price( $line['cost'] ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by price().
				echo '<td>' . self::price( Money::margin( $line['revenue'], $line['cost'], $d ) ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by price().
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * The stored totals, in the store currency (they are stored in it, F9).
	 *
	 * @param callable $meta Stored meta reader.
	 */
	private static function totals( callable $meta ): void {
		$parts = array();
		foreach ( array(
			'_perfguard_revenue' => __( 'Revenue', 'performant-dropshipping-guard' ),
			'_perfguard_cost'    => __( 'Cost', 'performant-dropshipping-guard' ),
			'_perfguard_margin'  => __( 'Margin', 'performant-dropshipping-guard' ),
		) as $key => $label ) {
			$parts[ $label ] = self::price( (float) $meta( $key ) );
		}
		$pct = $meta( '_perfguard_margin_pct' );
		if ( '' !== $pct ) {
			$parts[ __( 'Margin %', 'performant-dropshipping-guard' ) ] = esc_html( $pct . '%' );
		}
		echo '<p class="perfguard-totals">';
		foreach ( $parts as $label => $value ) {
			echo '<span>' . esc_html( $label ) . ': <strong>' . $value . '</strong></span> &nbsp; '; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by price().
		}
		echo '</p>';
	}

	/**
	 * The v0.2 rows: Extra costs, Shipping and fees counted, Converted (F7, F8, F9).
	 *
	 * @param WC_Order $order Order.
	 * @param array    $lines evaluate() lines.
	 * @phpstan-param array<int, array<string, mixed>> $lines
	 * @param callable $meta  Stored meta reader.
	 */
	private static function extra_rows( WC_Order $order, array $lines, callable $meta ): void {
		$d        = wc_get_price_decimals();
		$costs    = 0.0;
		$revenues = 0.0;
		foreach ( $lines as $line ) {
			if ( ! $line['without_cost'] ) {
				$costs    += $line['cost'];
				$revenues += $line['revenue'];
			}
		}
		$rows  = array();
		$extra = Money::round( (float) $meta( '_perfguard_cost' ) - $costs, $d );
		if ( 0.0 !== $extra ) {
			$rows[ __( 'Extra costs', 'performant-dropshipping-guard' ) ] = self::price( $extra );
		}
		$counted = Money::round( (float) $meta( '_perfguard_revenue' ) - $revenues, $d );
		if ( ( Settings::ship_in() || Settings::fees_in() ) && 0.0 !== $counted ) {
			$rows[ __( 'Shipping and fees counted', 'performant-dropshipping-guard' ) ] = self::price( $counted );
		}
		$store = (string) get_option( 'woocommerce_currency' );
		$rate  = OrderChecker::rate( $order->get_currency(), $store );
		foreach ( $rows as $label => $value ) {
			echo '<p class="perfguard-extra">' . esc_html( $label ) . ': <strong>' . $value . '</strong></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by price().
		}
		if ( null !== $rate ) {
			/* translators: 1: order currency, 2: rate. */
			echo '<p class="perfguard-converted">' . esc_html( sprintf( __( 'Converted from %1$s at %2$s, your setting', 'performant-dropshipping-guard' ), $order->get_currency(), (string) $rate ) ) . '</p>';
		}
	}

	/**
	 * The extra cost typed on this order (F12); shown on a checkable order to a user with the capability.
	 *
	 * @param WC_Order $order Order.
	 */
	private static function extra_field( WC_Order $order ): void {
		if ( ! self::checkable( $order ) || ! current_user_can( Rest::capability() ) ) {
			return;
		}
		$id = 'perfguard-extra-order-' . (int) $order->get_id();
		/* translators: %s: store currency symbol. */
		$label = sprintf( __( 'Extra cost for this order (%s)', 'performant-dropshipping-guard' ), html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ) ); // @phpstan-ignore function.notFound
		printf(
			'<p class="perfguard-extra-order"><label for="%1$s">%2$s</label> <input type="text" inputmode="decimal" id="%1$s" class="small-text" value="%3$s"> ',
			esc_attr( $id ),
			esc_html( $label ),
			esc_attr( (string) $order->get_meta( '_perfguard_extra_order', true, 'edit' ) )
		);
		self::button( $order, 'extra', __( 'Save extra cost', 'performant-dropshipping-guard' ) );
		echo '</p>';
	}

	/**
	 * Mark as reviewed, or Reviewed <date> with Undo.
	 *
	 * @param WC_Order $order    Order.
	 * @param string   $reviewed Stored reviewed timestamp, or ''.
	 */
	private static function review( WC_Order $order, string $reviewed ): void {
		if ( '' === $reviewed ) {
			self::button( $order, 'review', __( 'Mark as reviewed', 'performant-dropshipping-guard' ) );
			return;
		}
		/* translators: %s: date. */
		echo '<p>' . esc_html( sprintf( __( 'Reviewed %s', 'performant-dropshipping-guard' ), (string) wp_date( get_option( 'date_format' ), (int) $reviewed ) ) ) . ' ';
		self::button( $order, 'unreview', __( 'Undo', 'performant-dropshipping-guard' ) );
		echo '</p>';
	}

	/**
	 * An amount in the store currency, as safe HTML.
	 *
	 * @param float $amount Amount.
	 */
	private static function price( float $amount ): string {
		return wp_kses_post( wc_price( $amount ) );
	}

	/**
	 * One action button.
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $action check, review, unreview or extra.
	 * @param string   $label  Button text.
	 */
	private static function button( WC_Order $order, string $action, string $label ): void {
		printf(
			'<button type="button" class="button" data-perfguard-order="%s" data-id="%d">%s</button> ',
			esc_attr( $action ),
			(int) $order->get_id(),
			esc_html( $label )
		);
	}
}
