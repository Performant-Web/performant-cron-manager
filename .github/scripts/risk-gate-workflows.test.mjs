// Contract tests for the two risk-gate workflows (#119 item 2; factory#160; cm#48, cm#49).
// Run: node --test .github/scripts
//
// risk-gate.yml runs the gate on every pull_request event except label
// events, and posts the one risk-gate check. risk-gate-labels.yml takes the
// label events and, for the labels the decision reads (risk-gate.mjs
// GATE_LABELS), re-runs risk-gate.yml's run for the head commit, so the check
// is replaced in place (risk-gate-rerun.mjs, from factory; its own tests are
// in risk-gate-rerun.test.mjs). `ready`, `agent-working` and the board's
// labels cost no runner minutes.
//
// The traps: a second check named risk-gate leaves the push's failing one on
// the PR beside it (cm#48, cm#49 stayed red after lead-approved); and GitHub
// reports a job skipped by its `if` as success under the job's name. So the
// label job is never called risk-gate.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

import { GATE_LABELS, isGateLabel } from './risk-gate.mjs';

const read = ( name ) => readFileSync( new URL( `../workflows/${ name }`, import.meta.url ), 'utf8' );
const main = read( 'risk-gate.yml' );
const labels = read( 'risk-gate-labels.yml' );

const types = ( yml ) => /^ {4}types: \[([^\]]*)\]$/m.exec( yml )?.[ 1 ].split( ',' ).map( ( s ) => s.trim() );
const jobIds = ( yml ) => [ ...yml.slice( yml.search( /^jobs:$/m ) ).matchAll( /^ {2}([A-Za-z0-9_-]+):$/gm ) ].map( ( m ) => m[ 1 ] );
const expr = ( yml, key ) => {
	const m = new RegExp( `^ {4}${ key }: \\$\\{\\{ (.*) \\}\\}$`, 'm' ).exec( yml );
	assert.ok( m, `${ key } is one expression` );
	return m[ 1 ];
};
const cond = expr( labels, 'if' );

// Evaluates the condition as GitHub does for these two functions: string
// comparison ignores case. Only these tokens may appear.
function runsGate( label ) {
	assert.match( cond, /^(?:startsWith\(github\.event\.label\.name, '[^']*'\)|contains\(fromJSON\('\[[^\]]*\]'\), github\.event\.label\.name\)|\|\||\(|\)|\s)+$/, 'the condition uses only startsWith, contains and fromJSON on the label name' );
	const startsWith = ( a, b ) => a.toLowerCase().startsWith( b.toLowerCase() );
	const contains = ( list, item ) => list.some( ( x ) => x.toLowerCase() === item.toLowerCase() );
	return new Function( 'L', 'startsWith', 'contains', 'fromJSON', `return ${ cond.replaceAll( 'github.event.label.name', 'L' ) };` )( label, startsWith, contains, JSON.parse );
}

test( 'risk-gate.yml runs on every pull_request event but label events, and is the only risk-gate', () => {
	assert.deepEqual( types( main ), [ 'opened', 'synchronize', 'reopened', 'ready_for_review' ] );
	assert.deepEqual( jobIds( main ), [ 'risk-gate' ] );
	assert.match( main, /^ {4}concurrency:\n {6}group: risk-gate-\$\{\{ github\.event\.pull_request\.number \}\}\n {6}cancel-in-progress: true$/m );
} );

test( 'risk-gate-labels.yml runs only on label events', () => {
	assert.deepEqual( types( labels ), [ 'labeled', 'unlabeled' ] );
} );

test( 'the label job is never called risk-gate: it re-runs the gate instead of posting a second one', () => {
	assert.deepEqual( jobIds( labels ), [ 'rerun' ] );
	assert.match( labels, /^ {4}name: re-run risk-gate$/m, 'a fixed name, never risk-gate' );
	assert.doesNotMatch( labels, /'risk-gate'/, 'no expression can name it risk-gate' );
	assert.match( labels, /node "\$dir\/\.github\/scripts\/risk-gate-rerun\.mjs"/ );
	assert.match( labels, /ref: \$\{\{ github\.event\.pull_request\.base\.sha \}\}/, 'the script runs from the base commit' );
	assert.match( labels, /^ {6}actions: write\b/m, 'it can re-run a run' );
	assert.doesNotMatch( labels, /(contents|pull-requests|issues): write/, 'and write nothing else' );
} );

test( 'the filter re-runs the gate for every label the decision reads, and no other', () => {
	for ( const label of [ 'risk:low', 'risk:medium', 'risk:high', ...GATE_LABELS ] ) {
		assert.equal( isGateLabel( label ), true, label );
		assert.equal( runsGate( label ), true, label );
	}
	// GitHub compares without case, so the workflow may run the gate for more
	// spellings than isGateLabel accepts. Running it more is always safe.
	assert.equal( runsGate( 'Mike-Approved' ), true );
	for ( const label of [ 'ready', 'agent-working', 'agent-waiting-ci', 'documentation', 'dependencies', 'github_actions', 'legal-impact', 'supervised', 'approved', 'risk', 'triage' ] ) {
		assert.equal( runsGate( label ), false, label );
	}
} );

test( 'the latest label change wins; an ignored label joins no group', () => {
	assert.doesNotMatch( labels, /^concurrency:/m, 'no workflow-level group: the job holds it' );
	const group = /^ {4}concurrency:\n {6}group: \$\{\{ (.*) \}\}\n {6}cancel-in-progress: true$/m.exec( labels )?.[ 1 ];
	assert.equal( group, `(${ cond }) && format('risk-gate-rerun-{0}', github.event.pull_request.number) || format('label-ignored-{0}', github.run_id)` );
} );
