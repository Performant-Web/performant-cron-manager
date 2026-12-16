import { test, expect, type Page } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, ourLogLines, readDebugLog } from './utils/debug-log';

// SPEC §8 F4 and §9 AdminScreens (#182): the Diagnosis tab has one "Run diagnosis" button that
// calls POST /diagnose and lists every check with its status in words, and for anything that
// didn't pass, its cause and fix. Opening the tab runs no check.
const SLUG = 'performant-cron-manager';
const SCREEN = `tools.php?page=${ SLUG }&tab=diagnosis`;
const ROUTE = /performant-cron(\/|%2F)v1(\/|%2F)diagnose/;
const WORDS = [ 'Passed', 'Warning', 'Failed', "Couldn't run" ];

type Check = { id: string; label: string; status: string; cause: string; fix: string; command: string | null; learn_more: string | null };
const GUIDE = 'https://performantweb.com/guides/wp-cron-not-running';

/** axe-core's serious and critical violations on our screen. */
async function axeViolations( page: Page ) {
	// axe-core is already in the lockfile (through @wordpress/scripts); no new dependency.
	await page.addScriptTag( { path: require.resolve( 'axe-core/axe.min.js' ) } );
	return page.evaluate( async () => {
		// @ts-expect-error axe is injected above.
		const result = await window.axe.run( '.perfcron' );
		return result.violations
			.filter( ( v: { impact: string } ) => v.impact === 'serious' || v.impact === 'critical' )
			.map( ( v: { id: string; nodes: unknown[] } ) => `${ v.id } (${ v.nodes.length })` );
	} );
}

/** Press the button and wait for the route's answer; returns it with the time it took. */
async function run( page: Page, press: () => Promise< void > ) {
	const started = Date.now();
	const answer = page.waitForResponse( ( response ) => ROUTE.test( response.url() ) && response.request().method() === 'POST' );
	await press();
	const response = await answer;
	return { body: ( await response.json() ) as { status: string; checks: Check[] }, ms: Date.now() - started };
}

