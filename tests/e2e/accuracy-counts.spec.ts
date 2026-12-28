import { test, expect, type Page } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

const FIXTURES = 'wp eval-file wp-content/plugins/performant-dropshipping-guard/tests/fixtures/guard/';
const SEED = `${ FIXTURES }seed.php`;
const ORDERS = `${ FIXTURES }accuracy-orders.php`;
const SCREEN = '/wp-admin/admin.php?page=performant-dropshipping-guard';

// Products, from the guard lab (SPEC §12), with prices excl. tax, minimum margin 20:
// below cost: "Free sample" (price 0, cost 5) and "Below cost tee" (20 vs 22);
// sale below cost: "Sale poster" (scheduled sale 15 vs cost 18; its price 30 is fine);
// under minimum: "Thin margin mug" (50 vs 45, margin 10%);
// no cost: "No cost cap";
// ok: "Good hoodie" (50 vs 30, 40%) and the variable product's three variations.
// Not counted: the draft, the trashed, the grouped and the external product, and the variable parent.
const PRODUCTS = {
	attention: 4,
	below_cost: 2,
	sale_below_cost: 1,
	under_min: 1,
	no_cost: 1,
	ok: 4,
};
// Published checked items: the six simple products above plus the three variations.
const CHECKED_ITEMS = 9;

// Orders, from the F3 worked examples (accuracy-orders.php):
// A "below cost" (line B below cost), B "under min", C "ok", D "ok" with a line without cost,
// E "below cost" (a line given free, cost 18), F "other currency" (EUR on a CAD store).
// Flagged and not reviewed: A, B and E.
const ORDER_VIEWS = {
	waiting: 3,
	below_cost: 2,
	under_min: 1,
	reviewed: 0,
	no_cost: 0,
	other_currency: 1,
};

const HEADER_PRODUCTS_BELOW_COST = '2 products are priced below cost.';

function count( text: string | null ): number {
	const match = /\((\d+)\)/.exec( text ?? '' );
	expect( match, `a count in "${ text }"` ).not.toBeNull();
	return Number( match?.[ 1 ] );
}

async function productViewCounts( page: Page ): Promise< Record< string, number > > {
	await page.goto( `${ SCREEN }&tab=products` );
	const out: Record< string, number > = {};
	for ( const key of Object.keys( PRODUCTS ) ) {
		// The header links to the same views, but without a count: only the tab's view links have one.
		const link = page.locator( `a[href*="tab=products"][href*="view=${ key }"]:has(span.count)` );
		out[ key ] = count( await link.first().textContent() );
	}
	return out;
}

async function orderViewCounts( page: Page ): Promise< Record< string, number > > {
	const out: Record< string, number > = {};
	for ( const key of Object.keys( ORDER_VIEWS ) ) {
		await page.goto( `${ SCREEN }&tab=orders&view=${ key }` );
		out[ key ] = count( await page.locator( 'ul.subsubsub a.current' ).first().textContent() );
	}
	return out;
}

// The products are saved by the seed, which starts a check of its own. Wait for it to end, then run a full check.
async function runFullCheck( page: Page ): Promise< void > {
	const button = page.getByRole( 'button', { name: 'Check all products' } ).first();
	await expect( async () => {
		await page.goto( `${ SCREEN }&tab=products` );
		await expect( button ).toBeEnabled( { timeout: 2_000 } );
	} ).toPass( { timeout: 60_000 } );
	await button.click();
	await expect( async () => {
		await page.goto( `${ SCREEN }&tab=products` );
		await expect( page.locator( '[data-perfguard-progress]' ) ).toHaveCount( 0 );
	} ).toPass( { timeout: 120_000 } );
}

test.describe( 'Accuracy: counts against the guard lab', () => {
	test.describe.configure( { timeout: 240_000 } );
	let orderIds: Record< string, number > = {};

	test.beforeAll( () => {
		testsCli( `${ SEED } up` );
		orderIds = JSON.parse( testsCli( `${ ORDERS } up` ).trim() );
	} );

	test.afterAll( () => {
		// Deleting the lab's orders also removes the review made in the last test.
		testsCli( `${ ORDERS } down` );
		testsCli( `${ SEED } down` );
	} );

	test( 'the header and the Products tab views show the lab counts', async ( { page } ) => {
		await runFullCheck( page );

		const header = page.locator( '[data-perfguard-notice]' );
		await page.goto( `${ SCREEN }&tab=products` );
		// The header shows only its first matching line (SPEC §8 F5); with these products that is the red one.
		await expect( header ).toContainText( HEADER_PRODUCTS_BELOW_COST );

		expect( await productViewCounts( page ) ).toEqual( PRODUCTS );
	} );

	test( 'the published checked items equal the sum of the Products tab statuses', async ( { page } ) => {
		// Not relying on the test above: after a retry the lab is seeded again, and only one item is checked inline.
		await runFullCheck( page );
		const published = Number(
			testsCli(
				"wp eval \"echo count( wc_get_products( array( 'status' => 'publish', 'type' => array( 'simple', 'variation' ), 'limit' => -1, 'return' => 'ids' ) ) );\""
			).trim()
		);
		expect( published ).toBe( CHECKED_ITEMS );
		const counts = await productViewCounts( page );
		const perStatus = counts.below_cost + counts.sale_below_cost + counts.under_min + counts.no_cost + counts.ok;
		expect( perStatus ).toBe( published );
	} );

	test( 'the Orders tab views show the lab counts, and Mark as reviewed moves them', async ( { page } ) => {
		expect( await orderViewCounts( page ) ).toEqual( ORDER_VIEWS );

		// Order A is flagged and not reviewed; open it from the Orders tab, as an admin would.
		await page.goto( `${ SCREEN }&tab=orders&view=waiting` );
		await page.getByRole( 'link', { name: `#${ orderIds[ 'A below cost' ] }` } ).click();
		const box = page.locator( '#perfguard-margin' );
		await box.getByRole( 'button', { name: 'Mark as reviewed' } ).click();
		await expect( box ).toContainText( 'Reviewed' );

		const after = await orderViewCounts( page );
		expect( after.waiting ).toBe( ORDER_VIEWS.waiting - 1 );
		expect( after.reviewed ).toBe( ORDER_VIEWS.reviewed + 1 );
	} );
} );
