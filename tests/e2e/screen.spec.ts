import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { submitLoginForm } from './utils/login';
import { testsCli } from './utils/debug-log';

const PLUGIN = 'performant-customer-portal-for-woocommerce/performant-customer-portal-for-woocommerce';

// A fixed test customer: the spec must not depend on the clock or on what other specs leave behind.
const CUSTOMER = 'perfportal-screen-customer';
const CUSTOMER_PASSWORD = 'password';
const CUSTOMER_EMAIL = 'perfportal-screen-customer@example.test';
const DEFAULT_LABEL = 'Job sites';

type Rest = { rest: ( options: { method: string; path: string; data?: object } ) => Promise< unknown > };

async function findCustomerId( requestUtils: Rest ): Promise< number | undefined > {
	// The query goes in the path: the default page holds 10 users, so a search must be exact.
	const users = ( await requestUtils.rest( { method: 'GET', path: `/wp/v2/users?search=${ CUSTOMER }&per_page=100&context=edit` } ) ) as Array< { id: number; username: string } >;
	return users.find( ( user ) => user.username === CUSTOMER )?.id;
}

// The F6 main flow (SPEC §8): the status line, a setting saved, and the customer's menu showing it.
test.describe( 'Customer Portal screen', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		// The org specs (tests/e2e/org/) call deleteAllPages(), which removes WooCommerce's My Account page, and they
		// run before this spec: put the page back (WooCommerce's own installer, a no-op while it exists).
		testsCli( "wp eval 'WC_Install::create_pages(); flush_rewrite_rules( false );'" );
		// Active before any test runs, so afterEach always finds the settings screen, even after a failed test.
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		const id = await findCustomerId( requestUtils );
		const data = { password: CUSTOMER_PASSWORD, email: CUSTOMER_EMAIL, roles: [ 'customer' ] };
		if ( id === undefined ) {
			await requestUtils.rest( { method: 'POST', path: '/wp/v2/users', data: { username: CUSTOMER, ...data } } );
		} else {
			await requestUtils.rest( { method: 'PUT', path: `/wp/v2/users/${ id }`, data } );
		}
	} );

	test.afterAll( async ( { requestUtils } ) => {
		const id = await findCustomerId( requestUtils );
		if ( id !== undefined ) {
			await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/users/${ id }?force=true&reassign=1` } );
		}
	} );

	// Runs after a failed assertion too, so later specs still see the default menu label.
	test.afterEach( async ( { admin, page } ) => {
		await admin.visitAdminPage( 'admin.php', 'page=performant-customer-portal' );
		await page.getByLabel( 'Menu label in My account' ).fill( DEFAULT_LABEL );
		await page.getByRole( 'button', { name: 'Save changes' } ).click();
		await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();
	} );

	test( 'change the menu label and see it in My Account', async ( { admin, page, browser } ) => {
		await admin.visitAdminPage( 'admin.php', 'page=performant-customer-portal' );
		await expect( page.getByRole( 'heading', { name: 'Customer Portal', level: 1 } ) ).toBeVisible();
		// Exactly one status line, whatever the store holds; the text is covered by PHPUnit (StatusTest).
		await expect( page.locator( '.wrap h1 ~ .notice.inline' ) ).toHaveCount( 1 );

		await page.getByLabel( 'Menu label in My account' ).fill( 'Projects' );
		await page.getByRole( 'button', { name: 'Save changes' } ).click();
		await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();
		await expect( page.getByLabel( 'Menu label in My account' ) ).toHaveValue( 'Projects' );

		const context = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const customer = await context.newPage();
		await submitLoginForm( customer, CUSTOMER, CUSTOMER_PASSWORD );
		// The HTML is enough, as in the other specs: the page's own assets can be slow to finish loading.
		await customer.goto( '/my-account/', { waitUntil: 'domcontentloaded' } );
		await expect( customer.locator( '.woocommerce-MyAccount-navigation' ).getByText( 'Projects' ) ).toBeVisible();
		await context.close();
	} );
} );
