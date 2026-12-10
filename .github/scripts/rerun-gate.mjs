// Re-runs the PR's risk-gate when a label the gate reads changes (cm#48, cm#49).
// risk-gate-labels.yml runs this from the PR's base commit, never the PR's own copy.
//
// Before: risk-gate-labels.yml ran the gate itself, as a second check named
// risk-gate. When lead-approved was added, that new check passed, but the
// failing risk-gate from the last push stayed on the PR beside it. The PR
// looked red, and stayed blocked until someone re-ran the push's run by hand.
// Now a label change re-runs that run instead: the PR has one risk-gate
// check, and it reads the labels as they are now (risk-gate.mjs fetches them
// from the API).
//
// Usage: GH_TOKEN=... REPO=owner/name SHA=<head sha> node .github/scripts/rerun-gate.mjs

/** The newest risk-gate.yml run for the head commit, from the API's runs list (newest first). */
export function pickRun( runs, sha ) {
	return runs.filter( ( r ) => r.head_sha === sha && r.event === 'pull_request' ).sort( ( a, b ) => b.run_number - a.run_number || b.run_attempt - a.run_attempt )[ 0 ];
}

/**
 * Waits for the run to finish (a run in progress can't be re-run, and it may
 * have read the labels before this change), then re-runs it.
 */
export async function rerunGate( { sha, api, wait = ( ms ) => new Promise( ( r ) => setTimeout( r, ms ) ), tries = 30 } ) {
	for ( let i = 0; i < tries; i++ ) {
		const { workflow_runs: runs } = await api( `actions/workflows/risk-gate.yml/runs?head_sha=${ sha }&per_page=20` );
		const run = pickRun( runs, sha );
		if ( ! run ) {
			throw new Error( `no risk-gate run for ${ sha.slice( 0, 7 ) }: push a commit or close and reopen the PR to start one` );
		}
		if ( run.status === 'completed' ) {
			await api( `actions/runs/${ run.id }/rerun`, { method: 'POST' } );
			return run;
		}
		await wait( 10_000 );
	}
	throw new Error( 'risk-gate was still running after 5 minutes; re-run it once it finishes' );
}

async function main() {
	const { GH_TOKEN, REPO, SHA } = process.env;
	const api = ( path, init = {} ) =>
		fetch( `https://api.github.com/repos/${ REPO }/${ path }`, {
			...init,
			headers: { authorization: `Bearer ${ GH_TOKEN }`, accept: 'application/vnd.github+json', 'x-github-api-version': '2022-11-28' },
		} ).then( async ( r ) => {
			if ( ! r.ok ) {
				throw new Error( `${ init.method ?? 'GET' } ${ path }: ${ r.status } ${ await r.text() }` );
			}
			return r.status === 201 || r.status === 204 ? {} : r.json();
		} );
	const run = await rerunGate( { sha: SHA, api } );
	console.log( `Re-ran risk-gate (run ${ run.id }, ${ run.html_url }).` );
}

if ( import.meta.url === `file://${ process.argv[ 1 ] }` ) {
	main().catch( ( e ) => {
		console.error( `::error::${ e.message }` );
		process.exit( 1 );
	} );
}
