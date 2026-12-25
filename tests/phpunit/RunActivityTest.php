<?php
/**
 * F14 per-run activity: each cron run's HTTP requests, emails and queries (SPEC §8 F14, §12, §15.9).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager\Tests;

use Performant\CronManager\Core\RunLog\RunLog;
use Performant\CronManager\OwnerResolver;
use Performant\CronManager\RunActivity;
use Performant\CronManager\TickRecorder;
use WP_UnitTestCase;

/**
 * Covers RunActivity and its use from TickRecorder.
 */
class RunActivityTest extends WP_UnitTestCase {

	private const ACTIVITY = array( 'http_count', 'http_failed', 'mail_count', 'mail_failed', 'query_count' );

	/**
	 * The run log the recorder writes to.
	 *
	 * @var RunLog
	 */
	private RunLog $log;

	/**
	 * Queries each test hook ran, measured inside the hook, by hook name.
	 *
	 * @var array<string, int>
	 */
	private array $ran = array();

	/**
	 * A real table (see TickRecorderTest::set_up) and a mail mock.
	 */
	public function set_up() {
		parent::set_up();
		global $wpdb;
		$this->log = new RunLog( $wpdb );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->log->drop_table();
		$this->log->create_table();
		reset_phpmailer_instance();
	}

	/**
	 * Remove the cron filter and the table.
	 */
	public function tear_down() {
		remove_filter( 'wp_doing_cron', '__return_true' );
		remove_all_actions( 'wp_loaded' );
		reset_phpmailer_instance();
		parent::tear_down();
		$this->log->drop_table();
	}

