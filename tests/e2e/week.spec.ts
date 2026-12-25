import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { Page } from '@playwright/test';
import { clearDebugLog, e2eLog, ourLogLines, readDebugLog } from './utils/debug-log';

// SPEC §8 F13 and §10: the Week tab draws GET /week in two halves, with empty, log-error and
// request-error states. The subscriber's 403 is pinned by PHPUnit's WeekRouteTest.
const SLUG = 'performant-cron-manager';
const SCREEN = `tools.php?page=${ SLUG }&tab=week`;
const weekRoute = ( url: URL ) => decodeURIComponent( url.toString() ).includes( 'performant-cron/v1/week' );

const owner = { type: 'plugin', slug: 'e2e', label: 'Plugin: E2E', also: [] };
const day = ( offset: number ) => new Date( Date.now() + offset * 86400000 ).toISOString().slice( 0, 10 );
const daily = Array.from( { length: 7 }, ( _, i ) => ( {
	day: day( i ),
	events: [ { hook: 'perfcron_e2e_daily', owner, recurrence: 'Once Daily', timestamp: Math.floor( Date.now() / 1000 ) + 3600 + i * 86400, paused: false, overdue: false } ],
	more: [],
} ) );

async function mockWeek( page: Page, body: unknown, status = 200 ) {
	await page.route( weekRoute, ( route ) => route.fulfill( { status, contentType: 'application/json', body: JSON.stringify( body ) } ) );
}

test.describe( 'Week screen', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
	} );

	test.beforeEach( () => clearDebugLog() );

	test.afterEach( () => {
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test( 'loaded: a daily event seven times, a failed hook with its link to the Log', async ( { admin, page } ) => {
		await mockWeek( page, {
			upcoming: daily,
			failures: [ { day: day( 0 ), hooks: [ { hook: 'perfcron_e2e_failing', owner: 'Plugin: E2E', count: 2, last_error: 'Something broke', last_at: 1 } ] } ],
			log_error: null,
		} );
		await admin.visitAdminPage( SCREEN );
		await expect( page.getByRole( 'heading', { name: 'Coming up' } ) ).toBeVisible();
		await expect( page.locator( '#perfcron-week-upcoming li' ) ).toHaveCount( 7 );
		const line = page.locator( '#perfcron-week-failures li' );
		await expect( line ).toContainText( 'Failed' );
		await expect( line ).toContainText( 'Failed 2 times' );
		await line.getByRole( 'link', { name: 'View in Log' } ).click();
		await expect( page ).toHaveURL( /tab=log&hook=perfcron_e2e_failing&status=failed/ );
	} );

	test( 'empty: each half says so, and no list is drawn', async ( { admin, page } ) => {
		await mockWeek( page, { upcoming: [], failures: [], log_error: null } );
		await admin.visitAdminPage( SCREEN );
		await expect( page.getByText( 'No events are due in the next 7 days.' ) ).toBeVisible();
		await expect( page.getByText( 'No runs failed in the last 7 days.' ) ).toBeVisible();
		await expect( page.locator( '.perfcron-week li' ) ).toHaveCount( 0 );
	} );

	test( 'a missing log table costs only the right half', async ( { admin, page } ) => {
		e2eLog( 'drop' );
		await admin.visitAdminPage( SCREEN );
		await expect( page.locator( '#perfcron-week-failures' ) ).toContainText( 'Run log unavailable: table missing' );
		await expect( page.getByRole( 'button', { name: 'Repair' } ) ).toBeVisible();
		await expect( page.locator( '#perfcron-week-upcoming[aria-busy]' ) ).toHaveCount( 0 );
		e2eLog( 'remove' );
	} );

	test( 'a failed request shows one inline error with the HTTP status', async ( { admin, page } ) => {
		await mockWeek( page, { code: 'boom', message: 'Boom', data: { status: 500 } }, 500 );
		await admin.visitAdminPage( SCREEN );
		const notice = page.locator( '.notice-error' );
		await expect( notice ).toContainText( "Couldn't load the week. Reload the page." );
		await expect( notice ).toContainText( 'HTTP 500' );
		await expect( notice.getByRole( 'link', { name: 'Copy diagnostics' } ) ).toBeVisible();
	} );

	for ( const width of [ 1366, 390 ] ) {
		test( `has no axe-core violations at ${ width } px`, async ( { admin, page } ) => {
			await page.setViewportSize( { width, height: 900 } );
			await mockWeek( page, {
				upcoming: daily,
				failures: [ { day: day( 0 ), hooks: [ { hook: 'perfcron_e2e_failing', owner: 'Plugin: E2E', count: 1, last_error: 'Something broke', last_at: 1 } ] } ],
				log_error: null,
			} );
			await admin.visitAdminPage( SCREEN );
			await expect( page.locator( '#perfcron-week-failures li' ) ).toHaveCount( 1 );
			await page.addScriptTag( { path: require.resolve( 'axe-core/axe.min.js' ) } );
			const violations = await page.evaluate( async () => {
				// @ts-expect-error axe is injected above.
				const result = await window.axe.run( '.perfcron' );
				return result.violations.map( ( v: { id: string; nodes: unknown[] } ) => `${ v.id } (${ v.nodes.length })` );
			} );
			expect( violations ).toEqual( [] );
		} );
	}
} );
