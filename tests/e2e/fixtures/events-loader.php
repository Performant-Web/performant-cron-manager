<?php
/**
 * Must-use stand-in for a plugin that also hooks a core cron hook (#226), copied into the tests
 * site's wp-content/mu-plugins by tests/e2e/fixtures/events.php. It does nothing.
 *
 * @package Performant\CronManager
 */

add_action( 'wp_scheduled_delete', static function (): void {} );
