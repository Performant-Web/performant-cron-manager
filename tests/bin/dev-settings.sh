#!/usr/bin/env bash
# Tests for bin/dev's settings (no Docker needed): `bin/dev config` only
# resolves the keys. Run: tests/bin/dev-settings.sh
set -u
cd "$(dirname "${BASH_SOURCE[0]}")/../.." || exit
fail=0

refused() { # refused DESCRIPTION ARGS...: bin/dev config stops
	local what=$1
	shift
	if env -u OBJECT_CACHE -u MEMORY_LIMIT -u WOOCOMMERCE_VERSION bin/dev config "$@" >/dev/null 2>&1; then echo "FAIL $what"; fail=1; else echo "ok   $what"; fi
}
has() { # has DESCRIPTION LINE ARGS...: bin/dev config prints LINE
	local what=$1 line=$2
	shift 2
	if env -u OBJECT_CACHE -u MEMORY_LIMIT -u WOOCOMMERCE_VERSION bin/dev config "$@" 2>&1 | grep -qx "$line"; then echo "ok   $what"; else echo "FAIL $what"; fail=1; fi
}

has "default: no WooCommerce version" "WOOCOMMERCE_VERSION="
has "default: object cache off" "OBJECT_CACHE=off"
has "default: image's memory limit" "MEMORY_LIMIT="
has "redis accepted" "OBJECT_CACHE=redis" OBJECT_CACHE=redis
has "memory limit accepted" "MEMORY_LIMIT=128M" MEMORY_LIMIT=128M
has "WooCommerce version accepted" "WOOCOMMERCE_VERSION=10.7.1" WOOCOMMERCE_VERSION=10.7.1
refused "unknown object cache" OBJECT_CACHE=memcached
refused "memory limit without unit" MEMORY_LIMIT=128
refused "memory limit with junk" MEMORY_LIMIT=12x
refused "WooCommerce version with junk" WOOCOMMERCE_VERSION=latest
refused "WooCommerce version with a flag" WOOCOMMERCE_VERSION=1.0--x
refused "other keys still need a value" WP_PORT=

# MEMORY_LIMIT sets PHP's limit and WP_MEMORY_LIMIT, never WP_MAX_MEMORY_LIMIT.
if grep -q "define( 'WP_MAX_MEMORY_LIMIT'" compose.yaml; then echo "FAIL compose defines WP_MAX_MEMORY_LIMIT"; fail=1; else echo "ok   WP_MAX_MEMORY_LIMIT is left to WordPress"; fi
if grep -q "define( 'WP_MEMORY_LIMIT'" compose.yaml; then echo "ok   WP_MEMORY_LIMIT is set"; else echo "FAIL WP_MEMORY_LIMIT not set"; fail=1; fi
# OBJECT_CACHE=redis: the test suite's config gets the host and its own database.
if grep -q "WP_REDIS_DATABASE', 1" bin/dev && grep -q "perfcron-redis/d" bin/dev; then echo "ok   test config gets redis host and database 1"; else echo "FAIL test config redis lines"; fail=1; fi

exit $fail
