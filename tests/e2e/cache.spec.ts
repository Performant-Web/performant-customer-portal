import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearPortal, portalContext, portalLab, seedPortal, type PortalIds } from './utils/portal-lab';
import { setPluginStatus } from './utils/main-flow';
import { wpCli } from './utils/debug-log';

// Must never 2 (SPEC §6, §12): with the lab's naive page cache on and WooCommerce's own no-cache handling
// unhooked, a portal page is never kept. alice loads first; everyone else loads the same URLs after her.
test.describe( 'Naive page cache', () => {
	let ids: PortalIds;

	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		wpCli( 'rewrite flush' ); // The endpoint's rewrite rule.
		wpCli( 'option update woocommerce_coming_soon no' ); // A coming-soon page is sent with no-cache headers.
		ids = seedPortal();
		portalLab( 'on' );
	} );

	test.afterAll( () => {
		portalLab( 'off' );
		clearPortal();
	} );

	test( 'no portal page of alice is ever served to anyone else', async ( { browser } ) => {
		test.setTimeout( 400_000 );
		const paths = [ '/my-account/job-sites/', `/my-account/job-sites/${ ids.sites.smith }/`, '/my-account/orders/' ];
		const names = [ 'Smith residence', 'Lake house', 'Old job' ];

		const alice = await portalContext( browser, 'alice' );
		const page = await alice.newPage();
		for ( const path of paths ) {
			const response = await page.goto( path, { waitUntil: 'domcontentloaded' } );
			const headers = response?.headers() ?? {};
			expect( headers[ 'cache-control' ], path ).toContain( 'no-store' );
			expect( headers[ 'cache-control' ], path ).toContain( 'private' );
			expect( headers[ 'x-portal-lab-ours' ], `${ path } carries our headers` ).toBe( '1' );
		}
		await alice.close();

		// The logged-out visitor goes last: WooCommerce's handling is off, so the login form it gets may be stored.
		for ( const who of [ 'bob', 'sam', null ] ) {
			const context = await portalContext( browser, who );
			const next = await context.newPage();
			for ( const path of paths ) {
				const response = await next.goto( path, { waitUntil: 'domcontentloaded' } );
				expect( response?.headers()[ 'x-portal-lab-cache' ], `${ who ?? 'visitor' } ${ path }` ).toBeUndefined();
				const html = await next.content();
				for ( const name of names ) {
					expect( html, `${ who ?? 'visitor' } ${ path }` ).not.toContain( name );
				}
			}
			await context.close();
		}
	} );

	// F9: the export is a POST, which the lab's cache never stores, so this checks what a real cache would see: the
	// response says no-store and private, and the customers who ask next get their own file and the visitor the login form.
	test( "alice's export is never served to the next user", async ( { browser } ) => {
		test.setTimeout( 200_000 );
		const exportAs = async ( who: string ) => {
			const context = await portalContext( browser, who );
			const page = await context.newPage();
			await page.goto( '/my-account/job-sites/?exportcheck=' + who, { waitUntil: 'domcontentloaded' } );
			const nonce = await page.locator( 'input[name="perfportal_nonce"]' ).first().inputValue();
			const response = await context.request.post( '/my-account/job-sites/', { form: { perfportal_action: 'export', perfportal_nonce: nonce } } );
			const result = { headers: response.headers(), body: await response.text() };
			await context.close();
			return result;
		};

		const alice = await exportAs( 'alice' );
		expect( alice.headers[ 'content-type' ] ).toContain( 'text/csv' );
		expect( alice.headers[ 'cache-control' ] ).toContain( 'no-store' );
		expect( alice.headers[ 'cache-control' ] ).toContain( 'private' );
		expect( alice.body ).toContain( 'Smith residence' );

		for ( const [ who, own ] of [ [ 'bob', 'Bob depot' ], [ 'sam', 'Sam shed' ] ] ) {
			const next = await exportAs( who );
			expect( next.body, who ).toContain( own );
			expect( next.body, who ).not.toContain( 'Smith residence' );
		}

		const visitor = await portalContext( browser, null );
		const page = await visitor.newPage();
		await page.goto( '/my-account/job-sites/?exportcheck=visitor', { waitUntil: 'domcontentloaded' } );
		await expect( page.locator( 'form.woocommerce-form-login' ) ).toBeVisible();
		expect( await page.content() ).not.toContain( 'Smith residence' );
		const posted = await visitor.request.post( '/my-account/job-sites/', { form: { perfportal_action: 'export', perfportal_nonce: 'x' } } );
		expect( posted.headers()[ 'content-type' ] ?? '' ).not.toContain( 'text/csv' );
		expect( await posted.text() ).not.toContain( 'Smith residence' );
		await visitor.close();
	} );

	test( 'the lab itself: a logged-out page is served from the cache on its second load', async ( { browser, requestUtils } ) => {
		const lab = await requestUtils.createPage( { title: 'Lab page', content: 'Nothing private here.', status: 'publish' } );
		const visitor = ( await portalContext( browser, null ) ).request;
		const url = `/?page_id=${ lab.id }`;
		const first = await visitor.get( url );
		expect( first.status() ).toBe( 200 );
		expect( first.headers()[ 'x-portal-lab-cache' ] ).toBeUndefined();
		const second = await visitor.get( url );
		expect( second.headers()[ 'x-portal-lab-cache' ], JSON.stringify( first.headers() ) ).toBe( 'hit' );
	} );
} );
