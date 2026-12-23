import { test, expect } from '@wordpress/e2e-test-utils-playwright';

test.describe( 'Screen', () => {
	test( 'saves the minimum margin and refuses 95.01', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'admin.php', 'page=performant-dropshipping-guard&tab=settings' );
		await expect( page.getByRole( 'heading', { name: 'Dropshipping Guard' } ) ).toBeVisible();

		const field = page.getByLabel( 'Minimum margin (%)' );
		await field.fill( '20' );
		const saved = page.waitForResponse( ( r ) => /performant-guard(\/|%2F)v1(\/|%2F)settings/.test( r.url() ) && r.request().method() === 'POST' );
		await page.getByRole( 'button', { name: 'Save changes' } ).click();
		// A changed margin starts a full check and the page reloads to show its progress line.
		expect( ( await saved ).status() ).toBe( 200 );
		await page.waitForLoadState( 'load' );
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
