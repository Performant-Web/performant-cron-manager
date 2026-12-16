<?php
/**
 * Site Health tests (SPEC §7, §9 component 11): "Cron is running" and "No past-due actions".
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

use Closure;
use Performant\CronManager\Diagnosis\Diagnosis;
use Performant\CronManager\Diagnosis\Guides;

/**
 * Adds two direct tests to Tools → Site Health, so owners see cron trouble where they already
 * look. Cron uses the diagnosis without its spawn test (core has its own loopback test); the
 * past-due test is only added when Action Scheduler is loaded, and is never worse than
 * `recommended` (decided on #130).
 */
final class SiteHealthTests {

	public const CRON_TEST     = 'perfcron_cron_running';
	public const PAST_DUE_TEST = 'perfcron_as_past_due';

	// Diagnosis status => Site Health status. A check that could not run says nothing about cron.
	private const CRON_STATUS = array(
		'pass'  => 'good',
		'warn'  => 'recommended',
		'error' => 'recommended',
		'fail'  => 'critical',
	);

	/**
	 * Returns the diagnosis report; replaceable in tests.
	 *
	 * @var Closure(): array{status: string, checks: array<int, array<string, mixed>>}
	 */
	private Closure $diagnose;

	/**
	 * Create the tests.
	 *
	 * @param ActionSchedulerAdapter $action_scheduler Action Scheduler reader.
	 * @param Closure|null           $diagnose         Diagnosis override (tests); null runs Diagnosis::for_site( false ).
	 */
	public function __construct( private ActionSchedulerAdapter $action_scheduler, ?Closure $diagnose = null ) {
		$this->diagnose = $diagnose ?? static fn(): array => Diagnosis::for_site( false )->run();
	}

	/**
	 * Register with Site Health. Called in admin only, so the front end pays nothing (SPEC §6.4).
	 */
	public function hook(): void {
		add_filter( 'site_status_tests', array( $this, 'add_tests' ) );
	}

	/**
	 * Add our direct tests to Site Health's list.
	 *
	 * @param mixed $tests Site Health tests, keyed by type.
	 * @return mixed
	 */
	public function add_tests( $tests ) {
		if ( ! is_array( $tests ) ) {
			return $tests;
		}
		$tests['direct'][ self::CRON_TEST ] = array(
			'label' => __( 'Cron is running', 'performant-cron-manager' ),
			'test'  => array( $this, 'cron_running' ),
		);
		if ( $this->action_scheduler->is_available() ) {
			$tests['direct'][ self::PAST_DUE_TEST ] = array(
				'label' => __( 'No past-due actions', 'performant-cron-manager' ),
				'test'  => array( $this, 'past_due' ),
			);
		}
		return $tests;
	}

	/**
	 * The "Cron is running" result: each check that didn't pass, with its cause and fix.
	 *
	 * @return array<string, mixed>
	 */
	public function cron_running(): array {
		$report = ( $this->diagnose )();
		$status = self::CRON_STATUS[ $report['status'] ] ?? 'recommended';
		$labels = array(
			'good'        => __( 'Cron is running', 'performant-cron-manager' ),
			'recommended' => __( 'Cron may not be running reliably', 'performant-cron-manager' ),
			'critical'    => __( 'Cron is not running', 'performant-cron-manager' ),
		);

		$description = '<p>' . esc_html__( 'WordPress cron runs scheduled posts, emails, backups and other background tasks.', 'performant-cron-manager' ) . '</p>';
		foreach ( $report['checks'] as $check ) {
			if ( 'pass' !== $check['status'] ) {
				$guide        = $check['learn_more'] ?? null;
				$fix          = (string) $check['fix'];
				$command      = is_string( $check['command'] ?? null ) ? $check['command'] : null;
				$description .= $this->problem( (string) $check['label'], (string) $check['cause'], $fix, is_string( $guide ) ? $guide : null, '', $command );
			}
		}

		return $this->result( self::CRON_TEST, $status, $labels[ $status ], $description, 'diagnosis', __( 'Open Cron Manager', 'performant-cron-manager' ) );
	}

