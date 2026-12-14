<?php
/**
 * Must-use plugin for the self-check in tests/e2e/org/no-nags.spec.ts (test-only), copied into the
 * tests site's wp-content/mu-plugins by tests/e2e/fixtures/no-nags.php: a notice of ours on every
 * admin screen, which the spec must catch.
 *
 * @package Performant\CronManager
 */

add_action(
	'admin_notices',
	static function (): void {
		echo '<div class="notice notice-info" data-perfcron-notice="e2e"><p>perfcron e2e: a deliberate notice</p></div>';
	}
);
