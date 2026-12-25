# Release read, v0.1.0

Commit read: `8e75f00` (main). Read once: `src/` (all files), `uninstall.php`, `performant-dropshipping-guard.php`, against SPEC §6, §7 and the parity table. Used by hand on the dev stack (WordPress 7.2, WooCommerce 11.4.1) on 2026-12-25.

## Must never (SPEC §6)

| # | What proves it |
| --- | --- |
| 1 Change a product, price, stock, order | The code writes only `_perfguard_*` meta and `perfguard_*` options (read). `GuardLabTest::test_snapshot_ignores_our_own_meta` and `test_snapshot_sees_a_price_change` (the snapshot helper), `SnapshotTest`. By hand: Mark as reviewed changed only `_perfguard_reviewed`. |
| 2 Block or slow checkout | Nothing is added to cart, checkout or shop pages (read; Budget step: +0 queries on a front-end load). `OrderListenersTest::test_a_throwing_check_leaves_the_order_processing_and_unchecked`, `ListenersTest::test_a_throwing_check_leaves_the_save_untouched_and_logs_it`, `tests/e2e/checkout.spec.ts` (block and classic checkout). |
| 3 Contact outside | No `wp_remote_*`, curl, `file_get_contents` or `wp_mail` in `src/` (grep). `CheckJobTest::test_a_batch_makes_no_http_request`. |
| 4 Missing cost is zero | `ProductRulesTest::test_no_cost_is_never_ok`, `OrderRulesTest` no-cost cases, `test_cost_rounding_to_zero_is_without_cost`. By hand: "No cost hat" listed under No cost (1), not OK. |
| 5 Unbounded work | Product saves check one product inline, the rest go to `perfguard_pending` (cap 5,000) and batches of the job runner (read: `Pending`, `CheckJob`, `Core\Jobs`); `JobsTest`, `CheckJobTest`. Uninstall deletes in batches of 10,000 (`LifecycleTest::test_uninstall_deletes_hpos_meta_in_batches_of_10000`). |
| 6 Customer data | Order meta is amounts, a status slug and times (read: `RestMeta`, `OrderChecker`). `DiagnosticsTest::test_text_holds_nothing_about_a_customer`, `OrdersTableTest::test_render_budget_row_and_no_customer_data`. Reviewed stores a time only. |
| 7 Another plugin's data | Costs come from WooCommerce's cost API only (`Cogs`, read). No other plugin's meta key appears in `src/` (grep). |

## v0.1 parity rows

| Row | What proves it |
| --- | --- |
| Costs for simple products and variations, WooCommerce's own field | `Cogs`, `ProductCheckerTest`; by hand: cost set with `set_cogs_value`, read back. |
| One profit formula, scheduled sale check | `ProductRulesTest`, `ProductCheckerTest`. Scheduled sales were not run by hand. |
| Margin amount and percentage | Products and Orders tabs, by hand (see below); `ProductRulesTest`, `OrderRulesTest`. |
| Cost and margin list, sorted by margin | `ProductsTableTest`; by hand, Products tab at 1280 px. |
| Check again | `RestOrdersTest`, order box "Check again" (seen). |
| Order flagged: on screen, listed, counted, action | `OrderListenersTest`, `OrdersTableTest`, `StatusTest`; by hand: order #16 flagged, listed under Waiting for review, `order_flagged` in the event log. The `perfguard_order_flagged` action itself is covered by tests only. |
| One stated order formula | `OrderRulesTest`, `OrderCheckerTest`. |
| Hooks and filters (§9) | `RestTest::test_capability_filter` and the filter tests in `ProductRulesTest`, `CogsTest`. Not each one checked by hand. |
| Status header, Copy diagnostics, Site Health, WP-CLI | `StatusTest`, `DiagnosticsTest`, `CliTest`. By hand: header and Copy diagnostics link seen on every tab. Site Health and WP-CLI: tests only. |

## Security read

Routes (`Rest.php`): every route has the same `permission_callback` (`manage_woocommerce`, filter `perfguard_capability`); cookie auth needs the `wp_rest` nonce. IDs are validated and `absint`ed; the order routes accept only `shop_order`; product route only simple and variation. Settings go through `Settings::save`. Outputs from the screen classes are escaped (`esc_html`, `esc_url`, `esc_textarea`). No admin-post or AJAX handlers exist. `$_GET` reads (`tab`, `view`, `diagnostics`) are display-only and sanitised. SQL: `CheckJob`, `Status`, `Lifecycle` use `prepare`; the one unprepared count in `CheckJob` has no input. Uninstall uses `%i` and prepared keys. Multisite: uninstall walks every site, 100 per page (`LifecycleTest::test_uninstall_walks_every_site_of_a_network`); the multisite PHPUnit run passed. WP-CLI commands were read for capability-free design (CLI is trusted) but not run one by one.

## Found

- **Fixed here:** a run started when another run finished (a product saved during a check; a second "Check all") was never scheduled on Action Scheduler, so the screen showed "Checking products: 0 of 0" with Cancel for ever and later checks were refused. `JobScheduler::schedule()` asked `as_has_scheduled_action()`, which also counts the in-progress action the finishing batch runs in. It now looks for a pending action only. Test: `JobsTest::test_action_scheduler_queues_a_batch_while_the_current_action_is_in_progress` (failed first, passes now). Seen by hand on the dev site, run stuck at "pending, 0 of 0" with 4 IDs waiting.
- **Issue #112:** at 390 px the Products and Orders tables show values with no column names; the Orders date breaks mid-word.

## Used by hand

Dev site, 5 simple products (one below cost, one thin margin, one fine, one with no cost, one other), 3 processing orders. Screenshots were looked at, not committed.

| Flow | 1280 px | 390 px |
| --- | --- | --- |
| Activate | Active with no notice; Dropshipping Guard under WooCommerce. | Menu reachable. |
| Products tab | Header "1 product is priced below cost", views with counts, row shows status, prices, cost, margin, suggested price (break-even $12.00). Clear. | Stacked rows show bare values with no column names (#112). Views wrap and read fine. |
| Orders tab | Order #16 listed with revenue, cost, margin, "Sold below cost". Clear. | Same unlabelled values; date breaks mid-word (#112). |
| Settings | Not opened at 1280 px (the same markup as 390 px). | Minimum margin and daily check, clear, nothing cut off. |
| Order box | Not opened at 1280 px. | Shows status, lines with "Below cost", totals, Check again, Mark as reviewed; fits. |
| Mark as reviewed | Not done at 1280 px. | Worked: the time was stored; the page reloaded. |
| Check all / progress | Stuck progress bar found and fixed (above); after the fix a full check finished and the bar went away. | Not done. |
| Deactivate, uninstall (`--skip-delete`) | Both ran without error; afterwards no `perfguard` option, post meta, order meta or Action Scheduler group remained. | n/a |

The one `ERR_NAME_NOT_RESOLVED` on admin pages is the admin-bar avatar, not a finding.

## Not checked

- Variations, variable products, scheduled sale prices and the minimum margin setting by hand.
- Each WP-CLI command, Site Health, and the `perfguard_order_flagged` action by hand.
- Orders paid through a real checkout (covered by `checkout.spec.ts`), and sites with another cost plugin.
- Multisite by hand (PHPUnit multisite passed).
- Console and network were not inspected beyond the avatar error; no performance traces taken.
- `bin/check --gate` Plugin Check reports 5 `hidden_files` errors from the sandbox (`.yarnrc.yml`, `.yarnrc`, `.npmrc`, `.gitmodules`, `_factory/.gitleaksignore`); all other steps pass.