	/**
	 * The "No past-due actions" result: the count and how late the oldest one is.
	 *
	 * @return array<string, mixed>
	 */
	public function past_due(): array {
		$count = $this->action_scheduler->past_due_count();
		$link  = __( 'View Action Scheduler actions', 'performant-cron-manager' );
		$about = '<p>' . esc_html__( 'Action Scheduler runs background jobs for WooCommerce and other plugins. An action is past due when it is still pending 10 minutes after it was due.', 'performant-cron-manager' ) . '</p>';

		if ( 0 === $count ) {
			return $this->result( self::PAST_DUE_TEST, 'good', __( 'No past-due actions', 'performant-cron-manager' ), $about, 'action-scheduler', $link );
		}

		/* translators: %s: number of actions, already formatted. */
		$label  = sprintf( _n( '%s Action Scheduler action is past due', '%s Action Scheduler actions are past due', $count, 'performant-cron-manager' ), number_format_i18n( $count ) );
		$oldest = $this->action_scheduler->oldest_past_due();
		if ( null === $oldest ) {
			$cause = __( 'These actions should already have run, so the work they do is waiting.', 'performant-cron-manager' );
		} else {
			/* translators: %s: how long ago, such as "3 hours". */
			$cause = sprintf( __( 'These actions should already have run, so the work they do is waiting. The oldest was due %s ago.', 'performant-cron-manager' ), human_time_diff( $oldest, time() ) );
		}
		$fix = __( 'Action Scheduler runs on WordPress cron, so check "Cron is running" first. Then look at the past-due actions in Cron Manager to see which plugin they belong to.', 'performant-cron-manager' );

		return $this->result( self::PAST_DUE_TEST, 'recommended', $label, $about . $this->problem( '', $cause, $fix, Guides::PAST_DUE, $label ), 'action-scheduler', $link );
	}

	/**
	 * One problem as HTML: label, cause, fix, then the guide's "Learn more" link.
	 *
	 * @param string      $label Check label; empty for none.
	 * @param string      $cause What is wrong.
	 * @param string      $fix   What to do.
	 * @param string|null $guide Guide URL; null for none.
	 * @param string      $about   What the link is about, when there is no label.
	 * @param string|null $command A line to copy, shown in its own code block after the fix; null for none.
	 */
	private function problem( string $label, string $cause, string $fix, ?string $guide = null, string $about = '', ?string $command = null ): string {
		$html  = '' === $label ? '<p>' : '<p><strong>' . esc_html( $label ) . '</strong><br />';
		$html .= esc_html( $cause ) . '</p>';
		$html .= '' === $fix ? '' : '<p>' . esc_html( $fix ) . '</p>';
		$html .= null === $command ? '' : '<p><code>' . esc_html( $command ) . '</code></p>';
		return null === $guide ? $html : $html . '<p>' . Guides::link( $guide, '' === $label ? $about : $label ) . '</p>';
	}

	/**
	 * A Site Health result with our badge and a link to the Cron Manager tab.
	 *
	 * @param string $test        Test id.
	 * @param string $status      good, recommended or critical.
	 * @param string $label       Heading.
	 * @param string $description HTML, already escaped.
	 * @param string $tab         Cron Manager tab. Until it ships, AdminScreens shows Events instead.
	 * @param string $link        Link text.
	 * @return array<string, mixed>
	 */
	private function result( string $test, string $status, string $label, string $description, string $tab, string $link ): array {
		$url = add_query_arg( 'page', AdminScreens::SLUG, admin_url( 'tools.php' ) );
		$url = add_query_arg( 'tab', $tab, $url );
		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Performance', 'performant-cron-manager' ),
				'color' => 'blue',
			),
			'description' => $description,
			'actions'     => sprintf( '<p><a href="%s">%s</a></p>', esc_url( $url ), esc_html( $link ) ),
			'test'        => $test,
		);
	}
}
