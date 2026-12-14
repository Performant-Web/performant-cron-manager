import { test, expect, type Page } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eNoNags, e2eOutbound, e2eRunNow, ourLogLines, readDebugLog, wpCli } from '../utils/debug-log';

// Org pain suite (factory QUALITY §3 no-outbound.spec). SPEC §6.6, §12 P2, §13, AGENTS.md "Never":
// with default settings, nothing of ours calls any host but the site itself. The only requests
// we make are the loopbacks SPEC §8 declares (F3 Run now, F4 the spawn test). Requests from
// WordPress core or other plugins are listed in the output but are not ours to fail on.
const SLUG = 'performant-cron-manager';
const OUR_FILES = `/wp-content/plugins/${ SLUG }/`;

type Outbound = { host: string; path: string; origin: string; ours: boolean; local: boolean; request: string };

function recorded(): Outbound[] {
	return JSON.parse( e2eOutbound( 'read' ) ) as Outbound[];
}

/** Requests our files made to any host but the site's own: what this spec fails on. */
function offending( seen: Outbound[] ): Outbound[] {
	return seen.filter( ( entry ) => entry.ours && ! entry.local );
}

function listing( seen: Outbound[] ): string {
	return seen.map( ( e ) => `${ e.ours ? 'ours' : 'other' }\t${ e.host }\t${ e.path }\t${ e.origin }\t(${ e.request })` ).join( '\n' ) || '(none)';
}

/** Every Cron Manager tab, as the tab bar lists them (Action Scheduler only when it is loaded). */
async function visitEveryTab( page: Page, admin: { visitAdminPage: ( path: string ) => Promise< unknown > } ): Promise< void > {
	await admin.visitAdminPage( `tools.php?page=${ SLUG }` );
	const tabs = page.getByRole( 'navigation', { name: 'Cron Manager screens' } ).getByRole( 'link' );
	const hrefs = await tabs.evaluateAll( ( links ) => links.map( ( link ) => ( link as HTMLAnchorElement ).href ) );
	expect( hrefs.length ).toBeGreaterThanOrEqual( 4 );
	for ( const href of hrefs ) {
		await page.goto( href );
		await expect( page.locator( '#wpbody-content' ) ).toBeVisible();
		// The tabs' scripts load their tables over REST; let them finish.
		await page.waitForLoadState( 'networkidle' );
	}
}

async function runNow( page: Page, admin: { visitAdminPage: ( path: string ) => Promise< unknown > } ): Promise< void > {
	await admin.visitAdminPage( `tools.php?page=${ SLUG }&tab=events` );
	await page.getByLabel( 'Search hooks' ).fill( 'perfcron_e2e_run_ok' );
	await page.getByRole( 'button', { name: 'Filter' } ).click();
	const row = page.locator( '#perfcron-events tbody tr' );
	await expect( row ).toHaveCount( 1 );
	await row.getByRole( 'button', { name: 'Run now' } ).click();
	await expect( row.getByRole( 'status' ) ).toHaveText( /^Ran in / );
}

test.describe( 'No outbound requests', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
	} );

	test.beforeEach( () => {
		clearDebugLog();
		e2eRunNow( 'add' );
		e2eOutbound( 'install' );
	} );

	test.afterEach( () => {
		e2eOutbound( 'remove' );
		e2eRunNow( 'remove' );
		e2eNoNags( 'healthy' );
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test.afterAll( () => {
		// The recorder and the other fixtures leave nothing of ours in mu-plugins.
		expect( JSON.parse( e2eOutbound( 'leftovers' ) ) ).toEqual( [] );
	} );

	test( 'every screen and the main flows call no host but the site itself', async ( { admin, page, requestUtils } ) => {
		test.setTimeout( 200_000 );
		await visitEveryTab( page, admin );
		await runNow( page, admin );
		await requestUtils.rest( { method: 'POST', path: '/performant-cron/v1/diagnose' } );
		wpCli( 'cron event run --due-now' );

		await admin.visitAdminPage( 'site-health.php' );
		await expect( page.locator( '.site-health-progress-wrapper' ) ).not.toHaveClass( /loading/, { timeout: 60_000 } );

		// F8 outage: a stale tick, an admin page load (flags it, may send at shutdown), then our
		// screen (sends a pending alert). The email goes through wp_mail, which is not HTTP.
		e2eNoNags( 'outage' );
		await admin.visitAdminPage( 'index.php' );
		await admin.visitAdminPage( `tools.php?page=${ SLUG }` );
		await expect( page.locator( '.perfcron-overview' ) ).toContainText( 'Cron has not run for' );
		e2eNoNags( 'healthy' );

		const seen = recorded();
		await test.info().attach( 'outbound-requests.txt', { body: listing( seen ), contentType: 'text/plain' } );
		console.log( `Outgoing requests seen (whose, host, path, origin, request):\n${ listing( seen ) }` );
		// The declared loopbacks happened, so the recorder saw our requests.
		expect( seen.filter( ( entry ) => entry.ours ).map( ( entry ) => entry.path ) ).toEqual(
			expect.arrayContaining( [ '/wp-cron.php', '/wp-admin/admin-ajax.php' ] )
		);
		expect( offending( seen ) ).toEqual( [] );
	} );

	test( 'front-end pages load nothing of ours from another host', async ( { page, baseURL } ) => {
		const siteHost = new URL( baseURL ?? '' ).hostname;
		const requests: URL[] = [];
		page.on( 'request', ( request ) => requests.push( new URL( request.url() ) ) );
		// Recorded above, then refused: the tests site has no way out, and core's Gravatar images
		// would otherwise hold the page's load event until the timeout.
		await page.route(
			( url ) => url.protocol.startsWith( 'http' ) && url.hostname !== siteHost,
			( route ) => route.abort()
		);

		await page.goto( '/' );
		const postUrl = wpCli( 'post list --post_type=post --post_status=publish --posts_per_page=1 --field=url' ).trim();
		if ( postUrl ) {
			// Its path only: the URL WordPress prints may name a port the browser can't reach here.
			const { pathname, search } = new URL( postUrl );
			await page.goto( pathname + search );
		}

		const foreign = requests.filter( ( url ) => url.hostname !== siteHost && url.protocol.startsWith( 'http' ) );
		console.log( `Front-end requests to other hosts:\n${ foreign.map( ( url ) => url.href ).join( '\n' ) || '(none)' }` );
		expect( foreign.filter( ( url ) => url.pathname.includes( OUR_FILES ) ).map( ( url ) => url.href ) ).toEqual( [] );
		// We enqueue nothing on the front end (SPEC §10), from any host.
		expect( requests.filter( ( url ) => url.pathname.includes( OUR_FILES ) ).map( ( url ) => url.href ) ).toEqual( [] );
		expect( offending( recorded() ) ).toEqual( [] );
	} );

	test( 'self-check: a request to example.org from our plugin folder is caught', () => {
		e2eOutbound( 'probe' );
		const caught = offending( recorded() );
		console.log( `Self-check, caught:\n${ listing( caught ) }` );
		expect( caught ).toEqual( [
			expect.objectContaining( { host: 'example.org', path: '/', ours: true, local: false, origin: expect.stringMatching( /tests\/e2e\/fixtures\/outbound\.php:\d+$/ ) } ),
		] );
	} );
} );
