<?php
/**
 * The Margin column in WooCommerce's products and orders lists (SPEC §8 F10).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Performant\DropshippingGuard\Cogs;
use Performant\DropshippingGuard\ProductChecker;
use Performant\DropshippingGuard\Rest;
use Performant\DropshippingGuard\Rules\OrderRules;
use Performant\DropshippingGuard\Rules\ProductRules;
use Performant\DropshippingGuard\Settings;
use WC_Order;
use WP_Query;

/**
 * Adds the column and the product sort. Reads only what the lists have already loaded: no query per row.
 */
final class ListColumns {

	public const COLUMN = 'perfguard_margin';
	private const QUERY = 'perfguard_margin_sort';
	private const SHOWN = array( 'below_cost', 'sale_below_cost', 'under_min', 'ok' );
	private const MINUS = "\u{2212}";
	private const ALIAS = 'perfguard_s';
	private const HPOS  = 'woocommerce_page_wc-orders';

	/**
	 * Hook the columns: admin only, when the setting is on and the user has the capability.
	 */
	public static function register(): void {
		if ( ! is_admin() ) {
			return;
		}
		// The capability needs the current user, which exists from init on.
		add_action( 'admin_init', array( self::class, 'hook' ) );
	}

	/**
	 * Add the filters when the user has the capability. The setting is not read here: this runs on every
	 * admin request and our option is not autoloaded, so reading it would add a query to screens that
	 * are not lists (SPEC §10). Each filter below reads it when a list asks for its columns.
	 */
	public static function hook(): void {
		if ( ! current_user_can( Rest::capability() ) ) {
			return;
		}
		add_filter( 'manage_edit-product_columns', array( self::class, 'product_columns' ) );
		add_action( 'manage_product_posts_custom_column', array( self::class, 'product_cell' ), 10, 2 );
		add_filter( 'manage_edit-product_sortable_columns', array( self::class, 'sortable' ) );
		add_action( 'pre_get_posts', array( self::class, 'pre_get_posts' ) );
		add_filter( 'posts_clauses', array( self::class, 'posts_clauses' ), 10, 2 );

		add_filter( 'manage_' . self::HPOS . '_columns', array( self::class, 'order_columns' ) );
		add_action( 'manage_' . self::HPOS . '_custom_column', array( self::class, 'hpos_order_cell' ), 10, 2 );
		add_filter( 'manage_edit-shop_order_columns', array( self::class, 'order_columns' ) );
		add_action( 'manage_shop_order_posts_custom_column', array( self::class, 'post_order_cell' ), 10, 2 );
	}

	/**
	 * Insert the column after Price.
	 *
	 * @param mixed $columns Columns.
	 * @return array<string,string>
	 */
	public static function product_columns( $columns ): array {
		return Settings::columns() ? self::insert_after( (array) $columns, 'price' ) : (array) $columns;
	}

	/**
	 * Insert the column after the order total, or last.
	 *
	 * @param mixed $columns Columns.
	 * @return array<string,string>
	 */
	public static function order_columns( $columns ): array {
		return Settings::columns() ? self::insert_after( (array) $columns, 'order_total' ) : (array) $columns;
	}

	/**
	 * Insert our column after a key; last when the key is absent.
	 *
	 * @param array<string,string> $columns Columns.
	 * @param string               $after   Key.
	 * @return array<string,string>
	 */
	private static function insert_after( array $columns, string $after ): array {
		$label = __( 'Margin', 'performant-dropshipping-guard' );
		if ( ! array_key_exists( $after, $columns ) ) {
			$columns[ self::COLUMN ] = $label;
			return $columns;
		}
		$out = array();
		foreach ( $columns as $key => $text ) {
			$out[ $key ] = $text;
			if ( $after === $key ) {
				$out[ self::COLUMN ] = $label;
			}
		}
		return $out;
	}

	/**
	 * Make the products column sortable.
	 *
	 * @param mixed $columns Sortable columns.
	 * @return array<string,mixed>
	 */
	public static function sortable( $columns ): array {
		$columns = (array) $columns;
		if ( ! Settings::columns() ) {
			return $columns;
		}
		$columns[ self::COLUMN ] = array( self::COLUMN, false );
		return $columns;
	}

	/**
	 * Mark the main products query that sorts by our column.
	 *
	 * @param WP_Query $query The query.
	 */
	public static function pre_get_posts( $query ): void {
		if ( ! $query->is_main_query() || 'product' !== $query->get( 'post_type' ) || self::COLUMN !== $query->get( 'orderby' ) || ! Settings::columns() ) {
			return;
		}
		$query->set( self::QUERY, 'desc' === strtolower( (string) $query->get( 'order' ) ) ? 'DESC' : 'ASC' );
	}

