// Tests for the per-PR review (factory#305): the guard that decides whether a
// PR is reviewed at all, the post step that turns a verdict into a comment and
// at most one label, and the contract review.yml and ci.yml must keep so the
// reviewer key never meets a fork PR or the PR's code. Run: node --test .github/scripts
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

import { AGENT_BOT, eligible, RETRY, TEAM } from './review-guard.mjs';
import { parseVerdict, plan, VERDICTS } from './review-post.mjs';

const REPO = 'Performant-Web/performant-cron-manager';
const REVIEWER = 'performant-reviewer[bot]';
const SHA = 'a'.repeat( 40 );

function pr( over = {} ) {
	return {
		number: 7,
		state: 'open',
		draft: false,
		user: { login: 'Mike-pw' },
		author_association: 'OWNER',
		head: { sha: SHA, repo: { full_name: REPO } },
		labels: [ { name: 'risk:medium' } ],
		...over,
	};
}
const done = ( name, conclusion = 'success' ) => ( { name, status: 'completed', conclusion } );
const GREEN = [ done( 'lint' ), done( 'stack / tests (most-common)' ), done( 'plugin-check' ), done( 'dev-check' ), done( 'risk-gate' ), done( 'request-review' ) ];
const check = ( over = {}, checks = GREEN, reviews = [] ) => eligible( { pr: pr( over ), repo: REPO, headSha: SHA, checks, reviews, reviewer: REVIEWER } );

// The fork-PR guard (#305's security comment): a simulated fork payload is
// refused before anything else is looked at.
test( 'a fork PR is never reviewed, whatever else is true', () => {
	const r = check( { head: { sha: SHA, repo: { full_name: 'someone/performant-cron-manager' } }, author_association: 'OWNER' } );
	assert.equal( r.ok, false );
	assert.match( r.reason, /not Performant-Web\/performant-cron-manager: Mike reviews outside PRs/ );
	assert.equal( check( { head: { sha: SHA, repo: null } } ).ok, false, 'a deleted fork' );
} );

test( 'only the team or our agent is reviewed', () => {
	assert.deepEqual( TEAM, [ 'OWNER', 'MEMBER', 'COLLABORATOR' ] );
	for ( const a of TEAM ) {
		assert.equal( check( { author_association: a, user: { login: 'someone' } } ).ok, true, a );
	}
	assert.equal( AGENT_BOT, 'performant-agent[bot]' );
	assert.equal( check( { author_association: 'NONE', user: { login: AGENT_BOT } } ).ok, true, 'our agent' );
	for ( const a of [ 'CONTRIBUTOR', 'FIRST_TIME_CONTRIBUTOR', 'FIRST_TIMER', 'NONE' ] ) {
		const r = check( { author_association: a, user: { login: 'outsider' } } );
		assert.equal( r.ok, false, a );
		assert.match( r.reason, /outsider \(.*\) is not the team or our agent/ );
	}
	assert.equal( check( { author_association: 'NONE', user: { login: 'dependabot[bot]' } } ).ok, false, 'Dependabot is not on the list (the PR says why)' );
} );

test( 'not open, draft, needs-human and low are skipped', () => {
	assert.match( check( { state: 'closed' } ).reason, /not an open PR/ );
	assert.match( check( { draft: true } ).reason, /draft/ );
	assert.match( check( { labels: [ { name: 'risk:medium' }, { name: 'needs-human' } ] } ).reason, /needs-human/ );
	assert.match( check( { labels: [ { name: 'risk:low' } ] } ).reason, /low risk/ );
	assert.equal( check( { labels: [] } ).tier, 'medium', 'no risk label is medium, as the gate says' );
	assert.equal( check( { labels: [ { name: 'risk:high' } ] } ).tier, 'high' );
} );

