import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, readDebugLog, siteLanguage, testsCli, wpCli } from '../utils/debug-log';

// Org pain suite, textdomain (QUALITY §3, STANDARDS §3 item 5): with the site in German, our screen's
// heading is translated, and loading the admin dashboard and a shop page logs no text-domain loading
// that happens before `init` (WordPress's _load_textdomain_just_in_time notice for our domain). The
// test-only translation, written by tests/e2e/fixtures/de-translation.php, holds one string.
const SCREEN = '/wp-admin/admin.php?page=performant-dropshipping-guard';
const WRITER = 'wp-content/plugins/performant-dropshipping-guard/tests/e2e/fixtures/de-translation.php';
const LANGUAGE_FILE = 'wp-content/languages/plugins/performant-dropshipping-guard-de_DE.mo';
const HEADING = 'Dropshipping Guard (de)';
const EARLY_LOADING = /_load_textdomain_just_in_time.*performant-dropshipping-guard/;
// WordPress accepts a WPLANG only if a core language file for it exists, and a site without internet
// has none for de_DE. So an empty catalogue (a valid .mo with no strings) stands in for it, unless the
// site already has one (CI may install it); only the one this spec made is removed.
const CORE_CATALOGUE = 'wp-content/languages/de_DE.mo';
const EMPTY_CATALOGUE = "file_put_contents( WP_LANG_DIR . '/de_DE.mo', pack( 'V*', 0x950412de, 0, 0, 28, 28, 0, 28 ) );";

test.describe( 'Org pain suite: text domain', () => {
	let previousLanguage = '';
	let madeCatalogue = false;
	let shopPath = '/';

	test.beforeAll( () => {
		testsCli( `mkdir -p wp-content/languages/plugins && wp eval-file ${ WRITER } ${ LANGUAGE_FILE }` );
		madeCatalogue = testsCli( `if [ -e ${ CORE_CATALOGUE } ]; then echo kept; else wp eval "${ EMPTY_CATALOGUE }" && echo made; fi` ).trim() === 'made';
		previousLanguage = siteLanguage( 'de_DE' );
		const shop = wpCli( 'eval "echo wc_get_page_permalink(\'shop\');"' ).trim();
		shopPath = shop ? new URL( shop ).pathname : '/';
	} );

	test.afterAll( () => {
		// With no WPLANG row, `wp option get` reports en_US, which WordPress won't store without an en_US
		// catalogue: restoring it would leave de_DE behind. Deleting the row is the same site.
		siteLanguage( previousLanguage && previousLanguage !== 'en_US' ? previousLanguage : null );
		// rmdir only removes an empty folder: the languages folder keeps whatever else is in it.
		testsCli( `rm -f ${ LANGUAGE_FILE }${ madeCatalogue ? ` ${ CORE_CATALOGUE }` : '' }; rmdir wp-content/languages/plugins 2>/dev/null || true` );
	} );

	test( 'our heading is translated, and nothing loads our text domain before init', async ( { browser, page } ) => {
		clearDebugLog();

		const response = await page.goto( SCREEN );
		expect( response?.status(), 'our screen loads' ).toBe( 200 );
		await expect( page.locator( '.wrap h1' ).first(), 'the translated heading' ).toHaveText( HEADING );

		await page.goto( '/wp-admin/index.php' );

		const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const shop = await visitor.newPage();
		const shopResponse = await shop.goto( shopPath );
		expect( shopResponse?.status(), 'the shop page loads' ).toBe( 200 );
		await visitor.close();

		const early = readDebugLog().split( '\n' ).filter( ( line ) => EARLY_LOADING.test( line ) );
		expect( early, 'text-domain loading before init, for our domain' ).toEqual( [] );
	} );
} );
