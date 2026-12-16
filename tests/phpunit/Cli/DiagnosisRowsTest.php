<?php
/**
 * SPEC §9 #14 (Cli), §8 F4: what `wp performant-cron diagnose` prints and how it exits.
 *
 * @package Performant\CronManager
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- WordPress test-suite globals and core hooks.

namespace Performant\CronManager\Tests\Cli;

use Performant\CronManager\Cli\DiagnosisRows;
use Performant\CronManager\Diagnosis\Check;
use Performant\CronManager\Diagnosis\Result;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers Cli\DiagnosisRows.
 */
class DiagnosisRowsTest extends WP_UnitTestCase {

	/**
	 * URLs of the HTTP requests made during the test.
	 *
	 * @var string[]
	 */
	private array $requests = array();

	public function set_up() {
		parent::set_up();
		$this->requests = array();
		_set_cron_array( array() );
	}

	public function tear_down() {
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'perfcron_diagnosis_checks' );
		parent::tear_down();
	}

	/**
	 * Answer every HTTP request with $response and keep its URL.
	 *
	 * @param array<string, mixed>|WP_Error $response Fake response.
	 */
	private function fake_http( array|WP_Error $response ): void {
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $response ) {
				$this->requests[] = $url;
				return $response;
			},
			10,
			3
		);
	}

	/**
	 * A fake HTTP response.
	 *
	 * @param int $code Status code.
	 * @return array<string, mixed>
	 */
	private function response( int $code ): array {
		return array(
			'headers'  => array(),
			'body'     => '',
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
		);
	}

	/**
	 * A check that returns $result, or throws when $result is null.
	 *
	 * @param Result|null $result Result.
	 */
	private function check( ?Result $result ): Check {
		return new class( $result ) implements Check {
			/**
			 * Create the check.
			 *
			 * @param Result|null $result Result, or null to throw.
			 */
			public function __construct( private ?Result $result ) {}

			/**
			 * Run the check.
			 *
			 * @throws \RuntimeException When it has no result.
			 */
			public function run(): Result {
				if ( null === $this->result ) {
					throw new \RuntimeException( 'boom' );
				}
				return $this->result;
			}
		};
	}

	/**
	 * Run the diagnosis with only these checks.
	 *
	 * @param Check[] $checks Checks.
	 * @param string  $format WP-CLI format.
	 * @return array{status: string, fails: bool, rows: array<int, array<string, mixed>>, problems: string[]}
	 */
	private function only( array $checks, string $format = 'table' ): array {
		$this->fake_http( $this->response( 200 ) );
		add_filter( 'perfcron_diagnosis_checks', static fn() => $checks );
		return ( new DiagnosisRows() )->build( $format );
	}

	/**
	 * One of each status.
	 *
	 * @return Check[]
	 */
	private function one_of_each(): array {
		return array(
			$this->check( Result::pass( 'a_pass', 'Passes', array( 'seen' => 3 ) ) ),
			$this->check( Result::warn( 'a_warn', 'Warns', 'Look at this.', 'Do that.' ) ),
			$this->check( Result::fail( 'a_fail', 'Fails', 'Broken.', 'Mend it.', array( 'code' => 7 ) ) ),
			$this->check( null ),
		);
	}

	public function test_records_for_every_status_carry_the_fields(): void {
		$report = $this->only( $this->one_of_each(), 'json' );

		$this->assertSame( array( 'id', 'label', 'status', 'cause', 'fix' ), DiagnosisRows::DEFAULT_FIELDS );
		$this->assertSame( array( 'pass', 'warn', 'fail', 'error' ), array_column( $report['rows'], 'status' ) );
		foreach ( $report['rows'] as $row ) {
			$this->assertSame( array( 'id', 'label', 'status', 'cause', 'fix', 'details' ), array_keys( $row ) );
		}
		$this->assertSame( array( 'a_pass', 'Passes', 'pass', '', '' ), array_slice( array_values( $report['rows'][0] ), 0, 5 ) );
		$this->assertSame( array( 'Broken.', 'Mend it.' ), array( $report['rows'][2]['cause'], $report['rows'][2]['fix'] ) );
		$this->assertStringContainsString( 'boom', $report['rows'][3]['cause'] );
		$this->assertSame( 'fail', $report['status'] );
	}

	public function test_details_are_encoded_for_table_and_csv_only(): void {
		foreach ( array( 'table', 'csv' ) as $format ) {
			$rows = $this->only( $this->one_of_each(), $format )['rows'];
			$this->assertSame( '{"seen":3}', $rows[0]['details'], $format );
			$this->assertSame( '{}', $rows[3]['details'], $format );
			remove_all_filters( 'perfcron_diagnosis_checks' );
		}
		foreach ( array( 'json', 'yaml' ) as $format ) {
			$rows = $this->only( $this->one_of_each(), $format )['rows'];
			$this->assertSame( array( 'seen' => 3 ), $rows[0]['details'], $format );
			$this->assertSame( array( 'code' => 7 ), $rows[2]['details'], $format );
			remove_all_filters( 'perfcron_diagnosis_checks' );
		}
	}

	public function test_problems_are_every_check_that_did_not_pass_with_cause_and_fix(): void {
		$problems = $this->only( $this->one_of_each() )['problems'];

		$this->assertCount( 3, $problems );
		$this->assertSame( 'Warns: Look at this. Fix: Do that.', $problems[0] );
		$this->assertSame( 'Fails: Broken. Fix: Mend it.', $problems[1] );
		$this->assertStringContainsString( 'boom', $problems[2] );
		$this->assertStringNotContainsString( 'Fix:', $problems[2], 'An error has no fix to print.' );
	}

	public function test_only_fail_exits_1(): void {
		$cases = array(
			'fail'  => array( true, $this->one_of_each() ),
			'warn'  => array( false, array( $this->check( Result::warn( 'w', 'W', 'c', 'f' ) ), $this->check( Result::pass( 'p', 'P' ) ) ) ),
			'error' => array( false, array( $this->check( null ), $this->check( Result::warn( 'w', 'W', 'c', 'f' ) ) ) ),
			'pass'  => array( false, array( $this->check( Result::pass( 'p', 'P' ) ) ) ),
		);
		foreach ( $cases as $status => [ $fails, $checks ] ) {
			$report = $this->only( $checks );
			$this->assertSame( $status, $report['status'] );
			$this->assertSame( $fails, $report['fails'], $status );
			remove_all_filters( 'perfcron_diagnosis_checks' );
			remove_all_filters( 'pre_http_request' );
		}
		$this->assertSame( array(), $this->only( array( $this->check( Result::pass( 'p', 'P' ) ) ) )['problems'] );
	}

	public function test_a_check_added_by_filter_is_a_row_and_one_that_throws_does_not_stop_the_others(): void {
		$this->fake_http( $this->response( 200 ) );
		add_filter(
			'perfcron_diagnosis_checks',
			function ( array $checks ): array {
				array_unshift( $checks, $this->check( null ) );
				$checks[] = $this->check( Result::warn( 'custom', 'Custom', 'Odd.', 'Look.' ) );
				return $checks;
			}
		);

		$ids = array_column( ( new DiagnosisRows() )->build( 'table' )['rows'], 'id' );

		$this->assertSame( 'custom', end( $ids ) );
		$this->assertContains( 'spawn', $ids );
		$this->assertContains( 'last_tick', $ids );
		$this->assertGreaterThan( 3, count( $ids ) );
	}

	public function test_spawn_row_names_a_blocked_loopback(): void {
		$this->fake_http( new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' ) );

		$spawn = $this->spawn_row();

		$this->assertSame( 'fail', $spawn['status'] );
		$this->assertStringContainsString( 'blocks the site from calling itself', $spawn['cause'] );
	}

	public function test_spawn_row_names_http_authentication(): void {
		$this->fake_http( $this->response( 401 ) );

		$spawn = $this->spawn_row();

		$this->assertSame( 'fail', $spawn['status'] );
		$this->assertStringContainsString( 'HTTP authentication', $spawn['cause'] );
	}

	public function test_spawn_row_passes_on_200_with_one_request_to_the_sites_own_wp_cron(): void {
		$this->fake_http( $this->response( 200 ) );

		$spawn = $this->spawn_row();

		$this->assertSame( 'pass', $spawn['status'] );
		$this->assertCount( 1, $this->requests, 'Exactly one HTTP request: the spawn test.' );
		$this->assertStringStartsWith( site_url( 'wp-cron.php' ), $this->requests[0] );
	}

	/**
	 * The spawn row of a full run, as JSON prints it.
	 *
	 * @return array<string, mixed>
	 */
	private function spawn_row(): array {
		$rows = array_column( ( new DiagnosisRows() )->build( 'json' )['rows'], null, 'id' );
		$this->assertArrayHasKey( 'spawn', $rows );
		return $rows['spawn'];
	}
}
