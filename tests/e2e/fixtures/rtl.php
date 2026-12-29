<?php
/**
 * Test-only right-to-left switch (QUALITY §3 `admin-visual.spec`), written for this plugin, following the
 * media-replace pattern of a test-only switch.
 * tests/ never ships (.distignore).
 *
 * tests/e2e/org/admin-visual.spec.ts copies this file into the tests site's wp-content/mu-plugins for
 * the spec's run and removes it afterwards. It only acts on a request that carries `perfguard_rtl=1`
 * from a logged-in administrator, so the site's other visitors and pages keep their direction.
 *
 * @package Performant\DropshippingGuard
 */

add_action(
	'init',
	static function () {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a test-only switch, read on no write.
		if ( empty( $_GET['perfguard_rtl'] ) || ! is_user_logged_in() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		global $wp_locale;
		// is_rtl() reads the locale's direction; WordPress sets it from the language file, which the tests site lacks.
		if ( $wp_locale instanceof WP_Locale ) {
			$wp_locale->text_direction = 'rtl';
		}
	},
	0
);
