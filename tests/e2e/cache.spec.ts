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
