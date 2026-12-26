import path from 'node:path';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Page } from '@playwright/test';
import { clearPortal, portalContext, seedPortal, type PortalIds } from './utils/portal-lab';
import { setPluginStatus } from './utils/main-flow';
import { wpCli } from './utils/debug-log';

// F1 and QUALITY's a11y.spec (SPEC §12): axe-core finds no serious or critical violation on the Job sites list, the add
// and edit forms, a job site page and our admin screen. The check covers what we print: My Account's content area and
// the screen's .wrap; the theme's header and footer and the rest of wp-admin aren't ours.
// The state field's combobox is WooCommerce's selectWoo (wc-country-select, as on its own Addresses page): its empty
// rendered value has no name until a state is chosen. That's WooCommerce's markup, so it's left out.
// axe-core is the copy already in node_modules (a dependency of @wordpress/scripts' tooling and of lighthouse).
const AXE = path.join( process.cwd(), 'node_modules', 'axe-core', 'axe.min.js' );

type Violation = { id: string; impact: string | null; help: string; nodes: { target: string[] }[] };

async function seriousViolations( page: Page, scope: string ): Promise< string[] > {
	await expect( page.locator( scope ).first() ).toBeVisible();
	await page.addScriptTag( { path: AXE } );
	const violations = await page.evaluate( async ( include ) => {
		// @ts-expect-error axe is the global the script above adds.
		const result = await window.axe.run( { include: [ include ], exclude: [ '.select2-container' ] }, { runOnly: { type: 'tag', values: [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa' ] } } );
		return result.violations as Violation[];
	}, scope );
	return violations
		.filter( ( v ) => v.impact === 'serious' || v.impact === 'critical' )
		.map( ( v ) => `${ v.impact } ${ v.id }: ${ v.help } (${ v.nodes.map( ( n ) => n.target.join( ' ' ) ).join( ', ' ) })` );
}

test.describe( 'Accessibility (F1, F6)', () => {
	let ids: PortalIds;

	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		wpCli( 'rewrite flush' );
		ids = seedPortal();
		// The staff screen needs WooCommerce's order capability on sam, as in customer-sites.spec.
		wpCli( `eval 'get_userdata( ${ ids.users.sam } )->add_cap( "edit_shop_orders" );'` );
	} );

	test.afterAll( () => clearPortal() );

	test( 'the Job sites list, the add and edit forms and a job site page', async ( { browser } ) => {
		const context = await portalContext( browser, 'alice' );
		const page = await context.newPage();
		for ( const route of [ '', 'new/', `${ ids.sites.smith }/edit/`, `${ ids.sites.smith }/` ] ) {
			const response = await page.goto( `/my-account/job-sites/${ route }`, { waitUntil: 'load' } );
			expect( response?.status(), route ).toBe( 200 );
			expect( await seriousViolations( page, '.woocommerce-MyAccount-content' ), `job-sites/${ route }` ).toEqual( [] );
		}
		await context.close();
	} );

	// F9: the import page, then the same page after a refused file (SPEC §8, §12).
	test( 'the import page and its error state after a refused file (F9)', async ( { browser } ) => {
		const context = await portalContext( browser, 'alice' );
		const page = await context.newPage();
		const response = await page.goto( '/my-account/job-sites/import/', { waitUntil: 'load' } );
		expect( response?.status() ).toBe( 200 );
		expect( await seriousViolations( page, '.woocommerce-MyAccount-content' ), 'import page' ).toEqual( [] );

		await page.locator( '#perfportal_file' ).setInputFiles( { name: 'notes.txt', mimeType: 'text/plain', buffer: Buffer.from( 'not a csv' ) } );
		await page.getByRole( 'button', { name: 'Import job sites' } ).click();
		await expect( page.getByRole( 'alert' ) ).toContainText( /This file can.t be imported/ );
		expect( await seriousViolations( page, '.woocommerce-MyAccount-content' ), 'import page, after a refused file' ).toEqual( [] );
		await context.close();
	} );

	test( 'WooCommerce → Customer Portal', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'admin.php', 'page=performant-customer-portal' );
		expect( await seriousViolations( page, '#wpbody-content .wrap' ) ).toEqual( [] );
	} );

	// F11: sam (shop staff) on alice's job sites, the list, the add form and the edit form (SPEC §8).
	test( 'WooCommerce staff job-sites screen (F11)', async ( { browser } ) => {
		const context = await portalContext( browser, 'sam' );
		const page = await context.newPage();
		const base = `/wp-admin/admin.php?page=perfportal-customer-sites&customer=${ ids.users.alice }`;
		for ( const query of [ '', '&view=new', `&view=edit&site=${ ids.sites.smith }` ] ) {
			const response = await page.goto( base + query, { waitUntil: 'load' } );
			expect( response?.status(), query ).toBe( 200 );
			expect( await seriousViolations( page, '#wpbody-content .wrap' ), `staff screen${ query }` ).toEqual( [] );
		}
		await context.close();
	} );
} );
