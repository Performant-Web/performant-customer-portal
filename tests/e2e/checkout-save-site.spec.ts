import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { portalContext, seedPortal, clearPortal, type PortalIds, PORTAL_PASSWORD } from './utils/portal-lab';
import { submitLoginForm } from './utils/login';
import { testsCli } from './utils/debug-log';

// F8 on the classic checkout (SPEC §8): tick the box, name the job site, the order saves and links it.
test.describe( 'Checkout: save a job site (classic)', () => {
	let ids: PortalIds;
	let pageId = 0;
	let shipTo = 'billing';
	let rateId = 0;
	let cheque = '';

	test.beforeAll( async ( { requestUtils } ) => {
		ids = seedPortal();
		shipTo = testsCli( 'wp option get woocommerce_ship_to_destination' ).trim() || 'billing';
		testsCli( 'wp option update woocommerce_ship_to_destination shipping' );
		cheque = testsCli( `wp eval 'echo base64_encode( wp_json_encode( get_option( "woocommerce_cheque_settings", false ) ) );'` ).trim();
		testsCli( `wp eval '$s = (array) get_option( "woocommerce_cheque_settings" ); $s["enabled"] = "yes"; update_option( "woocommerce_cheque_settings", $s );'` );
		rateId = Number( testsCli( `wp eval 'echo ( new WC_Shipping_Zone( 0 ) )->add_shipping_method( "flat_rate" );'` ).trim() );
		const page = await requestUtils.rest< { id: number } >( {
			method: 'POST',
			path: '/wp/v2/pages',
			data: { title: 'Save site lab', status: 'publish', content: '[woocommerce_checkout]' },
		} );
		pageId = page.id;
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/pages/${ pageId }`, params: { force: true } } );
		testsCli( `wp option update woocommerce_ship_to_destination ${ shipTo }` );
		testsCli( `wp eval '$v = json_decode( base64_decode( "${ cheque }" ), true ); $v ? update_option( "woocommerce_cheque_settings", $v ) : delete_option( "woocommerce_cheque_settings" );'` );
		testsCli( `wp eval '( new WC_Shipping_Zone( 0 ) )->delete_shipping_method( ${ rateId } );'` );
		clearPortal();
	} );

	test( 'a customer with no job site saves one at checkout; choosing a job site hides the control', async ( { browser, requestUtils } ) => {
		const login = `savesite${ Date.now() }`;
		const user = await requestUtils.rest< { id: number } >( {
			method: 'POST',
			path: '/wp/v2/users',
			data: { username: login, email: `${ login }@example.test`, password: PORTAL_PASSWORD, roles: [ 'customer' ] },
		} );
		const context = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const page = await context.newPage();
		await submitLoginForm( page, login, PORTAL_PASSWORD );
		await page.goto( '/?add-to-cart=' + ids.products.simple );
		await page.goto( `/?page_id=${ pageId }` );

		await expect( page.locator( '#perfportal_site_id' ) ).toHaveCount( 0 );
		const tick = page.getByLabel( 'Save this delivery address as a job site' );
		await expect( tick ).not.toBeChecked();
		await expect( page.locator( '#perfportal_new_site_name' ) ).toBeHidden();
		await tick.check();
		await page.locator( '#perfportal_new_site_name' ).fill( 'Lake house' );
		await page.locator( '#perfportal_new_site_reference' ).fill( 'J-200' );

		const fill: Record< string, string > = {
			billing_first_name: 'Carol',
			billing_last_name: 'Lab',
			billing_address_1: '1 Elm St',
			billing_city: 'Ottawa',
			billing_postcode: 'K1A 0B1',
			billing_phone: '6135550100',
			billing_email: `${ login }@example.test`,
		};
		for ( const [ id, value ] of Object.entries( fill ) ) {
			await page.locator( `#${ id }` ).fill( value );
		}
		await page.locator( '#billing_country' ).selectOption( 'CA' );
		await page.locator( '#billing_state' ).selectOption( 'ON' );
		await page.locator( '#ship-to-different-address-checkbox' ).check();
		const ship: Record< string, string > = {
			shipping_first_name: 'Site',
			shipping_last_name: 'Contact',
			shipping_address_1: '5 Shore Rd',
			shipping_city: 'Kingston',
			shipping_postcode: 'K7L 1A1',
		};
		for ( const [ id, value ] of Object.entries( ship ) ) {
			await page.locator( `#${ id }` ).fill( value );
		}
		await page.locator( '#shipping_country' ).selectOption( 'CA' );
		await page.locator( '#shipping_state' ).selectOption( 'ON' );
		await page.locator( '#payment_method_cheque' ).check();
		await page.locator( '#place_order' ).click();
		await page.waitForURL( /order-received/ );

		testsCli( 'wp rewrite flush' );
		await page.goto( '/my-account/job-sites/' );
		const row = page.locator( 'tr', { hasText: 'Lake house' } );
		await expect( row ).toContainText( 'J-200' );
		await expect( row.locator( 'td' ).nth( 2 ) ).toHaveText( '1' );
		await context.close();
		await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/users/${ user.id }`, params: { force: true, reassign: 1 } } );

		// A customer who has a job site: choosing it hides the control, "No job site" brings it back.
		const alice = await portalContext( browser, 'alice' );
		const aPage = await alice.newPage();
		await aPage.goto( '/?add-to-cart=' + ids.products.simple );
		await aPage.goto( `/?page_id=${ pageId }` );
		const control = aPage.getByLabel( 'Save this delivery address as a job site' );
		await expect( control ).toBeVisible();
		await aPage.locator( '#perfportal_site_id' ).selectOption( { label: 'Smith residence — J-104, Toronto' } );
		await expect( control ).toBeHidden();
		await aPage.locator( '#perfportal_site_id' ).selectOption( '0' );
		await expect( control ).toBeVisible();
		await alice.close();
	} );
} );

// F8 on the Checkout block (SPEC §8, §15 question 5): a customer with no job site ticks the box under a typed delivery address.
test.describe( 'Checkout: save a job site (block)', () => {
	let ids: PortalIds;
	let pageId = 0;
	let shipTo = 'billing';
	let rateId = 0;
	let cheque = '';
	const INNER = '<!-- wp:performant-portal/job-site {"lock":{"remove":true,"move":true}} --><div data-block-name="performant-portal/job-site" class="wp-block-performant-portal-job-site"></div><!-- /wp:performant-portal/job-site -->';

	test.beforeAll( async ( { requestUtils } ) => {
		ids = seedPortal();
		shipTo = testsCli( 'wp option get woocommerce_ship_to_destination' ).trim() || 'billing';
		testsCli( 'wp option update woocommerce_ship_to_destination shipping' );
		cheque = testsCli( `wp eval 'echo base64_encode( wp_json_encode( get_option( "woocommerce_cheque_settings", false ) ) );'` ).trim();
		testsCli( `wp eval '$s = (array) get_option( "woocommerce_cheque_settings" ); $s["enabled"] = "yes"; update_option( "woocommerce_cheque_settings", $s );'` );
		rateId = Number( testsCli( `wp eval 'echo ( new WC_Shipping_Zone( 0 ) )->add_shipping_method( "flat_rate" );'` ).trim() );
		const checkoutPage = Number( testsCli( 'wp option get woocommerce_checkout_page_id' ).trim() );
		const source = await requestUtils.rest< { content: { raw: string } } >( { path: `/wp/v2/pages/${ checkoutPage }`, params: { context: 'edit' } } );
		const content = source.content.raw.replace( /(<!-- wp:woocommerce\/checkout-shipping-address-block [^>]*-->\s*<div[^>]*>\s*<\/div>\s*)(<!-- \/wp:woocommerce\/checkout-shipping-address-block -->)/, `$1${ INNER }$2` );
		expect( content ).toContain( 'performant-portal/job-site' );
		const page = await requestUtils.rest< { id: number } >( {
			method: 'POST',
			path: '/wp/v2/pages',
			data: { title: 'Save site block lab', status: 'publish', content },
		} );
		pageId = page.id;
	} );

	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/pages/${ pageId }`, params: { force: true } } );
		testsCli( `wp option update woocommerce_ship_to_destination ${ shipTo }` );
		testsCli( `wp eval '$v = json_decode( base64_decode( "${ cheque }" ), true ); $v ? update_option( "woocommerce_cheque_settings", $v ) : delete_option( "woocommerce_cheque_settings" );'` );
		testsCli( `wp eval '( new WC_Shipping_Zone( 0 ) )->delete_shipping_method( ${ rateId } );'` );
		clearPortal();
	} );

	test( 'a customer with no job site saves one at checkout; billing stays', async ( { browser, requestUtils } ) => {
		const login = `saveblock${ Date.now() }`;
		const user = await requestUtils.rest< { id: number } >( {
			method: 'POST',
			path: '/wp/v2/users',
			data: { username: login, email: `${ login }@example.test`, password: PORTAL_PASSWORD, roles: [ 'customer' ] },
		} );
		const meta = { first_name: 'Carol', last_name: 'Lab', address_1: '1 Elm St', city: 'Ottawa', state: 'ON', postcode: 'K1A 0B1', country: 'CA', phone: '6135550100', email: `${ login }@example.test` };
		for ( const [ key, value ] of Object.entries( meta ) ) {
			testsCli( `wp user meta update ${ user.id } billing_${ key } '${ value }'` );
		}
		const context = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const page = await context.newPage();
		const problems: string[] = [];
		page.on( 'console', ( m ) => m.type() === 'error' && problems.push( m.text() ) );
		await submitLoginForm( page, login, PORTAL_PASSWORD );
		await page.goto( '/?add-to-cart=' + ids.products.simple );
		await page.goto( `/?page_id=${ pageId }` );

		await expect( page.locator( '#perfportal-site-id' ) ).toHaveCount( 0 );
		const tick = page.getByLabel( 'Save this delivery address as a job site' );
		await expect( tick ).not.toBeChecked();
		await page.getByLabel( 'Use same address for billing' ).uncheck();
		await page.locator( '#shipping-first_name' ).fill( 'Site' );
		await page.locator( '#shipping-last_name' ).fill( 'Contact' );
		await page.locator( '#shipping-country' ).selectOption( 'CA' );
		await page.locator( '#shipping-address_1' ).fill( '5 Shore Rd' );
		await page.locator( '#shipping-city' ).fill( 'Kingston' );
		await page.locator( '#shipping-state' ).selectOption( { label: 'Ontario' } );
		await page.locator( '#shipping-postcode' ).fill( 'K7L 1A1' );
		await tick.check();
		await page.getByLabel( 'Job site name' ).fill( 'Lake house' );
		await page.getByRole( 'button', { name: /place order/i } ).click();
		await page.waitForURL( /order-received/ );
		const orderId = Number( page.url().match( /order-received\/(\d+)/ )?.[ 1 ] ?? new URL( page.url() ).searchParams.get( 'order-received' ) );

		testsCli( 'wp rewrite flush' );
		await page.goto( '/my-account/job-sites/' );
		const row = page.locator( 'tr', { hasText: 'Lake house' } );
		await expect( row.locator( 'td' ).nth( 2 ) ).toHaveText( '1' );
		expect( testsCli( `wp eval 'echo wc_get_order( ${ orderId } )->get_billing_city();'` ).trim() ).toBe( 'Ottawa' );
		expect( problems.filter( ( p ) => /perfportal|performant-portal|job.site/i.test( p ) ) ).toEqual( [] );
		await context.close();
		await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/users/${ user.id }`, params: { force: true, reassign: 1 } } );
	} );
} );
