<?php
/**
 * Cron Manager's facts in Tools → Site Health → Info (SPEC §9 component 16; CORE C8).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

/**
 * Adds our section to core's Info tab through `debug_information`, so core's own "Copy site info
 * to clipboard" includes it: no button or script of ours on core's screen (decided on #157). The
 * fields are the Copy diagnostics block's lines, without the log rows, so values are already
 * sanitised; core's copy prints the field keys and `debug` values, in English.
 */
final class SiteHealthInfo {

	public const KEY = 'performant-cron-manager';

	// Block section title => field key prefix. The log rows stay in our own Copy diagnostics block.
	private const SECTION_KEYS = array(
		'Settings'         => 'settings',
		'Cron'             => 'cron',
		'Action Scheduler' => 'action_scheduler',
		'Problems'         => 'problems',
	);

	/**
	 * Create the section.
	 *
	 * @param Diagnostics $diagnostics The Copy diagnostics builder.
	 */
	public function __construct( private Diagnostics $diagnostics ) {}

	/**
	 * Register with Site Health. Core applies the filter only when the Info tab is built, so other
	 * pages pay nothing; called in admin only (SPEC §6.4).
	 */
	public function hook(): void {
		add_filter( 'debug_information', array( $this, 'add_section' ) );
	}

	/**
	 * Add our section to Site Health's Info.
	 *
	 * @param mixed $info Site Health Info sections, keyed by section key.
	 * @return mixed
	 */
	public function add_section( $info ) {
		if ( ! is_array( $info ) || ! current_user_can( 'view_site_health_checks' ) ) {
			return $info;
		}
		$info[ self::KEY ] = array(
			'label'       => __( 'Performant Cron Manager', 'performant-cron-manager' ),
			'description' => $this->description(),
			'fields'      => $this->fields(),
		);
		return $info;
	}

	/**
	 * The pointer to our full Copy diagnostics block.
	 */
	private function description(): string {
		return sprintf(
			/* translators: %s: link to Tools → Cron Manager → Diagnosis. */
			esc_html__( 'For a support request, copy the full diagnostics from %s.', 'performant-cron-manager' ),
			sprintf(
				'<a href="%s">%s</a>',
				esc_url( admin_url( 'tools.php?page=performant-cron-manager&tab=diagnosis#perfcron-diagnostics' ) ),
				esc_html__( 'Tools → Cron Manager → Diagnosis', 'performant-cron-manager' )
			)
		);
	}

	/**
	 * One field per block line: keyed by section and label (or position, for plain lines).
	 *
	 * @return array<string, array{label: string, value: string, debug: string}>
	 */
	private function fields(): array {
		$fields = array();
		foreach ( $this->diagnostics->sections() as list( $title, $lines ) ) {
			$prefix = self::SECTION_KEYS[ $title ] ?? null;
			if ( null === $prefix ) {
				continue;
			}
			foreach ( $lines as $i => list( $label, $value ) ) {
				$name           = null === $label ? (string) ( $i + 1 ) : $label;
				$key            = $prefix . '_' . str_replace( ' ', '_', $name );
				$fields[ $key ] = array(
					'label' => $this->section_label( $title ) . ': ' . $name,
					'value' => $value,
					'debug' => $value,
				);
			}
		}
		return $fields;
	}

	/**
	 * The section title as the screen shows it.
	 *
	 * @param string $title Untranslated block section title.
	 */
	private function section_label( string $title ): string {
		return match ( $title ) {
			'Settings'         => __( 'Settings', 'performant-cron-manager' ),
			'Cron'             => __( 'Cron', 'performant-cron-manager' ),
			'Action Scheduler' => __( 'Action Scheduler', 'performant-cron-manager' ),
			default            => __( 'Problems', 'performant-cron-manager' ),
		};
	}
}
