import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, ourLogLines, readDebugLog } from './utils/debug-log';

// SPEC §9 component 16 (#156): the Copy diagnostics section at the bottom of the Diagnosis tab.
// The block is in a read-only textarea (works without JavaScript); the button copies it, and when
// the clipboard is refused it selects the text and says how to copy it.
const SLUG = 'performant-cron-manager';
const SCREEN = `tools.php?page=${ SLUG }&tab=diagnosis`;
const SETTINGS = '/performant-cron/v1/settings';
const COPIED = 'Diagnostics copied.';
const FALLBACK = 'Press Ctrl+C (Cmd+C on a Mac) to copy.';

test.describe( 'Copy diagnostics', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
	} );

	test.beforeEach( () => clearDebugLog() );

	test.afterEach( () => {
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test( 'the button copies the textarea and the live region says so', async ( { admin, page, context } ) => {
		await context.grantPermissions( [ 'clipboard-read', 'clipboard-write' ] );
		await admin.visitAdminPage( SCREEN );
		const field = page.getByLabel( 'Diagnostics', { exact: true } );
		await expect( field ).toHaveAttribute( 'readonly', '' );

		await page.getByRole( 'button', { name: 'Copy diagnostics' } ).click();

		await expect( page.locator( '#perfcron-copy-diagnostics-state' ) ).toHaveText( COPIED );
		await expect( page.locator( '#a11y-speak-polite' ) ).toContainText( COPIED );
		const copied = await page.evaluate( () => navigator.clipboard.readText() );
		expect( copied ).toBe( await field.inputValue() );
		expect( copied ).toContain( '-- Settings --' );
	} );

	test( 'when the clipboard is refused, the text is selected and the fallback is shown', async ( { admin, page } ) => {
		await page.addInitScript( () => {
			Object.defineProperty( navigator, 'clipboard', {
				value: { writeText: () => Promise.reject( new DOMException( 'Denied', 'NotAllowedError' ) ) },
			} );
		} );
		await admin.visitAdminPage( SCREEN );
		const field = page.getByLabel( 'Diagnostics', { exact: true } );

		await page.getByRole( 'button', { name: 'Copy diagnostics' } ).click();

		await expect( page.locator( '#perfcron-copy-diagnostics-state' ) ).toHaveText( FALLBACK );
		await expect( field ).toBeFocused();
		const selected = await field.evaluate( ( node: HTMLTextAreaElement ) => node.value.slice( node.selectionStart, node.selectionEnd ) );
		expect( selected ).toBe( await field.inputValue() );
	} );

	test( 'has no email address and no URL beyond the site scheme and host', async ( { admin, page, requestUtils } ) => {
		await requestUtils.rest( { path: SETTINGS, method: 'POST', data: { alert_email: 'ops-team@example.org' } } );
		try {
			await admin.visitAdminPage( SCREEN );
			const value = await page.getByLabel( 'Diagnostics', { exact: true } ).inputValue();
			const site = new URL( page.url() );

			expect( value ).not.toMatch( /[^\s@]+@[^\s@]+\.[^\s@]+/ );
			expect( value ).not.toContain( 'ops-team' );
			const urls = value.match( /\bhttps?:\/\/[^\s|,]+/g ) ?? [];
			expect( urls.length ).toBeGreaterThan( 0 );
			for ( const url of urls ) {
				expect( url ).toBe( `${ site.protocol }//${ site.hostname }` );
			}
		} finally {
			await requestUtils.rest( { path: SETTINGS, method: 'POST', data: { alert_email: '' } } );
		}
	} );

	test( 'Tab reaches the textarea, then the button; axe-core finds nothing serious', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const field = page.getByLabel( 'Diagnostics', { exact: true } );
		const button = page.getByRole( 'button', { name: 'Copy diagnostics' } );
		await page.getByRole( 'button', { name: 'Run diagnosis' } ).focus();
		for ( let i = 0; i < 10 && ! ( await field.evaluate( ( node ) => node === document.activeElement ) ); i++ ) {
			await page.keyboard.press( 'Tab' );
		}
		await expect( field ).toBeFocused();
		await page.keyboard.press( 'Tab' );
		await expect( button ).toBeFocused();

		// axe-core is already in the lockfile (through @wordpress/scripts); no new dependency.
		await page.addScriptTag( { path: require.resolve( 'axe-core/axe.min.js' ) } );
		const violations = await page.evaluate( async () => {
			// @ts-expect-error axe is injected above.
			const result = await window.axe.run( '.perfcron' );
			return result.violations
				.filter( ( v: { impact: string } ) => v.impact === 'serious' || v.impact === 'critical' )
				.map( ( v: { id: string; nodes: unknown[] } ) => `${ v.id } (${ v.nodes.length })` );
		} );
		expect( violations ).toEqual( [] );
	} );
} );

test.describe( 'Copy diagnostics without JavaScript', () => {
	test.use( { javaScriptEnabled: false } );

	test( 'the textarea holds the block and the button is not shown', async ( { page } ) => {
		await page.goto( `/wp-admin/${ SCREEN }` );
		const field = page.getByLabel( 'Diagnostics', { exact: true } );
		await expect( field ).toBeVisible();
		await expect( field ).toHaveValue( /-- Settings --/ );
		await expect( page.locator( '#perfcron-copy-diagnostics' ) ).toBeHidden();
	} );
} );
