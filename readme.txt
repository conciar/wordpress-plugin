=== Conciar ===
Contributors: conciar
Tags: booking, woocommerce, inventory, hotel, appointments
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connect your website to Conciar: booking pages, lead forms, and products, stock and orders for WooCommerce.

== Description ==

[Conciar](https://conciar.com) is software to run a shop, hotel, studio, restaurant or professional practice. This plugin connects your WordPress site to it.

You need a Conciar account. Sign in with it and choose your business. What you can use depends on the packages you have at Conciar.

* **Hotel, Studio, Restaurant:** a page where visitors book a room, an appointment or a table.
* **Professional:** your Conciar lead forms on your site. Paid WooCommerce orders are recorded in Conciar.
* **Studio:** paid WooCommerce orders are recorded in Conciar.
* **Store:** products, stock and orders are kept in sync with WooCommerce. You choose where you manage your products: in WooCommerce or in Conciar. Conciar counts the stock for your till and your web shop together.
* **Store, Professional, Studio:** customers can pay in your WooCommerce shop with the payment methods you have in Conciar, at your own Mollie or Buckaroo account.

The [manual](https://docs.conciar.com/en/manage/wordpress) explains everything step by step. The source code is on [GitHub](https://github.com/conciar/wordpress-plugin).

Use the "Conciar" block, or the shortcode `[conciar type="hotel"]`. Types: `hotel`, `studio`, `restaurant`, `form`. Options: `button` (its text), `open="yes"` (open right away) and, for forms, `form` (its number).

== Installation ==

1. Install and activate the plugin.
2. Open Conciar in the menu and choose "Connect to Conciar".
3. Sign in with the email and password you use for my.conciar.com and choose your business.
4. Create a page for your visitors, or choose where you manage your products.

== Frequently Asked Questions ==

= Does this site get my Conciar password? =

No. You sign in on Conciar's own page. The site gets a key that only works for this plugin. You can end it here or in Conciar under Settings, Security, Logged-in devices.

= How are products matched? =

By SKU, once. After that they stay linked, also when you change the SKU. A product without a SKU can't be matched and is added as a new one.

= Can customers pay through Conciar? =

Yes, with the Store, Professional or Studio package. Set up Mollie or Buckaroo in Conciar, switch on "Conciar" in WooCommerce under Settings, Payments, and customers choose how to pay on Conciar's payment page. The money goes to your own Mollie or Buckaroo account. A refund you make in WooCommerce is paid back there too. Subscriptions and saved cards are not supported.

= What is not kept in sync? =

* Pictures go from Conciar to WooCommerce, not the other way.
* A partial refund of only an amount, without items, does not lower the order in Conciar.
* Stock that WooCommerce keeps for a variable product as a whole. Keep it per variation.
* Grouped and external products.

= Can I refund a WooCommerce order in Conciar? =

No, refund it in WooCommerce. Conciar then follows.

== Screenshots ==

1. Connect your site. You sign in on Conciar, not here.
2. Make pages for your visitors, and choose where you manage your products.
3. The Conciar block in the editor.

== External services ==

This plugin needs a Conciar account and connects to Conciar (conciar.com).

* **api.conciar.com** is used after you choose "Connect to Conciar". It receives your site's address and, when WooCommerce is used, your products and stock, and of orders: number, items, amounts, status, the customer's name and their note.
* **pay.conciar.com** is where customers go when they choose to pay through Conciar. For that, api.conciar.com receives the order's items, amounts and number, and the customer's name, before it is paid. Mollie or Buckaroo handles the payment itself.
* **widget.conciar.com** is loaded on pages with a Conciar block or shortcode. What visitors fill in there goes to Conciar.

[Terms](https://conciar.com/terms) and [privacy policy](https://conciar.com/privacy).

== Changelog ==

= 1.1.0 =
* Customers can pay WooCommerce orders with the payment methods you have in Conciar (Mollie or Buckaroo), and you can refund them from WooCommerce.

= 1.0.2 =
* The lead form is shown at its full height instead of only the top of it.

= 1.0.1 =
* Checked and cleaned up for the WordPress.org directory.

= 1.0.0 =
* First version.
