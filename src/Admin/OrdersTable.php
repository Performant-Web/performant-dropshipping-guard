<?php
/**
 * The Orders tab's list (SPEC §8 F4).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;
use Performant\DropshippingGuard\Cogs;
use Performant\DropshippingGuard\Rules\OrderRules;
use WC_Order;
use WP_List_Table;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Checked orders by view, newest first, through wc_get_orders() with a meta_query on our keys.
 */
final class OrdersTable extends WP_List_Table {

	public const PER_PAGE_OPTION = 'perfguard_orders_per_page';
	private const DEFAULT_VIEW   = 'waiting';
	private const FLAGGED        = array( 'below_cost', 'under_min' );

	/**
	 * The current view key.
	 *
	 * @var string
	 */
	private string $view;

	/**
	 * Items of the current page.
	 *
	 * @var array<int,WC_Order>
	 */
	public $items = array();

	/**
	 * Fixed screen so the table works the same in tests and on the page.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'order',
				'plural'   => 'orders',
				'screen'   => 'perfguard-orders',
			)
		);
		// A read-only view choice; unknown values fall back to the default.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$view       = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
		$this->view = isset( self::labels()[ $view ] ) ? $view : self::DEFAULT_VIEW;
	}

	/**
	 * The views and their labels.
	 *
	 * @return array<string,string>
	 */
	private static function labels(): array {
		return array(
			'waiting'        => __( 'Waiting for review', 'performant-dropshipping-guard' ),
			'below_cost'     => __( 'Below cost', 'performant-dropshipping-guard' ),
			'under_min'      => __( 'Under your minimum', 'performant-dropshipping-guard' ),
			'reviewed'       => __( 'Reviewed', 'performant-dropshipping-guard' ),
			'no_cost'        => __( 'No cost recorded', 'performant-dropshipping-guard' ),
			'other_currency' => __( 'Other currency', 'performant-dropshipping-guard' ),
		);
	}

	/**
	 * The screen option on our screen.
	 */
	public static function add_screen_option(): void {
		add_screen_option(
			'per_page',
			array(
				'label'   => __( 'Orders per page', 'performant-dropshipping-guard' ),
				'default' => 20,
				'option'  => self::PER_PAGE_OPTION,
			)
		);
	}

	/**
	 * Save the screen option.
	 *
	 * @param mixed  $status Existing value.
	 * @param string $option Option name.
	 * @param mixed  $value  Submitted value.
	 * @return int
	 */
	public static function save_per_page( $status, $option, $value ): int {
		unset( $status, $option );
		return max( 1, min( 200, (int) $value ) );
	}

	/**
	 * The tab body.
	 */
	public static function render_tab(): void {
		( new self() )->render_body();
	}

	/**
	 * Print the body.
	 */
	public function render_body(): void {
		if ( ! Cogs::enabled() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Checks are paused while Cost of Goods Sold is off.', 'performant-dropshipping-guard' ) . '</p></div>';
		}
		$this->prepare_items();
		if ( array() === $this->items && ! $this->any_checked() ) {
			echo '<p>' . esc_html__( 'No order has been checked yet. Orders are checked when they become Processing, On hold or Completed, from the moment the plugin is active.', 'performant-dropshipping-guard' ) . '</p>';
			return;
		}
		$this->views();
		$this->display();
	}

	/**
	 * Run wc_get_orders() with our meta_query on either storage.
	 *
	 * HPOS applies a meta_query. WooCommerce's posts storage refuses it (a doing-it-wrong notice, and the filter is dropped), so there it travels as a private query var that a filter, added for this one call, copies into the WP_Query args (SPEC §15 question 3).
	 *
	 * @param array<string,mixed> $args Query arguments, with 'meta_query'.
	 * @return mixed
	 */
	private static function query( array $args ) {
		if ( function_exists( 'wc_get_container' ) && class_exists( CustomOrdersTableController::class ) && wc_get_container()->get( CustomOrdersTableController::class )->custom_orders_table_usage_is_enabled() ) {
			return wc_get_orders( $args );
		}
		$args['perfguard_meta_query'] = $args['meta_query'];
		unset( $args['meta_query'] );
		$copy = static function ( $wp_args, $vars ) {
			if ( is_array( $wp_args ) && is_array( $vars ) && ! empty( $vars['perfguard_meta_query'] ) ) {
				$wp_args['meta_query'] = array( $vars['perfguard_meta_query'] ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				unset( $wp_args['perfguard_meta_query'] );
			}
			return $wp_args;
		};
		add_filter( 'woocommerce_order_data_store_cpt_get_orders_query', $copy, 10, 2 );
		try {
			return wc_get_orders( $args );
		} finally {
			remove_filter( 'woocommerce_order_data_store_cpt_get_orders_query', $copy, 10 );
		}
	}

	/**
	 * Whether any order was ever checked (run only when the view is empty).
	 */
	private function any_checked(): bool {
		$ids = self::query(
			array(
				'type'       => 'shop_order',
				'limit'      => 1,
				'return'     => 'ids',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one row, on an empty view only.
					array(
						'key'     => '_perfguard_status',
						'compare' => 'EXISTS',
					),
				),
			)
		);
		return array() !== $ids;
	}

