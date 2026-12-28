# SPEC: Performant Cron Manager

<!-- Factory pilot (DECISIONS.md row 18). Renamed from the earlier `cron-health` draft to the catalog name. -->

| Field | Value |
| --- | --- |
| Slug | `performant-cron-manager` (free on WordPress.org: yes, checked 2026-12-06) |
| Status | approved for the trial (Mike, factory#275; DECISIONS.md row 67; catalog status: building) |
| Category | `site-health-performance` |
| Last updated | 2026-12-16 |
| Minimum versions | WordPress 6.8, PHP 8.0 (80% rule, DECISIONS.md row 29; `research/PRODUCTION_PROFILE.md`: 84.0% and 81.1% of sites) |
| Research | [`research/performant-cron-manager.md`](https://github.com/Performant-Web/factory/blob/main/research/performant-cron-manager.md) |

This is the **factory pilot**, deliberately small. It is the shared core's status page, event log and diagnostics turned into a product, so building it also builds and tests those core components (`CORE.md`).

## 1. One-liner

See every scheduled task and background job, run them safely, and know when cron stops. No AI, no upsell nags.

## 2. The problem and who has it

WordPress runs scheduled work (scheduled posts, emails, stock syncs, clean-ups) through WP-Cron and, on WooCommerce and many plugins, Action Scheduler. When that work stops, nothing tells the owner: posts show "Missed schedule", emails don't go out, importers drift. Existing tools list events but don't explain failures, and the leader has lost trust (§3, P2).

| User | Job they hire it for | How they'll judge it |
| --- | --- | --- |
| Site owner, no developer | "Why didn't my scheduled post publish / email send?" | A plain answer on one screen, and a fix button that doesn't break anything |
| WooCommerce store owner | Know that order emails, stock syncs and subscriptions are running | Past-due actions are visible; they hear about failures before customers do |
| Agency or freelancer | Check many client sites, find the plugin that's clogging cron, clean up leftovers | Fast on large sites, accurate ownership, exportable diagnosis, multisite |
| Plugin developer | Inspect, run and debug their own hooks | Correct "run now", arguments shown, timing, errors with file and line |

## 3. Evidence: the pains we fix

Category figures (checked 2026-12-06): 425,000+ active installs across 12 plugins with ≥1,000 installs (lower bound); 13% of ratings are 1–2★; 21% of the scraped low-star reviews are from the last 24 months (median category 10%). P9 and P10 come from Health Check & Troubleshooting, which is not a cron tool (excluded from the category figures) but is where owners go when cron breaks.

| # | Pain (their words) | Sources | Our answer |
| --- | --- | --- | --- |
| P1 | "'Run now' sets the next execution date to 1970… also duplicates cron task" | [review](https://wordpress.org/support/topic/buged-needs-improving-it-modifies-next-execution-date-to-1970/) | Run now executes the hook in a separate background request and **never changes the schedule** (F3) |
| P2 | "A perfectly simple plugin ruined with AI data harvesting & upsells", a "new home" panel pushing other plugins; free features moved to paid | [review](https://wordpress.org/support/topic/ai-bloat-beware/), [review](https://wordpress.org/support/topic/yet-another-plugin-to-be-ruined-by-awesome-motive/) | No AI, no other-product promotion, no notices outside our screen; the free tier is the complete tool (§7); STANDARDS.md §1 |
| P3 | "Three overdue cron events – help identifying their purpose" | [thread](https://wordpress.org/support/topic/three-overdue-cron-events-help-identifying-their-purpose/) | Every event shows its owner (plugin, theme, mu-plugin, core) or **"orphaned: nothing handles this"**, with a safe clean-up (F2) |
| P4 | "Action Scheduler Missing", "WP Crontrol + Action Scheduler" | [thread](https://wordpress.org/support/topic/action-scheduler-missing/) | Action Scheduler queues are shown alongside WP-Cron: past-due, failed with the logged reason, retention clean-up (F5) |
| P5 | "There was a problem spawning a call to the WP-Cron system on your site" | [thread](https://wordpress.org/support/topic/there-was-a-problem-spawning-a-call-to-the-wp-cron-system-on-your-site-2/) | A diagnosis that names the cause: HTTP auth, firewall/loopback block, `DISABLE_WP_CRON` without a server cron, `ALTERNATE_WP_CRON`, low traffic, with the fix for each (F4) |
| P6 | Scheduled posts stuck as "Missed schedule", including custom post types and multisite | [thread](https://wordpress.org/support/topic/missed-schedule-posts-2/), [thread](https://wordpress.org/support/topic/custom-post-types-still-missed/), [thread](https://wordpress.org/support/topic/multisite-600/) | Missed-schedule detection for every public post type; one-click "publish now" for missed items; the root cause comes from F4 |
| P7 | "The cron log is not working; a database error occurs"; "Error Alerts Not Sending" | [thread](https://wordpress.org/support/topic/the-cron-log-is-not-working-a-database-error-occurs/), [thread](https://wordpress.org/support/topic/error-alerts-not-sending/) | The log table is created and verified on activation and on upgrade, with a visible self-check; alerts have a "send test" button and a delivery log (F6, F8) |
| P8 | "Leaves a error upon removing"; "Your Site is Experiencing a Technical Issue due to WP Crontrol" | [review](https://wordpress.org/support/topic/leaves-a-error-upon-removing-on-top-the-of-plugin-page/), [thread](https://wordpress.org/support/topic/your-site-is-experiencing-a-technical-issue-due-to-wp-crontrol/) | Clean activate/deactivate/uninstall tests on every matrix entry; fatal-error-free debug.log as a CI gate (QUALITY.md §3) |
| P9 | Health Check: unpatched CVE for a year; translation notice open "almost a year" | [thread](https://wordpress.org/support/topic/vulnerability-cve-2025-64253-2/), [review](https://wordpress.org/support/topic/authors-are-slow-to-fix-issues/) | Security fixes within the SLA in STANDARDS.md §3.8; textdomain loaded at `init` (no `_load_textdomain_just_in_time` notice, tested) |
| P10 | Health Check troubleshooting mode "deactivated and deleted most of my plugins" | [review](https://wordpress.org/support/topic/a-disaster-7/), [review](https://wordpress.org/support/topic/beware-of-troubleshooting-mode/) | Not doing troubleshooting mode. Cron Manager never activates, deactivates or deletes other plugins |
| P11 | "Server load on busy site?" | [thread](https://wordpress.org/support/topic/server-load-on-busy-site/) | Zero work on normal page loads; bookkeeping only inside cron requests; perf budget enforced in CI (§10) |
| P12 | Advanced Cron Manager: "Cannot delete cron job", fatal errors, "Is this plugin still supported?" | [thread](https://wordpress.org/support/topic/cannot-delete-cron-job/), [thread](https://wordpress.org/support/topic/is-this-plugin-still-supported-186/) | Delete works for events with any argument shape (tested); visible release cadence; support SLA |

## 4. Competitors and our angle

Installs are WordPress.org lower bounds; checked 2026-12-06 via the plugin API.

| Plugin | Active installs | Last updated | Rating | Does well | Falls short |
| --- | --- | --- | --- | --- | --- |
| [WP Crontrol](https://wordpress.org/plugins/wp-crontrol/) | 300,000+ | 2026-11-30 | 4.4/5 (168 ratings) | Complete event list, edit and run, trusted for years | Acquired; v2 reviews report AI features, upsells and free features moved to paid (P2); Run now bugs (P1) |
| [MWW Scheduled Post Trigger](https://wordpress.org/plugins/scheduled-post-trigger/) | 60,000+ | 2026-09-13 | 4.4/5 (27) | Publishes missed scheduled posts | One symptom only; no cause, no cron view |
| [Advanced Cron Manager](https://wordpress.org/plugins/advanced-cron-manager/) | 30,000+ | 2026-11-18 | 4.7/5 (39) | Event manager with logging in Pro | Delete failures and fatals reported (P12) |
| [Action Scheduler](https://wordpress.org/plugins/action-scheduler/) | 20,000+ | 2026-09-16 | 3.5/5 (13) | The queue library itself | No health view or diagnosis |
| [WP-Cron Status Checker](https://wordpress.org/plugins/wp-cron-status-checker/) | 5,000+ | 2026-10-20 | 3.5/5 (8) | Emails when cron fails | Status only; no event list or fixes |

**Our angle in one sentence:** the trustworthy cron manager: every event and queue with its owner, a diagnosis that names why cron stopped, safe Run now, and a free alert, with no AI, nags or bait-and-switch.

### Parity with the closest competitor's free version

Read from its wordpress.org page on 2026-12-16 (the description only; the plugin was not installed). **v0.1** rows must each be covered by an issue; **later** rows are not built before the first release; **decide** rows are Mike's (design-guidance 1 and 2: parity where people expect it, and a free version more generous than theirs). Mike's answers are from the planning chat, 2026-12-16 19:09 Toronto (factory#486).

Against **WP Crontrol** (2.0.1), free:

| Their free version | Ours | Where |
| --- | --- | --- |
| List events with arguments, schedule, callback and next run; warnings for missed and orphaned events | built | F2, F4 |
| Edit, delete, pause, resume and run an event now | built | F3 |
| Add an event | v0.1 (Mike, 12-16); never a PHP or URL event | F10 |
| Add and remove custom schedules | v0.1 (Mike, 12-16) | F10 |
| Bulk delete events | v0.1 (Mike, 12-16) | F10 |
| Export the event list as CSV | v0.1, and the log too (Mike, 12-16) | F11 |
| Log of runs: duration, errors; 30 days, up to 10,000 entries | built for every event, not per event; v0.1 raises it to 30 days / 10,000 rows (Mike, 12-16) | F6 |
| The log also keeps each run's HTTP requests, emails sent and database queries | later | it needs its own budget for work done inside cron |
| Insights: the coming week's events, and the last seven days' errors | built in part: next run on the Events screen, failures on the Overview; a week view later | F1, F2 |
| Email when an event fails: at most hourly per event, or a daily summary; a test button | v0.1: the daily summary, off until the owner switches it on (Mike, 12-16); per-event alerts and their rules stay Pro | F12 |
| Action Scheduler support | built | F5 |
| PHP events and URL events | never | §7, Not doing |
| AI assistant access | never | P2; STANDARDS.md §1 |
| Each run's HTTP requests, emails sent and database queries (the "later" row above) | **v0.2**: counts per run, no URLs, addresses or SQL | F14 |
| The coming week's events and the last seven days' errors on one screen (the "later" week view above) | **v0.2** | F13 |

## 5. Search keywords

| Field | Value |
| --- | --- |
| Head keyword phrase (in the name) | cron manager |
| Tags (up to 5) | cron, wp cron, cron manager, action scheduler, missed schedule |
| Other phrases for the readme | wp-cron not working, cron jobs, scheduled tasks, scheduled actions, missed scheduled posts, crontrol alternative |

How these were chosen: competitor names and their WordPress.org tags (WP Crontrol: cron, crontrol, debug, woocommerce, wp cron; Advanced Cron Manager: cron, cron manager, crontrol, manager, wpcron; MWW Scheduled Post Trigger: missed schedule, scheduled posts), plus the phrasing of support threads in §3. Search volumes were not measured (§15).

## 6. Must never

In addition to STANDARDS.md §1 (no nags, no telemetry at all, no AI, licence failure never breaks free features, etc.):

1. **Never change another event's schedule as a side effect.** Run now, view, export and diagnose are read-only on the cron array. Only explicit edit, delete or reschedule actions write to it, and each one is logged.
2. **Never run arbitrary PHP code.** No "PHP cron events" (a feature other managers have). Users can only run hooks that already exist.
3. **Never activate, deactivate or delete other plugins**, and never touch files outside our own folder and uploads directory.
4. **Never do work on normal front-end or admin page loads** beyond registering hooks and F8's stale-tick check (one comparison of an autoloaded option, no query). Bookkeeping happens only when `DOING_CRON` is true, or on our own admin screen.
5. **Never let the log grow without bound.** There is a row cap and a time-based retention, both enforced in the same write path.
6. **Never contact an outside server.** Nothing leaves the site, opt-in or not (factory#339): no error reporting, no usage analytics. The one exception is the Pro heartbeat, in Pro, which the user turns on and the readme describes. Support gets its context from **Copy diagnostics** (§9, component 12), which the user pastes.
7. **Never hide a failure.** If our own bookkeeping fails (table missing, write error), the status screen says so in red with the fix.

## 7. Scope: free and Pro

The free tier is the complete tool for one site. Pro adds automation, the hosted service and scale.

| Capability | Free | Pro |
| --- | --- | --- |
| List WP-Cron events: hook, owner, schedule, next run, arguments, overdue flag | ✓ | ✓ |
| Owner detection (plugin, theme, mu-plugin, core) and orphaned-event detection | ✓ | ✓ |
| Run now (safe, background), edit schedule, delete, pause/resume an event | ✓ | ✓ |
| Action Scheduler view: pending, past-due, failed with log message, by group/hook | ✓ | ✓ |
| Action Scheduler clean-up (manual: completed/failed/canceled older than N days) | ✓ | ✓ scheduled rules |
| Cron diagnosis: last tick, spawn test, constants, loopback, traffic, fix steps | ✓ | ✓ |
| Missed-schedule posts: detect across post types, publish now | ✓ | ✓ auto-publish missed |
| Add an event; add and remove custom schedules; bulk delete events | ✓ | ✓ |
| Run log: each cron run's events, duration, memory, errors (file:line) | 30 days / 10,000 rows | 90 days / 100,000 rows |
| CSV export of the event list and the run log | ✓ | ✓ |
| Site Health tests ("Cron is running", "No past-due actions") | ✓ | ✓ |
| Dashboard widget (opt-in, off by default) | ✓ | ✓ |
| Alerts: email, Slack/webhook when cron stops, an event fails or a queue backs up; test send; delivery log | 1 admin email when cron hasn't run for 2 h, and 1 daily summary of failed events (both off until the owner switches them on) | All channels and rules, thresholds, quiet hours |
| **External heartbeat** (hosted): pings `wp-cron.php` every 1–5 minutes and alerts if the site stops answering | n/a | ✓ |
| Multisite network view (all sites' cron health on one screen) | Per-site screens | ✓ network view |
| WP-CLI: `wp performant-cron status / events / log / diagnose` | ✓ | ✓ |
| Diagnostic export (copy to clipboard / JSON for support) | ✓ | ✓ |
| **v0.2:** Week view: the coming week's events by day and the last seven days' failed runs by day | ✓ | ✓ |
| **v0.2:** Per-run activity in the log: counts of HTTP requests, emails sent and database queries | ✓ | ✓ |

The free cron-stopped email is deliberate: "cron has stopped and nobody noticed" is the core pain, and STANDARDS.md §2 says the free tier must do the basic job. Pro sells breadth (all failure types, channels, the hosted heartbeat, history, network view).

**Not doing (v1):**
- PHP-code events and URL events (security).
- Troubleshooting mode (it breaks sites: P10).
- Editing Action Scheduler actions (we view, retry-by-copy and clean up, but don't edit another plugin's queue rows).
- Replacing WP-Cron with our own runner (the heartbeat calls WordPress's own `wp-cron.php`).
- AI features (P2).

**v1 product scope (about a week):** F1–F4, F6 and F9 (ROADMAP *Now*). F5, F7 and F8 follow in the free releases before Pro (ROADMAP *Next*). F10–F12 and F6's longer retention (Mike, 2026-12-16, factory#486) come before the first WordPress.org submission.

**v0.1 overall:** the pilot also builds the factory: repo scaffold, CI matrix, the shared pain suite and shared core v0.1 (CORE.md). Counting that work, v0.1 is about 2–3 weeks (lead review on #21), not one.

**v0.2 scope** (Mike, 2026-12-25 10:50 Toronto: write the second version from the *later* list now, without waiting for the first release): F13 and F14, both free, both built from the two *later* rows of §4. v0.2 issues do not wait for a release (ROADMAP). Everything else marked *later* or Pro stays where it is. Nothing in v0.2 sends data off the site, adds a dependency or stores personal data.

## 8. User flows and acceptance criteria

**F1 Overview.** Tools → Cron Manager shows a status header (green/amber/red), the last cron tick, past-due counts (WP-Cron and Action Scheduler), failures in the last 24 h, and the top cause if red. When amber, it lists each reason, one line each: every diagnosis check that is `warn` or `error` with its cause and fix, then each non-zero count ("3 WP-Cron events past due"), then "Run log unavailable: table missing" when it is (#234). A non-zero count links to the view behind it: WP-Cron past due to Events filtered to overdue, WP-Cron failures to the Log filtered to failed, Action Scheduler past due and failed to those lists on the Action Scheduler tab; a zero count is plain text. The Events, Log and Action Scheduler tabs read their initial filter from the URL (`status`).
- Given cron ran 3 minutes ago and nothing is past due, when I open the screen, then the header is green and says "Cron ran 3 minutes ago".
- Given `DISABLE_WP_CRON` is true and no tick for 2 h, then the header is red and names the cause and fix (F4).
- Given 10,000 events and 200,000 Action Scheduler rows (large fixture), the screen renders in ≤ 1.5 s server time with ≤ 25 queries.

**F2 Events list with owners.** Table of WP-Cron events: hook, owner, recurrence, next run (relative and absolute in site timezone), arguments (collapsed), status (scheduled, overdue, paused, orphaned; overdue = more than 10 minutes past due, as in WP Crontrol), last run (the hook's latest logged run: "Failed" with a warning icon and the error's first line, "Succeeded", "Skipped (paused)", "No handler", or "—"; never colour alone; `GET /events` rows carry it as `last_run`, from one query for the page, and it is `null` with no run or no log table, #234). Filter by owner and status; search by hook. The owner filter offers each type and, grouped under it, each plugin, theme and mu-plugin that has events, with its count (`GET /events`' `owner` takes a type or `<type>:<slug>`; the response's `owners` lists `{ value, label, count }`); the search is a case-insensitive substring of the hook or the owner label, in the CLI too (#233). Each repeating event that isn't orphaned has a Pause button (Resume when paused) that calls `POST /events/pause` and updates the row's status in place; a single event has none, since it can't be paused (#169).
- Given an event whose hook has callbacks registered by plugin X, its owner shows "Plugin: X" (resolved by reflection on the callback's file path).
- Given an event whose hook has a callback in WordPress core (`wp-includes/` or `wp-admin/`), its owner is "WordPress core" whoever else hooks it, so it is under the core filter and keeps core's confirmation; the other owners show on a muted second line, "Also: Plugin: X" (#226). Otherwise a plugin, theme or mu-plugin beats unknown.
- Given an event whose hook has no callbacks in the request that draws the screen, it shows "Handler not seen on this request" (status "Handler not seen"; the stored status stays `orphaned`, #37), with a "Remove" button that asks for confirmation and lists exactly what will be removed. (hook, the stored arguments, next run, recurrence; a repeating event says its future runs go too). "No callbacks" means none were added in the request that draws the screen, so a plugin that adds its callback only while cron runs looks orphaned too (#37): the confirmation says so, and Remove goes through `EventActions` (`POST /events/delete`), logged as `deleted`. Every other event has "Delete" (#176), with the same dialog and route: it lists the same details, then says "<owner label> may schedule this event again the next time it loads." for a plugin, theme or must-use plugin, or "This event belongs to WordPress core." (and sends the route's `confirmed`). Only that row leaves the table, "Deleted <hook>." is announced, and focus moves to the next row's first button (the table's caption when there is no next row); an error shows in the row, which stays.
- Given a closure callback (no name), the owner is still resolved from the closure's file, and nothing fatals (a known crash in Query Monitor integrations).

**F3 Run now (safe).**
- Given a recurring event with next run T, when I click Run now, then the hook runs in a separate background request with the event's arguments, the result (duration, errors) appears in the log, and **the event's next run is still T** with no duplicate created.
- Given the loopback request fails or times out (blocked loopback is P5, the most common reason cron is broken), then the hook runs inside the REST request itself instead: time limit raised with `set_time_limit` where allowed, same logging and error capture, schedule untouched. The log records which path ran (`context`: `run_now_loopback` or `run_now_inline`), and the screen says "Ran directly because this site can't call itself; see Diagnosis". The same happens when the background request has no callback for the hook but this request does (WordPress loads some core handlers, such as the update checks, only outside admin-ajax); the screen then says "Ran directly because WordPress doesn't load this event's handler in a background request." (#270). The background request then fires nothing and logs nothing, so one Run now still writes one log row; when neither request has a callback, the row is `no_handler` with context `run_now_loopback`.
- Given the hook throws an exception or a fatal error, the log shows the message with file:line and the screen shows "Failed", not a white screen.
- After a run, the Events row is looked up again by key: a single event that is no longer scheduled leaves the list with a notice; a row still there takes its current status (a recurring event keeps its next run) (#235). The lookup is one `GET /events` page (100 rows); when the hook has more matches than that and the key is not among them, the row stays as it is (#315).
- The Plugins list row has a "Cron Manager" link to the screen, first, for users with `manage_options` (`plugin_action_links_{basename}`).
- Run now requires `manage_options`, a valid nonce, and a confirmation for hooks owned by core.

**F4 Diagnosis.** One button, results within 10 s:
- Checks: `DISABLE_WP_CRON`, `ALTERNATE_WP_CRON`, `WP_CRON_LOCK_TIMEOUT`; the last tick time; a spawn test (loopback POST to `wp-cron.php` with status, time and error); HTTP authentication detected; a blocked loopback (firewall, Cloudflare, security plugin); the `doing_cron` transient stuck; event count anomalies (thousands of single events from one hook).
- Each failed check shows a plain cause and the fix. For example, "Your host blocks the site from calling itself. Ask the host to allow loopback requests, or set up a server cron with this line:" followed by `*/5 * * * * wget -q -O - https://example.com/wp-cron.php?doing_wp_cron >/dev/null 2>&1` in its own code block, with no punctuation (#235). A check that recommends a server cron returns the line as `command` (`ServerCron::line()`; `null` otherwise) and its fix ends with a colon; `POST /diagnose`'s check objects carry `command`. The Diagnosis tab, the Overview and Site Health show it in its own `<code>` element; WP-CLI warnings and Copy diagnostics print it on its own line.
- Beside the fix, a plain "Learn more" link to the matching guide on performantweb.com (no tracking parameters, same tab), on the Diagnosis tab, the Overview's top cause and both Site Health tests. `Diagnosis\Guides` is the one map from check id to guide; a check with no guide yet has no link. `POST /diagnose`'s check objects carry it as `learn_more` (URL or `null`; always `null` for `pass` and `error`).
- Given HTTP basic auth on the site, the diagnosis names it.

**F5 Action Scheduler.** Shown only if Action Scheduler is present (WooCommerce or any plugin bundling it).
- Counts by status; a past-due list (pending with a scheduled date more than 10 minutes in the past); a failed list with the last log message per action; group and hook filters.
- Manual clean-up: delete completed, failed or canceled actions older than N days (default 7; Action Scheduler's own retention is 31, so this only removes what it would remove later), in batches of 500, with progress, resumable, never in one unbounded query. Pending and in-progress are never selectable. The screen counts the matches and asks for confirmation first. Deletion goes through Action Scheduler's store (`delete_action`, so each action's log rows go too), never SQL on its tables. Each batch is one `POST /as/cleanup` request returning `{ deleted, remaining, cutoff }`; later calls send `cutoff` back (clamped to at least one day ago), so the set doesn't grow while it runs, and stopping then starting again just continues. It refuses (409) while a queue runner holds Action Scheduler's lock, and says why. Each batch is one run-log row (`context` `as_cleanup`, hook `action_scheduler_cleanup`, `error` null; the deleted count is in the response, as the run log has no message column).
- Given 200,000 completed rows, clean-up finishes without PHP timeouts and without locking the table for more than 1 s per batch.

**F6 Run log.**
- Inside cron requests only: record each due hook's start, end, duration, peak memory, and any error (exception, `error_get_last()` on shutdown attributed to the running hook). Every runner logs an error in one format (`Core\RunLog\ErrorFormat`): first line `<Class>: <message> (<file>:<line>)` for an exception, `<message> (<file>:<line>)` for a fatal, then `Stack trace:` and up to 20 frames when known.
- `wp cron event run` (how many server crons run WP-Cron) is recorded the same way, with context `cli`: the due hooks for `--due-now`, every hook for `--all`, the named hooks otherwise, less any `--exclude`. A `--due-now` or `--all` run without named hooks is a cron tick (`perfcron_last_tick`, ends an F8 outage); running named hooks by hand is not. `--network` runs are not recorded. An exception WP-CLI catches is logged with its class and message (WP-CLI keeps no file or line).
- A run in which nothing handled the hook (its owner, resolved during that request before our bookends were added, is orphaned, and no callback was added since) is logged with status `no_handler`, label "No handler", and `error` "Nothing handles this event: no plugin or theme added a callback.", so the Log agrees with F2's orphan marker (#232). Run now (F3) of such a hook is logged and answered the same way. It is not a failure: it fires no `perfcron_event_failed` and doesn't count in the overview's failures. A paused run is still `skipped`.
- Each row stores its owner as `TickRecorder` resolves it (the slug, else the type), for cron, CLI and Run now alike (Run now resolves it before the hook runs). The Log tab shows the owner with the label Events uses (`GET /log` `owner_label`: "WordPress core", "Plugin: <name>", "Theme: <name>", "Must-use plugin: <name>" when installed, otherwise the slug as stored) and a "Ran from" column (`context_label`: Cron, WP-CLI, Run now, Admin, Clean-up, Alert; any other value as stored).
- Retention: rows older than 30 days (free) are pruned during the same cron request, and a hard cap of 10,000 rows is enforced (Mike, 2026-12-16; it was 7 days / 5,000).
- Given the log table is missing (e.g. a failed migration), the overview and the Log tab show "Run log unavailable: table missing" with a "Repair" button, and cron itself is unaffected.
- Given a write to the log fails, or the table can't be created on activation, the last failure is kept in the transient `perfcron_log_failure` (`at`, `during`: `write` or `activate`, the database's error cut to 500 characters), expiring after 7 days so it is never autoloaded. It is written only when a write or creation fails and read only on the overview (§6.4, §10). While it is newer than the newest log row, or the table is missing, the overview shows it in a red `notice-error` box: "The run log couldn't be written on <site time>: <database error>", with the fix "Check that the database user can create and write to the `<prefix>perfcron_log` table (ask your host if unsure), then deactivate and reactivate Cron Manager to create it again." A later successful write hides it. The header stays amber, not red, as for a missing table: cron itself is unaffected.

**F7 Missed schedule.**
- Detect posts of any public post type with status `future` and a publish date (`post_date_gmt`) more than the overdue grace past (`perfcron_overdue_grace`, the same grace as overdue events; #127).
- "Publish now" asks first, listing the posts, then publishes each one through core's own `check_and_publish_future_post()` (the `publish_future_post` callback, so `wp_publish_post` and every normal hook fire as on a scheduled publish), at most 50 per request. A post that is no longer missed is skipped and reported. Each publish is logged: hook `publish_future_post`, context `missed_publish`.
- Shown as a "Missed scheduled posts" block on the Overview, after the status header, only when there are any.

**F8 Free alert: cron stopped.** Off until the owner switches it on (Mike, 2026-12-16, factory DECISIONS row 115).
- **The offer.** Until the owner answers, the Overview tab shows one block at the top: "Email me when cron stops" and "Email me a daily summary of failed events", two unticked checkboxes, the address they go to (editable, `admin_email` by default), and **Save** and **No thanks**. Either answer removes the block for good, for every administrator; both settings stay on the Settings tab. It is never shown outside our screen. If cron is already stopped, the block sits under the stopped state, not above it.
- While the alert is off, the stopped state, its cause and its fix still show on our screen at once. Nothing is emailed, and no pending flag is written.
- When it is on: if no cron tick has been recorded for 2 h (configurable 1–24 h), email the alert address once per outage (no repeats while still down), then again only after recovery and a new failure. When a tick is recorded after an alert went out, one "running again" email follows. The address defaults to `admin_email` and can be changed (setting `alert_email`). Plain text like core's emails: the subject is prefixed with the site name; the body says when cron last ran, what is waiting, the top cause and fix from the quick diagnosis, a link to our screen, and one line on how to turn the email off. No links off-site, no marketing.
- If `wp_mail` fails, the failure is logged in the run log (context `alert`) and the outage is not retried until cron recovers. No alert is sent before a first tick has been recorded (no baseline).
- Because cron itself may be down, detection also happens outside cron, within the limits of §6.4 and §10: on any front-end page or admin page load, compare the autoloaded `perfcron_last_tick` with `time()` (no query, no HTTP). If stale and no alert is pending, set a flag (one option write, at most once per hour) and send the email at `shutdown` after the response is delivered (`fastcgi_finish_request` or `litespeed_finish_request` where available, otherwise after ending and flushing the output buffers), once per outage. The front-end check runs on `template_redirect` (a theme-rendered page), not on REST, admin-ajax, feed, cron or WP-CLI requests. No email is ever sent before the page is delivered; a visit to our own screen also sends a pending one. Our own screen shows the stopped state immediately.
- "Send test email" button on the Settings tab, under the alert settings (`POST /alerts/test` to the same address the real alert uses; returns `{ sent, to, error }`, `error` from `wp_mail_failed`; a refused send is a `200` with `sent: false`). The tab shows the result while you wait: sending (button disabled), sent, or not sent with the mail error and a hint to check the mail setup.
- Delivery log: the last result (time, sent, error) of the real alert and of the test send is kept in `perfcron_alert_state` and shown on the Settings tab; after a test send, "Last test email" updates from the response without a reload (#235). No separate table.

**F9 Uninstall.** Deactivate: unschedule our own events; keep data. Uninstall: drop our tables, delete our options, transients and scheduled events. Leave nothing, and touch nothing else.

**F10 Add events, schedules, bulk delete** (Mike, 2026-12-16, factory#486).
- Add event: a form on the Events screen with the hook name, the arguments as a JSON array (empty means none), the first run (site time; empty means now) and the recurrence (once, or any registered schedule). It writes through `EventActions` and is logged like every write (§6.1). Invalid JSON, an empty hook name or an event WordPress refuses (`wp_schedule_event()`'s `WP_Error`) says so beside the field and writes nothing. A hook nothing handles may be added, with F2's "Handler not seen on this request" warning shown first. Never PHP code and never a URL.
- Custom schedules: name, label and interval, stored in one option of ours and registered through `cron_schedules`. The interval is at least 60 seconds. A name another plugin or WordPress already uses is refused. A schedule that events still use can't be removed: the message names those events. Schedules from other plugins are listed, not editable. They are managed in a "Schedules" section on the Settings tab (`SchedulesScreen`).
- Bulk delete: tick rows, then one confirmation that lists exactly what will be removed, as F2's "Remove" does. Each deletion is logged, and follows the same rules as deleting one event. On the Events tab (#340): a checkbox column with "Select all on this page", and a bulk action select ("Delete") with "Apply" above the table. Apply with nothing ticked says "Select one or more events.". The dialog lists each ticked event as one Delete's does, and "<n> of these events belong to WordPress core." when any do. Deleted rows leave the table, "Deleted <n> events." is announced, a failed row stays with its message, and focus moves to the table's caption. Selection is per page: a new page, filter or search clears it.

**F11 CSV export** (Mike, 2026-12-16, factory#486).
- "Export CSV" on the Events screen and on the Log tab gives the rows the current filters show, all pages, streamed in batches so a full log (10,000 rows) stays within the memory of one page. `manage_options` and a nonce. UTF-8, a header row, times in site time with the offset. A cell that starts with `=`, `+`, `-`, `@`, a tab or a carriage return is prefixed with `'`, so a spreadsheet never runs it as a formula.
- Log tab (#341): an "Export CSV" link-button beside the filters, kept in step with the hook and status filters by `assets/log.js` (a plain link, so the whole log exports without JavaScript). `admin-post.php?action=perfcron_export&what=log&hook=…&status=…` with a `perfcron_export` nonce: not `manage_options` or a bad nonce → 403, an unknown `what` or status → 400, a missing table → 409 "Run log unavailable: table missing." with a link back to the Log tab, never a file. `cron-log-<site date>.csv`: a UTF-8 BOM, then `Started, Hook, Owner, Status, Duration (ms), Peak memory (KB), Ran from, Error, HTTP requests, HTTP failed, Emails, Emails failed, Queries` (the v0.2 activity counts come last, so the v0.1 columns keep their places; a row from before v0.2 has empty cells), newest first, 500 rows per query, each batch flushed before the next. Started is ISO 8601 in site time (`2026-12-17T09:30:00-05:00`); Status and Ran from are the Log tab's labels; the error is whole. No rows → the header row only.

**F12 Free daily summary of failed events** (Mike, 2026-12-16, factory#486).
- Once a day, if any logged run failed since the last summary, one email to F8's alert address: each failed hook with its owner, how often it failed, the last error's first line and when, and a link to the Log tab. No failures, no email. Off until the owner switches it on, in F8's offer or on the Settings tab beside F8's switch. Plain text, through `wp_mail`, no links off-site, no marketing. At most 20 hooks; the rest are counted.
- While cron is stopped F8 is the alert; the summary goes out on the first tick after recovery.

**F13 Week view** (v0.2; Mike, 2026-12-25).
- A "Week" tab under Tools → Cron Manager shows two lists side by side (stacked on a narrow screen). **Coming up:** the next 7 days, one group per site-time day, each line the event's time, hook, owner and recurrence. A recurring event appears once for every time it is due in the window, up to 50 times per hook; the screen caps the whole list at 500 lines and says "and N more" with a link to the Events tab filtered to the hook. Paused events are listed and marked paused; past-due events are shown first under "Overdue". **Last 7 days:** failed runs grouped by site-time day, then by hook: the hook, owner, how many times it failed that day, the last error's first line and a link to the Log tab filtered to that hook and status. Times are in the site's timezone, so a DST change never loses or doubles a day.
- Read-only: it reads the cron array (`CronReader`) once and runs one grouped query on the log (hook, owner and failure count per day for 7 days, at most 200 groups). It writes nothing and runs only on our own screen (§6.4). It reuses F2's owners and statuses, so a line matches the Events tab.
- **Empty:** no events in the window → "No events are due in the next 7 days."; no failed runs → "No runs failed in the last 7 days." (each half on its own). **Loading:** each half has a spinner and the text "Loading". **Error:** a missing log table → the right half says "Run log unavailable: table missing", with the fix F6 gives, and the left half still shows; a failed `GET /week` → "Couldn't load the week. Reload the page." in an inline error, with the HTTP status. **Permission:** `manage_options` (network: `manage_network_options`) and a nonce; otherwise `403` and the tab is not in the menu. A failure is never colour alone: each line has the word "Failed".
- Given a daily event, when I open the Week tab, then it appears 7 times, one per day, at its time of day in site time.
- Given an event due every 5 minutes, then it appears 50 times, the list says how many more, and the total stays at or under 500 lines.
- Given a hook failed twice yesterday and once today, then yesterday's group shows "Failed 2 times" and today's "Failed 1 time", each with its last error's first line.
- Given no events and no failures, then both halves show their empty text and no table.
- Given the log table is missing, then the left half lists the events and the right half shows the red "Run log unavailable" message.
- Given a user without `manage_options`, when they request `GET /week`, then the answer is `403` and no data.
- Given 10,000 events (large fixture), then the tab renders in ≤ 1.5 s server time with ≤ 5 queries.

**F14 Per-run activity** (v0.2; Mike, 2026-12-25).
- Each logged run also records, as numbers only: how many HTTP requests the hook made (and how many of them failed), how many emails it sent (and how many failed) and how many database queries it ran. The Log tab shows them in the row's detail: "3 HTTP requests (1 failed), 2 emails, 41 queries"; the Log has no new filters. F11's CSV export and `wp performant-cron log` gain the columns `HTTP requests, HTTP failed, Emails, Emails failed, Queries` at the end, so v0.1's columns keep their place.
- **Never stored:** URLs, hosts, email addresses, subjects, bodies or SQL. Only counts, so the log gains no personal data (§13).
- How it is counted: the hook's own opening and closing bookends (F6) read three per-request counters and keep the difference. The counters are plain integers bumped by listeners on WordPress's HTTP and mail hooks and by the difference in `$wpdb->num_queries`; the listeners are added only while a run is being recorded (`DOING_CRON`, `wp cron event run`, a Run now), never on other loads (§6.4). A hook that makes no request, sends no mail and runs no query records zeros. Work done by another process (a loopback request the hook starts) is not counted in this run.
- Storage: five nullable integer columns on `{prefix}perfcron_log`, added by `dbDelta` on upgrade (§14). Existing rows are not touched and show "—" (not zero), so an old row is never mistaken for a quiet one. The retention, the row cap and uninstall do not change.
- **Empty:** a run with no activity shows "No HTTP requests, emails or queries counted" only in the detail view; a row from before v0.2 shows "—". **Error:** if the columns are missing (a failed upgrade), the run is still logged without them, the Log tab shows "—" and the overview's red log notice (F6) names the failed upgrade; counting never stops a run or hides one. **Permission:** the same as the Log (`manage_options`).
- Given a hook that makes two `wp_remote_get` calls, one of which fails, and sends one email, when cron runs it, then its row says 2 HTTP requests (1 failed), 1 email and the number of queries it ran.
- Given two hooks in one cron request, then each row counts only its own work, and the counts of the two add up to the request's total.
- Given a row logged before v0.2, then the detail shows "—" and the CSV cell is empty.
- Given a hook that sends an email to `someone@example.com`, then no column, option, transient or export contains that address.
- Given 20 due hooks, then counting adds no queries and ≤ 1 ms per hook (§10).

**Pro flows:** P-F1 alert rules (event failed N times, queue past-due > N for > M minutes, cron stopped; channels email/Slack/webhook; quiet hours). P-F2 external heartbeat (connect site → token → the Worker pings every N minutes → the dashboard shows uptime of cron → alert when unreachable or slow). P-F3 network view. P-F4 scheduled Action Scheduler retention. P-F5 was log export: free since 2026-12-16 (F11).

## 9. Design

**Components** (product-specific; the shared core supplies settings, licensing, job runner, event log storage, status UI kit, diagnostics export, REST base):

| # | Component | Responsibility |
| --- | --- | --- |
| 1 | `CronReader` | Read the cron array (`_get_cron_array()`), normalise events (hook, args, schedule, next run, key) |
| 2 | `OwnerResolver` | Map hook → callbacks → files → owner (plugin, theme, mu-plugin, core, unknown); core wins when any callback is core's, then plugin, theme or mu-plugin; `also` lists the other owners' labels once each, in callback order; cache per request |
| 3 | `EventActions` | Add, edit, delete, pause/resume, all logged. Add (`POST /events/add`, F10) takes its input through the value class `NewEvent` (`src/NewEvent.php`), which parses and checks it: each refusal is a `400` naming the field in `data.field` (`perfcron_invalid_hook`: empty, over 191 characters, or WP Crontrol's code-running `crontrol_cron_job` / `crontrol_url_cron_job`; `perfcron_invalid_args`: not a JSON array, objects included; `perfcron_invalid_time`: not `Y-m-d H:i` in site time; `perfcron_invalid_schedule`). A hook nothing handles returns `409 perfcron_confirm_required` until `confirmed`; an event WordPress refuses (a duplicate within 10 minutes, a `pre_schedule_event` filter) is `400 perfcron_schedule_refused` with WordPress's message. Success is `201 { status: "added", key }`. Pause keeps the event scheduled and stops its callbacks running during cron (a priority bookend removes them for that request; behaviour pinned by `PauseTest`, §12), so the schedule is never lost: while the plugin is inactive, paused events run as usual, and reactivating it keeps the pauses (#235). Skipped runs are logged as "skipped (paused)" (DECISIONS.md row 27). Pause is for recurring events only: wp-cron.php unschedules a single event before running it, so pausing one returns `400 perfcron_pause_single` (#51). Edit changes only the recurrence and the next run, never the hook or args. Each successful write logs one row: `status` `added`, `deleted`, `edited`, `paused` or `resumed`, `context` `admin` (REST) or `cli`, `duration_ms` 0, the owner as for runs, for an edit `error` holds `old → new`, and for an add the recurrence and first run in site time ("once at 2026-12-20 03:00", "hourly from …"); a failed write returns an error and logs nothing. The cron-time half is `PauseGuard`, called from `TickRecorder`'s bookends |
| 4 | `SafeRunner` | Run a hook in a background loopback request with a signed one-time token, falling back to running it inside the REST request when the loopback fails (F3); never touches the schedule |
| 5 | `TickRecorder` | When `DOING_CRON`: record tick time and per-hook timings via priority bookends; shutdown handler for fatals; under `wp cron event run`, `Cli\ErrorCapture` wraps WP-CLI's logger for the run and keeps the `Error:` message WP-CLI prints for an exception it caught. A hook emptied while it runs (WP Crontrol's pause calls `remove_all_actions()` on it, taking the closing bookend too) is logged once as skipped, not failed (#172) |
| 6 | `RunLog`, `ErrorFormat` | Table access, retention and cap, queries for the UI and CLI; `ErrorFormat` gives a failed run's error one format for every runner (#231) |
| 7 | `Diagnosis` | All F4 checks; each check is a small class returning status, cause, fix |
| 8 | `ActionSchedulerAdapter` | Detect AS; counts, past-due, failed + last log; batched clean-up |
| 9 | `MissedSchedule` | Find and publish missed `future` posts |
| 10 | `StoppedAlert` | Free cron-stopped email with debounce, recovery, test send |
| 10a | `FailureSummary` | Free daily summary of failed events, F12: the daily `perfcron_failure_summary` event reads `RunLog::failed_hooks_since()` (two queries, at most 20 hooks) and sends one plain-text email to F8's address (`StoppedAlert::recipient()`) when the `failure_summary` setting is on and runs failed since the last summary. Its state is `perfcron_summary_state` (autoload off: `window_end`, the last run's `{at, sent, error}`); a failed send logs one `alert` row, which the next summary leaves out, and keeps `window_end`, so the next summary covers both days. Switching the setting on forgets the window: the first summary covers the last 24 hours |
| 11 | `SiteHealthTests` | Register the two Site Health tests (direct, admin requests only, badge "Performance"). "Cron is running" (`perfcron_cron_running`) runs the diagnosis without the spawn test: pass → good, warn or a check that could not run → recommended, fail → critical, each problem with the same cause and fix as the Diagnosis screen. "No past-due actions" (`perfcron_as_past_due`, only when Action Scheduler is loaded): none → good, any → recommended (never critical), with the count and how late the oldest is. Each links to its Cron Manager tab (#130) |
| 12 | `AdminScreens`, `DashboardWidget` | Overview, Events, Week, Action Scheduler, Log, Diagnosis, Settings (one Tools submenu). Parts of a screen live in their own classes: `OverviewScreen` (Overview tab), `LogScreen` (Log tab), `WeekScreen` (Week tab), `ActionSchedulerScreen` (Action Scheduler tab), `DiagnosisScreen` (Diagnosis tab), `MissedScreen` (the missed-posts block), `AddEventForm` (F10's Add event form on the Events tab: an "Add event" button beside the heading opens it above the table, closed by default; hook, arguments, first run in site time and recurrence, Once then every schedule by interval; `assets/add-event.js` sends `POST /events/add`, shows a refusal beside the field `data.field` names, the orphan warning with "Add anyway", and asks `events.js` to reload the list; hidden without JavaScript, as the list is), `SchedulesScreen` (F10's Schedules section on the Settings tab, below the settings form: every registered schedule, server-rendered, with its interval in words, its source and how many events use it; an add form; Remove on custom ones; `assets/schedules.js` adds and removes in place), `AlertOffer` (F8's one-time offer of the alert at the top of the Overview tab; the answer is stored in `perfcron_alert_offer`, `saved` or `declined`, autoload off, read only on our screen). `DashboardWidget` (#174): the "Cron status" widget, only when the `dashboard_widget` setting is on (off by default) and only for `manage_options` (not on the network dashboard). Hooked on `wp_dashboard_setup` in admin, where the capability is checked before the setting is read, so no other admin page reads `perfcron_settings`. It shows `wp performant-cron status`'s record (`StatusReport`, no spawn test, no HTTP): the status as a word and a Dashicon (`yes-alt`, `warning`, `dismiss`) with "Cron ran <time> ago" or "Cron hasn't run yet"; when the status isn't pass, up to three problems' causes, then "and <n> more"; the non-zero overdue, paused and orphaned counts, and Action Scheduler's past-due actions when it is loaded; and an "Open Cron Manager" link. No actions, no auto-refresh |
| 13 | `RestController` | Routes for the screens (list, run, delete, diagnose, clean-up), all `manage_options` + nonce |
| 14 | `Cli` | WP-CLI commands |
| 15 | `Pro\Alerts`, `Pro\Heartbeat`, `Pro\Network`, `Pro\Retention` | Premium-only (stripped from the free build) |
| 16 | `Diagnostics`, `SiteHealthInfo` | **Copy diagnostics** (factory#339): one button on our screen that copies a plain-text block: WordPress, PHP, database and web server versions, our version and settings, active plugins and theme (names and versions only), cron and Action Scheduler state, the last 20 lines of our own log, and the detected problems with their causes. Nothing personal: no emails, no URLs beyond the home URL's scheme and host, no option values that could hold secrets. Works without JavaScript (a textarea to select all) and with a screen reader. On our screen it is `CopyDiagnosticsSection`, at the bottom of the Diagnosis tab, so the block is built only there (#156). In Site Health → Info there is no button of ours: `SiteHealthInfo` adds a "Performant Cron Manager" section (key `performant-cron-manager`) on core's `debug_information` filter, hooked on admin requests only and only for users with `view_site_health_checks`, so core's own "Copy site info to clipboard" includes it. One field per line of the block's Settings, Cron, Action Scheduler and Problems sections (keys `<section>_<label>`, Problems lines `problems_1`, `problems_2`, …), with the same sanitised values; the log rows stay out. Its description links to the Copy diagnostics section (#157). Every error our screens show links there too (#201): the Overview header when amber or red ("Need help? Copy diagnostics and paste them into a support request."), and the error state of the Events, Log and Action Scheduler lists, after "Try again". Ships with v0.1 |
| 17 | `CustomSchedules`, `ScheduleRules` | Custom schedules (F10, #336): stored in `perfcron_schedules` (autoloaded, created by `SiteSetup`, kept with the settings on uninstall when asked), registered on `cron_schedules` without ever replacing a name already there, add and remove with the F10 rules (`ScheduleRules` holds the name, label and interval checks and the 60 to 31,536,000 limits). REST: `GET /schedules` (every schedule with `source` core, other or ours and `in_use`), `POST /schedules` (name `^[a-z0-9_]{1,64}$`, label 1–100 characters, interval 60 to 31,536,000 seconds; 201, 400 `perfcron_schedule_invalid`, 409 `perfcron_schedule_exists`), `POST /schedules/delete` (200, 404 `perfcron_schedule_not_found`, 409 `perfcron_schedule_in_use` with up to 20 events and the total). Schedule changes are not run-log rows |
| 18 | `CsvExport`, `CsvEventRows`, `CsvWriter` | CSV export of the Events list and the Log (F11). `CsvExport`: the `admin_post_perfcron_export` endpoint (`what=log` or `what=events`) and the streaming in batches of 500, reading the Log through `Cli\LogRows` and the events through `Cli\EventRows`, so a filter gives the same rows as WP-CLI and the Log tab; it calls `RunLog::last_runs()` once per events batch. `CsvEventRows`: the Events columns and the cells for one event, given its last run. `CsvWriter`: one row to the stream with the formula guard |
| 19 | `WeekView` | v0.2, F13: the Week tab and `GET /week`. Builds the coming-week list from `CronReader` (recurring events expanded by their interval, 50 per hook, 500 in all, in site time) and the last-seven-days failures from one grouped `RunLog` query; marks paused and overdue events; handles a missing log table by returning the events and an `error` for the log half |
| 20 | `RunActivity` | v0.2, F14: three request-local counters (HTTP requests and failures, emails and failures, `$wpdb->num_queries`), their listeners (added only while `TickRecorder` is recording) and the per-hook difference handed to `RunLog`'s batched insert. Stores counts only, never URLs, addresses or SQL |

Hosted service (Pro): **Heartbeat Worker** on Cloudflare (cron trigger every minute; D1 or KV for site list and last results; sends alerts). Its own repo and spec section. It is the only server-side part and stays within "no servers to run".

**Data:**
- Table `{prefix}perfcron_log`: `id` BIGINT PK, `run_id` CHAR(16), `hook` VARCHAR(191), `owner` VARCHAR(191), `started_at` DATETIME (UTC), `duration_ms` INT, `peak_mem_kb` INT, `status` ENUM-like VARCHAR(16), `error` TEXT NULL, `context` VARCHAR(24) (cron|run_now_loopback|run_now_inline|missed_publish|cli|admin|as_cleanup). Indexes: (`started_at`), (`hook`, `started_at`), (`status`, `started_at`).
- **v0.2 (F14):** five nullable columns on that table: `http_count`, `http_failed`, `mail_count`, `mail_failed` (SMALLINT UNSIGNED) and `query_count` (INT UNSIGNED), NULL for rows logged before v0.2. No new index. `perfcron_db_version` goes up by one; the migration only adds columns.
- Options (autoload off except the tiny status options): `perfcron_settings`, `perfcron_last_tick` (autoload on: it's read on admin loads), `perfcron_alert_state` (autoload on: F8's outage state, `pending|sent|failed` with when, the last real and test delivery result, plus a copy of `stopped_alert` and `stopped_after_hours` so admin loads never read `perfcron_settings`), `perfcron_dashboard_widget` (autoload on: a copy of the `dashboard_widget` setting, `1` or `0`, so the Dashboard never reads `perfcron_settings`), `perfcron_paused_hooks` (hook + args hash), `perfcron_alert_offer` (F8's offer answered: `saved` or `declined`), `perfcron_summary_state` (F12's window end and last result; removed on uninstall even when data is kept), `perfcron_db_version`.
- Our own scheduled events: `perfcron_prune_log` (daily), `perfcron_check_stopped` (hourly), `perfcron_failure_summary` (daily; runs and returns at once while F12's setting is off).

**REST** (namespace `performant-cron/v1`, all `manage_options` (network: `manage_network_options`), nonce, JSON schema validation): `GET /events` (paged; `total` and `pages` in the body and as `X-WP-Total`/`X-WP-TotalPages` headers; each row's `owner` is `{type, slug, label, also}`, `also` the other owners' labels), `POST /events/run`, `POST /events/delete` `{key, confirmed?}`, `POST /events/delete-many` `{keys (1–100, unique), confirmed?}` (F10 bulk delete, #340: each key goes through the same path as `POST /events/delete` and logs one `deleted` row; a core-owned key without `confirmed` answers `409 perfcron_confirm_required` with `data.core`, the hooks, and deletes nothing; otherwise `200 {deleted: [key…], failed: [{key, code, message}]}`, a stale key in `failed` while the others still go), `POST /events/pause` `{key, paused, confirmed?}`, `POST /events/edit` `{key, schedule, timestamp, confirmed?}` (`key` is `GET /events`' `timestamp:hook:signature`; when its time has moved (WordPress reschedules a repeating event after a skipped run) the event is found by hook and args if exactly one matches, and every action's answer carries the current `key` (#457); `404 perfcron_event_not_found` when it is gone or ambiguous; `409 perfcron_confirm_required` for core-owned events without `confirmed`, as `POST /events/run`), `GET /as/summary`, `GET /as/actions` (`status` past-due or failed, exact `group` and `hook`, paged; rows plus `total`), `POST /as/cleanup`, `POST /diagnose`, `GET /log` (each row also has `owner_label` and `context_label`, F6), `GET /missed` (one page of 50 missed posts, oldest first, and the total), `POST /missed/publish` (`ids`, 1–50; returns `published` and `skipped` with a reason), `POST /alerts/test`.

**REST (v0.2):** `GET /week` (F13): `{ upcoming: [{ day, events: [{ hook, owner, recurrence, timestamp, paused, overdue }], more }], failures: [{ day, hooks: [{ hook, owner, count, last_error, last_at }] }], log_error }`, with the same permission and nonce rules as the other routes. `GET /log` rows and F11's export carry the five F14 counts (`null` for old rows).

**WP-CLI** (`Cli`, in `src/Cli/`; registered only when WP-CLI runs, so it costs web requests nothing). The commands are read-only, make no HTTP request (except `diagnose`'s spawn test, below), follow WP-CLI's own conventions (`--format=table|csv|json|yaml`, `--fields`, `--field`, enumerated options validated by WP-CLI) and reuse the screen's logic: `CronReader::matching()` gives the Events screen and the CLI the same owner, status, filters and order, and the dates and relative phrases match the screen (site timezone). They first call `wp_raise_memory_limit( 'admin' )` and read events one at a time (`CronReader::each()`), so a large site at PHP's usual 128 MB CLI limit can run them (#228).
- `wp performant-cron status`: one record: `status` (worst of the checks: pass, warn, fail, error), `last_tick` (site time, or `never`), `last_tick_relative`, `last_tick_age` (seconds, empty if never), `disable_wp_cron`, `alternate_wp_cron`, `events`, `overdue`, `paused`, `orphaned`, `next_event` (the next event still to come), `run_log` (`ok` or `missing`) and `problems` (ids of checks that didn't pass). The status comes from `Diagnosis::for_site( false )`: every F4 check except the loopback spawn test, which takes up to 10 s and belongs to the full diagnosis (`diagnose`). A missing run-log table is a `warn` problem with the fix (§6.7). Each problem is printed to STDERR as a warning with its cause and fix, so `--format=json` stays clean. **Exit codes**, so it can drive a monitor (`wp performant-cron status --quiet; [ $? -eq 1 ] && notify`): `0` checked (`pass`, `warn` or `error`); `1` checked, status `fail` (like `wp core verify-checksums`); `2` could not check: a PHP fatal error during the command, out of memory included, prints `Error: Could not check cron: <message>` to STDERR (#228). Table and CSV show booleans as yes/no.
- `wp performant-cron events [--status=<scheduled|overdue|paused|orphaned>] [--owner=<plugin|theme|mu-plugin|core|unknown|orphaned>] [--search=<text>]` (hook or owner label): every matching event, soonest first, no paging (the shell pages). Default fields `hook, owner, status, next_run, next_run_relative, recurrence, args`; also `owner_type, owner_slug, timestamp, schedule, interval, key`. `recurrence` is the schedule name or `Non-repeating` (WP-CLI's `wp cron event list` wording). `--format=count` too (counts without building rows). Exits 0 (an empty list is not an error), or 2 as `status` when it could not read the events.
- `wp performant-cron log [--hook=<hook>] [--status=<ok|failed|no_handler|skipped|added|deleted|edited|paused|resumed>] [--limit=<n>]`: the run log, newest first, read through `RunLog::query()` as `GET /log` and the Log tab are, so the same filters give the same rows (`--hook` is the exact hook, as the Log tab's filter). `--limit` defaults to 50 (the Log tab's and `GET /log`'s page size), `0` prints every matching row; `--format=count` always counts every matching row. Default fields `started_at, hook, owner, status, duration_ms, peak_mem_kb, context, error, http_requests, http_failed, emails, emails_failed, queries` (the five counts are `null` for a row from before v0.2, an empty CSV cell); also `id, run_id, started_at_utc`. `started_at` is site time as `events`' `next_run`; `started_at_utc` is the stored value; `owner` is the Log tab's label. Table and CSV show an error's first line; JSON and YAML keep it whole. An empty log is no rows and exit 0 (`count` prints `0`). When the log can't be read, it exits 1 through `WP_CLI::error()` with "Run log unavailable: table missing." (or "Couldn't read the run log." when the table exists) and the fix, so a script never reads a missing table as an empty log (§6.7).
- `wp performant-cron diagnose`: the full F4 diagnosis, the loopback spawn test included: `Diagnosis::for_site( true )->run()`, the same call as the Diagnosis screen and `POST /diagnose`, so the checks, the `perfcron_diagnosis_checks` filter and the order are the same. One record per check: default fields `id, label, status, cause, fix`; also `details` (JSON text in table and CSV, an object in JSON and YAML); `--format=table|csv|json|yaml|count`, `--fields`, `--field`. Its one HTTP request is the spawn test's POST to the site's own `wp-cron.php` (it starts a normal cron run, as core's spawn does; nothing leaves the site, §6.6); within F4's 10 s. Each check that didn't pass is printed to STDERR as a warning with its cause and fix (an `error` has no fix), so `--format=json` stays clean; with none and the table format, `Success: No problems found.` **Exit codes** as `status`: `0` (`pass`, `warn` or `error`), `1` when the worst result is `fail`, `2` could not check. No capability check (WP-CLI runs as the server user).

**Actions/filters for developers:** `perfcron_owner_resolved` (filter the owner label), `perfcron_overdue_grace` (seconds past due before an event shows as overdue; default 600), `perfcron_diagnosis_checks` (add checks), `perfcron_event_failed` (action, for custom alerting), `perfcron_tick_recorded` (action, with the tick time).

**Admin UI:** one submenu under Tools ("Cron Manager"); no top-level menu, no dashboard notices, no admin-bar items, and the Dashboard widget only when the user turns it on. Every list has empty, loading and error states. Accessible (keyboard, labels, contrast; axe-core clean).

## 10. Performance budget

| Context | Budget | Measured by |
| --- | --- | --- |
| Front-end page load, active vs inactive | +0 queries; time difference within noise (≤ 2 ms median over 50 requests); during a cron outage, at most one option write per hour and one send per outage, after the response (F8) | CI perf job (QUALITY.md §5) |
| Any admin page except ours | +0 queries (except the autoloaded status option); during a cron outage, at most one option write per hour (F8) | CI perf job |
| Cron request with 20 due hooks | ≤ +5 ms and ≤ +3 queries per hook (log insert batched at shutdown) | PHPUnit timing test on the fixture |
| Overview screen, large fixture | ≤ 25 queries, ≤ 1.5 s | Playwright + Query Monitor-style counter |
| AS clean-up | batches of 500, ≤ 1 s each | PHPUnit on 200k-row fixture (nightly) |
| Week tab (v0.2, F13), large fixture | ≤ 5 queries, ≤ 1.5 s; +0 queries on any other screen | Playwright + query counter on the 10,000-event fixture |
| Per-run activity (v0.2, F14), cron request with 20 due hooks | ≤ +1 ms per hook and +0 queries over F6's budget (the counts ride in the same batched insert); no listener registered outside a recorded run | PHPUnit timing test on the fixture; CI perf job on front-end and admin loads |

## 11. Compatibility

- PHP 8.0+ · WordPress 6.8+ (DECISIONS.md row 29) · tested up to current. CI matrix from `research/wp-env-matrix.json`: 8.0/6.8, 8.3/latest, 8.5/trunk.
- Runs alongside: WooCommerce (Action Scheduler), WP Crontrol (both active must not conflict or double-record; pinned by `tests/e2e/crontrol.spec.ts`, #172), Query Monitor, LiteSpeed Cache, WP Mail SMTP, Wordfence (loopback rules), Jetpack, Elementor, Yoast.
- Server cron setups: `DISABLE_WP_CRON` with system cron, Cloudflare in front of the site, HTTP basic auth staging, ALTERNATE_WP_CRON.
- Multisite: per-site screens in the free version; network view in Pro; network activation supported.

## 12. Tests that prove it

| Pain / flow | Test | Passes when |
| --- | --- | --- |
| P1 / F3 | PHPUnit `SafeRunnerTest::test_run_now_keeps_schedule` + Playwright `run-now.spec` | The next-run timestamp is unchanged; no duplicate event in the cron array; the log has the run |
| P2 | Org pain suite: `no-nags.spec`, `no-outbound.spec` | No admin notices outside our screen; zero outbound HTTP with defaults |
| P3 / F2 | PHPUnit fixtures for a plugin, theme, mu-plugin, closure and orphaned hook | Each owner label is correct; closures don't fatal |
| P4 / F5 | PHPUnit with Action Scheduler installed (WooCommerce in wp-env) | Past-due and failed counts match the fixture; clean-up removes exactly the right rows in batches |
| P5 / F4 | Playwright with a mocked loopback failure, HTTP auth and DISABLE_WP_CRON | Each scenario names the correct cause |
| P6 / F7 | PHPUnit: missed future posts across post types | All detected; publish-now fires `transition_post_status` |
| P7 / F6 | Upgrade test from every released version; drop the table and load the screen | The table exists after upgrade; a missing table shows "Repair", and repair works |
| P8 / F9 | Org lifecycle suite on all matrix entries | debug.log clean through activate → use → deactivate → uninstall; nothing left in options or tables |
| P9 | Org suite `textdomain.spec` | No `_load_textdomain_just_in_time` notices |
| P11 | CI perf job | Budgets in §10 hold |
| P12 | PHPUnit delete with args: none, scalar, nested array, object-like | Each is deleted exactly |
| Pause (`EventActions`) | PHPUnit `PauseTest`: paused recurring hook with callbacks at priorities 1, 10 and 99; the same hook fired outside cron; unpause mid-request; two events on one hook with different args, one paused | During cron no callback of the paused event runs at any priority and one "skipped (paused)" row is logged; outside cron the hook runs normally; after unpause the next cron run executes it; the unpaused sibling event still runs; the schedule is unchanged in every case |
| F3 fallback | PHPUnit + Playwright `run-now.spec` with loopback blocked (`pre_http_request` returns an error) | The hook runs inline, the log says `run_now_inline`, next run unchanged |
| F8 | PHPUnit with a stale `perfcron_last_tick` on front-end and admin loads; perf job on front-end and admin pages | Exactly one alert per outage, sent after the response on any server; +0 queries on front-end and other admin pages while cron is healthy, at most one option write per hour during an outage |
| F13 (v0.2) | PHPUnit `WeekViewTest` with a daily, a 5-minute, a paused and an overdue event, failures over 7 days and a missing log table; Playwright `week.spec` (empty, loaded, log-error and 403 states); DST-change timezone case | Daily event 7 times, 5-minute event 50 times with "more", 500 lines at most, failures grouped per day and hook, left half survives a missing table, non-admin gets 403, axe-core clean |
| F14 (v0.2) | PHPUnit `RunActivityTest`: hooks making failing and passing `wp_remote_get`, sending mail and running queries; two hooks in one request; an old row; the upgrade from the last v0.1 table; privacy check that no stored value contains a URL, host, address or SQL | Counts per hook are right and sum to the request's; old rows show "—"; the upgrade adds only columns and keeps every row; nothing identifying is stored; no listener exists on a non-cron load; CSV and `wp performant-cron log` carry the five columns last |

Edge cases to test: events with identical hooks and different arguments; events scheduled in the past by a deactivated plugin; a cron array of 10,000 events; site timezone with DST change; `DISABLE_WP_CRON` with a working server cron (must show green); WP Crontrol active at the same time.

## 13. Privacy, security and outside connections

- **Nothing leaves the site.** Email alerts go through the site's own `wp_mail`.
- **Pro heartbeat** (opt-in, Pro only): the site registers its URL and a random token with the Heartbeat Worker. The Worker requests `https://site/wp-cron.php?doing_wp_cron` and stores response time and status. **This also runs cron** (it acts as an outside cron trigger), which helps low-traffic sites; the readme says so plainly. No content, user or order data. Readme section "External services" describes it, with links to terms and privacy.
- **No telemetry, not even opt-in** (factory#339): no error reporting, no usage analytics, no consent switch. The Pro heartbeat above is the only outside call, and only in Pro. Support asks for the **Copy diagnostics** block (§9, component 16); the contact form and the readme say "paste your diagnostics".
- Security: every REST route `manage_options` (network: `manage_network_options`) with nonce; Run now uses a signed one-time token on the loopback; no PHP-code events (§6).

## 14. Install, upgrade, deactivate, uninstall

- Activate: create the table (dbDelta), verify it, set `perfcron_db_version`, schedule our two events (`Core\Lifecycle\SiteSetup`, one idempotent per-site setup). A network activation does this on every site unless the network is large (`wp_is_large_network( 'sites' )`); a site created later gets it on `wp_initialize_site` (priority 11) while the plugin is network-active; a site that missed it (a large network) gets it on its first cron request or first load of our screen, never on other loads. Report failures on our screen, never as a fatal: a failed table creation is kept as `perfcron_log_failure` with `during: activate` (F6), and activation still completes and schedules our events.
- Upgrade: migrations keyed on `perfcron_db_version`, idempotent, tested from every released version.
- v0.2 upgrade: adds F14's five columns with `dbDelta`; it changes no existing row or column, and uninstall is unchanged (it drops the whole table). The upgrade test starts from the last v0.1 table with rows in it.
- Deactivate: unschedule our events; keep data. While the plugin is inactive, paused events run as usual, because pausing never removed them from the schedule; reactivating it keeps the pauses (#235).
- Uninstall: drop the table; delete options, transients and our events. With "keep data on uninstall" ticked, keep the log and settings.

## 15. Open questions

1. Alert email provider for the Pro heartbeat: chosen when Pro work starts (DECISIONS.md row 28).
2. **Pro price:** tracked in the factory (factory#46), not here. Decides: Mike, near launch.
3. Free emails (cron stopped, daily summary of failed events): off until the owner switches them on, offered once on the Overview tab (DECISIONS.md row 115, which replaces row 26).
4. Paused runs are logged as "skipped (paused)" (DECISIONS.md row 27).
5. **Search volumes** for "cron manager", "wp cron not working" and "missed schedule" are unknown (not measured). Decides: check in a keyword tool or Search Console before the readme is final (research agent).
6. **WP-CLI command name** `wp performant-cron`: resolved 2026-12-16: no clash found. Nothing else registers `performant-cron`, or a top-level `performant` command with `cron` under it. Sources, all checked 2026-12-16:
   - WordPress.org plugin API, `query_plugins` with `search=performant-cron` (18 results) and `search=performant` (150 results): only `performant-translations`, `performant-transients` and `twoo-performant` have "performant" in the slug, and none of the three calls `WP_CLI::add_command`. This was checked in their current zips from downloads.wordpress.org.
   - WP-CLI package index: the index's source list, [`wp-cli/package-index` `repositories.txt`](https://github.com/wp-cli/package-index/blob/master/repositories.txt) (54 packages). None has "performant" or "cron" in its name. `wp package browse` and wp-cli.org were not reachable from the build sandbox.
   - GitHub code search: `"add_command( 'performant-cron'"` and `"performant-cron" add_command` each found 1 file (this plugin's `src/Cli/Cli.php`). `"add_command('performant-cron'"`, `"add_command( 'performant'"` and `"add_command('performant'"` found 0. `add_command "performant"` found 121 files. In the PHP files among them, the only command with "performant" in its name is our sibling plugin's `wp performant-log`, which is a different top-level command.
   - WP-CLI's bundled commands (`wp help` on the dev stack): no command other than ours starts with `performant`.
7. Re-check all competitor figures before the WordPress.org submission (research agent).
8. If the directory's name-similarity check objects to "Performant Cron Manager" (vs Advanced Cron Manager), fall back to **Performant Cron Monitor** (`performant-cron-monitor`, free on WordPress.org 2026-12-06). Decides: the lead or Mike, at submission.
9. **F14 counting hooks (v0.2):** which WordPress hook sees every HTTP request, including one answered by a filter and one that errors before sending, is not stated in this spec and not verified. Decides: the developer, by a test that covers both cases, before F14 is built; if no one hook sees both, the spec says which requests are counted. **Answered (#418):** no one hook sees both, two do between them, so every request is counted. `http_api_debug` fires for every request WordPress sends and for one it refuses before sending (an invalid or blocked URL); a request a `pre_http_request` filter answers returns before it and is counted by a last-priority `pre_http_request` listener that sees a non-false value. A `WP_Error` result is a failed request; a 4xx or 5xx is an answer. `RunActivityTest` covers all four cases.
10. **F14 and `wp cron event run`:** whether the CLI runner's own hooks add requests or queries to the first hook's counts is unknown. Decides: the developer, by measuring on the dev stack. **Answered (#418):** they don't. The snapshot is taken in the hook's opening bookend, after the runner has unscheduled or rescheduled the event, so `wp cron event run` of two hooks nothing handles stored five zeros for each on the dev stack, as a cron request did.
11. **Week view length:** 50 occurrences per hook and 500 lines in all are chosen limits, not measured against real sites. Decides: Mike, after dogfooding.

## 16. Sources

All checked 2026-12-06.

- Competitor data: WordPress.org plugin API, `plugin_information` for each slug in §4 (installs, last updated, rating, tags); the plugin pages linked in §4.
- Category figures and method: [`research/performant-cron-manager.md`](https://github.com/Performant-Web/factory/blob/main/research/performant-cron-manager.md), [`research/METHOD.md`](https://github.com/Performant-Web/factory/blob/main/research/METHOD.md).
- Pain evidence: the WordPress.org review and support threads linked in §3.
- Version floors: [`research/PRODUCTION_PROFILE.md`](https://github.com/Performant-Web/factory/blob/main/research/PRODUCTION_PROFILE.md) (WordPress.org stats API).
