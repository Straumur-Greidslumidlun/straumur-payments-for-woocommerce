# Straumur WooCommerce Plugin Development Guide

## Overview

The Straumur Payments for WooCommerce plugin is a PHP-based WordPress plugin that integrates Straumur's Hosted Checkout payment system with WooCommerce. It supports both traditional checkout and the new WooCommerce block-based checkout, subscriptions, and various payment management features.

## Development Commands

### Asset Building & Development
```bash
# Build JavaScript assets for production (frontend blocks)
npm run build

# Start development server with watch mode
npm start

# Update @wordpress/scripts and related packages
npm run packages-update

# Check if project meets engine requirements
npm run check-engines
```

### Internationalization (i18n)
```bash
# Generate .pot file from source code
npm run make:pot

# Update existing .po files with new strings from .pot
npm run merge:po

# Compile .po files to .mo files
npm run make:mo

# Complete translation workflow (pot → po → mo)
npm run update:translations
```

### Git Workflow
- `dev` branch: Development branch (default). PRs target `dev`.
- `main` branch: Production branch. Only release PRs from `dev`; every release is a tag on `main`.
- Branches: `feat|fix|bug|task/SD-XXXX-description`, with the Jira key in the PR title as well.
- Both `dev` and `main` require the seven CI checks (below), an up-to-date branch and one approving review.
- Merge with a merge commit, not squash: `.git-blame-ignore-revs` refers to commits by hash.

Security and release rules are in `.claude/rules/security.md` and apply to every change.

