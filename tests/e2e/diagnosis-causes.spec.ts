import { test, expect, type Page } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eDiagnosis, ourLogLines, readDebugLog, type DiagnosisScenario } from './utils/debug-log';

// SPEC §12 row P5 / F4, §8 F1 and F4, §11 server cron setups (#183): each pain P5 scenario, set up
// on the tests site by tests/e2e/fixtures/diagnosis.php, makes the Diagnosis tab (and for
// DISABLE_WP_CRON the Overview) name the right cause. Every loopback answer is mocked on the site:
// nothing here contacts another host.
const SLUG = 'performant-cron-manager';
const DIAGNOSIS = `tools.php?page=${ SLUG }&tab=diagnosis`;
const OVERVIEW = `tools.php?page=${ SLUG }`;
const ROUTE = /performant-cron(\/|%2F)v1(\/|%2F)diagnose/;

/** Run the diagnosis from the tab; returns the row of one check, after checking the 10 s budget. */
async function diagnose( page: Page, id: string ) {
	await page.goto( `/wp-admin/${ DIAGNOSIS }` );
	const started = Date.now();
	const answer = page.waitForResponse( ( response ) => ROUTE.test( response.url() ) && response.request().method() === 'POST' );
	await page.getByRole( 'button', { name: 'Run diagnosis' } ).click();
	await answer;
	expect( Date.now() - started, 'SPEC §8 F4: results within 10 s' ).toBeLessThan( 10_000 );
	const row = page.locator( `.perfcron-check[data-id="${ id }"]` );
	await expect( row ).toBeVisible();
	return row;
}

const SPAWN_FAILS: Array< { scenario: DiagnosisScenario; title: string; cause: RegExp } > = [
	{ scenario: 'loopback-blocked', title: 'a blocked loopback', cause: /Cause: Your host blocks the site from calling itself \(cURL error 7/ },
	{ scenario: 'http-auth', title: 'HTTP basic auth', cause: /Cause: The site is behind HTTP authentication/ },
	{ scenario: 'firewall', title: 'a firewall (HTTP 403)', cause: /Cause: The site's call to its own wp-cron\.php got HTTP 403: a firewall or security plugin is probably blocking it/ },
	{ scenario: 'cloudflare', title: 'Cloudflare (HTTP 403 with its headers)', cause: /Cause: Cloudflare answered the site's call to its own wp-cron\.php with HTTP 403/ },
];

test.describe( 'Diagnosis names the P5 cause', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
	} );

	test.beforeEach( () => clearDebugLog() );

	test.afterEach( () => {
		e2eDiagnosis( 'reset' );
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test.afterAll( () => {
		expect( JSON.parse( e2eDiagnosis( 'leftovers' ) ) ).toEqual( [] );
	} );

	for ( const { scenario, title, cause } of SPAWN_FAILS ) {
		test( `the spawn check fails and names ${ title }`, async ( { page } ) => {
			e2eDiagnosis( scenario );
			const row = await diagnose( page, 'spawn' );
			await expect( row.locator( '.perfcron-status' ) ).toHaveText( /Failed/ );
			await expect( row ).toContainText( cause );
			await expect( row ).toContainText( /Fix: .*wp-cron\.php\?doing_wp_cron/ );
		} );
	}

	test( 'DISABLE_WP_CRON with no run for 3 hours fails, and the Overview is red with its cause and fix', async ( { page } ) => {
		e2eDiagnosis( 'disabled-stopped' );
		const row = await diagnose( page, 'disable_wp_cron' );
		await expect( row.locator( '.perfcron-status' ) ).toHaveText( /Failed/ );
		await expect( row ).toContainText( 'Cause: DISABLE_WP_CRON is set in wp-config.php, so page loads never start cron' );

		await page.goto( `/wp-admin/${ OVERVIEW }` );
		await expect( page.locator( '.perfcron-overview' ) ).toHaveClass( /perfcron-overview-red/ );
		await expect( page.getByRole( 'heading', { level: 2, name: 'Cron status: Not working' } ) ).toBeVisible();
		await expect( page.locator( '.perfcron-overview-cause' ) ).toContainText( 'DISABLE_WP_CRON is set in wp-config.php, so page loads never start cron' );
		// #313 put the server cron line on its own, after a fix that ends "with this line:".
		await expect( page.locator( '.perfcron-overview-fix' ) ).toContainText( 'Remove DISABLE_WP_CRON from wp-config.php, or set up a server cron that calls wp-cron.php' );
	} );

	test( 'DISABLE_WP_CRON with a working server cron passes, and the Overview is green', async ( { page } ) => {
		e2eDiagnosis( 'disabled-server-cron' );
		const row = await diagnose( page, 'disable_wp_cron' );
		await expect( row.locator( '.perfcron-status' ) ).toHaveText( /Passed/ );
		await expect( row ).not.toContainText( 'Cause:' );

		await page.goto( `/wp-admin/${ OVERVIEW }` );
		// Green has no amber reasons (#234). Checked first, so a failure prints the reasons themselves:
		// the nightly's full run saw amber here that no single-spec run reproduced (#365).
		await expect( page.locator( '.perfcron-overview-reasons li' ) ).toHaveText( [] );
		await expect( page.locator( '.perfcron-overview' ) ).toHaveClass( /perfcron-overview-green/ );
		await expect( page.locator( '.perfcron-overview-headline' ) ).toContainText( /^\s*Cron ran 3 min(ute)?s ago/ );
		await expect( page.locator( '.perfcron-overview-cause' ) ).toHaveCount( 0 );
	} );

	test( 'ALTERNATE_WP_CRON shows its cause', async ( { page } ) => {
		e2eDiagnosis( 'alternate' );
		const row = await diagnose( page, 'alternate_wp_cron' );
		await expect( row.locator( '.perfcron-status' ) ).toHaveText( /Warning/ );
		await expect( row ).toContainText( 'Cause: ALTERNATE_WP_CRON is set in wp-config.php: cron runs by redirecting visitors' );
		await expect( row ).toContainText( 'Fix: Check the loopback test below.' );
	} );
} );
