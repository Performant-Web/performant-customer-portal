import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { portalContext, seedPortal, clearPortal, type PortalIds } from './utils/portal-lab';
import { testsCli } from './utils/debug-log';

// F3 on the Checkout block (SPEC §8): choose a job site, the delivery address fills, billing stays, the order is linked.
test.describe( 'Checkout block: job site', () => {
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
		// WooCommerce does not add the inner block to a saved page by itself (SPEC §15 question 2): the lab page carries it.
		const checkoutPage = Number( testsCli( 'wp option get woocommerce_checkout_page_id' ).trim() );
		const source = await requestUtils.rest< { content: { raw: string } } >( { path: `/wp/v2/pages/${ checkoutPage }`, params: { context: 'edit' } } );
		const content = source.content.raw.replace( /(<!-- wp:woocommerce\/checkout-shipping-address-block [^>]*-->\s*<div[^>]*>\s*<\/div>\s*)(<!-- \/wp:woocommerce\/checkout-shipping-address-block -->)/, `$1${ INNER }$2` );
		expect( content ).toContain( 'performant-portal/job-site' );
		const page = await requestUtils.rest< { id: number } >( {
			method: 'POST',
			path: '/wp/v2/pages',
			data: { title: 'Block checkout lab', status: 'publish', content },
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

	test( 'choosing a job site fills delivery, keeps billing, links the order', async ( { browser } ) => {
		const context = await portalContext( browser, 'alice' );
		const page = await context.newPage();
		await page.goto( '/?add-to-cart=' + ids.products.simple );
		await page.goto( `/?page_id=${ pageId }` );

		const select = page.locator( '#perfportal-site-id' );
		await expect( select.locator( 'option' ) ).toHaveText( [ 'No job site', 'Lake house — Kingston', 'Smith residence — J-104, Toronto' ] );
		await expect( select ).toHaveValue( '0' );
		await expect( page.getByText( 'Orders for the same job site are grouped in My account → Job sites.' ) ).toBeVisible();

		// The shopper's own address, typed with "Use same address for billing" ticked (the default).
		await page.locator( '#shipping-first_name' ).fill( 'Alice' );
		await page.locator( '#shipping-last_name' ).fill( 'Lab' );
		await page.locator( '#shipping-country' ).selectOption( 'CA' );
		await page.locator( '#shipping-address_1' ).fill( '1 Elm St' );
		await page.locator( '#shipping-city' ).fill( 'Ottawa' );
		await page.locator( '#shipping-state' ).selectOption( { label: 'Ontario' } );
		await page.locator( '#shipping-postcode' ).fill( 'K1A 0B1' );
		await select.selectOption( { label: 'Smith residence — J-104, Toronto' } );
		await expect( page.locator( '#shipping-address_1' ) ).toHaveValue( '12 Oak St' );
		await expect( page.locator( '#shipping-city' ) ).toHaveValue( 'Toronto' );
		await expect( page.locator( '#shipping-postcode' ) ).toHaveValue( 'M4C 1A1' );
		// Unticked before filling: the billing address stays what the shopper typed.
		await expect( page.locator( '#billing-city' ) ).toHaveValue( 'Ottawa' );
		await expect( page.locator( '#billing-address_1' ) ).toHaveValue( '1 Elm St' );
		await page.getByRole( 'button', { name: /place order/i } ).click();
		await page.waitForURL( /order-received/ );
		const orderId = Number( page.url().match( /order-received\/(\d+)/ )?.[ 1 ] ?? new URL( page.url() ).searchParams.get( 'order-received' ) );
		expect( orderId ).toBeGreaterThan( 0 );

		const out = testsCli(
			`wp eval 'global $wpdb; $o = wc_get_order( ${ orderId } ); echo $o->get_shipping_address_1(), "|", $o->get_shipping_city(), "|", $o->get_shipping_postcode(), "|", $o->get_shipping_country(), "|", $o->get_billing_city(), "|", $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM " . \\Performant\\CustomerPortal\\Lifecycle::links_table() . " WHERE order_id = %d AND site_id = %d", ${ orderId }, ${ ids.sites.smith } ) );'`
		).trim();
		expect( out ).toBe( '12 Oak St|Toronto|M4C 1A1|CA|Ottawa|1' );
		await context.close();
	} );

	// F3 with local pickup (SPEC §11, §15 question 2): WooCommerce draws our block even when pickup is chosen and there is no delivery address,
	// so the choice shows, no address field changes, and the order is linked.
	test( 'with local pickup chosen, choosing a job site changes no address field and links the order', async ( { browser } ) => {
		const keep = testsCli( `wp eval 'echo base64_encode( wp_json_encode( array( get_option( "woocommerce_pickup_location_settings", false ), get_option( "pickup_location_pickup_locations", false ) ) ) );'` ).trim();
		testsCli(
			`wp eval 'update_option( "woocommerce_pickup_location_settings", array( "enabled" => "yes", "title" => "Local pickup", "tax_status" => "taxable", "cost" => "" ) ); update_option( "pickup_location_pickup_locations", array( array( "name" => "Depot", "address" => array( "address_1" => "1 Depot Rd", "city" => "Ottawa", "state" => "ON", "postcode" => "K1A 0B1", "country" => "CA" ), "details" => "", "enabled" => true ) ) ); WC_Cache_Helper::get_transient_version( "shipping", true );'`
		);
		try {
			const context = await portalContext( browser, 'alice' );
			const page = await context.newPage();
			await page.goto( '/?add-to-cart=' + ids.products.simple );
			await page.goto( `/?page_id=${ pageId }` );
			await page.getByText( /^\s*(local )?pickup\s*$/i ).first().click();
			await expect( page.locator( '#shipping-address_1' ) ).toHaveCount( 0 );
			const select = page.locator( '#perfportal-site-id' );
			await expect( select ).toHaveCount( 1 );

			// WooCommerce shows the billing address as a card when the customer has one saved, or as a form.
			if ( await page.locator( '#billing-address_1' ).isVisible() ) {
				await page.locator( '#billing-first_name' ).fill( 'Alice' );
				await page.locator( '#billing-last_name' ).fill( 'Lab' );
				await page.locator( '#billing-country' ).selectOption( 'CA' );
				await page.locator( '#billing-address_1' ).fill( '1 Elm St' );
				await page.locator( '#billing-city' ).fill( 'Ottawa' );
				await page.locator( '#billing-state' ).selectOption( { label: 'Ontario' } );
				await page.locator( '#billing-postcode' ).fill( 'K1A 0B1' );
			}
			const address = () => page.evaluate( () => Array.from( document.querySelectorAll< HTMLInputElement >( 'form input[id^="billing-"], form select[id^="billing-"]' ) ).map( ( el ) => el.id + '=' + el.value ) );
			const before = await address();
			await select.selectOption( { label: 'Smith residence — J-104, Toronto' } );
			await expect( select ).toHaveValue( String( ids.sites.smith ) );
			expect( await address() ).toEqual( before );
			await expect( page.locator( '#shipping-address_1' ) ).toHaveCount( 0 );
			await page.getByRole( 'button', { name: /place order/i } ).click();
			await page.waitForURL( /order-received/ );
			const orderId = Number( page.url().match( /order-received\/(\d+)/ )?.[ 1 ] ?? new URL( page.url() ).searchParams.get( 'order-received' ) );
			expect( orderId ).toBeGreaterThan( 0 );
			const out = testsCli(
				`wp eval 'global $wpdb; $o = wc_get_order( ${ orderId } ); echo $o->get_billing_address_1(), "|", $o->get_billing_city(), "|", $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM " . \\Performant\\CustomerPortal\\Lifecycle::links_table() . " WHERE order_id = %d AND site_id = %d", ${ orderId }, ${ ids.sites.smith } ) );'`
			).trim();
			expect( out ).toBe( '1 Elm St|Ottawa|1' );
			await context.close();
		} finally {
			testsCli(
				`wp eval '$v = json_decode( base64_decode( "${ keep }" ), true ); $v[0] ? update_option( "woocommerce_pickup_location_settings", $v[0] ) : delete_option( "woocommerce_pickup_location_settings" ); $v[1] ? update_option( "pickup_location_pickup_locations", $v[1] ) : delete_option( "pickup_location_pickup_locations" );'`
			);
		}
	} );

	test( 'a guest sees nothing of ours and no console problem of ours', async ( { browser } ) => {
		const context = await portalContext( browser, null );
		const page = await context.newPage();
		const problems: string[] = [];
		page.on( 'console', ( m ) => [ 'error', 'warning' ].includes( m.type() ) && problems.push( m.text() ) );
		await page.goto( '/?add-to-cart=' + ids.products.simple );
		await page.goto( `/?page_id=${ pageId }` );
		await expect( page.getByRole( 'button', { name: /place order/i } ) ).toBeVisible();
		await expect( page.locator( '#perfportal-site-id' ) ).toHaveCount( 0 );
		const html = await page.content();
		expect( html ).not.toContain( 'assets/js/checkout-block' );
		expect( html ).not.toContain( 'Smith residence' );
		expect( problems.filter( ( p ) => /perfportal|performant-portal|job.site/i.test( p ) ) ).toEqual( [] );
		await context.close();
	} );
} );
