#!/usr/bin/env bash
# Tests for bin/check (no Docker needed): a tool that prints no summary line
# is a FAIL showing the first line of its log, and the script goes on.
# Run: tests/bin/check-summary.sh
set -u
cd "$(dirname "${BASH_SOURCE[0]}")/../.." || exit
fail=0
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT

# shellcheck source=../../bin/check
DEV_LOGS="$tmp" source bin/check
set +e # the checks under test may fail; so must this script not stop

# A stub "tool" in place of the stack: prints the given text, exits 1.
in_stack() { case "$1" in "test -d"*) return 0 ;; esac; printf '%b' "$STUB_OUT"; return "${STUB_STATUS:-1}"; }

expect() { # expect DESCRIPTION PATTERN: the last summary line matches
	local last="${SUMMARY[${#SUMMARY[@]}-1]:-}"
	if grep -qE -- "$2" <<<"$last"; then echo "ok   $1"; else echo "FAIL $1: $last"; fail=1; fi
}

STUB_OUT='\n\nPredis\\Connection\\ConnectionException: Connection refused\n#6 more\n'
check_phpunit PHPUnit phpunit.log ""
expect "phpunit without a summary fails with the log's first line" '^FAIL .*Predis.*Connection refused'

STUB_OUT='Tests: 3, Assertions: 3, Failures: 1.\n'
check_phpunit PHPUnit phpunit.log ""
expect "phpunit with a summary keeps it" '^FAIL .*Tests: 3'

long="$(printf 'x%.0s' {1..300})"
STUB_OUT="$long\n"
check_phpunit PHPUnit phpunit.log ""
if grep -qE 'x{201}' <<<"${SUMMARY[${#SUMMARY[@]}-1]}"; then echo "FAIL first line not cut to 200"; fail=1; else echo "ok   first line cut to 200"; fi

STUB_OUT='Error: boom\n'
check_e2e >/dev/null 2>&1
expect "playwright without a summary fails, not silent" '^FAIL .*Playwright'

[ "$FAILED" = 1 ] && echo "ok   FAILED is set" || { echo "FAIL FAILED not set"; fail=1; }
exit $fail
