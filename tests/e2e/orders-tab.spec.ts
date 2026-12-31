import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

const SEED = 'wp eval-file wp-content/plugins/performant-dropshipping-guard/tests/fixtures/guard/seed.php';
const ORDER = 'wp eval-file wp-content/plugins/performant-dropshipping-guard/tests/fixtures/guard/order-box.php';

test.describe( 'Orders tab', () => {
	test.describe.configure( { timeout: 180_000 } );
	let id = '';

	test.beforeAll( () => {
		testsCli( `${ SEED } up` );
		[ id ] = testsCli( `${ ORDER } up` ).trim().split( ' ' );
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

	const STACKED: Record< string, string[] > = {
		products: [ 'status', 'cost', 'margin' ],
		orders: [ 'status', 'date' ],
	};

	for ( const [ tab, columns ] of Object.entries( STACKED ) ) {
		test( `${ tab } cells show their column name, and dates wrap between words only`, async ( { page } ) => {
			await page.goto( `/wp-admin/admin.php?page=performant-dropshipping-guard&tab=${ tab }` );
			for ( const col of columns ) {
				const cell = page.locator( `table.wp-list-table tbody td.column-${ col }` ).first();
				await expect( cell ).toBeVisible();
				const header = normalise( await page.locator( `table.wp-list-table thead th.column-${ col }` ).first().textContent() );
				expect( await cell.getAttribute( 'data-colname' ), `${ col } data-colname` ).toBe( header );
				const label = await cell.evaluate( ( el ) => getComputedStyle( el, '::before' ).content );
				expect( label, `${ col } ::before` ).toContain( header );
			}
			if ( tab === 'orders' ) {
				const date = page.locator( 'table.wp-list-table tbody td.column-date' ).first();
				const wrap = await date.evaluate( ( el ) => {
					const style = getComputedStyle( el );
					return [ style.wordBreak, style.overflowWrap ];
				} );
				expect( wrap ).toEqual( [ 'normal', 'normal' ] );
			}
		} );
	}
} );

test.describe( 'Tables at 1280 px', () => {
	test.use( { viewport: { width: 1280, height: 800 } } );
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
		test( `${ tab } status cell adds no label at wide widths`, async ( { page } ) => {
			await page.goto( `/wp-admin/admin.php?page=performant-dropshipping-guard&tab=${ tab }` );
			const cell = page.locator( 'table.wp-list-table tbody td.column-status' ).first();
			await expect( cell ).toBeVisible();
			const label = await cell.evaluate( ( el ) => getComputedStyle( el, '::before' ).content );
			expect( [ 'none', '', '""' ] ).toContain( label );
		} );
	}
} );

function normalise( text: string | null ): string {
	return ( text ?? '' ).replace( /\s+/g, ' ' ).trim();
}
