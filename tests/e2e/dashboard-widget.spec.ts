import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, ourLogLines, readDebugLog } from './utils/debug-log';

// SPEC §7 (#174): the "Cron status" Dashboard widget, opt-in and off by default.
const SLUG = 'performant-cron-manager';
const SETTINGS = '/performant-cron/v1/settings';
const WIDGET = '#perfcron_dashboard_widget';

test.describe( 'Dashboard widget', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
	} );

	test.beforeEach( () => clearDebugLog() );

	test.afterEach( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'POST', path: SETTINGS, data: { dashboard_widget: false } } );
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test( 'is not on the Dashboard by default', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'index.php' );
		await expect( page.locator( '#dashboard-widgets' ) ).toBeVisible();
		await expect( page.locator( WIDGET ) ).toHaveCount( 0 );
	} );

	test( 'once turned on, shows the last tick and links to our screen; axe-core finds nothing serious', async ( { admin, page, requestUtils } ) => {
		await requestUtils.rest( { method: 'POST', path: SETTINGS, data: { dashboard_widget: true } } );
		await admin.visitAdminPage( 'index.php' );

		const widget = page.locator( WIDGET );
		await expect( widget.getByRole( 'heading', { name: 'Cron status' } ) ).toBeVisible();
		await expect( widget ).toContainText( /Cron (ran .+ ago|hasn't run yet)/ );

		// axe-core is already in the lockfile (through @wordpress/scripts); no new dependency.
		await page.addScriptTag( { path: require.resolve( 'axe-core/axe.min.js' ) } );
		const violations = await page.evaluate( async ( selector ) => {
			// @ts-expect-error axe is injected above.
			const result = await window.axe.run( selector );
			return result.violations
				.filter( ( v: { impact: string } ) => v.impact === 'serious' || v.impact === 'critical' )
				.map( ( v: { id: string; nodes: unknown[] } ) => `${ v.id } (${ v.nodes.length })` );
		}, WIDGET );
		expect( violations ).toEqual( [] );

		await widget.getByRole( 'link', { name: 'Open Cron Manager' } ).click();
		await expect( page ).toHaveURL( /tools\.php\?page=performant-cron-manager$/ );
		await expect( page.getByRole( 'heading', { level: 1 } ) ).toContainText( 'Cron Manager' );
	} );
} );
