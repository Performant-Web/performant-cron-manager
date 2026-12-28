=== Performant Cron Manager ===
Contributors: performantweb
Tags: cron, wp cron, cron manager, action scheduler, missed schedule
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

See every scheduled task and background job, run them safely, and know when cron stops.

== Description ==

See every scheduled task and background job, run them safely, and know when cron stops. No AI, no upsell nags.

WordPress runs scheduled work, such as scheduled posts, emails, stock syncs and clean-ups, through WP-Cron and, on WooCommerce and many plugins, Action Scheduler. When that work stops, nothing tells you: posts show "Missed schedule", emails don't go out, and imports drift. Cron Manager shows what is scheduled and why cron stopped, in plain language, on one screen.

Switching from WP Crontrol? Your events stay as they are; Cron Manager reads the same schedule.

Cron Manager does this, free:

* See every scheduled task, which plugin it belongs to, and the ones nothing handles any more.
* Run a task now without changing its schedule.
* Find out why cron stopped, with the fix.
* Get one email when cron stops, and one when it runs again: off until you switch it on, offered once on the Overview tab.
* Get a daily summary of failed events by email: which tasks failed, how often, and the last error. Off until you switch it on in the settings.
* See Action Scheduler queues next to WP-Cron.
* Use WP-CLI: `wp performant-cron status` and `events`.
* Add an event for any hook, once or on any schedule (never PHP code or a URL).
* Add and remove your own cron schedules (at least every minute).

What it never does:

* No AI features, no upsell nags.
* No notices outside its own screens, apart from a requirements warning on the Plugins screen when the site doesn't meet them.
* Nothing is sent off your site: no tracking, no telemetry, no error reports.
* Never runs PHP code you type. It can only run hooks that already exist.
* Never activates, deactivates or deletes other plugins.

== Installation ==

1. Go to Plugins → Add New, search for "Performant Cron Manager", and click Install Now. Or upload the plugin's zip file with Upload Plugin.
2. Activate the plugin.
3. Open Tools → Cron Manager.

Nothing needs configuring. The cron-stopped email is off until you switch it on: the Overview tab offers it once (tick "Email me when cron stops", check the address and Save, or choose No thanks). It goes to the site admin email address unless you enter another; you can change either later in Tools → Cron Manager → Settings.

== Privacy ==

Performant Cron Manager sends nothing from your site: no tracking, no usage statistics, no error reports, and no outside services. It stores a log of your scheduled tasks (task name, which plugin or theme it belongs to, when it ran, how long it took, memory used, and any PHP error with its file and line) for 30 days, up to 10,000 runs, and its own settings. The cron-stopped email is off until you switch it on. If you enter an alert email address, it is stored in the settings; otherwise alerts go to the site admin email through your site's own mail. If you switch it on, a daily summary of failed events goes to the same address, which you can turn off. Deleting the plugin removes all of it, unless you tick "Keep the run log and settings when the plugin is deleted".

== Frequently Asked Questions ==

= How do I get an email when cron stops? =

The email is off until you switch it on. The Overview tab (Tools → Cron Manager) offers it once: tick "Email me when cron stops", check the address and Save. If you chose No thanks, switch it on later on the Settings tab, where "Send test email" checks that your site can send it. Cron Manager sends one email when cron hasn't run for 2 hours (you can choose 1 to 24), and one when it runs again.

= "Action Scheduler: past-due actions found" =

