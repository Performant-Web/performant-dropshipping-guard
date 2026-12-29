import { test, expect, type Page } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, ourLogLines, readDebugLog, testsCli } from './utils/debug-log';

// Conflict run (SPEC §11 "Runs alongside", §12 Must never 7, #184): with ALD, AliNext and Cost of Goods for
// WooCommerce active, our main flow logs nothing, gives the lab the same results, never reads or writes their
// options or meta (query log by caller, tests/e2e/fixtures/conflict-query-log.php) and takes a product's cost
// from WooCommerce's Cost of goods only. Each plugin is pinned to the version wordpress.org served on the day
// of the PR. A failed download fails the spec, naming the plugin: it never skips.
const PLUGINS = [
	{ slug: 'woo-alidropship', name: 'ALD (woo-alidropship)', version: '2.2.9' },
	{ slug: 'ali2woo-lite', name: 'AliNext (ali2woo-lite)', version: '3.7.8' },
	{ slug: 'cost-of-goods-for-woocommerce', name: 'Cost of Goods for WooCommerce', version: '4.2.6' },
];

// Their option and meta key prefixes, read from each plugin's source at the versions above.
const THEIR_KEYS: Record< string, string[] > = {
	'woo-alidropship': [ '_vi_wad_', 'vi_wad_', 'wooaliexpressdropship', 'viwad_', 'villatheme', 'ald_' ],
	'ali2woo-lite': [ '_a2w_', 'a2wl_', '_aliexpress_' ],
	// Its own product cost is the meta key _alg_wc_cog_cost; its settings are alg_wc_cog_* options.
	'cost-of-goods-for-woocommerce': [ '_alg_wc_', 'alg_wc_' ],
};

const FIXTURES = 'wp eval-file wp-content/plugins/performant-dropshipping-guard/tests/fixtures/guard/';
const SEED = `${ FIXTURES }seed.php`;
const SCREEN = '/wp-admin/admin.php?page=performant-dropshipping-guard';
const SETTINGS_PATH = '/performant-guard/v1/settings';
const MU_PLUGIN = 'wp-content/mu-plugins/perfguard-conflict-query-log.php';
const QUERY_LOG = 'wp-content/perfguard-conflict-queries.jsonl';
const COG_SKU = 'GUARD-CONFLICT-COG'; // The lab's prefix, so its teardown removes it too.

type Installed = Record< string, { status: string; version: string } >;

const THEIR_SLUGS = PLUGINS.map( ( p ) => p.slug ).join( ',' );

/**
 * The three plugins' status and version. Read with the three skipped: with one of them loaded, WP-CLI's
 * `plugin list` and `plugin get` print nothing (exit 0). Skipping them changes neither value.
 */
function installedPlugins(): Installed {
	const json = testsCli( `wp plugin list --skip-plugins=${ THEIR_SLUGS } --fields=name,status,version --format=json` );
	const out: Installed = {};
	for ( const row of JSON.parse( json.trim() || '[]' ) as { name: string; status: string; version: string }[] ) {
		if ( PLUGINS.some( ( p ) => p.slug === row.name ) ) {
			out[ row.name ] = { status: row.status, version: row.version };
		}
	}
	return out;
}

/**
 * Install the pinned version. wordpress.org has no versioned zip for some releases (woo-alidropship 2.2.9 and
 * ali2woo-lite 3.7.8 answer 404 on the day of the PR, though each is the current release), so the latest is
 * the fallback; the version that ran is written to the test's annotations. A copy already installed, as in
 * the sandbox whose site has no internet, is used as it is.
 */
function install( plugin: ( typeof PLUGINS )[ number ] ): string {
	if ( installedPlugins()[ plugin.slug ] ) {
		return installedPlugins()[ plugin.slug ].version;
	}
	let out = testsCli( `wp plugin install ${ plugin.slug } --version=${ plugin.version } 2>&1 || true` );
	if ( ! installedPlugins()[ plugin.slug ] ) {
		out += testsCli( `wp plugin install ${ plugin.slug } 2>&1 || true` );
	}
	const installed = installedPlugins()[ plugin.slug ];
	expect( installed, `${ plugin.name } could not be installed from wordpress.org:\n${ out }` ).toBeDefined();
	return installed.version;
}

/** WP-CLI's last line of output, stderr merged. */
function wpLast( command: string ): string {
	const lines = testsCli( `${ command } 2>&1 || true` ).trim().split( '\n' );
	return lines[ lines.length - 1 ].trim();
}

