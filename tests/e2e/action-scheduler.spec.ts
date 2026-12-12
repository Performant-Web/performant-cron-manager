import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eActionScheduler, ourLogLines, readDebugLog } from './utils/debug-log';

// SPEC §8 F5 and §9 AdminScreens: with Action Scheduler loaded (SPEC §12 P4), an Action Scheduler
// tab shows the count of actions in each status and the past-due count from GET /as/summary,
// with loading and error states. The tab's absence without Action Scheduler is in PHPUnit.
const SLUG = 'performant-cron-manager';
const SCREEN = `tools.php?page=${ SLUG }&tab=as`;
// The standalone plugin (CI's companion, the dev image). CI's PHPUnit step reinstalls the tests
// site, which leaves it inactive, so the spec activates it and puts it back as it found it.
const ACTION_SCHEDULER = 'action-scheduler';

test.describe( 'Action Scheduler tab', () => {
	let activated = false;

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
		const plugins = ( await requestUtils.rest( { path: '/wp/v2/plugins' } ) ) as { plugin: string; status: string }[];
		const plugin = plugins.find( ( item ) => item.plugin.split( '/' )[ 0 ] === ACTION_SCHEDULER );
		expect( plugin, 'Action Scheduler is installed (CI companion, dev image)' ).toBeDefined();
		if ( plugin?.status !== 'active' ) {
			await requestUtils.activatePlugin( ACTION_SCHEDULER );
			activated = true;
		}
		e2eActionScheduler( 'add' );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		e2eActionScheduler( 'remove' );
		if ( activated ) {
			await requestUtils.deactivatePlugin( ACTION_SCHEDULER );
		}
	} );

	test.beforeEach( () => clearDebugLog() );

	test.afterEach( () => {
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test( 'is a tab next to Events and Log, and only its own script loads', async ( { admin, page } ) => {
		await admin.visitAdminPage( `tools.php?page=${ SLUG }` );
		const tabs = page.getByRole( 'navigation', { name: 'Cron Manager screens' } );
		await expect( page.locator( 'script[src*="assets/as.js"]' ) ).toHaveCount( 0 );

		await tabs.getByRole( 'link', { name: 'Action Scheduler' } ).click();
		await expect( page ).toHaveURL( /tab=as/ );
		await expect( tabs.getByRole( 'link', { name: 'Action Scheduler' } ) ).toHaveAttribute( 'aria-current', 'page' );
		await expect( page.getByRole( 'heading', { name: 'Action Scheduler', level: 2 } ) ).toBeVisible();
		await expect( page.locator( 'script[src*="assets/events.js"]' ) ).toHaveCount( 0 );
		await expect( page.locator( 'script[src*="assets/log.js"]' ) ).toHaveCount( 0 );
	} );

	test( 'shows the count in each status and the past-due count', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const rows = page.locator( '#perfcron-as tbody tr' );
		await expect( rows ).toHaveCount( 6 );
		await expect( rows.locator( 'th span.perfcron-status' ) ).toHaveText( [
			'Pending',
			'In progress',
			'Complete',
			'Failed',
			'Canceled',
			'Past due',
		] );
		await expect( rows.locator( 'td' ) ).toHaveText( [ '5', '0', '3', '1', '2', '2' ] );
		await expect( rows.last() ).toContainText( 'Pending, and due more than 10 minutes ago.' );
	} );

	test( 'shows loading, then an error with a retry when the request fails', async ( { admin, page } ) => {
		let fail = true;
		// Plain permalinks put the route in ?rest_route=, encoded; match either form.
		const summaryRoute = ( url: URL ) => decodeURIComponent( url.toString() ).includes( 'performant-cron/v1/as/summary' );
		await page.route( summaryRoute, async ( route ) => {
			if ( ! fail ) {
				return route.continue();
			}
			await new Promise( ( resolve ) => setTimeout( resolve, 500 ) );
			return route.fulfill( {
				status: 500,
				contentType: 'application/json',
				body: JSON.stringify( { code: 'internal_server_error', message: 'Something went wrong.', data: { status: 500 } } ),
			} );
		} );

		await admin.visitAdminPage( SCREEN );
		await expect( page.getByRole( 'status' ) ).toHaveText( 'Loading the counts…' );
		await expect( page.getByRole( 'status' ) ).toContainText( 'Could not load the counts: Something went wrong.' );
		await expect( page.locator( '#perfcron-as tbody tr' ) ).toHaveCount( 0 );

		fail = false;
		await page.getByRole( 'button', { name: 'Try again' } ).click();
		await expect( page.locator( '#perfcron-as tbody tr' ) ).toHaveCount( 6 );
	} );

	test( 'has no axe-core violations', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		await expect( page.locator( '#perfcron-as tbody tr' ).first() ).toBeVisible();

		// axe-core is already in the lockfile (through @wordpress/scripts); no new dependency.
		await page.addScriptTag( { path: require.resolve( 'axe-core/axe.min.js' ) } );
		const violations = await page.evaluate( async () => {
			// @ts-expect-error axe is injected above.
			const result = await window.axe.run( '.perfcron' );
			return result.violations.map( ( v: { id: string; nodes: unknown[] } ) => `${ v.id } (${ v.nodes.length })` );
		} );
		expect( violations ).toEqual( [] );
	} );
} );