test.describe( 'Diagnosis tab', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
	} );

	test.beforeEach( () => clearDebugLog() );

	test.afterEach( () => {
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test( 'is a tab, and opening it runs no check', async ( { admin, page } ) => {
		const calls: string[] = [];
		page.on( 'request', ( request ) => ROUTE.test( request.url() ) && calls.push( request.url() ) );
		await admin.visitAdminPage( SCREEN );
		const tabs = page.getByRole( 'navigation', { name: 'Cron Manager screens' } );
		await expect( tabs.getByRole( 'link', { name: 'Diagnosis' } ) ).toHaveAttribute( 'aria-current', 'page' );
		await expect( page.getByRole( 'button', { name: 'Run diagnosis' } ) ).toBeEnabled();
		await expect( page.locator( '#perfcron-diagnosis-results' ) ).toBeEmpty();
		await expect( page.locator( 'script[src*="assets/events.js"]' ) ).toHaveCount( 0 );
		expect( calls ).toEqual( [] );
	} );

	test( 'shows loading, then one result per check with its status, cause and fix', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const button = page.getByRole( 'button', { name: 'Run diagnosis' } );
		// Hold the answer back a moment so the loading state can be seen.
		await page.route( ROUTE, async ( route ) => {
			await new Promise( ( resolve ) => setTimeout( resolve, 500 ) );
			await route.continue();
		} );

		const { body, ms } = await run( page, async () => {
			await button.click();
			await expect( page.locator( '#perfcron-diagnosis-state' ) ).toHaveText( 'Running the checks. This can take up to 10 seconds.' );
			await expect( button ).toBeDisabled();
		} );
		expect( ms, 'SPEC §8 F4: results within 10 s' ).toBeLessThan( 10_000 );

		const items = page.locator( '.perfcron-check' );
		await expect( items ).toHaveCount( body.checks.length );
		expect( body.checks.map( ( check ) => check.id ) ).toContain( 'spawn' );
		for ( const [ i, check ] of body.checks.entries() ) {
			const node = items.nth( i );
			await expect( node.getByRole( 'heading', { level: 3 } ) ).toHaveText( check.label );
			await expect( node.locator( '.perfcron-status' ) ).toHaveText( new RegExp( WORDS.join( '|' ) ) );
			if ( check.status !== 'pass' ) {
				await expect( node ).toContainText( `Cause: ${ check.cause }` );
				if ( check.fix ) {
					await expect( node ).toContainText( `Fix: ${ check.fix }` );
				}
			}
			const link = node.getByRole( 'link', { name: `Learn more: ${ check.label }` } );
			await expect( link ).toHaveCount( check.status !== 'pass' && check.learn_more ? 1 : 0 );
		}
		await expect( page.locator( '.perfcron-diagnosis-overall' ) ).toHaveText( /^Overall: / );
		await expect( button ).toBeEnabled();
		await test.info().attach( 'diagnosis', { body: await page.screenshot( { fullPage: true } ), contentType: 'image/png' } );
	} );

	test( "a failing check shows its cause and fix as text, never HTML", async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		await page.route( ROUTE, ( route ) =>
			route.fulfill( {
				json: {
					status: 'fail',
					checks: [
						{ id: 'spawn', label: 'Spawn test', status: 'fail', cause: 'Loopback <b>blocked</b>', fix: 'Ask your host.', details: { http_status: 403, time_ms: 12 } },
						{ id: 'ok', label: 'All good', status: 'pass', cause: '', fix: '', details: {} },
					],
				},
			} )
		);
		await page.getByRole( 'button', { name: 'Run diagnosis' } ).click();

		const failed = page.locator( '.perfcron-check[data-id="spawn"]' );
		await expect( failed.locator( '.perfcron-status' ) ).toHaveText( /Failed/ );
		await expect( failed ).toContainText( 'Cause: Loopback <b>blocked</b>' );
		await expect( failed ).toContainText( 'Fix: Ask your host.' );
		await expect( failed.locator( 'b' ) ).toHaveCount( 0 );
		await failed.getByText( 'Details' ).click();
		await expect( failed.locator( 'dd' ).first() ).toHaveText( '403' );
		const passed = page.locator( '.perfcron-check[data-id="ok"]' );
		await expect( passed.locator( '.perfcron-status' ) ).toHaveText( /Passed/ );
		await expect( passed ).not.toContainText( 'Cause:' );
		await expect( page.locator( '.perfcron-diagnosis-overall' ) ).toHaveText( 'Overall: Failed' );
	} );

	test( 'the server cron line is in its own code element, with no punctuation after it', async ( { admin, page } ) => {
		// #235: a line inline in the fix sentence picked up the sentence's full stop when copied.
		const line = '*/5 * * * * wget -q -O - http://localhost:8888/wp-cron.php?doing_wp_cron >/dev/null 2>&1';
		await admin.visitAdminPage( SCREEN );
		await page.route( ROUTE, ( route ) =>
			route.fulfill( {
				json: {
					status: 'fail',
					checks: [
						{
							id: 'spawn',
							label: 'Spawn test',
							status: 'fail',
							cause: 'Your host blocks the site from calling itself.',
							fix: 'Ask the host to allow loopback requests, or set up a server cron with this line:',
							command: line,
							details: {},
							learn_more: null,
						},
					],
				},
			} )
		);
		await page.getByRole( 'button', { name: 'Run diagnosis' } ).click();

		const failed = page.locator( '.perfcron-check[data-id="spawn"]' );
		await expect( failed ).toContainText( 'Fix: Ask the host to allow loopback requests, or set up a server cron with this line:' );
		const code = failed.locator( 'p > code' );
		await expect( code ).toHaveCount( 1 );
		expect( await code.textContent() ).toBe( line );
		// The code element is the paragraph's only content: nothing before or after it to copy along.
		expect( await code.locator( '..' ).textContent() ).toBe( line );
	} );

	test( 'a problem links its guide; a pass does not; axe-core finds nothing serious', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		await page.route( ROUTE, ( route ) =>
			route.fulfill( {
				json: {
					status: 'fail',
					checks: [
						{ id: 'spawn', label: 'Spawn test', status: 'fail', cause: 'Loopback blocked.', fix: 'Ask your host.', details: {}, learn_more: GUIDE },
						{ id: 'stuck_lock', label: 'Cron lock', status: 'warn', cause: 'Lock is old.', fix: 'Clear it.', details: {}, learn_more: null },
						{ id: 'last_tick', label: 'Last run', status: 'pass', cause: '', fix: '', details: {}, learn_more: null },
					],
				},
			} )
		);
		await page.getByRole( 'button', { name: 'Run diagnosis' } ).click();

		const failed = page.locator( '.perfcron-check[data-id="spawn"]' );
		const link = failed.getByRole( 'link', { name: 'Learn more: Spawn test' } );
		await expect( link ).toHaveText( 'Learn more' );
		await expect( link ).toHaveAttribute( 'href', GUIDE );
		await expect( link ).not.toHaveAttribute( 'target', /.*/ );
		await expect( failed.locator( 'p' ).last() ).toHaveText( 'Learn more' ); // After the fix.
		await expect( page.locator( '.perfcron-check[data-id="stuck_lock"] a' ) ).toHaveCount( 0 );
		await expect( page.locator( '.perfcron-check[data-id="last_tick"] a' ) ).toHaveCount( 0 );
		expect( await axeViolations( page ) ).toEqual( [] );
		await test.info().attach( 'learn-more', { body: await failed.screenshot(), contentType: 'image/png' } );
	} );

	test( 'when the route fails, the error shows and the button works again', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		await page.route( ROUTE, ( route ) => route.fulfill( { status: 500, json: { code: 'boom', message: 'Server exploded' } } ) );
		const button = page.getByRole( 'button', { name: 'Run diagnosis' } );
		await button.click();

		await expect( page.locator( '#perfcron-diagnosis-state' ) ).toHaveText( "Couldn't run the diagnosis: Server exploded." );
		await expect( button ).toBeEnabled();

		await page.unroute( ROUTE );
		await run( page, () => button.click() );
		await expect( page.locator( '.perfcron-check' ).first() ).toBeVisible();
		await expect( page.locator( '#perfcron-diagnosis-state' ) ).toBeEmpty();
	} );

	test( 'works from the keyboard, and axe-core finds nothing serious', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const button = page.getByRole( 'button', { name: 'Run diagnosis' } );
		await page.getByRole( 'navigation', { name: 'Cron Manager screens' } ).getByRole( 'link', { name: 'Settings' } ).focus();
		for ( let i = 0; i < 10 && ! ( await button.evaluate( ( node ) => node === document.activeElement ) ); i++ ) {
			await page.keyboard.press( 'Tab' );
		}
		await expect( button ).toBeFocused();
		await run( page, () => page.keyboard.press( 'Enter' ) );
		await expect( page.locator( '.perfcron-check' ).first() ).toBeVisible();
		await expect( button ).toBeFocused();

		expect( await axeViolations( page ) ).toEqual( [] );
	} );
} );
