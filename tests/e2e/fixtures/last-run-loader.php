<?php
/**
 * Must-use stand-in for a plugin that handles perfcron_e2e_last_failed (#234), so its overdue event
 * shows as overdue rather than orphaned. Copied into the tests site's wp-content/mu-plugins by
 * tests/e2e/fixtures/last-run.php. It does nothing.
 *
 * @package Performant\CronManager
 */

add_action( 'perfcron_e2e_last_failed', static function (): void {} );
