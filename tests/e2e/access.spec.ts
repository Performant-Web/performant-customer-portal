import { readFileSync } from 'fs';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Page } from '@playwright/test';
import { clearPortal, portalContext, seedPortal, type PortalIds } from './utils/portal-lab';
import { setPluginStatus } from './utils/main-flow';
import { wpCli } from './utils/debug-log';

// The access matrix's pages (SPEC §12): the list, alice's job site page and its edit form, the Orders tab and
// view-order of alice's order, its order-received and order-pay pages opened with the order key, and the checkout
// page's data, as a logged-out visitor, bob, sam and alice. The server routes are AccessMatrixTest's (PHPUnit).
const NAMES = { alice: [ 'Smith residence', 'Lake house' ], bob: [ 'Bob depot', 'Bob yard' ], sam: [ 'Sam shed' ] };
const ALICE_NAMES = [ ...NAMES.alice, 'Old job', '12 Oak St' ];
const INNER =
	'<!-- wp:performant-portal/job-site {"lock":{"remove":true,"move":true}} --><div data-block-name="performant-portal/job-site" class="wp-block-performant-portal-job-site"></div><!-- /wp:performant-portal/job-site -->';
const USERS = [ null, 'bob', 'sam', 'alice' ] as const;

/** No job site name of alice's anywhere in the page's HTML, scripts and inline data included. */
async function expectNoAliceSite( page: Page, cell: string ): Promise< void > {
	const html = await page.content();
	for ( const name of ALICE_NAMES ) {
		expect( html, `${ cell }: ${ name }` ).not.toContain( name );
	}
}

/** Who a cell is for, in the test's title. */
const label = ( who: ( typeof USERS )[ number ] ) => who ?? 'a logged-out visitor';

