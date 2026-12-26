=== Performant Dropshipping Guard ===
Tags: dropshipping, profit margin, cost of goods, below cost, woocommerce
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Warns you when a product or an order sells below what your supplier charges you, using WooCommerce's own cost field. Nothing leaves your site.

== Description ==

Performant Dropshipping Guard is for a dropshipping store that keeps its costs in WooCommerce's own Cost of goods field. When your supplier raises a price, it tells you which products now sell below cost, before the orders come in.

**What it checks**

* Every published simple product and variation: priced below cost, a scheduled sale below cost, under your minimum margin, or no cost entered.
* Every order when it becomes Processing, On hold or Completed: sold below cost, under your minimum margin, or no cost recorded.

**Where you see it**

* WooCommerce → Dropshipping Guard, with Products, Orders and Settings tabs.
* A Margin box on each order, with a Mark as reviewed button.
* A Margin column in WooCommerce's products list (sortable, worst first) and orders list.
* A Margin report in WooCommerce → Analytics: checked orders, revenue, cost and margin for the date range you pick, with a row per day.
* For a product under your minimum margin, the price to set to reach it, with a link to the product.

**What it never does**

* It changes no price, product, stock, coupon or order.
* It adds nothing to the cart, checkout or shop pages.
* It makes no outside request.
* A product with no cost is never called "OK".

It works beside any importer and reads no other plugin's data.

**Requirements:** WooCommerce 10.3 or later, with Cost of Goods Sold switched on in WooCommerce → Settings → Advanced → Features.

== Frequently Asked Questions ==

= Where does the cost come from? =

From WooCommerce's own Cost of goods field on the product or variation. This plugin has no cost field of its own.

= Cost of Goods Sold is off in WooCommerce, so there are no costs to check. =

Turn it on in WooCommerce → Settings → Advanced → Features, then enter a cost on your products.

= Why does a product say "No cost"? =

Its cost is 0 or empty. A missing cost is never treated as zero, so the product is left out of every margin and is never shown as OK.

= How is the margin worked out? =

For a product: the price excluding tax at your store's base address, and the margin as a percentage of that price. For an order: the product lines excluding tax, after discounts. Shipping and fees are not counted.

= Are orders placed before I installed it checked? =

No, there is no bulk check of old orders. WooCommerce records costs only on orders placed while Cost of Goods Sold is on. You can check any one order from its screen.

= Does it change my prices? =

No. It shows the price to set and links to the product. You change it.

= Does it slow down checkout? =

It adds nothing to checkout. The order check runs after the order exists, within a time budget, and an error in it never stops the order.

= For developers: hooks =

Filters:

* `perfguard_capability` (string `$capability`): who may see the screens, box and commands. Default `manage_woocommerce`.
* `perfguard_product_cost( float $cost, WC_Product $item )`: the cost used for a product or variation. Default: WooCommerce's cost of goods.
* `perfguard_order_line_cost( float $cost, WC_Order_Item_Product $item )`: the cost used for an order line. Default: the cost WooCommerce recorded with the order.
* `perfguard_check_statuses( array $statuses )`: the order statuses that start a check. Default: `processing`, `on-hold`, `completed`.

Actions:

* `perfguard_product_checked( int $item_id, string $status )`: after a check, only when the status changed.
* `perfguard_order_flagged( int $order_id, string $status )`: when an order becomes flagged (below cost or under your minimum margin).

== External services ==

This plugin does not connect to any outside service. It sends nothing to its authors.

== Privacy ==

The plugin stores cost and margin figures about your products and orders, and the time of each check and of Mark as reviewed (not who pressed it). It stores nothing about customers. No exporter or eraser is needed: WooCommerce's own cover the order.

== Changelog ==

= 0.1.0 =
* In development.
* The order box shows extra costs, shipping and fees counted, and the rate used for an order in another currency.
* A Margin column in WooCommerce's products and orders lists, on both order storages; it can be turned off.
* A Margin report in WooCommerce → Analytics, from the results already stored.
* Our meta keys are removed from WooCommerce's REST responses and webhook payloads for products, variations and orders.
