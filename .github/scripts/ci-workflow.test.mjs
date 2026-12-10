// Contract tests for ci.yml's per-PR matrix (factory#212, Mike's terms): a
// draft tests only the most-common leg; marking the PR ready and every push
// to a ready PR run every leg; no required leg is skipped by `if`.
// Run: node --test .github/scripts
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const yml = readFileSync( new URL( '../workflows/ci.yml', import.meta.url ), 'utf8' );
const job = ( id ) => {
	const rest = yml.slice( yml.search( new RegExp( `^ {2}${ id }:$`, 'm' ) ) + 1 );
	const end = rest.search( /^ {2}[A-Za-z0-9_-]+:$/m );
	return end >= 0 ? rest.slice( 0, end ) : rest;
};

test( 'pull requests run on ready_for_review too, so marking a draft ready runs the full matrix', () => {
	assert.match( yml, /^ {2}pull_request:\n {4}types: \[opened, synchronize, reopened, ready_for_review\]$/m );
} );

test( 'the stack opts in to drafts-most-common-only', () => {
	assert.match( job( 'stack' ), /^ {6}drafts-most-common-only: true$/m );
} );

test( 'every factory pin is the same commit, at or after factory#243 (drafts-most-common-only)', () => {
	const pins = [ ...yml.matchAll( /Performant-Web\/factory\/[^@\s]+@([0-9a-f]{40})/g ) ].map( ( m ) => m[ 1 ] );
	assert.ok( pins.length >= 5 );
	assert.equal( new Set( pins ).size, 1, `one factory commit: ${ [ ...new Set( pins ) ] }` );
	assert.notEqual( pins[ 0 ], '5752252b910af20c20b09b3d267152e7b47beb4b', 'factory#142 predates the input' );
} );

test( 'a docs-only PR passes plugin-check: after the plan, every step but the note is guarded', () => {
	// plugin-check is required, so it must finish green on a docs-only PR. Any
	// step that works on the checkout or dist/ fails there without the guard.
	const steps = job( 'plugin-check' ).split( /^ {6}- /m ).slice( 1 );
	const named = ( s ) => /^name: (.+)$/m.exec( s )?.[ 1 ] ?? /uses: ([^@\s]+)/.exec( s )?.[ 1 ];
	for ( const step of steps ) {
		const name = named( step );
		if ( /^id: plan$/m.test( step ) || name === 'Nothing to check' ) {
			continue;
		}
		assert.match( step, /^ {8}if: steps\.plan\.outputs\.docs-only != 'true'$/m, `${ name } runs on docs-only PRs` );
	}
} );