### Checklist for a user-facing change
1. Rebuild and commit `assets/js/frontend` if `src/` changed (CI fails otherwise).
2. New or changed admin strings: add them to `languages/straumur-payments-for-woocommerce.pot` and the Icelandic `.po`, then compile the `.mo`. Most merchants run the admin in Icelandic.
3. New setting: document it under *Plugin Settings Documentation* in `readme.txt` and keep stores that upgrade unchanged (a missing option must mean today's behaviour).
4. Add a line to the next version's `== Changelog ==` entry in `readme.txt`.
5. The public docs page (straumur-documentation `docs/04-ecommerce-plugins/02-woocommerce.md`) lists features and the tested-up-to versions; update it in the same release.

## High-Level Architecture

### Plugin Structure

```
straumur-payments-for-woocommerce/
├── straumur-payments-for-woocommerce.php    # Main plugin file & bootstrap (header, version constant, require_once list)
├── includes/                                # Core PHP classes
│   ├── class-wc-straumur-payment-gateway.php    # Main payment gateway, checkout logos (get_icon)
│   ├── class-wc-straumur-api.php                # API communication layer
│   ├── class-wc-straumur-settings.php           # Settings fields, getters, payment logo registry
│   ├── class-wc-straumur-payment-logos.php      # Which logos Straumur has enabled for the store: stored answer, background refresh
│   ├── class-wc-straumur-order-handler.php      # Order lifecycle management
│   ├── class-wc-straumur-return-guard.php       # Accepts a return from Hosted Checkout only for the order's own session and key
│   ├── class-wc-straumur-saved-card.php         # Which saved card a customer's renewals are charged to, and its text on a subscription
│   ├── class-wc-straumur-kortalan-gateway.php   # Second gateway "Straumur Kortalán" (id straumur_kortalan): straight to the Kortalán application
│   ├── class-wc-straumur-kortalan.php           # Kortalán availability per amount (cached), status outcomes, follow-up check of pending orders
│   ├── class-wc-straumur-block-support.php      # WooCommerce blocks integration
│   ├── class-wc-straumur-kortalan-block-support.php # Blocks integration for the Kortalán option (same script)
│   ├── class-wc-straumur-webhook-handler.php    # Webhook processing
│   └── class-wc-straumur-log-redactor.php       # Allow-list for everything written to logs
├── src/                                     # JavaScript source files
│   └── index.js                            # Block-based checkout React component
├── assets/                                  # Compiled assets & images (committed)
│   ├── js/frontend/                        # Compiled JavaScript
│   ├── css/                                # Checkout logo styles
│   └── images/                             # Plugin icons & payment method logos
├── languages/                              # .pot, Icelandic .po/.mo
├── .github/workflows/                      # ci.yml (PR checks), deploy.yml (WordPress.org release)
├── .github/scripts/check-versions.sh       # Version consistency check used by both workflows
├── phpcs.xml.dist                          # Coding standards ruleset used by CI
└── .nvmrc                                  # Node version for builds (CI and release)
```

### Core Components

#### 1. Payment Gateway (`WC_Straumur_Payment_Gateway`)
- Extends `WC_Payment_Gateway`
- Handles payment processing, redirects, and form fields
- Supports subscriptions, blocks, and various WooCommerce features
- Manages order creation and payment session initialization

#### 1b. Straumur Kortalán Gateway (`WC_Straumur_Kortalan_Gateway`, since 2.3.0)
- A separate payment option with its own on/off, title and description (`woocommerce_straumur_kortalan_settings`); API key, HMAC key and test mode come from the Straumur Payments settings and apply whether or not that gateway is enabled, so a shop can offer Kortalán alone
- Terminal: always read it with `WC_Straumur_Settings::get_kortalan_terminal_identifier()` (the optional Kortalán Terminal Identifier, falling back to the Payment Page Terminal Identifier), never `get_terminal_identifier()`, in Kortalán code
- `is_available()` asks Straumur whether Kortalán can be offered for the amount to pay (`WC_Straumur_Kortalan::is_available( $amount, $currency )`): `POST paymentmethods { terminalIdentifier, amount, currency }` (SD-4133) answers `paymentMethods: [ { type, name, brands? } ]`, and lists `type: "kortalan"` only when the store has Kortalán and Kortalán will finance that amount. The amount is the basket total, or the order total on the pay page; with nothing to pay the option is not listed. The answer is cached in a transient per terminal, mode, currency and amount; anything but an explicit yes hides the option. `forget_availability()` raises a counter that is part of every cache key (the transients cannot be deleted by name); saving either settings page calls it. Both checkouts list gateways from `is_available()`
- A Kortalán payment is an ordinary hosted checkout session started with one extra field (`WC_Straumur_Kortalan::DIRECT_PAYMENT_FIELD` = `KOR`, SD-4075): Straumur starts the Kortalán payment while creating the session and answers with a Straumur URL that passes the shopper on to the Kortalán application. Refusals at start: 2040 store has no Kortalán, 2042 amount not financed, 2043 Kortalán rejected it, 2011 no contract in the currency. Status is the same `hostedcheckout/status/{ref}` call as cards and only ever says `New`, `Completed` or `Expired`. Nothing else about a Kortalán payment has an endpoint of its own
- Straumur sends the shopper to the return URL only after an approved loan. After a refusal or a cancel the shopper stays on a Straumur page that offers Kortalán again and comes back through its back button, to the abandon URL (the return URL plus `straumur_abandoned=1`), with the session still `New` until it expires. So `New` on the abandon URL means "not completed", `New` on the return URL means "not confirmed yet, do not pay again", and only `Expired` lets the follow-up check cancel an order
- Refunds (SD-4077): `WC_Straumur_Kortalan::refund()` sends the same `modification/refund` request as cards, from the refund button (`process_refund()`) or when the order is set to Refunded (`WC_Straumur_Order_Handler::handle_kortalan_refund()`, skipped when a request was already accepted). Kortalán refunds a payment once and in full: a partial amount is refused before anything is sent. Straumur refuses with 2049 not the full amount, 2018 already refunded or waiting, 2020 Kortalán has not yet posted the payment's transaction. An accepted request is recorded in `_straumur_pending_refunds`, the meta the card option uses, so the Refund webhook (`paymentMethod` `KOR`) is matched by the existing `handle_admin_refund()`. There is no failure webhook for a Kortalán refund
- No subscriptions, never manual capture. The order is marked paid by whichever comes first: the webhook (`KOR` authorization), the shopper's return (`process_return()` asks Straumur for the status and calls `WC_Straumur_Kortalan::record_paid()`), or the follow-up check
- A return whose nonce does not verify (the application ended in another browser) is routed to the right page but never writes to the order; do not turn that back into `wp_die()`
- Follow-up checks run from Action Scheduler (`straumur_kortalan_check_order`): an early one 15 minutes after the start that only ever marks paid (`EARLY_CHECK`), then a chain after the session expires that marks a still-unpaid order paid or cancelled. A cancelled order is checked too, because WooCommerce cancels unpaid orders after its hold-stock time, usually before the session expires
- The return and the follow-up check both ask Straumur for the status and then write to the order. In between, the webhook may have paid it or the shopper may have started a new payment, so both write through `record_paid()` / `check_order()`, which take a per-order transient lock (`FINALIZE_LOCK_PREFIX`), read the order again (`fresh_order()`) and re-check it before writing. Do not write to an order from a status answer with the copy loaded before the call. The Kortalán webhook takes the same lock (`lock_or_wait()`, which waits a moment and then goes on without it, so an event is never dropped) and does not change the status of an order that is already paid or no longer in `PAYABLE_STATUSES`
- Code that asks "is this one of our orders" must use `WC_Straumur_Settings::is_straumur_gateway()`, not `'straumur' ===`
- Code that asks "which of our two gateways started this payment" must use `WC_Straumur_Return_Guard::session_gateway()`, not the order's payment method: WooCommerce moves an unpaid order to the first payment option when the shopper opens its pay page, which is where an abandoned Kortalán application returns to (seen on production with WooCommerce 11.3.1, 2026-12-09). Both gateways store the session with `remember_session()`. An order paid through a Kortalán session is set back to the Kortalán option (`WC_Straumur_Kortalan::set_as_payment_method()`)

#### 2. API Layer (`WC_Straumur_API`)
- A new instance per use (`new WC_Straumur_API()`), reading credentials from `WC_Straumur_Settings`
- Handles HTTP requests to Straumur's REST API
- Manages payment sessions, token payments, captures, refunds, and cancellations
- Logs only through `WC_Straumur_Log_Redactor` (see `.claude/rules/security.md` §1.1)

#### 3. Settings Management (`WC_Straumur_Settings`)
- Form field definitions (`get_form_fields()`) for the gateway settings page
- One static getter per setting, reading the cached `woocommerce_straumur_settings` option
- Payment method logo registry and `get_payment_logos()`. Since 2.4.0 the logos are what Straumur has enabled for the store minus the ones the merchant hides (`hidden_payment_logos`): `WC_Straumur_Payment_Logos` asks `POST paymentmethods` for the payment page terminal with a fixed reference amount (Kortalán is listed only for an amount it finances) and stores the answer per currency in the option `straumur_detected_payment_logos`, for one terminal and mode. The checkout only reads the stored answer (`for_checkout()`); a missing or day-old answer queues an Action Scheduler refresh, and saving the settings asks at once. Do not call Straumur while a checkout is built. A refusal, no answer or an empty list keeps the last answer. Until the first answer the value of the removed `payment_logos` picker (2.2.0 to 2.3.0) is shown, or the four default logos

#### 4. Order Handler (`WC_Straumur_Order_Handler`)
- Manages order lifecycle transitions
- Handles captures, refunds, and cancellations
- Integrates with WooCommerce order status hooks
- Provides error handling and logging for payment operations

#### 5. Block Support (`WC_Straumur_Block_Support`)
- Extends `AbstractPaymentMethodType` for WooCommerce Blocks
- Registers React-based payment method for block checkout
- Handles script enqueuing and configuration data

#### 6. Webhook Handler (`WC_Straumur_Webhook_Handler`)
- Processes incoming webhooks from Straumur
- Validates HMAC signatures for security
- Updates order statuses based on payment events
- Implements REST API endpoint for webhook reception

### JavaScript Architecture

#### Block-Based Checkout Integration
- **Source**: `src/index.js` (React/JSX)
- **Build Output**: `assets/js/frontend/straumur-block-payment-method.js`
- **Dependencies**: WordPress Scripts (@wordpress/scripts)
- **External Dependencies**: WooCommerce Blocks Registry, Settings API

The JavaScript component provides:
- Payment method registration with WooCommerce Blocks
- Localized labels and descriptions
- Integration with WooCommerce's payment processing flow

## WordPress/WooCommerce Integration Patterns

### Plugin Initialization
```php
// Bootstrap pattern with dependency checking
add_action('plugins_loaded', __NAMESPACE__ . '\\straumur_payments_init');
```

### Payment Gateway Registration
```php
// Hook into WooCommerce payment gateways filter
add_filter('woocommerce_payment_gateways', __NAMESPACE__ . '\\add_straumur_payment_gateway');
```

### Order Status Hooks
```php
// Hook into order status transitions for payment management
add_action('woocommerce_order_status_on-hold_to_processing', $capture_handler);
add_action('woocommerce_order_status_on-hold_to_cancelled', $cancel_handler);
```

### Block Integration
```php
// Register payment method with WooCommerce Blocks
add_action('woocommerce_blocks_payment_method_type_registration', $register_callback);
```

### Feature Compatibility Declarations
```php
// Declare support for WooCommerce features
\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
    'cart_checkout_blocks', __FILE__, true
);
\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
    'custom_order_tables', __FILE__, true
);
```

## Asset Building Process

### WordPress Scripts (@wordpress/scripts)
- Uses WordPress's official build tools
- Webpack-based bundling with WordPress-specific externals
- React/JSX compilation for block components
- Automatic dependency extraction

### Build Configuration
```json
{
  "build": "wp-scripts build src/index.js --output-path=assets/js/frontend --output-filename=straumur-block-payment-method.js --externals=@woocommerce/blocks-registry=wc-blocks-registry --externals=@woocommerce/settings=wc-settings"
}
```

### External Dependencies
- `@woocommerce/blocks-registry`: Payment method registration
- `@woocommerce/settings`: Configuration data access
- WordPress core packages (i18n, html-entities, element)

## Development Patterns & Conventions

### PHP Standards
- **PHP 7.4+** minimum requirement
- **Strict typing**: `declare(strict_types=1)` in all files
- **Namespacing**: `Straumur\Payments` namespace
- **WordPress Coding Standards**: Follows WordPress PHP coding conventions
- **Security**: Input sanitization, output escaping, nonce verification

### Error Handling & Logging
```php
// Never log a payload as is: reduce it to the allow-listed fields first.
$this->logger = wc_get_logger();
$this->logger->error(
	'Token payment failed: ' . wp_json_encode( WC_Straumur_Log_Redactor::summarize( (array) $response ) ),
	array( 'source' => 'straumur-payments' )
);
```
- `WC_Straumur_API::log()` and the webhook handler's `log_message()` only write info/warning when `WP_DEBUG` is on; `logger->error()` always writes.
- After `json_decode()`, read `json_last_error()` before calling anything else that encodes JSON (including a log call).

### Settings Pattern
```php
// One typed getter per setting, over a cached copy of the option.
public static function get_terminal_identifier(): string {
	$settings = self::get_settings();
	return $settings['terminal_identifier'] ?? '';
}
```
Add a setting by adding its field to `get_form_fields()` and a getter. Decide what a store that has never saved the new field should get (`array_key_exists()`, not `empty()`, when "nothing selected" is a valid choice).

### API Communication
- **WP HTTP API** for requests (`wp_remote_request`), 60 s timeout
- **Error handling** with `WP_Error` objects; non-2xx responses return `false`
- **JSON validation** with the decode error logged

### Subscription Support
- Implements WooCommerce Subscriptions hooks
- Supports renewals (token payments), cancellation, suspension and reactivation
- Card change by the customer (2.3.0): WooCommerce Subscriptions calls `process_payment()` with the subscription's ID; the gateway creates a zero amount session with `recurringProcessingModel`, and the webhook handler saves the card from the Tokenization event without treating anything as a payment (`handle_card_change_event()`). A webhook is only applied to a subscription when it carries the checkout reference of one of its last five card change sessions (`WC_Straumur_Return_Guard::remember_card_change()`), so a second attempt does not drop the first. A subscription paid another way moves to Straumur only when the card arrives: the `woocommerce_subscriptions_update_payment_via_pay_shortcode` filter holds the switch back and the webhook handler calls `WC_Subscriptions_Change_Payment_Gateway::update_payment_method()`. WooCommerce Subscriptions redirects to the payment page with `wp_safe_redirect()`, so `process_payment()` adds the payment page's host to `allowed_redirect_hosts` for that request; the abandon URL of a card change is the return URL, and `process_return()` clears the "Payment method updated." notice Subscriptions queued before the customer left
- The checkout reference meta is never copied between an order and a subscription (`wc_subscriptions_object_data` filter)
- A renewal order paid by hand also saves its card (`order_saves_card()`)
- The saved card is per customer (the default Straumur token), not per subscription. Change by an admin is not supported. Because of that, the order of the sessions that save a card is kept per customer as well as per subscription: each card change session's start time is stored with it (`CARD_CHANGE_STARTED_META`), an order whose payment page saves the card stores its own (`CARD_SAVE_STARTED_META`), and the customer's user meta holds the start time of the session whose card is in use (`CUSTOMER_CARD_CHANGE_META`). A webhook of a session started earlier does not replace that card (`customer_has_later_card()`): the order is still paid and gets a note, and a card change still finishes its subscription (move to Straumur, automatic renewal) with a note naming the card in use. Ties within one second and two webhooks processed at the same instant are not ordered; there is no customer lock
- Which card is in use is decided in one place, `WC_Straumur_Saved_Card::in_use()` (default Straumur token, then the one the customer chose last, then the newest). Renewals charge that card and a subscription shows it (`show_on_subscription()` on `woocommerce_subscription_payment_method_to_display`: brand and last four digits only). Do not pick the token anywhere else
- A subscription that moves to another payment method drops its pending Straumur card change sessions (`WC_Straumur_Return_Guard::forget_card_changes_on_other_method()` on `woocommerce_subscription_payment_method_updated`), so a late Straumur webhook cannot move it back
- Token-based payment handling for recurring transactions

## Testing & Quality Assurance

### WordPress Environment Requirements
- **WordPress**: 5.2+
- **WooCommerce**: 8.1+ (tested up to 11.1)
- **PHP**: 7.4+
- Subscription support requires WooCommerce Subscriptions

### Development Environment Setup
1. Local WordPress installation (Local by Flywheel, XAMPP, Docker), or WordPress Playground without Docker: `npx @wp-playground/cli server --mount-dir <this repo> /wordpress/wp-content/plugins/straumur-payments-for-woocommerce` with a blueprint that installs WooCommerce. Playground needs a Node version its native dependencies ship binaries for (24 LTS works).
2. WooCommerce installed and activated
3. Node.js and npm for asset building (version in `.nvmrc`)
4. Enable WordPress debugging in `wp-config.php`. Debug logs are redacted, but treat them as sensitive anyway.

### Unit Tests
- PHPUnit 13 with Brain Monkey, in `tests/`: `composer install && vendor/bin/phpunit` (PHP 8.4+; without local PHP, run it in the `php:8.4-cli` Docker image). Composer is for development only, the plugin has no runtime dependencies.
- The tests run the plugin's classes without WordPress: WordPress functions are stubbed per test with Brain Monkey, and `tests/stubs/` holds minimal stand-ins for the WordPress and WooCommerce classes used (`WP_Error`, `WP_REST_*`, an in-memory `WC_Order`).
- `tests/Unit/WebhookHandlerTest.php` sends signed webhooks through `check_webhook_hmac()` and `handle_payment_callback()` the way the REST server does. Add a case there for every change to the webhook handler.

### Plugin Testing
- Test both traditional and block-based checkout
- Verify subscription functionality if applicable
- Test webhook handling and order status transitions
- Validate payment flows in sandbox environment

## Deployment & Release Process

### Continuous Integration
`.github/workflows/ci.yml` runs on every PR to `dev`/`main`:
- `php -l` on PHP 7.4 and 8.4
- PHPUnit (`tests/`) on PHP 8.4
- PHPCS with `phpcs.xml.dist` (WordPress-Core, WordPress security sniffs, PHP 7.4 compatibility). Run `phpcbf` with the same ruleset to fix formatting
- `npm ci && npm run build`, failing if `assets/js/frontend` differs from the commit — always commit the rebuilt bundle
- `.github/scripts/check-versions.sh`: plugin header, `STRAUMUR_PAYMENTS_VERSION`, `Stable tag` and `package.json` must agree, and `readme.txt` needs a changelog entry for that version
- WordPress.org Plugin Check on the package as `.distignore` assembles it

### Release Workflow
1. **Development**: Work on `dev` branch
2. **Pull Request**: Create PR from `dev` to `main`
3. **Change request**: raise a CR for the release (workspace `change-request` skill). A WordPress.org release is a production deploy to every merchant with auto-updates on.
4. **Release**: a human tags the release commit on `main` with the bare version, e.g. `2.2.0`
5. **Deployment**: `deploy.yml` checks the tag is on `main` and matches the version, rebuilds, then waits for approval on the `wordpress-org` environment (required reviewers) before deploying to WordPress.org SVN. Other tags are ignored.

### Version Management
- Version defined in main plugin file header and `STRAUMUR_PAYMENTS_VERSION`
- Must match `Stable tag` in `readme.txt` and `version` in `package.json` (and the root entries in `package-lock.json`); `check-versions.sh` enforces this
- Also bump the `.pot` `Project-Id-Version` and the `Tested up to` / `WC tested up to` headers
- Follows semantic versioning (MAJOR.MINOR.PATCH)
- A version merged to `dev` is not released until it is tagged on `main`. Check the latest tag before writing a changelog entry; 2.1.0 was never released and was folded into 2.2.0.

### Distribution Files
- `.distignore` is what decides the WordPress.org package: the deploy action and the Plugin Check job both use it. Add every new development-only file or folder here, or it ships (`.gitattributes` once did).
- `.gitattributes` `export-ignore` only affects `git archive`, e.g. a hand-built test zip. Keep it in step with `.distignore`.
- `src/` and `package.json` ship on purpose: WordPress.org requires the readable source of compiled scripts.

## Key Integration Points

### WooCommerce Hooks
- Payment gateway registration and initialization
- Order status transition handling
- Subscription payment processing
- Admin settings page integration

### WordPress Hooks
- Plugin initialization and dependency checking
- REST API endpoint registration (webhooks)
- Asset enqueuing for block-based checkout
- Internationalization and text domain loading

### Third-Party Integrations
- **Straumur API**: Payment processing and management
- **WooCommerce Subscriptions**: Recurring payment support
- **WooCommerce Blocks**: Modern checkout experience
- **WordPress REST API**: Webhook endpoint handling