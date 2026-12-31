import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

const ORDER = 'wp eval-file wp-content/plugins/performant-dropshipping-guard/tests/fixtures/guard/order-box.php';
const SEED = 'wp eval-file wp-content/plugins/performant-dropshipping-guard/tests/fixtures/guard/seed.php';

test.describe( 'List columns', () => {
	test.describe.configure( { timeout: 180_000 } );

	test.beforeAll( () => {
		testsCli( `${ SEED } up` );
	} );

	test.afterAll( () => {
		testsCli( `${ ORDER } down` );
		testsCli( `${ SEED } down` );
	} );

	test( 'the products list shows and sorts by Margin', async ( { page } ) => {
		// Seeding starts a check; wait until the results are stored.
		const first = page.locator( 'table.wp-list-table tbody tr' ).first();
		await expect( async () => {
			await page.goto( '/wp-admin/edit.php?post_type=product&orderby=perfguard_margin&order=asc' );
			await expect( first ).toContainText( 'Free sample', { timeout: 2_000 } );
			await expect( page.locator( 'th#perfguard_margin' ) ).toBeVisible( { timeout: 2_000 } );
			const rows = page.locator( 'table.wp-list-table tbody tr' );
			await expect( rows.filter( { hasText: 'Below cost tee' } ).locator( 'td.perfguard_margin' ) ).toContainText( 'Below cost', { timeout: 2_000 } );
		} ).toPass( { timeout: 90_000 } );
	} );

	test( 'the orders list shows Margin for a checked lab order', async ( { page } ) => {
		const [ id ] = testsCli( `${ ORDER } up` ).trim().split( ' ' );
		await page.goto( '/wp-admin/admin.php?page=wc-orders' );
		await expect( page.locator( 'th#perfguard_margin' ) ).toBeVisible();
		const cell = page.locator( 'table.wp-list-table tbody tr' ).filter( { has: page.locator( `a[href*="${ id }"]` ) } ).locator( 'td.perfguard_margin' ).first();
		await expect( cell ).toContainText( 'Sold below cost' );
		await expect( cell ).toContainText( '1.82%' );
	} );
} );
