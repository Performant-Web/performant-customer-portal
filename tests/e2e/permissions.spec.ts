import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearPortal, portalContext, seedPortal } from './utils/portal-lab';
import { setPluginStatus } from './utils/main-flow';
import { wpCli } from './utils/debug-log';

// F6 (SPEC §8, §12 "Our screen and settings"): WooCommerce → Customer Portal and its admin-post.php actions refuse
// a customer and a logged-out visitor, and nothing changes. A shop manager's and an administrator's access is screen.spec's.
const SCREEN = '/wp-admin/admin.php?page=performant-customer-portal';
const ACTIONS: Record< string, Record< string, string > > = {
	perfportal_settings: { label: 'Hacked', slug: 'hacked', checkout: '1', emails: '1', keep_data: '1' },
	perfportal_repair: {},
	perfportal_repair_cancel: {},
};

/** Every option of ours, and the repair's scheduled events: what a refused request must leave as it was. */
function snapshot(): string {
	const options = wpCli( 'option list --search="perfportal_*" --no-transients --fields=option_name,option_value --format=json --orderby=option_name' );
	const events = ( JSON.parse( wpCli( 'cron event list --fields=hook,args --format=json' ) ) as { hook: string }[] ).filter( ( event ) =>
		event.hook.startsWith( 'perfportal' )
	);
	return options + JSON.stringify( events );
}

test.describe( 'Permissions: our screen and its actions (F6)', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		seedPortal();
	} );

	test.afterAll( () => clearPortal() );

	for ( const who of [ 'alice', null ] as const ) {
		test( `as ${ who ?? 'a logged-out visitor' }: the screen and its actions are refused and nothing changes`, async ( { browser } ) => {
			const before = snapshot();
			const context = await portalContext( browser, who );
			const page = await context.newPage();

			const screen = await page.goto( SCREEN, { waitUntil: 'domcontentloaded' } );
			// 403, or a redirect away from wp-admin: WooCommerce sends a customer to My Account, WordPress a visitor to log in.
			const away = ! new URL( page.url() ).pathname.startsWith( '/wp-admin/' );
			expect( screen?.status() === 403 || away, `${ page.url() } answered ${ screen?.status() }` ).toBe( true );
			await expect( page.locator( '#perfportal-diagnostics' ) ).toHaveCount( 0 );
			await expect( page.getByLabel( 'Menu label in My account' ) ).toHaveCount( 0 );

			for ( const [ action, fields ] of Object.entries( ACTIONS ) ) {
				for ( const nonce of [ '', '0123456789' ] ) {
					const response = await context.request.post( '/wp-admin/admin-post.php', {
						form: { action, _wpnonce: nonce, ...fields },
						maxRedirects: 0,
					} );
					// Our handler's 403 for a customer; for a visitor WordPress has no admin_post_nopriv_ handler of ours: 400.
					expect( response.status(), `${ action } (nonce "${ nonce }")` ).toBe( who ? 403 : 400 );
				}
			}
			expect( snapshot() ).toBe( before );
			await context.close();
		} );
	}
} );