test( 'CI must be finished and green on the very head CI ran on', () => {
	const moved = eligible( { pr: pr(), repo: REPO, headSha: 'b'.repeat( 40 ), checks: GREEN, reviewer: REVIEWER } );
	assert.match( moved.reason, /head is now/ );
	assert.equal( eligible( { pr: pr(), repo: REPO, headSha: '', checks: GREEN, reviewer: REVIEWER } ).ok, true, 'a manual run takes the head as it is' );
	const running = check( {}, [ ...GREEN, { name: 'security', status: 'in_progress' } ] );
	assert.match( running.reason, /CI still running: security/ );
	assert.match( running.reason, RETRY, 'the guard waits for this one' );
	assert.match( check( {}, [] ).reason, RETRY, 'and for CI that has not started' );
	for ( const c of [ 'failure', 'cancelled', 'timed_out', 'action_required', 'startup_failure' ] ) {
		assert.match( check( {}, [ ...GREEN, done( 'stack / tests (newest)', c ) ] ).reason, /CI failed: stack \/ tests \(newest\)/, c );
	}
	assert.equal( check( {}, [ ...GREEN, done( 're-run risk-gate', 'skipped' ) ] ).ok, true, 'skipped and neutral are not failures' );
	assert.equal( check( {}, [ done( 'risk-gate (decide)' ), done( 'request-review' ), done( 'guard' ) ] ).reason, 'no CI on the head yet', 'the gate and this workflow are not CI' );
} );

test( 'one review per head', () => {
	const mine = [ { user: { login: REVIEWER }, commit_id: SHA } ];
	assert.match( check( {}, GREEN, mine ).reason, /already reviewed/ );
	assert.equal( check( {}, GREEN, [ { user: { login: REVIEWER }, commit_id: 'b'.repeat( 40 ) } ] ).ok, true, 'an older head' );
	assert.equal( check( {}, GREEN, [ { user: { login: 'Mike-pw' }, commit_id: SHA } ] ).ok, true, 'someone else' );
} );

