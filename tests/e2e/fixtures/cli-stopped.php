<?php
/**
 * Test-only: make cron look stopped for one WP-CLI call, without writing to the site
 * (a real cron request could overwrite a stored value mid-test). Used by tests/e2e/cli.spec.ts:
 * `wp --require=<this file> performant-cron status`.
 *
 * @package Performant\CronManager
 */

WP_CLI::add_wp_hook( 'pre_option_perfcron_last_tick', static fn() => time() - 4 * 3600 );
