=== Straumur Payments For WooCommerce ===
Contributors: smartmediais, straumur
Tags: woocommerce, payments, straumur, subscriptions
Requires at least: 5.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 2.4.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Integrate Straumur’s Hosted Checkout into your WooCommerce store. Supports subscriptions, customizable payment pages, redirects, and detailed order notes.

== Description ==
Straumur Payments allows you to accept payments via Straumur’s Hosted Checkout. Secure transactions, customizable settings, and seamless integrations enhance your store's payment experience.

**Key Features:**
- **Manual or Automatic Capture:** Authorize payments first and capture later, or capture automatically upon payment confirmation.
- **Subscriptions:** Compatible with WooCommerce Subscriptions.
- **Configurable Payment Page Lifetime:** Define how long customers have to complete their payment sessions.
- **Customizable Redirects:** Define URLs to redirect customers after successful payments or cancellations.
- **Customizable Checkout Look:** Optional Theme Key available from Straumur merchant portal.

**How It Works:**
1. Customer selects Straumur Payments at checkout.
2. Order status initially "payment pending". Products reserved during payment session.
3. Webhooks update order statuses (authorized, processing, completed, or on-hold).
4. Redirect customers as defined upon payment completion or cancellation.

== Installation ==
1. Download the plugin zip file.
2. In your WordPress Admin, navigate to **Plugins → Add New → Upload Plugin**.
3. Choose the Straumur Payments ZIP file and click **Install Now**.
4. After installation, click **Activate**.
5. Go to **WooCommerce → Settings → Payments** and select **Manage** next to Straumur Payments.
6. Configure the following settings:
   - **API Key** *(Required)*: Obtain from your Straumur merchant dashboard.
   - **Payment Page Terminal Identifier** *(Required)*: Available from your Straumur dashboard.
   - **Payment Gateway Terminal Identifier** *(Required for subscriptions)*: Necessary only if you are using subscriptions.
   - **HMAC Key** *(Required)*: Obtain from your Straumur merchant dashboard.
   - **Theme Key** *(Optional)*: For customizing the appearance of the payment page.
   - **Hide payment method logos** *(Optional)*: The logos next to Straumur at checkout follow what Straumur has enabled for your store. Choose any you do not want to show.
   - **Authorize Only (Manual Capture)** *(Optional)*: Enable if you prefer to capture payments manually.
   - **Checkout Expiry (hours)** *(Required)*: Defines the payment session duration.
   - **Abandon URL** *(Optional)*: URL to redirect customers if the payment is abandoned.
   - **Custom Success URL** *(Optional)*: URL to redirect customers upon successful payment completion.
7. Click **Save changes**.
8. Set WooCommerce inventory hold time to match checkout expiry if you want orders to cancel automatically after expiry.

== Frequently Asked Questions ==
= Do I need a Terminal Identifier? =
Yes, the Payment Page Terminal Identifier is mandatory for processing payments. The Payment Gateway Terminal Identifier is required if you use subscriptions.

= Is the Theme Key required? =
No, the Theme Key is optional and allows customization of your checkout page's appearance.

= How do I handle manual captures? =
Enable “Authorize Only” in the plugin settings. Authorized payments place orders "on hold"; you can manually capture funds through WooCommerce's order management system.

= What happens when the checkout session expires? =
The payment session expiry does not automatically cancel orders. To auto-cancel, match WooCommerce’s **Hold Stock minutes** setting to the checkout expiry duration.

