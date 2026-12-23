<?php
/**
 * The status header and the product counts (SPEC §8 F5, §9).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard;

use Performant\DropshippingGuard\Jobs\CheckJob;

/**
 * Counts of stored statuses and the header's first matching line.
 */
final class Status {

	private const SLUGS = array( 'not_for_sale', 'no_cost', 'below_cost', 'sale_below_cost', 'under_min', 'ok' );

	/**
	 * Counts cached for the request.
	 *
	 * @var array<string,int>|null
	 */
	private static ?array $counts = null;

	/**
	 * Forget the cached counts.
	 */
	public static function reset(): void {
		self::$counts = null;
	}

	/**
	 * Published products and variations by stored status; every slug is present.
	 *
	 * @return array<string,int>
	 */
	public static function product_counts(): array {
		if ( null !== self::$counts ) {
			return self::$counts;
		}
		global $wpdb;

		// One grouped query over published rows, cached in a static for the request.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.meta_value AS slug, COUNT(*) AS total FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND p.post_status = %s AND p.post_type IN ('product','product_variation') GROUP BY pm.meta_value", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				'_perfguard_status',
				'publish'
			)
		);

		$counts = array_fill_keys( self::SLUGS, 0 );
		foreach ( (array) $rows as $row ) {
			if ( isset( $counts[ $row->slug ] ) ) {
				$counts[ $row->slug ] = (int) $row->total;
			}
		}
		self::$counts = $counts;
		return $counts;
	}

	/**
	 * The header: the first matching line.
	 *
	 * @return array{colour: string, parts: list<array{text: string, url: ?string}>, button: ?string}
	 */
	public static function header(): array {
		if ( ! Cogs::enabled() ) {
			return self::line(
				'red',
				array( self::part( __( 'Cost of Goods Sold is off in WooCommerce, so there are no costs to check. Turn it on in WooCommerce → Settings → Advanced → Features, then enter a cost on your products.', 'performant-dropshipping-guard' ), admin_url( 'admin.php?page=wc-settings&tab=advanced&section=features' ) ) )
			);
		}
		$c     = self::product_counts();
		$state = get_option( CheckJob::STATE, array() );
		$state = is_array( $state ) ? $state : array();

		if ( $c['below_cost'] > 0 ) {
			/* translators: %d: number of products. */
			$text = _n( '%d product is priced below cost.', '%d products are priced below cost.', $c['below_cost'], 'performant-dropshipping-guard' );
			return self::line( 'red', array( self::part( sprintf( $text, $c['below_cost'] ), self::view( 'below_cost' ) ) ) );
		}
		$skipped = (int) ( $state['skipped'] ?? 0 );
		if ( $skipped > 0 ) {
			/* translators: %d: number of products. */
			$text = _n( 'The last full check skipped %d product that could not be read. See the log in Copy diagnostics.', 'The last full check skipped %d products that could not be read. See the log in Copy diagnostics.', $skipped, 'performant-dropshipping-guard' );
			return self::line( 'amber', array( self::part( sprintf( $text, $skipped ), null ) ) );
		}
		$parts = array();
		if ( $c['sale_below_cost'] > 0 ) {
			/* translators: %d: number of products. */
			$text    = _n( '%d scheduled sale is below cost.', '%d scheduled sales are below cost.', $c['sale_below_cost'], 'performant-dropshipping-guard' );
			$parts[] = self::part( sprintf( $text, $c['sale_below_cost'] ), self::view( 'sale_below_cost' ) );
		}
		if ( $c['under_min'] > 0 ) {
			/* translators: %d: number of products. */
			$text    = _n( '%d product is under your minimum margin.', '%d products are under your minimum margin.', $c['under_min'], 'performant-dropshipping-guard' );
			$parts[] = self::part( sprintf( $text, $c['under_min'] ), self::view( 'under_min' ) );
		}
		if ( $parts ) {
			return self::line( 'amber', $parts );
		}
		if ( $c['no_cost'] > 0 ) {
			/* translators: %d: number of products. */
			$text = _n( '%d product has no cost, so it can\'t be checked.', '%d products have no cost, so they can\'t be checked.', $c['no_cost'], 'performant-dropshipping-guard' );
			return self::line( 'amber', array( self::part( sprintf( $text, $c['no_cost'] ), self::view( 'no_cost' ) ) ) );
		}
		$checked = $c['no_cost'] + $c['below_cost'] + $c['sale_below_cost'] + $c['under_min'] + $c['ok'];
		if ( $checked > 0 ) {
			return self::line( 'green', array( self::part( self::green_text( $checked, $state ), null ) ) );
		}
		return self::line( 'grey', array( self::part( __( 'No products checked yet.', 'performant-dropshipping-guard' ), null ) ), 'check_all' );
	}

	/**
	 * The body of GET /status.
	 *
	 * @return array<string,mixed>
	 */
	public static function snapshot(): array {
		return array(
			'header'   => self::header(),
			'counts'   => self::product_counts(),
			'progress' => CheckJob::progress(),
		);
	}

	/**
	 * The green line's text.
	 *
	 * @param int                 $checked Products checked.
	 * @param array<string,mixed> $state   The check state.
	 */
	private static function green_text( int $checked, array $state ): string {
		/* translators: %d: number of products. */
		$text   = sprintf( _n( '%d product checked, all above cost', '%d products checked, all above cost', $checked, 'performant-dropshipping-guard' ), $checked );
		$margin = Settings::get()['min_margin'];
		if ( (float) $margin > 0 ) {
			/* translators: %s: minimum margin in percent. */
			$text .= sprintf( __( ' and your %s%% minimum', 'performant-dropshipping-guard' ), $margin );
		}
		$text .= '.';
		$last  = (int) ( $state['last_full'] ?? 0 );
		if ( $last > 0 ) {
			/* translators: %s: date and time. */
			$text .= sprintf( __( ' Last full check %s.', 'performant-dropshipping-guard' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $last ) );
		}
		return $text;
	}

	/**
	 * A products-tab view URL.
	 *
	 * @param string $slug View key.
	 */
	private static function view( string $slug ): string {
		return admin_url( 'admin.php?page=performant-dropshipping-guard&tab=products&view=' . $slug );
	}

	/**
	 * One header part.
	 *
	 * @param string  $text Plain text.
	 * @param ?string $url  Link, if any.
	 * @return array{text: string, url: ?string}
	 */
	private static function part( string $text, ?string $url ): array {
		return array(
			'text' => $text,
			'url'  => $url,
		);
	}

	/**
	 * The header array.
	 *
	 * @param string                                  $colour Colour.
	 * @param list<array{text: string, url: ?string}> $parts  Parts.
	 * @param ?string                                 $button Button key.
	 * @return array{colour: string, parts: list<array{text: string, url: ?string}>, button: ?string}
	 */
	private static function line( string $colour, array $parts, ?string $button = null ): array {
		return array(
			'colour' => $colour,
			'parts'  => $parts,
			'button' => $button,
		);
	}
}
