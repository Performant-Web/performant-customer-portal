import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { submitLoginForm } from './utils/login';
import { clearPortal, portalContext, seedPortal } from './utils/portal-lab';
import { setPluginStatus } from './utils/main-flow';
import { wpCli } from './utils/debug-log';

const PLUGIN = 'performant-customer-portal-for-woocommerce/performant-customer-portal-for-woocommerce';

// The F1 main flow (SPEC §8): a customer adds, sees, archives and restores a job site.
test.describe( 'Job sites', () => {
	test( 'add, view, archive and restore a job site', async ( { admin, browser, requestUtils } ) => {
		// Other specs switch the plugin off and on; the endpoint's rewrite rule is flushed when Plugins loads.
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		await admin.visitAdminPage( 'plugins.php' );

		const login = `jobsites${ Date.now() }`;
		const password = `Pw-${ Date.now() }-aA1!`;
		await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/users',
			data: { username: login, email: `${ login }@example.test`, password, roles: [ 'customer' ] },
		} );

		const context = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const page = await context.newPage();
		await submitLoginForm( page, login, password );

		const sites = await page.goto( '/my-account/job-sites/' );
		expect( sites?.status() ).toBe( 200 );
		const cache = sites?.headers()[ 'cache-control' ] ?? '';
		expect( cache ).toContain( 'no-store' );
		expect( cache ).toContain( 'private' );
		await expect( page.getByText( /You haven.t added any job sites yet\./ ) ).toBeVisible();
		const items = await page.locator( '.woocommerce-MyAccount-navigation li' ).allInnerTexts();
		expect( items[ items.findIndex( ( t ) => /^Orders/.test( t ) ) + 1 ] ).toMatch( /Job sites/ );

		await page.getByRole( 'link', { name: 'Add a job site' } ).first().click();
		await page.locator( '#perfportal_name' ).fill( 'Smith residence' );
		await page.locator( '#perfportal_reference' ).fill( 'J-104' );
		await page.locator( '#shipping_country' ).selectOption( 'CA' );
		await page.locator( '#shipping_address_1' ).fill( '12 Oak St' );
		await page.locator( '#shipping_city' ).fill( 'Toronto' );
		await page.locator( '#shipping_state' ).selectOption( 'ON' );
		await page.locator( '#shipping_postcode' ).fill( 'M4C 1A1' );
		await page.getByRole( 'button', { name: 'Save job site' } ).click();
		await expect( page.getByText( 'Job site saved.' ) ).toBeVisible();
		await expect( page.getByRole( 'heading', { name: 'Smith residence' } ) ).toBeVisible();

		await page.getByRole( 'link', { name: /Job sites|Back/ } ).first().click();
		const row = page.locator( 'tr', { hasText: 'Smith residence' } );
		await expect( row ).toContainText( 'J-104' );
		await expect( row ).toContainText( 'Toronto, M4C 1A1' );

		await row.getByRole( 'button', { name: 'Archive' } ).click();
		await expect( page.getByText( /Job site archived\. It won.t be offered at checkout\./ ) ).toBeVisible();
		await page.getByRole( 'link', { name: 'Archived job sites (1)' } ).click();
		await page.locator( 'tr', { hasText: 'Smith residence' } ).getByRole( 'button', { name: 'Restore' } ).click();
		await expect( page.getByText( 'Job site restored.' ) ).toBeVisible();
		await context.close();
	} );

	// #123: themes whose responsive table CSS hides `tbody th` dropped the job site name from each card on phones.
	test.describe( 'at 390 px', () => {
		test.beforeAll( async ( { requestUtils } ) => {
			await setPluginStatus( requestUtils, 'active' );
			wpCli( 'rewrite flush' );
			seedPortal();
		} );

		test.afterAll( () => clearPortal() );

		test( 'each job site card shows its name', async ( { browser } ) => {
			const context = await portalContext( browser, 'alice' );
			const page = await context.newPage();
			await page.setViewportSize( { width: 390, height: 844 } );
			await page.goto( '/my-account/job-sites/' );
			for ( const name of [ 'Smith residence', 'Lake house' ] ) {
				const row = page.locator( 'tbody tr', { hasText: name } );
				await expect( row ).toHaveCount( 1 );
				await expect( row.getByRole( 'link', { name } ) ).toBeVisible();
			}
			await context.close();
		} );
	} );
} );
