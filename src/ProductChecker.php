<?php
/**
 * Check one item and write its meta (SPEC §8 F1 Stored).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard;

use Performant\DropshippingGuard\Rules\ProductRules;
use WC_Product;
use WC_Tax;

/**
 * Gathers the facts, asks ProductRules, writes only the keys that changed. Callers check
 * the capability and, before calling, whether Cost of Goods Sold is on.
 */
final class ProductChecker {

	private const STATUS = '_perfguard_status';
	private const KEYS   = array( '_perfguard_status', '_perfguard_price_ex', '_perfguard_cost', '_perfguard_margin_pct', '_perfguard_sort' );

	/**
	 * Check one item.
	 *
	 * @param int|WC_Product $item Product, variation or ID.
	 * @return array<string, mixed>|null The evaluate() result plus id and changed; null when not a checked item.
	 */
	public static function check( $item ): ?array {
		if ( ! Cogs::enabled() ) {
			return null;
		}
		$product = $item instanceof WC_Product ? $item : wc_get_product( (int) $item );
		if ( ! $product ) {
			return null;
		}
		if ( ! $product->is_type( 'simple' ) && ! $product->is_type( 'variation' ) ) {
			self::forget( $product );
			return null;
		}

		$result = self::evaluate( $product );
		$values = self::values( $result );
		$old    = (string) $product->get_meta( self::STATUS, true, 'edit' );

		$dirty = false;
		foreach ( self::KEYS as $key ) {
			$dirty = self::sync_key( $product, $key, $values[ $key ] ?? null ) || $dirty;
		}
		if ( $dirty ) {
			$product->save_meta_data();
		}

		$status_changed = $old !== $result['status'];
		if ( $status_changed ) {
			do_action( 'perfguard_product_checked', $product->get_id(), $result['status'] );
		}
		return $result + array(
			'id'      => $product->get_id(),
			'changed' => $dirty,
		);
	}

	/**
	 * Evaluate one item with the facts check() uses, and write nothing.
	 *
	 * @param WC_Product $item Simple product or variation.
	 * @return array<string, mixed> ProductRules::evaluate()'s result.
	 */
	public static function evaluate( WC_Product $item ): array {
		return ProductRules::evaluate( self::facts( $item ) );
	}

	/**
	 * What ProductRules reads.
	 *
	 * @param WC_Product $product Checked item.
	 * @return array<string, mixed>
	 */
	private static function facts( WC_Product $product ): array {
		$published = 'publish' === $product->get_status();
		if ( $published && $product->is_type( 'variation' ) ) {
			$published = 'publish' === get_post_status( $product->get_parent_id() );
		}
		return array(
			'published'    => $published,
			'price'        => (string) $product->get_price( 'edit' ),
			'sale_price'   => (string) $product->get_sale_price( 'edit' ),
			'cost'         => Cogs::product_cost( $product ),
			'min_margin'   => Settings::min_margin(),
			'includes_tax' => wc_prices_include_tax(),
			'taxable'      => $product->is_taxable(),
			'rates'        => WC_Tax::get_base_tax_rates( $product->get_tax_class() ),
			'decimals'     => wc_get_price_decimals(),
		);
	}

	/**
	 * The strings to store; a null value means the key is absent.
	 *
	 * @param array $result evaluate() result.
	 * @phpstan-param array<string, mixed> $result
	 * @return array<string, string|null>
	 */
	private static function values( array $result ): array {
		$d    = wc_get_price_decimals();
		$none = 'not_for_sale' === $result['status'];
		return array(
			self::STATUS            => (string) $result['status'],
			'_perfguard_price_ex'   => $none || null === $result['price_ex'] ? '' : Money::format( (float) $result['price_ex'], $d ),
			'_perfguard_cost'       => $none ? '' : Money::format( (float) $result['cost'], $d ),
			'_perfguard_margin_pct' => null === $result['margin_pct'] ? '' : Money::format( (float) $result['margin_pct'], 2 ),
			'_perfguard_sort'       => null === $result['sort'] ? null : Money::format( (float) $result['sort'], 2 ),
		);
	}

	/**
	 * Write or delete one key when it differs.
	 *
	 * @param WC_Product  $product Item.
	 * @param string      $key     Meta key.
	 * @param string|null $value   New value; null deletes.
	 * @return bool Whether anything changed.
	 */
	private static function sync_key( WC_Product $product, string $key, ?string $value ): bool {
		$has = $product->meta_exists( $key );
		if ( null === $value ) {
			if ( $has ) {
				$product->delete_meta_data( $key );
			}
			return $has;
		}
		if ( $has && (string) $product->get_meta( $key, true, 'edit' ) === $value ) {
			return false;
		}
		$product->update_meta_data( $key, $value );
		return true;
	}

	/**
	 * Delete our keys from an item that is not a checked item.
	 *
	 * @param WC_Product $product Item.
	 */
	private static function forget( WC_Product $product ): void {
		if ( ! $product->meta_exists( self::STATUS ) ) {
			return;
		}
		foreach ( self::KEYS as $key ) {
			$product->delete_meta_data( $key );
		}
		$product->save_meta_data();
	}
}
