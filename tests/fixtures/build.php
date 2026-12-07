<?php
/**
 * WP-CLI script: build the small or large fixture on wp-env's tests site (factory QUALITY.md §4).
 *
 * Run it with `npm run fixtures:small` (20 cron events, 1,000 Action Scheduler rows; seconds)
 * or `npm run fixtures:large` (10,000 cron events, 200,000 Action Scheduler rows; nightly).
 *
 * Re-running replaces the previous fixture; nothing else on the site is touched.
 * The npm scripts activate Action Scheduler first: PHPUnit reinstalls the tests site's database
 * (they share it in wp-env), which leaves no plugins active.
 * Posts, products, orders and links from QUALITY.md §4 are added when a feature needs them (F7 needs future posts).
 *
 * @package Performant\CronManager
 */

use Performant\CronManager\Tests\Fixtures\Builder;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

require_once __DIR__ . '/Builder.php';

$perfcron_sizes = array(
	'small' => array(
		'cron' => 20,
		'as'   => 1000,
	),
	'large' => array(
		'cron' => 10000,
		'as'   => 200000,
	),
);

$perfcron_size = $args[0] ?? 'small'; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- set by wp eval-file.
if ( ! isset( $perfcron_sizes[ $perfcron_size ] ) ) {
	WP_CLI::error( 'Size must be small or large.' );
}

$perfcron_builder = new Builder();
$perfcron_start   = microtime( true );

$perfcron_builder->reset();
$perfcron_cron = $perfcron_builder->cron_events( $perfcron_sizes[ $perfcron_size ]['cron'] );
WP_CLI::log( "Cron events: {$perfcron_cron}" );
try {
	$perfcron_as = $perfcron_builder->action_scheduler_rows( $perfcron_sizes[ $perfcron_size ]['as'] );
} catch ( RuntimeException $e ) {
	WP_CLI::error( $e->getMessage() );
}
WP_CLI::log( "Action Scheduler actions: {$perfcron_as}" );
if ( $perfcron_cron !== $perfcron_sizes[ $perfcron_size ]['cron'] || $perfcron_as !== $perfcron_sizes[ $perfcron_size ]['as'] ) {
	WP_CLI::error( 'The fixture has the wrong number of rows.' );
}

WP_CLI::success( sprintf( '%s fixture built in %.1f s.', $perfcron_size, microtime( true ) - $perfcron_start ) );