	/**
	 * Order by our key with products without a result last in both directions; no product drops out.
	 *
	 * @param array<string,string> $clauses Clauses.
	 * @param WP_Query             $query   The query.
	 * @return array<string,string>
	 */
	public static function posts_clauses( $clauses, $query ): array {
		$clauses = (array) $clauses;
		$dir     = $query->get( self::QUERY );
		if ( 'ASC' !== $dir && 'DESC' !== $dir ) {
			return $clauses;
		}
		global $wpdb;
		$a                  = self::ALIAS;
		$clauses['join']    = ( $clauses['join'] ?? '' ) . $wpdb->prepare( " LEFT JOIN {$wpdb->postmeta} AS {$a} ON ({$wpdb->posts}.ID = {$a}.post_id AND {$a}.meta_key = %s)", '_perfguard_sort' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table names and a constant alias.
		$clauses['orderby'] = "({$a}.meta_value IS NULL) ASC, CAST({$a}.meta_value AS DECIMAL(10,2)) {$dir}, {$wpdb->posts}.ID ASC";
		return $clauses;
	}

	/**
	 * Print a products cell.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Product ID.
	 */
	public static function product_cell( $column, $post_id ): void {
		if ( self::COLUMN !== $column ) {
			return;
		}
		echo wp_kses_post( self::product_html( (int) $post_id ) );
	}

	/**
	 * The products cell: the result of a published simple product, a dash otherwise.
	 *
	 * @param int $id Product ID.
	 */
	public static function product_html( int $id ): string {
		$dash   = '<span aria-hidden="true">&mdash;</span><span class="screen-reader-text">' . esc_html__( 'No result', 'performant-dropshipping-guard' ) . '</span>';
		$status = (string) get_post_meta( $id, '_perfguard_status', true );
		if ( '' === $status || 'publish' !== get_post_status( $id ) ) {
			return $dash;
		}
		$product = wc_get_product( $id );
		if ( ! $product || ! $product->is_type( 'simple' ) ) {
			return $dash;
		}
		if ( 'no_cost' === $status ) {
			return esc_html__( 'No cost', 'performant-dropshipping-guard' );
		}
		if ( ! in_array( $status, self::SHOWN, true ) ) {
			return $dash;
		}
		$pct   = (string) get_post_meta( $id, '_perfguard_margin_pct', true );
		$text  = ProductRules::label( $status ) . ( '' === $pct ? '' : ' ' . self::percent( $pct ) );
		$fix   = Cogs::enabled() ? ProductRules::fix( ProductChecker::evaluate( $product ), Settings::min_margin() ) : '';
		$title = '' === $fix ? '' : ' title="' . esc_attr( $fix ) . '"';
		return '<span' . $title . '>' . esc_html( $text ) . '</span>';
	}

	/**
	 * Print an orders cell on the HPOS list.
	 *
	 * @param string $column Column key.
	 * @param mixed  $order  The order.
	 */
	public static function hpos_order_cell( $column, $order ): void {
		if ( self::COLUMN === $column && $order instanceof WC_Order ) {
			echo wp_kses_post( self::order_html( $order ) );
		}
	}

	/**
	 * Print an orders cell on the posts-storage list.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Order ID.
	 */
	public static function post_order_cell( $column, $post_id ): void {
		if ( self::COLUMN !== $column ) {
			return;
		}
		$order = wc_get_order( (int) $post_id );
		if ( $order instanceof WC_Order ) {
			echo wp_kses_post( self::order_html( $order ) );
		}
	}

	/**
	 * The orders cell. Nothing for a refund.
	 *
	 * @param WC_Order $order The order.
	 */
	public static function order_html( WC_Order $order ): string {
		if ( 'shop_order' !== $order->get_type() ) {
			return '';
		}
		$status = (string) $order->get_meta( '_perfguard_status', true, 'edit' );
		if ( '' === $status ) {
			return esc_html__( 'Not checked', 'performant-dropshipping-guard' );
		}
		$pct  = (string) $order->get_meta( '_perfguard_margin_pct', true, 'edit' );
		$text = OrderRules::label( $status ) . ( '' === $pct ? '' : ' ' . self::percent( $pct ) );
		$html = esc_html( $text );
		if ( '' !== (string) $order->get_meta( '_perfguard_reviewed', true, 'edit' ) ) {
			$html .= '<br><em>' . esc_html__( 'Reviewed', 'performant-dropshipping-guard' ) . '</em>';
		}
		return $html;
	}

	/**
	 * A stored margin % as text, with a true minus sign.
	 *
	 * @param string $pct Stored value like "-10.00".
	 */
	private static function percent( string $pct ): string {
		return ( '-' === substr( $pct, 0, 1 ) ? self::MINUS . substr( $pct, 1 ) : $pct ) . '%';
	}
}
