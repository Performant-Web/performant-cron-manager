<?php
/**
 * The "Missed scheduled posts" block on the Events tab (SPEC §8 F7, §9 component 12 `AdminScreens`).
 *
 * @package Performant\CronManager
 */

namespace Performant\CronManager;

/**
 * Prints a hidden block above the events; assets/missed.js fills it from GET /missed and shows it
 * only when there are missed posts. Publish now lists the posts in a confirmation first, then
 * calls POST /missed/publish. Moves to the Overview once F1 ships.
 */
final class MissedScreen {

	public const SCRIPT = 'perfcron-missed';

	/**
	 * What the script needs: the routes, page size and translated text.
	 *
	 * @return array<string, mixed>
	 */
	public function screen_data(): array {
		return array(
			'path'        => '/performant-cron/v1/missed',
			'publishPath' => '/performant-cron/v1/missed/publish',
			'text'        => $this->text(),
		);
	}

	/**
	 * Print the block's shell: heading, live region, table and the button, hidden until the script fills it.
	 */
	public function render(): void {
		$columns = array(
			__( 'Title', 'performant-cron-manager' ),
			__( 'Type', 'performant-cron-manager' ),
			__( 'Scheduled for', 'performant-cron-manager' ),
		);
		?>
		<section id="perfcron-missed" class="perfcron-missed" aria-labelledby="perfcron-missed-title" hidden>
			<h2 id="perfcron-missed-title"><?php esc_html_e( 'Missed scheduled posts', 'performant-cron-manager' ); ?></h2>
			<p><?php esc_html_e( 'These posts were scheduled but WordPress did not publish them on time. Diagnosis explains why cron is late.', 'performant-cron-manager' ); ?></p>
			<p id="perfcron-missed-state" class="perfcron-state" role="status" aria-live="polite"></p>
			<table id="perfcron-missed-posts" class="widefat striped perfcron-table">
				<thead><tr>
				<?php foreach ( $columns as $column ) : ?>
					<th scope="col"><?php echo esc_html( $column ); ?></th>
				<?php endforeach; ?>
				</tr></thead>
				<tbody></tbody>
			</table>
			<div id="perfcron-missed-confirm" class="perfcron-missed-confirm" hidden></div>
			<p><button type="button" id="perfcron-missed-publish" class="button button-primary"><?php esc_html_e( 'Publish now', 'performant-cron-manager' ); ?></button></p>
		</section>
		<?php
	}

	/**
	 * Sentences the script shows. %d and %s are filled in by the script.
	 *
	 * @return array<string, string>
	 */
	private function text(): array {
		return array(
			'one'          => __( '1 post missed its schedule.', 'performant-cron-manager' ),
			/* translators: %s: number of posts, 2 or more, already formatted. */
			'count'        => __( '%s posts missed their schedule.', 'performant-cron-manager' ),
			/* translators: 1: posts shown, 2: all missed posts. Publish now publishes the ones shown. */
			'showing'      => __( 'Showing the oldest %1$s of %2$s; publish these, then the next ones appear.', 'performant-cron-manager' ),
			/* translators: %s: error message from the server. */
			'error'        => __( 'Could not check for missed posts: %s', 'performant-cron-manager' ),
			'retry'        => __( 'Try again', 'performant-cron-manager' ),
			'confirm'      => __( 'Publish these posts now? They go live straight away, as if they had been published on schedule:', 'performant-cron-manager' ),
			'confirmYes'   => __( 'Yes, publish them', 'performant-cron-manager' ),
			'cancel'       => __( 'Cancel', 'performant-cron-manager' ),
			'publishing'   => __( 'Publishing…', 'performant-cron-manager' ),
			'publishedOne' => __( '1 post published.', 'performant-cron-manager' ),
			/* translators: %s: number of posts, 2 or more, already formatted. */
			'published'    => __( '%s posts published.', 'performant-cron-manager' ),
			/* translators: 1: post title or id, 2: the reason. */
			'skipped'      => __( 'Not published: %1$s (%2$s)', 'performant-cron-manager' ),
			/* translators: %s: error message from the server. */
			'failed'       => __( 'Could not publish: %s', 'performant-cron-manager' ),
		);
	}
}
