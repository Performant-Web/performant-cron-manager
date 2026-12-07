import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, ourLogLines, readDebugLog } from './utils/debug-log';

const SLUG = 'performant-cron-manager';

test.describe( 'Smoke', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await requestUtils.deactivatePlugin( SLUG ).catch( () => {} );
		clearDebugLog();
	} );

	test( 'activates from the Plugins screen with a clean debug.log', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'plugins.php' );
		const row = page.locator( `tr[data-slug="${ SLUG }"]` );
		await expect( row ).toBeVisible();

		await row.getByRole( 'link', { name: /^Activate/ } ).click();
		await expect( page.locator( `tr[data-slug="${ SLUG }"].active` ) ).toBeVisible();

		// Load a few screens so anything we hook into runs at least once.
		for ( const screen of [ 'index.php', 'plugins.php', 'tools.php', 'options-general.php' ] ) {
			await admin.visitAdminPage( screen );
		}
		await page.goto( '/' );

		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );
} );
