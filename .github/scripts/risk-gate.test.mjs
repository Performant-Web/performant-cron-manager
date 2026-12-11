// Unit tests for the risk-gate decision (RISK.md). Run: node --test .github/scripts
import assert from 'node:assert/strict';
import { test } from 'node:test';

import { decide, GATE_LABELS, isGateLabel } from './risk-gate.mjs';

const APPROVERS = [ 'Mike-pw' ];
const BOT = 'performant-agent[bot]';

function labeled( name, actor, at = '2026-12-07T10:00:00Z' ) {
	return { event: 'labeled', label: { name }, actor: { login: actor }, created_at: at };
}
function unlabeled( name, actor, at = '2026-12-07T11:00:00Z' ) {
	return { event: 'unlabeled', label: { name }, actor: { login: actor }, created_at: at };
}
function gate( { labels = [], files = [ 'src/a.php' ], events = [], author = BOT } = {} ) {
	return decide( { labels, files, events, author, approvers: APPROVERS } );
}

test( 'low passes with no approval', () => {
	const r = gate( { labels: [ 'risk:low' ], files: [ 'README.md' ] } );
	assert.equal( r.tier, 'low' );
	assert.equal( r.ok, true );
} );

test( 'medium needs lead-approved', () => {
	const r = gate( { labels: [ 'risk:medium' ] } );
	assert.equal( r.tier, 'medium' );
	assert.equal( r.ok, false );
	assert.match( r.message, /lead-approved/ );
} );

test( 'medium passes with lead-approved added by an approver', () => {
	const r = gate( { labels: [ 'risk:medium', 'lead-approved' ], events: [ labeled( 'lead-approved', 'Mike-pw' ) ] } );
	assert.equal( r.ok, true );
} );

test( 'lead-approved added by the agent bot does not count', () => {
	const r = gate( { labels: [ 'risk:medium', 'lead-approved' ], events: [ labeled( 'lead-approved', BOT ) ] } );
	assert.equal( r.ok, false );
	assert.match( r.message, /lead-approved was added by 'performant-agent\[bot\]'/ );
} );

test( 'the last time a label was added decides who added it', () => {
	const events = [ labeled( 'lead-approved', 'Mike-pw', '2026-12-07T09:00:00Z' ), unlabeled( 'lead-approved', BOT, '2026-12-07T09:30:00Z' ), labeled( 'lead-approved', BOT ) ];
	assert.equal( gate( { labels: [ 'lead-approved' ], events } ).ok, false );
} );

test( 'no risk label at all is medium', () => {
	assert.equal( gate().tier, 'medium' );
} );

test( 'high needs mike-approved, added by Mike', () => {
	assert.equal( gate( { labels: [ 'risk:high' ] } ).ok, false );
	assert.equal( gate( { labels: [ 'risk:high', 'mike-approved' ], events: [ labeled( 'mike-approved', 'Mike-pw' ) ] } ).ok, true );
} );

test( 'mike-approved added by the agent bot fails', () => {
	const r = gate( { labels: [ 'risk:high', 'mike-approved' ], events: [ labeled( 'mike-approved', BOT ) ] } );
	assert.equal( r.ok, false );
	assert.match( r.message, /mike-approved was added by 'performant-agent\[bot\]', not Mike-pw/ );
} );

test( 'needs-human forces high', () => {
	const r = gate( { labels: [ 'risk:low', 'needs-human' ], files: [ 'README.md' ] } );
	assert.equal( r.tier, 'high' );
} );

test( 'needs-human removed by someone other than an approver still counts', () => {
	const events = [ labeled( 'needs-human', 'Mike-pw', '2026-12-07T09:00:00Z' ), unlabeled( 'needs-human', BOT ) ];
	assert.equal( gate( { labels: [ 'risk:medium' ], events } ).tier, 'high' );
} );

test( 'needs-human removed by an approver is gone', () => {
	const events = [ labeled( 'needs-human', BOT, '2026-12-07T09:00:00Z' ), unlabeled( 'needs-human', 'Mike-pw' ) ];
	assert.equal( gate( { labels: [ 'risk:medium' ], events } ).tier, 'medium' );
} );

// The labeler reads its rules from the PR's own .github/labeler.yml, so a PR
// could relabel itself. Anything under .github/ is high whatever the labels say.
test( 'a change under .github/ is high even if the labels say low', () => {
	const r = gate( { labels: [ 'risk:low' ], files: [ '.github/labeler.yml', 'README.md' ] } );
	assert.equal( r.tier, 'high' );
	assert.equal( r.ok, false );
} );

