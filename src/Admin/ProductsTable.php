<?php
/**
 * The Products tab's list (SPEC §8 F2).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Performant\DropshippingGuard\Cogs;
use Performant\DropshippingGuard\Jobs\CheckJob;
use Performant\DropshippingGuard\Money;
use Performant\DropshippingGuard\ProductChecker;
use Performant\DropshippingGuard\Rules\ProductRules;
use Performant\DropshippingGuard\Settings;
use Performant\DropshippingGuard\Status;
use WC_Product;
use WP_List_Table;
use WP_Query;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Checked, published products by view; the sort is the view's, so no column sorts.
 */
final class ProductsTable extends WP_List_Table {

	public const PER_PAGE_OPTION = 'perfguard_products_per_page';
	private const DEFAULT_VIEW   = 'attention';
	private const VIEWS          = array(
		'attention'       => array( 'below_cost', 'sale_below_cost', 'under_min' ),
		'below_cost'      => array( 'below_cost' ),
		'sale_below_cost' => array( 'sale_below_cost' ),
		'under_min'       => array( 'under_min' ),
		'no_cost'         => array( 'no_cost' ),
		'ok'              => array( 'ok' ),
	);

	/**
	 * The current view key.
	 *
	 * @var string
	 */
	private string $view;

	/**
	 * Fixed screen so the table works the same in tests and on the page.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'product',
				'plural'   => 'products',
				'screen'   => 'perfguard-products',
			)
		);
		// A read-only view choice; unknown values fall back to the default.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$view       = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
		$this->view = isset( self::VIEWS[ $view ] ) ? $view : self::DEFAULT_VIEW;
	}

	/**
	 * The screen option on our screen.
	 */
	public static function add_screen_option(): void {
		add_screen_option(
			'per_page',
			array(
				'label'   => __( 'Products per page', 'performant-dropshipping-guard' ),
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
	 * The tab body: states, button, views and list.
	 */
	public static function render_tab(): void {
		( new self() )->render_body();
	}

	/**
	 * Print the body.
	 */
	public function render_body(): void {
		$counts  = Status::product_counts();
		$running = null !== CheckJob::progress();
		$cogs_on = Cogs::enabled();
		$this->cogs_notice( $cogs_on );

		if ( 0 === array_sum( $counts ) && ! $running ) {
			// The header (#27) already carries the button in this state.
			echo '<p>' . esc_html__( 'No products checked yet.', 'performant-dropshipping-guard' ) . '</p>';
			return;
		}
		$button_off = $running || ! $cogs_on;
		echo '<p><button type="button" class="button" data-perfguard-action="check"' . disabled( $button_off, true, false ) . '>' . esc_html__( 'Check all products', 'performant-dropshipping-guard' ) . '</button></p>';

		$this->prepare_items();
		$this->views();
		$this->display();
	}

	/**
	 * The notice shown while Cost of Goods Sold is off.
	 *
	 * @param bool $cogs_on Whether it is on.
	 */
	private function cogs_notice( bool $cogs_on ): void {
		if ( $cogs_on ) {
			return;
		}
		$state = get_option( CheckJob::STATE, array() );
		$last  = is_array( $state ) ? (int) ( $state['last_full'] ?? 0 ) : 0;
		if ( $last > 0 ) {
			/* translators: %s: date of the last full check. */
			$text = sprintf( __( 'Results from %s. Checks are paused while Cost of Goods Sold is off.', 'performant-dropshipping-guard' ), wp_date( get_option( 'date_format' ), $last ) );
		} else {
			$text = __( 'Results stored before Cost of Goods Sold was turned off. Checks are paused while it is off.', 'performant-dropshipping-guard' );
		}
		echo '<div class="notice notice-warning inline"><p>' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * The columns.
	 *
	 * @return array<string,string>
	 */
	public function get_columns(): array {
		return array(
			'product'    => __( 'Product', 'performant-dropshipping-guard' ),
			'status'     => __( 'Status', 'performant-dropshipping-guard' ),
			'price'      => __( 'Price', 'performant-dropshipping-guard' ),
			'price_ex'   => __( 'Price excl. tax', 'performant-dropshipping-guard' ),
			'cost'       => __( 'Cost', 'performant-dropshipping-guard' ),
			'margin'     => __( 'Margin', 'performant-dropshipping-guard' ),
			'margin_pct' => __( 'Margin %', 'performant-dropshipping-guard' ),
			'suggested'  => __( 'Suggested price', 'performant-dropshipping-guard' ),
		);
	}

	/**
	 * The views with their counts.
	 *
	 * @return array<string,string>
	 */
	protected function get_views(): array {
		$counts = Status::product_counts();
		$labels = array(
			'attention'       => __( 'Needs attention', 'performant-dropshipping-guard' ),
			'below_cost'      => __( 'Below cost', 'performant-dropshipping-guard' ),
			'sale_below_cost' => __( 'Sale below cost', 'performant-dropshipping-guard' ),
			'under_min'       => __( 'Under your minimum', 'performant-dropshipping-guard' ),
			'no_cost'         => __( 'No cost', 'performant-dropshipping-guard' ),
			'ok'              => __( 'OK', 'performant-dropshipping-guard' ),
		);
		$links  = array();
		foreach ( $labels as $key => $label ) {
			$total = 0;
			foreach ( self::VIEWS[ $key ] as $slug ) {
				$total += $counts[ $slug ];
			}
			$url           = add_query_arg(
				array(
					'page' => Screen::SLUG,
					'tab'  => 'products',
					'view' => $key,
				),
				admin_url( 'admin.php' )
			);
			$links[ $key ] = sprintf(
				'<a href="%s"%s>%s <span class="count">(%d)</span></a>',
				esc_url( $url ),
				$key === $this->view ? ' class="current" aria-current="page"' : '',
				esc_html( $label ),
				$total
			);
		}
		return $links;
	}

	/**
	 * Run the one query.
	 */
	public function prepare_items(): void {
		$per_page = (int) get_user_option( self::PER_PAGE_OPTION );
		$per_page = $per_page > 0 ? $per_page : 20;
		$no_cost  = 'no_cost' === $this->view;

		$meta = array(
			'status' => array(
				'key'     => '_perfguard_status',
				'value'   => self::VIEWS[ $this->view ],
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
		$paged   = max( 1, $this->get_pagenum() );
		$query   = new WP_Query(
			array(
				'post_type'           => array( 'product', 'product_variation' ),
				'post_status'         => 'publish',
				'posts_per_page'      => $per_page,
				'paged'               => $paged,
				'no_found_rows'       => false,
				'ignore_sticky_posts' => true,
				'meta_query'          => $meta, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded by the page size; the key is what we store to sort by.
				'orderby'             => $no_cost ? array(
					'title' => 'ASC',
					'ID'    => 'ASC',
				) : array(
					'sort' => 'ASC',
					'ID'   => 'ASC',
				),
			)
		);
		$posts   = array_filter( (array) $query->posts, static fn( $post ) => $post instanceof \WP_Post );
		$parents = array();
		foreach ( $posts as $post ) {
			if ( $post->post_parent > 0 ) {
				$parents[] = (int) $post->post_parent;
			}
		}
		if ( $parents ) {
			_prime_post_caches( array_values( array_unique( $parents ) ), true, true );
		}
		$this->items = array_values( $posts );
		$this->set_pagination_args(
			array(
				'total_items' => (int) $query->found_posts,
				'per_page'    => $per_page,
			)
		);
	}

	/**
	 * Text for an empty view.
	 */
	public function no_items(): void {
		esc_html_e( 'Nothing here.', 'performant-dropshipping-guard' );
		if ( 'attention' === $this->view ) {
			echo ' ' . esc_html__( 'Every checked product is above cost and your minimum margin.', 'performant-dropshipping-guard' );
		}
	}

	/**
	 * One row.
	 *
	 * @param object $item A post.
	 */
	public function single_row( $item ): void {
		$product = $item instanceof \WP_Post ? wc_get_product( $item->ID ) : null;
		if ( ! $item instanceof \WP_Post || ! $product instanceof WC_Product ) {
			return;
		}
		// With Cost of Goods Sold off the facts can't be read, so the suggestion and the fix are left out.
		$result = Cogs::enabled() ? ProductChecker::evaluate( $product ) : array( 'status' => '' );
		$cells  = $this->cells( $product, $item->ID );
		echo '<tr>';
		$columns = $this->get_columns();
		foreach ( array_keys( $columns ) as $column ) {
			echo '<td class="column-' . esc_attr( $column ) . '" data-colname="' . esc_attr( (string) $columns[ $column ] ) . '">';
			if ( 'product' === $column ) {
				$fix = ProductRules::fix( $result, Settings::min_margin() );
				echo $cells['product']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
				if ( '' !== $fix ) {
					echo '<div class="perfguard-fix">' . esc_html( $fix ) . '</div>';
				}
			} elseif ( 'suggested' === $column ) {
				$show = in_array( $result['status'], array( 'under_min', 'below_cost' ), true ) && null !== ( $result['suggested'] ?? null );
				echo $show ? wp_kses_post( wc_price( (float) $result['suggested'] ) ) : '';
			} else {
				echo wp_kses_post( $cells[ $column ] );
			}
			echo '</td>';
		}
		echo '</tr>';
	}

	/**
	 * The stored cells of a row; HTML already escaped.
	 *
	 * @param WC_Product $product Item.
	 * @param int        $id      Post ID.
	 * @return array<string,string>
	 */
	private function cells( WC_Product $product, int $id ): array {
		$status = (string) get_post_meta( $id, '_perfguard_status', true );
		$ex     = (string) get_post_meta( $id, '_perfguard_price_ex', true );
		$cost   = (string) get_post_meta( $id, '_perfguard_cost', true );
		$pct    = (string) get_post_meta( $id, '_perfguard_margin_pct', true );
		$costed = 'no_cost' !== $status;
		$link   = get_edit_post_link( $product->is_type( 'variation' ) ? $product->get_parent_id() : $id );

		$margin = '';
		if ( $costed && '' !== $ex && '' !== $cost ) {
			$margin = wc_price( Money::margin( (float) $ex, (float) $cost, wc_get_price_decimals() ) );
		}
		$name = esc_html( $product->get_name() );
		return array(
			'product'    => $link ? '<strong><a href="' . esc_url( $link ) . '">' . $name . '</a></strong>' : '<strong>' . $name . '</strong>',
			'status'     => esc_html( ProductRules::label( $status ) ),
			'price'      => wc_price( (float) $product->get_price( 'edit' ) ),
			'price_ex'   => '' === $ex ? '' : wc_price( (float) $ex ),
			'cost'       => $costed && '' !== $cost ? wc_price( (float) $cost ) : '',
			'margin'     => $margin,
			'margin_pct' => '' === $pct ? '' : esc_html( $pct ) . '%',
		);
	}
}