	/**
	 * The meta_query of the current view.
	 *
	 * @return array<int|string,mixed>
	 */
	private function meta_query(): array {
		$in = array(
			'key'     => '_perfguard_status',
			'value'   => self::FLAGGED,
			'compare' => 'IN',
		);
		if ( 'waiting' === $this->view || 'reviewed' === $this->view ) {
			return array(
				'relation' => 'AND',
				$in,
				array(
					'key'     => '_perfguard_reviewed',
					'compare' => 'waiting' === $this->view ? 'NOT EXISTS' : 'EXISTS',
				),
			);
		}
		return array(
			array(
				'key'   => '_perfguard_status',
				'value' => $this->view,
			),
		);
	}

	/**
	 * Only the current view shows its count.
	 *
	 * @return array<string,string>
	 */
	protected function get_views(): array {
		$links = array();
		foreach ( self::labels() as $key => $label ) {
			$url = add_query_arg(
				array(
					'page' => Screen::SLUG,
					'tab'  => 'orders',
					'view' => $key,
				),
				admin_url( 'admin.php' )
			);

			$count         = $key === $this->view ? sprintf( ' <span class="count">(%d)</span>', (int) $this->_pagination_args['total_items'] ) : '';
			$links[ $key ] = sprintf(
				'<a href="%s"%s>%s%s</a>',
				esc_url( $url ),
				$key === $this->view ? ' class="current" aria-current="page"' : '',
				esc_html( $label ),
				$count // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above from an integer.
			);
		}
		return $links;
	}

	/**
	 * The columns.
	 *
	 * @return array<string,string>
	 */
	public function get_columns(): array {
		return array(
			'order'      => __( 'Order', 'performant-dropshipping-guard' ),
			'date'       => __( 'Date', 'performant-dropshipping-guard' ),
			'wc_status'  => __( 'Order status', 'performant-dropshipping-guard' ),
			'total'      => __( 'Total', 'performant-dropshipping-guard' ),
			'revenue'    => __( 'Revenue', 'performant-dropshipping-guard' ),
			'cost'       => __( 'Cost', 'performant-dropshipping-guard' ),
			'margin'     => __( 'Margin', 'performant-dropshipping-guard' ),
			'margin_pct' => __( 'Margin %', 'performant-dropshipping-guard' ),
			'status'     => __( 'Status', 'performant-dropshipping-guard' ),
			'reviewed'   => __( 'Reviewed', 'performant-dropshipping-guard' ),
		);
	}

	/**
	 * Run the one query.
	 */
	public function prepare_items(): void {
		$per_page = (int) get_user_option( self::PER_PAGE_OPTION );
		$per_page = $per_page > 0 ? $per_page : 20;

		$result = self::query(
			array(
				'type'       => 'shop_order',
				'paginate'   => true,
				'limit'      => $per_page,
				'paged'      => max( 1, $this->get_pagenum() ),
				'orderby'    => 'date',
				'order'      => 'DESC',
				'meta_query' => $this->meta_query(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded by the page size.
			)
		);

		$orders = is_object( $result ) && isset( $result->orders ) ? (array) $result->orders : array();

		$this->items = array_values( array_filter( $orders, static fn( $o ) => $o instanceof WC_Order ) );

		$total = is_object( $result ) && isset( $result->total ) ? (int) $result->total : 0;
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
			)
		);
	}

	/**
	 * Text for an empty view.
	 */
	public function no_items(): void {
		esc_html_e( 'Nothing here.', 'performant-dropshipping-guard' );
	}

	/**
	 * One row.
	 *
	 * @param object $item An order.
	 */
	public function single_row( $item ): void {
		if ( ! $item instanceof WC_Order ) {
			return;
		}
		$cells = $this->cells( $item );
		echo '<tr>';
		$columns = $this->get_columns();
		foreach ( array_keys( $columns ) as $column ) {
			echo '<td class="column-' . esc_attr( $column ) . '" data-colname="' . esc_attr( (string) $columns[ $column ] ) . '">' . $cells[ $column ] . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every cell is escaped in cells().
		}
		echo '</tr>';
	}

	/**
	 * The cells of a row; HTML already escaped.
	 *
	 * @param WC_Order $order Item.
	 * @return array<string,string>
	 */
	private function cells( WC_Order $order ): array {
		$price = static function ( string $key ) use ( $order ): string {
			$value = (string) $order->get_meta( $key, true );
			return '' === $value ? '' : wp_kses_post( wc_price( (float) $value, array( 'currency' => $order->get_currency() ) ) );
		};
		$pct   = (string) $order->get_meta( '_perfguard_margin_pct', true );
		$rev   = (int) $order->get_meta( '_perfguard_reviewed', true );
		$date  = $order->get_date_created();
		return array(
			'order'      => '<strong><a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a></strong>',
			'date'       => esc_html( $date ? (string) wc_format_datetime( $date ) : '' ),
			'wc_status'  => esc_html( wc_get_order_status_name( $order->get_status() ) ),
			'total'      => wp_kses_post( $order->get_formatted_order_total() ),
			'revenue'    => $price( '_perfguard_revenue' ),
			'cost'       => $price( '_perfguard_cost' ),
			'margin'     => $price( '_perfguard_margin' ),
			'margin_pct' => '' === $pct ? '' : esc_html( $pct ) . '%',
			'status'     => esc_html( OrderRules::label( (string) $order->get_meta( '_perfguard_status', true ) ) ),
			'reviewed'   => $rev > 0 ? esc_html( (string) wp_date( get_option( 'date_format' ), $rev ) ) : '',
		);
	}
}
