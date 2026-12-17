import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, ourLogLines, readDebugLog, wpCli } from './utils/debug-log';

// SPEC §8 F8 (#334): the cron-stopped email is off until the owner answers the Overview tab's offer.
const SLUG = 'performant-cron-manager';
const SETTINGS = '/performant-cron/v1/settings';
const OFFER = '.perfcron-alert-offer';

test.describe( 'Alert offer', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
	} );

	test.beforeEach( () => {
		clearDebugLog();
		wpCli( 'option delete perfcron_alert_offer' );
	} );

	test.afterEach( async ( { requestUtils } ) => {
		await requestUtils.rest( { method: 'POST', path: SETTINGS, data: { stopped_alert: false, alert_email: '' } } );
		wpCli( 'option delete perfcron_alert_offer' );
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test( 'Save switches the alert on and the offer does not come back', async ( { admin, page, requestUtils } ) => {
		await admin.visitAdminPage( `tools.php?page=${ SLUG }` );
		const offer = page.locator( OFFER );
		await expect( offer.getByRole( 'heading', { name: 'Get an email if cron stops?' } ) ).toBeVisible();
		const box = offer.getByLabel( 'Email me when cron stops' );
		await expect( box ).not.toBeChecked();

		await box.check();
		await offer.getByLabel( 'Send it to' ).fill( 'ops@example.com' );
		await offer.getByRole( 'button', { name: 'Save' } ).click();

		await expect( page.getByRole( 'heading', { name: /Cron status/ } ) ).toBeVisible();
		await expect( page.locator( OFFER ) ).toHaveCount( 0 );
		const settings = await requestUtils.rest( { path: SETTINGS } );
		expect( settings.stopped_alert ).toBe( true );
		expect( settings.alert_email ).toBe( 'ops@example.com' );

		await page.reload();
		await expect( page.locator( OFFER ) ).toHaveCount( 0 );
	} );

	test( 'No thanks keeps the alert off and hides the offer', async ( { admin, page, requestUtils } ) => {
		await admin.visitAdminPage( `tools.php?page=${ SLUG }` );
		await page.locator( OFFER ).getByRole( 'button', { name: 'No thanks' } ).click();

		await expect( page.getByRole( 'heading', { name: /Cron status/ } ) ).toBeVisible();
		await expect( page.locator( OFFER ) ).toHaveCount( 0 );
		expect( ( await requestUtils.rest( { path: SETTINGS } ) ).stopped_alert ).toBe( false );
	} );
} );
