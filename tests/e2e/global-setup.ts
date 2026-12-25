import { request, type FullConfig } from '@playwright/test';
import { RequestUtils } from '@wordpress/e2e-test-utils-playwright';
import { e2eTextdomain, wpCli } from './utils/debug-log';

// Log in once as the administrator (wp-stack's account in CI, see playwright.config.ts;
// admin / password in plain wp-env) and save the session for every test.
export default async function globalSetup( config: FullConfig ) {
	const { storageState, baseURL } = config.projects[ 0 ].use;
	const requestContext = await request.newContext( { baseURL } );
	const requestUtils = new RequestUtils( requestContext, {
		storageStatePath: typeof storageState === 'string' ? storageState : undefined,
	} );
	await requestUtils.setupRest();
	await requestContext.dispose();
	resetToEnglish();
	ensureTheme();
	ensureActionScheduler();
}

type TextdomainState = { locale: string; corePack: boolean; translation: boolean };

/** Run a reset step; a failure stops the run here, with WP-CLI's output, instead of failing unrelated specs later. */
function step< T >( name: string, run: () => T ): T {
	try {
		return run();
	} catch ( error ) {
		const output = ( error as { stdout?: string } ).stdout ?? '';
		throw new Error( `global-setup: ${ name } failed. ${ output.trim() } ${ String( error ) }` );
	}
}

/**
 * The safety net for a killed textdomain.spec run (QUALITY §8.1): its afterAll puts the site back to
 * English, but a run killed while the site is German leaves de_DE and core's German pack behind, and
 * smoke and events then fail on German text. Every step is a no-op on a clean English site.
 */
function resetToEnglish(): void {
	const started = Date.now();
	const state = (): TextdomainState => JSON.parse( step( 'textdomain state', () => e2eTextdomain( 'state' ) ) );
	const before = state();
	step( 'textdomain early-off', () => e2eTextdomain( 'early-off' ) );
	step( 'textdomain locale-off', () => e2eTextdomain( 'locale-off' ) );
	let uninstallOutput = '';
	if ( before.corePack ) {
		uninstallOutput = step( 'language core uninstall de_DE', () => wpCli( 'language core uninstall de_DE 2>&1' ) );
	}
	const after = state();
	if ( after.locale !== 'en_US' || after.translation || after.corePack ) {
		throw new Error( `global-setup: the tests site is not back to English: ${ JSON.stringify( after ) }. ${ uninstallOutput.trim() }` );
	}
	const changed = before.locale !== 'en_US' || before.translation || before.corePack;
	// eslint-disable-next-line no-console
	console.log(
		`global-setup: site language ${ changed ? `reset to English from ${ JSON.stringify( before ) }` : 'already English' } (${ Date.now() - started } ms)`
	);
}

/**
 * PHPUnit reinstalls the shared tests site and can leave it with no installed theme, so every front-end
 * request (the home page, favicon.ico) answers 500. Activate an installed default theme when the active one is missing.
 */
function ensureTheme(): void {
	if ( step( 'theme status', () => wpCli( 'theme list --status=active --field=name' ) ).trim() !== '' ) {
		return;
	}
	const installed = step( 'theme list', () => wpCli( 'theme list --field=name' ) ).split( '\n' ).map( ( name ) => name.trim() );
	const fallback = installed.find( ( name ) => /^twenty/.test( name ) );
	if ( ! fallback ) {
		throw new Error( 'global-setup: the tests site has no active theme and no default theme installed, so the front end answers 500.' );
	}
	step( `theme activate ${ fallback }`, () => wpCli( `theme activate ${ fallback }` ) );
	// eslint-disable-next-line no-console
	console.log( `global-setup: activated ${ fallback }, the site had no active theme` );
}

/**
 * PHPUnit's reinstall leaves no plugin active, and the large fixture's build activates Action Scheduler before it.
 * Specs that need it (the Action Scheduler tab in layout-shift.spec.ts, frontend-zero's migration step) assume it is
 * active; without it the tab renders no counts table. Activate it when it is installed and not active.
 */
function ensureActionScheduler(): void {
	const status = step( 'action-scheduler status', () => wpCli( 'plugin get action-scheduler --field=status 2>/dev/null' ) ).trim();
	if ( status === '' || status === 'active' ) {
		return;
	}
	step( 'action-scheduler activate', () => wpCli( 'plugin activate action-scheduler' ) );
	// eslint-disable-next-line no-console
	console.log( 'global-setup: activated Action Scheduler, it was installed but not active' );
}
