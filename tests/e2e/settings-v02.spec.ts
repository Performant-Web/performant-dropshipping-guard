import { test, expect } from '@wordpress/e2e-test-utils-playwright';

const SETTINGS_PATH = '/performant-guard/v1/settings';

test.describe( 'Settings v0.2', () => {
	// Put the settings back whatever the spec did.
	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'POST', path: SETTINGS_PATH, data: { extra_rules: [], rates: {}, ship_in: false, fees_in: false, columns: true } } );
	} );

	test( 'adds a rule and a currency, and refuses a bad percent', async ( { admin, page, requestUtils } ) => {
		await admin.visitAdminPage( 'admin.php', 'page=performant-dropshipping-guard&tab=settings' );
		await page.getByRole( 'button', { name: 'Add a rule' } ).click();
		await page.getByLabel( 'Applies to' ).selectOption( 'gateway' );
		await page.getByLabel( 'Payment gateway' ).selectOption( 'bacs' );
		await page.getByLabel( 'Fixed' ).fill( '0.30' );
		await page.getByLabel( 'Percent' ).fill( '2.9' );
		await page.getByRole( 'button', { name: 'Add a currency' } ).click();
		await page.getByLabel( 'Currency' ).selectOption( 'EUR' );
		await page.getByLabel( 'Rate' ).fill( '1.45' );
		await page.getByLabel( 'Count shipping charged as revenue' ).check();
		await page.getByRole( 'button', { name: 'Save changes' } ).click();
		await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();

		await page.reload();
		await expect( page.getByLabel( 'Applies to' ) ).toHaveValue( 'gateway' );
		await expect( page.getByLabel( 'Payment gateway' ) ).toHaveValue( 'bacs' );
		await expect( page.getByLabel( 'Fixed' ) ).toHaveValue( '0.3' );
		await expect( page.getByLabel( 'Percent' ) ).toHaveValue( '2.9' );
		await expect( page.getByLabel( 'Currency' ) ).toHaveValue( 'EUR' );
		await expect( page.getByLabel( 'Rate' ) ).toHaveValue( '1.45' );
		await expect( page.getByText( /^Saved / ) ).toBeVisible();
		await expect( page.getByLabel( 'Count shipping charged as revenue' ) ).toBeChecked();

		await page.getByLabel( 'Percent' ).fill( '100.01' );
		await page.getByRole( 'button', { name: 'Save changes' } ).click();
		await expect( page.locator( 'form [data-perfguard-notice].notice-error' ) ).toBeVisible();
		await expect( page.getByLabel( 'Percent' ) ).toHaveAttribute( 'aria-invalid', 'true' );
		await expect( page.getByLabel( 'Percent' ) ).toBeFocused();

		// The refused save must not change what a reload shows.
		await page.reload();
		await expect( page.getByLabel( 'Applies to' ) ).toHaveValue( 'gateway' );
		await expect( page.getByLabel( 'Payment gateway' ) ).toHaveValue( 'bacs' );
		await expect( page.getByLabel( 'Fixed' ) ).toHaveValue( '0.3' );
		await expect( page.getByLabel( 'Percent' ) ).toHaveValue( '2.9' );
		await expect( page.getByLabel( 'Currency' ) ).toHaveValue( 'EUR' );
		await expect( page.getByLabel( 'Rate' ) ).toHaveValue( '1.45' );
		await expect( page.getByLabel( 'Count shipping charged as revenue' ) ).toBeChecked();

		const stored = await requestUtils.rest( { method: 'POST', path: SETTINGS_PATH, data: {} } );
		expect( stored.settings.extra_rules[ 0 ].percent ).toBe( '2.9' );
	} );
} );