/** The page without the admin bar and without nonce values, so two 404s can be compared. */
async function comparable( page: Page ): Promise< string > {
	await page.evaluate( () => document.getElementById( 'wpadminbar' )?.remove() );
	const html = await page.evaluate( () => document.documentElement.outerHTML );
	return html
		.replace( /(nonce[^>]{0,60}?value=")[0-9a-f]+/gi, '$1NONCE' )
		.replace( /(nonce"?\s*[:=]\s*"?)[0-9a-f]{10}/gi, '$1NONCE' )
		.replace( /job-sites\/\d+\//g, 'job-sites/ID/' )
		.replace( /(\?|&(?:amp;)?)_wpnonce=[0-9a-f]+/gi, '$1_wpnonce=NONCE' );
}

test.describe( 'Access matrix: pages (F1)', () => {
	test.setTimeout( 300_000 );

	let ids: PortalIds;
	let pending = 0; // A pending order of alice's on Smith residence, for the order-pay page.
	let classicPage = 0; // A [woocommerce_checkout] page and a Checkout block page with our inner block (SPEC §15 question 2).
	let blockPage = 0;
	let comingSoon = '';

	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		wpCli( 'rewrite flush' ); // The endpoint's rewrite rule.
		// WooCommerce's coming-soon page would hide checkout from everyone but an administrator.
		comingSoon = wpCli( 'option get woocommerce_coming_soon' ).trim();
		wpCli( 'option update woocommerce_coming_soon no' );
		ids = seedPortal();
		pending = Number(
			wpCli(
				`eval 'use Performant\\CustomerPortal\\OrderLinks; $o = wc_create_order( array( "customer_id" => ${ ids.users.alice } ) ); ` +
					`$o->add_product( wc_get_product( ${ ids.products.simple } ), 1 ); $o->calculate_totals(); $o->set_status( "pending" ); $o->save(); ` +
					`OrderLinks::link( $o, ${ ids.sites.smith }, ${ ids.users.alice } ); echo $o->get_id();'`
			).trim()
		);
		classicPage = Number(
			wpCli( `post create --post_type=page --post_status=publish --post_title="Classic checkout access" --post_content="[woocommerce_checkout]" --porcelain` ).trim()
		);
		const checkoutPage = Number( wpCli( 'option get woocommerce_checkout_page_id' ).trim() );
		const source = await requestUtils.rest< { content: { raw: string } } >( { path: `/wp/v2/pages/${ checkoutPage }`, params: { context: 'edit' } } );
		const content = source.content.raw.replace( /(<!-- wp:woocommerce\/checkout-shipping-address-block [^>]*-->\s*<div[^>]*>\s*<\/div>\s*)(<!-- \/wp:woocommerce\/checkout-shipping-address-block -->)/, `$1${ INNER }$2` );
		expect( content ).toContain( 'performant-portal/job-site' );
		blockPage = ( await requestUtils.rest< { id: number } >( { method: 'POST', path: '/wp/v2/pages', data: { title: 'Block checkout access', status: 'publish', content } } ) ).id;
	} );

	test.afterAll( () => {
		if ( pending ) {
			wpCli( `eval '$o = wc_get_order( ${ pending } ); if ( $o ) { $o->delete( true ); }'` );
		}
		for ( const id of [ classicPage, blockPage ] ) {
			if ( id ) {
				wpCli( `post delete ${ id } --force` );
			}
		}
		wpCli( `option update woocommerce_coming_soon ${ comingSoon || 'no' }` );
		clearPortal();
	} );

	test( 'a logged-out visitor gets the login form and no job site data', async ( { browser } ) => {
		const context = await portalContext( browser, null );
		const page = await context.newPage();
		for ( const path of [ '', `${ ids.sites.smith }/`, `${ ids.sites.smith }/edit/` ] ) {
			await page.goto( `/my-account/job-sites/${ path }`, { waitUntil: 'domcontentloaded' } );
			await expect( page.locator( 'form.woocommerce-form-login' ) ).toBeVisible();
			const html = await page.content();
			for ( const name of [ ...ALICE_NAMES, ...NAMES.bob, ...NAMES.sam ] ) {
				expect( html, path ).not.toContain( name );
			}
		}
		await context.close();
	} );

	for ( const who of [ 'bob', 'sam' ] as const ) {
		test( `${ who } sees his own job sites only, and the same 404 for alice's as for a missing id`, async ( { browser } ) => {
			const context = await portalContext( browser, who );
			const page = await context.newPage();
			const list = await page.goto( '/my-account/job-sites/', { waitUntil: 'domcontentloaded' } );
			expect( list?.status() ).toBe( 200 );
			const html = await page.content();
			for ( const name of NAMES[ who ] ) {
				expect( html ).toContain( name );
			}
			for ( const name of ALICE_NAMES ) {
				expect( html ).not.toContain( name );
			}

			for ( const suffix of [ '', 'edit/' ] ) {
				const other = await page.goto( `/my-account/job-sites/${ ids.sites.smith }/${ suffix }`, { waitUntil: 'domcontentloaded' } );
				expect( other?.status(), suffix ).toBe( 404 );
				const otherHtml = await comparable( page );
				expect( otherHtml ).not.toContain( 'Smith residence' );
				const missing = await page.goto( `/my-account/job-sites/999999/${ suffix }`, { waitUntil: 'domcontentloaded' } );
				expect( missing?.status(), suffix ).toBe( 404 );
				expect( await comparable( page ), `404 for another's job site equals a missing id (${ suffix })` ).toBe( otherHtml );
			}
			await context.close();
		} );
	}

	test( 'alice sees hers: the list, the page and the edit form', async ( { browser } ) => {
		const context = await portalContext( browser, 'alice' );
		const page = await context.newPage();
		const list = await page.goto( '/my-account/job-sites/', { waitUntil: 'domcontentloaded' } );
		expect( list?.status() ).toBe( 200 );
		await expect( page.getByText( 'Smith residence' ).first() ).toBeVisible();
		await expect( page.getByText( 'Lake house' ).first() ).toBeVisible();
		await expect( page.getByText( 'Bob depot' ) ).toHaveCount( 0 );

		const site = await page.goto( `/my-account/job-sites/${ ids.sites.smith }/`, { waitUntil: 'domcontentloaded' } );
		expect( site?.status() ).toBe( 200 );
		await expect( page.getByRole( 'heading', { name: 'Smith residence' } ) ).toBeVisible();

		const edit = await page.goto( `/my-account/job-sites/${ ids.sites.smith }/edit/`, { waitUntil: 'domcontentloaded' } );
		expect( edit?.status() ).toBe( 200 );
		await expect( page.locator( '#perfportal_name' ) ).toHaveValue( 'Smith residence' );
		await context.close();
	} );

	for ( const who of USERS ) {
		test( `Orders tab and view-order of alice's order, as ${ label( who ) }`, async ( { browser } ) => {
			const order = ids.orders.alice[ 0 ]; // Linked to Smith residence.
			const context = await portalContext( browser, who );
			const page = await context.newPage();

			await page.goto( '/my-account/orders/', { waitUntil: 'domcontentloaded' } );
			if ( who === null ) {
				await expect( page.locator( 'form.woocommerce-form-login' ) ).toBeVisible();
			} else if ( who === 'alice' ) {
				await expect( page.locator( 'table.woocommerce-orders-table' ) ).toContainText( 'Smith residence' );
			} else {
				await expect( page.locator( '.woocommerce-MyAccount-content' ) ).toBeVisible();
				await expect( page.locator( '.woocommerce-MyAccount-content' ) ).not.toContainText( `#${ order }` );
			}
			if ( who !== 'alice' ) {
				await expectNoAliceSite( page, 'orders' );
			}

			await page.goto( `/my-account/view-order/${ order }/`, { waitUntil: 'domcontentloaded' } );
			if ( who === null ) {
				await expect( page.locator( 'form.woocommerce-form-login' ) ).toBeVisible();
			} else if ( who === 'alice' ) {
				await expect( page.locator( '.perfportal-order-job-site' ) ).toHaveText( 'Job site: Smith residence (J-104)' );
			} else {
				// WooCommerce refuses on the front end, the shop manager included.
				await expect( page.getByText( 'Invalid order.' ) ).toBeVisible();
				await expect( page.locator( '.woocommerce-order-details' ) ).toHaveCount( 0 );
			}
			if ( who !== 'alice' ) {
				await expectNoAliceSite( page, 'view-order' );
			}
			await context.close();
		} );

		test( `order-received and order-pay of alice's order with its key, as ${ label( who ) }: no job site name`, async ( { browser } ) => {
			const keys = JSON.parse(
				wpCli( `eval 'echo wp_json_encode( array( wc_get_order( ${ ids.orders.alice[ 0 ] } )->get_order_key(), wc_get_order( ${ pending } )->get_order_key() ) );'` ).trim()
			) as [ string, string ];
			const context = await portalContext( browser, who );
			const page = await context.newPage();

			const received = await page.goto( `/checkout/order-received/${ ids.orders.alice[ 0 ] }/?key=${ keys[ 0 ] }`, { waitUntil: 'domcontentloaded' } );
			expect( received?.status() ).toBeLessThan( 400 );
			await expect( page.getByText( 'Thank you. Your order has been received.' ) ).toBeVisible();
			// The order's details only for its customer.
			await expect( page.getByText( `Order #: ${ ids.orders.alice[ 0 ] }` ) ).toHaveCount( who === 'alice' ? 1 : 0 );
			await expect( page.getByRole( 'heading', { name: 'Order details' } ) ).toHaveCount( who === 'alice' ? 1 : 0 );
			await expectNoAliceSite( page, 'order-received' );

			const pay = await page.goto( `/checkout/order-pay/${ pending }/?pay_for_order=true&key=${ keys[ 1 ] }`, { waitUntil: 'domcontentloaded' } );
			expect( pay?.status() ).toBeLessThan( 400 );
			await expect( page.getByRole( 'main' ) ).toBeVisible();
			if ( who === 'alice' ) {
				await expect( page.locator( '#order_review' ) ).toContainText( 'Lab widget' );
			}
			await expectNoAliceSite( page, 'order-pay' );
			await context.close();
		} );

		test( `checkout page data, as ${ label( who ) }`, async ( { browser } ) => {
			const own = who === null ? [] : NAMES[ who ];
			const others = [ ...( who === 'alice' ? [] : NAMES.alice ), ...( who === 'bob' ? [] : NAMES.bob ), ...( who === 'sam' ? [] : NAMES.sam ), 'Old job' ];
			const context = await portalContext( browser, who );
			const page = await context.newPage();
			await page.goto( '/?add-to-cart=' + ids.products.simple, { waitUntil: 'domcontentloaded' } );

			// The Checkout block with our inner block (its data inline) and the classic checkout (the select).
			for ( const [ path, form ] of [
				[ `/?page_id=${ blockPage }`, '.wp-block-woocommerce-checkout' ],
				[ `/?page_id=${ classicPage }`, 'form.woocommerce-checkout' ],
			] ) {
				await page.goto( path, { waitUntil: 'domcontentloaded' } );
				await expect( page.locator( form ), path ).toHaveCount( 1 );
				const html = await page.content();
				for ( const name of own ) {
					expect( html, `${ path }: ${ name }` ).toContain( name );
				}
				for ( const name of others ) {
					expect( html, `${ path }: ${ name }` ).not.toContain( name );
				}
			}
			await context.close();
		} );
	}
} );

// The staff job-sites screen (F11, SPEC §8 and §12): admin.php?page=perfportal-customer-sites&customer=<id>. Its checks
// are CustomerSites' and CustomerSiteForms' (PHPUnit). sam is shop staff; bob and alice are customers.
test.describe( 'Access matrix: staff job-sites screen (F11, v0.2)', () => {
	test.setTimeout( 300_000 );

	let ids: PortalIds;
	const screen = ( customer: number, query = '' ) => `/wp-admin/admin.php?page=perfportal-customer-sites&customer=${ customer }${ query }`;

	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		wpCli( 'rewrite flush' );
		ids = seedPortal();
		// The fixture's shop manager lacks WooCommerce's order capability on a bare test site (as customer-sites.spec).
		wpCli( `eval 'get_userdata( ${ ids.users.sam } )->add_cap( "edit_shop_orders" );'` );
	} );

	test.afterAll( () => clearPortal() );

	test( 'a logged-out visitor gets the login form and no job site name of alice\'s', async ( { browser } ) => {
		const context = await portalContext( browser, null );
		const page = await context.newPage();
		await page.goto( screen( ids.users.alice ), { waitUntil: 'domcontentloaded' } );
		await expect( page.locator( '#loginform' ) ).toBeVisible();
		await expectNoAliceSite( page, 'staff screen, logged out' );
		await context.close();
	} );

	for ( const who of [ 'bob', 'alice' ] as const ) {
		test( `${ who } gets WordPress's refusal and no job site name of alice's`, async ( { browser } ) => {
			const context = await portalContext( browser, who );
			const page = await context.newPage();
			await page.goto( screen( ids.users.alice ), { waitUntil: 'domcontentloaded' } );
			await expect( page.getByText( 'Sorry, you are not allowed to access this page.' ) ).toBeVisible();
			await expectNoAliceSite( page, `staff screen, ${ who }` );
			await context.close();
		} );
	}

	test( "sam sees alice's job sites under \"Job sites for …\"", async ( { browser } ) => {
		const context = await portalContext( browser, 'sam' );
		const page = await context.newPage();
		await page.goto( screen( ids.users.alice ), { waitUntil: 'domcontentloaded' } );
		await expect( page.getByRole( 'heading', { name: /^Job sites for / } ) ).toBeVisible();
		await expect( page.getByRole( 'cell', { name: 'Smith residence' } ) ).toBeVisible();
		await expect( page.getByText( 'Bob depot' ) ).toHaveCount( 0 );
		await context.close();
	} );

	test( "sam asking for bob's job sites with alice's site id gets \"Job site not found.\" and no field of alice's", async ( { browser } ) => {
		const context = await portalContext( browser, 'sam' );
		const page = await context.newPage();
		await page.goto( screen( ids.users.bob, `&view=edit&site=${ ids.sites.smith }` ), { waitUntil: 'domcontentloaded' } );
		await expect( page.getByText( 'Job site not found.' ) ).toBeVisible();
		await expect( page.locator( '#perfportal_name' ) ).toHaveCount( 0 );
		await expectNoAliceSite( page, 'staff screen, bob with alice\'s site id' );
		await context.close();
	} );

	test( "sam's page is not cacheable (no-store or no-cache)", async ( { browser } ) => {
		const context = await portalContext( browser, 'sam' );
		const page = await context.newPage();
		const response = await page.goto( screen( ids.users.alice ), { waitUntil: 'domcontentloaded' } );
		expect( response?.headers()[ 'cache-control' ] ?? '' ).toMatch( /no-store|no-cache/ );
		await context.close();
	} );

	test( "a POST as bob that saves alice's job site, with sam's nonce, changes nothing", async ( { browser } ) => {
		const sam = await portalContext( browser, 'sam' );
		const samPage = await sam.newPage();
		await samPage.goto( screen( ids.users.alice, `&view=edit&site=${ ids.sites.smith }` ), { waitUntil: 'domcontentloaded' } );
		const nonce = await samPage.locator( 'input[name="perfportal_nonce"]' ).inputValue();
		await sam.close();

		const bob = await portalContext( browser, 'bob' );
		const posted = await bob.request.post( screen( ids.users.alice ), {
			form: {
				perfportal_action: 'save',
				perfportal_nonce: nonce,
				perfportal_site_id: String( ids.sites.smith ),
				perfportal_name: 'Renamed by bob',
				shipping_country: 'GB',
				shipping_address_1: '1 Nowhere Rd',
				shipping_city: 'Leeds',
				shipping_postcode: 'LS1 1AA',
			},
		} );
		expect( await posted.text() ).not.toContain( 'Job site saved.' );
		await bob.close();

		const alice = await portalContext( browser, 'alice' );
		const page = await alice.newPage();
		await page.goto( `/my-account/job-sites/${ ids.sites.smith }/edit/`, { waitUntil: 'domcontentloaded' } );
		await expect( page.locator( '#perfportal_name' ) ).toHaveValue( 'Smith residence' );
		await alice.close();
	} );
} );

