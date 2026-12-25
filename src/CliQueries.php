<?php
/**
 * The listing queries and rows behind the WP-CLI commands (SPEC §8 F6). Read only.
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard;

/**
 * Helper of Cli: which product and order IDs a listing shows, in what order, and the row for each. Paged, so the work is bounded.
 */
final class CliQueries {

	public const PRODUCT_FIELDS   = array( 'id', 'parent_id', 'name', 'status', 'price', 'price_ex', 'cost', 'margin_pct' );
	public const ORDER_FIELDS     = array( 'id', 'number', 'date', 'order_status', 'status', 'revenue', 'cost', 'margin', 'margin_pct', 'reviewed' );
	public const PRODUCT_STATUSES = array( 'no_cost', 'below_cost', 'sale_below_cost', 'under_min', 'ok' );
	public const ORDER_STATUSES   = array( 'other_currency', 'no_cost', 'below_cost', 'under_min', 'ok' );
	private const FORMATS         = array( 'table', 'json', 'csv' );
	private const PRODUCT_PAGE    = 500;
	private const ORDER_PAGE      = 100;

	/**
	 * Product and variation IDs with one of the statuses, in the views' order.
	 *
	 * @param string[] $statuses Status slugs.
	 * @return list<int>
	 */
	public static function product_ids( array $statuses ): array {
		$no_cost = array( 'no_cost' ) === $statuses;
		$ids     = array();
		$page    = 1;
		do {
			$query = new \WP_Query( self::product_args( $statuses, $no_cost, $page++ ) );
			$got   = array_map( static fn( $p ) => (int) ( $p instanceof \WP_Post ? $p->ID : $p ), array_values( (array) $query->posts ) );
			$ids   = array_merge( $ids, $got );
			$more  = count( $got ) >= self::PRODUCT_PAGE;
		} while ( $more );
		return $ids;
	}

