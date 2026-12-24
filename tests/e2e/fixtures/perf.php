<?php
/**
 * Test-only: set up tests/e2e/org/frontend-zero.spec.ts on the tests site.
 * Run with `wp eval-file <this file> install|urls|read|reset|probe-on|probe-off|alert-status|remove`.
 *
 * - install: copy the harness (perf-harness.php) into mu-plugins, with an empty log.
 * - urls: print the five front-end URLs as JSON (home, a post, a page, the post's category, a search).
 * - read: print the logged requests as JSON. reset: empty the log.
 * - sql <label> <path> [queries]: print the queries of a request logged with that label and path,
 *   the one whose query count is closest to [queries] when given.
 * - probe-on / probe-off: the self-check's must-use plugin, one get_posts() call on `init`, only
 *   while our plugin is active.
 * - alert-status: print the F8 alert status (perfcron_alert_state's `status`).
 * - remove: delete the harness, the probe, and the log with its folder.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WP-CLI passes $args.
// phpcs:disable WordPress.WP.AlternativeFunctions -- Test-only file writes on the tests site.

$perfcron_e2e_action  = $args[0] ?? '';
$perfcron_e2e_mu      = WPMU_PLUGIN_DIR . '/perfcron-e2e-perf.php';
$perfcron_e2e_probe   = WPMU_PLUGIN_DIR . '/perfcron-e2e-perf-probe.php';
$perfcron_e2e_uploads = wp_upload_dir( null, false );
$perfcron_e2e_folder  = trailingslashit( $perfcron_e2e_uploads['basedir'] ) . 'perfcron-perf';
$perfcron_e2e_log     = $perfcron_e2e_folder . '/log.jsonl';

if ( 'install' === $perfcron_e2e_action ) {
	wp_mkdir_p( WPMU_PLUGIN_DIR );
	wp_mkdir_p( $perfcron_e2e_folder );
	copy( __DIR__ . '/perf-harness.php', $perfcron_e2e_mu );
	file_put_contents( $perfcron_e2e_log, '' );
	return;
}

if ( 'urls' === $perfcron_e2e_action ) {
	$perfcron_e2e_post  = get_posts( array( 'numberposts' => 1 ) )[0] ?? null;
	if ( ! $perfcron_e2e_post ) {
		// The PHPUnit run reinstalls the shared site without WordPress's sample post, and the large fixture adds none.
		$perfcron_e2e_new  = wp_insert_post(
			array(
				'post_title'   => 'Hello performance',
				'post_content' => 'A post for the front-end query budget.',
				'post_status'  => 'publish',
			)
		);
		$perfcron_e2e_post = $perfcron_e2e_new ? get_post( $perfcron_e2e_new ) : null;
	}
	$perfcron_e2e_page  = get_posts(
		array(
			'numberposts' => 1,
			'post_type'   => 'page',
		)
	)[0] ?? null;
	$perfcron_e2e_terms = $perfcron_e2e_post ? get_the_category( $perfcron_e2e_post->ID ) : array();
	$perfcron_e2e_word  = $perfcron_e2e_post ? strtok( $perfcron_e2e_post->post_title, ' ' ) : 'a';
	$perfcron_e2e_urls  = array(
		home_url( '/' ),
		$perfcron_e2e_post ? get_permalink( $perfcron_e2e_post ) : '',
		$perfcron_e2e_page ? get_permalink( $perfcron_e2e_page ) : '',
		array() !== $perfcron_e2e_terms ? get_category_link( $perfcron_e2e_terms[0] ) : '',
		add_query_arg( 's', rawurlencode( (string) $perfcron_e2e_word ), home_url( '/' ) ),
	);
	echo wp_json_encode( array_values( array_filter( $perfcron_e2e_urls ) ) );
	return;
}

$perfcron_e2e_rows = file_exists( $perfcron_e2e_log ) ? array_map( static fn ( $row ) => json_decode( $row, true ), (array) file( $perfcron_e2e_log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) ) : array();

if ( 'read' === $perfcron_e2e_action ) {
	// Without the queries themselves, which `sql` prints for one request at a time.
	echo wp_json_encode( array_map( static fn ( $row ) => array_diff_key( (array) $row, array( 'sql' => true ) ), $perfcron_e2e_rows ) );
	return;
}

if ( 'sql' === $perfcron_e2e_action ) {
	$perfcron_e2e_match = array_filter( $perfcron_e2e_rows, static fn ( $row ) => ( $row['label'] ?? '' ) === ( $args[1] ?? '' ) && ( $row['url'] ?? '' ) === ( $args[2] ?? '' ) );
	// The request whose query count is closest to the one asked for (the median), else the first.
	usort( $perfcron_e2e_match, static fn ( $a, $b ) => abs( (int) $a['queries'] - (int) ( $args[3] ?? $a['queries'] ) ) <=> abs( (int) $b['queries'] - (int) ( $args[3] ?? $b['queries'] ) ) );
	echo wp_json_encode( $perfcron_e2e_match[0]['sql'] ?? array() );
	return;
}

if ( 'reset' === $perfcron_e2e_action ) {
	file_put_contents( $perfcron_e2e_log, '' );
	return;
}

if ( 'probe-on' === $perfcron_e2e_action ) {
	wp_mkdir_p( WPMU_PLUGIN_DIR );
	// cache_results off, so a persistent object cache can't hide the query.
	file_put_contents(
		$perfcron_e2e_probe,
		"<?php\nadd_action( 'init', static function () {\n\tif ( defined( 'PERFCRON_VERSION' ) ) {\n\t\tget_posts( array( 'numberposts' => 1, 'cache_results' => false ) );\n\t}\n} );\n"
	);
	return;
}

if ( 'probe-off' === $perfcron_e2e_action ) {
	wp_delete_file( $perfcron_e2e_probe );
	return;
}

if ( 'alert-status' === $perfcron_e2e_action ) {
	$perfcron_e2e_state = get_option( 'perfcron_alert_state' );
	echo esc_html( is_array( $perfcron_e2e_state ) ? (string) ( $perfcron_e2e_state['status'] ?? '' ) : '' );
	return;
}

if ( 'remove' === $perfcron_e2e_action ) {
	wp_delete_file( $perfcron_e2e_mu );
	wp_delete_file( $perfcron_e2e_probe );
	wp_delete_file( $perfcron_e2e_log );
	if ( is_dir( $perfcron_e2e_folder ) ) {
		rmdir( $perfcron_e2e_folder );
	}
}
