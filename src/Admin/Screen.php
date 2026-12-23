<?php
/**
 * The admin screen: menu, shell, Settings tab and assets (SPEC §8 F5, §9).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Admin;

use Performant\DropshippingGuard\Jobs\CheckJob;
use Performant\DropshippingGuard\Lifecycle;
use Performant\DropshippingGuard\Rest;
use Performant\DropshippingGuard\Settings;
use Performant\DropshippingGuard\Status;

/**
 * WooCommerce → Dropshipping Guard, rendered by the server; assets/admin.js sends the actions to the routes.
 */
final class Screen {

	public const SLUG = 'performant-dropshipping-guard';

	/**
	 * The hook suffix add_submenu_page() returned, or null before the menu is built.
	 *
	 * @var string|null
	 */
	private static ?string $hook = null;

	/**
	 * Hook the menu and the assets (admin requests only).
	 */
	public static function register(): void {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_menu', array( self::class, 'add_menu' ), 60 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_filter( 'set_screen_option_' . ProductsTable::PER_PAGE_OPTION, array( ProductsTable::class, 'save_per_page' ), 10, 3 );
		add_filter( 'set_screen_option_' . OrdersTable::PER_PAGE_OPTION, array( OrdersTable::class, 'save_per_page' ), 10, 3 );
	}

	/**
	 * Add the one submenu.
	 */
	public static function add_menu(): void {
		$hook       = add_submenu_page(
			'woocommerce',
			'Dropshipping Guard',
			'Dropshipping Guard',
			Rest::capability(),
			self::SLUG,
			array( self::class, 'render' )
		);
		self::$hook = false === $hook ? null : $hook;
		if ( null !== self::$hook ) {
			add_action( 'load-' . self::$hook, array( Lifecycle::class, 'maybe_setup' ) );
			add_action( 'load-' . self::$hook, array( self::class, 'add_screen_option' ) );
		}
	}

	/**
	 * The screen option of the tab being opened.
	 */
	public static function add_screen_option(): void {
		if ( 'orders' === self::tab() ) {
			OrdersTable::add_screen_option();
		} else {
			ProductsTable::add_screen_option();
		}
	}

	/**
	 * The current tab; anything unknown is the Products tab.
	 */
	private static function tab(): string {
		// A read-only tab choice.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		return in_array( $tab, array( 'orders', 'settings' ), true ) ? $tab : 'products';
	}

	/**
	 * Load the script and style on our screen only.
	 *
	 * @param string $hook_suffix The current admin screen's hook suffix.
	 */
	public static function enqueue( string $hook_suffix ): void {
		$ours = null !== self::$hook && self::$hook === $hook_suffix;
		if ( ! $ours && ! OrderBox::is_order_screen() ) {
			return;
		}
		self::enqueue_assets();
	}

	/**
	 * Enqueue the script, its data and the style (shared by our screen and the order edit screen).
	 */
	public static function enqueue_assets(): void {
		$url = plugins_url( 'assets/', PERFGUARD_FILE );
		wp_enqueue_style( 'perfguard-admin', $url . 'admin.css', array(), PERFGUARD_VERSION );
		wp_enqueue_script( 'perfguard-admin', $url . 'admin.js', array( 'wp-api-fetch' ), PERFGUARD_VERSION, true );
		wp_add_inline_script(
			'perfguard-admin',
			'window.perfguardAdmin = ' . wp_json_encode( array( 'base' => '/' . Rest::NAMESPACE ) ) . ';',
			'before'
		);
	}

