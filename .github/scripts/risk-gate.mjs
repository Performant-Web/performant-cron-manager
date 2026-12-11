// The risk-gate decision (RISK.md). risk-gate.yml runs this file as it is on
// the PR's base commit, never the PR's own copy, so a PR cannot change the
// rules it is judged by.
//
//   low    -> pass
//   medium -> pass once `lead-approved` was added by an approver
//   high   -> pass once `mike-approved` was added by an approver (Mike)
//
// Approvers are the accounts in APPROVERS (Mike's; the lead acts through it).
// The Performant Agent bot is not one, so its labels never approve anything.
// `needs-human` forces high, and only an approver can take it off.
// A WordPress release bump (only readme.txt's "Tested up to" line, upwards)
// is low: it merges itself once the full matrix is green (WPORG.md, #124).
// So is a dev-image pin bump (only docker/dev/pins.env's pin lines,
// factory#292).

const DEPENDABOT = 'dependabot[bot]';

// The labels decide() reads, besides `risk:*`. No other label, added or
// removed by anyone, can change the decision, so risk-gate-labels.yml runs the
// gate only for these (#119 item 2). Keep its filter in step with this list:
// risk-gate-workflows.test.mjs checks it.
export const GATE_LABELS = Object.freeze( [ 'needs-human', 'lead-approved', 'mike-approved' ] );

export function isGateLabel( name ) {
	return typeof name === 'string' && ( name.startsWith( 'risk:' ) || GATE_LABELS.includes( name ) );
}
const DEPENDENCY_FILE = /(^|\/)(package(-lock)?\.json|composer\.(json|lock))$|^\.github\/workflows\//;

// Who added `name` last, or null if it was never added.
function lastAdder( events, name ) {
	const adds = events.filter( ( e ) => e.event === 'labeled' && e.label?.name === name );
	return adds.length ? adds[ adds.length - 1 ].actor?.login ?? null : null;
}

// True if `name` was last removed by someone who isn't an approver.
function removedByOther( events, name, approvers ) {
	const changes = events.filter( ( e ) => ( e.event === 'labeled' || e.event === 'unlabeled' ) && e.label?.name === name );
	const last = changes[ changes.length - 1 ];
	return last?.event === 'unlabeled' && ! approvers.includes( last.actor?.login );
}

// True when a docker/dev/pins.env patch only moves existing pins: every
// changed line is `<setup>=<tag>@sha256:<digest>`, and the same setups are
// removed and added. The factory's pin-bump job opens these (factory#292).
const PIN = /^[+-]([a-z][a-z0-9-]*)=[A-Za-z0-9._-]+@sha256:[0-9a-f]{64}$/;
export function isPinBump( patch ) {
	if ( typeof patch !== 'string' ) {
		return false;
	}
	const changed = patch.split( '\n' ).filter( ( l ) => /^[+-]/.test( l ) && ! /^(\+\+\+|---)/.test( l ) );
	if ( ! changed.length || ! changed.every( ( l ) => PIN.test( l ) ) ) {
		return false;
	}
	const names = ( sign ) => changed.filter( ( l ) => l[ 0 ] === sign ).map( ( l ) => PIN.exec( l )[ 1 ] ).sort().join( ',' );
	return names( '-' ) === names( '+' );
}

// True when a readme.txt patch changes only its "Tested up to" line, to a
// newer version.
export function isTestedUpToBump( patch ) {
	if ( typeof patch !== 'string' ) {
		return false;
	}
	const changed = patch.split( '\n' ).filter( ( l ) => /^[+-]/.test( l ) && ! /^(\+\+\+|---)/.test( l ) );
	const from = changed.length === 2 && /^-Tested up to:\s*(\d+)\.(\d+)(\.\d+)?\s*$/.exec( changed[ 0 ] );
	const to = changed.length === 2 && /^\+Tested up to:\s*(\d+)\.(\d+)(\.\d+)?\s*$/.exec( changed[ 1 ] );
	if ( ! from || ! to ) {
		return false;
	}
	const [ a, b ] = [ [ +from[ 1 ], +from[ 2 ] ], [ +to[ 1 ], +to[ 2 ] ] ];
	return b[ 0 ] > a[ 0 ] || ( b[ 0 ] === a[ 0 ] && b[ 1 ] > a[ 1 ] );
}