	/**
	 * SPEC §12 F14: two requests (one failing), one email and three queries are counted for the hook that made them.
	 */
	public function test_counts_a_hooks_requests_emails_and_queries(): void {
		add_filter( 'pre_http_request', array( $this, 'answer_ok' ), 10, 3 );
		$this->add_hook(
			'perfcron_test_busy',
			static function (): void {
				global $wpdb;
				wp_remote_get( 'https://example.org/ok' );
				wp_remote_get( 'not a url' );
				wp_mail( 'admin@example.org', 'Hello', 'Body' );
				$wpdb->query( 'SELECT 1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->query( 'SELECT 2' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->query( 'SELECT 3' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		);

		$row = $this->run_cron( array( 'perfcron_test_busy' ) )['perfcron_test_busy'];

		$this->assertSame( 2, (int) $row['http_count'] );
		$this->assertSame( 1, (int) $row['http_failed'] );
		$this->assertSame( 1, (int) $row['mail_count'] );
		$this->assertSame( 0, (int) $row['mail_failed'] );
		$this->assertGreaterThanOrEqual( 3, (int) $row['query_count'] );
		$this->assertSame( $this->ran['perfcron_test_busy'], (int) $row['query_count'], 'Exactly the queries the hook ran.' );
	}

	/**
	 * SPEC §15.9: a request a `pre_http_request` filter answers (with a response or an error) and one that
	 * fails before it is sent (an invalid URL) are all counted; a 404 is an answer, not a failure.
	 */
	public function test_counts_filtered_and_unsent_requests(): void {
		add_filter( 'pre_http_request', array( $this, 'answer_ok' ), 10, 3 );
		add_filter(
			'pre_http_request',
			static fn( $pre, $args, $url ) => str_contains( $url, 'refused' ) ? new \WP_Error( 'http_request_failed', 'Refused' ) : $pre,
			20,
			3
		);
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) {
				if ( ! str_contains( $url, 'missing' ) ) {
					return $pre;
				}
				$pre['response'] = array(
					'code'    => 404,
					'message' => 'Not Found',
				);
				return $pre;
			},
			20,
			3
		);
		$this->add_hook(
			'perfcron_test_http',
			static function (): void {
				wp_remote_get( 'https://example.org/ok' );
				wp_remote_get( 'https://example.org/missing' );
				wp_remote_get( 'https://example.org/refused' );
				wp_remote_get( '' );
			}
		);

		$row = $this->run_cron( array( 'perfcron_test_http' ) )['perfcron_test_http'];

		$this->assertSame( 4, (int) $row['http_count'] );
		$this->assertSame( 2, (int) $row['http_failed'], 'The filter error and the invalid URL failed; the 404 is an answer.' );
	}

	/**
	 * A failed email counts in both counts, and an SMTP plugin's `pre_wp_mail` short-circuit counts too.
	 */
	public function test_counts_failed_and_short_circuited_mail(): void {
		$this->add_hook(
			'perfcron_test_mail',
			static function (): void {
				$fail = static fn() => false;
				add_filter( 'pre_wp_mail', $fail );
				wp_mail( 'admin@example.org', 'One', 'Body' );
				remove_filter( 'pre_wp_mail', $fail );

				$sent = static fn() => true;
				add_filter( 'pre_wp_mail', $sent );
				wp_mail( 'admin@example.org', 'Two', 'Body' );
				remove_filter( 'pre_wp_mail', $sent );

				do_action( 'wp_mail_failed', new \WP_Error( 'wp_mail_failed', 'SMTP down' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- as an SMTP plugin reports a failure.
			}
		);

		$row = $this->run_cron( array( 'perfcron_test_mail' ) )['perfcron_test_mail'];

		$this->assertSame( 3, (int) $row['mail_count'] );
		$this->assertSame( 2, (int) $row['mail_failed'] );
	}

	/**
	 * Two hooks in one cron request each store only their own counts, which add up to the request's totals.
	 */
	public function test_two_hooks_count_only_their_own_work(): void {
		add_filter( 'pre_http_request', array( $this, 'answer_ok' ), 10, 3 );
		$this->add_hook(
			'perfcron_test_first',
			static function (): void {
				wp_remote_get( 'https://example.org/one' );
				wp_mail( 'admin@example.org', 'First', 'Body' );
			}
		);
		$this->add_hook(
			'perfcron_test_second',
			static function (): void {
				global $wpdb;
				wp_remote_get( 'https://example.org/two' );
				wp_remote_get( 'https://example.org/three' );
				$wpdb->query( 'SELECT 1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		);
		$activity = new RunActivity();
		$activity->listen();
		$before = $activity->snapshot();

		$rows = $this->run_cron( array( 'perfcron_test_first', 'perfcron_test_second' ), $activity );

		$total = $activity->since( $before );
		$this->assertSame( array( 1, 0, 1, 0 ), $this->counts( $rows['perfcron_test_first'], 4 ) );
		$this->assertSame( array( 2, 0, 0, 0 ), $this->counts( $rows['perfcron_test_second'], 4 ) );
		$this->assertSame( $this->ran['perfcron_test_second'], (int) $rows['perfcron_test_second']['query_count'] );
		foreach ( array( 'http_count', 'http_failed', 'mail_count', 'mail_failed' ) as $key ) {
			$this->assertSame( $total[ $key ], (int) $rows['perfcron_test_first'][ $key ] + (int) $rows['perfcron_test_second'][ $key ], $key );
		}
		$this->assertGreaterThanOrEqual( (int) $rows['perfcron_test_first']['query_count'] + (int) $rows['perfcron_test_second']['query_count'], $total['query_count'] );
	}

	/**
	 * A hook that does nothing stores five zeros, not NULL.
	 */
	public function test_a_quiet_hook_stores_zeros(): void {
		$this->add_hook( 'perfcron_test_quiet', static fn() => null );

		$row = $this->run_cron( array( 'perfcron_test_quiet' ) )['perfcron_test_quiet'];

		$this->assertSame( array( '0', '0', '0', '0', '0' ), array_map( 'strval', array_values( array_intersect_key( $row, array_flip( self::ACTIVITY ) ) ) ) );
		foreach ( self::ACTIVITY as $key ) {
			$this->assertNotNull( $row[ $key ], $key );
		}
	}

	/**
	 * Differences are clamped to the column ranges and never negative.
	 */
	public function test_since_clamps_to_the_column_ranges(): void {
		$activity = new RunActivity();
		$now      = $activity->snapshot();

		$big = $activity->since( array_map( static fn( int $v ): int => $v - 5000000000, $now ) );
		$this->assertSame( 65535, $big['http_count'] );
		$this->assertSame( 65535, $big['mail_failed'] );
		$this->assertSame( 4294967295, $big['query_count'] );

		$ahead = $activity->since( array_map( static fn( int $v ): int => $v + 10, $now ) );
		$this->assertSame( array_fill_keys( self::ACTIVITY, 0 ), $ahead );
	}

	/**
	 * SPEC F14 Never stored: no URL, host, address, subject or SQL reaches the log, an option or a transient.
	 */
	public function test_stores_no_url_address_subject_or_sql(): void {
		global $wpdb;
		add_filter( 'pre_http_request', array( $this, 'answer_ok' ), 10, 3 );
		$this->add_hook(
			'perfcron_test_private',
			static function (): void {
				global $wpdb;
				wp_remote_get( 'https://example.invalid/secret-path' );
				wp_mail( 'someone@example.com', 'Private subject', 'Private body' );
				$wpdb->query( "SELECT 'perfcron-private-sql'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		);

		$row = $this->run_cron( array( 'perfcron_test_private' ) )['perfcron_test_private'];

		$this->assertSame( 1, (int) $row['http_count'] );
		$secrets = array( 'example.invalid', 'secret-path', 'someone@example.com', 'Private subject', 'Private body', 'perfcron-private-sql' );
		$stored  = implode( "\n", array_map( 'strval', $row ) );
		foreach ( array_merge( $secrets, array( 'SELECT' ) ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $stored, 'Log row' );
		}
		$options = implode( "\n", (array) $wpdb->get_col( "SELECT option_value FROM {$wpdb->options}" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( $secrets as $secret ) {
			$this->assertStringNotContainsString( $secret, $options, 'Options and transients' );
		}
	}

	/**
	 * SPEC §6.4: on a front-end or admin load (no DOING_CRON) no RunActivity listener exists.
	 */
	public function test_no_listener_outside_a_recorded_run(): void {
		$recorder = new TickRecorder( $this->log, new OwnerResolver() );
		$this->go_to( home_url( '/' ) );
		$recorder->hook();
		$this->assertNoListener( 'front end' );

		set_current_screen( 'dashboard' );
		$recorder->hook();
		$this->assertNoListener( 'admin' );
		set_current_screen( 'front' );
	}

	/**
	 * In a cron request, the recorder adds the listeners.
	 */
	public function test_a_cron_request_adds_the_listeners(): void {
		add_filter( 'wp_doing_cron', '__return_true' );
		( new TickRecorder( $this->log, new OwnerResolver() ) )->hook();

		$this->assertTrue( $this->has_listener( 'http_api_debug' ) );
		$this->assertTrue( $this->has_listener( 'wp_mail_succeeded' ) );
		$this->assertTrue( $this->has_listener( 'wp_mail_failed' ) );
	}

	/**
	 * A `pre_http_request` answer: 200 OK for an https URL; anything else goes on to WordPress, which refuses it.
	 *
	 * @param mixed  $pre  Earlier answer.
	 * @param array  $args Request arguments.
	 * @param string $url  URL.
	 * @return mixed
	 */
	public function answer_ok( $pre, $args, $url ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassBeforeLastUsed
		if ( ! str_starts_with( (string) $url, 'https://' ) ) {
			return $pre;
		}
		return array(
			'headers'  => array(),
			'body'     => 'ok',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Add a callback to a hook and keep the queries it ran, measured from inside.
	 *
	 * @param string   $hook Hook.
	 * @param callable $work What the hook does.
	 */
	private function add_hook( string $hook, callable $work ): void {
		add_action(
			$hook,
			function () use ( $hook, $work ): void {
				global $wpdb;
				$before = $wpdb->num_queries;
				$work();
				$this->ran[ $hook ] = $wpdb->num_queries - $before;
			}
		);
	}

	/**
	 * Run hooks as a cron request does, and return their log rows by hook.
	 *
	 * @param string[]         $hooks    Hooks to run, in order.
	 * @param RunActivity|null $activity Counters to use (a new one by default).
	 * @return array<string, array<string, mixed>>
	 */
	private function run_cron( array $hooks, ?RunActivity $activity = null ): array {
		add_filter( 'wp_doing_cron', '__return_true' );
		$recorder = new TickRecorder( $this->log, new OwnerResolver(), null, null, $activity );
		$recorder->hook();
		$recorder->watch( $hooks );
		foreach ( $hooks as $hook ) {
			do_action( $hook ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound
		}
		$recorder->write( null );
		return array_column( $this->log->recent(), null, 'hook' );
	}

	/**
	 * The first $n activity counts of a row, as integers.
	 *
	 * @param array<string, mixed> $row Log row.
	 * @param int                  $n   How many.
	 * @return int[]
	 */
	private function counts( array $row, int $n ): array {
		return array_map( static fn( string $key ): int => (int) $row[ $key ], array_slice( self::ACTIVITY, 0, $n ) );
	}

	/**
	 * Whether a RunActivity callback is on the hook.
	 *
	 * @param string $hook Hook.
	 */
	private function has_listener( string $hook ): bool {
		global $wp_filter;
		foreach ( isset( $wp_filter[ $hook ] ) ? $wp_filter[ $hook ]->callbacks : array() as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof RunActivity ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Fail if any RunActivity listener is on the HTTP or mail hooks.
	 *
	 * @param string $where The load being checked.
	 */
	private function assertNoListener( string $where ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
		foreach ( array( 'http_api_debug', 'pre_http_request', 'wp_mail_succeeded', 'wp_mail_failed', 'pre_wp_mail' ) as $hook ) {
			$this->assertFalse( $this->has_listener( $hook ), "{$hook} on the {$where}" );
		}
	}
}
