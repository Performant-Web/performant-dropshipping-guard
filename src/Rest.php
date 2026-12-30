<?php
/**
 * The REST routes for the screen's actions (SPEC §9, performant-guard/v1).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard;

use Performant\DropshippingGuard\Admin\AnalyticsReport;
use Performant\DropshippingGuard\Core\Jobs;
use Performant\DropshippingGuard\Jobs\CheckJob;
use Performant\DropshippingGuard\Rules\OrderRules;
use Performant\DropshippingGuard\Rules\ProductRules;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Check, cancel, check one product, status and settings. Cookie auth with the wp_rest nonce
 * already answers 401 for a request without a valid nonce.
 */
final class Rest {

	public const NAMESPACE = 'performant-guard/v1';

	/**
	 * Hook the routes.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
	}

	/**
	 * The capability every route and the screen need.
	 */
	public static function capability(): string {
		return (string) apply_filters( 'perfguard_capability', 'manage_woocommerce' );
	}

	/**
	 * Permission callback: WordPress's own rest_forbidden, 401 logged out and 403 logged in.
	 *
	 * @return true|WP_Error
	 */
	public static function permission() {
		if ( current_user_can( self::capability() ) ) {
			return true;
		}
		return new WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to do that.', 'performant-dropshipping-guard' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * Register the routes.
	 */
	public static function register_routes(): void {
		$route = static function ( string $path, string $method, string $cb, array $args = array() ): void {
			// phpcs:ignore Generic.Commenting.DocComment.MissingShort
			/** @var non-falsy-string $path */
			register_rest_route(
				self::NAMESPACE,
				$path,
				array(
					'methods'             => $method,
					'callback'            => array( self::class, $cb ),
					'permission_callback' => array( self::class, 'permission' ),
					'args'                => $args,
				)
			);
		};
		$route( '/check', WP_REST_Server::CREATABLE, 'start_check' );
		$route( '/check/cancel', WP_REST_Server::CREATABLE, 'cancel_check' );
		$route(
			'/products/(?P<id>\d+)/check',
			WP_REST_Server::CREATABLE,
			'check_product',
			array(
				'id' => array(
					'validate_callback' => static fn( $v ) => is_numeric( $v ) && (int) $v > 0,
				),
			)
		);
		$order_id = array(
			'id' => array(
				'validate_callback' => static fn( $v ) => is_numeric( $v ) && (int) $v > 0,
			),
		);
		$route( '/orders/(?P<id>\d+)/check', WP_REST_Server::CREATABLE, 'check_order', $order_id );
		$route(
			'/orders/(?P<id>\d+)/review',
			WP_REST_Server::CREATABLE,
			'review_order',
			$order_id + array(
				'reviewed' => array(
					'type'     => 'boolean',
					'required' => true,
				),
			)
		);
		$route(
			'/orders/(?P<id>\d+)/extra',
			WP_REST_Server::CREATABLE,
			'save_order_extra',
			$order_id + array(
				'extra_order' => array(
					'type' => array( 'string', 'number' ),
				),
			)
		);
		$route( '/status', WP_REST_Server::READABLE, 'status' );
		register_rest_route(
			self::NAMESPACE,
			'/report',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( AnalyticsReport::class, 'respond' ),
				'permission_callback' => array( self::class, 'permission' ),
				'args'                => array(
					'after'  => array( 'required' => true ),
					'before' => array( 'required' => true ),
				),
			)
		);
		$route(
			'/settings',
			WP_REST_Server::CREATABLE,
			'save_settings',
			array(
				'min_margin' => array(
					'type' => array( 'string', 'number' ),
				),
				'daily'      => array( 'type' => 'boolean' ),
				'keep_data'  => array( 'type' => 'boolean' ),
			)
		);
	}

	/**
	 * POST /check.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	public static function start_check() {
		$result = CheckJob::request_full();
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return new WP_REST_Response(
			array(
				'started'  => true,
				'progress' => CheckJob::progress(),
			)
		);
	}

	/**
	 * POST /check/cancel.
	 */
	public static function cancel_check(): WP_REST_Response {
		$was_running = Jobs::running( CheckJob::JOB );
		CheckJob::cancel();
		return new WP_REST_Response( array( 'cancelled' => $was_running ) );
	}