	/**
	 * Render the screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( Rest::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'performant-dropshipping-guard' ), 403 );
		}
		$tab = self::tab();

		echo '<div class="wrap"><h1>Dropshipping Guard</h1>';
		self::header();
		self::progress();
		self::tabs( $tab );
		echo '<div class="perfguard-tab">';
		if ( 'settings' === $tab ) {
			self::settings_tab();
		} elseif ( 'orders' === $tab ) {
			OrdersTable::render_tab();
		} else {
			ProductsTable::render_tab();
		}
		echo '</div>';
		self::foot();
		echo '</div>';
	}

	/**
	 * The status header.
	 */
	private static function header(): void {
		$header  = Status::header();
		$classes = array(
			'red'   => 'notice-error',
			'amber' => 'notice-warning',
			'green' => 'notice-success',
			'grey'  => 'notice-info',
		);
		echo '<div class="notice inline ' . esc_attr( $classes[ $header['colour'] ] ?? 'notice-info' ) . '" data-perfguard-notice><p>';
		$out = array();
		foreach ( $header['parts'] as $part ) {
			$out[] = null === $part['url']
				? esc_html( $part['text'] )
				: '<a href="' . esc_url( $part['url'] ) . '">' . esc_html( $part['text'] ) . '</a>';
		}
		echo implode( ' ', $out ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		if ( 'check_all' === $header['button'] ) {
			echo ' <button type="button" class="button" data-perfguard-action="check">' . esc_html__( 'Check all products', 'performant-dropshipping-guard' ) . '</button>';
		}
		echo '</p></div>';
	}

	/**
	 * The progress line, while a run goes.
	 */
	private static function progress(): void {
		$progress = CheckJob::progress();
		if ( null === $progress ) {
			return;
		}
		/* translators: 1: products checked, 2: products in the run. */
		$text = sprintf( __( 'Checking products: %1$d of %2$d', 'performant-dropshipping-guard' ), $progress['done'], $progress['total'] );
		echo '<p class="perfguard-progress" data-perfguard-progress><span>' . esc_html( $text ) . '</span> ';
		echo '<button type="button" class="button" data-perfguard-action="cancel">' . esc_html__( 'Cancel', 'performant-dropshipping-guard' ) . '</button></p>';
	}

	/**
	 * The tab links.
	 *
	 * @param string $current The current tab.
	 */
	private static function tabs( string $current ): void {
		$tabs = array(
			'products' => __( 'Products', 'performant-dropshipping-guard' ),
			'orders'   => __( 'Orders', 'performant-dropshipping-guard' ),
			'settings' => __( 'Settings', 'performant-dropshipping-guard' ),
		);
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $label ) {
			$url = add_query_arg(
				array(
					'page' => self::SLUG,
					'tab'  => $key,
				),
				admin_url( 'admin.php' )
			);
			printf(
				'<a href="%s" class="nav-tab%s">%s</a>',
				esc_url( $url ),
				$key === $current ? ' nav-tab-active' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';
	}

	/**
	 * The Settings tab's form.
	 */
	private static function settings_tab(): void {
		$settings = Settings::get();
		echo '<form data-perfguard-settings><table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="perfguard-min-margin">' . esc_html__( 'Minimum margin (%)', 'performant-dropshipping-guard' ) . '</label></th><td>';
		echo '<input type="number" id="perfguard-min-margin" name="min_margin" min="0" max="95" step="0.01" class="small-text" value="' . esc_attr( $settings['min_margin'] ) . '">';
		echo '<p class="description">' . esc_html__( '0 means no minimum. Products and orders under it are listed for you to look at.', 'performant-dropshipping-guard' ) . '</p></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Check all products every day', 'performant-dropshipping-guard' ) . '</th><td><label>';
		echo '<input type="checkbox" name="daily" value="1"' . checked( $settings['daily'], true, false ) . '> ';
		echo esc_html__( 'Check all products every day', 'performant-dropshipping-guard' ) . '</label></td></tr>';
		echo '</tbody></table>';
		echo '<p class="submit"><button type="submit" class="button button-primary">' . esc_html__( 'Save changes', 'performant-dropshipping-guard' ) . '</button></p>';
		echo '</form>';
	}

	/**
	 * The foot of every tab: keep data, and Copy diagnostics (the block is built only on request).
	 */
	private static function foot(): void {
		echo '<p class="perfguard-foot"><label><input type="checkbox" data-perfguard-keep value="1"' . checked( Settings::keep_data(), true, false ) . '> ';
		echo esc_html__( 'Keep data when the plugin is deleted', 'performant-dropshipping-guard' ) . '</label> ';
		echo '<span class="perfguard-saved" data-perfguard-saved></span> ';
		echo '<a href="' . esc_url( add_query_arg( 'diagnostics', '1' ) . '#perfguard-diagnostics' ) . '">' . esc_html__( 'Copy diagnostics', 'performant-dropshipping-guard' ) . '</a></p>';
		// A read-only flag; the block holds no customer data.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['diagnostics'] ) && '1' === $_GET['diagnostics'] ) {
			self::diagnostics_block();
		}
	}

	/**
	 * The diagnostics textarea, its help and the copy button.
	 */
	private static function diagnostics_block(): void {
		echo '<div class="perfguard-diagnostics"><p><label for="perfguard-diagnostics">' . esc_html__( 'Diagnostics', 'performant-dropshipping-guard' ) . '</label></p>';
		echo '<textarea id="perfguard-diagnostics" class="large-text code" readonly rows="20">' . esc_textarea( Status::diagnostics_text() ) . '</textarea>';
		echo '<p class="description">' . esc_html__( 'Paste this into your support request. It holds no customer data.', 'performant-dropshipping-guard' ) . '</p>';
		echo '<p><button type="button" class="button" data-perfguard-copy>' . esc_html__( 'Copy to clipboard', 'performant-dropshipping-guard' ) . '</button> ';
		echo '<span aria-live="polite" data-perfguard-copied></span></p></div>';
	}
}
