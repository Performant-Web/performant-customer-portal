import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { wpCli } from './utils/debug-log';
import { submitLoginForm } from './utils/login';

const SLUG = 'performant-customer-portal-for-woocommerce';
const PLUGIN = `${ SLUG }/${ SLUG }`;
const ASKS = /licen[cs]e key|api key|card number|create an account/i;

// SPEC §12 "Must never 4" and P5: activating creates no user or role, and nothing asks for an account, a key or a card.
test.describe( 'Fresh install', () => {
	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
	} );

	test( 'activating adds no user and no role', async ( { admin, page, requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'inactive' } } );
		const users = wpCli( 'user list --format=count' ).trim();
		const roles = wpCli( 'role list --fields=role --format=json' ).trim();
		expect( users ).not.toBe( '' );
		expect( roles ).toContain( 'administrator' );

		await admin.visitAdminPage( 'plugins.php' );
		await page.locator( `tr[data-plugin="${ PLUGIN }.php"]` ).getByRole( 'link', { name: /^Activate/ } ).click();
		await expect( page.locator( `tr[data-plugin="${ PLUGIN }.php"].active` ) ).toBeVisible();

		expect( wpCli( 'user list --format=count' ).trim() ).toBe( users );
		expect( wpCli( 'role list --fields=role --format=json' ).trim() ).toBe( roles );
	} );

	test( 'our screen and the Job sites page ask for nothing', async ( { admin, page, browser, requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		await admin.visitAdminPage( 'plugins.php' );
		await admin.visitAdminPage( 'admin.php', 'page=performant-customer-portal' );
		await expect( page.locator( 'body' ) ).toContainText( /customer portal/i );
		await expect( page.locator( '#wpbody-content input[type=password]' ) ).toHaveCount( 0 );
		expect( await page.locator( '#wpbody-content' ).innerText() ).not.toMatch( ASKS );

		const login = `fresh${ Date.now() }`;
		const password = `Pw-${ Date.now() }-aA1!`;
		const user = await requestUtils.rest< { id: number } >( {
			method: 'POST',
			path: '/wp/v2/users',
			data: { username: login, email: `${ login }@example.test`, password, roles: [ 'customer' ] },
		} );
		const context = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const customer = await context.newPage();
		await submitLoginForm( customer, login, password );
		await customer.goto( '/my-account/job-sites/', { waitUntil: 'domcontentloaded' } );
		await expect( customer.getByText( /job sites/i ).first() ).toBeVisible();
		const content = customer.locator( '.woocommerce-MyAccount-content' );
		await expect( content.locator( 'input[type=password], form.woocommerce-form-login, form.login' ) ).toHaveCount( 0 );
		expect( await content.innerText() ).not.toMatch( ASKS );
		await context.close();
		await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/users/${ user.id }`, params: { force: true, reassign: 1 } } );
	} );
} );
