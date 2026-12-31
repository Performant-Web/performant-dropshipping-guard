import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

const SEED = 'wp eval-file wp-content/plugins/performant-dropshipping-guard/tests/fixtures/guard/seed.php';
const ORDER = 'wp eval-file wp-content/plugins/performant-dropshipping-guard/tests/fixtures/guard/order-box.php';

/** The seeded order's own creation day (site time): the range is built from it, never from the real clock. */
function orderDay( id: string ): string {
	expect( id ).toMatch( /^\d+$/ );
	return testsCli( `wp eval 'echo wc_get_order( ${ id } )->get_date_created()->date( "Y-m-d" );'` ).trim();
}

interface Figures {
	checked: number;
	flagged: number;
	revenue: string;
	cost: string;
	margin: string;
	margin_pct: string | null;
	currency: string;
}

/**
 * The six figures of the margin report for a range, worked out from WooCommerce's own order data
 * (SPEC F3, F11) in a PHP snippet that uses no class of ours. The screen must match these, not only /report.
 */
function independentFigures( after: string, before: string ): Figures {
	const php = `
$tz = wp_timezone();
$from = ( new DateTimeImmutable( "${ after } 00:00:00", $tz ) )->getTimestamp();
$to = ( new DateTimeImmutable( "${ before } 00:00:00", $tz ) )->modify( "+1 day" )->getTimestamp() - 1;
$d = wc_get_price_decimals();
$cur = get_option( "woocommerce_currency" );
$opt = get_option( "perfguard_settings", array() );
$min = isset( $opt["min_margin"] ) && "" !== $opt["min_margin"] ? (float) $opt["min_margin"] : null;
$orders = wc_get_orders( array( "type" => "shop_order", "status" => array( "processing", "on-hold", "completed" ), "limit" => -1, "date_created" => $from . "..." . $to ) );
$n = array( "checked" => 0, "flagged" => 0, "revenue" => 0.0, "cost" => 0.0, "margin" => 0.0 );
foreach ( $orders as $o ) {
	$r = 0.0; $c = 0.0; $costed = false;
	foreach ( $o->get_items() as $item ) {
		if ( ! $item instanceof WC_Order_Item_Product || 0.0 === (float) $item->get_cogs_value() ) { continue; }
		$costed = true; $r += (float) $item->get_total(); $c += (float) $item->get_cogs_value();
	}
	if ( ! $costed || $o->get_currency() !== $cur ) { continue; }
	$rev = round( $r, $d, PHP_ROUND_HALF_UP ); $cost = round( $c, $d, PHP_ROUND_HALF_UP ); $mar = round( $rev - $cost, $d, PHP_ROUND_HALF_UP );
	$pct = 0.0 === $rev ? null : round( $mar / $rev * 100, 2, PHP_ROUND_HALF_UP );
	$flag = $mar < 0 || ( null !== $min && null !== $pct && $pct < $min );
	$n["checked"]++; $n["flagged"] += $flag ? 1 : 0;
	$n["revenue"] += $rev; $n["cost"] += $cost; $n["margin"] += $mar;
}
$rev = round( $n["revenue"], $d, PHP_ROUND_HALF_UP ); $mar = round( $n["margin"], $d, PHP_ROUND_HALF_UP );
echo wp_json_encode( array(
	"checked" => $n["checked"], "flagged" => $n["flagged"], "currency" => $cur,
	"revenue" => number_format( $rev, $d, ".", "" ),
	"cost" => number_format( round( $n["cost"], $d, PHP_ROUND_HALF_UP ), $d, ".", "" ),
	"margin" => number_format( $mar, $d, ".", "" ),
	"margin_pct" => 0.0 === $rev ? null : number_format( round( $mar / $rev * 100, 2, PHP_ROUND_HALF_UP ), 2, ".", "" ),
) );
`;
	return JSON.parse( testsCli( `wp eval '${ php }'` ) );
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
		[ id ] = testsCli( `${ ORDER } up` ).trim().split( ' ' );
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

		// The same six figures against WooCommerce's own data: a bug shared by the route and the screen fails here.
		const expected = independentFigures( after, before );
		expect( expected.checked ).toBeGreaterThan( 0 );
		await expect( figures.nth( 0 ).locator( 'strong' ) ).toHaveText( String( expected.checked ) );
		await expect( figures.nth( 1 ).locator( 'strong' ) ).toHaveText( String( expected.flagged ) );
		await expect( figures.nth( 2 ).locator( 'strong' ) ).toHaveText( `${ expected.revenue } ${ expected.currency }` );
		await expect( figures.nth( 3 ).locator( 'strong' ) ).toHaveText( `${ expected.cost } ${ expected.currency }` );
		await expect( figures.nth( 4 ).locator( 'strong' ) ).toHaveText( `${ expected.margin } ${ expected.currency }` );
		await expect( figures.nth( 5 ).locator( 'strong' ) ).toHaveText( `${ expected.margin_pct }%` );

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