	/**
	 * POST /products/<id>/check.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function check_product( WP_REST_Request $request ) {
		$product = wc_get_product( absint( $request['id'] ) );
		if ( ! $product || ( ! $product->is_type( 'simple' ) && ! $product->is_type( 'variation' ) ) ) {
			return new WP_Error( 'perfguard_not_found', __( 'No checked product with this ID.', 'performant-dropshipping-guard' ), array( 'status' => 404 ) );
		}
		if ( ! Cogs::enabled() ) {
			return self::cogs_off();
		}
		$result = ProductChecker::check( $product );
		if ( null === $result ) {
			return new WP_Error( 'perfguard_not_found', __( 'No checked product with this ID.', 'performant-dropshipping-guard' ), array( 'status' => 404 ) );
		}
		Status::reset();
		$d    = wc_get_price_decimals();
		$amt  = static fn( $v, int $dec ) => null === $v ? null : Money::format( (float) $v, $dec );
		$fix  = ProductRules::fix( $result, Settings::min_margin() );
		$body = array(
			'id'         => $result['id'],
			'status'     => $result['status'],
			'label'      => ProductRules::label( $result['status'] ),
			'fix'        => $fix,
			'price_ex'   => $amt( $result['price_ex'], $d ),
			'cost'       => 'not_for_sale' === $result['status'] ? null : $amt( $result['cost'], $d ),
			'margin_pct' => $amt( $result['margin_pct'], 2 ),
			'suggested'  => $amt( $result['suggested'], $d ),
		);
		return new WP_REST_Response( $body );
	}

	/**
	 * POST /orders/<id>/check.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function check_order( WP_REST_Request $request ) {
		$order = self::load_order( $request );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		if ( ! Cogs::enabled() ) {
			return self::cogs_off();
		}
		// The PHPStan stub of WC_Order lacks has_status().
		if ( ! $order->has_status( Listeners::check_statuses() ) ) { // @phpstan-ignore method.notFound
			return new WP_Error( 'perfguard_not_checkable', __( 'Orders are checked when they become Processing, On hold or Completed.', 'performant-dropshipping-guard' ), array( 'status' => 409 ) );
		}
		OrderChecker::check( $order );
		return new WP_REST_Response( self::order_result( $order ) );
	}

	/**
	 * POST /orders/<id>/extra: store the extra cost typed on one order. No check runs.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function save_order_extra( WP_REST_Request $request ) {
		$order = self::load_order( $request );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		// The PHPStan stub of WC_Order lacks has_status().
		if ( ! $order->has_status( Listeners::check_statuses() ) ) { // @phpstan-ignore method.notFound
			return new WP_Error( 'perfguard_not_checkable', __( 'Orders are checked when they become Processing, On hold or Completed.', 'performant-dropshipping-guard' ), array( 'status' => 409 ) );
		}
		$amount = SettingsRules::validate_extra_order( $request->get_param( 'extra_order' ) );
		if ( is_wp_error( $amount ) ) {
			return $amount;
		}
		$stored = (string) $order->get_meta( '_perfguard_extra_order', true, 'edit' );
		$new    = (float) $amount > 0 ? Money::format( (float) $amount, wc_get_price_decimals() ) : '';
		if ( $new !== $stored ) {
			if ( '' === $new ) {
				$order->delete_meta_data( '_perfguard_extra_order' );
			} else {
				$order->update_meta_data( '_perfguard_extra_order', $new );
			}
			$order->save_meta_data();
		}
		return new WP_REST_Response( array( 'extra_order' => $new ) );
	}

	/**
	 * POST /orders/<id>/review.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function review_order( WP_REST_Request $request ) {
		$order = self::load_order( $request );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$reviewed = filter_var( $request['reviewed'], FILTER_VALIDATE_BOOLEAN );
		$has      = '' !== (string) $order->get_meta( '_perfguard_reviewed', true, 'edit' );
		if ( $reviewed && ! OrderRules::is_flagged( self::stored_status( $order ) ) ) {
			return new WP_Error( 'perfguard_not_flagged', __( 'Only an order sold below cost or under your minimum can be marked as reviewed.', 'performant-dropshipping-guard' ), array( 'status' => 409 ) );
		}
		$changed = false;
		if ( $reviewed && ! $has ) {
			// The first time is kept; nothing else is stored (no user, SPEC §6.6).
			$order->update_meta_data( '_perfguard_reviewed', (string) time() );
			$changed = true;
		} elseif ( ! $reviewed && $has ) {
			$order->delete_meta_data( '_perfguard_reviewed' );
			$changed = true;
		}
		if ( $changed ) {
			$order->save_meta_data();
		}
		return new WP_REST_Response( self::order_result( $order ) + array( 'changed' => $changed ) );
	}

	/**
	 * What the order routes answer: the order's stored result.
	 *
	 * @param \WC_Order $order Order.
	 * @return array<string, mixed>
	 */
	public static function order_result( \WC_Order $order ): array {
		$get    = static function ( string $key ) use ( $order ) {
			$v = $order->get_meta( $key, true, 'edit' );
			return '' === $v ? null : (string) $v;
		};
		$status = self::stored_status( $order );
		$pct    = $get( '_perfguard_margin_pct' );
		$int    = static fn( ?string $v ) => null === $v ? null : (int) $v;
		// One evaluation, only for a below_cost order: the fix text depends on the lines now.
		$extra_only = 'below_cost' === $status && self::is_extra_only( $status, OrderChecker::evaluate( $order )['lines'] );
		return array(
			'id'         => $order->get_id(),
			'status'     => $status,
			'label'      => null === $status ? null : OrderRules::label( $status ),
			'fix'        => null === $status ? '' : OrderRules::fix(
				array(
					'status'     => $status,
					'margin_pct' => $pct,
					'extra_only' => $extra_only,
				),
				Settings::min_margin(),
				$order->get_currency(),
				(string) get_option( 'woocommerce_currency' )
			),
			'revenue'    => $get( '_perfguard_revenue' ),
			'cost'       => $get( '_perfguard_cost' ),
			'margin'     => $get( '_perfguard_margin' ),
			'margin_pct' => $pct,
			'checked'    => $int( $get( '_perfguard_checked' ) ),
			'reviewed'   => $int( $get( '_perfguard_reviewed' ) ),
		);
	}

