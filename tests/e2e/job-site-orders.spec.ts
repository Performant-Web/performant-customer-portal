import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { submitLoginForm } from './utils/login';
import { testsCli } from './utils/debug-log';

const PLUGIN = 'performant-customer-portal-for-woocommerce/performant-customer-portal-for-woocommerce';

// The F2 main flow (SPEC §8): a job site's page lists its orders, newest first.
test.describe( 'Job site orders', () => {
	test( 'the job site page lists its orders and the order links to the view-order page', async ( { admin, browser, requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		await admin.visitAdminPage( 'plugins.php' );

		const login = `siteorders${ Date.now() }`;
		const password = `Pw-${ Date.now() }-aA1!`;
		const user = await requestUtils.rest< { id: number } >( {
			method: 'POST',
			path: '/wp/v2/users',
			data: { username: login, email: `${ login }@example.test`, password, roles: [ 'customer' ] },
		} );

		const php =
			'use Performant\\CustomerPortal\\{OrderLinks,SiteRepository};' +
			`$u=${ user.id };` +
			'$s=SiteRepository::insert($u,array("name"=>"Smith residence","address_1"=>"12 Oak St","city"=>"Toronto","state"=>"ON","postcode"=>"M4C 1A1","country"=>"CA"));' +
			'foreach(array("2026-01-01 10:00:00","2026-02-01 10:00:00") as $d){$o=wc_create_order(array("customer_id"=>$u));$o->set_date_created($d);$o->set_status("processing");$o->save();OrderLinks::link($o,$s,$u);}';
		testsCli( `wp eval '${ php }'` );

		const context = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const page = await context.newPage();
		await submitLoginForm( page, login, password );

		await page.goto( '/my-account/job-sites/' );
		const row = page.locator( 'tr', { hasText: 'Smith residence' } );
		await expect( row.locator( 'td' ).nth( 2 ) ).toHaveText( '2' );
		await row.getByRole( 'link', { name: 'Smith residence' } ).click();

		const orders = page.locator( 'table.woocommerce-MyAccount-orders tbody tr' );
		await expect( orders ).toHaveCount( 2 );
		await expect( orders.nth( 0 ) ).toContainText( 'February 1, 2026' );
		await expect( orders.nth( 1 ) ).toContainText( 'January 1, 2026' );

		await orders.nth( 0 ).locator( 'td' ).first().getByRole( 'link' ).click();
		await expect( page ).toHaveURL( /\/my-account\/view-order\/\d+\// );
		await context.close();
	} );
} );
