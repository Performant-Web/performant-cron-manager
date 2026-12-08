// Unit tests for the risk-gate decision (RISK.md). Run: node --test .github/scripts
import assert from 'node:assert/strict';
import { test } from 'node:test';

import { decide } from './risk-gate.mjs';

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
