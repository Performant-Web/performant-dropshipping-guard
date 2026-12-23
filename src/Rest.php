<?php
/**
 * The REST routes for the screen's actions (SPEC §9, performant-guard/v1).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard;

use Performant\DropshippingGuard\Core\Jobs;
use Performant\DropshippingGuard\Jobs\CheckJob;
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
		$route( '/status', WP_REST_Server::READABLE, 'status' );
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
		$input = array_intersect_key( (array) $request->get_json_params() + (array) $request->get_body_params() + (array) $request->get_query_params(), array_flip( array( 'min_margin', 'daily', 'keep_data' ) ) );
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
				'settings'      => Settings::get(),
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
