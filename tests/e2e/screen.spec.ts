import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { submitLoginForm } from './utils/login';

const PLUGIN = 'performant-customer-portal-for-woocommerce/performant-customer-portal-for-woocommerce';

// The F6 main flow (SPEC §8): the status line, a setting saved, and the customer's menu showing it.
test.describe( 'Customer Portal screen', () => {
	test( 'change the menu label and see it in My Account', async ( { admin, page, browser, requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		await admin.visitAdminPage( 'admin.php', 'page=performant-customer-portal' );
		await expect( page.getByRole( 'heading', { name: 'Customer Portal', level: 1 } ) ).toBeVisible();
		await expect( page.locator( '.notice-info', { hasText: 'No job sites yet.' } ) ).toBeVisible();

		await page.getByLabel( 'Menu label in My account' ).fill( 'Projects' );
		await page.getByRole( 'button', { name: 'Save changes' } ).click();
		await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();
		await expect( page.getByLabel( 'Menu label in My account' ) ).toHaveValue( 'Projects' );

		const login = `screen${ Date.now() }`;
		const password = `Pw-${ Date.now() }-aA1!`;
		await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/users',
			data: { username: login, email: `${ login }@example.test`, password, roles: [ 'customer' ] },
		} );
		const context = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const customer = await context.newPage();
		await submitLoginForm( customer, login, password );
		await customer.goto( '/my-account/' );
		await expect( customer.locator( '.woocommerce-MyAccount-navigation' ).getByText( 'Projects' ) ).toBeVisible();
		await context.close();

		// Put the default back for the other specs.
		await page.getByLabel( 'Menu label in My account' ).fill( 'Job sites' );
		await page.getByRole( 'button', { name: 'Save changes' } ).click();
		await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();
	} );
} );