export function decide( { labels, files, patches = {}, events, author, approvers } ) {
	const has = ( name ) => labels.includes( name );
	const needsHuman = has( 'needs-human' ) || removedByOther( events, 'needs-human', approvers );

	let tier;
	if ( has( 'risk:high' ) || needsHuman ) {
		tier = 'high';
	} else if ( has( 'risk:medium' ) ) {
		tier = 'medium';
	} else if ( has( 'risk:low' ) ) {
		tier = 'low';
	} else {
		tier = 'medium';
	}

	// The labeler reads .github/labeler.yml from the PR itself, so a PR that
	// changes anything under .github/ is high whatever its labels say.
	if ( files.some( ( f ) => f.startsWith( '.github/' ) ) ) {
		tier = 'high';
	}

	// Dependabot updates that only touch dependency files or workflow action
	// versions are routine: the lead reviews them (RISK.md).
	if ( author === DEPENDABOT && ! needsHuman && files.length && files.every( ( f ) => DEPENDENCY_FILE.test( f ) ) ) {
		tier = 'medium';
	}

	if ( ! needsHuman && files.length === 1 && files[ 0 ] === 'readme.txt' && isTestedUpToBump( patches[ 'readme.txt' ] ) ) {
		tier = 'low';
	}

	// A dev-image pin bump: CI runs the new image, so green is the review.
	if ( ! needsHuman && files.length === 1 && files[ 0 ] === 'docker/dev/pins.env' && isPinBump( patches[ 'docker/dev/pins.env' ] ) ) {
		tier = 'low';
	}

	const approval = { medium: 'lead-approved', high: 'mike-approved' }[ tier ];
	if ( ! approval ) {
		return { tier, ok: true, message: 'Low risk: no approval needed.' };
	}
	const waiting = tier === 'medium' ? "Medium risk: waiting for the lead's review (label lead-approved)." : 'High risk: waiting for Mike (label mike-approved).';
	if ( ! has( approval ) ) {
		return { tier, ok: false, message: waiting };
	}
	const actor = lastAdder( events, approval );
	if ( ! approvers.includes( actor ) ) {
		return { tier, ok: false, message: `${ approval } was added by '${ actor }', not ${ approvers.join( ' or ' ) }.` };
	}
	return { tier, ok: true, message: tier === 'medium' ? 'Approved by the lead.' : 'Approved by Mike.' };
}

async function api( path ) {
	const out = [];
	for ( let page = 1; ; page++ ) {
		const res = await fetch( `https://api.github.com/repos/${ process.env.REPO }/${ path }${ path.includes( '?' ) ? '&' : '?' }per_page=100&page=${ page }`, {
			headers: { Authorization: `Bearer ${ process.env.GH_TOKEN }`, Accept: 'application/vnd.github+json' },
		} );
		if ( ! res.ok ) {
			throw new Error( `GET ${ path }: ${ res.status } ${ await res.text() }` );
		}
		const items = await res.json();
		out.push( ...items );
		if ( items.length < 100 ) {
			return out;
		}
	}
}

async function main() {
	const { PR, AUTHOR, APPROVERS, GITHUB_STEP_SUMMARY } = process.env;
	const [ labels, changed, events ] = await Promise.all( [
		api( `issues/${ PR }/labels` ).then( ( l ) => l.map( ( x ) => x.name ) ),
		api( `pulls/${ PR }/files` ),
		api( `issues/${ PR }/events` ),
	] );
	const files = changed.map( ( x ) => x.filename );
	const patches = Object.fromEntries( changed.filter( ( x ) => typeof x.patch === 'string' ).map( ( x ) => [ x.filename, x.patch ] ) );
	const r = decide( { labels, files, patches, events, author: AUTHOR, approvers: APPROVERS.split( ',' ).map( ( s ) => s.trim() ).filter( Boolean ) } );
	console.log( `Risk tier: ${ r.tier }` );
	if ( GITHUB_STEP_SUMMARY ) {
		const { appendFileSync } = await import( 'node:fs' );
		appendFileSync( GITHUB_STEP_SUMMARY, `### Risk tier: ${ r.tier }\n\n${ r.message }\n` );
	}
	if ( r.ok ) {
		console.log( r.message );
	} else {
		console.log( `::error::${ r.message }` );
		process.exitCode = 1;
	}
}

if ( import.meta.url === `file://${ process.argv[ 1 ] }` ) {
	await main();
}
