import fs from 'node:fs';
import path from 'node:path';
import { test, expect, type Page } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eRtl, ourLogLines, readDebugLog } from './utils/debug-log';

// #202, STANDARDS §7.5 (RTL-safe admin CSS) and SPEC §9 Admin UI: our one stylesheet uses logical
// properties, so a right-to-left admin mirrors our screens without a second -rtl.css file. Every
// tab is loaded right-to-left (the fixture mu-plugin, no language pack needed) and left-to-right.
const SLUG = 'performant-cron-manager';
const SCREEN = `tools.php?page=${ SLUG }`;
// The standalone plugin (CI's companion, the dev image), so the Action Scheduler tab shows.
const ACTION_SCHEDULER = 'action-scheduler';
const TAGS = [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa' ];
const PHYSICAL = /(margin|padding|border)-(left|right)|text-align: *(left|right)|float: *(left|right)/;

/** The page's direction as laid out; an LTR admin sets no dir attribute, so document.dir is ''. */
async function direction( page: Page ): Promise< { attribute: string; computed: string } > {
	return page.evaluate( () => ( { attribute: document.dir, computed: getComputedStyle( document.documentElement ).direction } ) );
}

/** Every tab in the Cron Manager screens navigation, found at run time so a later tab is checked too. */
function tabs( page: Page ): Promise< { label: string; url: string }[] > {
	return page
		.getByRole( 'navigation', { name: 'Cron Manager screens' } )
		.getByRole( 'link' )
		.evaluateAll( ( links ) => links.map( ( link ) => ( { label: link.textContent ?? '', url: ( link as HTMLAnchorElement ).href } ) ) );
}

/** Serious and critical axe-core violations inside our screen. */
async function seriousViolations( page: Page ): Promise< string[] > {
	if ( ! ( await page.evaluate( () => 'axe' in window ) ) ) {
		// axe-core is already in the lockfile (through @wordpress/scripts); no new dependency.
		await page.addScriptTag( { path: require.resolve( 'axe-core/axe.min.js' ) } );
	}
	return page.evaluate( async ( tags ) => {
		// @ts-expect-error axe is injected above.
		const result = await window.axe.run( { include: [ '.wrap.perfcron' ] }, { runOnly: { type: 'tag', values: tags } } );
		return result.violations
			.filter( ( v: { impact: string } ) => v.impact === 'serious' || v.impact === 'critical' )
			.map( ( v: { id: string; impact: string; nodes: { target: string[] }[] } ) => `${ v.id } [${ v.impact }] ${ v.nodes.map( ( n ) => n.target.join( ' ' ) ).join( ', ' ) }` );
	}, TAGS );
}

test( 'our stylesheets use no physical left/right properties', () => {
	const dir = path.join( __dirname, '../../assets' );
	const found = fs
		.readdirSync( dir )
		.filter( ( file ) => file.endsWith( '.css' ) )
		.flatMap( ( file ) =>
			fs
				.readFileSync( path.join( dir, file ), 'utf8' )
				.split( '\n' )
				.map( ( line, i ) => `${ file }:${ i + 1 }: ${ line.trim() }` )
				.filter( ( line ) => PHYSICAL.test( line ) )
		);
	expect( found ).toEqual( [] );
} );

for ( const dir of [ 'rtl', 'ltr' ] as const ) {
	const start = dir === 'rtl' ? 'right' : 'left';
	const end = dir === 'rtl' ? 'left' : 'right';

	test.describe( `Admin screens, ${ dir }`, () => {
		let activated = false;

		test.use( { viewport: { width: 1280, height: 800 } } );

		test.beforeAll( async ( { requestUtils } ) => {
			await requestUtils.activatePlugin( SLUG );
			const plugins = ( await requestUtils.rest( { path: '/wp/v2/plugins' } ) ) as { plugin: string; status: string }[];
			const plugin = plugins.find( ( item ) => item.plugin.split( '/' )[ 0 ] === ACTION_SCHEDULER );
			if ( plugin && plugin.status !== 'active' ) {
				await requestUtils.activatePlugin( ACTION_SCHEDULER );
				activated = true;
			}
			e2eRtl( dir === 'rtl' );
		} );

		test.afterAll( async ( { requestUtils } ) => {
			e2eRtl( false );
			if ( activated ) {
				await requestUtils.deactivatePlugin( ACTION_SCHEDULER );
			}
		} );

		test.beforeEach( () => clearDebugLog() );

		test.afterEach( () => {
			expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
		} );

		test( `the Overview status border is on the ${ start }`, async ( { admin, page } ) => {
			await admin.visitAdminPage( SCREEN );
			expect( await direction( page ) ).toEqual( { attribute: dir === 'rtl' ? 'rtl' : '', computed: dir } );
			const box = page.locator( '.perfcron-overview' );
			await expect( box ).toHaveCSS( `border-${ start }-width`, '4px' );
			await expect( box ).toHaveCSS( `border-${ end }-width`, '0px' );
			await test.info().attach( `overview-${ dir }`, { body: await page.screenshot(), contentType: 'image/png' } );
		} );

		test( 'every tab loads with no horizontal scrollbar and no serious axe-core violation', async ( { admin, page } ) => {
			test.setTimeout( 200_000 );
			await admin.visitAdminPage( SCREEN );
			const found = await tabs( page );
			expect( found.map( ( tab ) => tab.label ) ).toEqual( expect.arrayContaining( [ 'Overview', 'Events', 'Log' ] ) );

			const problems: string[] = [];
			for ( const tab of found ) {
				await page.goto( tab.url );
				// Web-first waits (QUALITY §8.1 item 4): the screen and this tab's current link are shown.
				await expect( page.locator( '.wrap.perfcron' ) ).toBeVisible();
				await expect(
					page.getByRole( 'navigation', { name: 'Cron Manager screens' } ).getByRole( 'link', { name: tab.label, exact: true } )
				).toHaveAttribute( 'aria-current', 'page' );
				expect( ( await direction( page ) ).computed, tab.label ).toBe( dir );
				const overflow = await page.evaluate( () => document.documentElement.scrollWidth - document.documentElement.clientWidth );
				if ( overflow > 0 ) {
					problems.push( `${ tab.label }: ${ overflow }px horizontal scroll` );
				}
				for ( const violation of await seriousViolations( page ) ) {
					problems.push( `${ tab.label }: ${ violation }` );
				}
				await test.info().attach( `${ tab.label }-${ dir }`, { body: await page.screenshot( { fullPage: true } ), contentType: 'image/png' } );
			}
			const checked = found.map( ( tab ) => tab.label ).join( ', ' );
			test.info().annotations.push( { type: 'checked', description: checked } );
			// The run log names the tabs, so a missing one (Action Scheduler where it isn't installed) shows.
			console.log( `rtl.spec checked (${ dir }): ${ checked }` ); // eslint-disable-line no-console
			expect( problems ).toEqual( [] );
		} );
	} );
}
