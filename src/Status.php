<?php
/**
 * The status header and the product counts (SPEC §8 F5, §9).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard;

use Performant\DropshippingGuard\Core\Events;
use Performant\DropshippingGuard\Core\JobScheduler;
use Performant\DropshippingGuard\Jobs\CheckJob;
use Performant\DropshippingGuard\Jobs\DailyCheck;

/**
 * Counts of stored statuses and the header's first matching line.
 */
final class Status {

	private const SLUGS = array( 'not_for_sale', 'no_cost', 'below_cost', 'sale_below_cost', 'under_min', 'ok' );

	private const ORDER_SLUGS = array( 'other_currency', 'no_cost', 'below_cost', 'under_min', 'ok' );

	/**
	 * Counts cached for the request.
	 *
	 * @var array<string,int>|null
	 */
	private static ?array $counts = null;

	/**
	 * Order counts cached for the request.
	 *
	 * @var array{below_cost: int, under_min: int}|null
	 */
	private static ?array $order_counts = null;

	/**
	 * Forget the cached counts.
	 */
	public static function reset(): void {
		self::$counts       = null;
		self::$order_counts = null;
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
	 * Flagged orders still waiting for review.
	 *
	 * @return array{below_cost: int, under_min: int}
	 */
	public static function order_counts(): array {
		if ( null === self::$order_counts ) {
			$counts             = self::count_orders( array( 'below_cost', 'under_min' ), true );
			self::$order_counts = array(
				'below_cost' => $counts['below_cost'],
				'under_min'  => $counts['under_min'],
			);
		}
		return self::$order_counts;
	}

	/**
	 * Checked orders by stored status, reviewed or not (Copy diagnostics).
	 *
	 * @return array<string,int>
	 */
	public static function order_status_counts(): array {
		return self::count_orders( self::ORDER_SLUGS, false );
	}

	/**
	 * One wc_get_orders() call per slug; a throw gives zeros and one log entry.
	 *
	 * @param array<int,string> $slugs      Stored order statuses.
	 * @param bool              $unreviewed Only orders not yet reviewed.
	 * @return array<string,int>
	 */
	private static function count_orders( array $slugs, bool $unreviewed ): array {
		$counts = array_fill_keys( $slugs, 0 );
		// The posts datastore warns about meta_query; ours is deliberate.
		$allow = static fn( $args ) => array_diff( (array) $args, array( 'meta_query' ) );
		// The posts datastore ignores meta_query too, so pass it on to its WP_Query.
		$pass = static function ( $wp_args, $vars ) {
			if ( ! empty( $vars['meta_query'] ) ) {
				$wp_args['meta_query'] = $vars['meta_query']; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			}
			return $wp_args;
		};
		add_filter( 'woocommerce_order_data_store_cpt_query_unsupported_args', $allow );
		add_filter( 'woocommerce_order_data_store_cpt_get_orders_query', $pass, 10, 2 );
		try {
			foreach ( $slugs as $slug ) {
				$query = array(
					array(
						'key'   => '_perfguard_status',
						'value' => $slug,
					),
				);
				if ( $unreviewed ) {
					$query[] = array(
						'key'     => '_perfguard_reviewed',
						'compare' => 'NOT EXISTS',
					);
				}
				$result          = wc_get_orders(
					array(
						'type'       => 'shop_order',
						'return'     => 'ids',
						'limit'      => 1,
						'paginate'   => true,
						'meta_query' => $query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					)
				);
				$counts[ $slug ] = (int) $result->total;
			}
		} catch ( \Throwable $e ) {
			$counts = array_fill_keys( $slugs, 0 );
			Events::failure( 'order_count_error', array( 'class' => ( new \ReflectionClass( $e ) )->getShortName() ) );
		}
		remove_filter( 'woocommerce_order_data_store_cpt_query_unsupported_args', $allow );
		remove_filter( 'woocommerce_order_data_store_cpt_get_orders_query', $pass, 10 );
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
		if ( self::order_counts_of( 'below_cost' ) > 0 ) {
			$n = self::order_counts_of( 'below_cost' );
			/* translators: %d: number of orders. */
			$text = _n( '%d order was sold below cost and is waiting for your review.', '%d orders were sold below cost and are waiting for your review.', $n, 'performant-dropshipping-guard' );
			return self::line( 'red', array( self::part( sprintf( $text, $n ), self::waiting_url() ) ) );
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
		$under = self::order_counts_of( 'under_min' );
		if ( $under > 0 ) {
			/* translators: %d: number of orders. */
			$text    = _n( '%d order is under your minimum margin.', '%d orders are under your minimum margin.', $under, 'performant-dropshipping-guard' );
			$parts[] = self::part( sprintf( $text, $under ), self::waiting_url() );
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
			'header'       => self::header(),
			'counts'       => self::product_counts(),
			'order_counts' => self::order_counts(),
			'progress'     => CheckJob::progress(),
		);
	}

	/**
	 * Register the Site Health → Info section.
	 */
	public static function register(): void {
		add_filter( 'debug_information', array( self::class, 'debug_information' ) );
	}

	/**
	 * Our Site Health → Info section.
	 *
	 * @param mixed $info Sections so far.
	 * @return array<mixed>
	 */
	public static function debug_information( $info ): array {
		$info   = is_array( $info ) ? $info : array();
		$fields = array();
		foreach ( self::diagnostics() as $label => $value ) {
			$fields[ sanitize_key( $label ) ] = array(
				'label'   => $label,
				'value'   => $value,
				'private' => false,
			);
		}
		$fields['recent_log'] = array(
			'label'   => __( 'Recent log', 'performant-dropshipping-guard' ),
			'value'   => implode( "\n", Events::lines( 20 ) ),
			'private' => false,
		);
		$section              = array(
			'label'  => 'Performant Dropshipping Guard',
			'fields' => $fields,
		);

		$info['performant-dropshipping-guard'] = $section;
		return $info;
	}

	/**
	 * Label → value lines for support (CORE C8): no customer, no URL beyond scheme and host.
	 *
	 * @return array<string,string>
	 */
	public static function diagnostics(): array {
		global $wpdb, $wp_version;
		$state  = get_option( CheckJob::STATE, array() );
		$state  = is_array( $state ) ? $state : array();
		$job    = CheckJob::progress();
		$next   = wp_next_scheduled( DailyCheck::HOOK );
		$header = self::header();
		$yes    = static fn( bool $v ): string => $v ? 'yes' : 'no';
		$on     = static fn( bool $v ): string => $v ? 'on' : 'off';
		$pairs  = static function ( array $counts ): string {
			$out = array();
			foreach ( $counts as $slug => $n ) {
				$out[] = $slug . ': ' . $n;
			}
			return implode( ', ', $out );
		};
		$server = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '';
		$home   = wp_parse_url( home_url() );
		$last   = (int) ( $state['last_full'] ?? 0 );
		$theme  = wp_get_theme();
		$error  = (string) ( $state['error'] ?? '' );
		$rates  = array_keys( Settings::rates() );
		return array(
			'Plugin'                  => 'Performant Dropshipping Guard ' . PERFGUARD_VERSION,
			'WordPress'               => (string) $wp_version,
			'PHP'                     => PHP_VERSION,
			'Database'                => (string) $wpdb->db_server_info(),
			'Web server'              => '' === $server ? 'unknown' : $server,
			'Site'                    => ( $home['scheme'] ?? 'http' ) . '://' . ( $home['host'] ?? '' ),
			'Multisite'               => $yes( is_multisite() ),
			'WooCommerce'             => defined( 'WC_VERSION' ) ? (string) WC_VERSION : 'unknown',
			'Cost of Goods Sold'      => $on( Cogs::enabled() ),
			'Prices entered with tax' => $yes( wc_prices_include_tax() ),
			'Decimals'                => (string) wc_get_price_decimals(),
			'Minimum margin'          => Settings::get()['min_margin'] . '%',
			'Daily check'             => $on( Settings::daily() ),
			'Keep data'               => $on( Settings::keep_data() ),
			'Shipping counted'        => $on( Settings::ship_in() ),
			'Fees counted'            => $on( Settings::fees_in() ),
			'Extra cost rules'        => (string) count( Settings::extra_rules() ),
			'Currency rates'          => $rates ? implode( ', ', $rates ) : 'none',
			'List columns'            => $on( Settings::columns() ),
			'Products per status'     => $pairs( self::product_counts() ),
			'Orders per status'       => $pairs( self::order_status_counts() ),
			'Last full check'         => $last > 0 ? gmdate( 'Y-m-d H:i:s', $last ) . ' UTC' : 'never',
			'Checked'                 => (string) (int) ( $state['checked'] ?? 0 ),
			'Skipped'                 => (string) (int) ( $state['skipped'] ?? 0 ),
			'Error'                   => '' === $error ? 'none' : $error,
			'Job'                     => null === $job ? 'not running' : sprintf( 'running: %s %d of %d', $job['kind'], $job['done'], $job['total'] ),
			'Job runner'              => 'action-scheduler' === JobScheduler::runner() ? 'Action Scheduler' : 'WP-Cron',
			'Next daily check'        => $next ? gmdate( 'Y-m-d H:i:s', (int) $next ) . ' UTC' : 'not scheduled',
			'Active plugins'          => self::plugin_list(),
			'Theme'                   => $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ),
			'Status header'           => $header['colour'] . ': ' . implode( ' ', array_column( $header['parts'], 'text' ) ),
		);
	}

	/**
	 * The diagnostics as plain text, then the last 20 log lines.
	 */
	public static function diagnostics_text(): string {
		$lines = array();
		foreach ( self::diagnostics() as $label => $value ) {
			$lines[] = $label . ': ' . $value;
		}
		$lines[] = 'Log (last 20 lines):';
		return implode( "\n", array_merge( $lines, Events::lines( 20 ) ) );
	}

	/**
	 * Active plugins as "name version", comma-separated.
	 */
	private static function plugin_list(): string {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all = get_plugins();
		$out = array();
		foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
			if ( isset( $all[ $file ] ) ) {
				$out[] = $all[ $file ]['Name'] . ' ' . $all[ $file ]['Version'];
			}
		}
		return implode( ', ', $out );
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
	 * One order count.
	 *
	 * @param string $slug below_cost or under_min.
	 */
	private static function order_counts_of( string $slug ): int {
		return self::order_counts()[ $slug ];
	}

	/**
	 * The Orders tab's Waiting for review view.
	 */
	private static function waiting_url(): string {
		return admin_url( 'admin.php?page=performant-dropshipping-guard&tab=orders&view=waiting' );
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
