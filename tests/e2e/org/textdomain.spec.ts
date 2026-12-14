import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eTextdomain, ourLogLines, readDebugLog, wpCli } from '../utils/debug-log';

// Org pain suite (factory QUALITY §3 textdomain.spec). SPEC §3 P9, §12 P9: with a German site and
// user locale, every Cron Manager tab, Site Health, the Dashboard, the front end, a cron run and a
// WP-CLI command log no _load_textdomain_just_in_time notice for our domain and nothing from our files.
//
// Core raises that notice only for a domain with a translation file in the current locale, so the
// spec puts a small test translation of ours in wp-content/languages/plugins (it translates
// "Cron Manager", which also proves the locale switch took). Core's German pack is installed when it
// can be downloaded; without it, the locale is set alone and the check still runs.
const SLUG = 'performant-cron-manager';
const GERMAN_NAME = 'Cron-Verwaltung';

type State = { locale: string; corePack: boolean; translation: boolean };
const state = (): State => JSON.parse( e2eTextdomain( 'state' ) );

/** Lines of debug.log that are an early text-domain load of ours. */
function earlyLoads( log: string ): string[] {
	return log.split( '\n' ).filter( ( line ) => line.includes( '_load_textdomain_just_in_time' ) && line.includes( SLUG ) );
}

let installedCorePack = false;

test.describe( 'Text domain', () => {
	test.beforeAll( () => {
		const hadCorePack = state().corePack;
		if ( ! hadCorePack ) {
			const output = wpCli( 'language core install de_DE 2>&1' );
			installedCorePack = state().corePack;
			if ( ! installedCorePack ) {
				// eslint-disable-next-line no-console
				console.log( `textdomain.spec: core's de_DE language pack could not be installed, so only the locale is set. ${ output.trim() }` );
			}
		}
		e2eTextdomain( 'locale-on' );
		expect( state() ).toMatchObject( { locale: 'de_DE', translation: true } );
	} );

	test.afterAll( () => {
		e2eTextdomain( 'early-off' );
		e2eTextdomain( 'locale-off' );
		if ( installedCorePack ) {
			wpCli( 'language core uninstall de_DE 2>&1' );
		}
		// Other specs assert English text.
		expect( state() ).toMatchObject( { locale: 'en_US', translation: false } );
	} );

	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
		clearDebugLog();
	} );

	test( 'no early text-domain load on any screen, the front end, a cron run or WP-CLI', async ( { admin, page } ) => {
		await test.step( 'every Cron Manager tab, in German', async () => {
			await admin.visitAdminPage( `tools.php?page=${ SLUG }` );
			await expect( page.locator( '.perfcron h1, .wrap h1' ).first() ).toHaveText( GERMAN_NAME );
			const tabs = page.locator( `nav.nav-tab-wrapper a[href*="page=${ SLUG }"]` );
			const urls = await tabs.evaluateAll( ( links ) => links.map( ( link ) => ( link as HTMLAnchorElement ).href ) );
			expect( urls.length ).toBeGreaterThan( 1 );
			for ( const url of urls ) {
				const response = await page.goto( url );
				expect( response?.status(), url ).toBe( 200 );
				await expect( page.locator( '.perfcron h1, .wrap h1' ).first(), url ).toBeVisible();
			}
		} );

		await test.step( 'Site Health Status and Info, and the Dashboard', async () => {
			await admin.visitAdminPage( 'site-health.php' );
			// Site Health removes "loading" once every test, ours included, has reported.
			await expect( page.locator( '.site-health-progress' ) ).not.toHaveClass( /loading/, { timeout: 60_000 } );
			await admin.visitAdminPage( 'site-health.php', 'tab=debug' );
			await expect( page.locator( '#health-check-debug' ) ).toBeVisible();
			await admin.visitAdminPage( 'index.php' );
			await expect( page.locator( `#adminmenu a[href="tools.php?page=${ SLUG }"]` ) ).toHaveText( GERMAN_NAME );
		} );

		await test.step( 'the home page', async () => {
			const response = await page.goto( '/' );
			expect( response?.status() ).toBe( 200 );
		} );

		await test.step( 'a cron run and a WP-CLI command', () => {
			// A cron run the page loads spawned may hold the lock; it runs under de_DE too, and its log lines count.
			expect( wpCli( 'cron event run --due-now 2>&1' ) ).toMatch( /Success|already in progress/ );
			expect( wpCli( 'performant-cron status 2>&1' ) ).toContain( 'status' );
		} );

		const log = readDebugLog();
		expect( earlyLoads( log ) ).toEqual( [] );
		expect( ourLogLines( log ) ).toEqual( [] );
	} );

	test( 'self-check: a string of ours translated before init is caught', async ( { page } ) => {
		e2eTextdomain( 'early-on' );
		try {
			await page.goto( '/' );
			expect( earlyLoads( readDebugLog() ) ).not.toEqual( [] );
		} finally {
			e2eTextdomain( 'early-off' );
			clearDebugLog();
		}
	} );
} );
