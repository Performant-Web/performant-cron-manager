import { randomBytes } from 'node:crypto';
import { request, type APIRequestContext, type APIResponse } from '@playwright/test';
import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, ourLogLines, readDebugLog, wpCli } from '../utils/debug-log';

// Org pain suite (factory QUALITY §3 security.spec). SPEC §13, §9 REST: every performant-cron/v1
// route needs manage_options and a REST nonce; Run now's loopback (admin-ajax) needs its signed
// one-time token. Anonymous users, subscribers and requests without a valid nonce are refused,
// the answer holds nothing but the error, and nothing on the site changes.
const NAMESPACE = 'performant-cron/v1';
const STATE = 'wp-content/plugins/performant-cron-manager/tests/e2e/fixtures/state.php';
const SUBSCRIBER = 'perfcron_e2e_subscriber';
const AJAX = 'perfcron_run_now';
const EXPECTED_ROUTES = [
	'/events', '/events/run', '/events/delete', '/events/pause', '/events/edit', '/diagnose',
	'/as/summary', '/as/actions', '/log', '/settings', '/settings/schema',
];

type State = { hash: string; log_rows: number };
type Route = { path: string; methods: string[] };
type Caller = { name: string; context: () => APIRequestContext; nonce: () => string | undefined; statuses: number[]; code?: string };

const fixture = ( action: string ): string => wpCli( `eval-file ${ STATE } ${ action }` ).trim();
const state = (): State => JSON.parse( fixture( 'hash' ) );

let base = '';
const url = ( path: string ) => `${ base }/${ path }`;
const restUrl = ( route: string ) => url( `?rest_route=${ encodeURIComponent( `/${ NAMESPACE }${ route }` ) }` );

async function newContext( storageState?: string ): Promise< APIRequestContext > {
	return request.newContext( { storageState: storageState ?? { cookies: [], origins: [] } } );
}

/** The REST nonce for whoever the context's cookies belong to (as wp-api-fetch gets it). */
async function restNonce( context: APIRequestContext ): Promise< string > {
	const response = await context.get( url( 'wp-admin/admin-ajax.php?action=rest-nonce' ) );
	expect( response.status() ).toBe( 200 );
	const nonce = ( await response.text() ).trim();
	expect( nonce ).toMatch( /^[0-9a-f]{10}$/ );
	return nonce;
}

async function logIn( username: string, password: string ): Promise< APIRequestContext > {
	const context = await newContext();
	// The first visit sets wordpress_test_cookie, which the login form requires.
	await context.get( url( 'wp-login.php' ) );
	await context.post( url( 'wp-login.php' ), { form: { log: username, pwd: password, testcookie: '1' }, maxRedirects: 0 } );
	return context;
}

async function call( context: APIRequestContext, route: string, method: string, body: object, nonce?: string ): Promise< APIResponse > {
	return context.fetch( restUrl( route ), {
		method,
		headers: nonce ? { 'X-WP-Nonce': nonce } : {},
		data: 'GET' === method ? undefined : body,
		maxRedirects: 0,
	} );
}

async function loopback( token?: string ): Promise< { status: string } > {
	const context = await newContext();
	const form: Record< string, string > = { action: AJAX };
	if ( undefined !== token ) {
		form.token = token;
	}
	const response = await context.post( url( 'wp-admin/admin-ajax.php' ), { form } );
	expect( response.status() ).toBe( 200 );
	const answer = await response.json();
	await context.dispose();
	return answer;
}

