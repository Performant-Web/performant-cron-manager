=== Performant Cron Manager ===
Tags: cron, wp-cron, scheduled tasks, action scheduler, background jobs
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

See every scheduled task and background job, run them safely, and know when cron stops.

== Description ==

Performant Cron Manager is in development and not yet released.

== Changelog ==

= 0.1.0 =
* In development.
* WP-CLI: `wp performant-cron status` (is cron running, last run, event counts, problems with their fix; exits 1 when cron has stopped) and `wp performant-cron events` (every event with its owner and status; filter by status, owner or hook).
* Action Scheduler clean-up (REST, for the screen's form): deletes complete, failed or canceled actions older than 7 days by default, 500 at a time through Action Scheduler's own store, never pending or in-progress; each batch is logged, and it waits while a queue runner holds Action Scheduler's lock.
