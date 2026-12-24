import { test, expect, type Page, type Locator } from '@wordpress/e2e-test-utils-playwright';
import { e2eRunNow } from './utils/debug-log';

// #390: clicking a tab, Run now, Pause, Resume, a filter or a page must not move the columns or the
// rows below. Column edges and the next row stay within 1 px; each tab's layout-shift score is at most 0.05.
const SLUG = 'performant-cron-manager';
const URL = ( tab: string ) => `tools.php?page=${ SLUG }&tab=${ tab }`;
const SIZES = [
	{ name: '1366', width: 1366, height: 900 },
	{ name: '390', width: 390, height: 844 },
];

/** The layout-shift score of the page so far (the browser's own entries). */
async function shiftScore( page: Page ): Promise< number > {
	return page.evaluate(
		() => ( window as unknown as { __perfcronShift: number } ).__perfcronShift
	);
}

async function columnEdges( table: Locator ): Promise< number[] > {
	return table.locator( 'thead th, thead td' ).evaluateAll( ( cells ) =>
		cells.flatMap( ( cell ) => {
			const box = cell.getBoundingClientRect();
			return box.width ? [ box.left, box.right ] : [];
		} )
	);
}

async function top( row: Locator ): Promise< number > {
	// One read, so a scroll between two reads (focus moving to a new button) can't count as a shift.
	return row.evaluate( ( node ) => node.getBoundingClientRect().top + window.scrollY );
}

function near( after: number[], before: number[] ) {
	expect( after.length ).toBe( before.length );
	after.forEach( ( value, i ) => expect( Math.abs( value - before[ i ] ) ).toBeLessThanOrEqual( 1 ) );
}

test.describe( 'Layout shift', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
		e2eRunNow( 'add' );
		e2eRunNow( 'many' );
	} );

	test.afterAll( () => {
		e2eRunNow( 'remove' );
	} );

	test.beforeEach( async ( { page } ) => {
		await page.addInitScript( () => {
			const w = window as unknown as { __perfcronShift: number; __perfcronSources: string[] };
			w.__perfcronShift = 0;
			w.__perfcronSources = [];
			new PerformanceObserver( ( list ) => {
				for ( const entry of list.getEntries() as unknown as { value: number; hadRecentInput: boolean; sources: { node?: Element; previousRect: DOMRect; currentRect: DOMRect }[] }[] ) {
					if ( ! entry.hadRecentInput ) {
						w.__perfcronShift += entry.value;
						entry.sources.forEach( ( source ) =>
							w.__perfcronSources.push( entry.value.toFixed( 3 ) + ' ' + [ source.previousRect, source.currentRect ].map( ( r ) => [ r.x, r.y, r.width, r.height ].map( Math.round ).join( ',' ) ).join( ' → ' ) + ' ' + ( source.node ? ( source.node as Element ).tagName + '#' + ( source.node as Element ).id + '.' + ( source.node as Element ).className : '?' ) )
						);
					}
				}
			} ).observe( { type: 'layout-shift', buffered: true } );
		} );
	} );

	for ( const size of SIZES ) {
		test.describe( `at ${ size.name } px`, () => {
			test.beforeEach( async ( { page } ) => {
				await page.setViewportSize( { width: size.width, height: size.height } );
			} );

			for ( const tab of [ 'overview', 'events', 'log', 'as', 'schedules', 'diagnosis', 'settings' ] ) {
				test( `the ${ tab } tab loads without shifting`, async ( { admin, page }, info ) => {
					await admin.visitAdminPage( URL( tab ) );
					await page.waitForLoadState( 'networkidle' );
					await page.waitForTimeout( 500 );
					await info.attach( `${ tab }-${ size.name }`, { body: await page.screenshot(), contentType: 'image/png' } );
					const sources = await page.evaluate( () => ( window as unknown as { __perfcronSources: string[] } ).__perfcronSources );
					expect( await shiftScore( page ), sources.join( '\n' ) ).toBeLessThanOrEqual( 0.05 );
				} );
			}

			test( 'the heading and tab bar stay put from tab to tab', async ( { admin, page } ) => {
				const places: number[] = [];
				for ( const tab of [ 'events', 'log', 'schedules', 'settings' ] ) {
					await admin.visitAdminPage( URL( tab ) );
					const nav = page.locator( '.nav-tab-wrapper' ).first();
					await expect( nav ).toBeVisible();
					places.push( ( await nav.boundingBox() )!.y );
				}
				places.forEach( ( y ) => expect( Math.abs( y - places[ 0 ] ) ).toBeLessThanOrEqual( 1 ) );
			} );

			test( 'Run now, Pause, Resume, filter and paging keep columns and rows in place', async ( { admin, page } ) => {
				await admin.visitAdminPage( URL( 'events' ) );
				const table = page.locator( '#perfcron-events' );
				const row = table.locator( 'tbody tr', { hasText: 'perfcron_e2e_run_ok' } ).first();
				await expect( row ).toBeVisible();
				const next = row.locator( 'xpath=following-sibling::tr[1]' );

				const measure = async () => ( { edges: await columnEdges( table ), next: await top( next ) } );
				const check = async ( before: Awaited< ReturnType< typeof measure > > ) => {
					near( await columnEdges( table ), before.edges );
					expect( Math.abs( ( await top( next ) ) - before.next ) ).toBeLessThanOrEqual( 1 );
				};

				// A retry may find the event paused.
				if ( await row.getByRole( 'button', { name: 'Resume' } ).count() ) {
					await row.getByRole( 'button', { name: 'Resume' } ).click();
					await expect( row.getByRole( 'button', { name: 'Pause' } ) ).toBeVisible();
				}

				let before = await measure();
				await row.getByRole( 'button', { name: 'Run now' } ).click();
				await expect( row.getByRole( 'status' ) ).toHaveText( /^Ran/ );
				// The row looks itself up again after a run; its Last run cell is part of what must not move.
				await expect( row ).toContainText( 'Succeeded' );
				await check( before );

				before = await measure();
				await row.getByRole( 'button', { name: 'Pause' } ).click();
				await expect( row.getByRole( 'status' ) ).toContainText( 'Paused' );
				await check( before );

				before = await measure();
				await row.getByRole( 'button', { name: 'Resume' } ).click();
				await expect( row.getByRole( 'status' ) ).toContainText( 'Resumed' );
				await check( before );

				const edges = await columnEdges( table );
				await page.getByLabel( 'Search hooks' ).fill( 'perfcron_e2e_run' );
				await page.getByRole( 'button', { name: 'Filter' } ).click();
				await expect( page.locator( '#perfcron-events-state' ) ).toContainText( /events?/ );
				near( await columnEdges( table ), edges );

				await page.getByLabel( 'Search hooks' ).fill( '' );
				await page.getByRole( 'button', { name: 'Filter' } ).click();
				await expect( page.locator( '#perfcron-events-state' ) ).toContainText( /events/ );
				const paged = await columnEdges( table );
				await page.getByRole( 'button', { name: 'Next page' } ).click();
				await expect( page.locator( '#perfcron-pager' ) ).toContainText( 'Page 2' );
				near( await columnEdges( table ), paged );
			} );
		} );
	}
} );
