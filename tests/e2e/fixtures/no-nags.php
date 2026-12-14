<?php
/**
 * Test-only: cron outage and fresh-tick states for tests/e2e/org/no-nags.spec.ts and a11y.spec.ts.
 * Run with `wp eval-file <this file> outage|fresh|healthy|nag-on|nag-off`.
 *
 * - outage: keep the last tick and alert state aside, set the tick a day back (SPEC §8 F8), and
 *   install a must-use plugin that stops wp-cron.php requests, so no spawn records a tick meanwhile.
 * - fresh: keep the last tick and alert state aside and record a tick now (the Overview's green
 *   state, for tests/e2e/org/a11y.spec.ts).
 * - healthy: remove the must-use plugin and put the tick and alert state back.
 * - nag-on / nag-off: the self-check's must-use plugin, which prints a notice of ours on every admin screen.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI passes $args.
// phpcs:disable WordPress.WP.AlternativeFunctions -- Test-only file writes on the tests site.

$perfcron_e2e_action = $args[0] ?? '';
$perfcron_e2e_hold   = WPMU_PLUGIN_DIR . '/perfcron-e2e-hold-cron.php';
$perfcron_e2e_nag    = WPMU_PLUGIN_DIR . '/perfcron-e2e-nag.php';
$perfcron_e2e_saved  = 'perfcron_e2e_no_nags_saved';

if ( 'outage' === $perfcron_e2e_action || 'fresh' === $perfcron_e2e_action ) {
	if ( false === get_option( $perfcron_e2e_saved ) ) {
		update_option(
			$perfcron_e2e_saved,
			array(
				'tick'  => get_option( 'perfcron_last_tick', null ),
				'state' => get_option( 'perfcron_alert_state', null ),
			),
			false
		);
	}
}

if ( 'fresh' === $perfcron_e2e_action ) {
	update_option( 'perfcron_last_tick', time(), true );
	return;
}

if ( 'outage' === $perfcron_e2e_action ) {
	wp_mkdir_p( WPMU_PLUGIN_DIR );
	file_put_contents( $perfcron_e2e_hold, "<?php\nif ( wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {\n\texit;\n}\n" );
	// A cron spawn from before the must-use plugin existed would record a tick as it ends.
	delete_transient( 'doing_cron' );
	update_option( 'perfcron_last_tick', time() - DAY_IN_SECONDS, true );
	return;
}

if ( 'healthy' === $perfcron_e2e_action ) {
	wp_delete_file( $perfcron_e2e_hold );
	$perfcron_e2e_old = get_option( $perfcron_e2e_saved );
	if ( is_array( $perfcron_e2e_old ) ) {
		foreach ( array( 'tick' => 'perfcron_last_tick', 'state' => 'perfcron_alert_state' ) as $perfcron_e2e_key => $perfcron_e2e_option ) {
			if ( null === $perfcron_e2e_old[ $perfcron_e2e_key ] ) {
				delete_option( $perfcron_e2e_option );
			} else {
				update_option( $perfcron_e2e_option, $perfcron_e2e_old[ $perfcron_e2e_key ], true );
			}
		}
	}
	delete_option( $perfcron_e2e_saved );
	return;
}

if ( 'nag-on' === $perfcron_e2e_action ) {
	wp_mkdir_p( WPMU_PLUGIN_DIR );
	copy( __DIR__ . '/no-nags-loader.php', $perfcron_e2e_nag );
	return;
}

if ( 'nag-off' === $perfcron_e2e_action ) {
	wp_delete_file( $perfcron_e2e_nag );
}
