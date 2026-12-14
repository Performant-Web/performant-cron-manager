<?php
/**
 * Test-only: set up tests/e2e/org/textdomain.spec.ts on the tests site.
 * Run with `wp eval-file <this file> locale-on|locale-off|early-on|early-off|state`.
 *
 * - locale-on: switch the site to de_DE, put our test translation in wp-content/languages/plugins, and
 *   install a must-use plugin that reports the text-domain notice even where Query Monitor would hide it.
 *   The core language pack is installed by the spec through WP-CLI, when it can be downloaded.
 * - locale-off: back to English (WPLANG empty); remove the test translation and the must-use plugin.
 * - early-on / early-off: the self-check's must-use plugin, which translates a string of ours before init.
 * - state: print the site locale, and whether core's German pack is installed.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI passes $args.
// phpcs:disable WordPress.WP.AlternativeFunctions -- Test-only file writes on the tests site.

$perfcron_e2e_action      = $args[0] ?? '';
$perfcron_e2e_translation = WP_LANG_DIR . '/plugins/performant-cron-manager-de_DE.l10n.php';
$perfcron_e2e_early       = WPMU_PLUGIN_DIR . '/perfcron-e2e-textdomain-early.php';
$perfcron_e2e_report      = WPMU_PLUGIN_DIR . '/perfcron-e2e-textdomain-report.php';

if ( 'locale-on' === $perfcron_e2e_action ) {
	wp_mkdir_p( WP_LANG_DIR . '/plugins' );
	wp_mkdir_p( WPMU_PLUGIN_DIR );
	copy( __DIR__ . '/textdomain-report-loader.php', $perfcron_e2e_report );
	copy( __DIR__ . '/textdomain-de_DE.l10n.php', $perfcron_e2e_translation );
	// The registry caches the language folder's file list; a new file must be seen.
	wp_cache_delete( md5( WP_LANG_DIR . '/plugins/' ), 'translation_files' );
	update_option( 'WPLANG', 'de_DE' );
	if ( 'de_DE' !== get_option( 'WPLANG' ) ) {
		// sanitize_option() keeps WPLANG to installed languages; without core's pack (no download on
		// the runner), write it directly. get_locale() doesn't check that the pack exists.
		global $wpdb;
		$wpdb->replace( $wpdb->options, array( 'option_name' => 'WPLANG', 'option_value' => 'de_DE', 'autoload' => 'auto' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test-only.
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'WPLANG', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}
	return;
}

if ( 'locale-off' === $perfcron_e2e_action ) {
	update_option( 'WPLANG', '' );
	wp_delete_file( $perfcron_e2e_translation );
	wp_delete_file( $perfcron_e2e_report );
	return;
}

if ( 'early-on' === $perfcron_e2e_action ) {
	wp_mkdir_p( WPMU_PLUGIN_DIR );
	copy( __DIR__ . '/textdomain-early-loader.php', $perfcron_e2e_early );
	return;
}

if ( 'early-off' === $perfcron_e2e_action ) {
	wp_delete_file( $perfcron_e2e_early );
	return;
}

if ( 'state' === $perfcron_e2e_action ) {
	echo wp_json_encode(
		array(
			'locale'      => get_locale(),
			'corePack'    => in_array( 'de_DE', get_available_languages(), true ),
			'translation' => file_exists( $perfcron_e2e_translation ) && file_exists( $perfcron_e2e_report ),
		)
	);
}
