<?php
/**
 * WP-CLI: wp performant-guard (SPEC §8 F6).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard;

use Performant\DropshippingGuard\Core\Events;
use Performant\DropshippingGuard\Core\Jobs;
use Performant\DropshippingGuard\Jobs\CheckJob;
use Performant\DropshippingGuard\Rules\ProductRules;

/**
 * Four commands, each a thin wrapper over a run_*() method that returns the code, the messages and the rows.
 * The shell user counts as the owner, so there is no capability check. Nothing about a customer is read.
 */
final class Cli {

	private const PRODUCT_STATUSES = array( 'no_cost', 'below_cost', 'sale_below_cost', 'under_min', 'ok' );
	private const ORDER_STATUSES   = array( 'other_currency', 'no_cost', 'below_cost', 'under_min', 'ok' );
	private const FORMATS          = array( 'table', 'json', 'csv' );
	private const PAGE             = 500;

	/**
	 * Register the commands, in WP-CLI only. --status and --format are checked by our code (exit 2), so they are not declared.
	 */
	public static function register(): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			return;
		}
		$commands = array(
			'check'       => array( 'Check every product, or one with --product=<id>.', '[--product=<id>]' ),
			'products'    => array( 'List products by stored status.', '[--status=<slug>] [--format=<format>]' ),
			'check-order' => array( 'Check one order now.', '<id>' ),
			'orders'      => array( 'List orders by stored status.', '[--status=<slug>] [--unreviewed] [--format=<format>]' ),
		);
		foreach ( $commands as $name => $def ) {
			\WP_CLI::add_command(
				'performant-guard ' . $name,
				array( self::class, 'cmd_' . str_replace( '-', '_', $name ) ),
				array(
					'shortdesc' => $def[0],
					'synopsis'  => $def[1],
				)
			);
		}
	}

	/**
	 * Command: check.
	 *
	 * @param array<int,string>   $args  Positional.
	 * @param array<string,mixed> $assoc Associative.
	 */
	public static function cmd_check( array $args, array $assoc ): void {
		$id = isset( $assoc['product'] ) ? (int) $assoc['product'] : null;
		self::finish( self::run_check( $id ), 'table' );
	}

	/**
	 * Command: products.
	 *
	 * @param array<int,string>   $args  Positional.
	 * @param array<string,mixed> $assoc Associative.
	 */
	public static function cmd_products( array $args, array $assoc ): void {
		self::finish( self::run_products( $assoc ), (string) ( $assoc['format'] ?? 'table' ) );
	}

	/**
	 * Command: check-order.
	 *
	 * @param array<int,string> $args Positional.
	 */
	public static function cmd_check_order( array $args ): void {
		self::finish( self::run_check_order( (string) ( $args[0] ?? '' ) ), 'table' );
	}

	/**
	 * Command: orders.
	 *
	 * @param array<int,string>   $args  Positional.
	 * @param array<string,mixed> $assoc Associative.
	 */
	public static function cmd_orders( array $args, array $assoc ): void {
		self::finish( self::run_orders( $assoc ), (string) ( $assoc['format'] ?? 'table' ) );
	}

	/**
	 * Print a result and exit with its code.
	 *
	 * @param array<string,mixed> $r      Result.
	 * @param string              $format Output format.
	 */
	private static function finish( array $r, string $format ): void {
		$last = count( $r['messages'] ) - 1;
		foreach ( $r['messages'] as $i => $m ) {
			if ( $r['code'] > 0 && $i === $last ) {
				\WP_CLI::error( $m, false );
			} else {
				\WP_CLI::log( $m );
			}
		}
		if ( null !== $r['items'] ) {
			\WP_CLI\Utils\format_items( $format, $r['items'], $r['fields'] ); // @phpstan-ignore function.notFound
		}
		\WP_CLI::halt( $r['code'] );
	}

	/**
	 * Check every product, or one.
	 *
	 * @param ?int $product_id Product ID, or null for all.
	 * @return array<string,mixed>
	 */
	public static function run_check( ?int $product_id ): array {
		Lifecycle::maybe_setup();
		if ( null !== $product_id ) {
			return self::check_one( $product_id );
		}
		if ( ! Cogs::enabled() ) {
			return self::result( 1, array( self::cogs_off_text() ) );
		}
		$messages = array();
		if ( Jobs::running( CheckJob::JOB ) ) {
			CheckJob::cancel();
			$messages[] = 'A background check was running. It was cancelled, and this check runs here.';
			if ( Jobs::running( CheckJob::JOB ) ) { // @phpstan-ignore if.alwaysTrue
				$messages[] = 'A background batch is still running. Run the command again in a minute.';
				return self::result( 1, $messages );
			}
		}
		CheckJob::request_full();
		$guard = 0;
		while ( self::full_running() && ++$guard < 100000 ) {
			Jobs::run_next( CheckJob::JOB );
			$p = CheckJob::progress();
			if ( $p ) {
				$messages[] = sprintf( 'Checked %d of %d.', $p['done'], $p['total'] );
			}
		}
		$state = get_option( CheckJob::STATE, array() );
		$state = is_array( $state ) ? $state : array();
		if ( ! empty( $state['error'] ) ) {
			$messages[] = sprintf( 'The full check stopped on an error: %s. See the log in Copy diagnostics.', (string) $state['error'] );
			return self::result( 1, $messages );
		}
		Status::reset();
		$rows = array();
		foreach ( Status::product_counts() as $slug => $count ) {
			$rows[] = array(
				'status' => $slug,
				'count'  => (string) $count,
			);
		}
		$messages[] = sprintf( 'Checked %d, skipped %d.', (int) ( $state['checked'] ?? 0 ), (int) ( $state['skipped'] ?? 0 ) );
		return self::result( 0, $messages, $rows, array( 'status', 'count' ) );
	}

	/**
	 * List products by stored status.
	 *
	 * @param array<string,mixed> $assoc Associative args (status, format).
	 * @return array<string,mixed>
	 */
	public static function run_products( array $assoc ): array {
		Lifecycle::maybe_setup();
		$bad = self::bad_format( $assoc );
		if ( $bad ) {
			return self::result( 2, array( $bad ) );
		}
		$statuses = array( 'below_cost', 'sale_below_cost', 'under_min' );
		if ( isset( $assoc['status'] ) ) {
			$statuses = array( (string) $assoc['status'] );
			if ( ! in_array( $statuses[0], self::PRODUCT_STATUSES, true ) ) {
				return self::result( 2, array( self::unknown( $statuses[0], self::PRODUCT_STATUSES ) ) );
			}
		}
		$messages = Cogs::enabled() ? array() : array( 'Checks are paused while Cost of Goods Sold is off.' );
		$fields   = array( 'id', 'parent_id', 'name', 'status', 'price', 'price_ex', 'cost', 'margin_pct' );
		$rows     = array();
		foreach ( self::product_ids( $statuses ) as $id ) {
			$p      = wc_get_product( $id );
			$rows[] = array(
				'id'         => (string) $id,
				'parent_id'  => $p ? (string) $p->get_parent_id() : '0',
				'name'       => $p ? (string) $p->get_name() : '',
				'status'     => (string) get_post_meta( $id, '_perfguard_status', true ),
				'price'      => $p ? (string) $p->get_price( 'edit' ) : '',
				'price_ex'   => (string) get_post_meta( $id, '_perfguard_price_ex', true ),
				'cost'       => (string) get_post_meta( $id, '_perfguard_cost', true ),
				'margin_pct' => (string) get_post_meta( $id, '_perfguard_margin_pct', true ),
			);
		}
		return self::result( 0, $messages, $rows, $fields );
	}

	/**
	 * Check one order.
	 *
	 * @param string $id Order ID as typed.
	 * @return array<string,mixed>
	 */
	public static function run_check_order( string $id ): array {
		Lifecycle::maybe_setup();
		$order = ctype_digit( $id ) ? wc_get_order( (int) $id ) : false;
		if ( ! $order instanceof \WC_Order || 'shop_order' !== $order->get_type() ) {
			return self::result( 2, array( sprintf( 'No order with ID %s.', $id ) ) );
		}
		if ( ! Cogs::enabled() ) {
			return self::result( 1, array( self::cogs_off_text() ) );
		}
		if ( ! $order->has_status( Listeners::check_statuses() ) ) { // @phpstan-ignore method.notFound
			return self::result( 2, array( sprintf( 'Order %s is %s. Orders are checked when they become Processing, On hold or Completed.', $id, $order->get_status() ) ) ); // @phpstan-ignore method.notFound
		}
		try {
			OrderChecker::check( $order );
		} catch ( \Throwable $e ) {
			Events::failure(
				'order_check_error',
				array(
					'id'    => (int) $id,
					'class' => strtolower( ( new \ReflectionClass( $e ) )->getShortName() ),
				)
			);
			return self::result( 1, array( 'The check failed. See the log in Copy diagnostics.' ) );
		}
		return self::result( 0, array(), array( self::order_row( wc_get_order( (int) $id ) ) ), self::ORDER_FIELDS );
	}

	private const ORDER_FIELDS = array( 'id', 'number', 'date', 'order_status', 'status', 'revenue', 'cost', 'margin', 'margin_pct', 'reviewed' );

	/**
	 * List orders by stored status.
	 *
	 * @param array<string,mixed> $assoc Associative args (status, format, unreviewed).
	 * @return array<string,mixed>
	 */
	public static function run_orders( array $assoc ): array {
		Lifecycle::maybe_setup();
		$bad = self::bad_format( $assoc );
		if ( $bad ) {
			return self::result( 2, array( $bad ) );
		}
		$unreviewed = ! empty( $assoc['unreviewed'] );
		if ( isset( $assoc['status'] ) ) {
			if ( ! in_array( (string) $assoc['status'], self::ORDER_STATUSES, true ) ) {
				return self::result( 2, array( self::unknown( (string) $assoc['status'], self::ORDER_STATUSES ) ) );
			}
			$status = array( (string) $assoc['status'] );
		} else {
			$status = $unreviewed ? array( 'below_cost', 'under_min' ) : null;
		}
		$messages = Cogs::enabled() ? array() : array( 'Checks are paused while Cost of Goods Sold is off.' );
		$rows     = array();
		foreach ( self::order_ids( $status, $unreviewed ) as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( $order instanceof \WC_Order ) {
				$rows[] = self::order_row( $order );
			}
		}
		return self::result( 0, $messages, $rows, self::ORDER_FIELDS );
	}

	/**
	 * Check one product.
	 *
	 * @param int $id Product ID.
	 * @return array<string,mixed>
	 */
	private static function check_one( int $id ): array {
		$product = wc_get_product( $id );
		if ( ! $product || ( ! $product->is_type( 'simple' ) && ! $product->is_type( 'variation' ) ) ) {
			return self::result( 2, array( sprintf( 'Product %d is not a simple product or a variation, so it is not checked.', $id ) ) );
		}
		if ( ! Cogs::enabled() ) {
			return self::result( 1, array( self::cogs_off_text() ) );
		}
		$r = ProductChecker::check( $product );
		if ( null === $r ) {
			return self::result( 2, array( sprintf( 'Product %d is not a simple product or a variation, so it is not checked.', $id ) ) );
		}
		Status::reset();
		$d   = wc_get_price_decimals();
		$amt = static fn( $v, int $dec ) => null === $v ? '' : Money::format( (float) $v, $dec );
		$row = array(
			'id'         => (string) $r['id'],
			'status'     => (string) $r['status'],
			'label'      => ProductRules::label( $r['status'] ),
			'price_ex'   => $amt( $r['price_ex'], $d ),
			'cost'       => 'not_for_sale' === $r['status'] ? '' : $amt( $r['cost'], $d ),
			'margin_pct' => $amt( $r['margin_pct'], 2 ),
			'suggested'  => $amt( $r['suggested'], $d ),
			'fix'        => ProductRules::fix( $r, Settings::min_margin() ),
		);
		return self::result( 0, array(), array( $row ), array_keys( $row ) );
	}

	/**
	 * Whether a full run is the one in progress.
	 */
	private static function full_running(): bool {
		$p = CheckJob::progress();
		return null !== $p && 'full' === $p['kind'];
	}

	/**
	 * Product and variation IDs with one of the statuses, in the views' order.
	 *
	 * @param string[] $statuses Status slugs.
	 * @return list<int>
	 */
	private static function product_ids( array $statuses ): array {
		$no_cost = array( 'no_cost' ) === $statuses;
		$meta    = array(
			'status' => array(
				'key'     => '_perfguard_status',
				'value'   => $statuses,
				'compare' => 'IN',
			),
		);
		if ( ! $no_cost ) {
			$meta['sort'] = array(
				'key'     => '_perfguard_sort',
				'compare' => 'EXISTS',
				'type'    => 'DECIMAL(10,2)',
			);
		}
		$ids  = array();
		$page = 1;
		do {
			$query = new \WP_Query(
				array(
					'post_type'           => array( 'product', 'product_variation' ),
					'post_status'         => 'publish',
					'posts_per_page'      => self::PAGE,
					'paged'               => $page++,
					'fields'              => 'ids',
					'no_found_rows'       => true,
					'ignore_sticky_posts' => true,
					'meta_query'          => $meta, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- paged; the key is what we store.
					'orderby'             => $no_cost ? array(
						'title' => 'ASC',
						'ID'    => 'ASC',
					) : array(
						'sort' => 'ASC',
						'ID'   => 'ASC',
					),
				)
			);
			$got   = array_map( static fn( $p ) => (int) ( $p instanceof \WP_Post ? $p->ID : $p ), array_values( (array) $query->posts ) );
			$ids   = array_merge( $ids, $got );
			$short = count( $got ) < self::PAGE;
		} while ( ! $short );
		return $ids;
	}

	/**
	 * Order IDs, newest first, 100 per page.
	 *
	 * @param ?string[] $statuses   Statuses, or null for any stored one.
	 * @param bool      $unreviewed Only orders without a review.
	 * @return list<int>
	 */
	private static function order_ids( ?array $statuses, bool $unreviewed ): array {
		$meta = array(
			array(
				'key'     => '_perfguard_status',
				'value'   => $statuses ?? '',
				'compare' => null === $statuses ? 'EXISTS' : 'IN',
			),
		);
		if ( null === $statuses ) {
			unset( $meta[0]['value'] );
		}
		if ( $unreviewed ) {
			$meta[] = array(
				'key'     => '_perfguard_reviewed',
				'compare' => 'NOT EXISTS',
			);
		}
		// The posts datastore warns about and ignores meta_query; ours is deliberate (as in Status::order_counts()).
		$allow = static fn( $args ) => array_diff( (array) $args, array( 'meta_query' ) );
		$pass  = static function ( $wp_args, $vars ) {
			if ( ! empty( $vars['meta_query'] ) ) {
				$wp_args['meta_query'] = $vars['meta_query']; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			}
			return $wp_args;
		};
		add_filter( 'woocommerce_order_data_store_cpt_query_unsupported_args', $allow );
		add_filter( 'woocommerce_order_data_store_cpt_get_orders_query', $pass, 10, 2 );
		$ids  = array();
		$page = 1;
		try {
			do {
				// phpcs:ignore Generic.Commenting.DocComment.MissingShort
				/** @var object{orders: array<int,int>, max_num_pages: int} $res */
				$res = wc_get_orders(
					array(
						'type'       => 'shop_order',
						'return'     => 'ids',
						'orderby'    => 'date',
						'order'      => 'DESC',
						'limit'      => 100,
						'paged'      => $page,
						'paginate'   => true,
						'meta_query' => $meta, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- paged.
					)
				);
				$ids = array_merge( $ids, array_map( 'intval', array_values( (array) $res->orders ) ) );
			} while ( $page++ < (int) $res->max_num_pages );
		} finally {
			remove_filter( 'woocommerce_order_data_store_cpt_query_unsupported_args', $allow );
			remove_filter( 'woocommerce_order_data_store_cpt_get_orders_query', $pass, 10 );
		}
		return $ids;
	}

	/**
	 * One order's row: stored strings only, nothing about the customer.
	 *
	 * @param \WC_Order $order Order.
	 * @return array<string,string>
	 */
	private static function order_row( \WC_Order $order ): array {
		$get     = static fn( string $k ) => (string) $order->get_meta( '_perfguard_' . $k, true, 'edit' );
		$created = $order->get_date_created(); // @phpstan-ignore method.notFound
		$fmt     = static fn( $ts ) => (string) wp_date( 'Y-m-d H:i', (int) $ts );
		$rev     = $get( 'reviewed' );
		return array(
			'id'           => (string) $order->get_id(),
			'number'       => (string) $order->get_order_number(), // @phpstan-ignore method.notFound
			'date'         => $created ? (string) $fmt( $created->getTimestamp() ) : '',
			'order_status' => (string) $order->get_status(), // @phpstan-ignore method.notFound
			'status'       => $get( 'status' ),
			'revenue'      => $get( 'revenue' ),
			'cost'         => $get( 'cost' ),
			'margin'       => $get( 'margin' ),
			'margin_pct'   => $get( 'margin_pct' ),
			'reviewed'     => '' === $rev ? '' : $fmt( (int) $rev ),
		);
	}

	/**
	 * The message for a bad --format, or ''.
	 *
	 * @param array<string,mixed> $assoc Args.
	 */
	private static function bad_format( array $assoc ): string {
		if ( isset( $assoc['format'] ) && ! in_array( $assoc['format'], self::FORMATS, true ) ) {
			return sprintf( "Unknown format '%s'. Use one of: table, json, csv.", (string) $assoc['format'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		return '';
	}

	/**
	 * The unknown --status message.
	 *
	 * @param string   $value Given value.
	 * @param string[] $valid Allowed slugs.
	 */
	private static function unknown( string $value, array $valid ): string {
		return sprintf( "Unknown status '%s'. Use one of: %s.", $value, implode( ', ', $valid ) );
	}

	/**
	 * The header's text when Cost of Goods Sold is off.
	 */
	private static function cogs_off_text(): string {
		return implode( ' ', array_column( Status::header()['parts'], 'text' ) );
	}

	/**
	 * Build a result: code, messages, items and fields.
	 *
	 * @param int                              $code     Exit code.
	 * @param string[]                         $messages Lines.
	 * @param ?array<int,array<string,string>> $items    Rows.
	 * @param string[]                         $fields   Row fields.
	 * @return array<string,mixed>
	 */
	private static function result( int $code, array $messages, ?array $items = null, array $fields = array() ): array {
		return array(
			'code'     => $code,
			'messages' => $messages,
			'items'    => $items,
			'fields'   => $fields,
		);
	}
}