	/**
	 * Whether a stored below_cost order is below cost only through extra costs: no line is below now.
	 *
	 * @param string $status Stored status.
	 * @param array  $lines  evaluate() lines.
	 * @phpstan-param array<int, array<string, mixed>> $lines
	 */
	public static function is_extra_only( string $status, array $lines ): bool {
		return 'below_cost' === $status && array() === array_filter( array_column( $lines, 'below' ) );
	}

	/**
	 * The order of the request, or the 404 (nothing else is read before this, SPEC §13).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return \WC_Order|WP_Error
	 */
	private static function load_order( WP_REST_Request $request ) {
		$order = wc_get_order( absint( $request['id'] ) );
		if ( ! $order instanceof \WC_Order || 'shop_order' !== $order->get_type() ) {
			return new WP_Error( 'perfguard_not_found', __( 'No order with this ID.', 'performant-dropshipping-guard' ), array( 'status' => 404 ) );
		}
		return $order;
	}

	/**
	 * The stored status slug, or null when the order is unchecked.
	 *
	 * @param \WC_Order $order Order.
	 */
	private static function stored_status( \WC_Order $order ): ?string {
		$v = (string) $order->get_meta( '_perfguard_status', true, 'edit' );
		return '' === $v ? null : $v;
	}

	/**
	 * GET /status.
	 */
	public static function status(): WP_REST_Response {
		Status::reset();
		return new WP_REST_Response( Status::snapshot() );
	}

	/**
	 * POST /settings.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function save_settings( WP_REST_Request $request ) {
		$input = array_intersect_key( (array) $request->get_json_params() + (array) $request->get_body_params() + (array) $request->get_query_params(), array_flip( array( 'min_margin', 'daily', 'keep_data', 'ship_in', 'fees_in', 'columns', 'extra_rules', 'rates' ) ) );
		$saved = Settings::save( $input );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		$started = false;
		if ( in_array( 'min_margin', $saved, true ) ) {
			$started = ! is_wp_error( CheckJob::request_full() );
		}
		return new WP_REST_Response(
			array(
				'settings'      => Settings::all(),
				'keep_data'     => Settings::keep_data(),
				'changed'       => $saved,
				'check_started' => $started,
			)
		);
	}

	/**
	 * The Cost of Goods Sold off error.
	 */
	private static function cogs_off(): WP_Error {
		return new WP_Error( 'perfguard_cogs_off', __( 'Turn on Cost of Goods Sold in WooCommerce to check your products.', 'performant-dropshipping-guard' ), array( 'status' => 409 ) );
	}
}
