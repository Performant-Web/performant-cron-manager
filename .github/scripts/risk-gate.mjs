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

const DEPENDABOT = 'dependabot[bot]';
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

export function decide( { labels, files, events, author, approvers } ) {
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
	const [ labels, files, events ] = await Promise.all( [
		api( `issues/${ PR }/labels` ).then( ( l ) => l.map( ( x ) => x.name ) ),
		api( `pulls/${ PR }/files` ).then( ( f ) => f.map( ( x ) => x.filename ) ),
		api( `issues/${ PR }/events` ),
	] );
	const r = decide( { labels, files, events, author: AUTHOR, approvers: APPROVERS.split( ',' ).map( ( s ) => s.trim() ).filter( Boolean ) } );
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
