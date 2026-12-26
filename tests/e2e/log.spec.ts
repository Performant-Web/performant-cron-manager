import { readFileSync } from 'fs';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eLog, ourLogLines, readDebugLog } from './utils/debug-log';

// SPEC §8 F6 and §9 AdminScreens: the Log tab lists run-log rows newest first, filters by hook
// and status, pages, and has loading, empty and error states. A missing table is an error.
const SLUG = 'performant-cron-manager';
const SCREEN = `tools.php?page=${ SLUG }&tab=log`;

test.describe( 'Log screen', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
	} );

	test.beforeEach( () => {
		clearDebugLog();
		e2eLog( 'add' );
	} );

	test.afterAll( () => e2eLog( 'remove' ) );

	test.afterEach( () => {
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test( 'is a tab next to Events, and only its own script loads', async ( { admin, page } ) => {
		await admin.visitAdminPage( `tools.php?page=${ SLUG }&tab=events` );
		const tabs = page.getByRole( 'navigation', { name: 'Cron Manager screens' } );
		await expect( tabs.getByRole( 'link', { name: 'Events' } ) ).toHaveAttribute( 'aria-current', 'page' );
		await expect( page.locator( 'script[src*="assets/log.js"]' ) ).toHaveCount( 0 );

		await tabs.getByRole( 'link', { name: 'Log' } ).click();
		await expect( page ).toHaveURL( /tab=log/ );
		await expect( tabs.getByRole( 'link', { name: 'Log' } ) ).toHaveAttribute( 'aria-current', 'page' );
		await expect( page.getByRole( 'heading', { name: 'Log', level: 2 } ) ).toBeVisible();
		await expect( page.locator( 'script[src*="assets/events.js"]' ) ).toHaveCount( 0 );
	} );

	test( 'lists runs newest first with times, owner, what ran it, duration, memory, status and error', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const rows = page.locator( '#perfcron-log tbody tr' );
		await expect( rows ).toHaveCount( 50 );
		await expect( page.getByRole( 'status' ) ).toHaveText( '63 runs' );

		const failed = rows.nth( 0 ).locator( 'td' );
		await expect( rows.nth( 0 ) ).toContainText( 'perfcron_e2e_log_failed' );
		await expect( failed.nth( 0 ).locator( 'time' ) ).toHaveText( /ago$/ );
		await expect( failed.nth( 0 ).locator( '.perfcron-muted' ) ).toHaveText( /^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d / );
		// Not installed on the tests site, so the slug as stored (#230).
		await expect( failed.nth( 2 ) ).toHaveText( 'e2e-plugin' );
		await expect( failed.nth( 3 ) ).toHaveText( 'Cron' );
		await expect( failed.nth( 4 ) ).toHaveText( '1.5 s' );
		await expect( failed.nth( 5 ) ).toHaveText( '20 MB' );
		await expect( failed.nth( 6 ) ).toHaveText( 'Failed' );
		await expect( failed.nth( 7 ) ).toContainText( 'Something broke (thing.php:12)' );

		await expect( rows.nth( 1 ) ).toContainText( 'perfcron_e2e_log_run_now' );
		// A row logged before Run now recorded its owner.
		await expect( rows.nth( 1 ).locator( 'td' ).nth( 2 ) ).toHaveText( 'Not recorded' );
		await expect( rows.nth( 1 ).locator( 'td' ).nth( 3 ) ).toHaveText( 'Run now' );

		const ok = rows.nth( 2 ).locator( 'td' );
		await expect( rows.nth( 2 ) ).toContainText( 'perfcron_e2e_log_ok' );
		await expect( ok.nth( 4 ) ).toHaveText( '250 ms' );
		await expect( ok.nth( 6 ) ).toHaveText( 'Succeeded' );
		await expect( ok.nth( 7 ) ).toHaveText( 'None' );
	} );

	test( 'a Run now row shows the plugin that owns the hook and that Run now ran it (#230)', async ( { admin, page, requestUtils } ) => {
		// One of this plugin's own cron hooks: its owner is an installed plugin, with no fixture to load.
		// Pruning keeps 30 days, so the spec's rows (all newer) stay.
		const result = ( await requestUtils.rest( {
			path: '/performant-cron/v1/events/run',
			method: 'POST',
			data: { hook: 'perfcron_prune_log' },
		} ) ) as { status: string };
		expect( result.status ).toBe( 'ok' );

		await admin.visitAdminPage( SCREEN );
		const row = page.locator( '#perfcron-log tbody tr', { hasText: 'perfcron_prune_log' } );
		await expect( row ).toHaveCount( 1 );
		await expect( row.locator( 'td' ).nth( 2 ) ).toHaveText( 'Plugin: Performant Cron Manager' );
		await expect( row.locator( 'td' ).nth( 3 ) ).toHaveText( 'Run now' );
		await test.info().attach( 'log-run-now-row', { body: await row.screenshot(), contentType: 'image/png' } );
	} );

	test( 'filters by hook (a select of logged hooks) and status', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const rows = page.locator( '#perfcron-log tbody tr' );
		await expect( rows ).toHaveCount( 50 );
		await expect( page.getByLabel( 'Hook' ).locator( 'option' ) ).toHaveText( [
			'All',
			'perfcron_e2e_log_bulk_hook_for_wrap_test',
			'perfcron_e2e_log_failed',
			'perfcron_e2e_log_ok',
			'perfcron_e2e_log_run_now',
		] );

		await page.getByLabel( 'Status' ).selectOption( 'failed' );
		await expect( rows ).toHaveCount( 1 );
		await expect( rows.first() ).toContainText( 'perfcron_e2e_log_failed' );

		await page.getByLabel( 'Status' ).selectOption( '' );
		await page.getByLabel( 'Hook' ).selectOption( 'perfcron_e2e_log_ok' );
		await expect( rows ).toHaveCount( 1 );
		await expect( page.getByRole( 'status' ) ).toHaveText( '1 run' );

		await page.getByLabel( 'Status' ).selectOption( 'failed' );
		await expect( rows ).toHaveCount( 0 );
		await expect( page.getByRole( 'status' ) ).toHaveText( 'No runs match these filters.' );
	} );

	test( 'pages through the log', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const pager = page.getByRole( 'navigation', { name: 'Log pages' } );
		await expect( pager ).toContainText( 'Page 1 of 2' );
		await expect( pager.getByRole( 'button', { name: 'Previous page' } ) ).toBeDisabled();

		await pager.getByRole( 'button', { name: 'Next page' } ).click();
		await expect( pager ).toContainText( 'Page 2 of 2' );
		await expect( page.locator( '#perfcron-log tbody tr' ) ).toHaveCount( 13 );
		await expect( pager.getByRole( 'button', { name: 'Next page' } ) ).toBeDisabled();

		await pager.getByRole( 'button', { name: 'Previous page' } ).click();
		await expect( pager ).toContainText( 'Page 1 of 2' );
		await expect( page.locator( '#perfcron-log tbody tr' ).first() ).toContainText( 'perfcron_e2e_log_failed' );
	} );

	test( 'shows the empty state when nothing has run', async ( { admin, page } ) => {
		e2eLog( 'empty' );
		await admin.visitAdminPage( SCREEN );
		await expect( page.getByRole( 'status' ) ).toHaveText( 'No runs logged yet. Each time WP-Cron runs a due event, it appears here.' );
		await expect( page.locator( '#perfcron-log tbody tr' ) ).toHaveCount( 0 );
		await expect( page.getByRole( 'navigation', { name: 'Log pages' } ) ).toBeHidden();
	} );

	test( 'a missing table is an error with Repair, and Repair recreates it', async ( { admin, page } ) => {
		e2eLog( 'drop' );
		await admin.visitAdminPage( SCREEN );
		await expect( page.getByRole( 'status' ) ).toContainText( 'Run log unavailable: table missing.' );
		await expect( page.getByRole( 'status' ) ).not.toContainText( 'No runs logged yet' );

		await page.getByRole( 'button', { name: 'Repair' } ).click();
		await expect( page.getByRole( 'status' ) ).toHaveText( 'No runs logged yet. Each time WP-Cron runs a due event, it appears here.' );

		// The table is really back: a reload reads it.
		await page.reload();
		await expect( page.getByRole( 'status' ) ).toHaveText( 'No runs logged yet. Each time WP-Cron runs a due event, it appears here.' );
	} );

	test( 'a failed repair says why, and Repair stays available', async ( { admin, page } ) => {
		e2eLog( 'drop' );
		const repairRoute = ( url: URL ) => decodeURIComponent( url.toString() ).includes( 'performant-cron/v1/log/repair' );
		await page.route( repairRoute, ( route ) =>
			route.fulfill( {
				status: 500,
				contentType: 'application/json',
				body: JSON.stringify( { code: 'perfcron_log_repair_failed', message: 'The run log table could not be created.', data: { status: 500 } } ),
			} )
		);
		await admin.visitAdminPage( SCREEN );
		await page.getByRole( 'button', { name: 'Repair' } ).click();

		await expect( page.getByRole( 'status' ) ).toContainText( 'Could not repair the run log: The run log table could not be created.' );
		await expect( page.getByRole( 'button', { name: 'Try again' } ) ).toBeVisible();
	} );

	test( 'shows loading, then an error with a retry when the request fails', async ( { admin, page } ) => {
		let fail = true;
		// Plain permalinks put the route in ?rest_route=, encoded; match either form.
		const logRoute = ( url: URL ) => decodeURIComponent( url.toString() ).includes( 'performant-cron/v1/log' );
		await page.route( logRoute, async ( route ) => {
			if ( ! fail ) {
				return route.continue();
			}
			await new Promise( ( resolve ) => setTimeout( resolve, 500 ) );
			return route.fulfill( {
				status: 500,
				contentType: 'application/json',
				body: JSON.stringify( { code: 'perfcron_log_query_failed', message: 'The run log could not be read.', data: { status: 500 } } ),
			} );
		} );

		await admin.visitAdminPage( SCREEN );
		await expect( page.getByRole( 'status' ) ).toHaveText( 'Loading the log…' );
		await expect( page.getByRole( 'status' ) ).toContainText( 'Could not load the log: The run log could not be read.' );

		fail = false;
		await page.getByRole( 'button', { name: 'Try again' } ).click();
		await expect( page.locator( '#perfcron-log tbody tr', { hasText: 'perfcron_e2e_log_failed' } ) ).toBeVisible();
	} );

	test( 'shows a multi-line error as its first line, with the rest under Details', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const cell = page.locator( '#perfcron-log tbody tr', { hasText: 'perfcron_e2e_log_failed' } ).locator( 'td.perfcron-error' );
		await expect( cell.locator( '.perfcron-error-first' ) ).toHaveText( 'Something broke (thing.php:12)' );

		const details = cell.locator( 'details' );
		await expect( details.locator( 'summary' ) ).toHaveText( 'Details' );
		await expect( details.locator( 'pre' ) ).toBeHidden();
		await details.locator( 'summary' ).click();
		await expect( details.locator( 'pre' ) ).toContainText( '#0 /var/www/html/wp-content/plugins/thing/thing.php(12)' );
	} );

	test( 'at 1366 px the Error column takes under 40% of the table', async ( { admin, page } ) => {
		await page.setViewportSize( { width: 1366, height: 900 } );
		await admin.visitAdminPage( SCREEN );
		const row = page.locator( '#perfcron-log tbody tr', { hasText: 'perfcron_e2e_log_failed' } );
		await expect( row ).toBeVisible();
		const errorBox = await row.locator( 'td.perfcron-error' ).boundingBox();
		const tableBox = await page.locator( '#perfcron-log' ).boundingBox();
		expect( errorBox && tableBox ).toBeTruthy();
		expect( errorBox!.width / tableBox!.width ).toBeLessThan( 0.4 );
	} );

	test( 'a 40-character hook name never breaks inside a word', async ( { admin, page } ) => {
		await page.setViewportSize( { width: 1366, height: 900 } );
		await admin.visitAdminPage( SCREEN );
		const code = page.locator( '#perfcron-log tbody tr', { hasText: 'perfcron_e2e_log_bulk_hook_for_wrap_test' } ).first().locator( 'td code' );
		await expect( code ).toHaveText( 'perfcron_e2e_log_bulk_hook_for_wrap_test' );
		// Each word's text node must sit on one line: more than one client rect means a break inside it.
		const brokenWords = await code.evaluate( ( node ) => {
			const walker = document.createTreeWalker( node, NodeFilter.SHOW_TEXT );
			const broken: string[] = [];
			for ( let n = walker.nextNode(); n; n = walker.nextNode() ) {
				const range = document.createRange();
				range.selectNodeContents( n );
				if ( range.getClientRects().length > 1 ) {
					broken.push( n.textContent || '' );
				}
			}
			return broken;
		} );
		expect( brokenWords ).toEqual( [] );
	} );

	test( 'shows a run\'s activity under a disclosure, and a dash for a row from before v0.2 (F14)', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const counted = page.locator( '#perfcron-log tbody tr', { hasText: 'perfcron_e2e_log_ok' } ).locator( 'td' ).last();
		await expect( counted.locator( 'details pre, details p' ) ).toBeHidden();
		await counted.locator( 'summary' ).click();
		await expect( counted ).toContainText( '3 HTTP requests (1 failed), 2 emails, 41 queries' );

		const old = page.locator( '#perfcron-log tbody tr', { hasText: 'perfcron_e2e_log_failed' } ).locator( 'td' ).last();
		await expect( old ).toHaveText( '—' );
		await expect( old ).toHaveAttribute( 'aria-label', 'Not recorded' );
		await expect( old.locator( 'details' ) ).toHaveCount( 0 );
	} );

	test( 'at 390 px the table stacks: no horizontal overflow, and every cell has its column label', async ( { admin, page } ) => {
		await page.setViewportSize( { width: 390, height: 844 } );
		await admin.visitAdminPage( SCREEN );
		await expect( page.locator( '#perfcron-log tbody tr' ).first() ).toBeVisible();
		const overflow = await page.evaluate( () => document.documentElement.scrollWidth > document.documentElement.clientWidth );
		expect( overflow ).toBe( false );
		const unlabelled = await page.locator( '#perfcron-log tbody tr' ).first().locator( 'td:not([data-colname])' ).count();
		expect( unlabelled ).toBe( 0 );
		await expect( page.locator( '#perfcron-log tbody tr' ).first().locator( 'td' ).nth( 0 ) ).toHaveAttribute( 'data-colname', 'Started' );
	} );

	test( 'Export CSV downloads the rows the filters show, newest first (F11)', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const firstHook = page.locator( '#perfcron-log tbody tr' ).first().locator( 'td' ).nth( 1 );
		await expect( firstHook ).toBeVisible();
		const exportLink = page.getByRole( 'link', { name: 'Export CSV' } );

		const [ download ] = await Promise.all( [ page.waitForEvent( 'download' ), exportLink.click() ] );
		expect( download.suggestedFilename() ).toMatch( /^cron-log-\d{4}-\d\d-\d\d\.csv$/ );
		const csv = readFileSync( ( await download.path() ) as string, 'utf8' );
		const lines = csv.replace( /^\uFEFF/, '' ).split( '\n' );
		expect( lines[ 0 ] ).toBe( 'Started,Hook,Owner,Status,"Duration (ms)","Peak memory (KB)","Ran from",Error,"HTTP requests","HTTP failed",Emails,"Emails failed",Queries' );
		expect( lines[ 1 ].split( ',' )[ 1 ] ).toBe( ( await firstHook.textContent() )?.trim() );

		await page.getByLabel( 'Status' ).selectOption( 'ok' );
		await expect( exportLink ).toHaveAttribute( 'href', /[?&]status=ok(&|$)/ );
	} );

	test( 'has no axe-core violations', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		await expect( page.locator( '#perfcron-log tbody tr' ).first() ).toBeVisible();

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
