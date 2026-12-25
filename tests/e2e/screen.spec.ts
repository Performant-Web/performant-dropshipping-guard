import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

const SETTINGS_PATH = '/performant-guard/v1/settings';
const DEFAULT_MIN_MARGIN = '0'; // SPEC §9
// WooCommerce stores a feature's switch in this option. admin.js reloads only when a check starts, and a check
// starts only with Cost of Goods Sold on, so the spec turns it on and puts the old value back afterwards.
const COGS_OPTION = 'woocommerce_feature_cost_of_goods_sold_enabled';

function wp( args: string ): string {
	return testsCli( `wp ${ args }` ).trim();
}

test.describe( 'Screen', () => {
	let cogsBefore = '';

	test.beforeAll( () => {
		cogsBefore = wp( `option get ${ COGS_OPTION } 2>/dev/null || true` );
		wp( `option update ${ COGS_OPTION } yes` );
	} );

	// Leave the site as the default spec found it: no 20% minimum, no running check for later specs, COGS as it was.
	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'POST', path: SETTINGS_PATH, data: { min_margin: DEFAULT_MIN_MARGIN } } );
		await requestUtils.rest( { method: 'POST', path: '/performant-guard/v1/check/cancel' } );
		if ( cogsBefore === '' ) {
			wp( `option delete ${ COGS_OPTION }` );
		} else {
			wp( `option update ${ COGS_OPTION } ${ cogsBefore }` );
		}
		expect( wp( `option get ${ COGS_OPTION } 2>/dev/null || true` ) ).toBe( cogsBefore );
	} );

	test( 'saves the minimum margin and refuses 95.01', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'admin.php', 'page=performant-dropshipping-guard&tab=settings' );
		await expect( page.getByRole( 'heading', { name: 'Dropshipping Guard' } ) ).toBeVisible();

		const field = page.getByLabel( 'Minimum margin (%)' );
		await field.fill( '20' );
		// Listen before the click: the reload admin.js makes after check_started must not be missed.
		const reloaded = page.waitForEvent( 'framenavigated', { predicate: ( frame ) => frame === page.mainFrame() } );
		const saved = page.waitForResponse( ( r ) => /performant-guard(\/|%2F)v1(\/|%2F)settings/.test( r.url() ) && r.request().method() === 'POST' );
		await page.getByRole( 'button', { name: 'Save changes' } ).click();
		expect( ( await saved ).status() ).toBe( 200 );
		await reloaded;
		await expect( page.getByLabel( 'Minimum margin (%)' ) ).toHaveValue( '20' );

		// The same value again changes nothing: no check starts, so the message stays.
		await page.getByRole( 'button', { name: 'Save changes' } ).click();
		await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();

		await page.getByLabel( 'Minimum margin (%)' ).fill( '95.01' );
		await page.evaluate( () => ( document.querySelector( '[name=min_margin]' ) as HTMLInputElement ).removeAttribute( 'max' ) );
		await page.getByRole( 'button', { name: 'Save changes' } ).click();
		await expect( page.locator( 'form [data-perfguard-notice].notice-error' ) ).toBeVisible();
		// The refused value is not stored: the stored minimum is still the 20 saved above.
		expect( wp( `eval 'echo \\Performant\\DropshippingGuard\\Settings::get()["min_margin"];'` ) ).toBe( '20' );
	} );
} );
