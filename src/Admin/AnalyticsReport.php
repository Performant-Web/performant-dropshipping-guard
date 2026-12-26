<?php
/**
 * The data of the margin report in WooCommerce's Analytics (SPEC F11).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Admin;

use DateTimeImmutable;
use Performant\DropshippingGuard\Cogs;
use Performant\DropshippingGuard\Money;
use Performant\DropshippingGuard\Rest;
use WC_Order;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Sums the stored order results by order date. Reads only; nothing is stored for the report.
 */
final class AnalyticsReport {

	public const MAX_DAYS = 92;

	public const MAX_ORDERS = 5000;

	public const REPORT = 'perfguard-margin';

	private const SCREEN = 'woocommerce_page_wc-admin';

	/**
	 * Hook the report's menu item and script (admin only).
	 */
	public static function register(): void {
		if ( ! is_admin() ) {
			return;
		}
		add_filter( 'woocommerce_analytics_report_menu_items', array( self::class, 'menu_items' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Whether the report is offered: WooCommerce's Analytics is on and the user has the capability.
	 */
	private static function available(): bool {
		return 'yes' === get_option( 'woocommerce_analytics_enabled', 'yes' ) && current_user_can( Rest::capability() );
	}

	/**
	 * Add the Margin item to the Analytics menu.
	 *
	 * @param mixed $items Report items.
	 * @return mixed
	 */
	public static function menu_items( $items ) {
		if ( ! is_array( $items ) || ! self::available() ) {
			return $items;
		}
		$items[] = array(
			'id'     => 'perfguard-analytics-margin',
			'title'  => __( 'Margin', 'performant-dropshipping-guard' ),
			'parent' => 'woocommerce-analytics',
			'path'   => '/analytics/' . self::REPORT,
		);
		return $items;
	}

	/**
	 * Load the report's script on WooCommerce's Analytics screen only.
	 *
	 * @param string $hook_suffix The current admin screen's hook suffix.
	 */
	public static function enqueue( string $hook_suffix ): void {
		if ( self::SCREEN !== $hook_suffix || ! self::available() ) {
			return;
		}
		$deps = array( 'wp-hooks', 'wp-element', 'wp-i18n', 'wp-api-fetch', 'wc-components', 'wc-date' );
		wp_enqueue_script( 'perfguard-analytics', plugins_url( 'assets/analytics.js', PERFGUARD_FILE ), $deps, PERFGUARD_VERSION, true );
		wp_set_script_translations( 'perfguard-analytics', 'performant-dropshipping-guard' );
		wp_add_inline_script(
			'perfguard-analytics',
			'window.perfguardAnalytics = ' . wp_json_encode(
				array(
					'report' => self::REPORT,
					'path'   => '/' . Rest::NAMESPACE . '/report',
				)
			) . ';',
			'before'
		);
	}

	/**
	 * GET /report.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function respond( WP_REST_Request $request ) {
		$after  = self::parse_day( $request['after'] );
		$before = self::parse_day( $request['before'] );
		if ( is_wp_error( $after ) ) {
			return $after;
		}
		if ( is_wp_error( $before ) ) {
			return $before;
		}
		$data = self::data( $after, $before );
		return is_wp_error( $data ) ? $data : new WP_REST_Response( $data );
	}

	/**
	 * Read a date or date-time of the request as a day in the site's timezone.
	 *
	 * @param mixed $value Request value.
	 * @return DateTimeImmutable|WP_Error The start of that day.
	 */
	public static function parse_day( $value ) {
		$bad = new WP_Error( 'perfguard_invalid', __( 'Enter dates like 2026-12-01.', 'performant-dropshipping-guard' ), array( 'status' => 400 ) );
		if ( ! is_string( $value ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})(?:T\d{2}:\d{2}(?::\d{2})?)?$/', $value, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return $bad;
		}
		return new DateTimeImmutable( "$m[1]-$m[2]-$m[3] 00:00:00", wp_timezone() );
	}

	/**
	 * The report for whole days, from the day of $after to the day of $before.
	 *
	 * @param DateTimeImmutable $after  A moment of the first day.
	 * @param DateTimeImmutable $before A moment of the last day.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function data( DateTimeImmutable $after, DateTimeImmutable $before ) {
		$first = $after->setTimezone( wp_timezone() )->setTime( 0, 0, 0 );
		$last  = $before->setTimezone( wp_timezone() )->setTime( 0, 0, 0 );
		if ( $last < $first ) {
			return new WP_Error( 'perfguard_invalid', __( 'The end date is before the start date.', 'performant-dropshipping-guard' ), array( 'status' => 400 ) );
		}
		$days = (int) $first->diff( $last )->days + 1;
		if ( $days > self::MAX_DAYS ) {
			return self::too_large();
		}
		$end    = $last->modify( '+1 day' )->modify( '-1 second' );
		$orders = self::orders( $first->getTimestamp(), $end->getTimestamp() );
		if ( count( $orders ) > self::MAX_ORDERS ) {
			return self::too_large();
		}
		$rows  = self::day_rows( $first, $days );
		$total = self::tally( $rows, $orders );
		return array(
			'currency' => (string) get_option( 'woocommerce_currency' ),
			'totals'   => self::figures( $total ),
			'days'     => self::day_list( $rows ),
			'empty'    => 0 === $total['checked'] && 0 === $total['not_checked_for_margin'],
			'notice'   => Cogs::enabled() ? null : __( 'Checks are paused while Cost of Goods Sold is off.', 'performant-dropshipping-guard' ),
		);
	}

	/**
	 * A zeroed row per day, keyed by its Y-m-d date.
	 *
	 * @param DateTimeImmutable $first The first day.
	 * @param int               $days  How many days.
	 * @return array<string,array<string,int|float>>
	 */
	private static function day_rows( DateTimeImmutable $first, int $days ): array {
		$rows = array();
		for ( $i = 0; $i < $days; $i++ ) {
			$rows[ $first->modify( "+$i day" )->format( 'Y-m-d' ) ] = self::zero();
		}
		return $rows;
	}

	/**
	 * Add each order to its day's row, skipping days outside the range; returns the range's total.
	 *
	 * @param array<string,array<string,int|float>> $rows   Day rows, filled in place.
	 * @param array<int,mixed>                      $orders Orders from orders().
	 * @return array<string,int|float>
	 */
	private static function tally( array &$rows, array $orders ): array {
		$total = self::zero();
		foreach ( $orders as $order ) {
			if ( ! $order instanceof WC_Order ) {
				continue;
			}
			$created = $order->get_date_created();
			$day     = $created ? $created->setTimezone( wp_timezone() )->format( 'Y-m-d' ) : '';
			if ( ! isset( $rows[ $day ] ) ) {
				continue;
			}
			self::add( $rows[ $day ], $order );
			self::add( $total, $order );
		}
		return $total;
	}

	/**
	 * Each day's date and figures, in date order.
	 *
	 * @param array<string,array<string,int|float>> $rows Day rows.
	 * @return array<int,array<string,mixed>>
	 */
	private static function day_list( array $rows ): array {
		$list = array();
		foreach ( $rows as $day => $row ) {
			$list[] = array( 'date' => $day ) + self::figures( $row );
		}
		return $list;
	}

	/**
	 * The 400 for a range that is too long or holds too many orders.
	 */
	private static function too_large(): WP_Error {
		return new WP_Error( 'perfguard_range_too_large', __( 'Choose a shorter range (92 days or 5,000 orders at most).', 'performant-dropshipping-guard' ), array( 'status' => 400 ) );
	}

	/**
	 * One day's (or the range's) running sums.
	 *
	 * @return array<string,int|float>
	 */
	private static function zero(): array {
		return array(
			'checked'                => 0,
			'flagged'                => 0,
			'not_checked_for_margin' => 0,
			'revenue'                => 0.0,
			'cost'                   => 0.0,
			'margin'                 => 0.0,
		);
	}

	/**
	 * Add an order's stored result to sums.
	 *
	 * @param array<string,int|float> $sums  Sums.
	 * @param WC_Order                $order Order.
	 */
	private static function add( array &$sums, WC_Order $order ): void {
		$status = (string) $order->get_meta( '_perfguard_status', true, 'edit' );
		if ( 'no_cost' === $status || 'other_currency' === $status ) {
			++$sums['not_checked_for_margin'];
			return;
		}
		if ( ! in_array( $status, array( 'below_cost', 'under_min', 'ok' ), true ) ) {
			return;
		}
		++$sums['checked'];
		if ( 'ok' !== $status ) {
			++$sums['flagged'];
		}
		foreach ( array( 'revenue', 'cost', 'margin' ) as $key ) {
			$sums[ $key ] += (float) $order->get_meta( '_perfguard_' . $key, true, 'edit' );
		}
	}

	/**
	 * The response form of sums: amounts as strings, margin % from the sums.
	 *
	 * @param array<string,int|float> $s Sums.
	 * @return array<string,mixed>
	 */
	private static function figures( array $s ): array {
		$d       = wc_get_price_decimals();
		$revenue = Money::round( (float) $s['revenue'], $d );
		$margin  = Money::round( (float) $s['margin'], $d );
		$pct     = Money::margin_pct( $revenue, $margin );
		return array(
			'checked'                => (int) $s['checked'],
			'flagged'                => (int) $s['flagged'],
			'not_checked_for_margin' => (int) $s['not_checked_for_margin'],
			'revenue'                => Money::format( $revenue, $d ),
			'cost'                   => Money::format( Money::round( (float) $s['cost'], $d ), $d ),
			'margin'                 => Money::format( $margin, $d ),
			'margin_pct'             => null === $pct ? null : Money::format( $pct, 2 ),
		);
	}

	/**
	 * Orders with a stored result created in the range, one more than the limit so a larger set is seen.
	 *
	 * The posts storage refuses a meta_query (a doing-it-wrong notice), so ours is allowed for this one call, as in CliQueries (SPEC §15 question 3).
	 *
	 * @param int $from First second.
	 * @param int $to   Last second.
	 * @return array<int,mixed>
	 */
	private static function orders( int $from, int $to ): array {
		$allow = static fn( $args ) => array_diff( (array) $args, array( 'meta_query' ) );
		$pass  = static function ( $wp_args, $vars ) {
			if ( ! empty( $vars['meta_query'] ) ) {
				$wp_args['meta_query'] = $vars['meta_query']; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			}
			return $wp_args;
		};
		add_filter( 'woocommerce_order_data_store_cpt_query_unsupported_args', $allow );
		add_filter( 'woocommerce_order_data_store_cpt_get_orders_query', $pass, 10, 2 );
		try {
			return (array) wc_get_orders(
				array(
					'type'         => 'shop_order',
					'status'       => array_keys( wc_get_order_statuses() ), // @phpstan-ignore function.notFound
					'limit'        => self::MAX_ORDERS + 1,
					'orderby'      => 'date ID', // Same-second orders come back in ID order on both storages.
					'order'        => 'ASC',
					'date_created' => $from . '...' . $to,
					'meta_query'   => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded by the limit above.
						array(
							'key'     => '_perfguard_status',
							'compare' => 'EXISTS',
						),
					),
				)
			);
		} finally {
			remove_filter( 'woocommerce_order_data_store_cpt_query_unsupported_args', $allow );
			remove_filter( 'woocommerce_order_data_store_cpt_get_orders_query', $pass, 10 );
		}
	}
}
