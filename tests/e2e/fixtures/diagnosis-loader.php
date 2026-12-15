<?php
/**
 * Must-use plugin for tests/e2e/diagnosis-causes.spec.ts (test-only). Copied into the tests
 * site's wp-content/mu-plugins by tests/e2e/fixtures/diagnosis.php; the option
 * perfcron_e2e_diagnosis picks the pain P5 scenario. Every scenario is mocked here: the spec
 * never contacts another host (SPEC §6.6).
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Test-only names, prefixed perfcron_e2e; WordPress's own constants.

$perfcron_e2e_scenario = (string) get_option( 'perfcron_e2e_diagnosis', '' );

// While a scenario is on, nothing but the spec moves the last tick: page loads start no cron and a
// call to wp-cron.php (the spawn test itself, a real server cron) returns before it runs anything.
remove_action( 'wp_loaded', '_wp_cron' );
if ( wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
	exit;
}

if ( in_array( $perfcron_e2e_scenario, array( 'disabled-stopped', 'disabled-server-cron' ), true ) && ! defined( 'DISABLE_WP_CRON' ) ) {
	define( 'DISABLE_WP_CRON', true );
}
if ( 'alternate' === $perfcron_e2e_scenario && ! defined( 'ALTERNATE_WP_CRON' ) ) {
	define( 'ALTERNATE_WP_CRON', true );
}

/**
 * What the site's call to its own wp-cron.php gets in this scenario; null for a real request.
 *
 * @param string $scenario Scenario.
 * @return array<string, mixed>|WP_Error|null
 */
function perfcron_e2e_diagnosis_answer( string $scenario ) {
	if ( 'loopback-blocked' === $scenario ) {
		return new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect (perfcron e2e fixture)' );
	}
	$answers = array(
		'http-auth'  => array( 401, 'Unauthorized', array( 'www-authenticate' => 'Basic realm="Staging"' ) ),
		'firewall'   => array( 403, 'Forbidden', array() ),
		'cloudflare' => array(
			403,
			'Forbidden',
			array(
				'server' => 'cloudflare',
				'cf-ray' => '8f00000000000000-AMS',
			),
		),
	);
	if ( ! isset( $answers[ $scenario ] ) ) {
		return null;
	}
	list( $code, $message, $headers ) = $answers[ $scenario ];
	return array(
		'headers'  => $headers,
		'body'     => '',
		'response' => array(
			'code'    => $code,
			'message' => $message,
		),
		'cookies'  => array(),
		'filename' => null,
	);
}

add_filter(
	'pre_http_request',
	static function ( $response, array $args, string $url ) use ( $perfcron_e2e_scenario ) {
		if ( ! str_contains( $url, 'wp-cron.php' ) ) {
			return $response;
		}
		return perfcron_e2e_diagnosis_answer( $perfcron_e2e_scenario ) ?? $response;
	},
	10,
	3
);
