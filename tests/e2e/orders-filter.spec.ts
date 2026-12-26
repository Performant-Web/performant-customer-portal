import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli } from './utils/debug-log';

const PLUGIN = 'performant-customer-portal-for-woocommerce/performant-customer-portal-for-woocommerce';

// The F10 main flow (SPEC §8): staff filter WooCommerce → Orders by job site, then clear the filter.
test.describe( 'Orders list filter', () => {
	test( 'staff type the start of a job site name, see its orders and the chip, and clear it', async ( { admin, page, requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );

		const stamp = Date.now();
		const login = `ordersfilter${ stamp }`;
		const user = await requestUtils.rest< { id: number } >( {
			method: 'POST',
			path: '/wp/v2/users',
			data: { username: login, email: `${ login }@example.test`, password: `Pw-${ stamp }-aA1!`, roles: [ 'customer' ] },
		} );
		// A name no other spec uses, so the match is only this test's job site.
		const name = `Smith res${ stamp }`;
		const php =
			'use Performant\\CustomerPortal\\{OrderLinks,SiteRepository};' +
			`$u=${ user.id };` +
			`$s=SiteRepository::insert($u,array("name"=>"${ name }","address_1"=>"12 Oak St","city"=>"Toronto","state"=>"ON","postcode"=>"M4C 1A1","country"=>"CA"));` +
			'$ids=array();for($i=0;$i<2;$i++){$o=wc_create_order(array("customer_id"=>$u));$o->set_status("processing");$o->save();OrderLinks::link($o,$s,$u);$ids[]=$o->get_id();}' +
			'echo implode(",",$ids);';
		const ids = testsCli( `wp eval '${ php }'` ).trim().split( ',' );

		await admin.visitAdminPage( 'admin.php', 'page=wc-orders' );
		await page.getByRole( 'searchbox', { name: 'Job site' } ).fill( name );
		await page.getByRole( 'searchbox', { name: 'Job site' } ).press( 'Enter' );

		await expect( page ).toHaveURL( /perfportal_site=/ );
		await expect( page.getByText( `Job site: ${ name }` ) ).toBeVisible();
		const rows = page.locator( '#the-list tr' );
		await expect( rows ).toHaveCount( 2 );
		for ( const id of ids ) {
			await expect( page.locator( `#the-list tr#order-${ id }, #the-list tr#post-${ id }` ) ).toHaveCount( 1 );
		}

		await page.getByRole( 'link', { name: 'Clear the job site filter' } ).click();
		await expect( page ).not.toHaveURL( /perfportal_site=/ );
		await expect( page.getByText( `Job site: ${ name }` ) ).toHaveCount( 0 );
	} );
} );
