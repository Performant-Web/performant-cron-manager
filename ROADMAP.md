# ROADMAP: Performant Cron Manager

Each item links to its SPEC flow. An item moves to Now only when the one before it has shipped and its tests are green on the full matrix.

## Now: v0.1 (the factory pilot, free only, dogfooded on our own sites; about 2–3 weeks, because it also builds the factory)

1. Repo scaffold from the factory template: wp-env, CI matrix, PHPCS, PHPStan, Plugin Check, PHPUnit, Playwright, org pain suite (QUALITY.md §3).
2. Shared core v0.1 inside the repo (settings, REST base, admin UI kit, run log storage, diagnostics export). Extract it to the core package only after the second plugin needs it (CORE.md, Packaging).
3. F2 events list + owner resolution (P3).
4. F3 safe run now (P1).
5. F6 tick recorder + run log + retention (P7, P11).
6. F1 overview + F4 diagnosis (P5).
7. F9 lifecycle and uninstall (P8).
8. Copy diagnostics button (SPEC §9 component 16, factory#339): the support channel, since nothing leaves the site. Cheap; ships with v0.1.

## Now: v0.2 (the *later* list from SPEC.md, free only; Mike, 2026-12-25)

v0.2 issues do not wait for a release or for the Next list. Build order, after the v0.1 milestones above (F6 and the Log are what both features build on):

1. F14 per-run activity: the log columns and their migration, `RunActivity` counters and listeners, then the Log tab detail, CSV and WP-CLI columns. First, because it changes the table.
2. F13 week view: `WeekView` and `GET /week`, then the Week tab with its empty, error and permission states.

Each item has its tests (SPEC §12) and its §10 budget line before it is done.

## Next (v0.3–v0.5: public free release on wordpress.org)

1. F5 Action Scheduler view and clean-up (P4).
2. F7 missed schedule (P6).
3. F8 free cron-stopped email (core value).
4. Site Health tests; WP-CLI commands.
5. Parity with WP Crontrol's free version (Mike, 2026-12-16, factory#486): F6's 30 days / 10,000 rows, F10 add events, custom schedules and bulk delete, F11 CSV export, F12 the daily summary of failed events.
6. readme.txt, screenshots, FAQ from `research/performant-cron-manager.md`; submit to wordpress.org.
7. Content and a free "Is my WP-Cron running?" tool on performantweb.com (validation runs in parallel; not yet scheduled, DECISIONS.md row 20).

## Later: Pro

Pro is built in the private repo `performant-cron-manager-pro`. Its plans live in the factory (`research/performant-cron-manager.md`, factory#46). Hooks Pro needs from the free plugin are added here, as items in Now or Next, when Pro work starts.

## Not doing

- PHP-code cron events (security).
- Troubleshooting mode (breaks sites).
- AI features (STANDARDS.md §1; P2).
- Editing other plugins' Action Scheduler rows.
- Our own cron runner replacing WordPress's.
