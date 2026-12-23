import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

const SEED = 'wp eval-file wp-content/plugins/performant-dropshipping-guard/tests/fixtures/guard/seed.php';

test.describe( 'Products tab', () => {
	test.describe.configure( { timeout: 180_000 } );

	test.beforeAll( () => {
		testsCli( `${ SEED } up` );
	} );

	test.afterAll( () => {
		testsCli( `${ SEED } down` );
	} );

	test( 'Check all products fills Needs attention in F2 order', async ( { admin, page } ) => {
		// Saving the seeded products starts a check of its own; the button is disabled until it ends.
		const button = page.getByRole( 'button', { name: 'Check all products' } ).first();
		await expect( async () => {
			await page.goto( '/wp-admin/admin.php?page=performant-dropshipping-guard&tab=products' );
			await expect( button ).toBeEnabled( { timeout: 2_000 } );
		} ).toPass( { timeout: 60_000 } );
		await button.click();

		const rows = page.locator( 'table.wp-list-table tbody td.column-product strong a' );
		await expect( async () => {
			await page.goto( '/wp-admin/admin.php?page=performant-dropshipping-guard&tab=products' );
			await expect( page.locator( '[data-perfguard-progress]' ) ).toHaveCount( 0 );
			await expect( rows ).toHaveText( [ 'Free sample', 'Below cost tee', 'Thin margin mug', 'Sale poster' ] );
		} ).toPass( { timeout: 120_000 } );
	} );
} );
