import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

const SEED = 'wp eval-file wp-content/plugins/performant-dropshipping-guard/tests/fixtures/guard/seed.php';
const ORDER = 'wp eval-file wp-content/plugins/performant-dropshipping-guard/tests/fixtures/guard/order-box.php';

/** The seeded order's own creation day (site time): the range is built from it, never from the real clock. */
function orderDay( id: string ): string {
	expect( id ).toMatch( /^\d+$/ );
	return testsCli( `wp eval 'echo wc_get_order( ${ id } )->get_date_created()->date( "Y-m-d" );'` ).trim();
}

function shift( date: string, days: number ): string {
	const d = new Date( `${ date }T00:00:00Z` );
	d.setUTCDate( d.getUTCDate() + days );
	return d.toISOString().slice( 0, 10 );
}

test.describe( 'Analytics margin report', () => {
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

	function url( after: string, before: string ): string {
		const q = `period=custom&compare=previous_year&after=${ after }&before=${ before }`;
		return `/wp-admin/admin.php?page=wc-admin&path=%2Fanalytics%2Fperfguard-margin&${ q }`;
	}

	test( 'shows the route figures for a range with checked orders, and none for an empty one', async ( { page, requestUtils } ) => {
		const created = orderDay( id );
		const after = shift( created, -1 );
		const before = shift( created, 1 );
		const report = await requestUtils.rest( { path: '/performant-guard/v1/report', params: { after, before } } );
		expect( report.totals.checked ).toBeGreaterThan( 0 );

		await page.goto( url( after, before ) );
		const main = page.locator( '.perfguard-analytics' );
		await expect( main ).toContainText( 'Margin by day', { timeout: 30_000 } );
		await expect( main ).toContainText( report.totals.revenue );
		await expect( main ).toContainText( report.totals.cost );
		await expect( main ).toContainText( report.totals.margin );
		await expect( main ).toContainText( `${ report.totals.margin_pct }%` );
		await expect( page.getByRole( 'heading', { name: 'Margin' } ).first() ).toBeVisible();

		const figures = page.locator( '.perfguard-summary li' );
		await expect( figures.locator( 'span' ) ).toHaveText( [ 'Checked orders', 'Flagged orders', 'Revenue', 'Cost', 'Margin', 'Margin %' ] );
		await expect( figures.nth( 0 ).locator( 'strong' ) ).toHaveText( String( report.totals.checked ) );
		await expect( figures.nth( 1 ).locator( 'strong' ) ).toHaveText( String( report.totals.flagged ) );
		await expect( figures.nth( 2 ).locator( 'strong' ) ).toContainText( report.totals.revenue );
		await expect( figures.nth( 3 ).locator( 'strong' ) ).toContainText( report.totals.cost );
		await expect( figures.nth( 4 ).locator( 'strong' ) ).toContainText( report.totals.margin );
		await expect( figures.nth( 5 ).locator( 'strong' ) ).toContainText( `${ report.totals.margin_pct }%` );

		// At 600 px the six figures wrap onto more rows; without wrapping they overflow the report sideways.
		await page.setViewportSize( { width: 600, height: 900 } );
		await expect( figures ).toHaveCount( 6 );
		await expect( figures.nth( 5 ) ).toBeVisible();
		const overflow = await main.evaluate( ( el ) => el.scrollWidth - el.clientWidth );
		expect( overflow ).toBeLessThanOrEqual( 0 );

		await page.goto( url( '2001-01-01', '2001-01-07' ) );
		await expect( page.locator( '.perfguard-analytics' ) ).toContainText( 'No checked order in this range.', { timeout: 30_000 } );
	} );
} );
