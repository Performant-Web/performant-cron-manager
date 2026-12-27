# Rolling back, deactivating and deleting Cron Manager

What the plugin does to your site in each case, checked against `src/Core/Lifecycle/Lifecycle.php`
(`deactivate()`, `uninstall_site()`) and `src/Plugin.php` (the lifecycle declaration: table, prefix and kept options).

## Going back to the previous version

0.1.0 is the first version, so there is no earlier zip to go back to yet. Once a later version has been released:

1. Deactivate Cron Manager (Plugins → Installed Plugins).
2. Delete it. The data it leaves behind is listed below.
3. Plugins → Add New → Upload Plugin: upload the previous version's zip and activate it.

The v0.2 upgrade only adds columns to the run log table (its counts are nullable), so the v0.1 code should still read the log.
A rollback has not been tested for that, so check Tools → Cron Manager → Log after you go back.

## Deactivating

Deactivating stops all of the plugin's scheduled work. It removes only the plugin's own cron events (hooks whose names start with `perfcron_`, such as the log clean-up, the cron-stopped check and the daily failure summary).

Nothing is deleted. The run log, the settings, your paused events and the answer to the alert offer all stay in the database. Reactivating keeps your pauses.

Events you added on your own custom schedules (see Settings → Schedules) are not Cron Manager's events, so deactivating does not remove them. But the custom schedule itself is registered by the plugin, and without the plugin WordPress no longer knows it. To keep those events running, move them to a WordPress schedule (such as hourly or daily) before you deactivate.

## Deleting

Deleting the plugin runs its uninstall on every site of a network. On each site:

- **Run log table** (`{prefix}perfcron_log`): dropped, unless "Keep the run log and settings when the plugin is deleted" is ticked on that site.
- **Options**: if "keep" is ticked, `perfcron_settings`, `perfcron_db_version` and `perfcron_schedules` (your added schedules) stay. Every other option whose name starts with `perfcron_` is deleted either way. That includes `perfcron_paused_hooks` (your pauses), `perfcron_alert_offer` (your answer to the offer), `perfcron_last_tick`, `perfcron_alert_state` and `perfcron_summary_state`.
- **Transients**: all of the plugin's transients are deleted, including `perfcron_log_failure`.
- **Scheduled events**: every event whose hook starts with `perfcron_` is unscheduled, whether or not "keep" is ticked.

Nothing with another prefix is touched. Plugins and WordPress core's own events stay as they are.

If you delete the plugin, back up the log first (Log tab → Export CSV) if you want to keep a record.