test( 'Dependabot dependency-only updates are medium', () => {
	const r = decide( { labels: [ 'risk:high' ], files: [ 'package.json', 'package-lock.json' ], events: [], author: 'dependabot[bot]', approvers: APPROVERS } );
	assert.equal( r.tier, 'medium' );
} );

test( 'Dependabot action bumps are medium', () => {
	const r = decide( { labels: [ 'risk:high' ], files: [ '.github/workflows/checks.yml' ], events: [], author: 'dependabot[bot]', approvers: APPROVERS } );
	assert.equal( r.tier, 'medium' );
} );

test( 'Dependabot touching anything else stays high', () => {
	const r = decide( { labels: [ 'risk:high' ], files: [ 'package.json', '.github/scripts/risk-gate.mjs' ], events: [], author: 'dependabot[bot]', approvers: APPROVERS } );
	assert.equal( r.tier, 'high' );
} );

// WPORG.md "Keeping up with WordPress releases" (#124): a PR whose only change
// is the "Tested up to" line of readme.txt is low risk and merges itself once
// the full matrix is green. Anything more stays as the labels say.
const BUMP = '@@ -3,7 +3,7 @@ Tags: cron\n Requires at least: 6.8\n-Tested up to: 7.1\n+Tested up to: 7.2\n Requires PHP: 8.0';

test( 'a WordPress release bump (only the "Tested up to" line) is low', () => {
	const r = decide( { labels: [ 'risk:high' ], files: [ 'readme.txt' ], patches: { 'readme.txt': BUMP }, events: [], author: BOT, approvers: APPROVERS } );
	assert.equal( r.tier, 'low' );
	assert.equal( r.ok, true );
} );

test( 'a readme change beyond the "Tested up to" line stays high', () => {
	const more = BUMP.replace( ' Requires PHP: 8.0', '-Requires PHP: 8.0\n+Requires PHP: 7.4' );
	assert.equal( decide( { labels: [ 'risk:high' ], files: [ 'readme.txt' ], patches: { 'readme.txt': more }, events: [], author: BOT, approvers: APPROVERS } ).tier, 'high' );
	const words = BUMP.replace( '+Tested up to: 7.2', '+Tested up to: 7.2\n+Now with AI!' );
	assert.equal( decide( { labels: [ 'risk:high' ], files: [ 'readme.txt' ], patches: { 'readme.txt': words }, events: [], author: BOT, approvers: APPROVERS } ).tier, 'high' );
	const down = BUMP.replace( '-Tested up to: 7.1\n+Tested up to: 7.2', '-Tested up to: 7.2\n+Tested up to: 7.1' );
	assert.equal( decide( { labels: [ 'risk:high' ], files: [ 'readme.txt' ], patches: { 'readme.txt': down }, events: [], author: BOT, approvers: APPROVERS } ).tier, 'high', 'only upwards' );
} );

// factory#292: a PR that only moves dev-image pins is low; CI runs the image.
const D1 = 'a'.repeat( 64 );
const D2 = 'b'.repeat( 64 );
const PINS = `@@ -1,3 +1,3 @@\n-most-common=8.3-7.2-45878bda0fd7@sha256:${ D1 }\n+most-common=8.3-7.2-34a955b322f6@sha256:${ D2 }\n oldest-supported=8.0-6.8-45878bda0fd7@sha256:${ D1 }`;

test( 'a dev-image pin bump (only pins.env pin lines) is low', () => {
	const r = decide( { labels: [ 'risk:medium' ], files: [ 'docker/dev/pins.env' ], patches: { 'docker/dev/pins.env': PINS }, events: [], author: BOT, approvers: APPROVERS } );
	assert.equal( r.tier, 'low' );
	assert.equal( r.ok, true );
} );

