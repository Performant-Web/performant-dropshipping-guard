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

	public function test_faq_lists_every_hook(): void {
		$faq = $this->section( 'Frequently Asked Questions' );
		foreach ( array( 'perfguard_capability', 'perfguard_product_cost', 'perfguard_order_line_cost', 'perfguard_check_statuses', 'perfguard_product_checked', 'perfguard_order_flagged' ) as $hook ) {
			$this->assertStringContainsString( $hook, $faq, "$hook is not in the FAQ." );
		}
	}

	public function test_faq_quotes_the_cogs_off_message(): void {
		if ( ! class_exists( 'GuardLab' ) ) {
			$this->markTestSkipped( 'WooCommerce is not active.' );
		}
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
