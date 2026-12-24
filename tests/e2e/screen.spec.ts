import { test, expect } from '@wordpress/e2e-test-utils-playwright';

const SETTINGS_PATH = '/performant-guard/v1/settings';
const DEFAULT_MIN_MARGIN = '0'; // SPEC §9

test.describe( 'Screen', () => {
	// Leave the site as the default spec found it: no 20% minimum and no running check for later specs.
	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'POST', path: SETTINGS_PATH, data: { min_margin: DEFAULT_MIN_MARGIN } } );
		await requestUtils.rest( { method: 'POST', path: '/performant-guard/v1/check/cancel' } );
	} );

	test( 'saves the minimum margin and refuses 95.01', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'admin.php', 'page=performant-dropshipping-guard&tab=settings' );
		await expect( page.getByRole( 'heading', { name: 'Dropshipping Guard' } ) ).toBeVisible();

		const field = page.getByLabel( 'Minimum margin (%)' );
		await field.fill( '20' );
		const saved = page.waitForResponse( ( r ) => /performant-guard(\/|%2F)v1(\/|%2F)settings/.test( r.url() ) && r.request().method() === 'POST' );
		await page.getByRole( 'button', { name: 'Save changes' } ).click();
		expect( ( await saved ).status() ).toBe( 200 );
		// admin.js reloads only when a check starts, which needs Cost of Goods Sold on; this site has it off,
		// so the test reloads itself and checks the stored value.
		await page.reload();
		await expect( field ).toHaveValue( '20' );

		// The same value again changes nothing: no check starts, so the message stays.
		await page.getByRole( 'button', { name: 'Save changes' } ).click();
		await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();

		await field.fill( '95.01' );
		await page.evaluate( () => ( document.querySelector( '[name=min_margin]' ) as HTMLInputElement ).removeAttribute( 'max' ) );
		await page.getByRole( 'button', { name: 'Save changes' } ).click();
		await expect( page.locator( 'form [data-perfguard-notice].notice-error' ) ).toBeVisible();
		await page.reload();
		await expect( field ).toHaveValue( '20' );
	} );
} );
