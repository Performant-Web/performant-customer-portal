import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Page } from '@playwright/test';
import { clearPortal, portalContext, seedPortal, type PortalIds } from './utils/portal-lab';
import { setPluginStatus } from './utils/main-flow';
import { wpCli } from './utils/debug-log';

// The access matrix for F1's pages (SPEC §12): the list, alice's job site page and its edit form, as a
// logged-out visitor, bob, sam and alice. The server routes are AccessMatrixTest's (PHPUnit).
const NAMES = { alice: [ 'Smith residence', 'Lake house' ], bob: [ 'Bob depot', 'Bob yard' ], sam: [ 'Sam shed' ] };
const ALICE_NAMES = [ ...NAMES.alice, 'Old job', '12 Oak St' ];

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

	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		wpCli( 'rewrite flush' ); // The endpoint's rewrite rule.
		ids = seedPortal();
	} );

	test.afterAll( () => clearPortal() );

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
} );
