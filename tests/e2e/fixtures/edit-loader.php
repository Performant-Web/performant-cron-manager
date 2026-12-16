<?php
/**
 * Must-use handler for tests/e2e/edit-event.spec.ts (test-only), copied into the tests site's
 * wp-content/mu-plugins by tests/e2e/fixtures/edit.php, so the event isn't orphaned. It does nothing.
 *
 * @package Performant\CronManager
 */

add_action( 'perfcron_e2e_edit', static function (): void {} );
