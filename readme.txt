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
* Overview: Tools → Cron Manager opens on a green, amber or red status header with the last cron run, past-due WP-Cron events and Action Scheduler actions, failures in the last 24 hours, and the cause and fix when cron is not working.
* WP-CLI: `wp performant-cron status` (is cron running, last run, event counts, problems with their fix; exits 1 when cron has stopped) and `wp performant-cron events` (every event with its owner and status; filter by status, owner or hook).
