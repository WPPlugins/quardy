=== Quardy ===
Contributors: quardy
Tags: loyalty, woocommerce, rewards, loyalty card, customers
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Credits your customers' Quardy loyalty cards for every paid order of your online shop.

== Description ==

Quardy is a loyalty card for local businesses. This plugin links your WooCommerce online shop to your Quardy account: your customers enter their card code at checkout, and every paid order adds to their loyalty card, in store and online alike.

The plugin is a connector to the Quardy service (https://quardy.app): the loyalty cards, their Apple Wallet and Google Wallet passes and their balances are kept and updated by Quardy, not by your site. It does nothing without a Quardy account.

* **Card code at checkout**: a field in the cart and checkout (block and classic) checks the code as soon as it is typed. Nothing ever slows down or blocks an order, even if Quardy cannot be reached.
* **Automatic credit**: when an order is paid, Quardy adds the amount of the products (after discounts, tax included, without shipping or fees) to the customer's card, in the background.
* **Refunds and cancellations**: the card is updated by itself when an order is refunded or cancelled.
* **Works with your program**: stamp card, points card, cashback card or membership card, as set up in the Quardy app.
* **Compatible** with High-Performance Order Storage and the Cart and Checkout blocks.
* **Translation-ready**: translations are delivered by WordPress.org (translate.wordpress.org).

You need a Quardy account with the online shop, included in Quardy Pro+: subscribe to Pro+ in the Quardy app.

== Installation ==

1. Install and activate WooCommerce, then this plugin.
2. Go to WooCommerce > Quardy and click "Connect my Quardy account".
3. Sign in to Quardy, choose your business, then come back to your site.
4. That's it: the card code field now appears at checkout.

Your site must use HTTPS to connect to Quardy.

== Frequently Asked Questions ==

= Where do my customers find their card code? =

On the back of their Apple Wallet pass, in the details of their Google Wallet card, or in the Quardy app (card options, "My card code"). The field at checkout links to a help page that explains it, in the language of your site.

= Can rewards be used online? =

No. Rewards can be used in store only: the plugin adds purchases to the card, but it does not apply any discount to your online shop.

= What happens if Quardy is unreachable at checkout? =

The order goes through normally. The card code is kept with the order and the credit is sent in the background, retried for a while and noted on the order if it cannot be done.

= Which amount is credited? =

The products of the order after discounts, tax included, without shipping costs and fees. A refund removes the matching share from the card.

= Does the plugin send my customers' personal data to Quardy? =

No name, email address, postal address or phone number is ever sent. See "External services" below for the exact list.

= I copied my site to another address (staging, clone). Is the copy crediting cards? =

No. The connection belongs to the address your site had when you connected it. At any other address the plugin does nothing: no card code field, nothing sent to Quardy, and a notice in WooCommerce asks you to connect that address or to disconnect it. Disconnecting a copy does not affect the original site.

= I moved my site to a new address. What do I do? =

Reconnect it: go to WooCommerce > Quardy on the site at its new address and click "Connect my Quardy account". Until then, the plugin stays paused at the new address (no card code field, nothing sent), like on a copy of the site. Then remove the old address from the Quardy app: Tools tab, "Online shop integration", "Disconnect" next to the old address. A refund of an order credited before the move is not removed from the card by itself: adjust the card from the Quardy app if needed.

= What is removed when I delete the plugin? =

The connection to Quardy (key and settings) and the pending background tasks. The notes and the card code kept on your orders and customers stay, they are your shop's data.

== External services ==

This plugin connects to the Quardy service (https://quardy.app), which runs the loyalty cards of your business. The connection is made from your server to Quardy's API, only once your site is connected to your Quardy account (API address: https://mcp.quardy.app).

**What is sent, and when**

* When an order is paid: the card code the customer entered, the amount, the currency, the order id and number, and the payment date. If Quardy's answer was lost, the same order is sent again later (about once an hour, for paid orders of the last 30 days): Quardy credits it only once.
* When an order is refunded or cancelled: the order id, the total refunded amount and whether the whole order is refunded or cancelled. The card code is not sent again.
* When the customer types a card code at checkout, to check that it exists: the card code, the cart amount, the currency and the customer's IP address (the IP address is used only to limit the number of attempts).
* When you connect or disconnect your site, or open the plugin page: the site address and the connection key, to link your site to your Quardy business and read its settings.
* In the background, about once an hour while your site receives visits: the connection key only, to read the connection state (online shop enabled or not, your business's settings). No customer data is sent.

No customer name, email address, postal address or phone number is ever sent.

The link "Create my card" under the card code field is optional (off by default). It is an ordinary link to your business's Quardy page: the plugin sends nothing when it is shown.

Quardy's terms of use: https://quardy.app/cgu
Quardy's privacy policy: https://quardy.app/privacy

== Changelog ==

= 1.0.3 =
* Translations now come from translate.wordpress.org.
* The "WooCommerce is missing" notice only shows on the Plugins screen.

= 1.0.2 =
* The online shop is included in Quardy Pro+: subscribe to Pro+ in the Quardy app to enable it.

= 1.0.1 =
* Clearer card code box: errors in red, a recognized card in green, only "Remove" once a code is applied.
* "Settings" link in the plugins list.

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.0.3 =
Translations delivered by WordPress.org.

= 1.0.2 =
The online shop is included in Quardy Pro+.

= 1.0.1 =
Clearer card code box at checkout.

= 1.0.0 =
First release.
