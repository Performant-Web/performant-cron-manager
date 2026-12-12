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

= WP-CLI =

* `wp performant-cron status` shows when cron last ran, the WP-Cron constants, how many events are overdue, paused or orphaned, and failures in the last 24 hours, with the cause and fix of anything wrong. It exits with code 1 when cron has stopped, so it can drive a monitoring script.
* `wp performant-cron events` lists every scheduled event with its owner (plugin, theme or core) and status. Filter with `--status`, `--owner` and `--search`; choose columns with `--fields` and output with `--format` (table, csv, json, yaml or count).

== Changelog ==

= 0.1.0 =
* In development.
* WP-CLI commands `wp performant-cron status` and `wp performant-cron events`.
