import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { portalContext, seedPortal, clearPortal, type PortalIds } from './utils/portal-lab';
import { testsCli } from './utils/debug-log';

// F3 on the classic checkout (SPEC §8): choose a job site, the delivery address fills, the order is linked.
test.describe( 'Classic checkout: job site', () => {
	let ids: PortalIds;
	let pageId = 0;
	let shipTo = 'billing';
	let rateId = 0;
	let cheque = '';

	test.beforeAll( async ( { requestUtils } ) => {
		ids = seedPortal();
		// The dev site forces delivery to the billing address; this flow needs the separate delivery fields.
		shipTo = testsCli( 'wp option get woocommerce_ship_to_destination' ).trim() || 'billing';
		testsCli( 'wp option update woocommerce_ship_to_destination shipping' );
		cheque = testsCli( `wp eval 'echo base64_encode( wp_json_encode( get_option( "woocommerce_cheque_settings", false ) ) );'` ).trim();
		testsCli( `wp eval '$s = (array) get_option( "woocommerce_cheque_settings" ); $s["enabled"] = "yes"; update_option( "woocommerce_cheque_settings", $s );'` );
		// A cart needs shipping only when a shipping method exists.
		rateId = Number( testsCli( `wp eval 'echo ( new WC_Shipping_Zone( 0 ) )->add_shipping_method( "flat_rate" );'` ).trim() );
		const page = await requestUtils.rest< { id: number } >( {
			method: 'POST',
			path: '/wp/v2/pages',
			data: { title: 'Classic checkout lab', status: 'publish', content: '[woocommerce_checkout]' },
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

	test( 'choosing a job site fills the delivery address and links the order', async ( { browser } ) => {
		const context = await portalContext( browser, 'alice' );
		const page = await context.newPage();
		await page.goto( `/?p=${ pageId }` );
		await page.goto( '/?add-to-cart=' + ids.products.simple );
		await page.goto( `/?page_id=${ pageId }` );

		const select = page.locator( '#perfportal_site_id' );
		await expect( select.locator( 'option' ) ).toHaveText( [ 'No job site', 'Lake house — Kingston', 'Smith residence — J-104, Toronto' ] );
		await expect( select ).toHaveValue( '0' );

		const fill: Record< string, string > = {
			billing_first_name: 'Alice',
			billing_last_name: 'Lab',
			billing_address_1: '1 Elm St',
			billing_city: 'Ottawa',
			billing_postcode: 'K1A 0B1',
			billing_phone: '6135550100',
			billing_email: 'alice@example.test',
		};
		for ( const [ id, value ] of Object.entries( fill ) ) {
			await page.locator( `#${ id }` ).fill( value );
		}
		await page.locator( '#billing_country' ).selectOption( 'CA' );
		await page.locator( '#billing_state' ).selectOption( 'ON' );
		const billing = await page.locator( '#billing_address_1' ).inputValue();
		await select.selectOption( { label: 'Smith residence — J-104, Toronto' } );
		await expect( page.locator( '#ship-to-different-address-checkbox' ) ).toBeChecked();
		await expect( page.locator( '#shipping_address_1' ) ).toHaveValue( '12 Oak St' );
		await expect( page.locator( '#shipping_city' ) ).toHaveValue( 'Toronto' );
		await expect( page.locator( '#shipping_state' ) ).toHaveValue( 'ON' );
		await expect( page.locator( '#shipping_postcode' ) ).toHaveValue( 'M4C 1A1' );
		await expect( page.locator( '#shipping_country' ) ).toHaveValue( 'CA' );
		await expect( page.locator( '#billing_address_1' ) ).toHaveValue( billing );

		// The job site never fills names (F3); the shopper adds them.
		await page.locator( '#shipping_first_name' ).fill( 'Site' );
		await page.locator( '#shipping_last_name' ).fill( 'Contact' );
		await page.locator( '#payment_method_cheque' ).check();
		await page.locator( '#place_order' ).click();
		await page.waitForURL( /order-received/ );
		const orderId = Number( page.url().match( /order-received\/(\d+)/ )?.[ 1 ] ?? new URL( page.url() ).searchParams.get( 'order-received' ) );
		expect( orderId ).toBeGreaterThan( 0 );

		const out = testsCli(
			`wp eval 'global $wpdb; $o = wc_get_order( ${ orderId } ); echo $o->get_shipping_address_1(), "|", $o->get_shipping_city(), "|", $o->get_shipping_state(), "|", $o->get_shipping_postcode(), "|", $o->get_shipping_country(), "|", $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM " . \\Performant\\CustomerPortal\\Lifecycle::links_table() . " WHERE order_id = %d AND site_id = %d", ${ orderId }, ${ ids.sites.smith } ) );'`
		).trim();
		expect( out ).toBe( '12 Oak St|Toronto|ON|M4C 1A1|CA|1' );

		await page.goto( '/?add-to-cart=' + ids.products.simple );
		await page.goto( `/?page_id=${ pageId }` );
		await expect( page.locator( '#perfportal_site_id' ) ).toHaveValue( '0' );
		await context.close();
	} );

	// F3 "Given 'Force shipping to the customer billing address' on, when 'Smith residence' is chosen, then no field changes, and the order is linked".
	test( 'with delivery forced to the billing address, choosing a job site changes no field and links the order', async ( { browser } ) => {
		testsCli( 'wp option update woocommerce_ship_to_destination billing_only' );
		const context = await portalContext( browser, 'alice' );
		const page = await context.newPage();
		await page.goto( '/?add-to-cart=' + ids.products.simple );
		await page.goto( `/?page_id=${ pageId }` );

		const fill: Record< string, string > = {
			billing_first_name: 'Alice',
			billing_last_name: 'Lab',
			billing_address_1: '1 Elm St',
			billing_city: 'Ottawa',
			billing_postcode: 'K1A 0B1',
			billing_phone: '6135550100',
			billing_email: 'alice@example.test',
		};
		for ( const [ id, value ] of Object.entries( fill ) ) {
			await page.locator( `#${ id }` ).fill( value );
		}
		await page.locator( '#billing_country' ).selectOption( 'CA' );
		await page.locator( '#billing_state' ).selectOption( 'ON' );
		await expect( page.locator( '#shipping_address_1' ) ).toBeHidden();

		const fields = () =>
			page.evaluate( () =>
				Object.fromEntries(
					Array.from( document.querySelectorAll< HTMLInputElement >( 'form.checkout input, form.checkout select, form.checkout textarea' ) )
						.filter( ( el ) => el.name && el.name !== 'perfportal_site_id' && el.type !== 'radio' && el.type !== 'checkbox' )
						.map( ( el ) => [ el.name, el.value ] )
				)
			);
		const before = await fields();
		const site = page.locator( '#perfportal_site_id' );
		await site.selectOption( { label: 'Smith residence — J-104, Toronto' } );
		await expect( site ).toHaveValue( String( ids.sites.smith ) );
		expect( await fields() ).toEqual( before );

		await page.locator( '#payment_method_cheque' ).check();
		await page.locator( '#place_order' ).click();
		await page.waitForURL( /order-received/ );
		const orderId = Number( page.url().match( /order-received\/(\d+)/ )?.[ 1 ] ?? new URL( page.url() ).searchParams.get( 'order-received' ) );
		expect( orderId ).toBeGreaterThan( 0 );
		const out = testsCli(
			`wp eval 'global $wpdb; $o = wc_get_order( ${ orderId } ); echo $o->get_billing_address_1(), "|", $o->get_billing_city(), "|", $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM " . \\Performant\\CustomerPortal\\Lifecycle::links_table() . " WHERE order_id = %d AND site_id = %d", ${ orderId }, ${ ids.sites.smith } ) );'`
		).trim();
		expect( out ).toBe( '1 Elm St|Ottawa|1' );
		await context.close();
	} );
} );
