=== B-Notify for Zalo ===
Contributors: tuanbao92
Tags: zalo, notification, woocommerce, order notification, contact form
Requires at least: 5.8
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Send instant Zalo notifications for new WooCommerce orders, hotel bookings and contact form submissions via your own Zalo Bot.

== Description ==

B-Notify for Zalo sends a message to your Zalo group (or to individual Zalo accounts) every time something important happens on your website, so your team can respond to customers in seconds instead of waiting for email.

Messages are sent by **your own Zalo Bot** (created for free on the Zalo Bot Platform), so they arrive in the same Zalo groups your sales and support team already use.

= Supported sources =

* **Contact forms:** Contact Form 7, WPForms, Elementor Pro Forms, Gravity Forms, Fluent Forms.
* **WooCommerce:** new orders (classic and block checkout) and order status changes (processing, completed, cancelled, refunded…). HPOS compatible.
* **MotoPress Hotel Booking (Lite and Pro):** new bookings and booking status changes (confirmed, cancelled…).
* **Custom code:** call `do_action( 'bnotify_notify', 'Form name', array( 'Name' => '...', 'Phone' => '...' ) );` from any theme or plugin.

= Features =

* Send to one or many Zalo groups / accounts at once.
* One-click "Get chat_id" helper — no developer tools needed.
* Customisable message templates with variables (customer, phone, address, items, total, check-in/check-out dates, admin link…). Lines with empty variables are hidden automatically.
* Turn WooCommerce and MotoPress integrations on or off with a switch; only the settings you need are shown.
* Sends in the background (WP-Cron) so forms and checkout stay fast; retries once on network errors.
* "Send test message" button and a log of the last 30 deliveries.
* Bot token can be stored in `wp-config.php` (`define( 'BNOTIFY_BOT_TOKEN', '...' );`) instead of the database.
* Does not modify WooCommerce, MotoPress or any form plugin — it only reads submitted data.

B-Notify for Zalo is an independent plugin and is not affiliated with, endorsed by or sponsored by Zalo or VNG Corporation. "Zalo" is a trademark of its respective owner.

== External services ==

This plugin connects to the **Zalo Bot API** (`https://bot-api.zaloplatforms.com`), a third-party service operated by Zalo / VNG Corporation, in order to deliver notifications.

* **When:** each time an enabled event occurs (a form is submitted, a WooCommerce order is created or changes status, a MotoPress booking is created or changes status), when an administrator clicks "Send test message", and when an administrator clicks "Get chat_id".
* **What is sent:** your bot token (in the request URL), the destination chat_id(s) and the notification text. The text contains the data configured in your message template, which may include customer name, phone number, email, address, ordered items, booking details, order totals, the page URL and the visitor's IP address.
* **What is received:** delivery results, the bot profile (getMe) and recent messages sent to the bot (getUpdates, used only to display chat IDs to the administrator).

Zalo Bot Platform: https://bot.zaloplatforms.com
Terms of use: https://zalo.vn/dieukhoan/
Privacy policy: https://help.zalo.me/huong-dan/chuyen-muc/bao-mat-va-rieng-tu/

No data is sent to the plugin author.

== Installation ==

1. Upload the plugin and activate it, or install it from **Plugins → Add New**.
2. Create a bot on the Zalo Bot Platform (https://bot.zaloplatforms.com) and copy its token.
3. Go to **Settings → B-Notify for Zalo** and paste the token. Save.
4. Add the bot to your Zalo group. Click **Get chat_id**, then within 20 seconds send a message in the group mentioning the bot (`@YourBot hello`).
5. Copy the group's chat_id into **Chat ID**, save, and click **Send test message**.
6. Optionally switch on WooCommerce and/or MotoPress Hotel Booking and choose which events to notify.

== Frequently Asked Questions ==

= Do I need SMTP or email set up? =

No. Notifications are sent directly to Zalo and do not depend on WordPress email.

= "Get chat_id" shows 408 or no messages =

That means the bot received no new messages during the 20-second wait. Click the button first, then mention the bot in the group within 20 seconds. If your bot is connected to a webhook elsewhere, getUpdates is not available — remove the webhook or get the chat_id from that service.

= Why do I receive two messages for one COD order? =

Cash-on-delivery orders usually switch to "Processing" right after checkout. If both "New order" and "Processing" are enabled, you get two messages. Untick one of them.

= Is there a message length limit? =

Zalo limits each message to 2000 characters. Longer messages are trimmed.

== Screenshots ==

1. Settings page: bot token, chat IDs, contact form message template and supported form plugins.
2. WooCommerce switch with order events and message template.
3. MotoPress Hotel Booking switch with booking events and message template.
4. Contact form and WooCommerce order notifications received in Zalo.

== Changelog ==

= 1.0.0 =
* First release.