Action Scheduler, used by WooCommerce and many other plugins, shows this when actions that should already have run are still waiting, usually because WP-Cron isn't running or one action keeps failing. Cron Manager's "No past-due actions" Site Health test and its Action Scheduler tab show how many are waiting, how late the oldest is and why failed actions failed, and the "Cron is running" test checks the most common cause. Read the full guide: [how to fix past-due Action Scheduler actions](https://performantweb.com/guides/past-due-actions).

= "There was a problem spawning a call to the WP-Cron system on your site" =

WordPress starts cron by having the site call its own `wp-cron.php`, and this message means that call failed: usually HTTP authentication, a firewall, security plugin or Cloudflare rule, or a host that blocks loopback requests. Tools → Cron Manager → Diagnosis makes the same call, names which cause it is and gives the fix, often a server cron. Read the full guide: [why WP-Cron isn't running and how to fix it](https://performantweb.com/guides/wp-cron-not-running).

= "Missed schedule" on scheduled posts =

A post shows "Missed schedule" when the cron event that should have published it didn't run on time, almost always because WP-Cron isn't running. Cron Manager lists missed posts on its Overview with a Publish now button, tells you why cron isn't running and emails you when it stops. Read the full guide: [how to fix "Missed schedule" posts](https://performantweb.com/guides/missed-schedule).

= How does WordPress cron work? =

WP-Cron isn't a real server cron: WordPress checks for due tasks when someone visits the site, then runs them in a background request to `wp-cron.php`, so on a quiet site tasks run late, and if that request is blocked they don't run at all. A server cron that calls `wp-cron.php` every few minutes makes it reliable. Read the full guide: [WordPress cron explained](https://performantweb.com/guides/wordpress-cron-explained).

= What happens to events on my custom schedules if I deactivate Cron Manager? =

They run once more and then stop, because WordPress no longer knows the schedule and won't schedule the next run. The same happens if you delete the plugin. To keep them running, first move those events to a WordPress schedule (such as hourly or daily), or to one another plugin provides. The Schedules section on the Settings tab (Tools → Cron Manager) shows how many events use each of your schedules, and says this while any of them is in use.

= How do I get help? =

Open Tools → Cron Manager → Diagnosis, click Copy diagnostics, and paste the text into your post on the support forum. It lists versions, settings and recent cron runs, with no email addresses, passwords or links beyond your site's domain.

== Screenshots ==

1. Is my cron running? The Overview shows when cron last ran, what is past due and what has failed, and why it needs attention.
2. What is scheduled, and by whom? Every event with the plugin or theme that owns it, with overdue and orphaned events marked.
3. Why did cron stop? The diagnosis names the cause, such as a blocked loopback request, and how to fix it.
4. Action Scheduler: pending, past-due and failed actions, with the past-due ones listed by hook and group.
5. The run log: every cron run's duration, memory and errors with file and line.

== Changelog ==

= 0.1.0 =
* In development.
* Events tab: Pause, Resume, Run now, Edit and Delete keep working after WordPress moves a paused or repeating event to its next run (its skipped run does this). Before, the row's key was stale and the action said "This event is no longer scheduled. Reload the list." The action finds the event by hook and arguments when that is the only match; if several events share them, it still says so. Each action's answer carries the event's current key, so the next click uses it.
* Events tab: an action's error or result text wraps inside the Actions cell and no longer widens the table.
* Tests: the accuracy check now builds five events (one single, two recurring on different schedules, one late, one with arguments) and compares each Events tab row with `wp cron event list`, arguments included, in the site's own time zone as WP-CLI reports it.
* Events tab: an event whose hook has no callback in the request that draws the page now reads "Handler not seen on this request" (status "Handler not seen"), not "Orphaned: nothing handles this event". A plugin that adds its callback only on admin_init or while cron runs has one in its own request, so the old wording could make a working event look dead. The Remove button and its confirmation are unchanged.
* Week tab: the coming seven days' events by day on the left and the last seven days' failed runs on the right, each half with its own empty and error states.
* Coming week (groundwork): the last seven days' failed runs, grouped by site-time day and hook, and the `GET /week` route that returns them with the coming events. The Week tab comes later.
* Coming week (groundwork): the list of the next seven days' events by site-time day, with recurring events repeated each time they are due (50 per hook, 500 in all), is built in code. The Week tab that shows it comes in a later release.
* Run log: each cron run and `wp cron event run` run now stores how many HTTP requests the task made (and how many failed), how many emails it sent (and how many failed) and how many database queries it ran. Only the numbers: no address, URL, subject or query is kept. Nothing is added to pages that aren't running cron.
* Run now: a run started from the Events tab, in the background or directly, stores the same counts (HTTP requests, emails, queries) as a cron run.
* Log tab: a new Activity column opens each run's counts, for example "3 HTTP requests (1 failed), 2 emails, 41 queries". Runs from before this version show a dash.
* Log CSV export and `wp performant-cron log`: five new columns at the end, HTTP requests, HTTP failed, Emails, Emails failed and Queries, counts only. Runs from before this version leave them empty (CSV) or null (WP-CLI).
* Run log: five new columns for each run's HTTP request, email and query counts, added to the log table on upgrade. Existing rows are untouched. If the upgrade fails, runs are still logged without the counts and the Overview says so.
* Phone layout: the Action Scheduler counts reserve the height of their stacked, labelled rows and the Log list reserves one screen, so the page no longer jumps when they fill. After Run now, the event's Last run cell shows the run at once.
* Overview: "Action Scheduler actions failed in the last 24 hours" counts only actions whose last attempt was in the last 24 hours. It counted every failed action still stored, however old, so an old failure kept the Overview amber.
* Daily summary of failed events: once a day, if any scheduled task failed since the last summary, one plain-text email to the alert address lists each failed task with its owner, how often it failed, when it last failed and the first line of its error (at most 20 tasks, the rest counted), with a link to the Log tab. No failures, no email. Off until you switch on "Email a daily summary of failed events" in the settings. A summary that can't be sent is logged, and the next one covers both days.
* Events tab: Export CSV downloads the events the owner, status and search filters show, every event, with its owner, recurrence, next run (with its offset), arguments as JSON, status and last run. Cells that a spreadsheet would run as a formula start with `'`.
* Events, Log and Action Scheduler tabs: columns keep their width, buttons keep theirs while the label changes, a one-line result under Run now, Pause or Resume no longer pushes the rows below it down, and the filters, counts and Add event button no longer jump while the list loads. A row whose buttons were replaced after Pause or a run keeps its column heading on a phone.
* Log tab: Export CSV downloads the runs the hook and status filters show, every page, newest first, with times in your site's time zone. Cells that a spreadsheet would run as a formula start with `'`.
* Events tab: bulk delete. Tick events (or "Select all on this page"), choose Delete and Apply; one confirmation lists exactly what goes, as Delete does for one event, and says how many belong to WordPress core. Each deletion is logged. Through the REST API: `POST performant-cron/v1/events/delete-many` with up to 100 event keys.
* Events tab: an "Add event" button beside the heading opens a form for the hook, its arguments as a JSON array, the first run in your site's time and the recurrence (Once or any schedule, your own included). A wrong field is named beside it; a hook nothing handles shows its warning first, with "Add anyway".
* Add an event: `POST performant-cron/v1/events/add` schedules a hook, once or on any registered schedule, with arguments as a JSON array and a first run in site time (empty means now). Bad input says which field is wrong and writes nothing; a hook nothing handles asks for confirmation first. Each add is logged as "Added" in the Log tab and `wp performant-cron log --status=added`. Never PHP code and never a URL: WP Crontrol's PHP and URL event hooks are refused.
* Alerts: the cron-stopped email is off until you switch it on. The Overview tab offers it once, with the address it goes to, Save and No thanks; either answer hides the offer for every administrator. While it is off, nothing is emailed and nothing is written when cron stops; the Overview tab still shows the stopped state, its cause and its fix.
* Custom schedules: add a schedule with a name, label and interval (one minute to one year) and remove it when no event uses it, through the `performant-cron/v1/schedules` REST routes. Names are 1 to 64 lowercase letters, digits or underscores (nothing else, not even a trailing newline), and names WordPress or another plugin already uses are refused.
* Settings tab: a "Schedules" section lists every cron schedule, with its interval, whether it comes from WordPress, another plugin or you, and how many events use it. Add your own there, and remove one when no event uses it; the message lists the events that still do. While any of your schedules is in use, a line under the list says that those events run once more and then stop if Cron Manager is deactivated or deleted (also in the FAQ).
* Overview: the "Missed scheduled posts" block, with Publish now, moved here from the Events tab, after the status header. It still shows only when posts missed their schedule.
* Diagnosis, Overview, Site Health, WP-CLI and Copy diagnostics: the server cron line is shown on its own (in a code block on screen), with no full stop after it, so it can be copied as it is. `POST /diagnose` checks have a new `command` field with it.
* Run log: kept for 30 days and up to 10,000 runs, so the Log tab and `wp performant-cron log` show a month of runs.
* Settings: "Last test email" updates as soon as a test email is sent, without a reload, in your site's date format and timezone.
* Events tab: after Run now, a one-off event that has run leaves the list, without a reload. An event that is still scheduled keeps its row, also on a hook with more than 100 events.
* Plugins screen: Cron Manager's row has a "Cron Manager" link to its screen.
* WP-CLI: `wp performant-cron diagnose` runs the full diagnosis from the shell, the loopback spawn test included: one row per check with its cause and fix, in the usual formats. It exits 1 when a check fails, as `status` does.
* WP-CLI: `wp performant-cron log` lists the run log, newest first, with the Log tab's hook and status filters, `--limit` (50 by default, 0 for all) and the usual `--format`, `--fields` and `--field` options. A missing run log table is an error with the fix, never an empty list.
* Run now: an event whose handler WordPress loads only outside background requests, such as core's update checks (`wp_version_check`), now runs directly and says so, instead of being reported as "No handler".
* Log tab: the Owner column uses the same labels as Events ("Plugin: WooCommerce", "WordPress core"), Run now rows record their owner, and a new "Ran from" column says what ran each row (Cron, WP-CLI, Run now, Admin, Clean-up or Alert).
* Log and Events tables: an error shows its first line, with a stack trace under "Details"; the Error column is narrower; hook names wrap only between their underscores; on a phone the tables stack, each cell labelled with its column. The same goes for the Missed scheduled posts, Schedules and Action Scheduler tables.
* Multisite: a network activation sets up every site (its run log table and two scheduled events), and sites created later are set up too, so no site shows "Run log unavailable: table missing" until its first cron run. On a network of over 10,000 sites, each site is set up on its first cron run or when Tools > Cron Manager is opened there.
* Events tab: an Edit button on each event (except orphaned ones) changes its next run, in your site's time, and its recurrence. The hook and arguments stay as they are; WordPress core's events ask first, and every edit is logged.
* WP-CLI: `wp performant-cron status` and `events` finish on large sites (such as WooCommerce at PHP's usual 128 MB limit): they raise the memory limit as wp-admin does and read events one at a time. A command that still cannot finish exits 2 with "Could not check cron", no longer 1, which means cron has stopped. Monitors: use `wp performant-cron status --quiet; [ $? -eq 1 ] && notify`.
* Cron-stopped email: it now goes out on the next visit to your site, front end or admin, on any server, after the visitor has the page. Before, on most servers it waited until someone opened Tools > Cron Manager.
* Diagnosis, Overview and Site Health: a problem with a guide on performantweb.com has a "Learn more" link to it, after the fix. It is an ordinary link; nothing is sent from your site.
* Overview: when the run log table is missing, a Repair button beside "Run log unavailable: table missing" creates it again, as on the Log tab, and the overview reloads.
* Events tab: the Owner filter lists each plugin, theme and must-use plugin that has events, with its count, so you can see one plugin's events. Search finds events by their owner's name too ("WooCommerce" finds all of its events), on the screen and in `wp performant-cron events --search`.
* Site links point to performantweb.com.
* Dashboard widget (off by default; turn it on in Tools > Cron Manager > Settings): a "Cron status" box on the Dashboard for administrators, with when cron last ran, up to three problems, the overdue, paused and orphaned counts, past-due Action Scheduler actions, and a link to Cron Manager.
* Overview: when it needs attention, it lists why, one line each (each warning with its cause and fix, then each non-zero count). Each non-zero count links to the list behind it, already filtered.
* Events tab: a new Last run column shows whether each event's latest run failed (with the error's first line), succeeded, was skipped while paused, or had no handler.
* Log: a run of an event that nothing handles (orphaned) is logged as "No handler", with the reason, no longer as a 0 ms success. The Log's status filter lists it, and it is not counted as a failure. Run now of such an event says the same.
* Log: an exception is logged the same way whether cron, a WP-CLI server cron or Run now ran the hook: its class, message and file:line, then the stack trace. `wp cron event run` now logs the exception's class and message (WP-CLI keeps no file or line) instead of "The request ended before this hook finished".
* Events tab: a WordPress core event that a plugin also hooks (such as `wp_scheduled_delete` with WooCommerce) is shown as WordPress core, with the plugin on an "Also:" line, is listed under the core owner filter, and asks for confirmation before Pause, Run now, Edit or Delete, like every core event.
* Right-to-left admins: our screens are mirrored, with the Overview status border on the right as in WordPress's own notices.
* Every error our screens show links to Copy diagnostics: the Overview header when it needs attention or cron is not working, and the error state of the Events, Log and Action Scheduler lists.
* Events tab: every event that still has a handler has a Delete button. The confirmation lists exactly what goes (hook, arguments, next run, recurrence) and says when the plugin, theme or WordPress core may schedule it again; the deletion is written to the log.
* Overview: when the run log can't be written, or its table couldn't be created on activation, a red notice gives the time, the database's error and the fix. It clears once a later run is logged.
* Diagnosis: a new check warns when cron runs late because the site gets too few visits to start it (in the last day its runs were usually more than 70 minutes apart), with the server cron line that fixes it.
* Works alongside WP Crontrol: a run of an event paused in WP Crontrol is logged as "Skipped (paused)", no longer as failed. Runs started with WP Crontrol's Run now are logged once.
* Diagnosis: a new check warns when one hook has 1,000 or more one-off events, naming the hook, how many and the plugin or theme that scheduled them (up to five hooks, largest first).
* Diagnosis: two new checks. One warns when a repeating event runs more often than WP_CRON_LOCK_TIMEOUT, naming the events; the other spots a stuck `doing_cron` lock (set far in the future, or old with no cron run since) and says how to clear it.
* `GET /events` also sends the totals as WordPress's standard `X-WP-Total` and `X-WP-TotalPages` headers. New tests cover a daylight-saving change in the site timezone, a deactivated plugin's past events (listed as orphaned, not overdue) and 10,000 events.
* Site Health: Tools → Site Health → Info has a Performant Cron Manager section (settings, cron, Action Scheduler and problems, with no email addresses), so core's "Copy site info to clipboard" includes it.
* Lighter cron requests: the run log is written in one database query at the end of each cron request (up to 100 rows per query), not one query per hook.
* Action Scheduler tab: lists of past-due actions and failed actions (with each one's last log message), filtered by group and hook, from the new `GET /as/actions` route.
* Delete, edit (recurrence and next run) and pause/resume events through the plugin's REST API; each change is written to the log. Pause is for repeating events: the event stays scheduled and its callbacks are skipped during cron, logged as "Skipped (paused)". While the plugin is inactive, paused events run as usual; reactivating it keeps your pauses.
* Pause / Resume: each repeating event in Tools → Cron Manager has a Pause button (Resume once paused). The row's status changes in place; the next run and recurrence never change. Events that belong to WordPress core ask first; non-repeating and orphaned events have no Pause button.
* Server cron through WP-CLI: hooks run by `wp cron event run` are logged (context `cli`), and a `--due-now` or `--all` run counts as cron running, so a site with `DISABLE_WP_CRON` and a WP-CLI server cron no longer looks stopped. Running one hook by hand is logged but doesn't count as cron running.
* Run now: a button on each event in Tools → Cron Manager runs it in a background request and shows how long it took or why it failed, without changing its next run. Events that belong to WordPress core ask first; orphaned events have no button.
* Overview: Tools → Cron Manager opens on a green, amber or red status header with the last cron run, past-due WP-Cron events and Action Scheduler actions, failures in the last 24 hours, and the cause and fix when cron is not working.
* Remove an orphaned event: orphaned events in Tools → Cron Manager have a Remove button. It asks first, lists exactly what will be removed (hook, arguments, next run, recurrence), and explains that an event also looks orphaned when its plugin adds its callback only while cron runs. The removal is written to the log.
* Copy diagnostics: the bottom of the Diagnosis tab shows a plain-text summary of your site's cron setup, with no email addresses, passwords or addresses beyond your site's domain, and a button to copy it for a support request. Without JavaScript, select the text and copy it.
* Cron-stopped email: one plain-text email to the site admin (or the address you set), with the likely cause and its fix. It goes out on the next visit to your site, front end or admin, after cron has been stopped for 2 hours (1–24, configurable), once the visitor has the page. One more goes out when tasks run again. Off until you switch it on (the Overview tab offers it once, or turn it on in the settings).
* Log tab: when the run-log table is missing, the error offers Repair, which creates the table again (existing rows are kept when it is there).
* Settings tab (Tools > Cron Manager > Settings) with a Send test email button: it shows whether WordPress could send the email and, if not, the mail error. The last alert and test send results are shown there too.
* WP-CLI: `wp performant-cron status` (is cron running, last run, event counts, problems with their fix; exit codes for a monitor: 0 checked and cron is running, 1 cron has stopped, 2 could not check, such as out of memory; `wp performant-cron status --quiet; [ $? -eq 1 ] && notify`) and `wp performant-cron events` (every event with its owner and status; filter by status, owner or hook).
* Action Scheduler clean-up (REST, for the screen's form): deletes complete, failed or canceled actions older than 7 days by default, 500 at a time through Action Scheduler's own store, never pending or in-progress; each batch is logged, and it waits while a queue runner holds Action Scheduler's lock.
* Diagnosis tab (Tools > Cron Manager > Diagnosis): one Run diagnosis button runs every check, including a test request to wp-cron.php, and shows each result as Passed, Warning, Failed or Couldn't run, with the cause and the fix for anything that didn't pass. Opening the tab runs nothing. Run now's background-request message links to it.
* Site Health: "Cron is running" and, when Action Scheduler is present, "No past-due actions" tests in Tools → Site Health, with the cause and fix of any problem.
* Missed scheduled posts: the Overview lists posts of any public post type that missed their scheduled time, and **Publish now** publishes them (after a confirmation listing them) the way WordPress would have on schedule. Each one is recorded in the Log.
