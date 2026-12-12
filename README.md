# Performant Cron Manager

See, run, pause and log every WP-Cron and Action Scheduler job, with an alert when cron stops.

WordPress.org slug: `performant-cron-manager`. Built by the Performant plugin factory: the product spec is in [`SPEC.md`](SPEC.md), the plan in [`ROADMAP.md`](ROADMAP.md), and the rules agents follow in [`CLAUDE.md`](CLAUDE.md). Factory-wide standards, risk tiers and decisions live in [Performant-Web/factory](https://github.com/Performant-Web/factory).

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
