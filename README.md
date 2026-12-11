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
- for an issue: put an `env:` line in the issue body, such as `env: DEV_IMAGE_TAG=newest`, then run `bin/dev up --issue 123` (needs the GitHub CLI).

`bin/dev config` shows the settings `bin/dev up` would use. Only the keys in `.dev.env` are read.
