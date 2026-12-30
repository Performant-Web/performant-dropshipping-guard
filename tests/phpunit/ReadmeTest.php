<?php
/**
 * Readme: the facts in readme.txt stay tied to the code (SPEC §5, §9, §13).
 *
 * @package Performant\DropshippingGuard
 */

namespace Performant\DropshippingGuard\Tests;

use Performant\DropshippingGuard\Status;
use WP_UnitTestCase;

/**
 * Covers readme.txt.
 */
class ReadmeTest extends WP_UnitTestCase {

	private function readme(): string {
		$text = file_get_contents( dirname( __DIR__, 2 ) . '/readme.txt' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
		$this->assertIsString( $text );
		return $text;
	}

	private function section( string $name ): string {
		$this->assertSame( 1, preg_match( '/^== ' . preg_quote( $name, '/' ) . ' ==\s*$(.*?)(?=^== |\z)/ms', $this->readme(), $m ), "Section $name is missing." );
		return $m[1];
	}

	public function test_external_services_says_nothing_leaves_the_site(): void {
		$this->assertStringContainsString( 'This plugin does not connect to any outside service.', $this->section( 'External services' ) );
	}

	/**
	 * The developer hooks, read from the code so a new one cannot miss the FAQ.
	 *
	 * @return string[]
	 */
	private function hooks_in_code(): array {
		$src   = dirname( __DIR__, 2 ) . '/src';
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $src ) );
		$hooks = array();
		foreach ( $files as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			$code = file_get_contents( $file->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
			preg_match_all( "/(?:apply_filters|do_action)\(\s*'(perfguard_[a-z_]+)'/", (string) $code, $m );
			$hooks = array_merge( $hooks, $m[1] );
		}
		// SPEC §9a lists no 'perfguard_loaded' for developers; it is an internal signal.
		$hooks = array_values( array_diff( array_unique( $hooks ), array( 'perfguard_loaded' ) ) );
		sort( $hooks );
		return $hooks;
	}

	public function test_faq_lists_every_hook(): void {
		$faq   = $this->section( 'Frequently Asked Questions' );
		$hooks = $this->hooks_in_code();
		$this->assertGreaterThanOrEqual( 8, count( $hooks ), 'The scan found too few hooks.' );
		foreach ( $hooks as $hook ) {
			$this->assertStringContainsString( $hook, $faq, "$hook is not in the FAQ." );
		}
	}

	public function test_faq_names_both_profit_switches(): void {
		$faq = $this->section( 'Frequently Asked Questions' );
		$this->assertStringContainsString( 'Count shipping charged as revenue', $faq );
		$this->assertStringContainsString( 'Count fees charged as revenue', $faq );
	}

	public function test_faq_no_longer_says_shipping_and_fees_are_not_counted(): void {
		$this->assertStringNotContainsString( 'Shipping and fees are not counted', $this->readme() );
	}

	public function test_description_names_the_order_extra_cost(): void {
		$this->assertStringContainsString( 'An extra cost you type on one order', $this->section( 'Description' ) );
	}

	public function test_faq_margin_names_the_order_extra_cost(): void {
		$this->assertStringContainsString( 'with any extra cost you typed on that order', $this->section( 'Frequently Asked Questions' ) );
	}

	public function test_external_services_and_privacy_are_unchanged_by_the_order_extra_cost(): void {
		$this->assertSame( 'This plugin does not connect to any outside service. It sends nothing to its authors.', trim( $this->section( 'External services' ) ) );
		$this->assertStringNotContainsString( 'extra cost', strtolower( $this->section( 'Privacy' ) ) );
	}

	public function test_faq_says_no_exchange_rate_is_fetched(): void {
		$this->assertStringContainsString( 'Does it fetch exchange rates?', $this->section( 'Frequently Asked Questions' ) );
	}

	public function test_faq_quotes_the_cogs_off_message(): void {
		$features = wc_get_container()->get( \Automattic\WooCommerce\Internal\Features\FeaturesController::class );
		$features->change_feature_enable( 'cost_of_goods_sold', false );
		Status::reset();
		$text = Status::header()['parts'][0]['text'];
		$features->change_feature_enable( 'cost_of_goods_sold', true );
		Status::reset();

		$first = strstr( $text, '. ', true ) . '.';
		$this->assertStringContainsString( $first, $this->section( 'Frequently Asked Questions' ) );
	}

	public function test_privacy_section_exists(): void {
		$this->assertStringContainsString( 'nothing about customers', strtolower( $this->section( 'Privacy' ) ) );
	}
}
