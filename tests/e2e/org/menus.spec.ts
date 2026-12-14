import { test, expect, type Page } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, ourLogLines, readDebugLog } from '../utils/debug-log';

// Org pain suite (factory QUALITY §3 menus.spec). SPEC §9 Admin UI, §7, AGENTS.md "Never": activating
// the plugin adds one Tools submenu ("Cron Manager") and nothing else: no top-level menu, no
// admin-bar item, and no Dashboard widget with default settings.
const SLUG = 'performant-cron-manager';

type Snapshot = { menu: string[]; adminBar: string[]; widgets: string[] };

/** The Dashboard's admin menu links, admin-bar items and widgets. */
async function snapshot( page: Page, admin: { visitAdminPage: ( path: string ) => Promise< unknown > } ): Promise< Snapshot > {
	await admin.visitAdminPage( 'index.php' );
	await expect( page.locator( '#adminmenu' ) ).toBeVisible();
	return {
		menu: await page.locator( '#adminmenu a' ).evaluateAll( ( links ) =>
			links.map( ( a ) => {
				const top = a.closest( 'li.menu-top' )?.id ?? '';
				// Count bubbles (updates, comments) aren't part of the label.
				const label = Array.from( a.childNodes ).filter( ( n ) => ! ( n instanceof Element && n.matches( '.update-plugins, .awaiting-mod' ) ) ).map( ( n ) => n.textContent ).join( '' ).replace( /\s+/g, ' ' ).trim();
				return `${ top } | ${ a.getAttribute( 'href' ) } | ${ label }`;
			} )
		),
		adminBar: await page.locator( '#wpadminbar li[id]' ).evaluateAll( ( items ) => items.map( ( li ) => li.id ) ),
		widgets: await page.locator( '#dashboard-widgets .postbox' ).evaluateAll( ( boxes ) => boxes.map( ( box ) => box.id ) ),
	};
}

test.describe( 'Menus', () => {
	test.beforeEach( () => {
		clearDebugLog();
	} );

	test.afterEach( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
	} );

	test( 'activating adds one Tools submenu, and no top-level menu, admin-bar item or Dashboard widget', async ( { admin, page, requestUtils } ) => {
		await requestUtils.deactivatePlugin( SLUG );
		const inactive = await snapshot( page, admin );

		await requestUtils.activatePlugin( SLUG );
		const settings = await requestUtils.rest< Record< string, unknown > >( { path: '/performant-cron/v1/settings' } );
		expect( settings.dashboard_widget ).toBe( false );
		const active = await snapshot( page, admin );

		expect( active.menu.filter( ( link ) => ! inactive.menu.includes( link ) ) ).toEqual( [ `menu-tools | tools.php?page=${ SLUG } | Cron Manager` ] );
		expect( inactive.menu.filter( ( link ) => ! active.menu.includes( link ) ) ).toEqual( [] );
		expect( active.adminBar ).toEqual( inactive.adminBar );
		expect( active.widgets ).toEqual( inactive.widgets );

		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );
} );
