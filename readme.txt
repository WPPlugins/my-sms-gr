=== my-sms.gr – SMS & Viber Notifications for WooCommerce ===
Contributors: jksoftware
Tags: sms, viber, woocommerce, order notifications, my-sms
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Requires Plugins: woocommerce
WC requires at least: 8.9
WC tested up to: 11.3
Stable tag: 1.3.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Send SMS and Viber order updates and opt-in marketing campaigns to your WooCommerce customers through your my-sms.gr account.

== Description ==

my-sms.gr – SMS & Viber Notifications for WooCommerce connects your WooCommerce shop to your [my-sms.gr](https://my-sms.gr/) account (API v2) so you can keep customers informed and run opt-in campaigns, all from the WordPress admin.

**Trademarks and disclaimer**

This plugin is not affiliated with, endorsed by or sponsored by Viber or Rakuten Viber, WooCommerce or Automattic. "Viber" and "WooCommerce" are trademarks of their respective owners. my-sms.gr is a service of JK Software.

**Features**

* Customer notifications for every order status, including custom statuses, with a message template per status and variables such as `{first_name}`, `{order_number}`, `{order_total}`, `{tracking_number}`.
* Channels: SMS, Viber, or Viber with automatic SMS fallback.
* Admin notifications to one or more mobile numbers for new orders, cancelled orders, and low or out-of-stock products.
* Bulk action on the orders list: send one transactional message to the customers of the selected orders (up to 1000 per run), with preview, background sending and a results screen.
* Send a single message from the order edit screen. Every message is recorded as a private order note.
* Marketing campaigns to customers who ticked an opt-in box at checkout (classic checkout and the Checkout block) or in My Account. Filter by order dates, minimum spend, minimum number of orders and order statuses. Messages are sent in small background batches and always carry the unsubscribe link added by my-sms.gr.
* Greek mobile numbers are normalised automatically (+30, 0030, spaces and dashes).
* Live character and SMS part counter that understands how Greek text is billed.
* Compatible with High-Performance Order Storage (HPOS) and the Cart and Checkout blocks. Uses the Action Scheduler bundled with WooCommerce.
* Other plugins can send transactional messages with the `my_sms_send()` function or the `my_sms_send` action.
* Optional SMS when you add an order note with "Note to customer", with the note text in the `{note}` variable.
* Optional welcome message when a customer account is created (once per customer).
* Per-language message templates for WPML, Polylang and Polylang for WooCommerce shops.
* Tracking numbers of popular Greek courier plugins (ACS, ELTA, Geniki Taxydromiki, BOX NOW, Courier Center) are picked up for the `{tracking_number}` variable.
* Greek translation included. Privacy tools: personal data exporter and eraser for stored consent.
* Optional contact sync (off by default): customers who tick the marketing consent box are sent to my-sms.gr as contacts with their consent, and withdrawals are sent too. A background queue retries failures.
* Segments for campaigns in my-sms.gr: customers who bought a product or a category, customers who have not ordered for X days, and an abandoned cart segment.

**Good to know**

* Only Greek mobile numbers (69XXXXXXXX) can be messaged. Other numbers are skipped with a note on the order.
* Customer notifications are sent at most once per order and status.
* Every status is disabled until you switch it on, so nothing is sent by surprise.
* Campaigns need marketing support on your my-sms.gr account. The plugin checks this and disables campaigns when it is missing, so a promotional message is never sent without an unsubscribe link.
* Customers who unsubscribe through the link are skipped automatically and are not charged. The audience preview may therefore be slightly larger than the number of messages actually delivered.

== External services ==

This plugin sends messages through the my-sms.gr SMS and Viber gateway. It cannot work without it.

**What it is and when it is used.** The plugin calls the my-sms.gr API v2 (`https://my-sms.gr/api/v2`) only when needed: when you press "Test connection" or open the settings (account balance and sender names), when an order reaches a status you enabled, when an admin notification triggers, when you send a message from an order, when a campaign runs, and when another plugin on your site asks to send a message through this plugin (the `my_sms_send()` function). The campaign screen also checks once an hour whether your account supports marketing messages.

**What data is sent.** The recipient's mobile number, the message text (which can contain order details you put in the template, such as the customer's first name, order number and total), the selected sender name id, the channel, and your API token in the `Authorization` header. For campaigns it also sends a flag that the message is promotional. No site URL, version information or other tracking data is sent.

**Who receives it.** my-sms.gr, operated by JK Software.

