<?php
/**
 * Must-use handler for tests/e2e/delete-event.spec.ts (test-only), copied into the tests site's
 * wp-content/mu-plugins by tests/e2e/fixtures/delete.php, so its events have an owner and Delete.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Test-only names, prefixed perfcron_e2e.

foreach ( array( 'perfcron_e2e_delete_none', 'perfcron_e2e_delete_scalar', 'perfcron_e2e_delete_nested', 'perfcron_e2e_delete_keyed', 'perfcron_e2e_delete_daily' ) as $perfcron_e2e_hook ) {
	// A closure from this file, not __return_null: that lives in wp-includes, so core would own it.
	add_action( $perfcron_e2e_hook, static function (): void {} );
}
