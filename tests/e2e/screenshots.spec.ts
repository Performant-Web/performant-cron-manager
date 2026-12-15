import fs from 'node:fs';
import path from 'node:path';
import { test, expect, type Page } from '@wordpress/e2e-test-utils-playwright';
import { execFileSync } from 'node:child_process';

// The wordpress.org screenshots (#160): five screens, each answering a question a visitor has, saved
// as .wordpress-org/screenshot-<n>.png at 1280 × 800 for the release job to copy to SVN's assets/.
// Regenerate them on the dev stack with:
//
//     npx playwright test --grep @screenshots
//
// (bin/check --fast also runs this spec when it is the changed one). The normal e2e run leaves it out:
// playwright.config.ts inverts the @screenshots tag unless the command line asks for it.
// The scene comes from tests/e2e/fixtures/screenshots.php; the browser clock is frozen, so only the
// server's relative times ("4 minutes ago") can differ between two runs.
const SLUG = 'performant-cron-manager';
const OUT = path.join( process.cwd(), '.wordpress-org' );
const FIXTURE = `wp-content/plugins/${ SLUG }/tests/e2e/fixtures/screenshots.php`;

function scene( action: 'add' | 'loopback-blocked' | 'remove' ): void {
	const options = { encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'pipe' ] } as const;
	const root = process.env.PERFCRON_WP_ROOT;
	const script = `wp eval-file ${ FIXTURE } ${ action }`;
	if ( root ) {
		execFileSync( 'sh', [ '-c', script ], { ...options, cwd: root } );
	} else {
		execFileSync( 'npx', [ 'wp-env', 'run', 'tests-cli', 'sh', '-c', script ], options );
	}
}

async function shoot( page: Page, n: number ): Promise< void > {
	// Hover and focus rings stay out of the picture.
	await page.mouse.move( 0, 0 );
	await page.evaluate( () => ( document.activeElement as HTMLElement | null )?.blur() );
	fs.mkdirSync( OUT, { recursive: true } );
	const file = path.join( OUT, `screenshot-${ n }.png` );
	await page.screenshot( { path: file, animations: 'disabled', caret: 'hide' } );
	await test.info().attach( `screenshot-${ n }`, { path: file, contentType: 'image/png' } );
}

test.describe( 'wordpress.org screenshots @screenshots', () => {
	test.use( { viewport: { width: 1280, height: 800 }, locale: 'en-US', colorScheme: 'light' } );

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
		scene( 'add' );
	} );

	test.afterAll( () => scene( 'remove' ) );

	test.beforeEach( async ( { page } ) => {
		await page.clock.setFixedTime( new Date( '2026-12-14T10:00:00Z' ) );
	} );

	const screen = ( tab: string ) => `tools.php?page=${ SLUG }${ tab ? `&tab=${ tab }` : '' }`;

	test( '1 Overview: is my cron running?', async ( { admin, page } ) => {
		await admin.visitAdminPage( screen( '' ) );
		await expect( page.locator( '.perfcron' ) ).toContainText( 'Needs attention' );
		await shoot( page, 1 );
	} );

	test( '2 Events: what is scheduled, and by whom?', async ( { admin, page } ) => {
		await admin.visitAdminPage( screen( 'events' ) );
		const table = page.locator( '.perfcron' );
		await expect( table ).toContainText( 'Shop Inventory Sync' );
		await expect( table ).toContainText( 'gallery_regenerate_thumbnails' );
		await shoot( page, 2 );
	} );

	test( '3 Diagnosis: why did it stop?', async ( { admin, page } ) => {
		scene( 'loopback-blocked' );
		await admin.visitAdminPage( screen( 'diagnosis' ) );
		await page.getByRole( 'button', { name: 'Run diagnosis' } ).click();
		await expect( page.locator( '.perfcron-diagnosis-overall' ) ).toHaveText( 'Overall: Failed' );
		// The failed check, its cause and its fix in view, under the passed ones before it.
		const failed = page.locator( '.perfcron-check[data-id="spawn"]' );
		await expect( failed.locator( '.perfcron-status' ) ).toHaveText( /Failed/ );
		await failed.evaluate( ( node ) => node.scrollIntoView( { block: 'end' } ) );
		await shoot( page, 3 );
		scene( 'add' );
	} );

	test( '4 Action Scheduler: past due and failed actions', async ( { admin, page } ) => {
		await admin.visitAdminPage( screen( 'as' ) );
		await expect( page.locator( '.perfcron' ) ).toContainText( 'shop_inventory_import_batch' );
		await shoot( page, 4 );
	} );

	test( '5 Log: a failed run, its error and file:line', async ( { admin, page } ) => {
		await admin.visitAdminPage( screen( 'log' ) );
		await expect( page.locator( '.perfcron' ) ).toContainText( 'class-archive.php:214' );
		await shoot( page, 5 );
	} );
} );
