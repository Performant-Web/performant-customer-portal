import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { securityProbe, wpCli } from '../utils/debug-log';
import { setPluginStatus } from '../utils/main-flow';
import { clearPortal, portalContext, seedPortal } from '../utils/portal-lab';

// Org pain suite, security (QUALITY §3, SPEC §13): every entry point of ours refuses anonymous users,
// subscribers and requests without a valid nonce, and nothing changes. An empty plugin has none. The
// PR that adds one (a REST route, an admin-ajax or admin-post action) lists it here and adds its
// refusals: anonymous, a subscriber with their own valid nonce, and the administrator with a missing
// or wrong one. tests/e2e/fixtures/security-probe.php lists our hooks and routes, and gives a user's
// own nonce for an action (`nonce_for`).
const REST: string[] = [];
const AJAX: string[] = [];
const ADMIN_POST: string[] = [ 'admin_post_perfportal_repair', 'admin_post_perfportal_repair_cancel', 'admin_post_perfportal_settings' ];

type Probe = { ajax: string[]; admin_post: string[]; rest: string[]; nonce: string };

test.describe( 'Org pain suite: our entry points', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		securityProbe( 'on' );
	} );

	test.afterAll( () => securityProbe( 'off' ) );

	/** Whether a repair is running, read from the site (a refused request must not start one). */
	const repairRunning = (): boolean =>
		wpCli( 'eval "echo json_encode( Performant\\\\CustomerPortal\\\\Jobs\\\\RepairJob::status()[\\"running\\"] );"' ).trim() === 'true';

	test( 'are the ones this spec checks', async ( { page } ) => {
		const response = await page.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe' );
		expect( response.status(), 'the security probe answers' ).toBe( 200 );
		const found = ( await response.json() ) as Probe;
		expect( found.rest, 'REST routes of ours (add them to this spec)' ).toEqual( REST );
		expect( found.ajax, 'admin-ajax actions of ours (add them to this spec)' ).toEqual( AJAX );
		expect( found.admin_post, 'admin-post actions of ours (add them to this spec)' ).toEqual( ADMIN_POST );
	} );

	test( 'perfportal_settings refuses anonymous requests and a wrong nonce', async ( { page, playwright, baseURL } ) => {
		const form = { action: 'perfportal_settings', label: 'Hacked', slug: 'hacked' };
		const anonymous = await playwright.request.newContext( { baseURL } );
		const refused = await anonymous.post( '/wp-admin/admin-post.php', { form, maxRedirects: 0 } );
		expect( refused.status(), 'anonymous' ).toBeGreaterThanOrEqual( 400 );
		await anonymous.dispose();

		const wrong = await page.request.post( '/wp-admin/admin-post.php', { form: { ...form, _wpnonce: 'wrong' }, maxRedirects: 0 } );
		expect( wrong.status(), 'wrong nonce' ).toBe( 403 );
	} );

	for ( const action of [ 'perfportal_repair', 'perfportal_repair_cancel' ] ) {
		test( `${ action } refuses anonymous requests, a customer with a valid nonce and an administrator's wrong nonce`, async ( { page, playwright, baseURL, browser } ) => {
			seedPortal();
			try {
				const anonymous = await playwright.request.newContext( { baseURL } );
				const refused = await anonymous.post( '/wp-admin/admin-post.php', { form: { action }, maxRedirects: 0 } );
				expect( refused.status(), 'anonymous' ).toBeGreaterThanOrEqual( 400 );
				await anonymous.dispose();

				const context = await portalContext( browser, 'alice' );
				const probe = await context.request.get( `/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=${ action }` );
				const { nonce } = ( await probe.json() ) as { nonce: string };
				expect( nonce, 'the customer has a nonce of their own' ).not.toBe( '' );
				const customer = await context.request.post( '/wp-admin/admin-post.php', { form: { action, _wpnonce: nonce }, maxRedirects: 0 } );
				expect( customer.status(), 'customer with a valid nonce' ).toBe( 403 );
				await context.close();

				const missing = await page.request.post( '/wp-admin/admin-post.php', { form: { action }, maxRedirects: 0 } );
				expect( missing.status(), 'no nonce' ).toBe( 403 );
				const wrong = await page.request.post( '/wp-admin/admin-post.php', { form: { action, _wpnonce: 'wrong' }, maxRedirects: 0 } );
				expect( wrong.status(), 'wrong nonce' ).toBe( 403 );
				expect( repairRunning(), 'no repair was started' ).toBe( false );
			} finally {
				clearPortal();
			}
		} );
	}
} );