	/**
	 * WP_Query arguments for one page of products.
	 *
	 * @param string[] $statuses Status slugs.
	 * @param bool     $no_cost  The No cost view sorts by title, the others by the stored sort key.
	 * @param int      $page     Page.
	 * @return array<string,mixed>
	 */
	private static function product_args( array $statuses, bool $no_cost, int $page ): array {
		$meta = array(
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
		return array(
			'post_type'           => array( 'product', 'product_variation' ),
			'post_status'         => 'publish',
			'posts_per_page'      => self::PRODUCT_PAGE,
			'paged'               => $page,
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
		);
	}

	/**
	 * Order IDs, newest first (created date, then ID), 100 per page.
	 *
	 * @param ?string[] $statuses   Statuses, or null for any stored one.
	 * @param bool      $unreviewed Only orders without a review.
	 * @return list<int>
	 */
	public static function order_ids( ?array $statuses, bool $unreviewed ): array {
		$meta = self::order_meta( $statuses, $unreviewed );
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
		try {
			return self::order_pages( $meta );
		} finally {
			remove_filter( 'woocommerce_order_data_store_cpt_query_unsupported_args', $allow );
			remove_filter( 'woocommerce_order_data_store_cpt_get_orders_query', $pass, 10 );
		}
	}

	/**
	 * The meta query for the order listing.
	 *
	 * @param ?string[] $statuses   Statuses, or null for any stored one.
	 * @param bool      $unreviewed Only orders without a review.
	 * @return array<int,array<string,mixed>>
	 */
	private static function order_meta( ?array $statuses, bool $unreviewed ): array {
		$meta = array(
			null === $statuses
				? array(
					'key'     => '_perfguard_status',
					'compare' => 'EXISTS',
				)
				: array(
					'key'     => '_perfguard_status',
					'value'   => $statuses,
					'compare' => 'IN',
				),
		);
		if ( $unreviewed ) {
			$meta[] = array(
				'key'     => '_perfguard_reviewed',
				'compare' => 'NOT EXISTS',
			);
		}
		return $meta;
	}

	/**
	 * Read every page of orders for a meta query.
	 *
	 * @param array<int,array<string,mixed>> $meta Meta query.
	 * @return list<int>
	 */
	private static function order_pages( array $meta ): array {
		$ids  = array();
		$page = 1;
		do {
			// phpcs:ignore Generic.Commenting.DocComment.MissingShort
			/** @var object{orders: array<int,int>, max_num_pages: int} $res */
			$res = wc_get_orders(
				array(
					'type'       => 'shop_order',
					'return'     => 'ids',
					'orderby'    => array(
						'date' => 'DESC',
						'ID'   => 'DESC',
					),
					'limit'      => self::ORDER_PAGE,
					'paged'      => $page,
					'paginate'   => true,
					'meta_query' => $meta, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- paged.
				)
			);
			$ids = array_merge( $ids, array_map( 'intval', array_values( (array) $res->orders ) ) );
		} while ( $page++ < (int) $res->max_num_pages );
		return $ids;
	}

	/**
	 * One product's row: stored strings only.
	 *
	 * @param int $id Product or variation ID.
	 * @return array<string,string>
	 */
	public static function product_row( int $id ): array {
		$p = wc_get_product( $id );
		return array(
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

	/**
	 * One order's row: stored strings only, nothing about the customer.
	 *
	 * @param \WC_Order $order Order.
	 * @return array<string,string>
	 */
	public static function order_row( \WC_Order $order ): array {
		$get     = static fn( string $k ) => (string) $order->get_meta( '_perfguard_' . $k, true, 'edit' );
		$created = $order->get_date_created();
		$fmt     = static fn( $ts ) => (string) wp_date( 'Y-m-d H:i', (int) $ts );
		$rev     = $get( 'reviewed' );
		return array(
			'id'           => (string) $order->get_id(),
			'number'       => (string) $order->get_order_number(),
			'date'         => $created ? (string) $fmt( $created->getTimestamp() ) : '',
			'order_status' => (string) $order->get_status(),
			'status'       => $get( 'status' ),
			'revenue'      => $get( 'revenue' ),
			'cost'         => $get( 'cost' ),
			'margin'       => $get( 'margin' ),
			'margin_pct'   => $get( 'margin_pct' ),
			'reviewed'     => '' === $rev ? '' : $fmt( (int) $rev ),
		);
	}

	/**
	 * Rows for the products with one of the statuses.
	 *
	 * @param string[] $statuses Status slugs.
	 * @return list<array<string,string>>
	 */
	public static function product_rows( array $statuses ): array {
		return array_map( array( self::class, 'product_row' ), self::product_ids( $statuses ) );
	}

	/**
	 * Rows for the listed orders, newest first.
	 *
	 * @param ?string[] $statuses   Statuses, or null for any stored one.
	 * @param bool      $unreviewed Only orders without a review.
	 * @return list<array<string,string>>
	 */
	public static function order_rows( ?array $statuses, bool $unreviewed ): array {
		$rows = array();
		foreach ( self::order_ids( $statuses, $unreviewed ) as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( $order instanceof \WC_Order ) {
				$rows[] = self::order_row( $order );
			}
		}
		return $rows;
	}

	/**
	 * One row per product status with its count.
	 *
	 * @return list<array<string,string>>
	 */
	public static function count_rows(): array {
		$rows = array();
		foreach ( Status::product_counts() as $slug => $count ) {
			$rows[] = array(
				'status' => $slug,
				'count'  => (string) $count,
			);
		}
		return $rows;
	}

	/**
	 * The row for a product just checked.
	 *
	 * @param array<string,mixed> $r Result of ProductChecker::check().
	 * @return array<string,string>
	 */
	public static function checked_row( array $r ): array {
		$d   = wc_get_price_decimals();
		$amt = static fn( $v, int $dec ) => null === $v ? '' : Money::format( (float) $v, $dec );
		return array(
			'id'         => (string) $r['id'],
			'status'     => (string) $r['status'],
			'label'      => Rules\ProductRules::label( $r['status'] ),
			'price_ex'   => $amt( $r['price_ex'], $d ),
			'cost'       => 'not_for_sale' === $r['status'] ? '' : $amt( $r['cost'], $d ),
			'margin_pct' => $amt( $r['margin_pct'], 2 ),
			'suggested'  => $amt( $r['suggested'], $d ),
			'fix'        => Rules\ProductRules::fix( $r, Settings::min_margin() ),
		);
	}

	/**
	 * The message for a bad --format or --status, or ''.
	 *
	 * @param array<string,mixed> $assoc Args.
	 * @param string[]            $valid Allowed status slugs.
	 */
	public static function bad_args( array $assoc, array $valid ): string {
		if ( isset( $assoc['format'] ) && ! in_array( $assoc['format'], self::FORMATS, true ) ) {
			return sprintf( "Unknown format '%s'. Use one of: table, json, csv.", (string) $assoc['format'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		if ( isset( $assoc['status'] ) && ! in_array( (string) $assoc['status'], $valid, true ) ) {
			return sprintf( "Unknown status '%s'. Use one of: %s.", (string) $assoc['status'], implode( ', ', $valid ) );
		}
		return '';
	}
}
