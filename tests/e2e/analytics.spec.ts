import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

const SEED = 'wp eval-file wp-content/plugins/performant-dropshipping-guard/tests/fixtures/guard/seed.php';
const ORDER = 'wp eval-file wp-content/plugins/performant-dropshipping-guard/tests/fixtures/guard/order-box.php';

function day( offset: number ): string {
	const d = new Date( Date.now() + offset * 86_400_000 );
	return d.toISOString().slice( 0, 10 );
}

test.describe( 'Analytics margin report', () => {
	test.describe.configure( { timeout: 180_000 } );

	test.beforeAll( () => {
		testsCli( `${ SEED } up` );
		testsCli( `${ ORDER } up` );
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
		const after = day( -2 );
		const before = day( 1 );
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

		await page.goto( url( '2001-01-01', '2001-01-07' ) );
		await expect( page.locator( '.perfguard-analytics' ) ).toContainText( 'No checked order in this range.', { timeout: 30_000 } );
	} );
} );