test( 'a pins.env change that adds, drops or renames a setup, or is not a pin, stays as labelled', () => {
	const tier = ( patch, files = [ 'docker/dev/pins.env' ], labels = [ 'risk:medium' ] ) => decide( { labels, files, patches: { 'docker/dev/pins.env': patch }, events: [], author: BOT, approvers: APPROVERS } ).tier;
	assert.equal( tier( PINS.replace( '+most-common=', '+newest=' ) ), 'medium', 'renamed' );
	assert.equal( tier( `${ PINS }\n+extra=x@sha256:${ D1 }` ), 'medium', 'added' );
	assert.equal( tier( PINS.replace( /\n\+most-common=[^\n]+/, '' ) ), 'medium', 'dropped' );
	assert.equal( tier( PINS.replace( `@sha256:${ D2 }`, ':latest' ) ), 'medium', 'not a digest' );
	assert.equal( tier( `${ PINS }\n+# note` ), 'medium', 'a comment' );
	assert.equal( tier( undefined ), 'medium', 'no patch' );
	assert.equal( tier( PINS, [ 'docker/dev/pins.env', 'docker/dev/Dockerfile' ] ), 'medium', 'another file' );
	assert.equal( tier( PINS, undefined, [ 'risk:medium', 'needs-human' ] ), 'high' );
} );

test( 'a release bump with any other file, a missing patch, or needs-human stays high', () => {
	assert.equal( decide( { labels: [ 'risk:high' ], files: [ 'readme.txt', 'src/a.php' ], patches: { 'readme.txt': BUMP, 'src/a.php': '@@ -1 +1 @@\n-a\n+b' }, events: [], author: BOT, approvers: APPROVERS } ).tier, 'high' );
	assert.equal( decide( { labels: [ 'risk:high' ], files: [ 'readme.txt' ], patches: {}, events: [], author: BOT, approvers: APPROVERS } ).tier, 'high' );
	assert.equal( decide( { labels: [ 'risk:high', 'needs-human' ], files: [ 'readme.txt' ], patches: { 'readme.txt': BUMP }, events: [], author: BOT, approvers: APPROVERS } ).tier, 'high' );
} );

// #119 item 2: label events run the gate only for the labels it reads
// (risk-gate-labels.yml). That is safe only if no other label can change the
// decision, whoever adds or removes it.
test( 'the gate labels: risk:*, needs-human and the two approvals', () => {
	assert.deepEqual( [ ...GATE_LABELS ].sort(), [ 'lead-approved', 'mike-approved', 'needs-human' ] );
	for ( const name of [ 'risk:low', 'risk:medium', 'risk:high', 'needs-human', 'lead-approved', 'mike-approved' ] ) {
		assert.equal( isGateLabel( name ), true, name );
	}
	for ( const name of [ 'ready', 'agent-working', 'agent-waiting-ci', 'documentation', 'dependencies', 'legal-impact', 'risk', 'risk-high', 'Risk:high', 'needs-human ', '' ] ) {
		assert.equal( isGateLabel( name ), false, JSON.stringify( name ) );
	}
} );

test( 'no other label changes the decision, added or removed by anyone', () => {
	const others = [ 'ready', 'agent-working', 'agent-waiting-ci', 'documentation', 'dependencies', 'legal-impact', 'approved', 'supervised' ];
	const scenarios = [
		{ labels: [ 'risk:low' ], files: [ 'README.md' ] },
		{ labels: [ 'risk:medium' ] },
		{ labels: [ 'risk:medium', 'lead-approved' ], events: [ labeled( 'lead-approved', 'Mike-pw' ) ] },
		{ labels: [ 'risk:medium', 'lead-approved' ], events: [ labeled( 'lead-approved', BOT ) ] },
		{ labels: [ 'risk:high' ] },
		{ labels: [ 'risk:high', 'mike-approved' ], events: [ labeled( 'mike-approved', 'Mike-pw' ) ] },
		{ labels: [ 'risk:high', 'mike-approved', 'needs-human' ], events: [ labeled( 'needs-human', BOT ), labeled( 'mike-approved', BOT ) ] },
		{ labels: [ 'risk:low' ], files: [ '.github/labeler.yml' ] },
		{ labels: [ 'risk:medium' ], events: [ labeled( 'needs-human', 'Mike-pw', '2026-12-07T09:00:00Z' ), unlabeled( 'needs-human', BOT ) ] },
	];
	for ( const base of scenarios ) {
		const before = gate( base );
		for ( const actor of [ 'Mike-pw', BOT, 'someone' ] ) {
			const noise = others.flatMap( ( name ) => [ labeled( name, actor, '2026-12-07T12:00:00Z' ), unlabeled( name, actor, '2026-12-07T12:30:00Z' ), labeled( name, actor, '2026-12-07T13:00:00Z' ) ] );
			const after = gate( { ...base, labels: [ ...base.labels, ...others ], events: [ ...( base.events ?? [] ), ...noise ] } );
			assert.deepEqual( after, before, `${ JSON.stringify( base.labels ) } + other labels by ${ actor }` );
		}
	}
} );
