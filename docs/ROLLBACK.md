# Rollback

How to go back to an earlier version of Performant Dropshipping Guard, and what each way of removing the plugin leaves in the database. Checked against `src/Lifecycle.php`, `uninstall.php` and `performant-dropshipping-guard.php`.

## Going back to a previous zip

Version 0.1.0 is the first release, so there is no earlier zip to go back to. Removing the plugin is the rollback: deactivate it, then delete it (see below).

For a later release:

1. Keep the zip of the version you run now, before you update.
2. To go back, deactivate the plugin, then delete it, then upload the old zip under Plugins → Add New → Upload Plugin and activate it.
3. Version 0.1 has no database migrations. The stored schema version (`perfguard_version`) stays `1`, so an older zip reads the same data.

Deleting the plugin from the Plugins screen runs `uninstall.php`, which removes the data described below. To keep the results and settings through a delete-and-reinstall, tick **Keep data** in the Settings tab before you delete.

Take a database backup before you delete the plugin with Keep data off. That removal cannot be undone from inside WordPress.

## Deactivating

Deactivation stops the plugin and keeps all of its data.

- The daily check (WP-Cron event `perfguard_daily_check`) is unscheduled.
- The running product check is cancelled and its Action Scheduler actions are unscheduled. Results written so far stay.
- The order check stops, because the plugin's hooks are not loaded.
- The Dropshipping Guard screen and the Margin box on orders disappear.
- Options, product and order meta, and the event log are kept.
- WooCommerce's own data (products, orders, Cost of goods) is not changed.

On a multisite network, deactivating for the whole network stops the plugin on each site that was set up, 100 sites at a time, and stops starting new sites after 20 seconds.

## Deleting (uninstall)

With **Keep data** off, uninstall removes:

- Options: `perfguard_settings`, `perfguard_version`, `perfguard_events`, `perfguard_keep_data`, `perfguard_state`, `perfguard_pending`, `perfguard_jobs`, `perfguard_joblock_check`.
- Meta on products, variations and orders, in the posts storage and in WooCommerce's order meta table (`{prefix}wc_orders_meta`, deleted 10,000 rows at a time): `_perfguard_status`, `_perfguard_price_ex`, `_perfguard_cost`, `_perfguard_margin_pct`, `_perfguard_sort`, `_perfguard_revenue`, `_perfguard_margin`, `_perfguard_checked`, `_perfguard_reviewed`.
- Scheduled work: the WP-Cron events `perfguard_daily_check` and `perfguard_job_check`, and every Action Scheduler action in the `perfguard` group (of every status), with the group itself.
- WooCommerce's cached order data for the order cache groups, so the deleted meta does not come back from cache.

With **Keep data** on, uninstall keeps the settings, `perfguard_version`, the event log, and the product and order results. It still removes the scheduled work, the run state, the pending set and the lock.

On a multisite network, uninstall walks every site, 100 at a time. Each site reads its own **Keep data** setting.

The plugin creates no tables of its own.

### Not removed

- **Screen Options row counts.** When a user sets how many rows the Products or Orders screen shows, WordPress saves it as user meta: `perfguard_products_per_page` or `perfguard_orders_per_page`, one per user. Uninstall does not remove these. They hold one number per user and are left for a follow-up issue.

## Reinstalling after a delete

- With Keep data on, the settings and results come back. Activation adds default settings only where none exist, and starts a full product check when Cost of goods sold is on.
- With Keep data off, there is nothing to restore. Activation sets the defaults and starts a full product check. Orders are checked again only when they next reach a checked status; there is no bulk check of old orders.
