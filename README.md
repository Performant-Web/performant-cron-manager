# Performant Cron Manager

See, run, pause and log every WP-Cron and Action Scheduler job, with an alert when cron stops.

WordPress does its scheduled work (publishing scheduled posts, sending emails, syncing stock, cleaning up) through WP-Cron and, on WooCommerce and many other plugins, Action Scheduler. When that work stops, nothing tells you: posts show "Missed schedule", emails don't go out, queues pile up. We built Cron Manager to show you every scheduled task with the plugin it belongs to, say why cron stopped and how to fix it, and email you when it does.

## Features

What is in the plugin today:

- **Every WP-Cron event on one screen** (Tools → Cron Manager): hook, owner, recurrence, next run (relative and in your site's timezone), arguments and status (scheduled, overdue or orphaned). Filter by owner and status, search by hook.
- **The owner of each event**: the plugin, theme, mu-plugin or WordPress core whose code handles it, or "orphaned" when nothing handles it any more.
- **A run log**: each hook that runs during a cron request, with its start time, duration, peak memory and any error with file and line. Filter by hook and status. It keeps 7 days and at most 5,000 rows, so it never grows without bound.
- **A diagnosis that names the cause**: in Site Health, the stopped email and `wp performant-cron status`, it checks `DISABLE_WP_CRON` without a server cron, `ALTERNATE_WP_CRON` and when cron last ran, and gives the fix for each problem. A fuller diagnosis, which also tests the site calling its own `wp-cron.php` and recognises HTTP authentication, a firewall or security plugin, and Cloudflare, is available to developers through the plugin's REST API (`POST /wp-json/performant-cron/v1/diagnose`); it has no button on the screen yet.
- **An email when cron stops**: one plain-text email to the site admin (or the address you set) with the likely cause and its fix. It goes out on the next visit to your site, front end or admin, after cron has been stopped for 2 hours (1–24, configurable), once the visitor has the page. One more goes out when tasks run again. On by default, with a setting to turn it off.
- **Site Health tests** in Tools → Site Health: "Cron is running" and, when Action Scheduler is present, "No past-due actions", with the cause and fix of any problem.
- **WP-CLI**: `wp performant-cron status` (is cron running, when it last ran, event counts, problems with their fix; exit codes for a monitor: 0 checked and cron is running, 1 cron has stopped, 2 could not check, such as out of memory; `wp performant-cron status --quiet; [ $? -eq 1 ] && notify`) and `wp performant-cron events` (every event with its owner and status; filter by status, owner or hook).

No AI, no telemetry: nothing leaves your site. No notices outside the plugin's own screens.

## FAQ

### "Action Scheduler: past-due actions found"

Action Scheduler (used by WooCommerce and many other plugins) shows this notice on its Scheduled Actions screen when actions that should already have run are still waiting. Usually WP-Cron isn't running, or one action keeps failing and holds up the queue. Cron Manager's "No past-due actions" Site Health test tells you how many are waiting and how long the oldest has waited. Its "Cron is running" test checks the most common cause, since Action Scheduler runs on WP-Cron. Read the full guide: [how to fix past-due Action Scheduler actions](https://performantweb.com/guides/past-due-actions).

### "There was a problem spawning a call to the WP-Cron system on your site"

WordPress starts cron by having the site call its own `wp-cron.php`, and this message means that call failed. The usual causes are HTTP authentication on the site, a firewall, security plugin or Cloudflare rule blocking the request, or a host that blocks loopback requests. Cron Manager's "Cron is running" Site Health test tells you whether cron is actually running and when it last ran. Its REST diagnosis (see Features) makes the same call to `wp-cron.php` and names which of these causes it is, with the fix, often a server cron. Read the full guide: [why WP-Cron isn't running and how to fix it](https://performantweb.com/guides/wp-cron-not-running).

### "Missed schedule" on scheduled posts

A post shows "Missed schedule" when the cron event that should have published it didn't run on time, almost always because WP-Cron isn't running. Cron Manager doesn't publish missed posts yet. Today it shows each scheduled post's `publish_future_post` event as overdue on the events screen, tells you why cron isn't running and emails you when it stops. Read the full guide: [how to fix "Missed schedule" posts](https://performantweb.com/guides/missed-schedule).

### How does WordPress cron work?

WP-Cron isn't a real server cron: WordPress checks for due tasks when someone visits the site, then runs them in a background request to `wp-cron.php`. So on a quiet site tasks run late, and if that background request is blocked they don't run at all. A server cron that calls `wp-cron.php` every few minutes makes it reliable. Read the full guide: [WordPress cron explained](https://performantweb.com/guides/wordpress-cron-explained).

## Install

The plugin is not on WordPress.org yet, so build it from source. You need Git, Node.js (for `npm`), `rsync` and `zip`:

```bash
git clone https://github.com/Performant-Web/performant-cron-manager.git
cd performant-cron-manager
npm run dist                 # copies the files that ship to dist/performant-cron-manager/
cd dist && zip -r performant-cron-manager.zip performant-cron-manager
```

Upload `dist/performant-cron-manager.zip` in Plugins → Add New Plugin → Upload Plugin, then activate it. It needs WordPress 6.8 or later and PHP 8.0 or later. The screen is in Tools → Cron Manager.

## Links

- [Performant Cron Manager on performantweb.com](https://performantweb.com/plugins/cron-manager): the plugin page.
- By [Performant](https://performantweb.com/).

## Developing

Everything runs in Docker, in the same image CI uses ([`ghcr.io/performant-web/cm-dev`](https://github.com/Performant-Web/performant-cron-manager/pkgs/container/cm-dev)): WordPress, WP-CLI, the WordPress test suite, PHPCS, PHPStan, PHPUnit, Node tools and Playwright. You need Docker and nothing else: no Composer or npm install.

```bash
bin/dev up          # start, install WordPress, activate the plugin; prints http://localhost:8888 (admin / password)
bin/dev wp cron event list
bin/dev logs        # follow wp-content/debug.log
bin/dev shell       # a shell in the plugin folder, inside the stack
bin/dev shell vendor/bin/phpunit
bin/dev reset       # start over with a fresh site
bin/dev down        # stop
```

Your checkout is the plugin: edit files as usual and reload the page. The database lives in memory, so `bin/dev down` and `bin/dev reset` start from a clean site.

**Versions.** `.dev.env` holds the defaults: the most common setup in [SPEC.md](SPEC.md) (PHP 8.3, the latest WordPress). To use another one:

- for one run: `bin/dev up DEV_IMAGE_TAG=oldest-supported` (PHP 8.0, WordPress 6.8) or `DEV_IMAGE_TAG=newest` (PHP 8.5, WordPress trunk);
- for an issue: put an `env:` line in the issue body, such as `env: DEV_IMAGE_TAG=newest`, then run `bin/dev up --issue 123` (needs the GitHub CLI);
- another database: `bin/dev up DB_IMAGE=mysql:8.0` (the default is `mariadb:10.11`, the most common; `mysql:5.7`, `mysql:8.4` and `mariadb:11.4` work too).

Each setup runs an exact image, pinned in `docker/dev/pins.env`, so your stack and CI run the same bytes; a new image arrives as a PR that changes the pin. The versions behind each setup are in `docker/dev/setups.json`.

`bin/dev config` shows the settings `bin/dev up` would use. Only the keys in `.dev.env` are read. If `gh` can't read the issue, `--issue` says so and uses the defaults.

**Looking inside the site.** [Query Monitor](https://wordpress.org/plugins/query-monitor/) is active on the dev site (only there; `QUERY_MONITOR=off` turns it off), and WP-CLI has `wp profile` and `wp doctor`:

```bash
bin/dev wp profile stage            # where a request's time goes
bin/dev wp profile hook --all --spotlight
bin/dev wp doctor check --all       # autoload size, cron health, common problems
```

**Checking your work.** `bin/check` runs the checks on the running stack (it starts it if needed) and prints one line per check:

```bash
bin/check           # --fast: the files you changed against origin/main, committed or not
bin/check --full    # everything, as CI runs it
```

- `--fast` (about 30 s): PHPCS and PHPStan on the changed files, PHPUnit for the changed classes (the whole suite when a file has no test of its own), and one Playwright spec when admin screen files change.
- `--full`: PHPCS, PHPStan, PHPUnit single site and multisite, the query budget, Plugin Check on the distributable (as CI's `plugin-check` job runs it: errors fail, warnings count), and every Playwright spec.
- Both end with the debug.log check: no notice, warning or deprecation from our files during the run.

CI runs `bin/check --full` in the same image on every pull request (`dev-check`), and every night on each setup and on MySQL 8.0, MySQL 5.7 and MariaDB 11.4 (`dev-nightly`). A failing night opens an issue with an `env:` line, so `bin/dev up --issue N` reproduces it.

The full output of each check is in `.check-logs/`, with Playwright's traces and videos when a spec fails. The exit code is non-zero if anything failed. Playwright runs inside the stack, with Chromium's sandbox on; the Playwright specs use the dev site, so they add and remove their own test events there.

## Contributing

Issues and pull requests are welcome. Please open an issue first for anything larger than a small fix, so we can agree on the approach. Issues and pull requests from outside the team get the `triage` label, and the team reads them before anything else happens. What the plugin should do is in [`SPEC.md`](SPEC.md), what comes next in [`ROADMAP.md`](ROADMAP.md), and how we work in [`AGENTS.md`](AGENTS.md), which applies to people as much as to agents. Factory-wide standards live in [Performant-Web/factory](https://github.com/Performant-Web/factory). Before opening a pull request, run `bin/check --full` (see Developing).

## Security

Please don't report security problems in a public issue. Use GitHub's private vulnerability reporting: [open a private security advisory](https://github.com/Performant-Web/performant-cron-manager/security/advisories/new). [`SECURITY.md`](SECURITY.md) says what to include and what happens next.

## Licence

GPLv2 or later, like WordPress. See [the GNU General Public License v2](https://www.gnu.org/licenses/gpl-2.0.html).
