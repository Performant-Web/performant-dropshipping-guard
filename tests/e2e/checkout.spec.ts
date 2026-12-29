import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Page } from '@playwright/test';
import { testsCli } from './utils/debug-log';

const SEED = 'wp eval-file wp-content/plugins/performant-dropshipping-guard/tests/fixtures/guard/seed.php';

function wp( args: string ): string {
	return testsCli( `wp ${ args }` ).trim();
}

/** The newest order's id and its _perfguard_status, read through PHP (WooCommerce's REST hides our keys). */
function newestOrder(): { id: number; status: string } {
	const out = wp(
		`eval 'foreach ( wc_get_orders( array( "limit" => 1, "orderby" => "id", "order" => "DESC" ) ) as $o ) { echo $o->get_id() . ":" . $o->get_meta( "_perfguard_status", true, "edit" ); }'`
	);
	const [ id, status ] = out.split( ':' );
	return { id: Number( id ), status: status ?? '' };
}

/** Deletes the orders made after `afterId`, so the checkouts below leave no order on the Orders tab for the specs that follow. */
function deleteOrdersAfter( afterId: number ): void {
	wp(
		`eval 'foreach ( wc_get_orders( array( "limit" => -1, "return" => "ids", "type" => "shop_order" ) ) as $id ) { if ( $id > ${ afterId } ) { $o = wc_get_order( $id ); if ( $o ) { $o->delete( true ); } } }'`
	);
}

function eventLog(): string {
	return wp( `eval 'echo wp_json_encode( \\Performant\\DropshippingGuard\\Core\\Events::recent( 100 ) );'` );
}

async function fillAndPay( page: Page ) {
	await page.goto( '/?post_type=product&s=Below+cost+tee' );
	await page.goto( '/?add-to-cart=' + wp( `eval 'echo wc_get_product_id_by_sku( "GUARD-BELOW-COST-TEE" );'` ) );
}

test.describe( 'Checkout', () => {
	// A guest, so no saved address collapses the block's form.
	test.use( { storageState: { cookies: [], origins: [] } } );

	let gateway = '';
	let checkoutPage = '';
	let comingSoon = '';
	let lastOrderBefore = 0;

	test.beforeAll( async ( { requestUtils } ) => {
		testsCli( SEED + ' up' );
		// No order yet reads as 0 (an empty id is NaN).
		lastOrderBefore = newestOrder().id || 0;
		const current = await requestUtils.rest( { path: '/wc/v3/payment_gateways/cod' } );
		gateway = String( current.enabled );
		await requestUtils.rest( { method: 'PUT', path: '/wc/v3/payment_gateways/cod', data: { enabled: true } } );
		checkoutPage = wp( 'option get woocommerce_checkout_page_id' );
		// The store's "coming soon" banner covers the Place order button.
		comingSoon = wp( 'option get woocommerce_coming_soon 2>/dev/null || true' );
		wp( 'option update woocommerce_coming_soon no' );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: '/wc/v3/payment_gateways/cod', data: { enabled: gateway === 'true' } } );
		wp( `option update woocommerce_checkout_page_id ${ checkoutPage }` );
		wp( `option update woocommerce_coming_soon ${ comingSoon || 'no' }` );
		// The orders the two checkouts placed: the admin-visual spec expects only its own order on the Orders tab.
		deleteOrdersAfter( lastOrderBefore );
		testsCli( SEED + ' down' );
	} );

	async function pay( page: Page ) {
		await fillAndPay( page );
		await page.goto( '/checkout/' );
	}

	test( 'an order paid through the checkout block is checked', async ( { page } ) => {
		await pay( page );
		await page.getByLabel( 'Email address' ).fill( 'buyer@example.com' );
		await page.getByLabel( 'First name' ).fill( 'Test' );
		await page.getByLabel( 'Last name' ).fill( 'Buyer' );
		await page.getByLabel( 'Address', { exact: true } ).fill( '1 Main Street' );
		await page.getByLabel( 'City' ).fill( 'Toronto' );
		await page.getByLabel( /Province|State/ ).first().selectOption( { label: 'Ontario' } );
		await page.getByLabel( /Postal code|ZIP Code/ ).first().fill( 'M5V 2T6' );
		await page.getByRole( 'radio', { name: /Cash on delivery/ } ).check();
		await page.getByRole( 'button', { name: 'Place Order' } ).click();
		await expect( page ).toHaveURL( /order-received/ );

		expect( newestOrder().status ).toBe( 'below_cost' );
		expect( eventLog() ).not.toContain( 'order_check_error' );
	} );

	test( 'an order paid through the classic checkout is checked', async ( { page } ) => {
		const id = wp( `post create --post_type=page --post_status=publish --post_title='Classic checkout' --post_content='[woocommerce_checkout]' --porcelain` );
		wp( `option update woocommerce_checkout_page_id ${ id }` );
		await fillAndPay( page );
		await page.goto( `/?page_id=${ id }` );
		await page.locator( '#billing_first_name' ).fill( 'Test' );
		await page.locator( '#billing_last_name' ).fill( 'Buyer' );
		await page.locator( '#billing_address_1' ).fill( '1 Main Street' );
		await page.locator( '#billing_city' ).fill( 'Toronto' );
		await page.locator( '#billing_state' ).selectOption( 'ON' );
		await page.locator( '#billing_postcode' ).fill( 'M5V 2T6' );
		await page.locator( '#billing_phone' ).fill( '4165550100' );
		await page.locator( '#billing_email' ).fill( 'buyer@example.com' );
		await page.locator( '#payment_method_cod' ).check();
		await page.locator( '#place_order' ).click();
		await expect( page ).toHaveURL( /order-received/ );

		expect( newestOrder().status ).toBe( 'below_cost' );
		expect( eventLog() ).not.toContain( 'order_check_error' );
		wp( `post delete ${ id } --force` );
	} );
} );
