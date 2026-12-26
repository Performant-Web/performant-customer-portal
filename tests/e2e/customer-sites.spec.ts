import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearPortal, portalContext, seedPortal, type PortalIds } from './utils/portal-lab';
import { setPluginStatus } from './utils/main-flow';
import { wpCli } from './utils/debug-log';

// The F11 main flow (SPEC §8): shop staff open a customer's job sites from the order screen, add one and archive another.
test.describe( 'Customer job sites (staff)', () => {
	test.setTimeout( 180_000 );

	let ids: PortalIds;

	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		wpCli( 'rewrite flush' );
		ids = seedPortal();
		// The fixture's shop manager lacks WooCommerce's order capability on a bare test site.
		wpCli( `eval 'get_userdata( ${ ids.users.sam } )->add_cap( "edit_shop_orders" );'` );
	} );

	test.afterAll( () => {
		clearPortal(); // Removes Pier 3 with the fixture's users and job sites.
	} );

	test( 'sam adds and archives job sites for alice from her order, and alice sees them', async ( { browser } ) => {
		const orderPath = wpCli(
			`eval '$o = wc_get_order( ${ ids.orders.alice[ 0 ] } ); echo wp_parse_url( $o->get_edit_order_url(), PHP_URL_PATH ) . "?" . wp_parse_url( $o->get_edit_order_url(), PHP_URL_QUERY );'`
		).trim();

		const sam = await portalContext( browser, 'sam' );
		const page = await sam.newPage();
		await page.goto( orderPath );
		await page.getByRole( 'link', { name: "Edit this customer's job sites" } ).click();
		await expect( page.getByRole( 'heading', { name: /^Job sites for / } ) ).toBeVisible();
		await expect( page.getByRole( 'cell', { name: 'Smith residence' } ) ).toBeVisible();
		await expect( page.getByText( 'Bob depot' ) ).toHaveCount( 0 );

		await page.getByRole( 'link', { name: 'Add a job site' } ).first().click();
		await page.locator( '#perfportal_name' ).fill( 'Pier 3' );
		// A country without states: WooCommerce's state-list script isn't loaded on admin screens (a follow-up issue).
		await page.locator( '#shipping_country' ).selectOption( 'GB' );
		await page.locator( '#shipping_address_1' ).fill( '3 Harbour St' );
		await page.locator( '#shipping_city' ).fill( 'Leeds' );
		await page.locator( '#shipping_postcode' ).fill( 'LS1 1AA' );
		await page.getByRole( 'button', { name: 'Save job site' } ).click();
		await expect( page.getByText( 'Job site saved.' ) ).toBeVisible();

		await page.goto( page.url().replace( /&?(view|site|perfportal_notice)=[^&]*/g, '' ) );
		await expect( page.getByRole( 'cell', { name: 'Pier 3' } ) ).toBeVisible();
		await page.locator( 'tr', { hasText: 'Lake house' } ).getByRole( 'button', { name: 'Archive' } ).click();
		await expect( page.getByText( /Job site archived\./ ) ).toBeVisible();
		await expect( page.getByRole( 'cell', { name: 'Lake house' } ) ).toHaveCount( 0 );
		await page.getByRole( 'link', { name: /^Archived job sites/ } ).click();
		await expect( page.getByRole( 'cell', { name: 'Lake house' } ) ).toBeVisible();
		await sam.close();

		const alice = await portalContext( browser, 'alice' );
		const mine = await alice.newPage();
		await mine.goto( '/my-account/job-sites/' );
		await expect( mine.getByText( 'Pier 3' ) ).toBeVisible();
		await alice.close();
	} );
} );
