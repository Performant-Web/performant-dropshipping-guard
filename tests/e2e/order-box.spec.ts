import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

const SEED = 'wp eval-file wp-content/plugins/performant-dropshipping-guard/tests/fixtures/guard/seed.php';
const ORDER = 'wp eval-file wp-content/plugins/performant-dropshipping-guard/tests/fixtures/guard/order-box.php';

test.describe( 'Order box', () => {
	test.describe.configure( { timeout: 180_000 } );
	let id = '';

	test.beforeAll( () => {
		testsCli( `${ SEED } up` );
		id = testsCli( `${ ORDER } up` ).trim();
	} );

	test.afterAll( () => {
		testsCli( `${ ORDER } down` );
		testsCli( `${ SEED } down` );
	} );

	test( 'shows the lines and totals, and marks as reviewed and back', async ( { page } ) => {
		await page.goto( `/wp-admin/post.php?post=${ id }&action=edit` );
		const box = page.locator( '#perfguard-margin' );
		await expect( box ).toContainText( 'Sold below cost' );
		await expect( box ).toContainText( 'Below cost' );
		await expect( box ).toContainText( '55.00' );
		await expect( box ).toContainText( '1.82%' );
		await box.getByRole( 'button', { name: 'Mark as reviewed' } ).click();
		await expect( box ).toContainText( 'Reviewed' );
		await box.getByRole( 'button', { name: 'Undo' } ).click();
		await expect( box.getByRole( 'button', { name: 'Mark as reviewed' } ) ).toBeVisible();
	} );
} );
