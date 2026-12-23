import { test, expect, type Page } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, e2eActionScheduler, e2eEvents, e2eLog, e2eNoNags, ourLogLines, readDebugLog } from '../utils/debug-log';

// Org pain suite (factory QUALITY §2 Accessibility and §3 a11y.spec). SPEC §9 Admin UI: every
// list has empty, loading and error states, and is accessible (axe-core clean). axe-core runs on
// every tab in the Cron Manager screens navigation (found at run time, so a tab added later is
// checked too), in each state below, and fails on any serious or critical violation.
const SLUG = 'performant-cron-manager';
const SCREEN = `tools.php?page=${ SLUG }`;
// The standalone plugin (CI's companion, the dev image), so the Action Scheduler tab shows.
const ACTION_SCHEDULER = 'action-scheduler';
const TAGS = [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa' ];
const ERROR = { code: 'internal_server_error', message: 'Something went wrong.', data: { status: 500 } };

type State = { name: string; open: ( page: Page, url: string ) => Promise< void >; cleanup?: () => void };

/** Answer every REST call whose route contains `route` with a 500 (either permalink form). */
async function failRoute( page: Page, route: string ): Promise< void > {
	await page.route(
		( url: URL ) => decodeURIComponent( url.toString() ).includes( route ),
		( request ) => request.fulfill( { status: 500, contentType: 'application/json', body: JSON.stringify( ERROR ) } )
	);
}

/** Submit a filter form and wait for its live region to say nothing matched. */
async function filterToNothing( page: Page, form: string, field: string, state: string, text: string ): Promise< void > {
	await page.locator( form ).getByLabel( field ).fill( 'no_such_hook_anywhere' );
	await page.locator( form ).getByRole( 'button', { name: 'Filter' } ).click();
	await expect( page.locator( state ) ).toHaveText( text );
}

// The states each tab is checked in. A tab not listed here (one added later) is checked loaded.
const STATES: Record< string, State[] > = {
	overview: [
		{
			name: 'green',
			open: async ( page, url ) => {
				e2eNoNags( 'fresh' );
				await page.goto( url );
				// Green has no amber reasons (#234). Checked first, so a failure prints the reasons themselves,
				// as in diagnosis-causes.spec.ts (#365): the nightly's full run saw amber here, from another
				// spec's failed WP-Cron run (#371) and then its failed Action Scheduler action (#381).
				await expect( page.locator( '.perfcron-overview-reasons li' ) ).toHaveText( [] );
				await expect( page.locator( '.perfcron-overview' ) ).toHaveClass( /perfcron-overview-green/ );
			},
			cleanup: () => e2eNoNags( 'healthy' ),
		},
		{
			name: 'red',
			open: async ( page, url ) => {
				e2eNoNags( 'outage' );
				await page.goto( url );
				await expect( page.locator( '.perfcron-overview' ) ).toHaveClass( /perfcron-overview-red/ );
			},
			cleanup: () => e2eNoNags( 'healthy' ),
		},
	],
	events: [
		{
			name: 'loaded',
			open: async ( page, url ) => {
				e2eEvents( 'add' );
				await page.goto( url );
				const row = page.locator( '#perfcron-events tbody tr', { hasText: 'perfcron_e2e_orphan' } );
				await row.locator( 'details summary' ).click();
				await expect( row.locator( 'details pre' ) ).toBeVisible();
			},
			cleanup: () => e2eEvents( 'remove' ),
		},
		{
			name: 'empty',
			open: async ( page, url ) => {
				await page.goto( url );
				await expect( page.locator( '#perfcron-events tbody tr' ).first() ).toBeVisible();
				await filterToNothing( page, '.wrap.perfcron', 'Search hooks', '#perfcron-events-state', 'No events match these filters.' );
			},
		},
		{
			name: 'error',
			open: async ( page, url ) => {
				await failRoute( page, 'performant-cron/v1/events' );
				await page.goto( url );
				await expect( page.locator( '#perfcron-events-state' ) ).toContainText( 'Could not load events: Something went wrong.' );
			},
		},
	],
	log: [
		{
			name: 'loaded',
			open: async ( page, url ) => {
				e2eLog( 'add' );
				await page.goto( url );
				await expect( page.locator( '#perfcron-log tbody tr' ) ).toHaveCount( 50 );
			},
			cleanup: () => e2eLog( 'remove' ),
		},
		{
			name: 'empty',
			open: async ( page, url ) => {
				e2eLog( 'add' );
				await page.goto( url );
				await expect( page.locator( '#perfcron-log tbody tr' ) ).toHaveCount( 50 );
				await page.getByLabel( 'Hook' ).selectOption( 'perfcron_e2e_log_ok' );
				await page.getByLabel( 'Status' ).selectOption( 'failed' );
				await expect( page.locator( '#perfcron-log-state' ) ).toHaveText( 'No runs match these filters.' );
			},
			cleanup: () => e2eLog( 'remove' ),
		},
		{
			name: 'error',
			open: async ( page, url ) => {
				await failRoute( page, 'performant-cron/v1/log' );
				await page.goto( url );
				await expect( page.locator( '#perfcron-log-state' ) ).toContainText( 'Could not load the log: Something went wrong.' );
			},
		},
	],
	as: [
		{
			name: 'loaded',
			open: async ( page, url ) => {
				e2eActionScheduler( 'add' );
				await page.goto( url );
				await expect( page.locator( '#perfcron-as tbody tr' ) ).toHaveCount( 6 );
				await expect( page.locator( '#perfcron-as-past-due tbody tr' ) ).toHaveCount( 3 );
				await expect( page.locator( '#perfcron-as-failed tbody tr' ) ).toHaveCount( 2 );
			},
			cleanup: () => e2eActionScheduler( 'remove' ),
		},
		{
			name: 'empty',
			open: async ( page, url ) => {
				e2eActionScheduler( 'add' );
				await page.goto( url );
				await expect( page.locator( '#perfcron-as-past-due tbody tr' ) ).toHaveCount( 3 );
				await expect( page.locator( '#perfcron-as-failed tbody tr' ) ).toHaveCount( 2 );
				for ( const list of [ 'past-due', 'failed' ] ) {
					await filterToNothing( page, `#perfcron-as-${ list }-filters`, 'Hook', `#perfcron-as-${ list }-state`, 'No actions match these filters.' );
				}
			},
			cleanup: () => e2eActionScheduler( 'remove' ),
		},
		{
			name: 'error',
			open: async ( page, url ) => {
				await failRoute( page, 'performant-cron/v1/as/' );
				await page.goto( url );
				await expect( page.locator( '#perfcron-as-state' ) ).toContainText( 'Could not load the counts: Something went wrong.' );
				await expect( page.locator( '#perfcron-as-past-due-state' ) ).toContainText( 'Could not load the actions: Something went wrong.' );
				await expect( page.locator( '#perfcron-as-failed-state' ) ).toContainText( 'Could not load the actions: Something went wrong.' );
			},
		},
	],
};

const LOADED: State = {
	name: 'loaded',
	open: async ( page, url ) => {
		await page.goto( url );
		await page.waitForLoadState( 'networkidle' );
	},
};

/** Serious and critical WCAG 2.2 AA violations inside our screen: rule id, impact, targets, help URL. */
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
			.map(
				( v: { id: string; impact: string; helpUrl: string; nodes: { target: string[] }[] } ) =>
					`${ v.id } [${ v.impact }] ${ v.nodes.map( ( n ) => n.target.join( ' ' ) ).join( ', ' ) } ${ v.helpUrl }`
			);
	}, TAGS );
}

