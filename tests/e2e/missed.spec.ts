import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eMissed, ourLogLines, readDebugLog } from './utils/debug-log';

// SPEC §8 F7: missed scheduled posts show on the Overview, after the status header (#314), with
// Publish now behind a confirmation that lists them. Hidden when there are none.
const SLUG = 'performant-cron-manager';
const SCREEN = `tools.php?page=${ SLUG }`;

test.describe( 'Missed scheduled posts', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
	} );

	test.beforeEach( () => {
		clearDebugLog();
		e2eMissed( 'add' );
	} );

	test.afterAll( () => e2eMissed( 'remove' ) );

	test.afterEach( () => {
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test( 'at 390 px each cell shows its column label (#229)', async ( { admin, page } ) => {
		await page.setViewportSize( { width: 390, height: 844 } );
		await admin.visitAdminPage( SCREEN );
		const first = page.locator( '#perfcron-missed-posts tbody tr' ).first();
		await expect( first ).toBeVisible();
		const headings = await page.locator( '#perfcron-missed-posts thead th' ).allTextContents();
		const cells = first.locator( 'td' );
		await expect( cells ).toHaveCount( headings.length );
		for ( let i = 0; i < headings.length; i++ ) {
			await expect( cells.nth( i ) ).toHaveAttribute( 'data-colname', headings[ i ] );
		}
	} );

	test( 'lists missed posts, oldest first, and not ones still within the grace', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const block = page.getByRole( 'region', { name: 'Missed scheduled posts' } );
		await expect( block ).toBeVisible();
		await expect( block.getByRole( 'status' ) ).toHaveText( '2 posts missed their schedule.' );

		const rows = block.locator( 'tbody tr' );
		await expect( rows ).toHaveCount( 2 );
		await expect( rows.nth( 0 ).locator( 'td' ).nth( 0 ) ).toHaveText( 'E2E missed post' );
		await expect( rows.nth( 0 ).locator( 'td' ).nth( 1 ) ).toHaveText( 'Post' );
		await expect( rows.nth( 0 ).locator( 'time' ) ).toHaveText( '2 hours ago' );
		await expect( rows.nth( 1 ).locator( 'td' ).nth( 1 ) ).toHaveText( 'Page' );
		await expect( rows.nth( 0 ).getByRole( 'link', { name: 'E2E missed post' } ) ).toHaveAttribute( 'href', /post\.php\?post=\d+&action=edit/ );
		await expect( block ).not.toContainText( 'E2E just late post' );
	} );

	test( 'Publish now asks first, listing the posts; Cancel publishes nothing', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const block = page.getByRole( 'region', { name: 'Missed scheduled posts' } );
		await block.getByRole( 'button', { name: 'Publish now' } ).click();

		const confirm = block.getByRole( 'group', { name: /Publish these posts now\?/ } );
		await expect( confirm.getByRole( 'listitem' ) ).toHaveText( [ 'E2E missed post', 'E2E missed page' ] );
		await expect( confirm.getByRole( 'button', { name: 'Yes, publish them' } ) ).toBeFocused();

		await confirm.getByRole( 'button', { name: 'Cancel' } ).click();
		await expect( confirm ).toBeHidden();
		await page.reload();
		await expect( block.locator( 'tbody tr' ) ).toHaveCount( 2 );
	} );

	test( 'publishes after confirming, then the block reports it and empties', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const block = page.getByRole( 'region', { name: 'Missed scheduled posts' } );
		await block.getByRole( 'button', { name: 'Publish now' } ).click();
		await block.getByRole( 'button', { name: 'Yes, publish them' } ).click();

		await expect( block.getByRole( 'status' ) ).toHaveText( '2 posts published.' );
		await expect( block.locator( 'tbody tr' ) ).toHaveCount( 0 );
		await expect( block.getByRole( 'button', { name: 'Publish now' } ) ).toBeHidden();

		// Logged as missed_publish runs of core's publish_future_post.
		await admin.visitAdminPage( `${ SCREEN }&tab=log` );
		await page.getByLabel( 'Hook' ).selectOption( 'publish_future_post' );
		await expect( page.locator( '#perfcron-log tbody tr' ) ).toHaveCount( 2 );

		// Nothing missed any more: the block stays hidden once GET /missed has answered.
		const missed = page.waitForResponse( ( response ) => response.url().includes( 'missed' ) && response.request().method() === 'GET' );
		await admin.visitAdminPage( SCREEN );
		await missed;
		await expect( page.locator( '#perfcron-missed' ) ).toBeAttached();
		await expect( page.getByRole( 'region', { name: 'Missed scheduled posts' } ) ).toBeHidden();
	} );

	test( 'is not on the Events tab', async ( { admin, page } ) => {
		await admin.visitAdminPage( `${ SCREEN }&tab=events` );
		await expect( page.locator( '#perfcron-events tbody tr' ).first() ).toBeVisible();
		await expect( page.locator( '#perfcron-missed' ) ).toHaveCount( 0 );
		await expect( page.getByRole( 'region', { name: 'Missed scheduled posts' } ) ).toHaveCount( 0 );
	} );

	test( 'has no axe-core violations, with the confirmation open', async ( { admin, page } ) => {
		await admin.visitAdminPage( SCREEN );
		const block = page.getByRole( 'region', { name: 'Missed scheduled posts' } );
		await expect( block.locator( 'tbody tr' ).first() ).toBeVisible();
		await block.getByRole( 'button', { name: 'Publish now' } ).click();

		await page.addScriptTag( { path: require.resolve( 'axe-core/axe.min.js' ) } );
		const violations = await page.evaluate( async () => {
			// @ts-expect-error axe is injected above.
			const result = await window.axe.run( '.perfcron' );
			return result.violations.map( ( v: { id: string; nodes: unknown[] } ) => `${ v.id } (${ v.nodes.length })` );
		} );
		expect( violations ).toEqual( [] );
	} );
} );