* Terms of use: [https://my-sms.gr/terms](https://my-sms.gr/terms)
* Privacy policy: [https://my-sms.gr/privacy](https://my-sms.gr/privacy)

The default API address is `https://my-sms.gr/api/v2`. Nothing is sent to my-sms.gr until you enter an API token, and no message is sent until you switch on a status, an admin notification or a campaign.

The plugin can build tracking links for the courier companies ACS, ELTA Courier, Speedex and Geniki Taxydromiki and insert them into the message text. It only builds the link; it never contacts those websites. The link is opened only if the recipient clicks it.

The plugin makes no other remote requests and loads no external scripts, styles or fonts.

== Installation ==

1. Install and activate WooCommerce, then this plugin.
2. Go to WooCommerce > my-sms > Connection, paste your API token and save. Choose your sender name and channel, then press "Test connection".
3. On the Customer notifications tab, switch on the statuses you want and adjust the messages.
4. Optional: add recipient numbers on the Admin notifications tab, and create campaigns on the Campaigns tab.

== Frequently Asked Questions ==

= Where do I get an API token? =

In your my-sms.gr account, in the API section.

= Why was no message sent when I moved an order back to a status? =

A customer notification is sent only once per order and status. An order that goes processing, on-hold, processing receives the "processing" text once. Use the "my-sms: send message" box on the order screen to send another message manually.

= Which phone numbers work? =

Greek mobile numbers. +30 69X XXX XXXX, 0030 69X... and 69X... are all accepted. Other numbers are skipped.

= Does the plugin send marketing messages to every customer? =

No. Campaigns only go to customers who ticked the unchecked-by-default opt-in checkbox at checkout or in My Account. A later answer replaces an earlier one. Transactional messages (order status, admin alerts) do not need that consent.

= Why are campaigns disabled? =

Your my-sms.gr account does not yet support marketing messages with an unsubscribe link. The plugin checks this and shows a notice. Contact my-sms.gr support.

= What does it cost? =

Messages are charged by my-sms.gr according to your account's prices. The plugin itself is free. You get a notice when the balance is low or a message fails because of insufficient balance.

= Can I message several customers about their orders at once? =

Yes. On the orders list choose the bulk action "Send my-sms.gr message", write the text (order variables are replaced for every order), review the preview and send. It is meant for order related information such as a delay, not for promotions, and it does not check marketing consent or add an unsubscribe link. Landlines, invalid numbers and repeated numbers are skipped, and each order gets a note. At most 1000 orders per run; above 50 recipients you confirm the estimated number of messages. Use Campaigns for promotions.

= Can other plugins send messages? =

Yes. Call `my_sms_send( $to, $message, $args )` (returns an array on success or a WP_Error) or `do_action( 'my_sms_send', $to, $message, $args )`. It sends transactional messages with your configured token, sender name and channel and never sends marketing messages. The arguments, error codes and the `my_sms_pre_send` and `my_sms_sent` filters are documented in the code comments of `includes/my-sms-wc-functions.php`.

= When is a message sent for a note to the customer? =

Only when you enable it on the Customer notifications tab and add an order note with "Note to customer" (private notes are never sent). The note text is available as `{note}` and is cut at 300 characters. The same note text is sent once per order.

= When is the welcome message sent? =

When enabled, about a minute after a customer account is created, once per customer, and only if the account has a Greek mobile number in the billing phone (for example an account created at checkout). Accounts created from My Account without a phone get no message. The message uses the language the customer was browsing in.

= Does it work with WPML or Polylang? =

WPML and Polylang are supported. On the Customer notifications tab each status gets a Translations field per extra language. Orders in a language without a translation get the main message. The language of the order comes from WPML, from Polylang for WooCommerce (also with HPOS), or from Polylang on stores without HPOS. A `my_sms_wc_order_language` filter lets you supply the language for other setups.

= Which courier plugins are detected? =

When no tracking number is found by the usual keys, the plugin reads the voucher saved by the ACS, ELTA, Geniki Taxydromiki and Courier Center voucher plugins from ATH and by BOX NOW Delivery. On the Connection tab, "Tracking number meta key" offers the meta keys found on your last 20 orders, each with a sample value. Pick one, or leave it empty for automatic search. For the {tracking_url} link choose a ready link (ACS, ELTA Courier, Speedex, Geniki Taxydromiki) or type your own URL with `{tracking_number}` where the number goes. Your own URL always overrides the ready one. BOX NOW and ELTA post have no ready link, so enter your own. {tracking_url} stays empty when the order has no tracking number. Other couriers can be added with the `my_sms_wc_courier_adapters` filter.

= How does contact sync work? =

It is off until you switch it on in the Contacts & Segments tab. Only customers who ticked the marketing consent box (checkout, registration or My Account) are sent, with the consent source. Withdrawing consent, changing the phone number in My Account, deleting the account or a privacy erasure request are sent as well. Calls go through a queue (Action Scheduler) that retries with a growing delay.

= How does the abandoned cart segment work? =

It contains customers with marketing consent who left a cart or an unfinished order for the number of hours you set, for up to 7 days. Carts of logged-in customers need the WooCommerce persistent cart; pending, failed and checkout-draft orders are always used, and WooCommerce deletes draft orders after about a day. A later paid order removes the customer. The plugin never sends a message by itself: you pick the segment in a campaign at my-sms.gr.

= Can I change the API address? =

Developers can define `MY_SMS_WC_API_BASE` in `wp-config.php` (for testing). It is not a setting.

= What happens when a customer asks to erase their personal data? =

The WordPress eraser deletes the stored consent row and the plugin's order data for that email address. It keeps only a one-way hash of the mobile number (it cannot be turned back into the number and is never exported), so the number is not added to campaigns again by accident. If the same person later ticks the opt-in box again at checkout or in My Account, the hash is removed and the new consent is recorded.

= What happens to my data when I delete the plugin? =

Nothing, unless you tick "Delete all plugin data" on the Connection tab first. Order notes are never removed.

== Screenshots ==

1. Connection settings: API token, connection check with balance, default sender and channel.
2. Customer notifications: a message template for each order status, with variables, including custom statuses.
3. Admin notifications for new orders, cancellations and low stock.
4. Campaigns: opted-in customers, filters and promotional sending.
5. Order screen: send an individual SMS or Viber message and see the history as order notes.

== Changelog ==

= 1.3.0 =
* Added: bulk action "Send my-sms.gr message" on the orders list (classic and HPOS). Write one transactional message with order variables, check a preview (recipients, skipped orders, example, estimated messages) and send it in the background to the customers of up to 1000 selected orders. Each order gets a note; a results screen shows sent, skipped and failed. Not for promotions: no consent check and no unsubscribe link, use Campaigns for those.
* Added: separate Viber and SMS texts for every message sent through the selected channel (order statuses, order notes, welcome message, admin alerts and campaigns). Viber or Viber with SMS fallback shows a Viber field (up to 1000 characters) and an SMS field, each with its own character counter; SMS only and Viber only show one field. If a Viber text is left empty on the Viber channel, the SMS text is sent instead.
* Added: on upgrade the Viber text starts as a copy of your current SMS text (including translations and campaigns), so nothing you send changes.
* Changed: a Viber-only campaign also stores its text in the campaign message, so the campaign keeps a text if you switch it back to SMS.
* Fixed: any 2xx response from the my-sms.gr API with an empty or known status now counts as sent, instead of being reported as a failure.
* Fixed: if the upgrade of the Viber texts fails, it is retried at most once an hour and an admin notice is shown, instead of running on every request.
* Fixed: the "message too long" error of campaigns shows the real limit (970 characters, because the unsubscribe link uses about 30).
* Fixed: when a Viber translation is over the limit, the notice names the language.

= 1.2.0 =
* Added: contact sync with consent. Customers who opt in to SMS/Viber marketing (checkout, registration or My Account) are sent to your my-sms.gr contacts together with their consent; unticking the box in My Account withdraws it. Off until you enable it in the new "Contacts & Segments" tab.
* Added: initial sync of existing customers who already gave consent, with the original consent date.
* Added: customer segments kept up to date in my-sms.gr for use as a campaign audience: customers who bought a product or a category, customers who have not ordered for X days, and abandoned carts.
* Added: optional mobile number and consent checkbox on the registration form, and a consent checkbox in the account details.
* Changed: a phone change by the customer moves the consent to the new number; a phone change by an administrator only withdraws it from the old number.
* Changed: withdrawals and account deletions are always sent to my-sms.gr, even when sync is off, and the personal data eraser also removes queued data.
* Changed: sync runs in the background through Action Scheduler, so checkout never waits for my-sms.gr.

= 1.1.1 =
* Changed: display name is now "my-sms.gr – SMS & Viber Notifications for WooCommerce".
* Changed: admin notices are shown only on the plugin's own pages, are dismissible (also with the X button) and limited to three at a time.
* Changed: the "WooCommerce is required" notice is shown only on the Plugins screen and can be dismissed.
* Added: trademark and affiliation notice in the readme.
* Updated: new banner and translations.

= 1.1.0 =
* New: optional SMS for notes to the customer (`{note}` variable).
* New: optional welcome message for new customer accounts.
* New: language of the order is read from Polylang for WooCommerce, also with HPOS.

= 1.0.0 =
* First release.
* Tracking number meta key picker with samples from recent orders.
* Ready tracking links for ACS, ELTA Courier, Speedex and Geniki Taxydromiki, or your own URL.

== Upgrade Notice ==

= 1.3.0 =
Separate Viber and SMS texts for every message and a new bulk action to message the customers of selected orders. Your existing texts are copied, so nothing you send changes.

= 1.2.0 =
Contact sync with consent and customer segments (bought product or category, inactive customers, abandoned carts) for campaigns. Off until you enable it.

= 1.1.1 =
New display name, and admin notices now appear only on the plugin's pages and can be dismissed.

= 1.1.0 =
Optional SMS for customer notes and welcome SMS for new accounts. Polylang for WooCommerce support.

= 1.0.0 =
First release.
