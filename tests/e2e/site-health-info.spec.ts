import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, ourLogLines, readDebugLog } from './utils/debug-log';

// SPEC §9 component 16 (#157): our facts in Tools → Site Health → Info, so core's own
// "Copy site info to clipboard" includes them. No button or script of ours on core's screen.
const SLUG = 'performant-cron-manager';
const SCREEN = 'site-health.php?tab=debug';

test.describe( 'Site Health Info', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
	} );

	test.beforeEach( () => clearDebugLog() );

	test.afterEach( () => {
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test( 'shows our section, and core\'s copy includes it', async ( { admin, page, context } ) => {
		await context.grantPermissions( [ 'clipboard-read', 'clipboard-write' ] );
		await admin.visitAdminPage( SCREEN );

		const heading = page.getByRole( 'button', { name: 'Performant Cron Manager', exact: true } );
		await expect( heading ).toBeVisible();
		await heading.click();
		await expect( page.getByRole( 'link', { name: 'Tools → Cron Manager → Diagnosis' } ) ).toHaveAttribute(
			'href',
			/tools\.php\?page=performant-cron-manager&tab=diagnosis#perfcron-diagnostics$/
		);

		const copy = page.getByRole( 'button', { name: 'Copy site info to clipboard' } );
		await copy.click();
		await expect( page.getByText( 'Copied!' ).first() ).toBeVisible();

		const copied = await page.evaluate( () => navigator.clipboard.readText() );
		expect( copied ).toContain( `### ${ SLUG } ###` );
		expect( copied ).toMatch( /^cron_last_tick: .+$/m );
		expect( copied ).toMatch( /^settings_alert_email: (site admin email|custom)$/m );
	} );
} );
