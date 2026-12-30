# Roadmap

**Now: v0.1, then v0.2.**

**v0.1** (the free scope in SPEC §7, and every **v0.1** row of the parity table in SPEC §4). The planner fills this repo's queue with `ready` issues from SPEC.md; the developer takes the highest-priority, then oldest, pickable one (factory DECISIONS rows 90, 94 and 108).

**Build order:** Milestone 1: `Lifecycle` with the requirement check and the compatibility declarations, `Cogs`, `Money`, `Rules\ProductRules`, `ProductChecker`, the product listeners, `Jobs` with the full check, `Settings`, the screen's shell with the Products and Settings tabs and the status header's product lines (F1, F2, F5), and the guard lab (§12). Milestone 2: the order check, the order box, the Orders tab and review (F3, F4), with the header's order lines; §15 questions 2 and 3 are answered here. Milestone 3: the re-check triggers (tax rates, the prices-include-tax setting, the Cost of Goods Sold switch, the daily check) and the suggested price (F1, F2); §15 question 4 is answered here. Milestone 4: WP-CLI, Copy diagnostics, Site Health, multisite and the uninstall suite (F6, §14); §15 question 5 is answered here. §15 question 1 is answered in milestone 1.

**v0.2** (SPEC §7 "Scope in v0.2" and the **v0.2** rows of the parity table in SPEC §4: extra costs, shipping and fees as revenue, order currencies, margin columns in WooCommerce's lists, a margin report in Analytics). v0.2 issues do not wait for the v0.1 release (Mike, 2026-12-25); they wait only for the v0.1 pieces they extend.

**v0.2 build order** (after the v0.1 milestones; SPEC §8, "v0.2 build order"): Milestone 5: `Money` conversion and the v0.2 `Settings` keys with their validation (F9, F7, F8). Milestone 6: `Rules\ExtraCosts`, `OrderRules` and `OrderChecker` extended for F7, F8 and F9, and the box's extra rows. Milestone 7: `Admin\ListColumns` (F10); §15 question 6 is answered here. Milestone 8: `Admin\AnalyticsReport` and `GET /report` (F11); §15 question 7 is answered here.

**Next:** feedback from the first users, then whatever the parity table still marks later (costs from other plugins' data wait for Mike's decision), then the Pro candidates in SPEC §7 (in the Pro repo, once v0.1 ships).

**v0.3** (SPEC §7 "Scope in v0.3" and F12): an extra cost typed on one order, with its order meta key `_perfguard_extra_order`, deleted on uninstall unless "Keep data" is on. Decided on #205 (the recommended answer, confirmed by Mike on 2026-12-30). It is banked work (`priority:3`); the planner files its build issues once the SPEC change merges.
