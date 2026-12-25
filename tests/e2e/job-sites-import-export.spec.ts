import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { readFileSync } from 'fs';
import { clearPortal, portalContext, seedPortal } from './utils/portal-lab';
import { setPluginStatus } from './utils/main-flow';
import { wpCli } from './utils/debug-log';

// The F9 main flow (SPEC §8): a customer exports her job sites, then imports a file of new ones.
test.describe( 'Job sites export and import', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		wpCli( 'rewrite flush' );
		seedPortal();
	} );

	test.afterAll( () => clearPortal() );

	test( 'export from the list, import a two-row file', async ( { browser } ) => {
		const context = await portalContext( browser, 'alice' );
		const page = await context.newPage();
		await page.goto( '/my-account/job-sites/' );

		const [ download ] = await Promise.all( [
			page.waitForEvent( 'download' ),
			page.getByRole( 'button', { name: 'Export job sites' } ).click(),
		] );
		const exported = readFileSync( ( await download.path() ) as string, 'utf8' );
		expect( exported.split( '\n' )[ 0 ] ).toBe( 'name,reference,company,address_1,address_2,city,state,postcode,country,status' );
		expect( exported ).toContain( 'Smith residence' );

		await page.getByRole( 'link', { name: 'Import job sites' } ).click();
		await page.locator( '#perfportal_file' ).setInputFiles( {
			name: 'new-sites.csv',
			mimeType: 'text/csv',
			buffer: Buffer.from( 'name,address_1,city,state,postcode,country\nImported one,1 Oak St,Toronto,ON,M4C 1A1,CA\nImported two,2 Oak St,Toronto,ON,M4C 1A1,CA\n' ),
		} );
		await page.getByRole( 'button', { name: 'Import job sites' } ).click();
		await expect( page.getByText( '2 job sites imported.' ) ).toBeVisible();
		await expect( page.locator( 'tr', { hasText: 'Imported one' } ) ).toHaveCount( 1 );
		await expect( page.locator( 'tr', { hasText: 'Imported two' } ) ).toHaveCount( 1 );
		await context.close();
	} );
} );
