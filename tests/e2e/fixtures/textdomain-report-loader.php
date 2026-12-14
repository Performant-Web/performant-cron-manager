<?php
/**
 * Must-use plugin for tests/e2e/org/textdomain.spec.ts (test-only), copied into the tests site's
 * wp-content/mu-plugins by tests/e2e/fixtures/textdomain.php for the spec's duration.
 *
 * Query Monitor (in the dev stack) keeps _doing_it_wrong() notices out of debug.log for users who
 * can see its panel, which includes the spec's administrator; this puts the text-domain notice back,
 * after Query Monitor's filter at 999, so the spec can see it on admin screens too.
 *
 * @package Performant\CronManager
 */

add_filter(
	'doing_it_wrong_trigger_error',
	static function ( bool $trigger, string $function_name ): bool {
		return '_load_textdomain_just_in_time' === $function_name ? true : $trigger;
	},
	1000,
	2
);