/** Every product's and variation's _perfguard_status, by ID. */
function productStatuses(): Record< string, string > {
	return JSON.parse(
		wpLast(
			`wp eval 'global $wpdb; $out = array(); foreach ( $wpdb->get_results( "SELECT m.post_id, m.meta_value FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = \\"_perfguard_status\\" AND p.post_type IN (\\"product\\", \\"product_variation\\")" ) as $r ) { $out[ $r->post_id ] = $r->meta_value; } echo wp_json_encode( (object) $out );'`
		)
	);
}

// The seed starts a check of its own: wait for it to end, then run a full check (as accuracy-counts.spec.ts).
// Action Scheduler's async runner starts at most once a minute, so each wait also runs our due actions
// through WP-CLI, with the three plugins loaded as in any request.
async function runFullCheck( page: Page ): Promise< void > {
	const button = page.getByRole( 'button', { name: 'Check all products' } ).first();
	await expect( async () => {
		runOurActions();
		await page.goto( `${ SCREEN }&tab=products` );
		await expect( button ).toBeEnabled( { timeout: 2_000 } );
	} ).toPass( { timeout: 120_000 } );
	await button.click();
	await expect( async () => {
		runOurActions();
		await page.goto( `${ SCREEN }&tab=products` );
		await expect( page.locator( '[data-perfguard-progress]' ) ).toHaveCount( 0 );
	} ).toPass( { timeout: 120_000 } );
}

function runOurActions(): void {
	testsCli( 'wp action-scheduler run --group=perfguard 2>&1 || true; wp cron event run --due-now 2>&1 || true' );
}

function ourQueries(): { sql: string; caller: string }[] {
	return testsCli( `cat ${ QUERY_LOG } 2>/dev/null || true` )
		.split( '\n' )
		.filter( ( line ) => line.trim() )
		.map( ( line ) => JSON.parse( line ) );
}

