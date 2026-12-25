import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

const SEED = 'wp eval-file wp-content/plugins/performant-dropshipping-guard/tests/fixtures/guard/seed.php';
const ORDER = 'wp eval-file wp-content/plugins/performant-dropshipping-guard/tests/fixtures/guard/order-box.php';

test.describe( 'Orders tab', () => {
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

	test( 'lists the flagged order, and links to it', async ( { page } ) => {
		const base = '/wp-admin/admin.php?page=performant-dropshipping-guard&tab=orders';
		await page.goto( base );
		const row = page.locator( 'table.wp-list-table tbody tr', { hasText: `#${ id }` } );
		await expect( row ).toContainText( 'Sold below cost' );
		await expect( row ).toContainText( '1.82%' );

		await page.goto( `${ base }&view=reviewed` );
		await expect( page.locator( 'table.wp-list-table' ) ).toContainText( 'Nothing here.' );

		await page.goto( base );
		await row.getByRole( 'link', { name: `#${ id }` } ).click();
		await expect( page.locator( '#perfguard-margin' ) ).toBeVisible();
	} );
} );

test.describe( 'Tables at 390 px', () => {
	test.use( { viewport: { width: 390, height: 800 } } );
	test.describe.configure( { timeout: 180_000 } );

	test.beforeAll( () => {
		testsCli( `${ SEED } up` );
		testsCli( `${ ORDER } up` );
	} );

	test.afterAll( () => {
		testsCli( `${ ORDER } down` );
		testsCli( `${ SEED } down` );
	} );

	for ( const tab of [ 'products', 'orders' ] ) {
		test( `${ tab } cells show their column name`, async ( { page } ) => {
			await page.goto( `/wp-admin/admin.php?page=performant-dropshipping-guard&tab=${ tab }` );
			const cell = page.locator( 'table.wp-list-table tbody td.column-status' ).first();
			await expect( cell ).toBeVisible();
			const label = await cell.evaluate( ( el ) => getComputedStyle( el, '::before' ).content );
			expect( label ).toContain( 'Status' );
		} );
	}
} );
