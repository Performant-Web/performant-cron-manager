<?php
/**
 * Must-use plugin for the self-check in tests/e2e/org/textdomain.spec.ts (test-only), copied into
 * the tests site's wp-content/mu-plugins by tests/e2e/fixtures/textdomain.php: translates one of
 * our strings at plugins_loaded, before init, which the spec must catch.
 *
 * @package Performant\CronManager
 */

add_action(
	'plugins_loaded',
	static function (): void {
		__( 'x', 'performant-cron-manager' ); // phpcs:ignore WordPress.WP.I18n.MissingTranslatorsComment -- Deliberately early, test-only.
	}
);
