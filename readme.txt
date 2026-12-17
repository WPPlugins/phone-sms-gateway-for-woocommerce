=== Phone SMS Gateway for WooCommerce ===
Contributors: qsimpapp
Tags: sms, sms notifications, order notifications, woocommerce sms, android
Requires at least: 5.8
Tested up to: 7.1
Requires PHP: 7.2
Stable tag: 1.2.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Send WooCommerce order SMS to customers and to the shop owner through your own Android phone, with delivery status. No per-SMS fees.

== Description ==

Phone SMS Gateway for WooCommerce sends SMS notifications when orders are placed or change status. Messages are sent from your own Android phone and SIM card through the [SMS Gateway API](https://smsgateway.simpapp.net) app, so you only pay your normal mobile plan, with no per-message fees.

Learn more about the app, pricing and features at [smsgateway.simpapp.net](https://smsgateway.simpapp.net).

**Features**

* New order SMS to the shop owner, for checkout orders and for orders created in admin or via the REST API (sent once per order).
* SMS to the customer for any order status: pending payment, processing, on hold, completed, cancelled, refunded, failed.
* Delivery status: the phone reports when each SMS is sent and delivered, shown in the order notes and in the activity list.
* "SMS" column in the orders list with the last SMS status of each order (works with HPOS and the classic orders screen).
* Simple settings screen: connection status, on/off switch for every message, live SMS preview with character and SMS count.
* Editable message templates with click-to-insert placeholders: `{order_number}`, `{order_total}`, `{order_status}`, `{customer_name}`, `{customer_first_name}`, `{customer_phone}`, `{shop_name}`.
* Automatic phone number formatting with a default country code.
* Optional allowed prefixes (e.g. +40) so SMS are never sent to numbers in other countries.
* Test SMS and a list of the most recent SMS with their status.
* Works with classic checkout and the block-based checkout.

**How it works**

1. Install the [SMS Gateway API app from Google Play](https://play.google.com/store/apps/details?id=com.simpapp.smsgatewayapi) on an Android phone with a SIM card and sign in.
2. Generate an API key in the app (API Gateway screen → Generate API Key).
3. Paste the key in WooCommerce → Phone SMS Gateway, click Check connection, choose which messages to send and save.

The phone must stay online. A free trial is available; after that the app requires a subscription (see the app listing for current prices).

== External services ==

This plugin connects to the SMS Gateway API service, provided by Simpapp, to send SMS messages. It is required for the plugin to work.

**Sending SMS.** When an SMS is triggered (new order, order status change or test SMS), the plugin sends the following data to `https://europe-west1-sms-gateway-api-simpapp.cloudfunctions.net/api_v2_sms_send`:

* your API key (to identify your account),
* the recipient phone number (the customer's billing phone or the shop owner's phone),
* the text of the message, which can include the order number, customer name and order total,
* when "Delivery status" is on and your site uses HTTPS: the address of this plugin's status endpoint on your site (`/wp-json/asgw/v1/status`) with a secret token and the order ID.

The service forwards the message to your own Android phone, which sends it as a normal SMS. If a status address was included, the phone then calls it with the SMS ID, the order ID, its status (sending, sent, delivered or failed), a timestamp and an error message if any. The token is checked before anything is saved.

**Checking the connection.** When you open the plugin settings page or click "Check connection", the plugin sends only your API key to `https://europe-west1-sms-gateway-api-simpapp.cloudfunctions.net/api_v2_sms_getStatistics` to confirm that the key and subscription are valid. No SMS is sent.

No data is sent when no SMS is triggered and the settings page is not opened.

[Terms of Service](https://smsgateway.simpapp.net/terms), [Privacy Policy](https://smsgateway.simpapp.net/privacy).

== Installation ==

1. In WordPress go to Plugins → Add New Plugin, search for "Phone SMS Gateway for WooCommerce", install and activate it. Or upload the plugin zip via Plugins → Add New Plugin → Upload Plugin.
2. Go to WooCommerce → Phone SMS Gateway.
3. On the Connection tab paste your API key from the SMS Gateway API app and click Check connection.
4. On the Notifications tab turn on the messages you want, adjust the texts and click Save settings.
5. On the Test & activity tab send a test SMS and watch its status.

Step-by-step guide: [smsgateway.simpapp.net/integrations](https://smsgateway.simpapp.net/integrations#woocommerce)

== Frequently Asked Questions ==

= Do I pay per SMS? =

No. Messages go out from your own SIM card, so they cost whatever your mobile plan charges (often nothing on unlimited plans). The app itself has a flat subscription.

= Which phone do I need? =

Any Android phone with a SIM card, with the SMS Gateway API app installed and an internet connection.

= Why do I not see "Delivered"? =

Delivery status needs HTTPS on your site, so the phone can reach it. Some mobile networks do not send delivery reports; in that case the status stays at "Sent".

= Customers do not receive the SMS. What should I check? =

Open the order and read the order notes, or the Test & activity tab: every attempt is listed with its status and error message. Make sure the phone is online, the app is signed in, the API key is correct and the customer phone has a valid country code.

= Does it work with the block checkout? =

Yes, both the classic checkout and the WooCommerce block checkout are supported.

== Screenshots ==

1. Customer SMS for each order status, with editable templates and live preview.
2. Connection settings: API key, default country code, allowed prefixes and delivery status.

== Changelog ==

= 1.2.1 =
* "Get the app on Google Play" button on the Connection tab until an API key is saved.
* New plugin website smsgateway.simpapp.net and author website simpapp.net.
* "Learn more about the app" link on the settings page and in the description.

= 1.2.0 =
* New name: Phone SMS Gateway for WooCommerce.
* Delivery status reported back from the phone, in order notes and in the activity list.
* "SMS" column in the orders list with the last SMS status.
* New settings screen with tabs, connection status, on/off switches and live SMS preview.
* Click-to-insert placeholders and SMS length counter.

= 1.1.0 =
* Shop owner SMS is now also sent for orders created in admin or via the REST API, once per order.
* Optional "Allowed prefixes" setting to restrict SMS to specific country codes.

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.2.1 =
Google Play link in the setup steps and new plugin and author websites.

= 1.2.0 =
New name, delivery status and a redesigned settings screen.