test.describe( 'Conflict: ALD, AliNext and Cost of Goods for WooCommerce active', () => {
	test.describe.configure( { mode: 'serial', timeout: 420_000 } );

	let before: Installed = {};
	let muDirExisted = true;
	let labStatuses: Record< string, string > = {};
	let orderId = 0;
	let cogProductId = 0;

	test.beforeAll( async ( { browser } ) => {
		test.setTimeout( 420_000 );
		before = installedPlugins();
		muDirExisted = testsCli( 'test -d wp-content/mu-plugins && echo yes || true' ).trim() === 'yes';
		for ( const plugin of PLUGINS ) {
			const version = install( plugin );
			test.info().annotations.push( { type: 'conflict plugin', description: `${ plugin.slug } ${ version } (pinned ${ plugin.version })` } );
			console.log( `conflict plugin: ${ plugin.slug } ${ version } (pinned ${ plugin.version })` );
		}

		// The lab's results before the three are active.
		testsCli( `${ SEED } up` );
		const page = await browser.newPage( { storageState: process.env.STORAGE_STATE_PATH } );
		await runFullCheck( page );
		await page.close();
		labStatuses = productStatuses();
		expect( Object.keys( labStatuses ).length, 'the lab was checked' ).toBeGreaterThan( 0 );

		const slugs = PLUGINS.map( ( p ) => p.slug ).join( ' ' );
		const activated = testsCli( `wp plugin activate ${ slugs } 2>&1 || true` );
		for ( const plugin of PLUGINS ) {
			expect( installedPlugins()[ plugin.slug ]?.status, `${ plugin.name } could not be activated:\n${ activated }` ).toBe( 'active' );
		}
		testsCli(
			`mkdir -p wp-content/mu-plugins && cp wp-content/plugins/performant-dropshipping-guard/tests/e2e/fixtures/conflict-query-log.php ${ MU_PLUGIN } && rm -f ${ QUERY_LOG }`
		);
		clearDebugLog();
	} );

	test.afterAll( async ( { requestUtils } ) => {
		testsCli( `rm -f ${ MU_PLUGIN } ${ QUERY_LOG }` );
		if ( ! muDirExisted ) {
			testsCli( 'rmdir wp-content/mu-plugins 2>/dev/null || true' );
		}
		testsCli( `wp plugin deactivate ${ PLUGINS.map( ( p ) => p.slug ).join( ' ' ) } --skip-plugins=${ THEIR_SLUGS } 2>&1 || true` );
		for ( const plugin of PLUGINS ) {
			if ( ! before[ plugin.slug ] ) {
				testsCli( `wp plugin delete ${ plugin.slug } 2>&1 || true` );
			} else if ( before[ plugin.slug ].status === 'active' ) {
				testsCli( `wp plugin activate ${ plugin.slug } 2>&1 || true` );
			}
		}
		if ( orderId ) {
			testsCli( `wp eval '$o = wc_get_order( ${ orderId } ); if ( $o ) { $o->delete( true ); }'` );
		}
		testsCli( `${ SEED } down` );
		await requestUtils.rest( { method: 'POST', path: SETTINGS_PATH, data: { extra_rules: [], rates: {}, ship_in: false, fees_in: false, columns: true } } );
	} );

	test( 'the main flow logs nothing of ours and gives the lab the same results', async ( { page } ) => {
		// A product whose Cost of Goods for WooCommerce cost (60, below the price) differs from WooCommerce's (30).
		cogProductId = Number(
			wpLast(
				`wp eval '$p = new WC_Product_Simple(); $p->set_name( "Conflict COG tee" ); $p->set_sku( "${ COG_SKU }" ); $p->set_status( "publish" ); $p->set_regular_price( "50.00" ); $p->set_cogs_value( 30.0 ); $id = $p->save(); update_post_meta( $id, "_alg_wc_cog_cost", "60" ); echo $id;'`
			).trim()
		);
		expect( cogProductId ).toBeGreaterThan( 0 );

		await runFullCheck( page );
		const after = productStatuses();
		for ( const [ id, status ] of Object.entries( labStatuses ) ) {
			expect( after[ id ], `product ${ id }'s _perfguard_status` ).toBe( status );
		}

		// An order moved to Processing is checked.
		orderId = Number(
			wpLast(
				`wp eval '$o = wc_create_order( array( "status" => "pending" ) ); $o->add_product( wc_get_product( ${ cogProductId } ), 1 ); $o->calculate_totals(); $o->save(); $o->update_status( "processing" ); echo $o->get_id();'`
			).trim()
		);
		const orderStatus = wpLast( `wp eval 'echo "status:" . wc_get_order( ${ orderId } )->get_meta( "_perfguard_status" );'` ).replace( /^status:/, '' );
		expect( orderStatus, 'the order moved to Processing was checked' ).not.toBe( '' );

		for ( const tab of [ 'products', 'orders', 'settings' ] ) {
			const response = await page.goto( `${ SCREEN }&tab=${ tab }` );
			expect( response?.status(), `the ${ tab } tab loads` ).toBe( 200 );
			await expect( page.locator( '#wpbody-content' ) ).toBeVisible();
			await expect( page.getByText( 'There has been a critical error' ) ).toHaveCount( 0 );
		}
		await page.getByRole( 'button', { name: 'Save changes' } ).click();
		await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();

		expect( ourLogLines( readDebugLog() ), 'debug.log lines from our files' ).toEqual( [] );
	} );

	test( 'no query of ours reads or writes their options or meta', () => {
		const queries = ourQueries();
		expect( queries.length, 'the query log saw our queries' ).toBeGreaterThan( 0 );
		const hits: string[] = [];
		for ( const [ slug, prefixes ] of Object.entries( THEIR_KEYS ) ) {
			for ( const query of queries ) {
				const prefix = prefixes.find( ( p ) => query.sql.includes( p ) );
				if ( prefix ) {
					hits.push( `${ slug } (${ prefix }): ${ query.sql.slice( 0, 300 ) }\n  from ${ query.caller }` );
				}
			}
		}
		expect( hits, 'our queries touching another plugin\'s data (Must never 7)' ).toEqual( [] );
	} );

	test( 'a product is checked against WooCommerce\'s Cost of goods, not Cost of Goods for WooCommerce\'s', () => {
		const result = JSON.parse(
			wpLast( `wp eval '$p = wc_get_product( ${ cogProductId } ); echo wp_json_encode( array( "status" => $p->get_meta( "_perfguard_status" ), "margin" => $p->get_meta( "_perfguard_margin_pct" ), "theirs" => get_post_meta( $p->get_id(), "_alg_wc_cog_cost", true ) ) );'` )
		);
		expect( result.theirs, 'their cost is still set, and differs' ).toBe( '60' );
		// 50 against WooCommerce's 30 is a 40% margin, "ok"; against their 60 it would be "below_cost".
		expect( result.status ).toBe( 'ok' );
		// The fixture always has a price and a cost, so the margin is never legitimately empty.
		expect( result.margin, 'margin must be set for a product with a price and a cost' ).not.toBe( '' );
		expect( Number( result.margin ) ).toBeCloseTo( 40, 0 );
	} );
} );
