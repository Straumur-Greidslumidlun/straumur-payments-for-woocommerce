<?php

/**
 * Straumur Payment Gateway Class.
 *
 * Integrates Straumur Hosted Checkout into WooCommerce, handling payment sessions,
 * return callbacks, and optional subscription payments.
 *
 * WC Subscriptions Support: yes
 * WC tested up to: 10.8.1
 *
 * @package Straumur\Payments
 * @since   1.0.0
 */

declare(strict_types=1);

namespace Straumur\Payments;

use WC_Payment_Gateway;
use WC_Order;
use WC_Logger_Interface;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WC_ABSPATH' ) ) {
	define( 'WC_ABSPATH', WP_PLUGIN_DIR . '/woocommerce/' );
}

if ( ! defined( 'STRAUMUR_PAYMENTS_PLUGIN_URL' ) ) {
	define( 'STRAUMUR_PAYMENTS_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
}

class WC_Straumur_Payment_Gateway extends WC_Payment_Gateway {

	private WC_Logger_Interface $logger;

	private string $terminal_identifier;
	private string $gateway_terminal_identifier;
	private string $api_key;
	private string $theme_key;
	private bool $authorize_only;
	private string $hmac_key;
	private bool $send_items;
	private string $abandon_url;
	private string $custom_success_url;

	private array $context = array( 'source' => 'straumur' );

	public function __construct() {
		$this->logger = wc_get_logger();

		$this->id                 = 'straumur';
		$this->method_title       = esc_html__( 'Straumur Payments', 'straumur-payments-for-woocommerce' );
		$this->method_description = esc_html__( 'Accept payments via Straumur Hosted Checkout.', 'straumur-payments-for-woocommerce' );
		$this->has_fields         = false;
		$this->icon               = STRAUMUR_PAYMENTS_PLUGIN_URL . 'assets/images/straumur-128x128.png';

		$this->supports = array(
			'products',
			'refunds',
			'subscriptions',
			'wc-blocks',
			'wc-orders',
			'subscription_cancellation',
			'subscription_suspension',
			'subscription_reactivation',
			'subscription_amount_changes',
			'subscription_date_changes',
			'multiple_subscriptions',
			'subscription_payment_method_change_customer',
		);

		$this->init_form_fields();
		$this->init_settings_values();

		add_action( 'woocommerce_api_' . $this->id, array( $this, 'process_return' ) );
		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );

		add_action( 'woocommerce_scheduled_subscription_payment_straumur', array( $this, 'process_subscription_payment' ), 10, 2 );

		// Enqueue frontend styles
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_frontend_styles' ) );
	}

	/**
	 * Get payment method icon with multiple card logos.
	 *
	 * This method generates HTML for the payment method logos the merchant has chosen
	 * in the settings (Visa, Mastercard, Google Pay and Apple Pay by default) and applies
	 * a WooCommerce filter for customization.
	 *
	 * @return string HTML string containing the payment method icons.
	 */
	public function get_icon(): string {
		$logos = WC_Straumur_Settings::get_payment_logos();

		$icon_html = '';
		if ( ! empty( $logos ) ) {
			$icon_html = '<span class="straumur-payment-icons">';

			foreach ( $logos as $logo ) {
				$icon_html .= sprintf(
					'<img src="%s" alt="%s" role="img" aria-label="Payment method: %s" />',
					esc_url( $logo['url'] ),
					esc_attr( $logo['label'] ),
					esc_attr( $logo['label'] )
				);
			}

			$icon_html .= '</span>';
		}

		return apply_filters( 'woocommerce_gateway_icon', $icon_html, $this->id );
	}

	/**
	 * Enqueue frontend styles for payment method.
	 *
	 * @return void
	 */
	public function enqueue_frontend_styles(): void {
		// Only enqueue on checkout and cart pages, or if this payment method is enabled
		if ( ! ( is_checkout() || is_cart() || is_account_page() ) || ! $this->is_available() ) {
			return;
		}

		// Check if CSS file exists before enqueuing
		$css_file_path = STRAUMUR_PAYMENTS_PLUGIN_DIR . 'assets/css/straumur-payment-method.css';
		if ( ! file_exists( $css_file_path ) ) {
			$this->logger->warning(
				'Straumur payment method CSS file not found: ' . $css_file_path,
				$this->context
			);
			return;
		}

		wp_enqueue_style(
			'straumur-payment-method',
			STRAUMUR_PAYMENTS_PLUGIN_URL . 'assets/css/straumur-payment-method.css',
			array(),
			STRAUMUR_PAYMENTS_VERSION
		);
	}

	public function init_form_fields(): void {
		$this->form_fields = WC_Straumur_Settings::get_form_fields();
	}

	private function init_settings_values(): void {
		$this->title                       = WC_Straumur_Settings::get_title();
		$this->description                 = WC_Straumur_Settings::get_description();
		$this->enabled                     = WC_Straumur_Settings::is_enabled() ? 'yes' : 'no';
		$this->terminal_identifier         = WC_Straumur_Settings::get_terminal_identifier();
		$this->gateway_terminal_identifier = WC_Straumur_Settings::get_gateway_terminal_identifier();
		$this->api_key                     = WC_Straumur_Settings::get_api_key();
		$this->theme_key                   = WC_Straumur_Settings::get_theme_key();
		$this->authorize_only              = WC_Straumur_Settings::is_authorize_only();
		$this->hmac_key                    = WC_Straumur_Settings::get_hmac_key();
		$this->send_items                  = WC_Straumur_Settings::send_items();
		$this->abandon_url                 = WC_Straumur_Settings::get_abandon_url();
		$this->custom_success_url          = WC_Straumur_Settings::get_custom_success_url();
	}

	/**
	 * Returns an instance of the Straumur API class.
	 *
	 * @return WC_Straumur_API
	 */
	private function get_api(): WC_Straumur_API {
		// ADDED
		// Pass $this->authorize_only if you need manual-capture logic at the API level:
		return new WC_Straumur_API( $this->authorize_only );
	}

	/**
	 * Whether the "order" being paid is a subscription itself.
	 *
	 * WooCommerce Subscriptions calls process_payment() with the subscription's ID when the
	 * customer changes the payment method on it. Nothing is charged then: the payment page
	 * only saves the new card.
	 *
	 * @since 2.3.0
	 *
	 * @param mixed $order Order, subscription or ID.
	 * @return bool
	 */
	private function is_card_change( $order ): bool {
		return function_exists( 'wcs_is_subscription' ) && wcs_is_subscription( $order );
	}

	/**
	 * Whether the page being shown is the one where a customer changes a subscription's card.
	 *
	 * @since 2.3.0
	 *
	 * @return bool
	 */
	private function is_card_change_page(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only the presence of the flag is read, to decide what to display.
		return isset( $_GET['change_payment_method'] );
	}

	/**
	 * Show the payment box on the card change page even when the description is empty.
	 *
	 * @since 2.3.0
	 *
	 * @return bool
	 */
	public function has_fields() {
		return parent::has_fields() || $this->is_card_change_page();
	}

	/**
	 * Tell a customer changing the card that it applies to all their subscriptions.
	 *
	 * The saved card belongs to the customer, not to one subscription.
	 *
	 * @since 2.3.0
	 *
	 * @return void
	 */
	public function payment_fields() {
		parent::payment_fields();

		if ( $this->is_card_change_page() ) {
			echo '<p>' . esc_html__( 'The new card will be used for all your subscriptions paid with Straumur.', 'straumur-payments-for-woocommerce' ) . '</p>';
		}
	}

	/**
	 * Let the rest of this request redirect to the payment page Straumur returned.
	 *
	 * WooCommerce Subscriptions sends the customer on with wp_safe_redirect() after a card
	 * change, which only accepts hosts on the allowed list and otherwise falls back to the
	 * admin. The checkout itself redirects without that check. Only an https host is added,
	 * and only for the request that created the session.
	 *
	 * @since 2.3.0
	 *
	 * @param string $url The payment page URL from the create session response.
	 * @return void
	 */
	private function allow_redirect_to( string $url ): void {
		$host = wp_parse_url( $url, PHP_URL_HOST );

		if ( 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) || ! is_string( $host ) || '' === $host ) {
			return;
		}

		add_filter(
			'allowed_redirect_hosts',
			static function ( $hosts ) use ( $host ) {
				$hosts   = is_array( $hosts ) ? $hosts : array();
				$hosts[] = $host;

				return $hosts;
			}
		);
	}

	/**
	 * Undo what WooCommerce Subscriptions records before the customer has changed the card.
	 *
	 * Between process_payment() and its redirect to the payment page, Subscriptions marks the
	 * subscription as renewing automatically and queues "Payment method updated.". Neither is
	 * true until the new card arrives with the webhook, and the customer may never finish. This
	 * runs on that redirect: it drops the notice and puts a subscription that was renewed by
	 * hand back that way. The webhook handler makes it automatic when the card is saved.
	 *
	 * @since 2.3.0
	 *
	 * @param string $url             The payment page URL the customer is sent to.
	 * @param int    $subscription_id The subscription.
	 * @param bool   $was_manual      Whether it was renewed by hand before the card change.
	 * @return void
	 */
	private function hold_back_until_card_arrives( string $url, int $subscription_id, bool $was_manual ): void {
		add_filter(
			'wp_redirect',
			static function ( $location ) use ( $url, $subscription_id, $was_manual ) {
				static $done = false;

				// wp_safe_redirect() cleans the address before it gets here.
				if ( $done || ( $location !== $url && wp_sanitize_redirect( $url ) !== $location ) ) {
					return $location;
				}
				$done = true;

				if ( function_exists( 'wc_clear_notices' ) ) {
					wc_clear_notices();
				}

				if ( $was_manual && function_exists( 'wcs_get_subscription' ) ) {
					$subscription = wcs_get_subscription( $subscription_id );
					if ( $subscription && is_callable( array( $subscription, 'set_requires_manual_renewal' ) ) ) {
						$subscription->set_requires_manual_renewal( true );
						$subscription->save();
					}
				}

				return $location;
			}
		);
	}

	/**
	 * Whether the card used to pay the order must be saved for automatic renewals.
	 *
	 * True for the first order of a subscription, and for a renewal order the customer pays
	 * by hand (the automatic payment failed, usually because the saved card expired or was
	 * replaced). Without the second case the next renewal would charge the old card again.
	 *
	 * @since 2.3.0
	 *
	 * @param int $order_id Order ID.
	 * @return bool
	 */
	private function order_saves_card( int $order_id ): bool {
		if ( function_exists( 'wcs_order_contains_subscription' ) && wcs_order_contains_subscription( $order_id ) ) {
			return true;
		}

		if ( ! function_exists( 'wcs_order_contains_renewal' ) || ! wcs_order_contains_renewal( $order_id ) ) {
			return false;
		}

		if ( ! function_exists( 'wcs_get_subscriptions_for_renewal_order' ) ) {
			return true;
		}

		// A subscription the customer renews by hand has no use for a saved card, and the card
		// is per customer: saving it would move their automatic subscriptions to it unasked.
		foreach ( wcs_get_subscriptions_for_renewal_order( $order_id ) as $subscription ) {
			if ( ! $subscription->is_manual() ) {
				return true;
			}
		}

		return false;
	}

	private function get_order_items( WC_Order $order, int $expected_amount ): array {
		$items            = array();
		$calculated_total = 0;

		foreach ( $order->get_items() as $item ) {
			/** @var \WC_Order_Item_Product $item */
			$line_total        = (int) round( ( $item->get_total() + $item->get_total_tax() ) * 100 );
			$items[]           = array(
				'Name'   => $item->get_name(),
				'Amount' => $line_total,
			);
			$calculated_total += $line_total;
		}

		if ( $order->get_shipping_total() > 0 ) {
			$shipping_cost     = (int) round( ( $order->get_shipping_total() + $order->get_shipping_tax() ) * 100 );
			$items[]           = array(
				'Name'   => esc_html__( 'Delivery', 'straumur-payments-for-woocommerce' ),
				'Amount' => $shipping_cost,
			);
			$calculated_total += $shipping_cost;
		}

		$difference = $expected_amount - $calculated_total;
		if ( 0 !== $difference && ! empty( $items ) ) {
			$items[ count( $items ) - 1 ]['Amount'] += $difference;
		}

		return $items;
	}

	/**
	 * Handle the payment process and return a redirect URL to Straumur's hosted checkout.
	 *
	 * @since 1.0.0
	 *
	 * @param int $order_id The WooCommerce order ID.
	 *
	 * @return array|WP_Error
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			wc_add_notice(
				esc_html__( 'Invalid order.', 'straumur-payments-for-woocommerce' ),
				'error'
			);
			$this->logger->error( 'Invalid order: ' . $order_id, $this->context );

			return array( 'result' => 'failure' );
		}

		// Use get_api() to obtain the API instance
		$api = $this->get_api();

		// A subscription instead of an order: the customer is changing the card on it.
		$is_card_change = $this->is_card_change( $order );

		$currency  = $order->get_currency();
		$reference = (string) $order->get_id();

		// Read before WooCommerce Subscriptions marks the subscription as renewing automatically.
		$was_manual = $is_card_change
			&& is_callable( array( $order, 'get_requires_manual_renewal' ) )
			&& true === $order->get_requires_manual_renewal();

		if ( $is_card_change ) {
			// Nothing is charged and there is nothing to capture; the session only saves the card.
			$amount = 0;
			$items  = array();
		} else {
			// Convert order total to minor units.
			$amount = (int) round( $order->get_total() * 100 );

			// A zero total (a free trial) only saves the card: the session is not a manual capture one.
			$order->update_meta_data( '_straumur_is_manual_capture', $this->authorize_only && $amount > 0 ? 'yes' : 'no' );
			$order->save();

			// Build line items if needed.
			$items = $this->get_order_items( $order, $amount );
		}

		// Build return URL.
		$return_url = add_query_arg(
			array(
				'wc-api'         => $this->id,
				'order_id'       => $order->get_id(),
				'key'            => $order->get_order_key(),
				'straumur_nonce' => wp_create_nonce( 'straumur_process_return' ),
			),
			home_url( '/' )
		);

		// Ask Straumur to save the card when it will be charged for renewals.
		$is_subscription = $is_card_change || $this->order_saves_card( (int) $order_id );

		// A customer who leaves the payment page without changing the card comes back through
		// process_return() as well, which tells them the card was not changed.
		$abandon_url = $is_card_change ? $return_url : $this->abandon_url;

		// Create session with Straumur.
		$session = $api->create_session(
			$amount,
			$currency,
			$return_url,
			$reference,
			$items,
			$is_subscription,
			$abandon_url
		);

		$checkout_reference = is_array( $session ) && isset( $session['checkoutReference'] )
			? sanitize_text_field( (string) $session['checkoutReference'] )
			: '';

		if ( ! $session || ! isset( $session['url'] ) || '' === $checkout_reference ) {
			wc_add_notice(
				esc_html__( 'Payment error: Unable to initiate payment session.', 'straumur-payments-for-woocommerce' ),
				'error'
			);
			$this->logger->error(
				'Payment error: Unable to initiate payment session for order ' . $order_id,
				$this->context
			);

			return array( 'result' => 'failure' );
		}

		// Remember which session belongs to this order: process_return() accepts no other.
		$order->update_meta_data( WC_Straumur_Return_Guard::CHECKOUT_REFERENCE_META, $checkout_reference );
		if ( $is_card_change ) {
			// The webhook accepts the last few card change sessions, not only this one.
			WC_Straumur_Return_Guard::remember_card_change( $order, $checkout_reference );
		} elseif ( $is_subscription ) {
			// The card this payment page saves takes its place among the customer's card changes.
			$order->update_meta_data( WC_Straumur_Return_Guard::CARD_SAVE_STARTED_META, time() );
		}
		$order->save();

		// Straumur returns the Hosted Checkout URL.
		$redirect_url = $session['url'];

		if ( $is_card_change ) {
			$this->allow_redirect_to( (string) $redirect_url );
			$this->hold_back_until_card_arrives( (string) $redirect_url, (int) $order->get_id(), $was_manual );
		}

		return array(
			'result'   => 'success',
			'redirect' => $redirect_url,
		);
	}

	/**
	 * Process a subscription payment (renewal) using the saved token.
	 *
	 * Uses the stored token to process automatic renewal payments for subscriptions.
	 * Handles different response scenarios including authorization, redirects, and failures.
	 *
	 * @since 1.0.0
	 *
	 * @param float    $amount The amount to be charged.
	 * @param WC_Order $order  The order object (renewal order).
	 *
	 * @return array Response with result status and redirect URL if needed.
	 */
	public function process_subscription_payment( $amount, WC_Order $order ): array {
		$this->logger->info(
			sprintf(
				'Processing subscription payment of %s for order %d',
				$amount,
				$order->get_id()
			),
			$this->context
		);

		// Retrieve the customer's default payment token for this gateway.
		$tokens        = \WC_Payment_Tokens::get_customer_tokens( $order->get_user_id(), $this->id );
		$default_token = null;
		$newest_token  = null;

		if ( ! empty( $tokens ) ) {
			foreach ( $tokens as $token ) {
				if ( method_exists( $token, 'is_default' ) && $token->is_default() ) {
					$default_token = $token;
					break;
				}
				if ( null === $newest_token || $token->get_id() > $newest_token->get_id() ) {
					$newest_token = $token;
				}
			}
		}

		// WooCommerce keeps one default card per customer across all payment methods, so a card
		// saved with another gateway takes the default away. Fall back to the Straumur card the
		// customer chose last, and to the newest one when that is not known.
		if ( ! $default_token && ! empty( $tokens ) ) {
			$chosen_id = (int) get_user_meta( $order->get_user_id(), '_straumur_payment_token', true );
			foreach ( $tokens as $token ) {
				if ( $chosen_id > 0 && (int) $token->get_id() === $chosen_id ) {
					$default_token = $token;
					break;
				}
			}
		}

		if ( ! $default_token ) {
			$default_token = $newest_token;
		}

		if ( ! $default_token ) {
			$this->logger->error(
				'No saved card found for order ' . $order->get_id(),
				$this->context
			);

			// Mark the renewal failed so the customer is asked to pay it, which saves a card.
			$order->update_status(
				'failed',
				esc_html__( 'Subscription renewal failed: the customer has no saved card.', 'straumur-payments-for-woocommerce' )
			);

			return array( 'result' => 'failure' );
		}
		$token_value = $default_token->get_token();

		// Convert amount to minor units.
		$amount_minor = (int) round( $amount * 100 );
		$currency     = $order->get_currency();
		$reference    = (string) $order->get_id();

		// Retrieve shopper IP (if available) and origin.
		$shopper_ip = method_exists( $order, 'get_customer_ip_address' ) ? $order->get_customer_ip_address() : '';
		$origin     = home_url( '/' );

		// Build return URL in case additional action is required.
		$return_url = add_query_arg(
			array(
				'wc-api'         => $this->id,
				'order_id'       => $order->get_id(),
				'key'            => $order->get_order_key(),
				'straumur_nonce' => wp_create_nonce( 'straumur_process_return' ),
			),
			home_url( '/' )
		);

		// Process token payment via API (uses get_api()).
		$api      = $this->get_api();
		$response = $api->process_token_payment(
			$token_value,
			$amount_minor,
			$currency,
			$reference,
			$shopper_ip,
			$origin,
			'Web',
			$return_url
		);

		if ( isset( $response['resultCode'] ) && 'Authorised' === $response['resultCode'] ) {
			// Save the payfacReference for future refund/capture operations
			if ( ! empty( $response['payfacReference'] ) ) {
				$payfac_reference = sanitize_text_field( $response['payfacReference'] );
				$order->update_meta_data( '_straumur_payfac_reference', $payfac_reference );
				$order->save();

				$this->logger->info(
					sprintf(
						'Saved payfacReference %s for subscription payment on order %d',
						$payfac_reference,
						$order->get_id()
					),
					$this->context
				);
			} else {
				$this->logger->warning(
					sprintf(
						'No payfacReference received for authorized subscription payment on order %d',
						$order->get_id()
					),
					$this->context
				);
			}

			// Determine if the order should be marked completed or just payment complete.
			$mark_as_complete = WC_Straumur_Settings::is_complete_order_on_payment();
			if ( ! $order->needs_processing() ) {
				$mark_as_complete = true;
			}

			if ( $mark_as_complete ) {
				$order->update_status(
					'completed',
					esc_html__( 'Subscription renewal authorized via token payment.', 'straumur-payments-for-woocommerce' )
				);
			} else {
				$order->payment_complete();
				$order->add_order_note(
					esc_html__( 'Subscription renewal authorized via token payment.', 'straumur-payments-for-woocommerce' )
				);
			}

			$this->logger->info(
				'Subscription payment authorized for order ' . $order->get_id(),
				$this->context
			);

			return array( 'result' => 'success' );
		} elseif ( isset( $response['resultCode'] ) && 'RedirectShopper' === $response['resultCode'] ) {
			$redirect_url = $response['redirect']['url'] ?? '';
			$order->add_order_note(
				sprintf(
					/* translators: %s: redirect URL for additional payment steps. */
					esc_html__( 'Subscription renewal requires redirect: %s', 'straumur-payments-for-woocommerce' ),
					$redirect_url
				)
			);
			$this->logger->info(
				'Subscription payment requires redirect for order ' . $order->get_id(),
				$this->context
			);

			return array(
				'result'   => 'success',
				'redirect' => $redirect_url,
			);
		} else {
			$order->update_status(
				'failed',
				esc_html__( 'Token payment failed.', 'straumur-payments-for-woocommerce' )
			);
			$this->logger->error(
				'Subscription payment failed for order ' . $order->get_id()
				. '. Response: ' . wp_json_encode( WC_Straumur_Log_Redactor::summarize( (array) $response ) ),
				$this->context
			);

			return array( 'result' => 'failure' );
		}
	}



	/**
	 * Handle the return from Straumur's payment gateway
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function process_return(): void {
		if (
			! isset( $_GET['straumur_nonce'] )
			|| ! wp_verify_nonce(
				sanitize_text_field( wp_unslash( $_GET['straumur_nonce'] ) ),
				'straumur_process_return'
			)
		) {
			wp_die( esc_html__( 'Nonce verification failed.', 'straumur-payments-for-woocommerce' ) );
		}

		$order_id = isset( $_GET['order_id'] ) ? absint( wp_unslash( $_GET['order_id'] ) ) : 0;
		$order    = wc_get_order( $order_id );

		if ( ! $order ) {
			wp_safe_redirect( wc_get_cart_url() );
			exit;
		}

		// A subscription instead of an order: the customer is back from changing the card on it.
		$is_card_change = $this->is_card_change( $order );

		$order_key     = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		$url_reference = isset( $_GET['checkoutReference'] )
			? sanitize_text_field( wp_unslash( $_GET['checkoutReference'] ) )
			: '';

		// The order ID in the URL proves nothing. Only a return that carries the order's key may
		// continue, and only with the session this shop created for that order.
		$checkout_reference = WC_Straumur_Return_Guard::bound_checkout_reference( $order, $order_key, $url_reference );

		if ( '' === $checkout_reference ) {
			$this->logger->warning(
				sprintf( 'Return for order %d refused: order key or payment session does not match.', $order_id ),
				$this->context
			);
			wc_add_notice(
				esc_html__( 'Unable to verify payment status. Please try again.', 'straumur-payments-for-woocommerce' ),
				'error'
			);
			// Not the order's payment page: its URL contains the order key.
			wp_safe_redirect( wc_get_cart_url() );
			exit;
		}

		$api             = $this->get_api();
		$status_response = $api->get_session_status( $checkout_reference );

		if ( ! $status_response && $is_card_change ) {
			// Not "Payment method updated.", which WooCommerce Subscriptions queued before the
			// customer left: the outcome is not known. A subscription has no payment page either.
			wc_clear_notices();
			wc_add_notice(
				esc_html__( 'Unable to verify payment status. Please try again.', 'straumur-payments-for-woocommerce' ),
				'error'
			);
			wp_safe_redirect( $order->get_view_order_url() );
			exit;
		}

		if ( ! $status_response ) {
			wc_add_notice(
				esc_html__( 'Unable to verify payment status. Please try again.', 'straumur-payments-for-woocommerce' ),
				'error'
			);
			$checkout_url = $order->get_checkout_payment_url();
			wp_safe_redirect( $checkout_url ? $checkout_url : wc_get_cart_url() );
			exit;
		}

		// Back from changing the card on a subscription: nothing was paid, so there is no order
		// to thank for. The card itself arrives with the webhook.
		if ( $is_card_change ) {
			// WooCommerce Subscriptions queued "Payment method updated." before the customer
			// left for the payment page. Only the outcome below is true.
			wc_clear_notices();

			if ( isset( $status_response['payfacReference'] ) ) {
				wc_add_notice(
					esc_html__( 'Your new card has been received and will be used for future payments of your subscription.', 'straumur-payments-for-woocommerce' ),
					'success'
				);
			} else {
				wc_add_notice(
					esc_html__( 'Your card was not changed. Please try again.', 'straumur-payments-for-woocommerce' ),
					'error'
				);
			}

			wp_safe_redirect( $order->get_view_order_url() );
			exit;
		}

		if ( isset( $status_response['payfacReference'] ) ) {
			$payfac_ref = sanitize_text_field( $status_response['payfacReference'] );
			$order->update_meta_data( '_straumur_payfac_reference', $payfac_ref );
			$order->save();

			wc_add_notice(
				esc_html__( 'Thank you for your order! Your payment is being processed.', 'straumur-payments-for-woocommerce' ),
				'success'
			);

			$redirect_url = ! empty( $this->custom_success_url )
				? $this->custom_success_url
				: $this->get_return_url( $order );

			wp_safe_redirect( $redirect_url );
			exit;
		} else {
			wc_add_notice(
				esc_html__( 'Your payment session was not completed. Please try again.', 'straumur-payments-for-woocommerce' ),
				'error'
			);
			$checkout_url = $order->get_checkout_payment_url();
			wp_safe_redirect( $checkout_url ? $checkout_url : wc_get_cart_url() );
			exit;
		}
	}

	/**
	 * Process a refund for an order.
	 *
	 * Handles both partial and full refunds via the Straumur refund API.
	 * The refund is asynchronous: this method sends the request and Straumur
	 * confirms the result via webhook. WooCommerce has already created the
	 * refund record before calling this method, so on success we only track
	 * the request for webhook matching.
	 *
	 * @since 2.1.0
	 *
	 * @param int        $order_id The order ID.
	 * @param float|null $amount   The amount to refund, or null for a full refund.
	 * @param string     $reason   The reason for the refund.
	 * @return bool|WP_Error True on success, WP_Error on failure.
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			$this->logger->error(
				sprintf( 'Refund failed: Order %d not found.', $order_id ),
				$this->context
			);
			return new WP_Error( 'invalid_order', __( 'Order not found.', 'straumur-payments-for-woocommerce' ) );
		}

		// Check that the order was paid via Straumur.
		if ( $order->get_payment_method() !== $this->id ) {
			return new WP_Error(
				'invalid_payment_method',
				__( 'This order was not paid via Straumur.', 'straumur-payments-for-woocommerce' )
			);
		}

		// The payfac reference is required for refunds and is only available after capture.
		$payfac_reference = $order->get_meta( '_straumur_payfac_reference' );
		if ( empty( $payfac_reference ) ) {
			$this->logger->error(
				sprintf( 'Refund failed: No payfac reference found for order %d.', $order_id ),
				$this->context
			);
			return new WP_Error(
				'missing_reference',
				__( 'Cannot refund: Payment reference not found. The payment may not have been captured yet.', 'straumur-payments-for-woocommerce' )
			);
		}

		// Use remaining refundable amount when no specific amount is given.
		$refund_amount = null !== $amount ? (float) $amount : (float) $order->get_remaining_refund_amount();

		if ( $refund_amount <= 0 ) {
			return new WP_Error(
				'invalid_amount',
				__( 'Refund amount must be greater than zero.', 'straumur-payments-for-woocommerce' )
			);
		}

		// Convert to minor units (Straumur treats all currencies as 2-decimal).
		$amount_minor = (int) round( $refund_amount * 100 );

		// Acquire a transient lock to prevent duplicate concurrent requests.
		$lock_key = '_straumur_refund_lock_' . $order_id;
		if ( get_transient( $lock_key ) ) {
			return new WP_Error(
				'refund_in_progress',
				__( 'A refund request is already being processed for this order. Please wait a moment and try again.', 'straumur-payments-for-woocommerce' )
			);
		}
		set_transient( $lock_key, true, 30 );

		// Block duplicate requests while an identical refund is still awaiting confirmation.
		// Prune stale entries older than 24 hours before checking.
		$pending_refunds = $order->get_meta( '_straumur_pending_refunds' );
		if ( ! is_array( $pending_refunds ) ) {
			$pending_refunds = array();
		}

		$pending_refunds = array_filter(
			$pending_refunds,
			function ( $pending ) {
				if ( ! isset( $pending['requested_at'] ) ) {
					return true;
				}
				$age_hours = ( time() - (int) get_gmt_from_date( $pending['requested_at'], 'U' ) ) / HOUR_IN_SECONDS;
				return $age_hours < 24;
			}
		);

		foreach ( $pending_refunds as $pending ) {
			if ( isset( $pending['amount'] ) && abs( $pending['amount'] - $amount_minor ) < 1 ) {
				delete_transient( $lock_key );
				$this->logger->warning(
					sprintf(
						'Refund request blocked: Similar pending refund exists for order %d (amount: %d)',
						$order_id,
						$amount_minor
					),
					$this->context
				);
				return new WP_Error(
					'duplicate_refund',
					__( 'A refund for this amount is already awaiting confirmation from Straumur. Please wait for it to be processed.', 'straumur-payments-for-woocommerce' )
				);
			}
		}

		// Send the refund request to Straumur.
		$api      = $this->get_api();
		$response = $api->refund(
			(string) $order_id,
			$payfac_reference,
			$amount_minor,
			$order->get_currency(),
			'CUSTOMER REQUEST'
		);

		if ( ! $response || ! isset( $response['responseIdentifier'] ) ) {
			delete_transient( $lock_key );
			$this->logger->error(
				sprintf( 'Refund API request failed for order %d.', $order_id ),
				$this->context
			);
			return new WP_Error(
				'api_error',
				__( 'Failed to send refund request to Straumur. Please try again.', 'straumur-payments-for-woocommerce' )
			);
		}

		// Track the pending refund so the webhook can match the confirmation.
		$pending_refunds[] = array(
			'response_identifier' => sanitize_text_field( $response['responseIdentifier'] ),
			'amount'              => $amount_minor,
			'requested_at'        => current_time( 'mysql' ),
		);
		$order->update_meta_data( '_straumur_pending_refunds', $pending_refunds );
		$order->update_meta_data( '_straumur_refund_requested', 'yes' );
		$order->save();

		delete_transient( $lock_key );

		$note = sprintf(
			/* translators: 1: refund amount, 2: response identifier */
			__( 'Refund request of %1$s sent to Straumur. Reference: %2$s. Awaiting confirmation.', 'straumur-payments-for-woocommerce' ),
			wc_price( $refund_amount, array( 'currency' => $order->get_currency() ) ),
			esc_html( $response['responseIdentifier'] )
		);
		if ( ! empty( $reason ) ) {
			$note .= ' ' . sprintf(
				/* translators: %s: refund reason */
				__( 'Reason: %s', 'straumur-payments-for-woocommerce' ),
				esc_html( $reason )
			);
		}
		$order->add_order_note( $note );

		$this->logger->info(
			sprintf(
				'Refund request sent for order %d: amount=%d, responseIdentifier=%s',
				$order_id,
				$amount_minor,
				$response['responseIdentifier']
			),
			$this->context
		);

		return true;
	}
}
