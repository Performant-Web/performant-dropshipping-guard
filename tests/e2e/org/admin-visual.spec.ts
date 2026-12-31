import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli, wpCli } from '../utils/debug-log';

// Org pain suite, admin visual (QUALITY §3, design-guidance 12): our three tabs, left-to-right and
// right-to-left, after a full check of the guard lab so each tab shows rows and the status header is red.
// The baselines are committed under tests/e2e/admin-visual.spec.ts-snapshots/ and made by the visual-baselines
// workflow (the update-baselines label); CI compares them only in the dev image.
const SCREEN = '/wp-admin/admin.php?page=performant-dropshipping-guard';
const TABS = [
	{ name: 'products', query: '' },
	{ name: 'orders', query: '&tab=orders' },
	{ name: 'settings', query: '&tab=settings' },
];
const DIRECTIONS = [ 'ltr', 'rtl' ] as const;
const SEED = 'wp eval-file wp-content/plugins/performant-dropshipping-guard/tests/fixtures/guard/seed.php';
const ORDER = 'wp eval-file wp-content/plugins/performant-dropshipping-guard/tests/fixtures/guard/order-box.php';
const RTL_FIXTURE = 'wp-content/plugins/performant-dropshipping-guard/tests/e2e/fixtures/rtl.php';
const MU_DIR = 'wp-content/mu-plugins';
const RTL_PLUGIN = `${ MU_DIR }/perfguard-rtl.php`;
// Pixels that change from run to run: the diagnostics block (built only on request, masked in case it
// is open), the order number (the lab's IDs differ on each run), the order and reviewed date columns,
// and the progress line, which shows "0 of 0" for as long as the CLI check's job record lingers, so
// its presence is timing, not the screen. The admin menu is masked too: WooCommerce's badges on it
// (setup tasks, processing orders, payments) count things that are not ours and change between runs.
const DYNAMIC = [ '#adminmenu', '.perfguard-diagnostics', 'td.column-order', 'td.column-date', 'td.column-reviewed', '[data-perfguard-progress]' ];

/** The mu-plugins folder's listing, or 'absent' when the folder does not exist yet. */
function muPlugins(): string {
	return testsCli( `if [ -d ${ MU_DIR } ]; then ls -A ${ MU_DIR }; else echo absent; fi` ).trim();
}

test.describe( 'Org pain suite: admin visual', () => {
	test.describe.configure( { timeout: 180_000 } );
	let orderId = '';
	let timezone = { timezone_string: '', gmt_offset: '' };
	let muBefore = '';

	test.beforeAll( () => {
		muBefore = muPlugins();
		// Dates in the screenshots are site time: UTC keeps them the same on every run's clock.
		timezone = {
			timezone_string: wpCli( 'option get timezone_string' ).trim(),
			gmt_offset: wpCli( 'option get gmt_offset' ).trim(),
		};
		wpCli( 'option update timezone_string UTC' );
		wpCli( 'option update gmt_offset 0' );

		testsCli( SEED + ' up' );
		[ orderId ] = testsCli( ORDER + ' up' ).trim().split( ' ' );
		// A full check: the below-cost product and order make the status header red.
		wpCli( 'performant-guard check' );

		testsCli( `mkdir -p ${ MU_DIR } && cp ${ RTL_FIXTURE } ${ RTL_PLUGIN }` );
	} );

	test.afterAll( () => {
		// rmdir only removes an empty folder, so a folder that had other plugins in it is kept.
		testsCli( `rm -f ${ RTL_PLUGIN }` + ( muBefore === 'absent' ? ` && rmdir ${ MU_DIR } 2>/dev/null || true` : '' ) );
		wpCli( `option update timezone_string '${ timezone.timezone_string }'` );
		wpCli( `option update gmt_offset '${ timezone.gmt_offset }'` );
		testsCli( ORDER + ' down' );
		testsCli( SEED + ' down' );

		// Nothing of the run is left: the mu-plugins folder and the timezone are as they were.
		expect( muPlugins(), 'mu-plugins as before the run' ).toBe( muBefore );
		expect( wpCli( 'option get timezone_string' ).trim(), 'timezone_string as before' ).toBe( timezone.timezone_string );
		expect( wpCli( 'option get gmt_offset' ).trim(), 'gmt_offset as before' ).toBe( timezone.gmt_offset );
	} );

	for ( const tab of TABS ) {
		for ( const dir of DIRECTIONS ) {
			test( `the ${ tab.name } tab, ${ dir }`, async ( { page } ) => {
				const rtl = dir === 'rtl' ? '&perfguard_rtl=1' : '';
				const response = await page.goto( `${ SCREEN }${ tab.query }${ rtl }` );
				expect( response?.status(), 'our screen loads' ).toBe( 200 );

				// The direction is the one under test: LTR has no dir attribute on <html>, RTL has dir="rtl".
				expect( ( await page.locator( 'html' ).getAttribute( 'dir' ) ) ?? 'ltr', 'the page direction' ).toBe( dir );
				await expect( page.locator( '[data-perfguard-notice].notice-error' ), 'the status header is red' ).toBeVisible();

				if ( tab.name === 'products' ) {
					await expect( page.locator( 'table.wp-list-table tbody td.column-product' ).first() ).toBeVisible();
				} else if ( tab.name === 'orders' ) {
					await expect( page.locator( 'table.wp-list-table tbody tr', { hasText: new RegExp( `#${ orderId }(?!\\d)` ) } ) ).toBeVisible();
				} else {
					await expect( page.getByRole( 'button', { name: 'Save changes' } ) ).toBeVisible();
				}

				await expect( page ).toHaveScreenshot( `${ tab.name }-${ dir }.png`, {
					fullPage: true,
					animations: 'disabled',
					mask: DYNAMIC.map( ( selector ) => page.locator( selector ) ),
				} );
			} );
		}
	}
} );
