// queue.yml: the queue is the trigger (factory DECISIONS row 108). It must
// hold no secret, read nothing from the event into the dispatch, leave fork
// PRs out, and dispatch developer.yml and nothing else.
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { readFileSync } from 'node:fs';

const yml = readFileSync( new URL( '../workflows/queue.yml', import.meta.url ), 'utf8' );

test( 'queue.yml: merged PR, ready label and a change request dispatch developer.yml; no secrets, no event data', () => {
	assert.match( yml, /\non:\n  pull_request:\n    types: \[closed, labeled\]/ );
	assert.match( yml, /  issues:\n    types: \[labeled\]/ );
	assert.match( yml, /cancel-in-progress: false/, 'ready bursts are not cancelled' );
	assert.match( yml, /^permissions: \{\}$/m );
	assert.doesNotMatch( yml, /secrets\./, 'no secret' );
	assert.doesNotMatch( yml, /pull_request_target|workflow_run/, 'no dangerous trigger' );
	assert.match( yml, /github\.event\.pull_request\.head\.repo\.full_name == github\.repository/, 'fork PRs left out' );
	assert.match( yml, /github\.event\.label\.name == 'ready'/ );
	assert.match( yml, /github\.event\.label\.name == 'changes-requested'/, 'the label is the event: the reviewer posts COMMENT reviews' );
	assert.match( yml, /run: gh workflow run developer\.yml -R "\$GITHUB_REPOSITORY"\n/, 'dispatches with no inputs' );
	assert.equal( ( yml.match( /gh workflow run/g ) ?? [] ).length, 1 );
	assert.doesNotMatch( yml, /-f /, 'no event data passed through' );
} );
