import { test, expect, type Page } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eNoNags, ourLogLines, readDebugLog } from '../utils/debug-log';

// Org pain suite (factory QUALITY §3 no-nags.spec). SPEC §3 P2, §9 Admin UI, §12 P2, AGENTS.md "Never":
// no notice of ours on any admin screen but our own, while cron is healthy and during an outage
// (SPEC §8 F8: only our own screen shows the stopped state).
const SLUG = 'performant-cron-manager';
const SCREENS = [ 'index.php', 'edit.php', 'edit.php?post_type=page', 'upload.php', 'plugins.php', 'users.php', 'options-general.php', 'tools.php' ];
const ACTION_SCHEDULER = 'tools.php?page=action-scheduler';

/** Text of every notice on the page that is ours: marked data-perfcron-notice, or naming us. */
function ourNotices( page: Page ): Promise< string[] > {
	return page.locator( '.notice, .update-nag, .error' ).evaluateAll( ( notices ) =>
		notices
			.filter( ( el ) => el.closest( '[data-perfcron-notice]' ) || el.querySelector( '[data-perfcron-notice]' ) || /Cron Manager|Performant/.test( el.textContent ?? '' ) )
			.map( ( el ) => ( el.textContent ?? '' ).replace( /\s+/g, ' ' ).trim() )
	);
}

/** Every screen the spec visits; Scheduled Actions only when a plugin has loaded Action Scheduler. */
async function screens( page: Page, admin: { visitAdminPage: ( path: string ) => Promise< unknown > } ): Promise< string[] > {
	await admin.visitAdminPage( 'tools.php' );
	const hasActionScheduler = await page.locator( `#adminmenu a[href="${ ACTION_SCHEDULER }"]` ).count();
	return hasActionScheduler ? [ ...SCREENS, ACTION_SCHEDULER ] : SCREENS;
}

async function expectNoNotices( page: Page, admin: { visitAdminPage: ( path: string ) => Promise< unknown > } ): Promise< void > {
	for ( const screen of await screens( page, admin ) ) {
		await admin.visitAdminPage( screen );
		await expect( page.locator( '#wpbody-content' ), screen ).toBeVisible();
		expect( await ourNotices( page ), screen ).toEqual( [] );
	}
}

test.describe( 'No nags', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
		clearDebugLog();
	} );

	test.afterEach( () => {
		e2eNoNags( 'nag-off' );
		e2eNoNags( 'healthy' );
	} );

	test( 'no notice of ours outside our screen while cron is healthy', async ( { admin, page } ) => {
		await expectNoNotices( page, admin );
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test( 'no notice of ours outside our screen while cron has stopped', async ( { admin, page } ) => {
		e2eNoNags( 'outage' );
		await expectNoNotices( page, admin );

		// The outage is real: our own screen shows the stopped state.
		await admin.visitAdminPage( `tools.php?page=${ SLUG }` );
		await expect( page.locator( '.perfcron-overview' ) ).toContainText( 'Cron has not run for' );
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test( 'self-check: a notice of ours on the Dashboard is caught', async ( { admin, page } ) => {
		e2eNoNags( 'nag-on' );
		await admin.visitAdminPage( 'index.php' );
		expect( await ourNotices( page ) ).toEqual( [ 'perfcron e2e: a deliberate notice' ] );
	} );
} );
