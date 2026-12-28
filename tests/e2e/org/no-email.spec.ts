import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { mailCalls, mailLogger, runDueCron, testsCli, wpCli } from '../utils/debug-log';
import { mainFlow, setPluginStatus } from '../utils/main-flow';

// Org pain suite, no-email (QUALITY §3, STANDARDS §1, SPEC §7): through activation, the main flow, a
// settings save, an order moved to Processing that is flagged below cost, and a due cron run, no
// wp_mail() call has our files on its stack. SPEC names no email, so any such call fails. The test-only
// mu-plugin tests/e2e/fixtures/mail-logger.php notes each call and short-circuits it.
const OURS = 'plugins/performant-dropshipping-guard/';
const SEED = 'wp eval-file wp-content/plugins/performant-dropshipping-guard/tests/fixtures/guard/seed.php';
const ORDERS = 'wp eval-file wp-content/plugins/performant-dropshipping-guard/tests/fixtures/guard/accuracy-orders.php';
const SETTINGS = '/performant-guard/v1/settings';

test.describe( 'Org pain suite: no email', () => {
	test.describe.configure( { timeout: 300_000 } );

	test.beforeAll( () => {
		testsCli( `${ SEED } up` );
		mailLogger( 'on' );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		mailLogger( 'off' );
		await setPluginStatus( requestUtils, 'active' );
		testsCli( `${ ORDERS } down` );
		testsCli( `${ SEED } down` );
	} );

	test( 'activation, the main flow, a settings save, a Processing order and cron send no mail from our files', async ( { browser, page, admin, editor, requestUtils } ) => {
		await setPluginStatus( requestUtils, 'inactive' );
		mailCalls();

		await setPluginStatus( requestUtils, 'active' );
		await mainFlow( { browser, page, admin, editor, requestUtils } );

		await requestUtils.rest( { method: 'POST', path: SETTINGS, data: { min_margin: 25 } } );
		// The lab's orders are made the way an admin makes them: pending, then processing (GuardOrders.php).
		testsCli( `${ ORDERS } up` );
		runDueCron();

		// A probe from WP-CLI, not from our files: it shows the logger is live, so the empty list below means something.
		wpCli( 'eval "wp_mail(\'probe@example.test\', \'Probe\', \'Probe\');"' );

		const calls = mailCalls();
		console.table( calls.map( ( call ) => ( { subject: call.subject, ours: call.callers.some( ( file ) => file.startsWith( OURS ) ) } ) ) );
		expect( calls.some( ( call ) => call.subject === 'Probe' ), 'the logger saw the probe call' ).toBe( true );
		const ours = calls.filter( ( call ) => call.callers.some( ( file ) => file.startsWith( OURS ) ) );
		expect( ours, 'wp_mail() calls from our files (SPEC names no email)' ).toEqual( [] );
	} );
} );
