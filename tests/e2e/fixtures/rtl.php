<?php
/**
 * Must-use plugin for tests/e2e/rtl.spec.ts (test-only, performant-cron-manager#202), copied into
 * the tests site's wp-content/mu-plugins by the spec and removed after it. Makes every admin
 * request right-to-left without a language pack: is_rtl() reads $wp_locale->text_direction.
 * WP_Locale exists by after_setup_theme, before the admin styles are registered.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Test-only names, prefixed perfcron_e2e.

add_action(
	'after_setup_theme',
	static function (): void {
		if ( is_admin() && isset( $GLOBALS['wp_locale'] ) ) {
			$GLOBALS['wp_locale']->text_direction = 'rtl';
		}
	},
	0
);
