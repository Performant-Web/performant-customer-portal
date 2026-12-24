import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Browser, Page } from '@playwright/test';
import { clearPortal, portalContext, seedPortal } from './utils/portal-lab';
import { setPluginStatus } from './utils/main-flow';
import { wpCli } from './utils/debug-log';

// SPEC §12 "P4, Must never 3": My Account's menu, templates and markup before activation, while active and
// after deactivation. While active only our menu item, Orders column and view-order line differ (§6.3, F1, F2);
// after deactivation every page equals the one before activation and job-sites/ is gone (§14 Deactivate).

/** One page's comparable parts, and what of ours was taken out of it (counted, so each state can assert it). */
type PageCapture = {
	nav: string[];
	content: string;
	assets: string[];
	ours: { navItems: string[]; columnHeaders: string[]; columnCells: number; orderRows: number; lines: string[] };
};
type Capture = Record< string, PageCapture >;

const MONTHS = 'January|February|March|April|May|June|July|August|September|October|November|December';

/** Nonces and order dates are run data, not markup. */
function normalise( text: string ): string {
	return text
		.replace( /([?&](?:amp;)?_wpnonce=)[0-9a-f]+/gi, '$1NONCE' )
		.replace( new RegExp( `(?:${ MONTHS }) \\d{1,2}, \\d{4}`, 'g' ), 'DATE' )
		.replace( /\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}/g, 'DATETIME' );
}

async function capturePage( page: Page, path: string ): Promise< PageCapture > {
	const response = await page.goto( path, { waitUntil: 'domcontentloaded' } );
	expect( response?.status(), path ).toBe( 200 );
	const raw = await page.evaluate( () => {
		const navItems: string[] = [];
		const nav: string[] = [];
		document.querySelectorAll< HTMLAnchorElement >( '.woocommerce-MyAccount-navigation li a' ).forEach( ( a ) => {
			const item = `${ a.textContent?.trim() } ${ a.getAttribute( 'href' ) }`;
			( /\/job-sites\/$/.test( a.getAttribute( 'href' ) ?? '' ) ? navItems : nav ).push( item );
		} );
		const content = document.querySelector( '.woocommerce-MyAccount-content' )?.cloneNode( true ) as HTMLElement | undefined;
		// The Orders template indents each column, so a column's indentation goes with it; our line has none.
		const take = ( selector: string, indented = false ): string[] =>
			Array.from( content?.querySelectorAll( selector ) ?? [] ).map( ( el ) => {
				const gap = el.previousSibling;
				if ( indented && gap?.nodeType === Node.TEXT_NODE && ! gap.textContent?.trim() ) {
					gap.remove();
				}
				el.remove();
				return el.textContent?.trim() ?? '';
			} );
		const columnHeaders = take( 'th.woocommerce-orders-table__header-perfportal-job-site', true );
		const columnCells = take( '.woocommerce-orders-table__cell-perfportal-job-site', true ).length;
		const orderRows = content?.querySelectorAll( 'tr.woocommerce-orders-table__row' ).length ?? 0;
		const lines = take( 'p.perfportal-order-job-site' );
		content?.querySelectorAll< HTMLInputElement >( 'input[name*="nonce"]' ).forEach( ( input ) => input.setAttribute( 'value', 'NONCE' ) );
		const assets = Array.from( document.querySelectorAll( 'script[src], link[rel="stylesheet"]' ) ).map(
			( el ) => el.getAttribute( 'src' ) ?? el.getAttribute( 'href' ) ?? ''
		);
		return { nav, content: content?.outerHTML ?? '', assets, ours: { navItems, columnHeaders, columnCells, orderRows, lines } };
	} );
	expect( raw.content, `${ path } has My Account's content` ).not.toBe( '' );
	return { ...raw, nav: raw.nav.map( normalise ), content: normalise( raw.content ) };
}

/** Alice's five WooCommerce My Account pages (SPEC §10 "My Account pages other than ours"). */
async function capture( browser: Browser, orderId: number ): Promise< Capture > {
	const context = await portalContext( browser, 'alice' );
	const page = await context.newPage();
	const out: Capture = {};
	for ( const [ name, path ] of Object.entries( {
		dashboard: '/my-account/',
		orders: '/my-account/orders/',
		viewOrder: `/my-account/view-order/${ orderId }/`,
		addresses: '/my-account/edit-address/',
		accountDetails: '/my-account/edit-account/',
	} ) ) {
		out[ name ] = await capturePage( page, path );
	}
	await context.close();
	return out;
}

/** The parts that must be identical between two states. */
function comparable( pages: Capture ): Record< string, Omit< PageCapture, 'ours' > > {
	return Object.fromEntries( Object.entries( pages ).map( ( [ name, { nav, content, assets } ] ) => [ name, { nav, content, assets } ] ) );
}

function expectNoneOfOurs( pages: Capture ): void {
	for ( const [ name, { ours } ] of Object.entries( pages ) ) {
		expect( { ...ours, orderRows: 0 }, name ).toEqual( { navItems: [], columnHeaders: [], columnCells: 0, orderRows: 0, lines: [] } );
	}
}

test.describe( 'My Account unchanged but for our item, column and line (P4, Must never 3)', () => {
	test.setTimeout( 300_000 );

	test.afterAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		wpCli( 'rewrite flush' );
		clearPortal();
	} );

	test( 'before activation, while active and after deactivation', async ( { browser, requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' ); // The fixture needs our tables.
		const ids = seedPortal();
		const orderId = ids.orders.alice[ 0 ]; // Linked to the Smith residence.

		await setPluginStatus( requestUtils, 'inactive' );
		const before = await capture( browser, orderId );
		expectNoneOfOurs( before );

		await setPluginStatus( requestUtils, 'active' );
		wpCli( 'rewrite flush' ); // The endpoint's rewrite rule.
		const active = await capture( browser, orderId );

		await setPluginStatus( requestUtils, 'inactive' );
		const after = await capture( browser, orderId );
		expectNoneOfOurs( after );

		// While active: exactly one extra menu item, one column with a cell per order, one line on view-order.
		for ( const [ name, { ours } ] of Object.entries( active ) ) {
			expect( ours.navItems, `${ name }: our menu item` ).toEqual( [ expect.stringMatching( /^Job sites \S*\/my-account\/job-sites\/$/ ) ] );
			expect( ours.columnHeaders, `${ name }: our column` ).toEqual( name === 'orders' ? [ 'Job site' ] : [] );
			expect( ours.columnCells, `${ name }: our cells` ).toBe( name === 'orders' ? ours.orderRows : 0 );
			expect( ours.lines, `${ name }: our line` ).toEqual( name === 'viewOrder' ? [ expect.stringMatching( /^Job site: Smith residence/ ) ] : [] );
			for ( const url of active[ name ].assets ) {
				expect( url, `${ name }: no script or style of ours (§10)` ).not.toContain( 'performant-customer-portal' );
			}
		}
		expect( active.orders.ours.orderRows, 'the Orders tab lists alice\'s orders' ).toBeGreaterThan( 0 );

		// Nothing else differs while active, and after deactivation everything equals before.
		expect( comparable( active ), 'active, without our item, column and line, equals before' ).toEqual( comparable( before ) );
		expect( comparable( after ), 'after deactivation equals before' ).toEqual( comparable( before ) );

		const context = await portalContext( browser, 'alice' );
		const response = await ( await context.newPage() ).goto( '/my-account/job-sites/', { waitUntil: 'domcontentloaded' } );
		expect( response?.status(), 'job-sites/ is gone after deactivation (§14)' ).toBe( 404 );
		await context.close();
	} );
} );
