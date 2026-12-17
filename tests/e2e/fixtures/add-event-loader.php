<?php
/**
 * Must-use handler for tests/e2e/add-event.spec.ts (test-only), copied into the tests site's
 * wp-content/mu-plugins by tests/e2e/fixtures/add-event.php, so perfcron_e2e_added isn't
 * orphaned. perfcron_e2e_added_orphan has no handler on purpose. It does nothing.
 *
 * @package Performant\CronManager
 */

add_action( 'perfcron_e2e_added', static function (): void {} );