const CSV_HEADER = 'name,address_1,city,state,postcode,country\n';
const csvOf = ( name: string ) => ( { name: 'new-sites.csv', mimeType: 'text/csv', buffer: Buffer.from( `${ CSV_HEADER }${ name },9 Elm St,Toronto,ON,M4C 1A1,CA\n` ) } );

// The v0.2 pages (SPEC §12): job-sites/import/ and the export POST, and WooCommerce → Orders with perfportal_site.
// The server routes are AccessMatrixTest's (PHPUnit); these are the page rows, each as the four users.
test.describe( 'Access matrix: import, export and the Orders filter (F9, F10, v0.2)', () => {
	test.setTimeout( 300_000 );

	let ids: PortalIds;
	const orderRow = ( id: number ) => `#the-list tr#order-${ id }, #the-list tr#post-${ id }`;
	const ordersList = '/wp-admin/admin.php?page=wc-orders&perfportal_site=Smith';

	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		wpCli( 'rewrite flush' );
		ids = seedPortal();
		wpCli( `eval 'get_userdata( ${ ids.users.sam } )->add_cap( "edit_shop_orders" );'` );
	} );

	test.afterAll( () => clearPortal() );

	test( 'a logged-out visitor gets the login form from the import page, and an import or export POST changes and returns nothing', async ( { browser } ) => {
		const context = await portalContext( browser, null );
		const page = await context.newPage();
		await page.goto( '/my-account/job-sites/import/', { waitUntil: 'domcontentloaded' } );
		await expect( page.locator( 'form.woocommerce-form-login' ) ).toBeVisible();
		await expect( page.locator( '#perfportal_file' ) ).toHaveCount( 0 );
		await expectNoAliceSite( page, 'import page, logged out' );

		const before = wpCli( 'eval \'global $wpdb; echo $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}perfportal_sites" );\'' );
		const export_ = await context.request.post( '/my-account/job-sites/', { form: { perfportal_action: 'export', perfportal_nonce: 'x' } } );
		expect( export_.headers()[ 'content-type' ] ?? '' ).not.toContain( 'text/csv' );
		expect( await export_.text() ).not.toContain( 'Smith residence' );
		await context.request.post( '/my-account/job-sites/import/', { multipart: { perfportal_action: 'import', perfportal_nonce: 'x', perfportal_file: csvOf( 'Visitor import' ) } } );
		expect( wpCli( 'eval \'global $wpdb; echo $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}perfportal_sites" );\'' ) ).toBe( before );
		await context.close();
	} );

	for ( const who of [ 'bob', 'sam', 'alice' ] as const ) {
		test( `${ who } imports into and exports from his own job sites only`, async ( { browser } ) => {
			const context = await portalContext( browser, who );
			const page = await context.newPage();
			await page.goto( '/my-account/job-sites/import/', { waitUntil: 'domcontentloaded' } );
			await page.locator( '#perfportal_file' ).setInputFiles( csvOf( `Imported by ${ who }` ) );
			await page.getByRole( 'button', { name: 'Import job sites' } ).click();
			await expect( page.getByText( '1 job site imported.' ) ).toBeVisible();
			await expect( page.getByText( `Imported by ${ who }` ) ).toBeVisible();
			if ( who !== 'alice' ) {
				await expectNoAliceSite( page, `${ who } after his import` );
			}

			const [ download ] = await Promise.all( [ page.waitForEvent( 'download' ), page.getByRole( 'button', { name: 'Export job sites' } ).click() ] );
			const file = readFileSync( ( await download.path() ) as string, 'utf8' );
			expect( file ).toContain( `Imported by ${ who }` );
			for ( const other of [ 'bob', 'sam', 'alice' ].filter( ( n ) => n !== who ) ) {
				expect( file ).not.toContain( `Imported by ${ other }` );
			}
			if ( who !== 'alice' ) {
				expect( file ).not.toContain( 'Smith residence' );
			}
			await context.close();
		} );
	}

	test( "alice's list holds only her own imports, not bob's or sam's", async ( { browser } ) => {
		const context = await portalContext( browser, 'alice' );
		const page = await context.newPage();
		await page.goto( '/my-account/job-sites/', { waitUntil: 'domcontentloaded' } );
		const html = await page.content();
		expect( html ).toContain( 'Smith residence' );
		expect( html ).not.toContain( 'Imported by bob' );
		expect( html ).not.toContain( 'Imported by sam' );
		await context.close();
	} );

	test( 'the Orders list with perfportal_site: the visitor is sent to log in and nothing of ours runs', async ( { browser } ) => {
		const context = await portalContext( browser, null );
		const page = await context.newPage();
		await page.goto( ordersList, { waitUntil: 'domcontentloaded' } );
		await expect( page.locator( '#loginform' ) ).toBeVisible();
		await expect( page.locator( '.perfportal-chip, #perfportal-site-filter' ) ).toHaveCount( 0 );
		await expectNoAliceSite( page, 'Orders list, logged out' );
		await context.close();
	} );

	for ( const who of [ 'bob', 'alice' ] as const ) {
		test( `the Orders list with perfportal_site as ${ who } is refused by WooCommerce, with no list and no job site`, async ( { browser } ) => {
			const context = await portalContext( browser, who );
			const page = await context.newPage();
			await page.goto( ordersList, { waitUntil: 'domcontentloaded' } );
			// WooCommerce keeps customers out of wp-admin (it shows them My Account): nothing of ours or of the list is there.
			await expect( page.locator( '#the-list, .perfportal-chip, #perfportal-site-filter' ) ).toHaveCount( 0 );
			await expectNoAliceSite( page, `Orders list, ${ who }` );
			await context.close();
		} );
	}

	test( "sam's Orders list with perfportal_site is filtered to alice's linked orders, not bob's", async ( { browser } ) => {
		const context = await portalContext( browser, 'sam' );
		const page = await context.newPage();
		await page.goto( ordersList, { waitUntil: 'domcontentloaded' } );
		await expect( page.getByText( 'Job site: Smith' ) ).toBeVisible();
		await expect( page.locator( '#the-list tr' ).first() ).toBeVisible();
		await expect( page.locator( orderRow( ids.orders.alice[ 0 ] ) ) ).toHaveCount( 1 );
		for ( const id of ids.orders.bob ) {
			await expect( page.locator( orderRow( id ) ) ).toHaveCount( 0 );
		}
		await context.close();
	} );
} );
