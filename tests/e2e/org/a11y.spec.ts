import type { Page } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from '../utils/debug-log';

// Org pain suite, accessibility (QUALITY §3): axe-core on each of our screens, failing on any violation of
// impact serious or critical. Moderate and minor ones are attached to the test's report, not failed on.
// axe-core is injected from node_modules (the dev image's copy), not through @axe-core/playwright.
// Only our part of the page is checked: #wpbody-content on our screen, and only the report's own root on
// the Margin report, since the rest of the Analytics shell is WooCommerce's.
const SCREEN = '/wp-admin/admin.php?page=performant-dropshipping-guard';
const SEED = 'wp eval-file wp-content/plugins/performant-dropshipping-guard/tests/fixtures/guard/seed.php';
const ORDER = 'wp eval-file wp-content/plugins/performant-dropshipping-guard/tests/fixtures/guard/order-box.php';
const AXE = require.resolve( 'axe-core/axe.min.js' );
const TAGS = [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa' ];
const FAIL_ON = [ 'serious', 'critical' ];
const WRAPPER = [ '#wpbody-content' ];

type Violation = { id: string; impact: string | null; help: string; nodes: string[] };

async function axeViolations( page: Page, include: string[] ): Promise< Violation[] > {
	await page.addScriptTag( { path: AXE } );
	return page.evaluate( async ( { tags, selectors } ) => {
		// @ts-expect-error axe is the global the injected script defines.
		const results = await window.axe.run( { include: selectors.map( ( s: string ) => [ s ] ) }, { runOnly: { type: 'tag', values: tags } } );
		return results.violations.map( ( v: { id: string; impact: string | null; help: string; nodes: { target: string[] }[] } ) => ( {
			id: v.id,
			impact: v.impact,
			help: v.help,
			nodes: v.nodes.map( ( node ) => node.target.join( ' ' ) ),
		} ) );
	}, { tags: TAGS, selectors: include } );
}

async function expectAccessible( page: Page, name: string, include: string[] = WRAPPER ): Promise< void > {
	const violations = await axeViolations( page, include );
	await test.info().attach( `axe-${ name }`, { body: JSON.stringify( violations, null, '\t' ), contentType: 'application/json' } );
	const blocking = violations.filter( ( v ) => FAIL_ON.includes( v.impact ?? '' ) );
	expect( blocking, `serious or critical axe violations on ${ name }` ).toEqual( [] );
}

/** The seeded order's own creation day (site time), so no test reads the real clock. */
function orderDay( id: string ): string {
	expect( id ).toMatch( /^\d+$/ );
	return testsCli( `wp eval 'echo wc_get_order( ${ id } )->get_date_created()->date( "Y-m-d" );'` ).trim();
}

function shift( date: string, days: number ): string {
	const d = new Date( `${ date }T00:00:00Z` );
	d.setUTCDate( d.getUTCDate() + days );
	return d.toISOString().slice( 0, 10 );
}

test.describe( 'Org pain suite: accessibility', () => {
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

	test( 'the Products tab, with a flagged product', async ( { page } ) => {
		// Saving the seeded products starts a check of its own; the button is disabled until it ends.
		const button = page.getByRole( 'button', { name: 'Check all products' } ).first();
		await expect( async () => {
			await page.goto( SCREEN );
			await expect( button ).toBeEnabled( { timeout: 2_000 } );
		} ).toPass( { timeout: 60_000 } );
		await button.click();

		const rows = page.locator( 'table.wp-list-table tbody td.column-product' );
		await expect( async () => {
			await page.goto( SCREEN );
			await expect( page.locator( '[data-perfguard-progress]' ) ).toHaveCount( 0 );
			await expect( rows.first() ).toBeVisible( { timeout: 2_000 } );
		} ).toPass( { timeout: 120_000 } );
		await expectAccessible( page, 'products' );
	} );

	test( 'the Orders tab, with an order waiting for review', async ( { page } ) => {
		await page.goto( `${ SCREEN }&tab=orders` );
		await expect( page.locator( 'table.wp-list-table tbody tr', { hasText: `#${ id }` } ) ).toBeVisible();
		await expectAccessible( page, 'orders' );
	} );

	test( 'the Settings tab', async ( { page } ) => {
		await page.goto( `${ SCREEN }&tab=settings` );
		await expect( page.getByRole( 'button', { name: 'Save changes' } ) ).toBeVisible();
		await expectAccessible( page, 'settings' );
	} );

	test( 'the Margin report, with a checked order in range', async ( { page } ) => {
		const day = orderDay( id );
		const q = `period=custom&compare=previous_year&after=${ shift( day, -1 ) }&before=${ shift( day, 1 ) }`;
		await page.goto( `/wp-admin/admin.php?page=wc-admin&path=%2Fanalytics%2Fperfguard-margin&${ q }` );
		await expect( page.locator( '.perfguard-analytics' ) ).toContainText( 'Margin by day', { timeout: 30_000 } );
		await expectAccessible( page, 'margin-report', [ '.perfguard-analytics' ] );
	} );
} );