test.describe( 'Security', () => {
	let admin: APIRequestContext;
	let anonymous: APIRequestContext;
	let subscriber: APIRequestContext;
	let adminNonce = '';
	let subscriberNonce = '';
	let subscriberId = '';

	test.beforeAll( async ( { requestUtils }, testInfo ) => {
		await requestUtils.activatePlugin( 'performant-cron-manager' );
		base = String( testInfo.project.use.baseURL ).replace( /\/$/, '' );
		clearDebugLog();

		admin = await newContext( process.env.STORAGE_STATE_PATH );
		adminNonce = await restNonce( admin );
		anonymous = await newContext();

		// Our own subscriber, so the spec runs the same on wp-env, bin/check and CI's wp-stack.
		wpCli( `user delete ${ SUBSCRIBER } --yes` );
		const password = randomBytes( 18 ).toString( 'hex' );
		subscriberId = wpCli( `user create ${ SUBSCRIBER } ${ SUBSCRIBER }@example.org --role=subscriber --user_pass=${ password } --porcelain` ).trim();
		expect( subscriberId ).toMatch( /^\d+$/ );
		subscriber = await logIn( SUBSCRIBER, password );
		subscriberNonce = await restNonce( subscriber );
	} );

	test.afterAll( async () => {
		fixture( 'cleanup' );
		await Promise.all( [ admin, anonymous, subscriber ].map( ( context ) => context?.dispose() ) );
		if ( subscriberId ) {
			wpCli( `user delete ${ subscriberId } --yes` );
		}
		expect( ourLogLines( readDebugLog() ) ).toEqual( [] );
	} );

	test( 'every route refuses anonymous users, subscribers and missing or wrong nonces, and changes nothing', async () => {
		// The spec's own control: the administrator with a nonce gets through.
		const control = await call( admin, '/events', 'GET', {}, adminNonce );
		expect( control.status() ).toBe( 200 );
		const { events } = ( await control.json() ) as { events: { key: string; hook: string }[] };
		const event = events.find( ( row ) => row.hook.startsWith( 'perfcron_' ) ) ?? events[ 0 ];
		expect( event?.key ).toBeTruthy();

		// Routes from the namespace index, so routes added later are covered too.
		const index = await anonymous.get( restUrl( '' ) );
		expect( index.status() ).toBe( 200 );
		const routes: Route[] = Object.entries( ( await index.json() ).routes as Record< string, { methods: string[] } > )
			.map( ( [ path, route ] ) => ( { path: path.slice( NAMESPACE.length + 1 ), methods: route.methods.filter( ( m ) => 'HEAD' !== m ) } ) )
			.filter( ( route ) => '' !== route.path );
		const paths = routes.map( ( route ) => route.path );
		console.log( `Routes found under ${ NAMESPACE }: ${ routes.map( ( r ) => `${ r.methods.join( ',' ) } ${ r.path }` ).join( '; ' ) }` );
		await test.info().attach( 'routes', { body: JSON.stringify( routes, null, 2 ), contentType: 'application/json' } );
		expect( paths ).toEqual( expect.arrayContaining( EXPECTED_ROUTES ) );

		// A body that would do something if it got through: an event that exists, and settings.
		const body = {
			key: event.key, hook: event.hook, args: [], confirmed: true, paused: true,
			schedule: 'hourly', timestamp: Math.floor( Date.now() / 1000 ) + 7200,
			stopped_after_hours: 1, keep_data_on_uninstall: true, status: 'failed',
		};
		const callers: Caller[] = [
			{ name: 'anonymous', context: () => anonymous, nonce: () => undefined, statuses: [ 401 ], code: 'perfcron_unauthorized' },
			{ name: 'subscriber with a nonce', context: () => subscriber, nonce: () => subscriberNonce, statuses: [ 403 ], code: 'perfcron_forbidden' },
			// Core drops a cookie user without a nonce before our check; either answer is a refusal.
			{ name: 'administrator without a nonce', context: () => admin, nonce: () => undefined, statuses: [ 401, 403 ] },
			{ name: 'administrator with a wrong nonce', context: () => admin, nonce: () => '0123456789', statuses: [ 403 ] },
		];

		fixture( 'hold' );
		const before = state();
		for ( const route of routes ) {
			for ( const method of route.methods ) {
				for ( const caller of callers ) {
					const what = `${ caller.name }: ${ method } ${ route.path }`;
					const response = await call( caller.context(), route.path, method, body, caller.nonce() );
					expect( caller.statuses, what ).toContain( response.status() );
					const answer = await response.json();
					expect( Object.keys( answer ).sort(), what ).toEqual( [ 'code', 'data', 'message' ] );
					expect( answer.data, what ).toEqual( { status: response.status() } );
					if ( caller.code ) {
						expect( answer.code, what ).toBe( caller.code );
					}
				}
			}
		}
		expect( state() ).toEqual( before );
	} );

	test( 'the Run now loopback runs nothing without a valid, unused token', async () => {
		// The only admin-ajax actions of ours are the loopback's two.
		expect( JSON.parse( fixture( 'ajax-actions' ) ).sort() ).toEqual( [ `wp_ajax_${ AJAX }`, `wp_ajax_nopriv_${ AJAX }` ].sort() );

		fixture( 'hold' );
		// A real Run now token, used once as the loopback would: it is accepted and used up.
		const token = fixture( 'token' );
		expect( token ).toMatch( /^[0-9a-f]{16}\.[0-9a-f]{64}$/ );
		const first = state();
		// The probe has no handler, so the loopback answers no_handler (#232), which only a valid,
		// unused token reaches. It fires nothing and logs nothing: the Run now request that called it
		// writes that row (SPEC §8 F3, #270, #303), so the site is as it was.
		expect( ( await loopback( token ) ).status ).toBe( 'no_handler' );
		const used = state();
		expect( used ).toEqual( first );

		const [ id ] = token.split( '.' );
		const refused = {
			'no token': undefined,
			'an empty token': '',
			'a made-up token': 'perfcron.e2e',
			'a forged signature': `${ id }.${ '0'.repeat( 64 ) }`,
			'a new id with a reused signature': `${ randomBytes( 8 ).toString( 'hex' ) }.${ token.split( '.' )[ 1 ] }`,
			'the used token, replayed': token,
		};
		for ( const [ what, attempt ] of Object.entries( refused ) ) {
			expect( ( await loopback( attempt ) ).status, what ).toBe( 'invalid' );
		}
		// An accepted token would have answered no_handler above; a refused one changes nothing either.
		expect( state() ).toEqual( used );
	} );
} );
