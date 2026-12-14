<?php
/**
 * Test-only German translation for tests/e2e/org/textdomain.spec.ts, copied into the tests site's
 * wp-content/languages/plugins by tests/e2e/fixtures/textdomain.php. Core raises the
 * _load_textdomain_just_in_time notice only for a domain that has a translation file in the
 * current locale, so without one the spec couldn't catch an early load.
 *
 * @package Performant\CronManager
 */

return array(
	'domain'       => 'performant-cron-manager',
	'plural-forms' => 'nplurals=2; plural=(n != 1);',
	'language'     => 'de_DE',
	'messages'     => array(
		'Cron Manager' => 'Cron-Verwaltung',
	),
);
