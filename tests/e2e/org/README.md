# Org pain suite

The shared end-to-end tests every Performant plugin runs. They encode the factory's trust rules (STANDARDS.md §1) and the most common failure patterns from wordpress.org reviews. The full list, with what each test does and when it fails, is in the factory's [QUALITY.md §3](https://github.com/Performant-Web/factory/blob/main/QUALITY.md).

| Spec | Checks |
| --- | --- |
| `lifecycle.spec.ts` | activate → every screen → main flow → deactivate → uninstall with a clean `debug.log` and nothing left behind (QUALITY §3.1) |
| `no-nags.spec.ts` | no notices from us outside our own screens |
| `menus.spec.ts` | only the menu entries SPEC §9 declares (one Tools submenu) |
| `no-outbound.spec.ts` | no request of ours to any host but the site itself, on every screen and main flow with default settings |
| `consent.spec.ts` | nothing sent before opt-in or after opt-out |
| `security.spec.ts` | every REST route and AJAX action refuses anonymous users, subscribers and missing nonces |
| `textdomain.spec.ts` | no early text-domain loading notices; strings translatable |
| `autoload.spec.ts` | autoloaded options grow by at most 2 KB |
| `frontend-zero.spec.ts` | no added front-end queries or time beyond SPEC §10 |
| `a11y.spec.ts` | axe-core: no serious or critical violations on our screens |
| `upgrade.spec.ts` | upgrading from every released version keeps data and settings |

The specs land here as the screens and flows they test are built (ROADMAP *Now*). This folder is copied from the pilot into the shared template in factory PLAN Phase 6; until then, edit it here.

Run it with the rest of the e2e suite: `npx playwright test` (or only this folder: `npx playwright test tests/e2e/org`).
