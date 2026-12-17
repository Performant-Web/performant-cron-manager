<?php
/**
 * The Schedules section of the Settings tab (SPEC §8 F10, §9 component 12, a part of `AdminScreens`).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

/**
 * Every registered schedule, server-rendered from `CustomSchedules` so reading works without
 * JavaScript, a form to add one, and Remove on ours. assets/schedules.js adds and removes through
 * POST /schedules and POST /schedules/delete.
 */
final class SchedulesScreen {

	public const SCRIPT = 'perfcron-schedules';

	private const UNITS = array(
		'day'    => DAY_IN_SECONDS,
		'hour'   => HOUR_IN_SECONDS,
		'minute' => MINUTE_IN_SECONDS,
	);

	/**
	 * Create the section.
	 *
	 * @param CustomSchedules $schedules The custom schedules.
	 */
	public function __construct( private CustomSchedules $schedules ) {}

	/**
	 * "Every 15 minutes", "Every 2 hours", "Every 3 days"; seconds when it isn't a whole minute.
	 *
	 * @param int $seconds Interval in seconds.
	 */
	public static function interval_words( int $seconds ): string {
		foreach ( self::UNITS as $unit => $size ) {
			if ( $seconds > 0 && 0 === $seconds % $size ) {
				$count = intdiv( $seconds, $size );
				return sprintf( self::unit_template( $unit, $count ), number_format_i18n( $count ) );
			}
		}
		/* translators: %s: number of seconds. */
		return sprintf( _n( 'Every %s second', 'Every %s seconds', $seconds, 'performant-cron-manager' ), number_format_i18n( $seconds ) );
	}

	/**
	 * The template for a whole number of one unit.
	 *
	 * @param string $unit  day, hour or minute.
	 * @param int    $count How many.
	 */
	private static function unit_template( string $unit, int $count ): string {
		if ( 'day' === $unit ) {
			/* translators: %s: number of days. */
			return _n( 'Every %s day', 'Every %s days', $count, 'performant-cron-manager' );
		}
		if ( 'hour' === $unit ) {
			/* translators: %s: number of hours. */
			return _n( 'Every %s hour', 'Every %s hours', $count, 'performant-cron-manager' );
		}
		/* translators: %s: number of minutes. */
		return _n( 'Every %s minute', 'Every %s minutes', $count, 'performant-cron-manager' );
	}

	/**
	 * What the script needs: the routes and translated text. Interval words for a new row come
	 * from wp.i18n in the script, which handles every language's plural forms.
	 *
	 * @return array<string, mixed>
	 */
	public function screen_data(): array {
		return array(
			'path'           => '/performant-cron/v1/schedules',
			'deletePath'     => '/performant-cron/v1/schedules/delete',
			'diagnosticsUrl' => AdminScreens::diagnostics_url(),
			'sources'        => $this->sources(),
			'text'           => array(
				'adding'          => __( 'Adding…', 'performant-cron-manager' ),
				/* translators: %s: schedule label. */
				'added'           => __( 'Added %s.', 'performant-cron-manager' ),
				'remove'          => __( 'Remove', 'performant-cron-manager' ),
				/* translators: %s: schedule label. */
				'confirm'         => __( 'Remove the schedule %s?', 'performant-cron-manager' ),
				/* translators: %s: schedule label. */
				'removed'         => __( 'Removed %s.', 'performant-cron-manager' ),
				/* translators: %s: number of events not listed. */
				'more'            => __( 'and %s more', 'performant-cron-manager' ),
				/* translators: %s: error message from the server. */
				'error'           => __( 'The request failed: %s', 'performant-cron-manager' ),
				'retry'           => __( 'Try again', 'performant-cron-manager' ),
				'copyDiagnostics' => AdminScreens::diagnostics_text(),
				'unused'          => '—',
			),
		);
	}

	/**
	 * Print the section: the table, the empty line and the add form.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$rows = $this->schedules->all();
		$ours = array_filter( $rows, static fn( array $row ): bool => 'ours' === $row['source'] );
		?>
		<h2 id="perfcron-schedules-heading"><?php esc_html_e( 'Schedules', 'performant-cron-manager' ); ?></h2>
		<table id="perfcron-schedules" class="widefat striped perfcron-table perfcron-schedules">
			<caption class="screen-reader-text" tabindex="-1"><?php esc_html_e( 'Cron schedules', 'performant-cron-manager' ); ?></caption>
			<thead><tr>
			<?php foreach ( $this->columns() as $column ) : ?>
				<th scope="col"><?php echo esc_html( $column ); ?></th>
			<?php endforeach; ?>
			</tr></thead>
			<tbody>
			<?php
			foreach ( $rows as $row ) {
				$this->row( $row );
			}
			?>
			</tbody>
		</table>
		<p id="perfcron-schedules-empty" class="description"<?php echo $ours ? ' hidden' : ''; ?>><?php esc_html_e( 'No custom schedules yet.', 'performant-cron-manager' ); ?></p>
		<?php $this->stop_note( $ours ); ?>
		<p id="perfcron-schedules-state" class="perfcron-state" role="status" aria-live="polite"></p>
		<?php
		$this->form();
	}

	/**
	 * Without the plugin, WordPress refuses to reschedule an event whose recurrence it no longer
	 * knows (#349), so say so while any of ours is used. Only an unused schedule can be added or
	 * removed here, so the line never changes without a reload and the script leaves it alone.
	 *
	 * @param array<int|string, array<string, mixed>> $ours Our rows of CustomSchedules::all().
	 */
	private function stop_note( array $ours ): void {
		foreach ( $ours as $row ) {
			if ( (int) $row['in_use'] > 0 ) {
				printf( '<p id="perfcron-schedules-stop-note" class="description">%s</p>', esc_html__( 'Events on your custom schedules run once more and then stop if Cron Manager is deactivated or deleted, because WordPress no longer knows the schedule.', 'performant-cron-manager' ) );
				return;
			}
		}
	}

