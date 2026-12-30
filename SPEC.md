# SPEC: Performant Dropshipping Guard

<!-- This file moves to a public repo. Facts about other plugins only: nothing about the companies behind them, and nothing about our plans. -->

| Field | Value |
| --- | --- |
| Slug | `performant-dropshipping-guard` (free on WordPress.org when checked 2026-12-06; recheck before submission) |
| Status | draft |
| Category | store-operations |
| Last updated | 2026-12-25 |
| Minimum versions | WordPress 6.8, PHP 8.0 (factory `research/PRODUCTION_PROFILE.md`); WooCommerce 10.3, the release in which Cost of Goods Sold left beta and became part of WooCommerce (§16) |
| Research | factory `research/performant-dropshipping-guard.md` (figures of 2026-12-06), rechecked in §4 and §16 |
| Taste and defaults | factory [`design-guidance.md`](https://github.com/Performant-Web/factory/blob/main/design-guidance.md) |
| Prefix | `perfguard_` (options, hooks; meta keys `_perfguard_*`); REST `performant-guard/v1`; namespace `Performant\DropshippingGuard`; CLI `wp performant-guard` |

## 1. One-liner

Warns you when a product or an order sells below what your supplier charges you, using WooCommerce's own cost field. Nothing leaves your site.

(142 characters.)

## 2. The problem and who has it

A dropshipping store sells products it never holds. The supplier's price and shipping change; the store's price does not change with them unless something keeps the two in step, and the free versions of the most-installed importers don't (§4). The owner finds out after a customer has paid, when the supplier order costs more than the sale brought in. This plugin compares the store's own prices with the costs the owner keeps in WooCommerce's Cost of goods field, product by product and order by order, and says which ones lose money, before the owner places the supplier order.

| User | Job they hire it for | How they'll judge it |
| --- | --- | --- |
| Owner of a dropshipping store who imports products with an importer plugin | Know which products are priced below cost, and whether an order loses money before placing it with the supplier | A loss-making order is marked on its own order screen as soon as it is paid; a product with no cost is never called "OK" |
| Shop manager or bookkeeper | Go through the orders that lost money or missed the margin, once a week | One list of orders waiting for review, each marked reviewed when handled |
| Agency or developer | Add it to a client store without slowing checkout or sending data anywhere | Nothing on the shop's pages, nothing added to checkout, no outside request, documented hooks |

## 3. Evidence: the pains we fix

From 60 one- and two-star reviews of the category's top plugins, keyword-tagged (factory research, 2026-12-06), the plugin pages read on 2026-12-19, and forum threads read on 2026-12-19. The evidence for this job is thin on WordPress.org: the threads below are from Shopify's community forum and from WordPress.org support, and they are few.

| # | Pain | Source links | Our answer |
| --- | --- | --- | --- |
| P1 | The supplier's cost rose above the store's price, and the owner learned it after the customer paid ("supplier raised shipping costs above the markup"; a seller whose listing price was lower than the supplier's after a sale) | [Shopify Community: Supplier Issues (2025-02-22)](https://community.shopify.com/t/supplier-issues/396435), [Shopify Community: How to handle a price increase from my supplier? (2023-05-16)](https://community.shopify.com/t/how-to-handle-a-price-increase-from-my-supplier/216588) | Every paid order is checked against the costs WooCommerce recorded with it, and an order sold below cost is marked on its order screen and listed for review (F3, F4) |
| P2 | The store's prices and the supplier's drift apart, and the free importers don't keep them in step | ALD's page (price and stock sync are in its paid version), AliNext's page (sync is Pro), [ALD support: "Will this plugin Synchronize product stock and prices?" (2019)](https://wordpress.org/support/topic/will-this-plugin-synchronize-product-stock-and-prices/), [ALD support: "Inaccurate prices and stock" (2022)](https://wordpress.org/support/topic/inaccurate-prices-and-stock/) | Every published product and variation is checked against its cost, again whenever it is saved and once a day; below-cost and scheduled-sale-below-cost prices are listed first (F1, F2). The plugin does not fetch supplier prices: the owner keeps the cost current |
| P3 | A product with no cost entered looks profitable | [WooCommerce's COGS documentation](https://woocommerce.com/document/woocommerce-cost-of-goods-sold-cogs/): the cost "defaults to zero if not set" | A cost of zero is "No cost", never "OK", and the count of such products is on the status header (Must never 4) |
| P4 | Crashes and slowness: 45% of the low-star reviews were keyword-tagged "crash or performance" (the tagging is by keyword, and may overstate it) | factory research, theme counts | No outside calls, nothing on the shop's pages, checks in batches with budgets (§10) |

## 4. Competitors and our angle

| Plugin | Active installs | Last updated | Rating | Does well | Falls short |
| --- | --- | --- | --- | --- | --- |
| [ALD – Dropshipping and Fulfillment for AliExpress and WooCommerce](https://wordpress.org/plugins/woo-alidropship/) | 8,000+ | 2026-11-20 (API, 12-06); "4 weeks ago" on the page read 2026-12-19; version 2.2.8 | 3.7/5 (138: 89, 3, 2, 6, 38 one-star; 32% are 1–2★) | Free import with price rules (markup, exchange rate, optional shipping cost, rounding); its imported-product list shows the AliExpress cost beside the WooCommerce price | Price and quantity sync, its alerts for price changes and out-of-stock items, automatic fulfilment and tracking sync are in the paid version (page, 2026-12-19) |
| [AliNext – AliExpress Dropshipping Plugin for WooCommerce](https://wordpress.org/plugins/ali2woo-lite/) | 3,000+ on the page read 2026-12-19; 4,000+ in the API on 2026-12-06 | changelog entry dated 2026-12-11; version 3.7.7 | 4.3/5 (53: 43, 0, 0, 2, 8; 19% are 1–2★) | Free import by URL, category or store; global pricing by markup or formula, applied in bulk | Price and stock sync, adding shipping costs into prices, and order fulfilment are Pro; its FAQ says free orders are processed by hand (page, 2026-12-19) |
| [CJdropshipping](https://wordpress.org/plugins/cjdropshipping/) | 3,000+ | 2022-03-02 (API, 12-06); "5 years ago" on the page; version 1.0.0 | 5/5 (16, all five-star) | Import and order sync with one supplier's service | Tested up to WordPress 5.8; the page warns it has not been tested with the last three major releases |
| [Cost of Goods: Product Cost & Profit Calculator for WooCommerce](https://wordpress.org/plugins/cost-of-goods-for-woocommerce/) | 8,000+ | "2 weeks ago" on the page read 2026-12-19; version 4.2.6 | 4.7/5 (41: 36, 0, 2, 2, 1) | The closest by job: cost fields, profit columns on products and orders, a notification when an order's profit is below zero, many extra-cost options | Keeps its own cost field; WooCommerce's documentation notes that a separate cost plugin can show a second cost field or total. Multi-currency rates, an orders recalculation tool and analytics reports are in its paid version |

**Our angle in one sentence:** the importer brings the products in; this plugin tells you, from the costs you keep in WooCommerce's own field, which products and which orders lose money, before you place the supplier order, and it changes nothing and sends nothing.

The importers are the plugins these stores already run; this plugin works beside any of them and reads none of their data. The closest plugin by job is the cost-and-profit plugin, so it sets the parity table.

**Parity with the closest competitor's free version** (Cost of Goods for WooCommerce, page read 2026-12-19; the description only, the plugin was not installed).

| Their free version | Ours | Where |
| --- | --- | --- |
| Cost field for simple, variable and variation products | v0.1, as WooCommerce's own Cost of goods field (WooCommerce 10.3 and later); no field of ours | F1, §9 |
| Profit based on price with or without tax, or the regular price | v0.1: one formula, the active price excluding tax, plus a check of a scheduled sale price | F1 |
| Profit shown as an amount, a percentage or a margin | v0.1: the margin amount and the margin as a percentage of the price excluding tax | F1, F2 |
| Decimal places for cost fields | not doing: the store's own price decimals | — |
| Where the cost field appears on the product screen | not doing: WooCommerce's own field | — |
| Cost and profit columns in the products list, sortable | v0.1 on our Products tab, sorted by margin; a column in WooCommerce's products list later | F2 |
| Historical cost data | not doing: WooCommerce records each line's cost with the order | F3 |
| Order cost and profit columns in the orders list | later; v0.1 has our Orders tab and the box on each order | F4 |
| Show costs only for chosen order statuses | not doing: orders are checked when they become Processing, On hold or Completed | F3 |
| Item costs on the order screen, editable | not doing: WooCommerce's own Cost column shows them; this plugin never edits an order | Must never 1 |
| Re-adjusting order costs after processing | v0.1: "Check again" re-reads what WooCommerce recorded; recalculating costs stays WooCommerce's | F3 |
| A notification when an order's profit is below zero | v0.1: the order is marked on its screen, listed on our Orders tab and counted on the status header; a developer action fires for it | F3, F4, §9 |
| Item costs filled in when items are added to an order | not doing: WooCommerce does it | — |
| Order cost and profit options (taxes, a share of shipping, fees, when to count) | v0.1: one stated formula, product lines excluding tax after discounts; shipping and fees later | F3 |
| Refund handling options | not doing in v0.1: refunds after the check don't change it (stated in F3) | F3 |
| Extra costs: fixed or percentage on every order, per order, from order meta, by payment gateway, by shipping method | later | §7 |
| Bulk edit of cost, price, stock and tags; bulk price change by cost and desired profit | not doing: this plugin changes no price; v0.1 shows the price that reaches the owner's minimum margin | F2, Must never 1 |
| Costs in CSV import and export | not doing: WooCommerce's product CSV importer and exporter carry the Cost of goods field | §16 |
| Import costs from other product meta | later | §7 |
| Comma-to-dot replacement on cost updates | not doing: WooCommerce's field | — |
| Stock receipts with cost history; average cost | not doing: stock accounting is not this plugin's job | — |
| Hooks when costs update | v0.1: the actions and filters in §9 | §9 |
| Analytics integration | later | §7 |

**Parity, v0.2.** Each row below turns one **later** row above into a feature. The rows above are not changed; where they say later, this table says what v0.2 does.

| Their free version | Ours | Where |
| --- | --- | --- |
| Cost and profit columns in the products list, sortable (the row marked later) | **v0.2:** a Margin column in WooCommerce's products list for simple products, sortable by margin; the Products tab stays | F10 |
| Order cost and profit columns in the orders list (the row marked later) | **v0.2:** a Margin column in WooCommerce's orders list, with HPOS and with the posts storage; the Orders tab and the box stay | F10 |
| Order cost and profit options: a share of shipping, fees (the row marked later) | **v0.2:** two switches, "Count shipping charged as revenue" and "Count fees charged as revenue", both off, so v0.1 results stay as they are until the owner turns them on | F8 |
| Extra costs: fixed or percentage on every order, per order, by payment gateway, by shipping method (the row marked later) | **v0.2:** up to 20 rules the owner writes, each a fixed amount, a percentage or both, for every order, for a payment gateway or for a shipping method | F7 |
| Extra costs from order meta; import costs from other product meta | not doing in v0.2: both read another plugin's data (Must never 7); under "Decisions for Mike" in the PR | — |
| Extra cost typed on one order | **v0.3:** a field on the order box, stored as one new order meta key that uninstall deletes unless "Keep data" is on (decided on #205) | F12 |
| Multi-currency rates (their paid version) | **v0.2:** a rate the owner types for each currency, applied to an order's revenue; no rate is fetched | F9 |
| Analytics integration (the row marked later) | **v0.2:** one report in WooCommerce's Analytics, from the results we already store | F11 |

## 5. Search keywords

| Field | Value |
| --- | --- |
| Head keyword phrase (in the name) | Dropshipping Guard |
| Tags (up to 5) | dropshipping, profit margin, cost of goods, below cost, woocommerce |
| Other phrases for the readme | selling below cost; dropshipping profit margin; supplier price increase; cost of goods sold for WooCommerce; order profit; margin check |

How these were chosen: "dropshipping" is the category's word on WordPress.org and in the importers' names; "profit", "margin" and "cost of goods" are the words of the closest plugin by job and of WooCommerce's own feature. `woocommerce` names a product we work with. Volumes were not measured.

## 6. Must never

On top of STANDARDS §1. Checked against §4: the category's plugins do not block checkout either; the closest plugin by job changes prices only on a bulk action the owner starts, and v0.1 leaves price changes to WooCommerce's own editor.

1. **Change a product, a price, stock, visibility, a coupon or an order.** The plugin writes only its own meta keys (§9) and its own options. A test snapshots every product and order in the fixture (all props and meta except `_perfguard_*`, and except an order's `date_modified`, which WooCommerce itself updates when order meta is saved) before and after every flow and finds them identical.
2. **Block, change or slow checkout beyond its budget.** Nothing is added to the cart, the checkout or any shop page, as blocks or classic templates. The order check runs after the order exists, inside the budget of §10. Any error in it is caught and logged to the event log; it never reaches WooCommerce's request (a test makes the check throw and the order still completes).
3. **Contact anything outside the site.** The plugin makes no HTTP request at all (§13).
4. **Treat a missing cost as zero.** A product or order line whose cost is zero or unset is "No cost" and is left out of every margin; it is never "OK".
5. **Do unbounded work** (STANDARDS N8). A request checks at most one product or variation inline, however many it saves; the rest go to the pending set and run in the job runner in batches (F1).
6. **Store anything about a customer.** The order meta of §9 holds amounts, a status slug and times; no name, address, email, IP address or user id, including for "Mark as reviewed".
7. **Read or write another plugin's data.** Costs come from WooCommerce's Cost of goods API only (STANDARDS N9). An importer's own meta is never read.

## 7. Scope

| Capability | In v0.1 |
| --- | --- |
| Check every published simple product and variation against its cost: below cost, scheduled sale below cost, under the owner's minimum margin, no cost | yes |
| The price that reaches the minimum margin, shown beside each product that misses it | yes |
| Check every order when it becomes Processing, On hold or Completed, line by line, against the costs WooCommerce recorded with it | yes |
| The box on the order screen; the Orders tab with "waiting for review"; Mark as reviewed | yes |
| Status header, Copy diagnostics, Site Health info, WP-CLI | yes |

The plugin does the whole "am I selling at a loss?" job for one store, and all of it is free: no account, no card, no key.

**Not doing (v1), and why:**
- **Blocking or warning at checkout.** It changes what shoppers see and can lose a sale; v0.1 tells the owner instead, before the supplier order is placed.
- **Fetching supplier prices, stock or order status from a supplier's service.** That sends order or product data off the site and needs each supplier's own access; the owner keeps costs current in WooCommerce, by hand or with WooCommerce's CSV import.
- **Changing prices**, even one at a time: v0.1 shows the price to set and links to the product; WooCommerce's editor makes the change.
- **Email or other alerts.** v0.1 shows everything on its own screen and the order screen, and fires `perfguard_order_flagged` for a developer to act on.
- **A list of paid orders waiting to be placed with the supplier.** WooCommerce's Orders screen already filters by status and sorts by date.
- **Costs read from another plugin's data** (§6.7). Extra costs, a column in WooCommerce's lists, multi-currency and the margin report were marked later in v0.1 and are in the v0.2 scope below.
- **Checking orders placed before the plugin was active** in bulk: WooCommerce records costs only on orders placed while Cost of Goods Sold is on, so older orders mostly have none. Any one order can be checked from its screen.

### Scope in v0.2

v0.2 is written now from what v0.1 marks later. The release that carries this scope is version 0.1.0 (the plugin header and readme.txt); the "v0.2" label is the scope's name, not the version number. It needs no outside connection, no new Composer or npm dependency and no new personal data, and it adds no uninstall step: every new setting lives in the existing option `perfguard_settings`, and no new order or product meta key exists. Everything in §6 still holds. Where §9 says v0.1 adds "no column in WooCommerce's lists", v0.2 adds the two columns of F10; nothing else in v0.1 changes.

| Capability | In v0.2 |
| --- | --- |
| Extra costs: rules for every order, a payment gateway or a shipping method (F7) | **v0.2** |
| Shipping and fees charged to the customer counted as revenue, by switch (F8) | **v0.2** |
| Orders in other currencies checked at a rate the owner types (F9) | **v0.2** |
| A Margin column in WooCommerce's products and orders lists (F10) | **v0.2** |
| A margin report in WooCommerce's Analytics (F11) | **v0.2** |

**Not in v0.2 (decided in the PR that wrote this section):** costs read from another plugin's meta or from order meta (§6.7); a cost typed on one order (a new meta key, so a change to uninstall), which v0.3 takes (F12). Pro candidates stay where they are.

### Scope in v0.3

v0.3 is one feature, decided on #205 (the recommended answer, confirmed by Mike on 2026-12-30): **an extra cost typed on one order (F12)**. It adds one order meta key, `_perfguard_extra_order`, which uninstall deletes unless "Keep data" is on (§9, §14). It reads no data of another plugin (§6.7) and stores no customer data (§6.6). Everything else in §6 still holds, and the Pro candidates stay where they are.

## 8. User flows and acceptance criteria

Each flow says where its code lives (namespace `Performant\DropshippingGuard`, under `src/`; the admin script under `assets/`), its empty and error states, and what it leaves out. Capability for every screen, route, box and command: `manage_woocommerce` (filter `perfguard_capability`), because costs and margins are store data. v0.1 is done when every box is ticked.

**Build order.** Milestone 1: `Lifecycle` with the requirement check and the compatibility declarations, `Cogs`, `Money`, `Rules\ProductRules`, `ProductChecker`, the product listeners, `Jobs` with the full check, `Settings`, the screen's shell with the Products and Settings tabs and the status header's product lines (F1, F2, F5), and the guard lab (§12). Milestone 2: the order check, the order box, the Orders tab and review (F3, F4), with the header's order lines; §15 questions 2 and 3 are answered here. Milestone 3: the re-check triggers (tax rates, the prices-include-tax setting, the Cost of Goods Sold switch, the daily check) and the suggested price (F1, F2); §15 question 4 is answered here. Milestone 4: WP-CLI, Copy diagnostics, Site Health, multisite and the uninstall suite (F6, §14); §15 question 5 is answered here. §15 question 1 is answered in milestone 1.

**Words used below.**
- A *checked item* is a simple product or a variation (`$product->is_type( 'simple' )` or `'variation'`). Variable parents, grouped, external and other product types are not checked items and get no result.
- *Cost* is WooCommerce's Cost of goods for the item: `$product->get_cogs_total_value()`, which already applies a variation's inheritance from its parent, passed through the filter `perfguard_product_cost`, then rounded half up to decimals. Zero means no cost (WooCommerce treats zero and unset alike).
- *Price* is `$product->get_price( 'edit' )`: the price stored in WooCommerce, with a running sale applied, before other plugins' price filters. *Price excl. tax* is defined in F1.
- *Margin* is price excl. tax minus cost. *Margin %* is the margin divided by the price excl. tax, times 100, rounded half up to 2 decimals; it is empty when the price excl. tax is 0.
- The *minimum margin* is the owner's setting (F5), a percentage from 0 to 95; 0 means no minimum.
- *Decimals* is `wc_get_price_decimals()`. Amounts are rounded half up to it unless a rule says up.
- A *flagged order* is an order whose status is `below_cost` or `under_min` (F3). It is *waiting for review* until someone presses "Mark as reviewed".
- *Cost of Goods Sold is on* when WooCommerce's `FeaturesController` reports `feature_is_enabled( 'cost_of_goods_sold' )`.

**F1 The product check.** Code: `Cogs` (the only class that calls WooCommerce's cost methods), `Money` (price excl. tax, margin, suggested price: pure functions), `Rules\ProductRules`, `ProductChecker`, `Listeners`. While Cost of Goods Sold is off, no check runs and nothing is written; the status header says why (F5).

*Price excl. tax.* When the store enters prices including tax (`wc_prices_include_tax()`) and the item is taxable (`is_taxable()`), it is the price minus the sum of `WC_Tax::calc_tax( price, WC_Tax::get_base_tax_rates( item's tax class ), true )`; otherwise it is the price. Base rates are used whatever request runs the check, so the result never depends on a customer's address. The result is rounded to decimals.

*Result.* `ProductRules` returns the first matching line:

| # | Stored slug | Label | Applies when | Fix shown |
| --- | --- | --- | --- | --- |
| 1 | `not_for_sale` | Not for sale | the item is not published; or it is a variation whose parent is not published; or its price is `''` (a price of `'0'` is a price: see the worked examples) | — (not listed or counted) |
| 2 | `no_cost` | No cost | cost is 0 | "Enter a Cost of goods for this product (General tab) or this variation." |
| 3 | `below_cost` | Below cost | price excl. tax < cost | "The price excl. tax is <price excl. tax>, below the cost of <cost>. Break-even price: <suggested price at 0%>." |
| 4 | `sale_below_cost` | Sale below cost | a sale price is set (`get_sale_price( 'edit' )` not empty) and differs from the price, and that sale price, excl. tax as above, < cost | "A scheduled sale price of <sale price> is below the cost of <cost>." |
| 5 | `under_min` | Under your minimum | minimum margin > 0 and margin % < minimum margin | "Margin <margin %>%. Price for a <minimum>% margin: <suggested price>." |
| 6 | `ok` | OK | otherwise | — |

*Suggested price* for a margin m (0 ≤ m ≤ 95): target = cost ÷ (1 − m ÷ 100), rounded **up** to decimals. When prices are entered including tax and the item is taxable, the suggested price is target plus the sum of `WC_Tax::calc_exclusive_tax( target, base rates )`, and that sum is rounded **up** to decimals again; otherwise it is target. Rounding the target up before adding tax is what makes a price set to the suggestion reach the margin: its price excl. tax is at least the target, so the rounded margin % compared with the minimum is at least m.

Rule 5 compares the margin % as stored (rounded to 2 decimals) with the minimum.

*Worked examples* (the store has a 13% standard rate at its base address; each row's test sets the row's two store settings, "prices entered with tax" and the minimum margin, before checking):

| Store enters prices | Price | Sale price | Cost | Minimum | Price excl. tax | Margin % | Result | Suggested price |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| excl. tax | 20.00 | — | 22.00 | 0 | 20.00 | −10.00 | `below_cost` | 22.00 (break-even) |
| incl. tax | 25.00 | — | 18.00 | 20 | 22.12 | 18.63 | `under_min` | 25.43 |
| incl. tax | 25.43 | — | 18.00 | 20 | 22.50 | 20.00 | `ok` | — |
| excl. tax | 25.00 | — | 18.00 | 30 | 25.00 | 28.00 | `under_min` | 25.72 |
| excl. tax | 30.00 | 15.00, starting tomorrow | 18.00 | 0 | 30.00 | 40.00 | `sale_below_cost` | — |
| excl. tax | 30.00 | — | 0 | 20 | 30.00 | — | `no_cost` | — |
| excl. tax | 0.00 | — | 5.00 | 20 | 0.00 | — | `below_cost` (sort −999999) | 6.25 |
| incl. tax | (set to the suggestion) 25.45 | — | 18.01 | 20 | 22.52 | 20.03 | `ok` | — |

*Stored.* `ProductChecker` writes the result as product meta through the product object (`update_meta_data()`, then `save_meta_data()`), only the keys whose value changed: `_perfguard_status`, `_perfguard_price_ex`, `_perfguard_cost`, `_perfguard_margin_pct` (empty when there is none), and `_perfguard_sort` (the margin % for `below_cost`, `sale_below_cost`, `under_min` and `ok`, clamped to the range −999998 to 999999; −999999 when the price excl. tax is 0 and the cost is not, so such items always sort first; absent otherwise). An item that stops being a checked item (its type changed) has these keys deleted. A product that is not a checked item is never written to.

*When it runs.*
- A simple product or a variation is created or saved (`woocommerce_new_product`, `woocommerce_update_product`, `woocommerce_new_product_variation`, `woocommerce_update_product_variation`), or a product or variation changes post status (`transition_post_status`, trash included): the first such item in a request is checked inline, in that request; every further item saved in the same request (a variations save, a bulk or quick edit, a CSV import batch, a REST batch) is added to the pending set instead (F2). So a request checks at most one item inline.
- A variable product is saved or changes post status: its variations are added to the pending set and checked by the job (F2), because each may inherit the parent's cost.
- The full check (F2): on activation, when the minimum margin changes, when Cost of Goods Sold is switched on, when a tax rate is added, changed or deleted, when any of these WooCommerce settings changes: "Prices entered with tax" (`woocommerce_prices_include_tax`), "Enable taxes" (`woocommerce_calc_taxes`), the number of decimals (`woocommerce_price_num_decimals`), the store's base location (`woocommerce_default_country`) or the store currency (`woocommerce_currency`), once a day when the daily check is on, and when the owner presses "Check all products".
- [ ] Given each row of the worked-examples table, when the item is checked, then the stored status, price excl. tax, margin % and the suggested price shown are exactly that row's.
- [ ] Given prices entered with tax at 13%, a minimum of 20 and every cost from 0.01 to 2,000.00 in steps of 0.07, when each item's price is set to its suggested price and checked, then none is `under_min` or `below_cost` (cost 18.01 gives 25.45 and 20.03%).
- [ ] Given one request that saves 5 variations, then exactly one is checked inline and 4 are added to the pending set.
- [ ] Given a variation with no cost of its own whose parent's Cost of goods is 18.00 and price 20.00, then its cost is 18.00 and its result is `ok`; when the parent's cost is changed to 25.00 and saved, then after the job runs the variation is `below_cost`.
- [ ] Given a product saved twice with no change, then the second save writes no meta (the per-caller query log shows no write of ours).
- [ ] Given Cost of Goods Sold is off, when a product is saved, then no `_perfguard_*` key is written and no job starts.
- [ ] Given a published simple product is trashed, then its status becomes `not_for_sale` and it leaves every list and count.
- [ ] Given a product's checked result is written, then its `date_modified` is unchanged and `woocommerce_update_product` did not fire a second time (§15 question 1).

**F2 Products tab and the full check.** Code: `Admin\ProductsTable` (CORE C3 list table), `Jobs` (`CheckJob` on CORE C5), `Admin\Screen`, `Rest`.

*The full check* walks every product and variation with post status `publish`, by ID ascending, 200 items or 20 seconds per batch, checking each as F1 says (a variable parent in the walk is skipped; its variations are reached by the walk itself). Progress ("Checking products: <done> of <total>") is shown above the tabs while it runs, with Cancel; Cancel stops it within one batch and keeps the results written so far. One `CheckJob` runs at a time. A request for a full check while one runs restarts it from the beginning once the current batch ends. Items added to the *pending set* (option `perfguard_pending`, at most 5,000 IDs; adding beyond that clears the set and requests a full check instead) are checked by a `CheckJob` run over those IDs, which starts when none runs and otherwise runs right after the current one. A pending run takes the whole set and deletes the option as its first step; IDs added after that start the next run. Two requests adding at the same moment can lose an ID (the option is read, changed and written); the daily check picks it up, a known limit. An item that throws while being read is skipped, counted and logged with its ID; the run goes on. A finished **full** check stores its time, the number of items checked and the number skipped in `perfguard_state`; a pending run does not touch `perfguard_state`. Every finished run writes one summary entry to the event log.

*The list* shows checked items whose post status is `publish`, 20 per page (screen option), with these views:

| View | Statuses | Sort |
| --- | --- | --- |
| Needs attention (default) | `below_cost`, `sale_below_cost`, `under_min` | `_perfguard_sort` ascending, then ID |
| Below cost; Sale below cost; Under your minimum | that one status | the same |
| No cost | `no_cost` | title, then ID |
| OK | `ok` | `_perfguard_sort` ascending, then ID |

Columns: product (a variation shows its parent's name and its attributes; links to the product's edit screen), status label, price as entered, price excl. tax, cost, margin, margin %, the suggested price for the minimum margin (for `below_cost`, at the minimum or at 0 when the minimum is 0; for `under_min`; empty otherwise), and the fix text as a row action line. The view counts come from one grouped query (§9).

*States.*

| State | Shown |
| --- | --- |
| Cost of Goods Sold is off | the status header's red line; the tabs show results stored before, under "Results from <last full check date>. Checks are paused while Cost of Goods Sold is off." (when no full check ever finished: "Results stored before Cost of Goods Sold was turned off. Checks are paused while it is off.") |
| No checked item has a result yet, no run going | "No products checked yet." with "Check all products" |
| A run is going | the progress line above the tabs; the list shows the results written so far |
| A view with no items | "Nothing here." (and, for Needs attention, "Every checked product is above cost and your minimum margin.") |

- [ ] Given 450 published simple products and Cost of Goods Sold on, when "Check all products" is pressed, then the job runs 3 batches (200, 200, 50) and every product has a `_perfguard_status`.
- [ ] Given the guard fixture (§12), when the Needs attention view is opened, then it lists exactly, in this order: "Free sample" (`below_cost`, price 0.00), "Below cost tee" (`below_cost`, −10.00%), "Thin margin mug" (`under_min`, 10.00%), "Sale poster" (`sale_below_cost`, 40.00%).
- [ ] Given Cancel during the second batch, then no third batch runs and the 200 results of the first batch stay.
- [ ] Given 6,000 items added to the pending set in one request (a bulk edit), then the set is cleared and one full check runs.

**F3 The order check.** Code: `Rules\OrderRules`, `OrderChecker`, `Cogs`, `Listeners`. Runs on `woocommerce_order_status_processing`, `woocommerce_order_status_on-hold` and `woocommerce_order_status_completed` (one `woocommerce_order_status_<status>` action per status in the filter `perfguard_check_statuses`), which WooCommerce fires whenever an order reaches that status, including an order created directly in it, when the order has no `_perfguard_status` yet; whatever created the order (classic checkout, the checkout block, the admin, the REST API) and whatever moved its status (a payment, a person, a webhook). It runs again only on "Check again" (F4) or `wp performant-guard check-order`. Only orders of type `shop_order` are checked; refunds are not orders here.

*Lines.* For each product line item: *line revenue* is `$item->get_total()` (excluding tax, after discounts), rounded to decimals; *line cost* is `$item->get_cogs_value()`, the cost WooCommerce recorded with the order (unit cost times quantity), passed through `perfguard_order_line_cost` and rounded to decimals. A line with cost 0 is *without cost* and is left out of the sums. Shipping, fee and tax lines are not counted. Refunds made after the check do not change it.

*Order sums.* Revenue R = the sum of line revenue over lines with cost; cost C = the sum of their line cost; margin M = R − C; margin % = M ÷ R × 100, rounded half up to 2 decimals, empty when R is 0.

*Result,* the first matching line:

| # | Stored slug | Label | Applies when | Fix shown |
| --- | --- | --- | --- | --- |
| 1 | `other_currency` | Not checked: other currency | the order's currency differs from the store's (`get_option( 'woocommerce_currency' )`) | "Costs are in <store currency>; this order is in <order currency>." |
| 2 | `no_cost` | No cost recorded | no product line has a cost | "WooCommerce records costs on orders placed while Cost of Goods Sold is on and the products have a cost." |
| 3 | `below_cost` | Sold below cost | at least one line with cost has line revenue < line cost | "Check the supplier's price before you place this order. The lines below cost are marked." |
| 4 | `under_min` | Under your minimum | minimum margin > 0 and margin % < minimum margin | "Margin <margin %>%, under your <minimum>% minimum." |
| 5 | `ok` | OK | otherwise | — |

*Worked examples* (prices excl. tax; minimum margin 20):

| Lines | R | C | M | Margin % | Result |
| --- | --- | --- | --- | --- | --- |
| A: 2 × 25.00 with a 10.00 coupon share, line total 40.00, cost 36.00; B: 1 × 15.00, cost 18.00 | 55.00 | 54.00 | 1.00 | 1.82 | `below_cost` (line B) |
| one line 50.00, cost 45.00 | 50.00 | 45.00 | 5.00 | 10.00 | `under_min` |
| one line 50.00, cost 30.00 | 50.00 | 30.00 | 20.00 | 40.00 | `ok` |
| one line 50.00, cost 30.00; one line 20.00 without cost | 50.00 | 30.00 | 20.00 | 40.00 | `ok` (the line without cost is shown as such) |
| one line given free by a 100% coupon, line total 0.00, cost 18.00 | 0.00 | 18.00 | −18.00 | — | `below_cost` |

*Stored,* as order meta through the order object (`update_meta_data()`, then `save_meta_data()`; HPOS and the posts storage alike). Each check writes the keys of its status and deletes our other result keys, so "Check again" never leaves a stale value:

| Status | Keys written |
| --- | --- |
| `other_currency` | `_perfguard_status`, `_perfguard_checked` |
| `no_cost` | `_perfguard_status`, `_perfguard_checked` |
| `below_cost`, `under_min`, `ok` | `_perfguard_status`, `_perfguard_checked`, `_perfguard_revenue`, `_perfguard_cost`, `_perfguard_margin`, `_perfguard_margin_pct` (empty when R is 0) |

`_perfguard_checked` is Unix time, UTC. `_perfguard_reviewed` is handled by F4 only. When the new status is flagged and the previous one was absent or not flagged, `perfguard_order_flagged( int $order_id, string $status )` fires and one event-log entry records the order id and status; a check that keeps an order flagged (for example `below_cost` to `under_min`) fires nothing. Line details are not stored: the box (F4) computes them from the order's items each time it is shown.

While Cost of Goods Sold is off, the listener does nothing and the order stays unchecked. Any exception inside the check is caught, logged with the order id, and the order is left unchecked.
- [ ] Given each row of the order worked-examples table, when the order moves from pending to processing, then the stored values are exactly that row's.
- [ ] Given an order paid through the checkout block and one through the classic checkout, then both are checked once, in the request that moved them to processing.
- [ ] Given a checked order that moves from processing to completed, then it is not checked again and its meta is unchanged.
- [ ] Given an order in EUR on a CAD store, then its status is `other_currency` and no margin is stored.
- [ ] Given the check is made to throw, then the order still reaches processing, the event log has the error with the order id, and the order has no `_perfguard_status`.
- [ ] Given a `below_cost` order is refunded in full after the check, then its stored values do not change.

**F4 The order box and the Orders tab.** Code: `Admin\OrderBox`, `Admin\OrdersTable`, `Rest`.

*The box* "Margin" is added to WooCommerce's order edit screen, in both storage modes (the screen id from `wc_get_page_screen_id( 'shop-order' )` when HPOS is on, `shop_order` otherwise; the callback accepts a `WP_Post` or a `WC_Order`, as WooCommerce's HPOS guide says), for users with the capability only. It shows the status label and fix; one row per product line (item name, quantity, line revenue, line cost or "No cost recorded", line margin, and "Below cost" when line revenue < line cost), computed from the order's items each time; the stored totals R, C, M and margin %, and, when the lines computed now give a different R or C (an on-hold order edited after the check), the line "Items changed since the check. Press Check again." (in v0.2 "Items or settings changed since the check. Press Check again."); in v0.2, under the totals and in the store currency, the rows "Extra costs <X>", "Shipping and fees counted <amount>" and "Converted from <currency> at <rate>, your setting" (F7 to F9); "Checked <date and time>"; and the buttons "Check again" and, for a flagged order, "Mark as reviewed" or, once reviewed, "Reviewed <date>" with "Undo". Not yet checked: "Not checked yet. Orders are checked when they become Processing, On hold or Completed.", with "Check now" only when the order's status is one of those (`perfguard_check_statuses`); a pending, failed or cancelled order shows no button, so a manual check can never pre-empt the check at payment. "Check again" and "Check now" follow the same rule. "Mark as reviewed" stores `_perfguard_reviewed` (Unix time, UTC), and pressing it again on a reviewed order keeps the first time; "Undo" deletes it; "Check again" keeps it only when the new status is still flagged.

*The Orders tab* lists checked orders, newest first by order date, 20 per page, through `wc_get_orders()` with a `meta_query` on our keys:

| View | Orders |
| --- | --- |
| Waiting for review (default) | `below_cost` or `under_min`, without `_perfguard_reviewed` |
| Below cost; Under your minimum | that status |
| Reviewed | flagged, with `_perfguard_reviewed` |
| No cost recorded; Other currency | that status |

Columns: order number (links to the order), order date, order status, order total, R, C, M, margin %, our status label, reviewed date. Empty: "No order has been checked yet. Orders are checked when they become Processing, On hold or Completed, from the moment the plugin is active." A view with no orders: "Nothing here."
- [ ] Given a `below_cost` order, when its edit screen is opened by a shop manager, then the box shows line B marked "Below cost", the totals 55.00, 54.00, 1.00 and 1.82%, and "Mark as reviewed".
- [ ] Given "Mark as reviewed" is pressed, then the order leaves the Waiting for review view and appears under Reviewed; "Undo" brings it back.
- [ ] Given a user with `edit_shop_orders` but without `manage_woocommerce`, then the box is not shown and the routes answer 403.
- [ ] Given HPOS on and, in a second run, off, then the box, the tab's views and the counts are the same.

**F5 Screen, settings and status header.** Code: `Admin\Screen` (CORE C3), `Settings` (CORE C2), `Status`. WooCommerce → Dropshipping Guard, one screen with three tabs (Products, Orders, Settings), rendered by the server; `assets/admin.js` sends the button actions to the routes of §9 and polls `GET /status` every 3 seconds while a job runs.

*Status header,* the first matching line:

| Colour | Condition | Text | Cleared when |
| --- | --- | --- | --- |
| red | Cost of Goods Sold is off | "Cost of Goods Sold is off in WooCommerce, so there are no costs to check. Turn it on in WooCommerce → Settings → Advanced → Features, then enter a cost on your products." with a link to that screen | it is on |
| red | published checked items with `below_cost` exist | "<n> products are priced below cost." with a link to that view | none remain |
| red | orders waiting for review with `below_cost` exist | "<n> orders were sold below cost and are waiting for your review." with a link to that view | none remain |
| amber | the last full check skipped items | "The last full check skipped <n> products that could not be read. See the log in Copy diagnostics." | a full check skips none |
| amber | `sale_below_cost` or `under_min` items, or `under_min` orders waiting for review, exist | the non-zero counts, for example "3 scheduled sales are below cost. 12 products and 2 orders are under your minimum margin." with links | none remain |
| amber | `no_cost` items exist | "<n> products have no cost, so they can't be checked." with a link | none remain |
| green | checked items exist | "<n> products checked, all above cost" + " and your <m>% minimum" when the minimum is set + ". Last full check <date>." | — |
| grey | otherwise | "No products checked yet." with "Check all products" | — |

*Settings tab* (the only settings; design-guidance 13): "Minimum margin (%)", 0 to 95 with up to 2 decimals, default 0, with the help "0 means no minimum. Products and orders under it are listed for you to look at."; "Check all products every day" (on); and, at the foot of every tab, "Keep data when the plugin is deleted" (off) and Copy diagnostics (CORE C8, also in Site Health → Info): WooCommerce version, whether Cost of Goods Sold is on, whether prices are entered with tax, the decimals, the two settings, counts per product status and per order status, the last full check's time and counts, whether a job runs, and the last 20 lines of our log. Log lines carry ids, never names, addresses or amounts of a customer.
- [ ] Given each line of the status-header table, then the header shows that colour and text, and the higher line wins when two apply.
- [ ] Given the minimum margin is saved as 95.01 or −1, then the route answers 400 `perfguard_invalid` naming the field and nothing is saved; given 20 when it was 0, then it is saved and a full check starts; given 20 again, then the route answers 200, nothing is written and no check starts ("changed" is decided by comparing the old and new values, never by `update_option()`'s return value).
- [ ] Given a subscriber or a logged-out request, then the screen and every route answer 403 or 401.

**F6 WP-CLI.** Code: `Cli`. A person at the shell counts as the owner.
- `wp performant-guard check [--product=<id>]`: the full check, its batches run to the end in the CLI process (a background `CheckJob` that is running is cancelled first, and the CLI says so); or one checked item. Prints the counts per status.
- `wp performant-guard products [--status=<slug>] [--format=table|json|csv]`: columns `id`, `parent_id`, `name`, `status`, `price`, `price_ex`, `cost`, `margin_pct`; default the Needs attention statuses.
- `wp performant-guard check-order <id>`: checks one order now (as "Check again") and prints its result.
- `wp performant-guard orders [--status=<slug>] [--unreviewed] [--format=table|json|csv]`: every checked order, newest first, unless filtered; columns `id`, `number`, `date`, `order_status` (WooCommerce's), `status` (our slug), `revenue`, `cost`, `margin`, `margin_pct`, `reviewed`.
- Exit codes: 0 when the command finished, findings included; 1 when it could not do its job (Cost of Goods Sold is off, WooCommerce is missing, a full check stopped on an error); 2 for a value we check and refuse (an unknown `--status` or `--format`, an id that is not a checked item (a variable, grouped or external product included) or not an order). WP-CLI's own argument errors exit 1 before our code runs.
- [ ] Given Cost of Goods Sold is off, then `wp performant-guard check` prints the header's red text and exits 1.
- [ ] Given `wp performant-guard products --status=nope`, then it exits 2 and lists the valid slugs.

## v0.2 flows

Everything below is **v0.2**. It extends F3 and F5 without rewording them: with no v0.2 setting changed, every v0.1 result is exactly as F3 and F5 say. Capability for every new screen part and route: `manage_woocommerce`. The new settings keys live in `perfguard_settings` (§9, v0.2 data). v0.2 is done when every box below is ticked.

**v0.2 build order.** Not tied to a release (Mike, 2026-12-25): v0.2 issues are taken as soon as the v0.1 pieces they extend exist. Milestone 5: `Money` conversion and the v0.2 `Settings` keys with their validation (F9, F7, F8, the Settings tab sections). Milestone 6: `Rules\ExtraCosts`, then `OrderRules` and `OrderChecker` extended for F7, F8 and F9, and the box's extra rows. Milestone 7: `Admin\ListColumns` (F10). Milestone 8: `Admin\AnalyticsReport` and `GET /report` (F11); §15 questions 6 and 7 are answered in milestones 7 and 8.

**F7 Extra costs.** Code: `Rules\ExtraCosts` (pure: rules and an order's figures in, an amount out), `OrderChecker`, `Settings`, `Admin\Screen` (Settings tab).

*Rules.* The owner writes up to 20 rules on the Settings tab, section "Extra costs". A rule has: *applies to* (`all` every order, `gateway` orders paid with a payment gateway, `shipping` orders with a shipping line of a shipping method); *id* (the gateway's or the shipping method's id; empty for `all`); *fixed* (0 to 100,000, up to the store's decimals; default 0); *percent* (0 to 100, up to 2 decimals; default 0); *of* (`total`, the order total including tax and shipping, or `products`, the revenue of the product lines R of F3; default `total`). A rule with fixed 0 and percent 0 is refused. A rule's amount is `fixed + percent ÷ 100 × base`, rounded half up to decimals; the extra cost X is the sum of the amounts of every rule that applies, rounded the same way.

*In the order check.* X is added to the cost: C′ = C + X, and the stored `_perfguard_cost` is C′, so the margin M = R − C′ (R as F8 and F9 say). X is 0 when no rule applies, which is every order of a store that wrote no rule. X is added only when the result is not `no_cost` or `other_currency`: extra costs never make an order with no recorded product cost look checked. Line details are unchanged. In F3's result table, row 3 reads, in v0.2, "at least one line with cost has line revenue < line cost, **or M < 0**"; the fix text for an order flagged only by M < 0 is "Extra costs take this order below cost." With no rule, M < 0 implies a line below cost, so v0.1 results do not change.

*Not recalculated.* Saving rules changes no stored result; they apply to orders checked from then on and to "Check again" (the same rule as F3). The box shows the rule's effect as "Extra costs <X>", computed as the stored C′ minus the sum of the line costs the box computes now.

*States.*

| State | Shown |
| --- | --- |
| No rule | "No extra costs. Add a rule for payment fees or supplier shipping." and "Add a rule" |
| 20 rules | "Add a rule" is disabled with "You can have up to 20 rules." |
| A rule whose gateway or shipping method is no longer in WooCommerce | the rule stays, marked "Not found in WooCommerce", and still applies to an order that carries that id |
| Invalid value | the route answers 400 `perfguard_invalid` naming the field (for example `extra_rules.3.percent`); nothing is saved |
| Not allowed | 403 or 401 as everywhere |

- [ ] Given a rule "payment gateway `stripe`, fixed 0.30, percent 2.9 of total" and an order of 50.00 total paid with `stripe`, one line 50.00 with cost 30.00, then X is 1.75 (0.30 + 1.45), C′ is 31.75, M is 18.25 and the margin % is 36.50.
- [ ] Given a rule "every order, fixed 4.00" and an order with one line 20.00, cost 17.00, then M is −1.00, the status is `below_cost` and the fix text is "Extra costs take this order below cost.".
- [ ] Given the same rule and an order with no line cost, then the status is `no_cost` and X is not added.
- [ ] Given a rule for shipping method `flat_rate` and an order with a `flat_rate` shipping line and one with `local_pickup`, then only the first gets the amount.
- [ ] Given rules saved after an order was checked, then the order's stored values do not change until "Check again".
- [ ] Given 21 rules, a percent of 100.01, a fixed of −1, or a rule with 0 and 0, then the route answers 400 `perfguard_invalid` and nothing is saved.
- [ ] Given a rule is saved or removed, then no full check starts (rules touch orders only) and no product is read.

**F8 Shipping and fees as revenue.** Code: `Rules\OrderRules`, `OrderChecker`, `Settings`.

Two switches on the Settings tab, section "Order profit": "Count shipping charged as revenue" and "Count fees charged as revenue", both off. When on, R of F3 gains the order's shipping lines (`get_total()` of each, excluding tax) or its fee lines (`get_total()` of each, excluding tax), rounded to decimals; a negative fee (a discount fee) lowers R. Shipping and fee lines have no cost, so they raise R and never C. The per-line "below cost" test of F3 is unchanged and uses product lines only. R is 0 only when it is the sum of nothing. Margin % uses the new R. The box shows one row "Shipping and fees counted" with the amount, computed as the stored R minus the sum of the product line revenues the box computes now, and only when a switch is on. With both off, R is exactly F3's. Taxes are never counted.

- [ ] Given "shipping" on and an order with one line 50.00 (cost 30.00) and a shipping line 8.00 excl. tax, then R is 58.00, C 30.00, M 28.00 and the margin % 48.28.
- [ ] Given "fees" on and a fee line of −5.00, then R falls by 5.00.
- [ ] Given both off and the same order, then R is 50.00 as in F3.
- [ ] Given a shipping line and no product line with a cost, then the status is `no_cost`.
- [ ] Given a switch is changed, then no stored result changes and no check starts.

**F9 Orders in other currencies.** Code: `Money` (conversion, a pure function), `Rules\OrderRules`, `OrderChecker`, `Settings`.

*Rates.* Section "Currencies" on the Settings tab: up to 20 rows, each a currency code that WooCommerce lists (three capital letters, not the store's own) and a *rate*, how many units of the store currency one unit of that currency is worth (greater than 0, up to 6 decimals). The plugin fetches no rate (Must never 3); the owner types it and is shown the date it was last saved. In F3, row 1 reads, in v0.2, "the order's currency differs from the store's **and has no rate**". An order in a currency with a rate is checked: each line's revenue (and, by F8, shipping and fees) and the order total used by F7 are multiplied by the rate and rounded half up to decimals, before every sum; line costs and extra-cost amounts are already in the store currency. The stored amounts are in the store currency, and the box says "Converted from <currency> at <rate>, your setting". The rate used is not stored; the box recomputes lines with the rate now, and shows "Items or settings changed since the check. Press Check again." (v0.2 wording for the line F4 words "Items changed since the check") when the lines computed now differ from the stored R or C.

*States.* No rate: the status stays `other_currency` with its F3 fix text and the added "Add a rate for <currency> in Settings, then press Check again." A rate removed later changes no stored result.

- [ ] Given a CAD store, a rate of 1.45 for EUR and an EUR order with one line 40.00 (cost 50.00 CAD), then line revenue is 58.00, the status is `ok` or `under_min` by the margin, and no `other_currency` is stored.
- [ ] Given an EUR order and no EUR rate, then the status is `other_currency` as in v0.1.
- [ ] Given a rate of 0, −1, 1.1234567, or the store's own currency, then the route answers 400 `perfguard_invalid`; given 21 rows, the same.
- [ ] Given a rate changed after an order was checked, then the stored values stay and the box shows the "Items or settings changed" line.
- [ ] Given a rate is saved, then the plugin makes no HTTP request.

**F10 Margin columns in WooCommerce's lists.** Code: `Admin\ListColumns`. Setting "Show a Margin column in WooCommerce's lists" on the Settings tab, on by default; when off, nothing is added.

*Products list.* A column "Margin" (after Price) for the rows that are simple products with a stored result: the status label, and for `below_cost`, `sale_below_cost`, `under_min` and `ok` the margin % ("−10.00%"), with the fix text as the cell's title; `no_cost` shows "No cost"; a variable, grouped, external or not-for-sale product shows "—". The column is sortable: ascending is `_perfguard_sort` ascending (worst first), descending the reverse. Sorting uses a named meta clause with an `EXISTS` and a `NOT EXISTS` branch, so a product without a result is listed last and no product disappears from the list. It reads the meta that the list's own query has already loaded; it makes no query per row.

*Orders list.* A column "Margin" with, for a checked order, the status label and the margin % (and "Reviewed" when reviewed); "Not checked" for an order with no result; nothing for a refund. Added on both screens WooCommerce has: the HPOS list and the posts-storage list (hook names in §15 question 6). Not sortable. It reads the order objects the list has loaded; no query per row.

*States.* Cost of Goods Sold off: stored results still show, as on the tabs. A user without the capability gets no column, and the column's cells never appear in a response a customer can reach.
- [ ] Given the guard fixture, when WooCommerce's products list is opened, then "Free sample", "Below cost tee", "Thin margin mug" and "Sale poster" show their labels and margins, the variable product shows "—", and a draft shows "—".
- [ ] Given the column is sorted ascending, then the order is the Needs attention order of F2 first, then `ok`, then products without a result, and the list holds as many products as with no sort.
- [ ] Given HPOS on, in a second run HPOS on with sync, and in a third the posts storage, then the orders list shows the same labels and margins.
- [ ] Given the setting is off, then neither list has our column and no query of ours runs on either.
- [ ] Given a shop manager without `manage_woocommerce` (a custom role with `edit_shop_orders` and `edit_products`), then neither list shows our column.
- [ ] Given a list page of 20 rows, then the column adds 2 queries of ours or fewer.

**F11 Margin report in Analytics.** Code: `Admin\AnalyticsReport` (registers the report and its script on WooCommerce's Analytics screen only), `Rest` (`GET /report`).

*The report* "Margin" in WooCommerce's Analytics shows, for the date range Analytics already holds: checked orders, flagged orders, revenue R, cost C, margin M and margin %, and a row per day with the same figures (up to 92 days). The figures come only from our stored order results, by order date, through `wc_get_orders()` with `meta_query`, 5,000 orders at most per range, summed in PHP; nothing is stored for the report and no table is added. Orders with status `no_cost` or `other_currency` are counted in "not checked for margin", not in the sums. The route is `GET /report?after=<date>&before=<date>`.

*States.*

| State | Shown |
| --- | --- |
| No checked order in the range | "No checked order in this range." |
| More than 5,000 checked orders, or more than 92 days | 400 `perfguard_range_too_large`, shown as "Choose a shorter range (92 days or 5,000 orders at most)." |
| Cost of Goods Sold off | the stored results are still used, with "Checks are paused while Cost of Goods Sold is off." |
| Not allowed | 403 or 401; the report is not registered for a user without the capability |
| Analytics not available (WooCommerce's Analytics is off) | nothing is added and no error shows |

- [ ] Given the guard fixture's orders, when the report is requested for their dates, then R, C, M and margin % equal the sums of the stored values of the checked orders and the days add up to the totals.
- [ ] Given a range of 93 days, or a range with 5,001 checked orders, then the route answers 400 `perfguard_range_too_large`.
- [ ] Given an order refunded after the check, then the report still shows the stored figures (F3).
- [ ] Given a user without the capability, then the route answers 403 and the script is not enqueued.
- [ ] Given any other admin screen or the Analytics screen with the report not opened, then no script of ours loads on it except on the Analytics screen.

**F12 An extra cost typed on one order (v0.3).** Code: `Admin\OrderBox` (the field), `Rest` (`POST /orders/<id>/extra`), `OrderChecker` (adds the amount to X). No new class.

*The field.* The order box (F4) gets "Extra cost for this order", in the store currency, 0 to 100,000, up to the store's decimals; an empty field means 0. It is shown only on an order whose status is in `perfguard_check_statuses`, the same rule as the check buttons (F3); on any other order it is not shown. The owner saves it with its own button, "Save extra cost".

*Storage.* One order meta key, `_perfguard_extra_order`, holds the amount only, written through the order object like the other result keys (§9). It is removed on uninstall unless "Keep data" is on (§14). It stores nothing about a customer (§6.6).

*In the order check.* The amount is added to X of F7 before the filter `perfguard_extra_cost`, so it counts the same way a rule does: C′ = C + X, and M = R − C′. It is added only when the result is not `no_cost` or `other_currency`, as F7 says.

*Not recalculated.* Saving the amount changes no stored result; it applies to "Check again" and to orders checked from then on (the same rule as F3 and F7). The box shows it inside "Extra costs <X>" (F7).

*States.*

| State | Shown |
| --- | --- |
| Nothing typed | the field is empty and counts as 0 |
| Invalid value (negative, above 100,000, or more decimals than the store allows) | the route answers 400 `perfguard_invalid` with `extra_order`; nothing is saved |
| Order whose status is not in `perfguard_check_statuses` | the route answers 409 `perfguard_not_checkable`; the field is not shown |
| Not allowed | 403 or 401 as everywhere; the field is not shown |

- [ ] Given an order of 50.00 total with one line 50.00 at cost 30.00, and "Extra cost for this order" of 4.00, when "Check again" runs, then X is 4.00, C′ is 34.00 and M is 16.00.
- [ ] Given the amount saved on a checked order, then the stored `_perfguard_cost` and `_perfguard_margin` are unchanged until "Check again".
- [ ] Given the values −1, 100,000.01, and 1.005 on a store with 2 decimals, then each answers 400 `perfguard_invalid` with `extra_order`, and nothing is saved.
- [ ] Given an order with no line cost and an amount of 4.00, then the status is `no_cost` and X is not added.
- [ ] Given a user without the capability, then the route answers 403 and the field is not shown.
- [ ] Given uninstall with "Keep data" off, then `_perfguard_extra_order` is gone from the posts storage and the HPOS order meta table; with it on, the key stays.

## 9. Design

- **Components** (19, one job each; CORE excluded): `Lifecycle` (requirements, compatibility declarations, activation, migrations, uninstall's site walk, privacy text), `Uninstall` (uninstall's direct deletes: Action Scheduler rows, HPOS order meta, the Screen Options user meta), `Cogs` (every call to WooCommerce's cost API and the feature check), `Money` (price excl. tax, margin, rounding, suggested price), `Rules\ProductRules` (the F1 table), `Rules\OrderRules` (the F3 table), `ProductChecker` (check one item, write its meta), `OrderChecker` (check one order, write its meta, fire the action), `Listeners` (product, status, tax, setting and feature hooks into the checkers and the pending set), `Jobs` (`CheckJob` and the daily schedule on CORE C5), `Settings`, `Admin\Screen` (the shell and the three tabs), `Admin\ProductsTable`, `Admin\OrdersTable`, `Admin\OrderBox`, `Status` (header, counts, Site Health, diagnostics content), `Rest`, `RestMeta` (removes our meta from WooCommerce's REST responses and webhook payloads, §13), `Cli` (with its helper `CliQueries`: the listing queries and rows).
- **CORE:** C1, C2, C3, C4, C5, C6, C8, C12, C13, C14. C7 is not used: the plugin makes no HTTP request. How CORE reaches this repo is settled when the repo is created. No third-party library.
- **Data.** No table of our own. Results live where WooCommerce keeps the product or order they describe.

| Setting / stored data | Where stored | Default | Removed on uninstall? |
| --- | --- | --- | --- |
| Product results: `_perfguard_status`, `_perfguard_price_ex`, `_perfguard_cost`, `_perfguard_margin_pct`, `_perfguard_sort` | product and variation meta (posts storage), through the product object | none | yes unless "Keep data" |
| Order results: `_perfguard_status`, `_perfguard_revenue`, `_perfguard_cost`, `_perfguard_margin`, `_perfguard_margin_pct`, `_perfguard_checked`, `_perfguard_reviewed` | order meta through the order object (the HPOS meta table, or post meta with the posts storage) | none | yes unless "Keep data" |
| Settings: `min_margin` (string, 0 to 95, 2 decimals), `daily` (bool) | option `perfguard_settings` (autoload off; one array) | `0`, on | yes unless "Keep data" |
| Extra cost typed on one order (v0.3, F12): `_perfguard_extra_order` | order meta through the order object (the HPOS meta table, or post meta with the posts storage); an amount only | none | yes unless "Keep data" |
| Keep data on uninstall | option `perfguard_keep_data` (autoload off) | off | yes |
| Schema version | option `perfguard_version` (autoload on; CORE C12) | set on activation | yes unless "Keep data" |
| Run state: last full check's time, checked and skipped counts, and error; whether a restart is requested | option `perfguard_state` (autoload off) | empty | yes |
| Pending set | option `perfguard_pending` (autoload off), at most 5,000 IDs | empty | yes |
| Job progress and lock | CORE C5 | none | yes |
| Event log | CORE C6, 30 days, cap 1,000 rows | empty | yes unless "Keep data" |
| Screen Options row counts: `perfguard_products_per_page`, `perfguard_orders_per_page` | user meta, under the bare key (core's `set_screen_options()`) | 20 | yes unless "Keep data" (on a network, unless any site keeps it) |

Queries: the Products tab and the header's product counts use `WP_Query` on post types `product` and `product_variation` with `post_status` `publish` and a `meta_query` on `_perfguard_status` (sorted by `_perfguard_sort` as `DECIMAL(10,2)`); the view counts are one prepared query grouping `_perfguard_status` values joined to published posts. WordPress's post meta table is indexed on `meta_key`; the budget of §10 is measured on the large fixture. Orders are queried only through `wc_get_orders()` with `meta_query`, `type` `shop_order`, `paginate` on. The posts storage drops `meta_query` with a `wc_doing_it_wrong` notice, so `Admin\OrdersTable::query()` carries the condition there: it adds a filter on `woocommerce_order_data_store_cpt_get_orders_query` just before its one call, which passes the condition through, and removes it in a `finally` right after. On HPOS, `meta_query` is used as is. The filter is scoped to that one call so it cannot change other order queries (§15 question 3). The order counts are one `wc_get_orders()` call per count with `return` `ids` and `limit` 1, reading the total. Nothing reads the orders tables directly, except uninstall (§14).

- **REST,** under `performant-guard/v1`. Every route needs the capability and the REST nonce; errors use CORE C4's shape. Tabs are rendered by the server; routes are for actions and progress.

| Method and path | Does | Refuses with |
| --- | --- | --- |
| `POST /check` | starts the full check (or requests its restart) | 409 `perfguard_cogs_off` |
| `POST /check/cancel` | stops the running `CheckJob` | 200 even when none runs |
| `POST /products/<id>/check` | checks one item now, returns its result | 404 `perfguard_not_found` when it is not a checked item (variable, grouped and external products included); 409 `perfguard_cogs_off` |
| `POST /orders/<id>/check` | checks one order now, returns its result | 404 `perfguard_not_found`; 409 `perfguard_cogs_off`; 409 `perfguard_not_checkable` when the order's status is not in `perfguard_check_statuses` |
| `POST /orders/<id>/review` (`reviewed`: true or false) | sets `_perfguard_reviewed` (keeping an existing time) or deletes it; 200 when nothing changes | 404 `perfguard_not_found`; 409 `perfguard_not_flagged` when the order is not flagged and `reviewed` is true |
| `GET /status` | job progress, the status header, counts | — |
| `POST /settings` | the Settings tab and "Keep data"; 200 when nothing changes; starts a full check only when `min_margin` really changed | 400 `perfguard_invalid` with the field |

- **Hooks for developers** (public API, STANDARDS N7). Filters: `perfguard_capability` (default `manage_woocommerce`); `perfguard_product_cost( float $cost, WC_Product $item )`; `perfguard_order_line_cost( float $cost, WC_Order_Item_Product $item )`; `perfguard_check_statuses( array $statuses )`. Actions: `perfguard_product_checked( int $item_id, string $status )` (only when the status changed); `perfguard_order_flagged( int $order_id, string $status )`.
- **Admin UI.** One submenu, WooCommerce → Dropshipping Guard (STANDARDS N2); the order box on WooCommerce's order edit screen. No dashboard widget, no admin-bar item, no column in WooCommerce's lists, no notice anywhere. `assets/admin.js` and `assets/admin.css` load only on our screen and the order edit screen.
- **Component → flows map.**

| Component (path) | Flows (§8) | Roles |
| --- | --- | --- |
| `src/Cogs.php`, `src/Money.php`, `src/Rules/ProductRules.php`, `src/ProductChecker.php` | F1, F2 | administrator, shop_manager |
| `src/Rules/OrderRules.php`, `src/OrderChecker.php` | F3, F4 | customer (checkout), administrator, shop_manager |
| `src/Listeners.php` | F1, F3 | administrator, shop_manager, customer (checkout) |
| `src/Jobs/*` | F1, F2, F6, §14 | administrator |
| `src/Settings.php` | F5, F1 (minimum margin) | administrator, shop_manager |
| `src/Admin/Screen.php`, `src/Admin/ProductsTable.php`, `src/Status.php` | F2, F5 | administrator, shop_manager, subscriber (refused) |
| `src/Admin/OrdersTable.php`, `src/Admin/OrderBox.php` | F4 | shop_manager, an `edit_shop_orders`-only role (box hidden) |
| `src/Rest.php` | F2, F4, F5 | administrator, shop_manager, subscriber and logged-out (refused) |
| `src/Cli.php` | F6 | shell user |
| `src/CliQueries.php` | F6 | shell user (read only; called by `Cli`) |
| `src/Lifecycle.php` | §11, §14 | administrator, network administrator |

## 9a. Design, v0.2

- **Components added (5, one job each; v0.1 has 18, so 23):** `SettingsRules` (validates the v0.2 extra-cost rules and currency rates; used by `Settings`), `Rules\ExtraCosts` (F7: the rules and an order's figures in, the extra cost out), `Admin\ListColumns` (F10: both columns, the sort clause and the setting), `Admin\AnalyticsReport` (F11: the report's registration, its script and its data), `Admin\SettingsForm` (the Settings tab's form: the v0.1 rows and the F7 to F10 sections; split from `Screen` to keep it under the file-size rule). Extended without a new class: `Money` (conversion at a rate), `Rules\OrderRules` (the v0.2 rows of F3), `OrderChecker` (R, C′ and conversion), `Settings` (the new keys; their validation is in `SettingsRules`), `Admin\Screen` (the shell and tabs), `Admin\SettingsForm` (the Settings tab's form, with the new sections), `Admin\OrderBox` (the extra rows), `Rest` (`GET /report`, the settings validation), `Status` (the new settings in diagnostics).
- **CORE:** no addition.
- **Data, v0.2.** No table and no new meta key. New keys in the existing option `perfguard_settings` (autoload off), so nothing changes in uninstall (§14):

| Key | Type | Default |
| --- | --- | --- |
| `ship_in`, `fees_in` | bool | off |
| `extra_rules` | list of at most 20 `{scope, id, fixed, percent, of}` (F7) | empty |
| `rates` | map of at most 20 currency code to rate (F9), with the time it was saved | empty |
| `columns` | bool (F10) | on |

A settings array stored by v0.1 lacks these keys; each read falls back to its default, so no migration is needed.
- **REST, v0.2.** `POST /settings` carries the new keys and answers 400 `perfguard_invalid` with the field's path; it starts no full check for them. Added: `GET /report` (F11), refusing with 400 `perfguard_range_too_large`, 400 `perfguard_invalid` (a date that does not parse), 403 and 401.
- **Hooks for developers, v0.2.** Filter `perfguard_extra_cost( float $extra, WC_Order $order )`, after the rules and before rounding; filter `perfguard_currency_rate( float $rate, string $currency )`, so a developer's own code can supply a rate; neither is called by us with data off the site.
- **Admin UI, v0.2.** Two columns (F10) and one report (F11) are the only additions outside our screen. Still no dashboard widget, no admin-bar item and no notice. `assets/analytics.js` loads only on WooCommerce's Analytics screen.
- **Component → flows map, v0.2.**

| Component (path) | Flows | Roles |
| --- | --- | --- |
| `src/Rules/ExtraCosts.php`, `src/Money.php`, `src/Rules/OrderRules.php`, `src/OrderChecker.php` | F7, F8, F9 | customer (checkout), administrator, shop_manager |
| `src/Admin/ListColumns.php` | F10 | administrator, shop_manager, a role with `edit_shop_orders` only (column hidden) |
| `src/Admin/AnalyticsReport.php`, `src/Rest.php` | F11 | administrator, shop_manager, subscriber and logged-out (refused) |
| `src/Settings.php`, `src/Admin/Screen.php` | F7, F8, F9, F10 | administrator, shop_manager |
| `src/Admin/OrderBox.php`, `src/Rest.php`, `src/OrderChecker.php` | F12 (v0.3) | customer (checkout), administrator, shop_manager (field hidden without the capability) |

## 10. Performance budget

| Context | Budget | How measured |
| --- | --- | --- |
| Front-end pages, cart and checkout pages (active vs inactive) | +0 queries, and no script, style or markup of ours (PR gate); time judged nightly | QUALITY.md §5 and the org pain suite's front-end check, on the classic and block cart and checkout |
| The request that moves an order to processing, on hold or completed | 12 queries of ours or fewer; no HTTP request | a test on a checkout with the block and the classic template, and on an admin status change |
| Saving a simple product or a variation | 12 queries of ours or fewer; no HTTP request; at most one inline check per request | a test on the save request |
| `CheckJob` | 200 items or 20 seconds per batch | job runner test; the large fixture nightly |
| Our screen | Products tab 15, Orders tab 25, Settings tab 10 queries of ours or fewer; the order box 6; under 300 ms each (nightly) on the large fixture | large fixture: 2,000 products with variations, 20,000 orders (HPOS) |
| Our admin assets | `admin.js` 4 KB or less and `admin.css` 2 KB or less, gzipped; on our screen and the order edit screen only | the build's size check; the org suite's asset check |
| Autoloaded options | `perfguard_version` only, under 50 bytes | autoload test (STANDARDS §4.3) |

*A query of ours* is any query whose call stack passes through our namespace, including the queries WooCommerce or WordPress make inside a function we called (`wc_get_orders()`, `save_meta_data()`); the perf mu-plugin's per-caller count measures it. The Orders tab's 25 follow from its plan: the list (one paginated `wc_get_orders()` and the hydration of 20 orders), the two header counts of orders waiting for review, the grouped product count and our options. Only the current view shows a count; the other view links have none.

## 10a. Performance budget, v0.2

| Context | Budget | How measured |
| --- | --- | --- |
| Front-end pages, cart and checkout | unchanged: +0 queries, nothing of ours | as §10 |
| The request that moves an order to a checked status, with rules, shipping or fees, or a rate set | 14 queries of ours or fewer (§10's 12 plus 2); no HTTP request; the rules and rates are read from the one settings option already loaded | the same test as §10, with 20 rules and 20 rates set |
| WooCommerce's products list and orders list, with the column | 2 queries of ours or fewer per page of 20 rows; 0 when the setting is off | per-caller query count on a 20-row page, both order storages |
| Settings tab | 12 queries of ours or fewer | as §10 |
| `GET /report` | 8 queries of ours or fewer; at most 5,000 orders and 92 days; under 500 ms (nightly) on the large fixture | large fixture |
| `assets/analytics.js` | 8 KB or less gzipped, on the Analytics screen only | the build's size check; the org suite's asset check |
| `POST /orders/<id>/extra` (v0.3, F12) | 6 queries of ours or fewer; no HTTP request; no check runs in it | as §10, on the save request |
| Autoloaded options | unchanged: `perfguard_version` only | autoload test |

## 11. Compatibility

- **Versions:** the `PRODUCTION_PROFILE.md` floors and matrix; WooCommerce 10.3 or later, tested on the current release and the one before it. Without WooCommerce, or with an older one, CORE C1's requirement check disables the plugin cleanly with its Plugins-screen notice.
- **WooCommerce features:** declares compatibility with HPOS (`custom_order_tables`) and with the cart and checkout blocks (`cart_checkout_blocks`) through `FeaturesUtil::declare_compatibility` on `before_woocommerce_init`. Orders are read and written only through `WC_Order` and `wc_get_orders()`; the suite runs with HPOS on (sync off), HPOS on with sync on, and the posts storage. The plugin adds nothing to the cart or the checkout, as blocks or as classic templates; the order check runs on the status change in either case.
- **Cost of Goods Sold:** read only through WooCommerce's documented methods (`get_cogs_total_value()` on products, `get_cogs_value()` on order items) and the feature check. The plugin never switches the feature on or off; it links to WooCommerce's setting.
- **Products:** simple products and variations are checked; a variable product's own row is never shown, its variations are. Grouped, external and other types are skipped. A type added by another plugin is checked only when `is_type( 'simple' )` or `is_type( 'variation' )` is true for it.
- **Taxes and rounding:** prices entered including or excluding tax, taxable and non-taxable items, tax classes (standard, reduced, zero), compound rates (through `WC_Tax`), all at the store's base address; amounts rounded half up to the store's decimals, the suggested price rounded up. Order lines use WooCommerce's stored line totals, which already exclude tax.
- **Currency:** one store currency. An order in another currency (a currency-switcher plugin) is `other_currency`; WooCommerce's cost feature does not convert currencies (§16).
- **Capabilities:** `manage_woocommerce` for the screen, the routes, WP-CLI and the order box.
- **Runs alongside** the factory conflict set, plus ALD, AliNext and Cost of Goods for WooCommerce: with each active, the lifecycle suite passes and nothing of theirs (options, tables, product or order meta) is read or changed. With Cost of Goods for WooCommerce active, this plugin still reads only WooCommerce's own field.
- **Multisite:** supported, each site with its own settings and results. Network activation creates nothing on the other sites; on a site with WooCommerce and no `perfguard_version`, `Lifecycle` sets the site up (options, the daily schedule, a full check when Cost of Goods Sold is on) the first time our screen is opened or one of our WP-CLI commands runs there. Listeners on such a site do nothing until then (they read the autoloaded `perfguard_version`, which costs no query). A site without WooCommerce gets no menu and no hooks beyond the requirement check. No network screen.
- **Editors, shortcodes, widgets, blocks:** none added.

## 12. Tests that prove it

**The guard lab.** The plugin makes no outside request, so the lab needs no stand-ins for services: the product fixture `tests/fixtures/guard` sets the store to Canada (Ontario) with a 13% standard rate, a 5% reduced class, a zero-rate class and one compound rate, prices entered **excluding** tax and a minimum margin of 20; turns Cost of Goods Sold on; and creates the published simple products "Free sample" (price 0.00, cost 5.00), "Below cost tee" (20.00, cost 22.00), "Thin margin mug" (50.00, cost 45.00), "Sale poster" (30.00, sale price 15.00 from tomorrow, cost 18.00), "Good hoodie" (25.00, cost 18.00: `ok`, 28.00%) and "No cost cap" (30.00, no cost), the orders of F3's worked-examples table (rows with other store settings are set up in their own tests), a variable product with inheriting, own and additive variation costs (every variation priced to be `ok`), a draft, a trashed product, a grouped and an external product, and orders placed through the checkout block, the classic checkout, the admin and the REST API, one in another currency. A request log records every HTTP request the site and the browser make. The QUALITY.md large fixture serves the nightly budgets.

| Pain # / flow # | Test (type, file) | Passes when |
| --- | --- | --- |
| P1, F3 | PHPUnit `Rules/OrderRulesTest`, `OrderCheckerTest`; Playwright `checkout.spec` (block and classic) | every F3 worked example; checked once, in the request that moves the order |
| P2, F1, F2 | PHPUnit `MoneyTest`, `Rules/ProductRulesTest`, `ProductCheckerTest`, `Jobs/CheckJobTest` | every F1 worked example; re-check on save, on a parent's cost change, after a tax-rate change, daily |
| P3, Must never 4 | PHPUnit `ProductRulesTest`, `OrderRulesTest` | a cost of 0 gives `no_cost`, never `ok`; a line without cost is outside R and C |
| P4, Must never 5 | large fixture, nightly; `CheckJobTest` | every batch within §10; a save checks one item inline |
| Must never 1 | PHPUnit `SnapshotTest` over every flow | product and order data outside `_perfguard_*` unchanged |
| Must never 2 | Playwright `checkout.spec`; PHPUnit `OrderCheckerTest` (forced exception) | nothing of ours on cart and checkout; the order completes when the check throws; the query budget holds |
| Must never 3 | request log in every suite | no HTTP request from the site, in any flow, cron run or screen |
| Must never 6 | PHPUnit `OrderCheckerTest`; the leftover scan | our order meta holds only the keys of §9, with numbers, slugs and times |
| Must never 7 | conflict run with ALD, AliNext, Cost of Goods for WooCommerce | no read or write of their options or meta (query log by caller) |
| F4 | Playwright `order-box.spec`, `orders-tab.spec` (HPOS on, sync on, posts storage) | every F4 criterion |
| F5 | Playwright `screen.spec`, `permissions.spec`, `a11y.spec`; PHPUnit `StatusTest` | the status-header table; 401, 403, 404 and 409 answers; axe-core clean |
| F6 | PHPUnit `CliTest` | outputs and exit codes |
| §11 | the org pain suite with WooCommerce absent and at 10.2 | the plugin disables itself cleanly with the notice |
| §14 | upgrade and uninstall suites (CORE C12, C14) | the leftover scan finds no `perfguard` option and no `_perfguard_` meta in post meta or the HPOS meta table after uninstall; with "Keep data", the results remain |

Edge cases to test, each with its expected result: a price of 0 with a cost (`below_cost`, sort −999999, margin % empty); a non-taxable product in a store that enters prices with tax (price excl. tax equals the price); a zero-rate class (the same); a compound rate (price excl. tax from `WC_Tax`, checked against a hand calculation in the test); a variation whose parent is a draft (`not_for_sale`); a disabled variation (post status `private`: `not_for_sale`); an expired sale whose sale price WooCommerce has not yet cleared (still flagged `sale_below_cost` while the sale price differs from the price, a known limit); an order with only a fee line (`no_cost`); an order whose product was deleted later (the box still shows the recorded line); a status change from completed back to processing (no re-check); Cost of Goods Sold switched off and on (checks pause, then a full check starts); the job runner on Action Scheduler and on plain WP-Cron; a 5,001st pending ID (a full check instead).

## 12a. Tests that prove it, v0.2

The guard lab gains: orders paid with two gateways and shipped by two methods, an EUR order and a GBP order on the CAD store, an order with a shipping line and a fee line, and a custom role with `edit_shop_orders` and `edit_products` only.

| Flow # | Test (type, file) | Passes when |
| --- | --- | --- |
| F7 | PHPUnit `Rules/ExtraCostsTest`, `OrderCheckerTest` (rules) | every F7 criterion, rounding included |
| F8 | PHPUnit `Rules/OrderRulesTest`, `OrderCheckerTest` (switches) | every F8 criterion; both off equals F3's table |
| F9 | PHPUnit `MoneyTest`, `OrderCheckerTest` (rates) | every F9 criterion; the request log shows no HTTP request |
| F7 to F9 settings | PHPUnit `SettingsTest`; Playwright `settings-v02.spec` | each invalid value answers 400 `perfguard_invalid` with its field path; valid values save, and none starts a check |
| F10 | PHPUnit `ListColumnsTest`; Playwright `list-columns.spec` (HPOS on, sync on, posts storage) | every F10 criterion, the query count per page |
| F11 | PHPUnit `RestReportTest`; Playwright `analytics.spec` | every F11 criterion; axe-core clean on the report |
| Must never 1 | `SnapshotTest` extended to the v0.2 flows | product and order data outside `_perfguard_*` unchanged, the columns, the report and settings saves included |
| Must never 3 | the request log | no HTTP request from rates, rules, columns or the report |
| Must never 6 | `OrderCheckerTest` leftover scan | no new order meta key in v0.2; the stored keys are those of §9 and, from v0.3, `_perfguard_extra_order` (F12) |
| §14 | the uninstall suite, unchanged | no `perfguard` option and no `_perfguard_` meta left; the new settings go with `perfguard_settings` |
| F12 (v0.3) | PHPUnit `Rules/ExtraCostsTest`, `OrderCheckerTest` (extra cost on one order); Playwright `order-box.spec` (HPOS on, sync on, posts storage) | every F12 criterion; the uninstall suite with `_perfguard_extra_order` set, with and without "Keep data" |

Edge cases to test, each with its expected result: a percentage rule on an order whose total is 0 (amount is the fixed part only); a gateway id with capital letters or spaces (refused); a shipping rule on an order with two shipping lines of the same method (applied once); a fee line only, no shipping, with "fees" on (R gains the fee); a refund after the check (unchanged); the rate saved with six decimals and a line of 0.01; a rule that outlives its gateway; the sort on a store of 5,000 products where 1 has a result (all 5,000 listed); the report on a range with a deleted order (the order is skipped); a request to the report with an end date before the start (400 `perfguard_invalid`).

## 13. Privacy, security and outside connections

- **Requests made by the site itself:** none. The readme's "External services" section says: "This plugin does not connect to any outside service." Nothing is ever sent to us. No account, no card, no email address asked for.
- **Requests made by a browser:** none beyond the site's own admin screens; no third-party script, style or font.
- **Personal data stored:** none. The order meta holds amounts, a status, and the times of the check and of "Mark as reviewed", not who pressed it. The event log (option `perfguard_events`, 30 days, at most 1,000 entries) holds order numbers and our own codes. WooCommerce's own exporter and eraser cover the order; when WooCommerce anonymises an order, our amounts carry nothing personal. So no exporter or eraser is registered; `Lifecycle` registers privacy-policy text (CORE C13) saying the plugin stores cost and margin figures about products and orders and nothing about customers, and contacts no outside service.
- **Security beyond STANDARDS §3:** every route and the box check `manage_woocommerce` (filterable) and the REST nonce; the order and product ids in routes are checked to be what the route expects before anything is read. Costs and margins are never shown on a page a customer can reach. Our meta keys are removed from WooCommerce's own REST responses and webhook payloads for products, variations and orders (filters `woocommerce_rest_prepare_product_object`, `woocommerce_rest_prepare_product_variation_object`, `woocommerce_rest_prepare_shop_order_object`), so they are never sent to an address the owner set for something else.

- **v0.3:** no new personal data. The extra cost typed on an order is an amount in our own meta key (F12); the REST strip above covers `_perfguard_extra_order` with the other keys, and no outside request is made.
- **v0.2:** no new personal data and no outside request. Settings hold amounts, rates and gateway or shipping-method ids, which are store configuration, not customer data. The columns and the report show stored results to users with the capability only.

## 14. Install, upgrade, deactivate, uninstall

- **Activate:** the requirement check; sets `perfguard_version` when absent; adds the default settings only when `perfguard_settings` is absent, so a reactivation, or a reinstall after "Keep data", keeps the owner's settings; schedules the daily check; starts a full check when Cost of Goods Sold is on. Makes no request and shows no notice.
- **Upgrade:** versioned, idempotent migrations keyed on `perfguard_version` (CORE C12); v0.1 is the first version.
- **Deactivate:** unschedules the daily check and stops `CheckJob`. Keeps everything else. The order box and our screen disappear with the plugin; WooCommerce's own data is untouched.
- **Uninstall:** deletes every option of §9, the scheduled jobs and the event log; deletes our meta keys from products, variations and orders in the posts storage with `delete_post_meta_by_key()`, and from the HPOS order meta table (the table WooCommerce names `{prefix}wc_orders_meta`, when it exists, whether or not WooCommerce is active) with one prepared `DELETE … WHERE meta_key IN (…)` per batch of 10,000 rows, because loading every order to delete seven keys would not finish on a large store. With "Keep data" ticked, the product and order results (and `_perfguard_extra_order`, F12), the settings, `perfguard_version` and the event log stay; scheduled jobs, run state and the pending set are removed. The scheduled jobs are our Action Scheduler actions of every status (pending, in progress, complete, failed, canceled) and our `perfguard` group row; Action Scheduler has no call to delete a group, so that one row, which exists only because we scheduled into it, goes with a prepared delete on its slug once our actions are gone. This is our data, not another plugin's (§6.7). The Screen Options row counts (user meta `perfguard_products_per_page`, `perfguard_orders_per_page`) go too, unless Keep data is on.
- **Multisite:** as §11; uninstall walks the sites 100 at a time. User meta is shared by the network, so the row counts are deleted once, after the walk, and stay if any site has Keep data on.

- **v0.2 upgrade and uninstall:** no migration (§9a: a missing key reads as its default) and no change to uninstall (no new option, no new meta key).
- **v0.3 upgrade and uninstall:** no migration (a missing `_perfguard_extra_order` means no extra cost). Uninstall deletes `_perfguard_extra_order` with the other order results, from the posts storage and the HPOS order meta table, unless "Keep data" is on; it adds no option.

## 15. Open questions

1. **Does `save_meta_data()` on a product leave its `date_modified` alone and fire no product save hook?** *Answered in milestone 1: yes. `ProductCheckerTest` shows that after a check writes meta, the product's `post_modified_gmt` is unchanged and `woocommerce_update_product` did not fire again, so results are written through the product object.*
2. **With HPOS and compatibility sync on, does `save_meta_data()` on an order reach the posts copy?** *Answered in milestone 2: yes. `OrderCheckerTest` creates the lab orders with HPOS on and sync on, checks one, and `get_post_meta( $id, '_perfguard_status', true )` on the posts copy carries the status, so results are written through `save_meta_data()` alone, with no `$order->save()`.*
3. **Does `wc_get_orders()` with `meta_query` give the same results with the posts storage as with HPOS?** *Answered in milestone 2, with a workaround: no. Plain `meta_query` does not work on the posts storage, because WooCommerce drops it with a `wc_doing_it_wrong` notice. With the scoped filter on `woocommerce_order_data_store_cpt_get_orders_query` that §9 describes, `OrdersTableTest::test_same_results_with_every_storage` shows the same orders in the same order on the posts storage, HPOS with sync off and HPOS with sync on. This follows the lead's decision on #42 (2026-12-24 11:15).*
4. **The exact hook names for a tax rate added, changed or deleted, for the Cost of Goods Sold switch changing, and the three `woocommerce_rest_prepare_*` filters of §13**, read from WooCommerce's source; and that `woocommerce_order_status_<status>` fires for an order created directly in that status (F3). *Answered in milestone 2: it does; an order created through `POST /wc/v3/orders` with status `processing` is checked, and `OrderListenersTest` asserts it.* *Answered in milestone 3 for tax rates and the switch, read from WooCommerce's source: `woocommerce_tax_rate_added`, `woocommerce_tax_rate_updated` (both with the ID and the rate) and `woocommerce_tax_rate_deleted` (the ID), fired by `WC_Tax`; the switch is the option `woocommerce_feature_cost_of_goods_sold_enabled` (`FeaturesController::feature_enable_option_name()`), stored with `update_option()` by `change_feature_enable()`, so `update_option_…` and `add_option_…` fire. The three `woocommerce_rest_prepare_*` filters stay open until milestone 4.* *Answered in the RestMeta change (#64): read in WooCommerce's source, its REST controllers apply `woocommerce_rest_prepare_{$this->post_type}_object` (for example `includes/rest-api/Controllers/Version3/class-wc-rest-refunds-controller.php`), giving `woocommerce_rest_prepare_product_object` (`product`), `woocommerce_rest_prepare_product_variation_object` (`product_variation`) and `woocommerce_rest_prepare_shop_order_object` (`shop_order`), each with `( WP_REST_Response $response, $object, WP_REST_Request $request )`. Webhook payloads for `wp_api_v2` and `wp_api_v3` are read through a REST request (`WC_Webhook::get_wp_api_payload()` calls `RestApiUtil::get_endpoint_data()`), so the filters cover them.*
5. **Whether WooCommerce's order cache must be cleared after uninstall's direct delete.** *Answered in milestone 4, read in WooCommerce 11.4.1's `OrdersTableDataStore` (`src/Internal/DataStores/Orders/OrdersTableDataStore.php`): yes, it can. It caches order data, meta included, in the group `orders_data` (`get_cache_group()`) and the meta in the group `orders`, and nothing in the direct delete clears them. After the delete, uninstall calls `wp_cache_flush_group()` for both groups when `wp_cache_supports( 'flush_group' )`, and does nothing otherwise (never `wp_cache_flush()`).*

## 15a. Open questions, v0.2

6. **The hook names for a column in the HPOS orders list and in the posts-storage orders list, and for a sortable column and the sort query of the products list; and the ids of WooCommerce's payment gateways and shipping methods for the Settings tab's lists.** The Settings tab's lists (answered, read from WooCommerce's source): payment gateways from `WC()->payment_gateways()->payment_gateways()` (every registered gateway, enabled or not, keyed by id) and shipping methods from `WC()->shipping()->get_shipping_methods()` (keyed by method id). *Answered in milestone 7, read in WooCommerce's source (`src/Internal/Admin/Orders/ListTable.php`, `includes/admin/list-tables/abstract-class-wc-admin-list-table.php`) and WordPress's:* the products list uses `manage_edit-product_columns` (WordPress's per-screen filter, which runs after WooCommerce's own `manage_product_posts_columns`), `manage_product_posts_custom_column` (column, post ID) and `manage_edit-product_sortable_columns`; the sort is applied to the main query of the products list when `orderby=perfguard_margin` (`pre_get_posts` marks it, `posts_clauses` joins `_perfguard_sort` and orders by it with a product that has no result last in both directions; no meta clause is used, so no product drops out). The HPOS orders list uses `manage_woocommerce_page_wc-orders_columns` and `manage_woocommerce_page_wc-orders_custom_column` (column, order object); the posts-storage list uses `manage_edit-shop_order_columns` and `manage_shop_order_posts_custom_column` (column, post ID). The hooks are added on `admin_init` when the user has the plugin's capability; the `columns` setting is read by each hook when a list asks for its columns, not on `admin_init`, because the option is not autoloaded and every other admin screen must stay at +0 queries (§10, the org suite).
7. **How a report is added to WooCommerce's Analytics (the script handles it depends on, and how a report receives the date range), and that this needs no dependency beyond `@wordpress/scripts`.** *Answered in milestone 8, read in WooCommerce 11.4.1's source: the menu item is added by the PHP filter `woocommerce_analytics_report_menu_items` (`src/Internal/Admin/Analytics.php`, `get_report_pages()`; items are `id`, `title`, `parent` = `woocommerce-analytics`, `path` = `/analytics/<report>`). The report itself is added by the JS filter `woocommerce_admin_reports_list` (`wp.hooks.addFilter`, in the bundle `assets/client/admin/app/index.js`; each item is `{ report, title, component, navArgs: { id } }`, and the page opens at `path=/analytics/<report>`). The component receives `query` (the URL query: `period`, `compare`, `after`, `before`) and `path`; `wc.date.getCurrentDates( query, defaultRange ).primary` gives the range as moment objects, and `wc.components.ReportFilters` is WooCommerce's own date-range picker, which changes the URL query. The script's handles are `wp-hooks`, `wp-element`, `wp-i18n`, `wp-api-fetch`, `wc-components` and `wc-date` (registered in `src/Internal/Admin/WCAdminAssets.php`), all loaded by the Analytics screen already, so the script is plain JavaScript with no npm or Composer dependency. It is enqueued on the `woocommerce_page_wc-admin` screen only. Analytics is on unless the option `woocommerce_analytics_enabled` is `no`.*

## 16. Sources

- ALD – Dropshipping and Fulfillment for AliExpress and WooCommerce: https://wordpress.org/plugins/woo-alidropship/ (version 2.2.8, 8,000+ installs, ratings by star, requirements, free and paid features; read 2026-12-19). Last-updated 2026-11-20 from factory `research/performant-dropshipping-guard.md` (API, 2026-12-06).
- AliNext: https://wordpress.org/plugins/ali2woo-lite/ (version 3.7.7, 3,000+ installs, ratings by star, requirements, Lite and Pro features, FAQ on manual order processing; read 2026-12-19 from a copy stored that day). 4,000+ installs from the factory research (API, 2026-12-06).
- CJdropshipping: https://wordpress.org/plugins/cjdropshipping/ (version 1.0.0, 3,000+ installs, tested up to 5.8, 16 five-star ratings, features; read 2026-12-19 through the Italian directory page of the same plugin). Last-updated 2022-03-02 from the factory research.
- Cost of Goods: Product Cost & Profit Calculator for WooCommerce: https://wordpress.org/plugins/cost-of-goods-for-woocommerce/ (version 4.2.6, 8,000+ installs, ratings by star, free and Pro features; read 2026-12-19).
- WooCommerce Cost of Goods Sold, user documentation: https://woocommerce.com/document/woocommerce-cost-of-goods-sold-cogs/ (where to switch it on, simple and variable products, a variation inherits or overrides the parent's cost, the cost "defaults to zero if not set", the Cost column on orders, CSV import and export, a separate cost plugin can show separate fields; read 2026-12-19 from a copy of 2026-12-18).
- WooCommerce developer blog, COGS out of beta: https://developer.woocommerce.com/2025/05/21/cost-of-goods-soldcogs-is-ready-to-blossom-out-of-beta-this-summer/ (feature id `cost_of_goods_sold` and its check through `FeaturesController`, off by default; `get_cogs_value`, `get_cogs_effective_value`, `get_cogs_total_value`; zero and null equivalent; variation inheritance and the additive flag; order and order item methods, item value is unit cost times quantity; costs saved with the order; REST fields; read 2026-12-19 from a copy of 2026-12-16).
- WooCommerce 10.3 release post: https://developer.woocommerce.com/2025/10/22/woocommerce-10-3-cogs-comes-to-core-and-mcp-beta/ ("COGS is now officially available in WooCommerce core"; read 2026-12-19).
- WooCommerce developer blog, COGS in core: https://developer.woocommerce.com/2024/12/04/cogs-in-core/ (cost at the time of purchase, recorded as order item meta; multiple currencies not supported initially; cost entered without VAT; read 2026-12-19 from a copy of 2026-12-12).
- WooCommerce HPOS recipe book: https://developer.woocommerce.com/docs/features/high-performance-order-storage/recipe-book/ (declaring compatibility; order meta through the order object; the meta box screen id and callback for both storage modes; direct queries discouraged; read 2026-12-19).
- WooCommerce order query improvements: https://developer.woocommerce.com/docs/features/high-performance-order-storage/wc-order-query-improvements/ (`meta_query` in `wc_get_orders()`; read 2026-12-19 from a copy of 2026-12-18).
- Forum threads in §3, each read 2026-12-19: Shopify Community "Supplier Issues" and "How to handle a price increase from my supplier?"; WordPress.org support for ALD, "Will this plugin Synchronize product stock and prices?" and "Inaccurate prices and stock".
- Low-star review themes: factory `research/performant-dropshipping-guard.md` (60 reviews, 2026-12-06).