test( 'parseVerdict: the last json block, one of three verdicts, a body', () => {
	assert.deepEqual( VERDICTS, [ 'good', 'not-good', 'needs-human' ] );
	const text = 'Thinking...\n```json\n{"verdict":"not-good","body":"draft"}\n```\nmore\n```json\n{"verdict": "good", "body": "Checked X.\\nY passed."}\n```\n';
	assert.deepEqual( parseVerdict( text ), { verdict: 'good', body: 'Checked X.\nY passed.' } );
	assert.throws( () => parseVerdict( 'no block' ), /no ```json verdict block/ );
	assert.throws( () => parseVerdict( '```json\n{"verdict":"approve","body":"x"}\n```' ), /verdict must be one of/ );
	assert.throws( () => parseVerdict( '```json\n{"verdict":"good","body":""}\n```' ), /no review body/ );
	assert.throws( () => parseVerdict( '```json\n{"verdict":"good"}\n```' ), /no review body/ );
} );

test( 'plan: lead-approved only for a good medium; high is for Mike; needs-human labels; not-good labels nothing', () => {
	const good = plan( { tier: 'medium', verdict: 'good', body: 'ok', sha: SHA } );
	assert.equal( good.label, 'lead-approved' );
	assert.match( good.body, /^\*\*Lead review\*\* at aaaaaaa\. Good: approved\./ );
	const high = plan( { tier: 'high', verdict: 'good', body: 'ok', sha: SHA } );
	assert.equal( high.label, null, 'the app never approves high' );
	assert.match( high.body, /^\*\*Lead review \(for Mike\)\*\* .* Recommend approve\./ );
	assert.equal( plan( { tier: 'medium', verdict: 'not-good', body: 'fix', sha: SHA } ).label, null );
	assert.equal( plan( { tier: 'medium', verdict: 'needs-human', body: 'why', sha: SHA } ).label, 'needs-human' );
	assert.equal( plan( { tier: 'high', verdict: 'needs-human', body: 'why', sha: SHA } ).label, 'needs-human' );
	assert.throws( () => plan( { tier: 'low', verdict: 'good', body: 'x', sha: SHA } ), /tier must be/ );
	assert.throws( () => plan( { tier: 'medium', verdict: 'mike-approved', body: 'x', sha: SHA } ), /unknown verdict/ );
	for ( const v of VERDICTS ) {
		for ( const t of [ 'medium', 'high' ] ) {
			assert.notEqual( plan( { tier: t, verdict: v, body: 'x', sha: SHA } ).label, 'mike-approved', `${ t } ${ v }` );
		}
	}
} );

// The workflow contract.
const read = ( name ) => readFileSync( new URL( `../workflows/${ name }`, import.meta.url ), 'utf8' );
const review = read( 'review.yml' );
const ci = read( 'ci.yml' );
const job = ( yml, id ) => {
	const at = yml.indexOf( `\n  ${ id }:\n` );
	assert.ok( at >= 0, `a job ${ id }` );
	const rest = yml.slice( at + 1 );
	const next = rest.slice( 1 ).search( /\n {2}[A-Za-z0-9_-]+:\n/ );
	return next < 0 ? rest : rest.slice( 0, next + 2 );
};

test( 'review.yml is started by dispatch only: never workflow_run, pull_request_target or pull_request', () => {
	const on = review.slice( review.search( /^on:$/m ), review.search( /^permissions:/m ) );
	assert.match( on, /^ {2}workflow_dispatch:$/m );
	assert.doesNotMatch( on, /workflow_run|pull_request_target|pull_request:|issue_comment|issues:/ );
	assert.match( review, /^permissions: \{\}$/m );
} );

test( 'the reviewer key is minted only in post, after guard and review, and only when the guard said ok', () => {
	const guard = job( review, 'guard' );
	const rev = job( review, 'review' );
	const post = job( review, 'post' );
	assert.doesNotMatch( guard, /secrets\.|REVIEW_APP|create-github-app-token|CLAUDE_CODE_OAUTH_TOKEN/, 'the guard holds no secret at all' );
	assert.doesNotMatch( rev, /REVIEW_APP/, 'the review job never sees the reviewer key' );
	assert.match( post, /app-id: \$\{\{ vars\.REVIEW_APP_ID \|\| secrets\.REVIEW_APP_ID \}\}/ );
	assert.match( post, /private-key: \$\{\{ secrets\.REVIEW_APP_PRIVATE_KEY \}\}/ );
	assert.match( post, /needs: \[guard, review\]/ );
	assert.match( post, /^ {4}if: needs\.guard\.outputs\.ok == 'true'$/m );
	assert.match( rev, /^ {4}if: needs\.guard\.outputs\.ok == 'true'$/m );
	assert.doesNotMatch( post, /CLAUDE_CODE_OAUTH_TOKEN|run\.sh|setup\.sh/, 'no model runs where the key is' );
	assert.match( post, /permission-pull-requests: write/ );
	assert.match( post, /permission-issues: write/ );
	assert.doesNotMatch( post, /permission-contents: write|permission-actions|permission-workflows/ );
} );

test( 'the PR\'s code is never checked out or run: every checkout is main or the factory, and the model has no shell', () => {
	for ( const m of review.matchAll( /uses: actions\/checkout@[^\n]*\n((?: {10}.*\n)+)/g ) ) {
		const w = m[ 1 ];
		// No ref: the dispatched ref (main, from ci.yml). Never the PR's head.
		assert.ok( ! /ref:|repository:/.test( w ) || /repository: \$\{\{ github\.repository_owner \}\}\/factory/.test( w ), `a checkout of something else:\n${ w }` );
		assert.doesNotMatch( w, /inputs\.|head\.sha|needs\.guard\.outputs\.sha|pull_request/ );
	}
	assert.match( review, /Accept: application\/vnd\.github\.diff/, 'the diff comes through the API as data' );
	assert.match( review, /run\.sh "\$RUNNER_TEMP\/prompt\.md" \d+ "Read,Grep,Glob" / );
	assert.doesNotMatch( review, /"Read,Grep,Glob,|Bash|WebFetch|WebSearch|Write|Edit/ );
	assert.match( review, /AGENT_MODEL: claude-sonnet-5-5/ );
	assert.match( review, /egress\.sh "\$\$"/ );
} );

test( 'ci.yml asks for the review only for this repo\'s non-draft PRs, with nothing but actions: write', () => {
	const rr = job( ci, 'request-review' );
	assert.match( rr, /github\.event\.pull_request\.head\.repo\.full_name == github\.repository/ );
	assert.match( rr, /!github\.event\.pull_request\.draft/ );
	assert.match( rr, /github\.event_name == 'pull_request'/ );
	assert.doesNotMatch( rr, /always\(\)/, 'only when every leg succeeded' );
	assert.match( rr, /^ {4}permissions:\n {6}actions: write\n(?! {6})/m );
	assert.doesNotMatch( rr, /secrets\./ );
	assert.match( rr, /gh workflow run review\.yml/ );
	assert.doesNotMatch( ci, /^ {4}name: review$/m, 'never a required check' );
} );