/** Every tab in the Cron Manager screens navigation: its `tab` key (overview has none) and URL. */
function tabs( page: Page ): Promise< { key: string; label: string; url: string }[] > {
	return page
		.getByRole( 'navigation', { name: 'Cron Manager screens' } )
		.getByRole( 'link' )
		.evaluateAll( ( links ) =>
			links.map( ( link ) => {
				const url = ( link as HTMLAnchorElement ).href;
				return { key: new URL( url ).searchParams.get( 'tab' ) ?? 'overview', label: link.textContent ?? '', url };
			} )
		);
}

test.describe( 'Accessibility', () => {
	let activated = false;

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( SLUG );
		const plugins = ( await requestUtils.rest( { path: '/wp/v2/plugins' } ) ) as { plugin: string; status: string }[];
		const plugin = plugins.find( ( item ) => item.plugin.split( '/' )[ 0 ] === ACTION_SCHEDULER );
		if ( plugin && plugin.status !== 'active' ) {
			await requestUtils.activatePlugin( ACTION_SCHEDULER );
			activated = true;
		}
	} );

	test.afterAll( async ( { requestUtils } ) => {
		if ( activated ) {
			await requestUtils.deactivatePlugin( ACTION_SCHEDULER );
		}
	} );

	test.beforeEach( () => clearDebugLog() );

	test.afterEach( () => {
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test( 'every tab, in every state, has no serious or critical axe-core violation', async ( { admin, page } ) => {
		test.setTimeout( 300_000 );
		await admin.visitAdminPage( SCREEN );
		const found = await tabs( page );
		expect( found.map( ( tab ) => tab.key ) ).toEqual( expect.arrayContaining( [ 'overview', 'events', 'log', 'settings' ] ) );

		const checked: string[] = [];
		const violations: string[] = [];
		for ( const tab of found ) {
			for ( const state of STATES[ tab.key ] ?? [ LOADED ] ) {
				try {
					await state.open( page, tab.url );
					for ( const violation of await seriousViolations( page ) ) {
						violations.push( `${ tab.label } (${ state.name }): ${ violation }` );
					}
				} finally {
					await page.unrouteAll( { behavior: 'ignoreErrors' } );
					state.cleanup?.();
				}
				checked.push( `${ tab.label }: ${ state.name }` );
			}
		}

		// The report names what was checked, so a missing tab or state shows in the run.
		console.log( `a11y.spec checked:\n  ${ checked.join( '\n  ' ) }` ); // eslint-disable-line no-console
		test.info().annotations.push( { type: 'checked', description: checked.join( '; ' ) } );
		expect( violations ).toEqual( [] );
	} );

	test( 'self-check: an image without alt text in our screen is caught', async ( { admin, page } ) => {
		await admin.visitAdminPage( `${ SCREEN }&tab=settings` );
		await page.locator( '.wrap.perfcron' ).evaluate( ( wrap ) => {
			const image = document.createElement( 'img' );
			image.src = 'data:image/gif;base64,R0lGODlhAQABAAAAACw=';
			wrap.appendChild( image );
		} );
		const violations = await seriousViolations( page );
		expect( violations ).toHaveLength( 1 );
		expect( violations[ 0 ] ).toMatch( /^image-alt \[critical\] .*img.* https:\/\// );
	} );
} );