	/**
	 * Column headings.
	 *
	 * @return array<int, string>
	 */
	private function columns(): array {
		return array(
			__( 'Name', 'performant-cron-manager' ),
			__( 'Label', 'performant-cron-manager' ),
			__( 'Interval', 'performant-cron-manager' ),
			__( 'Source', 'performant-cron-manager' ),
			__( 'Used by', 'performant-cron-manager' ),
			__( 'Actions', 'performant-cron-manager' ),
		);
	}

	/**
	 * Source labels, keyed as GET /schedules returns them.
	 *
	 * @return array<string, string>
	 */
	private function sources(): array {
		return array(
			'core'  => __( 'WordPress', 'performant-cron-manager' ),
			'other' => __( 'Another plugin', 'performant-cron-manager' ),
			'ours'  => __( 'Custom', 'performant-cron-manager' ),
		);
	}

	/**
	 * One schedule's row; Remove only on ours that are registered.
	 *
	 * @param array<string, mixed> $row A row of CustomSchedules::all().
	 */
	private function row( array $row ): void {
		$name   = (string) $row['name'];
		$label  = (string) $row['label'];
		$source = (string) $row['source'];
		$in_use = (int) $row['in_use'];
		printf( '<tr data-name="%1$s" data-label="%2$s" data-interval="%3$d"><td><code>%4$s</code></td><td>%5$s', esc_attr( $name ), esc_attr( $label ), (int) $row['interval'], esc_html( $name ), esc_html( $label ) );
		if ( isset( $row['note'] ) ) {
			printf( '<br><span class="perfcron-muted">%s</span>', esc_html( (string) $row['note'] ) );
		}
		printf(
			'</td><td>%1$s</td><td>%2$s</td><td>%3$s</td><td>',
			esc_html( self::interval_words( (int) $row['interval'] ) ),
			esc_html( $this->sources()[ $source ] ?? $source ),
			esc_html( $in_use > 0 ? number_format_i18n( $in_use ) : '—' )
		);
		if ( 'ours' === $source ) {
			printf( '<button type="button" class="button perfcron-schedule-remove">%s</button>', esc_html__( 'Remove', 'performant-cron-manager' ) );
		}
		echo '</td></tr>';
	}

	/**
	 * The add form: name, label, and the interval as a number and a unit.
	 */
	private function form(): void {
		?>
		<h3><?php esc_html_e( 'Add a schedule', 'performant-cron-manager' ); ?></h3>
		<form id="perfcron-schedule-add" class="perfcron-schedule-add">
			<table class="form-table" role="presentation"><tbody>
				<tr><th scope="row"><label for="perfcron-schedule-name"><?php esc_html_e( 'Name', 'performant-cron-manager' ); ?></label></th>
				<td><input type="text" class="regular-text" id="perfcron-schedule-name" name="name" required pattern="[a-z0-9_]{1,64}" maxlength="64" aria-describedby="perfcron-schedule-name-help" />
				<p class="description" id="perfcron-schedule-name-help"><?php esc_html_e( 'Lowercase letters, digits and underscores, such as every_ten_minutes.', 'performant-cron-manager' ); ?></p></td></tr>
				<tr><th scope="row"><label for="perfcron-schedule-label"><?php esc_html_e( 'Label', 'performant-cron-manager' ); ?></label></th>
				<td><input type="text" class="regular-text" id="perfcron-schedule-label" name="label" required maxlength="100" /></td></tr>
				<tr><th scope="row"><label for="perfcron-schedule-interval"><?php esc_html_e( 'Interval', 'performant-cron-manager' ); ?></label></th>
				<td><input type="number" class="small-text" id="perfcron-schedule-interval" name="interval" required min="1" step="1" />
				<label for="perfcron-schedule-unit" class="screen-reader-text"><?php esc_html_e( 'Unit', 'performant-cron-manager' ); ?></label>
				<select id="perfcron-schedule-unit" name="unit">
					<option value="<?php echo (int) MINUTE_IN_SECONDS; ?>"><?php esc_html_e( 'minutes', 'performant-cron-manager' ); ?></option>
					<option value="<?php echo (int) HOUR_IN_SECONDS; ?>"><?php esc_html_e( 'hours', 'performant-cron-manager' ); ?></option>
					<option value="<?php echo (int) DAY_IN_SECONDS; ?>"><?php esc_html_e( 'days', 'performant-cron-manager' ); ?></option>
				</select></td></tr>
			</tbody></table>
			<p class="submit"><button type="submit" class="button"><?php esc_html_e( 'Add schedule', 'performant-cron-manager' ); ?></button></p>
			<p id="perfcron-schedule-add-result" role="status" aria-live="polite"></p>
		</form>
		<noscript><p><?php esc_html_e( 'This section needs JavaScript to add or remove schedules.', 'performant-cron-manager' ); ?></p></noscript>
		<?php
	}
}
