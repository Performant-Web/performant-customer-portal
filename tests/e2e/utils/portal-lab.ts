import type { Browser, BrowserContext } from '@playwright/test';
import { submitLoginForm } from './login';
import { testsCli } from './debug-log';

const PLUGIN_DIR = 'wp-content/plugins/performant-customer-portal-for-woocommerce';

/**
 * The portal lab's mu-plugin (tests/e2e/fixtures/portal-lab.php, SPEC §12): `on` copies it into the tests site's
 * mu-plugins with an empty cache, `off` removes it and the cache folder.
 */
export function portalLab( action: 'on' | 'off' ): void {
	testsCli(
		action === 'on'
			? `mkdir -p wp-content/mu-plugins && rm -rf wp-content/uploads/perfportal-lab-cache && cp ${ PLUGIN_DIR }/tests/e2e/fixtures/portal-lab.php wp-content/mu-plugins/perfportal-lab.php`
			: 'rm -f wp-content/mu-plugins/perfportal-lab.php && rm -rf wp-content/uploads/perfportal-lab-cache'
	);
}

export type PortalIds = {
	users: Record< 'alice' | 'bob' | 'sam' | 'admin', number >;
	sites: Record< 'smith' | 'lake' | 'old' | 'bob_depot' | 'bob_yard' | 'sam_shed', number >;
	products: Record< 'simple' | 'variable' | 'variation', number >;
	orders: Record< 'alice' | 'bob', number[] >;
};

export const PORTAL_PASSWORD = 'password';

/** Make the product fixture (tests/fixtures/portal) and return its ids. */
export function seedPortal(): PortalIds {
	const out = testsCli( `wp eval-file ${ PLUGIN_DIR }/tests/fixtures/portal/seed.php seed` );
	const json = out.trim().split( '\n' ).pop() ?? '';
	return JSON.parse( json ) as PortalIds;
}

/** Remove the product fixture. */
export function clearPortal(): void {
	testsCli( `wp eval-file ${ PLUGIN_DIR }/tests/fixtures/portal/seed.php clear` );
}

/** A fresh browser context logged in as one of the fixture's users (alice, bob, sam), or a logged-out one for `null`. */
export async function portalContext( browser: Browser, login: string | null ): Promise< BrowserContext > {
	const context = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
	if ( login ) {
		await submitLoginForm( await context.newPage(), login, PORTAL_PASSWORD );
	}
	return context;
}
