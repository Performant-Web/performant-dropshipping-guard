<?php
/**
 * The direct deletes uninstall makes: Action Scheduler rows, HPOS order meta and user meta.
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard;

/**
 * Uninstall's deletes that need more than an option or post meta call (SPEC §9, §14). Lifecycle walks the
 * sites and decides, from "Keep data", which of these run.
 */
final class Uninstall {

	private const BATCH = 10000;

	/**
	 * WooCommerce's order caches: the order data (with its meta) and the meta cache (OrdersTableDataStore).
	 */
	private const ORDER_CACHE_GROUPS = array( 'orders_data', 'orders' );

	/**
	 * The Screen Options row counts. Core's set_screen_options() saves them with update_user_meta(), under the
	 * bare key; get_user_option() reads them from there. Nothing of ours writes the blog-prefixed form. The
	 * names are Admin\ProductsTable's and Admin\OrdersTable's PER_PAGE_OPTION, written out: uninstall has no autoloader.
	 */
	private const USER_META_KEYS = array( 'perfguard_products_per_page', 'perfguard_orders_per_page' );

	/**
	 * Delete the Screen Options row counts of every user (SPEC §14). User meta is network-wide: one call per
	 * key, for all users, whatever the site.
	 */
	public static function delete_user_meta(): void {
		foreach ( self::USER_META_KEYS as $key ) {
			delete_metadata( 'user', 0, $key, '', true );
		}
	}

	/**
	 * Delete our Action Scheduler actions, of every status (an empty `status` is no filter: the default, passed
	 * so a change of default cannot leave completed or failed actions behind), and then our group, so nothing
	 * with our prefix stays behind (QUALITY §3.1). Action Scheduler has no call to delete a group, so its one
	 * row goes with a prepared delete on its slug, and only when no action of ours is left (bounded: 100 at a time, 100 times).
	 * Without Action Scheduler loaded there is nothing to ask, and nothing is touched.
	 */
	public static function delete_scheduled_actions(): void {
		if ( ! function_exists( 'as_get_scheduled_actions' ) || ! class_exists( 'ActionScheduler' ) || ! did_action( 'action_scheduler_init' ) ) {
			return;
		}
		for ( $page = 0; $page < 100; $page++ ) {
			$ids = as_get_scheduled_actions(
				array(
					'group'    => 'perfguard',
					'status'   => '',
					'per_page' => 100,
				),
				'ids'
			);
			if ( ! $ids ) {
				global $wpdb;
				$wpdb->delete( $wpdb->prefix . 'actionscheduler_groups', array( 'slug' => 'perfguard' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Action Scheduler cannot delete a group.
				return;
			}
			foreach ( $ids as $id ) {
				\ActionScheduler::store()->delete_action( (string) $id );
			}
		}
	}

	/**
	 * Delete our rows from the HPOS order meta table, when it exists (WooCommerce may be inactive), 10,000 at
	 * a time (SPEC §14), then drop WooCommerce's cached order data, which the direct delete leaves stale.
	 *
	 * @param string[] $keys Our meta keys.
	 */
	public static function delete_hpos_meta( array $keys ): void {
		global $wpdb;
		$table = $wpdb->prefix . 'wc_orders_meta';
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a one-off lookup at uninstall.
			return;
		}
		$marks = implode( ', ', array_fill( 0, count( $keys ), '%s' ) );
		$args  = array_merge( array( $table ), $keys, array( self::BATCH ) );
		do {
			// %i quotes the computed table name; the keys and the limit are prepared.
			$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE meta_key IN ({$marks}) LIMIT %d", $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- uninstall's direct delete (SPEC §14).
		} while ( self::BATCH === $deleted );

		// Never wp_cache_flush(): it would empty other plugins' caches (SPEC §15 question 5).
		if ( wp_cache_supports( 'flush_group' ) ) {
			foreach ( self::ORDER_CACHE_GROUPS as $group ) {
				wp_cache_flush_group( $group );
			}
		}
	}
}
