// Contract tests for the two risk-gate workflows (#119 item 2). Run: node --test .github/scripts
//
// risk-gate.yml runs the gate on every pull_request event except label
// events. risk-gate-labels.yml takes the label events and runs the gate only
// for the labels the decision reads (risk-gate.mjs GATE_LABELS), so `ready`,
// `agent-working` and the board's labels cost no runner minutes.
//
// The trap: GitHub reports a job skipped by its `if` as success under the
// job's name, and a success named `risk-gate` satisfies the required check.
// A skipped run on an unrelated label must never post a `risk-gate` result,
// or it would replace a failing one and let auto-merge merge an unapproved PR.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

import { GATE_LABELS, isGateLabel } from './risk-gate.mjs';

const read = ( name ) => readFileSync( new URL( `../workflows/${ name }`, import.meta.url ), 'utf8' );
const main = read( 'risk-gate.yml' );
const labels = read( 'risk-gate-labels.yml' );

const types = ( yml ) => /^ {4}types: \[([^\]]*)\]$/m.exec( yml )?.[ 1 ].split( ',' ).map( ( s ) => s.trim() );
const jobIds = ( yml ) => [ ...yml.slice( yml.search( /^jobs:$/m ) ).matchAll( /^ {2}([A-Za-z0-9_-]+):$/gm ) ].map( ( m ) => m[ 1 ] );
const steps = ( yml ) => {
	const at = yml.search( /^ {4}steps:$/m );
	assert.ok( at >= 0, 'the job has steps' );
	return yml.slice( at );
};
const expr = ( yml, key ) => {
	const m = new RegExp( `^ {4}${ key }: \\$\\{\\{ (.*) \\}\\}$`, 'm' ).exec( yml );
	assert.ok( m, `${ key } is one expression` );
	return m[ 1 ];
};

// The name is `<cond> && 'risk-gate' || 'label (ignored)'`. GitHub evaluates it
// only for a job that runs: a skipped job's check shows the expression's text,
// which is never risk-gate either (agent-gate-selftest.mjs checks that live).
const name = expr( labels, 'name' );
const nameParts = /^\((.*)\) && 'risk-gate' \|\| 'label \(ignored\)'$/.exec( name );
const cond = nameParts?.[ 1 ];

// Evaluates the condition as GitHub does for these two functions: string
// comparison ignores case. Only these tokens may appear.
function runsGate( label ) {
	assert.match( cond, /^(?:startsWith\(github\.event\.label\.name, '[^']*'\)|contains\(fromJSON\('\[[^\]]*\]'\), github\.event\.label\.name\)|\|\||\(|\)|\s)+$/, 'the condition uses only startsWith, contains and fromJSON on the label name' );
	const startsWith = ( a, b ) => a.toLowerCase().startsWith( b.toLowerCase() );
	const contains = ( list, item ) => list.some( ( x ) => x.toLowerCase() === item.toLowerCase() );
	return new Function( 'L', 'startsWith', 'contains', 'fromJSON', `return ${ cond.replaceAll( 'github.event.label.name', 'L' ) };` )( label, startsWith, contains, JSON.parse );
}

test( 'risk-gate.yml runs on every pull_request event but label events', () => {
	assert.deepEqual( types( main ), [ 'opened', 'synchronize', 'reopened', 'ready_for_review' ] );
	assert.deepEqual( jobIds( main ), [ 'risk-gate' ] );
} );

test( 'risk-gate-labels.yml runs only on label events', () => {
	assert.deepEqual( types( labels ), [ 'labeled', 'unlabeled' ] );
} );

test( 'the label job is never called risk-gate unless it runs the gate', () => {
	assert.deepEqual( jobIds( labels ), [ 'label' ], 'one job, and its id is not risk-gate' );
	assert.ok( cond, `name is "(<condition>) && 'risk-gate' || 'label (ignored)'", got: ${ name }` );
	assert.equal( expr( labels, 'if' ), cond, 'the job runs exactly when its name is risk-gate' );
} );

test( 'the filter runs the gate for every label the decision reads, and no other', () => {
	for ( const label of [ 'risk:low', 'risk:medium', 'risk:high', ...GATE_LABELS ] ) {
		assert.equal( isGateLabel( label ), true, label );
		assert.equal( runsGate( label ), true, label );
	}
	// GitHub compares without case, so the workflow may run the gate for more
	// spellings than isGateLabel accepts. Running it more is always safe.
	assert.equal( runsGate( 'Mike-Approved' ), true );
	for ( const label of [ 'ready', 'agent-working', 'agent-waiting-ci', 'documentation', 'dependencies', 'github_actions', 'legal-impact', 'supervised', 'approved', 'risk' ] ) {
		assert.equal( runsGate( label ), false, label );
	}
} );

test( 'both jobs share one cancel-in-progress group per PR; an ignored label joins none', () => {
	assert.doesNotMatch( main, /^concurrency:/m, 'no workflow-level group: the job holds it' );
	assert.doesNotMatch( labels, /^concurrency:/m, 'no workflow-level group: the job holds it' );
	assert.match( main, /^ {4}concurrency:\n {6}group: risk-gate-\$\{\{ github\.event\.pull_request\.number \}\}\n {6}cancel-in-progress: true$/m );
	// A skipped run in the shared group could cancel a gate run in progress,
	// and a cancelled risk-gate blocks the PR until the next event.
	const group = /^ {4}concurrency:\n {6}group: \$\{\{ (.*) \}\}\n {6}cancel-in-progress: true$/m.exec( labels )?.[ 1 ];
	assert.equal( group, `(${ cond }) && format('risk-gate-{0}', github.event.pull_request.number) || format('label-ignored-{0}', github.run_id)` );
} );

test( 'both workflows run the same steps, with the same permissions', () => {
	assert.equal( steps( labels ), steps( main ) );
	const perms = ( yml ) => /^permissions:\n((?: {2}.*\n)+)/m.exec( yml )?.[ 1 ];
	assert.equal( perms( labels ), perms( main ) );
} );