= Where do I get my API Key, Terminal Identifiers, and HMAC Key? =
These details are available from the Straumur merchant dashboard at [https://thjonustuvefur.straumur.is/](https://thjonustuvefur.straumur.is/) upon registration.

== Plugin Settings Documentation ==

- **Title** *(Required)*: Display name shown at checkout.
- **Description** *(Optional)*: Short description shown to customers.
- **Hide payment method logos** *(Optional)*: The logos next to the Straumur payment option at checkout follow the payment methods and card brands Straumur has enabled for your store. The list is fetched in the background once a day and at once when the settings are saved, and the settings page shows what Straumur has enabled. Choose the logos you do not want to show. A logo for something Straumur has not enabled cannot be shown. Until Straumur has answered for the first time, the logos shown before 2.4.0 are kept.
- **Theme Key** *(Optional)*: Customize payment page appearance.
- **Authorize Only (Manual Capture)** *(Optional)*: Enables manual capture of authorized payments.
- **Mark Order as Completed** *(Optional)*: Orders marked completed instead of processing after successful payment.
- **Send Cart Items** *(Optional)*: Include detailed cart information during checkout.
- **Checkout Expiry (hours)** *(Required)*: Payment session duration. To auto-cancel orders, match WooCommerce's **Hold Stock minutes** to this setting.
- **Abandon URL** *(Optional)*: Redirect URL for abandoned or cancelled payments.
- **Custom Success URL** *(Optional)*: Redirect URL upon successful payment.
- **Payment Page Terminal Identifier** *(Required)*: Provided by Straumur for processing payments.
- **Payment Gateway Terminal Identifier** *(Required for subscriptions only)*: Needed specifically for subscriptions.
- **API Key** *(Required)*: Obtain from Straumur service portal.
- **HMAC Key** *(Required)*: Obtain from Straumur service portal.
- **Webhook URL** *(Required)*: Configure this URL in the Straumur dashboard.

**Straumur Kortalán** is a separate payment option with its own settings page (WooCommerce → Settings → Payments → Straumur Kortalán). It uses the API key, HMAC key and test mode above, and can be used together with Straumur Payments or on its own: the shared settings apply even when the Straumur Payments option is switched off.

- **Enable Straumur Kortalán** *(Optional, off by default)*: Shows Straumur Kortalán as its own payment option. Shoppers who pick it go straight to the Kortalán application. Requires Kortalán on your Straumur terminal. The option is shown when Straumur has Kortalán enabled for the terminal and Kortalán will finance the order amount; for other amounts it is not offered.
- **Terminal** *(On by default)*: Straumur Kortalán uses the Payment Page Terminal Identifier above. Uncheck only when Straumur Kortalán is on a different terminal than your card payments.
- **Kortalán Terminal Identifier** *(Editable when Terminal is unchecked)*: The terminal Straumur has enabled Straumur Kortalán on. While Terminal is checked it shows the Payment Page Terminal Identifier and cannot be changed.
- **Title** *(Optional)*: Display name shown at checkout. Defaults to Straumur Kortalán.
- **Description** *(Optional)*: Short description shown to customers.

Subscriptions cannot be paid with Straumur Kortalán. A Straumur Kortalán order can be refunded from the WooCommerce order screen, but only in full: Kortalán does not support partial refunds.

All credentials available at [https://thjonustuvefur.straumur.is/](https://thjonustuvefur.straumur.is/) upon registration.

== Screenshots ==


== Changelog ==
= 2.4.0 =
* Changed: The payment method logos next to Straumur Payments at checkout now follow the payment methods and card brands Straumur has enabled for your store, in both the classic and the block checkout. You no longer choose them by hand. The list is fetched from Straumur in the background once a day and when you save the settings, so the checkout never waits for it, and the logos shown before are kept until the first answer arrives
* Changed: The "Payment method logos" setting is replaced by "Hide payment method logos". You can hide a logo, but not show one for something Straumur has not enabled. The settings page lists what Straumur has enabled
* Added: Maestro and AliPay logos

= 2.3.0 =
* Added: Straumur Kortalán as its own payment option at checkout, next to Straumur Payments, in both the classic and the block checkout. A shopper who picks it goes straight to the Kortalán application instead of the Straumur payment page. Switch it on under WooCommerce → Settings → Payments → Straumur Kortalán; it is off until you do, and it needs Kortalán enabled on your Straumur terminal
* Straumur Kortalán can be offered on its own, with the Straumur Payments option switched off, and can use a different terminal than card payments (Kortalán Terminal Identifier)
* The Straumur Kortalán option is only shown when Straumur has Kortalán enabled for the terminal and Kortalán will finance the order amount. Kortalán orders are always captured, whatever the capture setting says
* A Straumur Kortalán order is marked paid when the shopper returns from an approved application, without waiting for the webhook
* An order whose shopper never returns from the Kortalán application is checked with Straumur, first after 15 minutes and again after the payment session expires, and is marked paid or cancelled. An order WooCommerce had already cancelled as unpaid is marked paid if the loan turns out to be approved, with a note asking you to check stock
* Added: A Straumur Kortalán order can be refunded in full from the WooCommerce order screen, with the refund button or by setting the order to Refunded. Partial refunds are refused with an explanation, because Kortalán refunds a payment once and in full. The refund is confirmed by webhook, as for card payments
* Added: Customers can change the card on a subscription. The "Change payment" button on the subscription in My account opens the Straumur payment page, where the new card is saved without a charge and used for future renewals. Requires WooCommerce Subscriptions
* Added: A subscription paid with Straumur shows which card is charged for renewals, for example "Straumur Payments (Visa ending in 1234)", in My account and in the WooCommerce admin
* Fixed: When an automatic renewal fails and the customer pays it with another card, that card is now saved and used for the following renewals. The next renewal used to charge the old card again
* Fixed: A failed renewal can be paid with Straumur from the checkout. WooCommerce Subscriptions only offers payment methods there that support changing the card
* Fixed: Saving a card the customer already has no longer adds a second copy of it
* Fixed: A renewal for a customer who has no saved card is marked failed, so the customer is asked to pay it. It used to stay pending
* Fixed: A saved card shows the expiry date printed on the card. For some cards another date was shown under Payment methods
* The card is saved per customer: a new card is used for all of the customer's Straumur subscriptions
* Tested with WordPress 7.2

= 2.2.4 =
* Security: The page a shopper returns to after paying now accepts only the payment session the shop created for that order, and only together with the order's key. A return that does not match is refused and leaves the order unchanged
* An order whose payment page was opened before the update is still completed by the webhook, but the shopper is sent to the cart instead of the order confirmation page

= 2.2.3 =
* Fixed: The webhook answers 200 to correctly signed Straumur events for payments that were not made in this shop (card terminal payments, payment links, other integrations on the same contract) and leaves every order alone. It used to answer them with an error, which Straumur will start treating as a failing endpoint
* Fixed: A payment reference that only starts with digits (such as "742eac9d-...") is no longer read as an order ID, and an event is only applied to an order paid with Straumur. A payment from another channel could previously be recorded on an unrelated order
* A webhook with a wrong signature is still rejected (403): check the HMAC key in the plugin settings if Straumur reports failed deliveries

= 2.2.2 =
* Fixed: Orders paid with Straumur Kortalán get a clear order note naming Straumur Kortalán and the payment reference, instead of a card note with blank card details. Such orders are marked paid even when manual capture is on, since a Kortalán payment has nothing to capture

= 2.2.1 =
* Minor fixes

= 2.2.0 =
* Added: Choose which payment method logos show next to Straumur at checkout: Visa, Mastercard, American Express, Diners, Discover, JCB, UnionPay, Google Pay, Apple Pay, WeChat Pay and Straumur Kortalán. Existing stores keep the current four logos until they change the setting
* Security: Sensitive information is now redacted from the debug logs the plugin writes when WordPress debug mode is on
* Added: Partial and full refunds can now be done from the WooCommerce order screen
* Refunds are sent through the Straumur refund API and confirmed via webhook
* Added Icelandic translations for refund order notes and messages
* Fixed: Straumur logo now appears in the WooCommerce payments settings list
* Removed: unimplemented subscription payment method change support that could fail when used
* Tested with WordPress 7.1
* Tested with WooCommerce 11.1.2

= 2.0.4 =
* Add card brand logos (Visa, Mastercard, Google Pay, Apple Pay) to block-based checkout
* Add default language (culture) setting for hosted checkout page
* Tested with WordPress 7.0
* Tested with WooCommerce 10.8.1
* Minor bug fixes and code quality improvements

= 2.0.3 =
* Update payment method icons to display VISA, Mastercard, Google Pay, and Apple Pay logos
* Improve payment method visual identification for customers

= 2.0.2 =
* Support multiple currency
* Changes so that custom order number doesn't affect payment confirmation

= 2.0.1 =
* Fix for order status hooks
* Tested with latest WooCommerce version

= 2.0.0 =
* Subscription support added.
* Configurable payment page session lifetime.
* Option to set orders as "completed" post-capture.
* Customizable redirect URLs for completed or cancelled payments.
* Improved order notes for declined and failed payments.
* Straumur logo included for merchant use.
* Enhanced support for B2B use cases and discount plugins
* Improved translation handling.
* Tested compatibility with WordPress 6.7.0, WooCommerce 9.7.0, and PHP 8.3.

= 1.1.3 =
* Bug fixes

= 1.1.0 =
* Icelandic translations added
* Improved webhook handling
* Bug fixes

= 1.0.0 =
* Initial release
* Integrated Straumur Hosted Checkout
* Manual/automatic capture options
* Webhook-based order status updates
* Partial refunds meta storage

== Upgrade Notice ==

= 2.4.0 =
The payment method logos at checkout now follow what Straumur has enabled for your store. Check them after upgrading; a logo you do not want can be hidden in the settings.

= 2.3.0 =
Adds Straumur Kortalán as its own payment option at checkout, off until you switch it on, with refunds from the order screen, and lets customers change the card on a subscription. Existing settings are unchanged.

= 2.2.4 =
Security release. The return from the payment page is now tied to the order and its own payment session. Update as soon as possible.

= 2.2.3 =
The webhook accepts Straumur events for payments made outside this shop instead of answering them with an error, and no longer applies them to unrelated orders. Recommended for every store.

= 2.2.2 =
Orders paid with Straumur Kortalán now get a clear order note and are marked paid even when manual capture is on.

= 2.2.1 =
Minor fixes

= 2.2.0 =
Adds a payment method logo setting, refunds from the order screen, and tightens what is written to debug logs.

= 2.0 =
Major update introducing subscriptions, session lifetime settings, customizable redirects, and improved troubleshooting tools.

