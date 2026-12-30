import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

const SEED = 'wp eval-file wp-content/plugins/performant-dropshipping-guard/tests/fixtures/guard/seed.php';
const ORDER = 'wp eval-file wp-content/plugins/performant-dropshipping-guard/tests/fixtures/guard/order-box.php';

test.describe( 'Order box', () => {
	test.describe.configure( { timeout: 180_000 } );
	let id = '';
	let ok = '';

	test.beforeAll( () => {
		testsCli( `${ SEED } up` );
		[ id, ok ] = testsCli( `${ ORDER } up` ).trim().split( ' ' );
	} );

	test.afterAll( () => {
		testsCli( `${ ORDER } down` );
		testsCli( `${ SEED } down` );
	} );

	test( 'shows the lines and totals, and marks as reviewed and back', async ( { page } ) => {
		await page.goto( `/wp-admin/post.php?post=${ id }&action=edit` );
		const box = page.locator( '#perfguard-margin' );
		await expect( box ).toContainText( 'Sold below cost' );
		await expect( box ).toContainText( 'Below cost' );
		await expect( box ).toContainText( '55.00' );
		await expect( box ).toContainText( '1.82%' );
		await box.getByRole( 'button', { name: 'Mark as reviewed' } ).click();
		await expect( box ).toContainText( 'Reviewed' );
		await box.getByRole( 'button', { name: 'Undo' } ).click();
		await expect( box.getByRole( 'button', { name: 'Mark as reviewed' } ) ).toBeVisible();
	} );

	test( 'saves the extra cost for one order and counts it on Check again', async ( { page } ) => {
		await page.goto( `/wp-admin/post.php?post=${ ok }&action=edit` );
		const box = page.locator( '#perfguard-margin' );
		const totals = box.locator( '.perfguard-totals' );
		const field = box.getByLabel( 'Extra cost for this order' );
		await expect( totals ).toContainText( '30.00' );
		await expect( totals ).toContainText( '20.00' );
		await field.fill( '4.00' );
		await Promise.all( [ page.waitForEvent( 'load' ), box.getByRole( 'button', { name: 'Save extra cost' } ).click() ] );
		await expect( field ).toHaveValue( '4.00' );
		await expect( totals ).toContainText( '30.00' );
		await expect( totals ).toContainText( '20.00' );
		await box.getByRole( 'button', { name: 'Check again' } ).click();
		await expect( totals ).toContainText( '34.00' );
		await expect( totals ).toContainText( '16.00' );
		await expect( box.locator( '.perfguard-extra' ) ).toContainText( /Extra costs: \D*4\.00/ );
	} );
} );
