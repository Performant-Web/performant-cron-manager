#!/usr/bin/env bash
# Tests for bin/check's query budget (no Docker needed): with OBJECT_CACHE=off a
# 0 count means the measurement is broken; with OBJECT_CACHE=redis 0 is a true
# reading (the persistent cache serves the whole front-end load), so 0 and 0 pass.
# Run: tests/bin/budget.sh
set -u
cd "$(dirname "${BASH_SOURCE[0]}")/../.." || exit
fail=0
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT

# shellcheck source=../../bin/check
DEV_LOGS="$tmp" source bin/check
set +e # the checks under test may fail; so must this script not stop

# A stub "tool" in place of the stack: prints the given text, exits with STUB_STATUS.
in_stack() { case "$1" in "test -d"*) return 0 ;; esac; printf '%b' "$STUB_OUT"; return "${STUB_STATUS:-1}"; }

state_with() { # state_with VALUE: a DEV_STATE file saying OBJECT_CACHE=VALUE
	printf 'OBJECT_CACHE=%s\n' "$1" >"$tmp/state"
	DEV_STATE="$tmp/state"
}

expect() { # expect DESCRIPTION PATTERN: the last summary line matches
	local last="${SUMMARY[${#SUMMARY[@]}-1]:-}"
	if grep -qE -- "$2" <<<"$last"; then echo "ok   $1"; else echo "FAIL $1: $last"; fail=1; fi
}

reset() { SUMMARY=(); FAILED=0; }

state_with off
STUB_STATUS=0
STUB_OUT='front-end queries: active 0, inactive 0\ncache misses: active 4, inactive 4\n'
reset
check_budget
expect "off: 0 and 0 is a broken measurement" '^FAIL .*no queries counted'

state_with redis
STUB_OUT='front-end queries: active 0, inactive 0\ncache misses: active 4, inactive 4\n'
reset
check_budget
expect "redis: 0 and 0 passes, labelled" '^PASS .*\+0 queries.*object cache: redis'
expect "redis: the summary gives the cache-miss counts" 'cache misses active 4, inactive 4'

STUB_OUT='front-end queries: active 2, inactive 0\ncache misses: active 9, inactive 4\n'
reset
check_budget
expect "redis: the plugin adding queries still fails" '^FAIL .*SPEC §10, front-end \+0 queries'

state_with off
STUB_OUT='front-end queries: active 6, inactive 6\ncache misses: active 12, inactive 12\n'
reset
check_budget
expect "off: equal counts pass" '^PASS .*\+0 queries'

STUB_OUT='front-end queries: active 7, inactive 6\ncache misses: active 12, inactive 12\n'
reset
check_budget
expect "off: one extra query fails" '^FAIL .*SPEC §10, front-end \+0 queries'

rm -f "$tmp/state"
DEV_STATE="$tmp/none"
[ "$(object_cache)" = off ] && echo "ok   no state file: object cache is off" || { echo "FAIL no state file: object cache"; fail=1; }
state_with redis
[ "$(object_cache)" = redis ] && echo "ok   state says redis" || { echo "FAIL state says redis"; fail=1; }

exit $fail
