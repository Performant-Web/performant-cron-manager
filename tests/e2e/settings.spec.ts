import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eLog, ourLogLines, readDebugLog } from './utils/debug-log';

// SPEC §8 F8 and §9 REST POST /alerts/test: the Settings tab sends a test email and shows the
// delivery result; a refused send shows the mail error and a hint to check the mail setup.
const SLUG = 'performant-cron-manager';
const SCREEN = `tools.php?page=${ SLUG }&tab=settings`;
// Plain permalinks put the route in ?rest_route=, encoded; match either form.
const testRoute = ( url: URL ) => decodeURIComponent( url.toString() ).includes( 'performant-cron/v1/alerts/test' );

test.describe( 'Settings screen', () => {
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

	test( 'is a tab with the settings fields and the test button', async ( { admin, page } ) => {
		await admin.visitAdminPage( `tools.php?page=${ SLUG }` );
		await page.getByRole( 'navigation', { name: 'Cron Manager screens' } ).getByRole( 'link', { name: 'Settings' } ).click();
		await expect( page ).toHaveURL( /tab=settings/ );
		await expect( page.getByRole( 'heading', { name: 'Settings', level: 2 } ) ).toBeVisible();
		await expect( page.getByLabel( 'Email the site admin when cron stops running' ) ).not.toBeChecked(); // Off by default (#334).
		await expect( page.getByRole( 'button', { name: 'Send test email' } ) ).toBeVisible();
		await expect( page.locator( 'script[src*="assets/events.js"]' ) ).toHaveCount( 0 );
	} );

	test( 'sends a test email and shows a result', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const result = page.locator( '#perfcron-alert-test-result' );
		await page.getByRole( 'button', { name: 'Send test email' } ).click();
		// The dev site may or may not deliver mail; either way the route answers and a result shows.
		await expect( result ).toHaveText( /Test email sent to |could not be sent/ );
		await page.reload();
		await expect( page.locator( '#perfcron-last-test' ) ).toHaveText( /Last test email: (sent|not sent) at / );
	} );

	test( 'disables the button while sending, then shows success', async ( { admin, page } ) => {
		await page.route( testRoute, async ( route ) => {
			await new Promise( ( resolve ) => setTimeout( resolve, 500 ) );
			return route.fulfill( {
				status: 200,
				contentType: 'application/json',
				body: JSON.stringify( { sent: true, to: 'admin@example.org', error: null } ),
			} );
		} );
		await admin.visitAdminPage( SCREEN );
		const button = page.getByRole( 'button', { name: 'Send test email' } );
		await button.click();
		await expect( button ).toBeDisabled();
		await expect( page.locator( '#perfcron-alert-test-result' ) ).toHaveText( 'Sending a test email…' );
		await expect( page.locator( '#perfcron-alert-test-result' ) ).toContainText( 'Test email sent to admin@example.org.' );
		await expect( button ).toBeEnabled();
	} );

	test( 'updates "Last test email" from the answer, without a reload', async ( { admin, page } ) => {
		// #235: it showed the earlier failure right after a successful send, until a reload.
		await page.route( testRoute, ( route ) =>
			route.fulfill( { status: 200, contentType: 'application/json', body: JSON.stringify( { sent: true, to: 'admin@example.org', error: null } ) } )
		);
		await admin.visitAdminPage( SCREEN );
		const navigations: string[] = [];
		page.on( 'framenavigated', ( frame ) => frame === page.mainFrame() && navigations.push( frame.url() ) );
		await page.getByRole( 'button', { name: 'Send test email' } ).click();
		await expect( page.locator( '#perfcron-last-test' ) ).toHaveText( /^Last test email: sent at .+\.$/ );
		expect( navigations ).toEqual( [] );
	} );

	test( 'shows a refused send in "Last test email" with its error', async ( { admin, page } ) => {
		await page.route( testRoute, ( route ) =>
			route.fulfill( { status: 200, contentType: 'application/json', body: JSON.stringify( { sent: false, to: 'admin@example.org', error: 'No mailer.' } ) } )
		);
		await admin.visitAdminPage( SCREEN );
		await page.getByRole( 'button', { name: 'Send test email' } ).click();
		await expect( page.locator( '#perfcron-last-test' ) ).toHaveText( /^Last test email: not sent at .+\. No mailer\.$/ );
	} );

	test( 'shows the mail error and a hint when wp_mail refuses', async ( { admin, page } ) => {
		await page.route( testRoute, ( route ) =>
			route.fulfill( {
				status: 200,
				contentType: 'application/json',
				body: JSON.stringify( { sent: false, to: 'admin@example.org', error: 'Could not instantiate mail function.' } ),
			} )
		);
		await admin.visitAdminPage( SCREEN );
		await page.getByRole( 'button', { name: 'Send test email' } ).click();
		const result = page.locator( '#perfcron-alert-test-result' );
		await expect( result ).toContainText( 'The test email to admin@example.org could not be sent: Could not instantiate mail function.' );
		await expect( result ).toContainText( 'Check the site\'s mail setup' );
		await expect( result ).toHaveClass( /perfcron-error/ );
	} );

	test( 'has no axe-core violations', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		await expect( page.getByRole( 'button', { name: 'Send test email' } ) ).toBeVisible();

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
