<?php

/**
 * Straumur Webhook Handler Class
 *
 * Handles incoming webhooks from Straumur's payment system and updates orders accordingly.
 *
 * @package Straumur\Payments
 * @since   1.0.0
 */

declare(strict_types=1);

namespace Straumur\Payments;

use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_Error;

use function esc_html__;
use function esc_html;
use function sanitize_text_field;
use function sprintf;
use function wp_json_encode;
use function number_format;
use function absint;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Ensure the settings class is available.
if ( ! class_exists( 'Straumur\Payments\WC_Straumur_Settings' ) ) {
	require_once __DIR__ . '/class-wc-straumur-settings.php';
}

/**
 * Class WC_Straumur_Webhook_Handler
 *
 * Manages registration of the webhook REST route and processes the incoming Straumur payloads.
 *
 * @since 1.0.0
 */
class WC_Straumur_Webhook_Handler {


	/**
	 * Webhook event types
	 */
	public const EVENT_AUTHORIZATION = 'authorization';
	public const EVENT_CAPTURE       = 'capture';
	public const EVENT_REFUND        = 'refund';
	public const EVENT_TOKENIZATION  = 'tokenization';

	/**
	 * Payment method code Straumur sends for Straumur Kortalán payments.
	 *
	 * @since 2.2.2
	 */
	public const PAYMENT_METHOD_KORTALAN = 'KOR';

	/**
	 * Initialize the webhook routes.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function init(): void {
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
	}

	/**
	 * Register custom REST API routes for Straumur webhooks.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function register_routes(): void {
		register_rest_route(
			'straumur/v1',
			'/payment-callback',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'handle_payment_callback' ),
				'permission_callback' => array( self::class, 'check_webhook_hmac' ),
			)
		);
	}

	/**
	 * Permission callback for verifying the HMAC signature.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request The incoming REST request.
	 * @return true|WP_Error True if signature is valid, WP_Error otherwise.
	 */
	public static function check_webhook_hmac( WP_REST_Request $request ) {
		$body = $request->get_body();

		// Log only the allow-listed fields: the payload carries card, token and signature data.
		$log_data = json_decode( $body, true );
		if ( is_array( $log_data ) ) {
			self::log_message( 'Incoming webhook: ' . wp_json_encode( WC_Straumur_Log_Redactor::summarize( $log_data ) ) );
		} else {
			self::log_message( 'Incoming webhook: Invalid JSON payload' );
		}

		// Parse JSON payload
		$data = json_decode( $body, true );
		if ( ! is_array( $data ) ) {
			self::log_message( esc_html__( 'Invalid JSON payload.', 'straumur-payments-for-woocommerce' ) );
			return new WP_Error(
				'straumur_invalid_json',
				esc_html__( 'Invalid JSON payload.', 'straumur-payments-for-woocommerce' ),
				array( 'status' => 400 )
			);
		}

		// Only the signature is required. The references are part of the signed values (an
		// empty one is signed as an empty string), and terminal payments and payment links
		// come without a merchantReference or checkoutReference.
		if ( empty( $data['hmacSignature'] ) || ! is_string( $data['hmacSignature'] ) ) {
			self::log_message(
				sprintf(
					/* translators: %s: field name */
					esc_html__( 'Required field missing: %s.', 'straumur-payments-for-woocommerce' ),
					'hmacSignature'
				)
			);
			return new WP_Error(
				'straumur_missing_field',
				sprintf(
					/* translators: %s: field name */
					esc_html__( 'Required field missing: %s.', 'straumur-payments-for-woocommerce' ),
					'hmacSignature'
				),
				array( 'status' => 400 )
			);
		}

		$signature = $data['hmacSignature'];

		// Validate the HMAC signature
		$is_valid = self::validate_hmac_signature( $data, $signature );

		if ( ! $is_valid ) {
			return new WP_Error(
				'straumur_invalid_signature',
				esc_html__( 'Invalid HMAC signature.', 'straumur-payments-for-woocommerce' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Process the Straumur payment callback after HMAC validation.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request {
	 *     The incoming REST request. Expects a JSON body with:
	 *     @type string $hmacSignature      Base64-encoded signature.
	 *     @type string $merchantReference  The WooCommerce order ID.
	 *     @type bool   $success            Indicates if the payment succeeded.
	 *     @type array  $additionalData     Additional event data from Straumur.
	 * }
	 * @return WP_REST_Response|WP_Error Response with appropriate status.
	 */
	public static function handle_payment_callback( WP_REST_Request $request ) {
		$body = $request->get_body();
		$data = json_decode( $body, true );
		if ( ! is_array( $data ) ) {
			$data = array();
		}

		// Process in a try-catch block to ensure we catch all exceptions
		try {
			// Straumur sends every payment on the merchant's contracts, including terminal
			// payments and other channels. Acknowledge those without touching any order.
			$order = self::find_shop_order( $data );
			if ( is_string( $order ) ) {
				return self::ignore_event( $data, $order );
			}

			// Process with a database transaction if available
			global $wpdb;
			$transaction_started = false;

			if ( method_exists( $wpdb, 'query' ) && ! defined( 'WP_DEBUG' ) && function_exists( 'wc_transaction_query' ) ) {
				wc_transaction_query( 'start' );
				$transaction_started = true;
			}

			// A subscription, not an order: the customer changed the card on it. Nothing was paid,
			// so none of the payment handling below may run.
			if ( self::is_subscription( $order ) ) {
				if ( ! self::is_card_change_session( $order, $data ) ) {
					if ( $transaction_started ) {
						wc_transaction_query( 'rollback' );
					}
					return self::ignore_event( $data, 'not_the_card_change_session' );
				}

				$result = self::handle_card_change_event( $order, $data );

				if ( is_wp_error( $result ) ) {
					if ( $transaction_started ) {
						wc_transaction_query( 'rollback' );
					}
					return $result;
				}

				if ( $transaction_started ) {
					wc_transaction_query( 'commit' );
				}

				return new WP_REST_Response(
					array( 'message' => esc_html__( 'Webhook processed successfully.', 'straumur-payments-for-woocommerce' ) ),
					200
				);
			}

			// If success is explicitly false, treat it as a failed transaction
			if ( isset( $data['success'] ) && ( 'false' === $data['success'] || false === $data['success'] ) ) {
				$result = self::handle_failed_webhook( $order, $data );

				if ( is_wp_error( $result ) ) {
					if ( $transaction_started ) {
						wc_transaction_query( 'rollback' );
					}
					return $result;
				}

				if ( $transaction_started ) {
					wc_transaction_query( 'commit' );
				}

				return new WP_REST_Response(
					array( 'message' => esc_html__( 'Failed payment processed successfully.', 'straumur-payments-for-woocommerce' ) ),
					200
				);
			}

			// Process the webhook for successful payments
			$result = self::process_webhook_data( $order, $data );

			if ( is_wp_error( $result ) ) {
				if ( $transaction_started ) {
					wc_transaction_query( 'rollback' );
				}
				return $result;
			}

			if ( $transaction_started ) {
				wc_transaction_query( 'commit' );
			}

			return new WP_REST_Response(
				array( 'message' => esc_html__( 'Webhook processed successfully.', 'straumur-payments-for-woocommerce' ) ),
				200
			);
		} catch ( \Throwable $e ) {
			self::log_message( 'Exception processing webhook: ' . $e->getMessage() );

			if ( isset( $transaction_started ) && $transaction_started ) {
				wc_transaction_query( 'rollback' );
			}

			return new WP_Error(
				'straumur_processing_error',
				esc_html__( 'Error processing webhook.', 'straumur-payments-for-woocommerce' ),
				array( 'status' => 500 )
			);
		}
	}

	/**
	 * Find the order of this shop that a webhook event belongs to.
	 *
	 * The plugin sends the WooCommerce order ID as the payment reference, so an event belongs to
	 * this shop only when its merchantReference is exactly a positive order ID and that order was
	 * paid with Straumur. Anything else is a payment from another channel on the same contract
	 * (a terminal, a payment link, another integration), whose reference must not be read as an
	 * order ID: "742eac9d-..." is not order 742.
	 *
	 * @since 2.2.3
	 *
	 * @param array $data Decoded JSON payload.
	 * @return \WC_Order|string The order, or the reason the event is not for this shop.
	 */
	private static function find_shop_order( array $data ) {
		$reference = $data['merchantReference'] ?? '';
		if ( is_int( $reference ) ) {
			$reference = (string) $reference;
		}

		if ( ! is_string( $reference ) || '' === $reference ) {
			return 'no_reference';
		}

		// Digits only, no leading zero, and short enough to be an order ID. \A and \z anchor the
		// whole string: $ would also match before a trailing newline, and (int) "742\n" is 742.
		if ( 1 !== preg_match( '/\A[1-9][0-9]{0,17}\z/', $reference ) ) {
			return 'not_an_order_id';
		}

		$order = wc_get_order( (int) $reference );
		if ( ! $order instanceof \WC_Order ) {
			return 'order_not_found';
		}

		if ( ! WC_Straumur_Settings::is_straumur_gateway( (string) $order->get_payment_method() ) ) {
			// A subscription moves to Straumur only when the new card arrives, so the event of a
			// card change this shop started is accepted while it is still on another method.
			if ( self::is_subscription( $order ) && self::is_card_change_session( $order, $data ) ) {
				return $order;
			}

			return 'other_payment_method';
		}

		return $order;
	}

	/**
	 * Whether the order a webhook names is a WooCommerce Subscriptions subscription.
	 *
	 * @since 2.3.0
	 *
	 * @param \WC_Order $order The order found by find_shop_order().
	 * @return bool
	 */
	private static function is_subscription( $order ): bool {
		return function_exists( 'wcs_is_subscription' ) && wcs_is_subscription( $order );
	}

	/**
	 * Whether an event belongs to a card change session this shop created for a subscription.
	 *
	 * The plugin only ever uses a subscription's ID as a payment reference for card change
	 * sessions, so any other event carrying the same number is a payment from another channel.
	 * The last few sessions are accepted: a customer can start a second card change before
	 * the webhook of the first arrives.
	 *
	 * @since 2.3.0
	 *
	 * @param \WC_Order $subscription The subscription.
	 * @param array     $data         Decoded JSON payload.
	 * @return bool
	 */
	private static function is_card_change_session( $subscription, array $data ): bool {
		$event_reference = isset( $data['checkoutReference'] ) && is_string( $data['checkoutReference'] )
			? $data['checkoutReference'] : '';

		return WC_Straumur_Return_Guard::is_card_change_reference( $subscription, $event_reference );
	}

	/**
	 * Handle an event from the session in which a customer changed the card on a subscription.
	 *
	 * Only the tokenization event matters: it carries the new card, which becomes the customer's
	 * card for renewals. The zero amount authorization that comes with it is not a payment, and a
	 * refused card leaves the old one in place. The subscription's status is never changed here.
	 *
	 * @since 2.3.0
	 *
	 * @param \WC_Order $subscription The subscription.
	 * @param array     $data         Decoded JSON payload.
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	private static function handle_card_change_event( $subscription, array $data ) {
		$additional_data = isset( $data['additionalData'] ) && is_array( $data['additionalData'] ) ? $data['additionalData'] : array();
		$event_type      = isset( $additional_data['eventType'] ) ? sanitize_text_field( strtolower( $additional_data['eventType'] ) ) : 'unknown';
		$failed          = isset( $data['success'] ) && ( 'false' === $data['success'] || false === $data['success'] );

		$event_key = hash(
			'sha256',
			wp_json_encode(
				array(
					'payfacReference' => isset( $data['payfacReference'] ) ? sanitize_text_field( $data['payfacReference'] ) : '',
					'eventType'       => $event_type,
					'success'         => $failed ? 'false' : 'true',
				)
			)
		);

		if ( self::is_already_processed( $subscription, $event_key ) ) {
			self::log_message( sprintf( 'Duplicate card change event for subscription %d - skipping', $subscription->get_id() ) );
			return true;
		}

		if ( $failed ) {
			$reason = isset( $data['reason'] ) ? sanitize_text_field( $data['reason'] ) : '';

			self::mark_as_processed( $subscription, $event_key );
			$subscription->add_order_note(
				sprintf(
					/* translators: %s: reason the card was refused */
					esc_html__( 'The customer tried to change the card for automatic payments, but it was refused: %s. The previous card is still in use.', 'straumur-payments-for-woocommerce' ),
					esc_html( $reason )
				)
			);
			$subscription->save();

			return true;
		}

		if ( self::EVENT_TOKENIZATION !== $event_type || empty( $additional_data['token'] ) ) {
			self::log_message(
				sprintf( 'Card change for subscription %d: no action for event "%s"', $subscription->get_id(), $event_type )
			);
			return true;
		}

		// Webhooks can arrive late or be retried. The card of an earlier card change must not
		// replace the card of a later one that has already been saved.
		$event_reference   = isset( $data['checkoutReference'] ) && is_string( $data['checkoutReference'] ) ? $data['checkoutReference'] : '';
		$applied_reference = (string) $subscription->get_meta( WC_Straumur_Return_Guard::CARD_CHANGE_APPLIED_META );

		if (
			'' !== $applied_reference
			&& WC_Straumur_Return_Guard::card_change_position( $subscription, $event_reference )
				< WC_Straumur_Return_Guard::card_change_position( $subscription, $applied_reference )
		) {
			self::mark_as_processed( $subscription, $event_key );
			$subscription->save();
			self::log_message(
				sprintf( 'Card change for subscription %d: a later card change is already saved - skipping', $subscription->get_id() )
			);
			return true;
		}

		// The saved card belongs to the customer, not to this subscription. A session the
		// customer started later, on another subscription or for an order, may already have
		// saved its card.
		$customer_id   = (int) $subscription->get_user_id();
		$event_started = WC_Straumur_Return_Guard::card_change_started( $subscription, $event_reference );

		if ( self::customer_has_later_card( $customer_id, $event_started ) ) {
			// The later card stays. The customer did complete this card change, though, so the
			// subscription is finished below like any other: it is paid with the card in use.
			self::log_message(
				sprintf( 'Card change for subscription %d: the customer has saved a card from a later session - keeping that card', $subscription->get_id() )
			);

			$note = sprintf(
				/* translators: %s: last four digits of the card in use */
				esc_html__( 'The customer changed the card for automatic payments, but has saved another card since starting this change. The card ending in %s is the one in use.', 'straumur-payments-for-woocommerce' ),
				esc_html( self::card_in_use_summary( $customer_id ) )
			);
		} else {
			$token_result = self::save_token_data( $subscription, $data );
			if ( is_wp_error( $token_result ) ) {
				return $token_result;
			}

			self::remember_customer_card( $customer_id, $event_started );

			$card_summary = isset( $additional_data['cardSummary'] ) ? sanitize_text_field( $additional_data['cardSummary'] ) : '';

			$note = sprintf(
				/* translators: %s: last four digits of the card */
				esc_html__( 'The customer changed the card for automatic payments. The card ending in %s will be used from now on.', 'straumur-payments-for-woocommerce' ),
				esc_html( $card_summary )
			);
		}

		$subscription->update_meta_data( WC_Straumur_Return_Guard::CARD_CHANGE_APPLIED_META, $event_reference );

		// The customer's card is in place: only now does a subscription that was paid another way
		// move to Straumur. WooCommerce Subscriptions also tells the previous payment method.
		if (
			'straumur' !== $subscription->get_payment_method()
			&& is_callable( array( '\WC_Subscriptions_Change_Payment_Gateway', 'update_payment_method' ) )
		) {
			\WC_Subscriptions_Change_Payment_Gateway::update_payment_method( $subscription, 'straumur' );
		}

		// And only now does it renew automatically, if it was renewed by hand before.
		if ( is_callable( array( $subscription, 'set_requires_manual_renewal' ) ) ) {
			$subscription->set_requires_manual_renewal( false );
		}

		self::mark_as_processed( $subscription, $event_key );
		$subscription->add_order_note( $note );
		$subscription->save();

		return true;
	}

	/**
	 * Acknowledge a correctly signed event that is not for an order of this shop.
	 *
	 * Straumur treats any answer other than 2xx as the endpoint failing, so the event is
	 * answered with 200 and no order is touched.
	 *
	 * @since 2.2.3
	 *
	 * @param array  $data   Decoded JSON payload.
	 * @param string $reason Why the event is not for this shop.
	 * @return WP_REST_Response
	 */
	private static function ignore_event( array $data, string $reason ): WP_REST_Response {
		self::log_message(
			sprintf(
				'Ignored webhook (%s): %s',
				$reason,
				wp_json_encode( WC_Straumur_Log_Redactor::summarize( $data ) )
			)
		);

		return new WP_REST_Response(
			array(
				'message' => esc_html__( 'Ignored: not an order of this shop.', 'straumur-payments-for-woocommerce' ),
				'ignored' => true,
			),
			200
		);
	}

	/**
	 * Handle a failed transaction event from Straumur.
	 *
	 * Expects $data to contain at least 'payfacReference' and 'reason'.
	 *
	 * @since 1.0.0
	 * @since 2.2.3 Takes the order found by find_shop_order().
	 *
	 * @param \WC_Order $order The order the event is for.
	 * @param array     $data {
	 *     Decoded JSON payload from Straumur.
	 *
	 *     @type string $merchantReference WooCommerce order ID.
	 *     @type string $payfacReference   Payfac reference for the transaction.
	 *     @type string $reason            Reason for failure, e.g. 'Refused', 'Expired Card'.
	 *     @type mixed  $additionalData    Additional optional data.
	 * }
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	private static function handle_failed_webhook( $order, array $data ) {
		$order_id = $order->get_id();

		// Get payment details
		$payfac_reference = isset( $data['payfacReference'] ) ? sanitize_text_field( $data['payfacReference'] ) : '';
		$reason           = isset( $data['reason'] ) ? sanitize_text_field( $data['reason'] ) : esc_html__( 'Transaction failed', 'straumur-payments-for-woocommerce' );
		$additional_data  = isset( $data['additionalData'] ) && is_array( $data['additionalData'] ) ? $data['additionalData'] : array();
		$event_type       = isset( $additional_data['eventType'] ) ? sanitize_text_field( strtolower( $additional_data['eventType'] ) ) : 'unknown';

		// A failed refund must clear its pending tracker, otherwise process_refund()
		// would keep blocking that amount as a duplicate forever.
		if ( self::EVENT_REFUND === $event_type ) {
			$pending_refunds = $order->get_meta( '_straumur_pending_refunds' );
			if ( is_array( $pending_refunds ) && ! empty( $pending_refunds ) ) {
				return self::handle_failed_refund( $order, $data, $payfac_reference, $reason, $pending_refunds );
			}
		}

		// Create failure note based on reason
		if ( 0 === strcasecmp( 'Refused', $reason ) ) {
			$note = esc_html__( 'Payment declined: The card was refused (declined).', 'straumur-payments-for-woocommerce' );
		} elseif ( 0 === strcasecmp( 'Expired Card', $reason ) ) {
			$note = esc_html__( 'Payment failed: The card has expired.', 'straumur-payments-for-woocommerce' );
		} elseif ( 0 === strcasecmp( '3D Not Authenticated', $reason ) ) {
			$note = esc_html__( 'Payment failed: 3D Secure verification failed.', 'straumur-payments-for-woocommerce' );
		} else {
			/* translators: 1: event type, 2: reason text, 3: payfac reference */
			$note = sprintf(
				/* translators: 1: event type, 2: reason text, 3: payfac reference */
				esc_html__( 'Straumur %1$s failed: %2$s. Reference: %3$s', 'straumur-payments-for-woocommerce' ),
				esc_html( ucfirst( $event_type ) ),
				esc_html( $reason ),
				esc_html( $payfac_reference )
			);
		}

		// Store fail data as order meta for future reference
		$order->update_meta_data(
			'_straumur_last_failure',
			wp_json_encode(
				array(
					'timestamp'        => current_time( 'mysql' ),
					'reason'           => $reason,
					'payfac_reference' => $payfac_reference,
					'event_type'       => $event_type,
				)
			)
		);

		// Add the failure note to the order
		$order->add_order_note( $note );
		$order->save();

		self::log_message( sprintf( 'Handled failed webhook for order %d: %s', $order_id, $note ) );

		return true;
	}

	/**
	 * Process a successful (or partially successful) Straumur webhook.
	 *
	 * @since 1.0.0
	 * @since 2.2.3 Takes the order found by find_shop_order().
	 *
	 * @param \WC_Order $order The order the event is for.
	 * @param array     $data  Decoded JSON payload.
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	private static function process_webhook_data( $order, array $data ) {
		// Get payment details
		$additional_data  = isset( $data['additionalData'] ) && is_array( $data['additionalData'] ) ? $data['additionalData'] : array();
		$event_type       = isset( $additional_data['eventType'] ) ? sanitize_text_field( strtolower( $additional_data['eventType'] ) ) : 'unknown';
		$payfac_reference = isset( $data['payfacReference'] ) ? sanitize_text_field( $data['payfacReference'] ) : '';
		$original_payfac  = isset( $additional_data['originalPayfacReference'] ) ? sanitize_text_field( $additional_data['originalPayfacReference'] ) : '';
		$raw_amount       = isset( $data['amount'] ) ? absint( $data['amount'] ) : 0;

		// Create a unique event identifier using SHA-256 hash of key components
		$event_data = array(
			'payfacReference'         => $payfac_reference,
			'eventType'               => $event_type,
			'originalPayfacReference' => $original_payfac,
			'amount'                  => $raw_amount,
			'timestamp'               => isset( $data['timestamp'] ) ? sanitize_text_field( $data['timestamp'] ) : '',
		);
		$event_key  = hash( 'sha256', wp_json_encode( $event_data ) );

		// Check if this event was already processed
		if ( self::is_already_processed( $order, $event_key ) ) {
			self::log_message( sprintf( 'Duplicate webhook event key "%s" - skipping', $event_key ) );
			return true; // Successfully ignored duplicate
		}

		// If it's a tokenization event, handle the payment token save
		$card_held_back = false;
		if ( self::EVENT_TOKENIZATION === $event_type && ! empty( $additional_data['token'] ) ) {
			// The saved card belongs to the customer. A webhook that arrives late must not put the
			// card of this order back in place of one the customer saved after starting to pay it.
			$customer_id  = (int) $order->get_user_id();
			$card_started = WC_Straumur_Return_Guard::card_save_started( $order );

			if ( self::customer_has_later_card( $customer_id, $card_started ) ) {
				$card_held_back = true;
				self::log_message(
					sprintf( 'Order %d: the customer has saved a card from a later session - keeping that card', $order->get_id() )
				);
			} else {
				$token_result = self::save_token_data( $order, $data );
				if ( is_wp_error( $token_result ) ) {
					return $token_result;
				}

				self::remember_customer_card( $customer_id, $card_started );
			}
		}

		// Mark as processed and store webhook data
		self::mark_as_processed( $order, $event_key );

		// Store a sanitized version of the webhook data
		$sanitized_data = self::sanitize_webhook_data( $data );
		$order->update_meta_data( '_straumur_last_webhook', wp_json_encode( $sanitized_data ) );

		// Format amount for display
		$currency       = isset( $data['currency'] ) ? sanitize_text_field( $data['currency'] ) : '';
		$display_amount = self::format_amount( $raw_amount, $currency );

		// Process based on event type
		switch ( $event_type ) {
			case self::EVENT_AUTHORIZATION:
				return self::handle_authorization_event( $order, $data, $display_amount );

			case self::EVENT_REFUND:
				return self::handle_refund_event( $order, $data, $display_amount, $payfac_reference );

			case self::EVENT_CAPTURE:
				return self::handle_capture_event( $order, $display_amount, $payfac_reference );

			case self::EVENT_TOKENIZATION:
				return self::handle_tokenization_event( $order, $data, $card_held_back );

			default:
				$order->add_order_note(
					sprintf(
						/* translators: %s: event type */
						esc_html__( 'Unknown Straumur event type received: %s.', 'straumur-payments-for-woocommerce' ),
						esc_html( $event_type )
					)
				);
				$order->save();

				self::log_message(
					sprintf(
						'Unknown event type "%s" for order %d',
						$event_type,
						$order->get_id()
					)
				);
				return true;
		}
	}

	/**
	 * Handle an authorization event from Straumur.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order          The order object.
	 * @param array     $data           Webhook data.
	 * @param string    $display_amount Formatted amount for display.
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	private static function handle_authorization_event( $order, array $data, string $display_amount ) {
		// Get payment details
		$additional_data = isset( $data['additionalData'] ) && is_array( $data['additionalData'] )
			? $data['additionalData'] : array();

		$payment_method = isset( $additional_data['paymentMethod'] )
			? strtoupper( sanitize_text_field( $additional_data['paymentMethod'] ) ) : '';

		if ( self::PAYMENT_METHOD_KORTALAN === $payment_method ) {
			$payfac_reference = isset( $data['payfacReference'] ) ? sanitize_text_field( $data['payfacReference'] ) : '';
			return self::handle_kortalan_authorization( $order, $display_amount, $payfac_reference );
		}

		$card_number = isset( $additional_data['cardNumber'] )
			? sanitize_text_field( $additional_data['cardNumber'] ) : '';

		$auth_code = isset( $additional_data['authCode'] )
			? sanitize_text_field( $additional_data['authCode'] ) : '';

		$three_d_auth = isset( $additional_data['threeDAuthenticated'] )
			? sanitize_text_field( $additional_data['threeDAuthenticated'] ) : 'false';

		$three_d_text = ( 'true' === $three_d_auth )
			? esc_html__( 'verified by 3D Secure', 'straumur-payments-for-woocommerce' )
			: esc_html__( 'not verified by 3D Secure', 'straumur-payments-for-woocommerce' );

		// Check if manual capture is enabled
		$manual_capture = ( 'yes' === $order->get_meta( '_straumur_is_manual_capture' ) );

		if ( ! $manual_capture ) {
			return self::handle_authorization_auto_capture(
				$order,
				$display_amount,
				$card_number,
				$three_d_text,
				$auth_code
			);
		} else {
			return self::handle_authorization_manual_capture(
				$order,
				$display_amount,
				$card_number,
				$three_d_text,
				$auth_code
			);
		}
	}

	/**
	 * Handle an authorization event with auto-capture.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order          The order object.
	 * @param string    $display_amount Formatted authorized amount.
	 * @param string    $card_number    Masked card number.
	 * @param string    $three_d_text   Text describing 3D Secure state.
	 * @param string    $auth_code      Authorization code.
	 * @return true True on success.
	 */
	private static function handle_authorization_auto_capture(
		$order,
		string $display_amount,
		string $card_number,
		string $three_d_text,
		string $auth_code
	): bool {
		$note = sprintf(
			/* translators: 1: authorized amount, 2: masked card number, 3: 3D Secure text, 4: auth code */
			esc_html__( '%1$s was authorized to card %2$s, %3$s. Auth code: %4$s. Payment captured automatically.', 'straumur-payments-for-woocommerce' ),
			esc_html( $display_amount ),
			esc_html( $card_number ),
			esc_html( $three_d_text ),
			esc_html( $auth_code )
		);

		self::maybe_mark_order_paid( $order, $note );
		return true;
	}

	/**
	 * Handle an authorization event set for manual capture.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order          The order object.
	 * @param string    $display_amount Formatted authorized amount.
	 * @param string    $card_number    Masked card number.
	 * @param string    $three_d_text   Text describing 3D Secure state.
	 * @param string    $auth_code      Authorization code.
	 * @return true True on success.
	 */
	private static function handle_authorization_manual_capture(
		$order,
		string $display_amount,
		string $card_number,
		string $three_d_text,
		string $auth_code
	): bool {
		$note = sprintf(
			/* translators: 1: authorized amount, 2: masked card number, 3: 3D Secure text, 4: auth code */
			esc_html__( '%1$s was authorized to card %2$s, %3$s. Auth code: %4$s. Awaiting manual capture.', 'straumur-payments-for-woocommerce' ),
			esc_html( $display_amount ),
			esc_html( $card_number ),
			esc_html( $three_d_text ),
			esc_html( $auth_code )
		);

		$order->update_status( 'on-hold', $note );
		$order->save();

		return true;
	}

	/**
	 * Handle an approved Straumur Kortalán payment.
	 *
	 * Kortalán is a loan, not a card: the webhook carries no card number, 3D Secure result or
	 * authorization code, and there is nothing to capture later. The order is marked paid even when
	 * manual capture is on, because holding it for a capture that can never happen would leave it
	 * on hold for good.
	 *
	 * @since 2.2.2
	 *
	 * @param \WC_Order $order            The order object.
	 * @param string    $display_amount   Formatted amount.
	 * @param string    $payfac_reference Straumur Kortalán reference for the payment.
	 * @return true True on success.
	 */
	private static function handle_kortalan_authorization( $order, string $display_amount, string $payfac_reference ): bool {
		$note = sprintf(
			/* translators: 1: paid amount, 2: payment reference */
			esc_html__( '%1$s was paid with Straumur Kortalán. Reference: %2$s.', 'straumur-payments-for-woocommerce' ),
			esc_html( $display_amount ),
			esc_html( $payfac_reference )
		);

		// The shopper's return and the follow-up check mark the same order paid from Straumur's
		// status answer, and the return usually arrives within a moment of this event. They work
		// one at a time under a per-order lock; so does this.
		$order_id = (int) $order->get_id();
		$locked   = WC_Straumur_Kortalan::lock_or_wait( $order_id );

		try {
			// The order as it is stored now: one of them may have finished it since it was read.
			$stored   = WC_Straumur_Kortalan::fresh_order( $order_id );
			$current  = null !== $stored ? $stored : $order;
			$finished = $current->is_paid() || ! $current->has_status( WC_Straumur_Kortalan::PAYABLE_STATUSES );

			// A refund names the payment by this reference. The shopper's return stores it too, but a
			// shopper who never comes back leaves the webhook as the only place it arrives.
			if ( '' !== $payfac_reference && '' === (string) $current->get_meta( '_straumur_payfac_reference' ) ) {
				$order->update_meta_data( '_straumur_payfac_reference', $payfac_reference );
			}

			if ( $finished ) {
				// Paid already, or no longer waiting for a payment: record the event, change no status.
				$order->add_order_note( $note );
			} else {
				// An order started with the Straumur Kortalán option may have been moved to the card option
				// while the shopper was in the application. An order started with the card option, where the
				// shopper picked Kortalán on the payment page, stays a card option order.
				if ( WC_Straumur_Settings::KORTALAN_GATEWAY_ID === WC_Straumur_Return_Guard::session_gateway( $order ) ) {
					WC_Straumur_Kortalan::set_as_payment_method( $order );
				}

				self::maybe_mark_order_paid( $order, $note );
			}

			// An order that was already paid is not saved by the lines above.
			$order->save();
		} finally {
			if ( $locked ) {
				WC_Straumur_Kortalan::unlock( $order_id );
			}
		}

		return true;
	}

	/**
	 * Handle a refund event from Straumur.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order            The order object.
	 * @param array     $data             Webhook data.
	 * @param string    $display_amount   Formatted amount.
	 * @param string    $payfac_reference Payfac reference ID.
	 * @return true True on success.
	 */
	private static function handle_refund_event( $order, array $data, string $display_amount, string $payfac_reference ): bool {
		// Refunds initiated from the WooCommerce admin (process_refund) are tracked
		// in order meta and matched against the webhook confirmation here.
		$pending_refunds = $order->get_meta( '_straumur_pending_refunds' );
		if ( is_array( $pending_refunds ) && ! empty( $pending_refunds ) ) {
			return self::handle_admin_refund( $order, $data, $display_amount, $payfac_reference, $pending_refunds );
		}

		// Status-triggered refunds (full reversal via the reverse endpoint).
		if ( 'yes' === $order->get_meta( '_straumur_refund_requested' ) ) {
			return self::handle_refund( $order, $display_amount, $payfac_reference );
		} elseif ( 'yes' === $order->get_meta( '_straumur_cancel_requested' ) ) {
			return self::handle_cancellation( $order, $payfac_reference );
		} else {
			/* translators: %s: formatted refund or cancellation amount */
			$order->add_order_note(
				sprintf(
					/* translators: %s: formatted refund or cancellation amount */
					esc_html__( 'Straumur refund/cancellation %s (unknown type)', 'straumur-payments-for-woocommerce' ),
					esc_html( $display_amount )
				)
			);
			$order->save();

			return true;
		}
	}

	/**
	 * Handle a refund confirmation for an admin-initiated refund.
	 *
	 * Called when a refund webhook arrives for a refund that was started from
	 * the WooCommerce order screen (process_refund). The WooCommerce refund
	 * record already exists at this point, so this only confirms the result
	 * and clears the matched pending request from order meta.
	 *
	 * @since 2.1.0
	 *
	 * @param \WC_Order $order            The order object.
	 * @param array     $data             Webhook data.
	 * @param string    $display_amount   Formatted amount.
	 * @param string    $payfac_reference Payfac reference for this refund.
	 * @param array     $pending_refunds  Pending refund requests from order meta.
	 * @return true True on success.
	 */
	private static function handle_admin_refund(
		$order,
		array $data,
		string $display_amount,
		string $payfac_reference,
		array $pending_refunds
	): bool {
		$raw_amount      = isset( $data['amount'] ) ? absint( $data['amount'] ) : 0;
		$additional_data = isset( $data['additionalData'] ) && is_array( $data['additionalData'] ) ? $data['additionalData'] : array();
		$response_id     = isset( $additional_data['responseIdentifier'] ) ? sanitize_text_field( $additional_data['responseIdentifier'] ) : '';

		// Match the webhook to a pending refund, preferably by responseIdentifier.
		$matched_index = -1;

		// First pass: match by responseIdentifier (strong match).
		if ( '' !== $response_id ) {
			foreach ( $pending_refunds as $index => $pending ) {
				if ( isset( $pending['response_identifier'] ) && $pending['response_identifier'] === $response_id ) {
					$matched_index = $index;
					break;
				}
			}
		}

		// Second pass: fall back to amount matching only if there is exactly one
		// pending refund for that amount (avoids ambiguous matches).
		if ( $matched_index < 0 ) {
			$amount_matches = array();
			foreach ( $pending_refunds as $index => $pending ) {
				if ( isset( $pending['amount'] ) && abs( $pending['amount'] - $raw_amount ) < 2 ) {
					$amount_matches[] = $index;
				}
			}
			if ( 1 === count( $amount_matches ) ) {
				$matched_index = $amount_matches[0];
			}
		}

		if ( $matched_index < 0 ) {
			self::log_message(
				sprintf(
					'Refund webhook for order %d could not be matched to a pending refund. Amount: %d, Reference: %s',
					$order->get_id(),
					$raw_amount,
					$payfac_reference
				),
				'warning'
			);

			$order->add_order_note(
				sprintf(
					/* translators: 1: refund amount, 2: payfac reference */
					esc_html__( 'Straumur refund confirmed: %1$s. Reference: %2$s.', 'straumur-payments-for-woocommerce' ),
					esc_html( $display_amount ),
					esc_html( $payfac_reference )
				)
			);
			$order->save();

			return true;
		}

		$order->add_order_note(
			sprintf(
				/* translators: 1: refund amount, 2: payfac reference */
				esc_html__( 'Refund of %1$s confirmed by Straumur. Reference: %2$s.', 'straumur-payments-for-woocommerce' ),
				esc_html( $display_amount ),
				esc_html( $payfac_reference )
			)
		);

		self::log_message(
			sprintf(
				'Refund confirmed for order %d: %s (responseIdentifier: %s)',
				$order->get_id(),
				$display_amount,
				$response_id
			)
		);

		// Remove the matched pending refund and update or clear the meta.
		array_splice( $pending_refunds, $matched_index, 1 );

		if ( empty( $pending_refunds ) ) {
			$order->delete_meta_data( '_straumur_pending_refunds' );
		} else {
			$order->update_meta_data( '_straumur_pending_refunds', $pending_refunds );
		}

		$order->save();

		return true;
	}

	/**
	 * Handle a failed refund confirmation for an admin-initiated refund.
	 *
	 * Clears the matching pending refund tracker so the same amount can be
	 * retried, and records the failure on the order. The WooCommerce refund
	 * record was created optimistically when the request was sent, so the note
	 * asks the merchant to review it.
	 *
	 * @since 2.1.0
	 *
	 * @param \WC_Order $order            The order object.
	 * @param array     $data             Webhook data.
	 * @param string    $payfac_reference Payfac reference for this refund.
	 * @param string    $reason           Failure reason from Straumur.
	 * @param array     $pending_refunds  Pending refund requests from order meta.
	 * @return true True on success.
	 */
	private static function handle_failed_refund(
		$order,
		array $data,
		string $payfac_reference,
		string $reason,
		array $pending_refunds
	): bool {
		$raw_amount      = isset( $data['amount'] ) ? absint( $data['amount'] ) : 0;
		$additional_data = isset( $data['additionalData'] ) && is_array( $data['additionalData'] ) ? $data['additionalData'] : array();
		$response_id     = isset( $additional_data['responseIdentifier'] ) ? sanitize_text_field( $additional_data['responseIdentifier'] ) : '';

		// Match the webhook to a pending refund, preferably by responseIdentifier.
		$matched_index  = -1;
		$matched_amount = 0;

		// First pass: match by responseIdentifier (strong match).
		if ( '' !== $response_id ) {
			foreach ( $pending_refunds as $index => $pending ) {
				if ( isset( $pending['response_identifier'] ) && $pending['response_identifier'] === $response_id ) {
					$matched_index  = $index;
					$matched_amount = isset( $pending['amount'] ) ? $pending['amount'] : 0;
					break;
				}
			}
		}

		// Second pass: fall back to amount matching only if unambiguous.
		if ( $matched_index < 0 ) {
			$amount_matches = array();
			foreach ( $pending_refunds as $index => $pending ) {
				if ( isset( $pending['amount'] ) && abs( $pending['amount'] - $raw_amount ) < 2 ) {
					$amount_matches[] = $index;
				}
			}
			if ( 1 === count( $amount_matches ) ) {
				$matched_index  = $amount_matches[0];
				$matched_amount = $pending_refunds[ $matched_index ]['amount'] ?? 0;
			}
		}

		$refund_deleted = false;

		if ( $matched_index >= 0 ) {
			array_splice( $pending_refunds, $matched_index, 1 );

			if ( empty( $pending_refunds ) ) {
				$order->delete_meta_data( '_straumur_pending_refunds' );
			} else {
				$order->update_meta_data( '_straumur_pending_refunds', $pending_refunds );
			}

			// Delete the WooCommerce refund record that was created optimistically.
			// Prefer deleting the most recent refund matching the amount to avoid deleting older refunds.
			$refund_amount_float = $matched_amount / 100;
			$refunds             = $order->get_refunds();
			usort(
				$refunds,
				static function ( $a, $b ) {
					return $b->get_id() <=> $a->get_id();
				}
			);

			foreach ( $refunds as $refund ) {
				if ( abs( (float) $refund->get_amount() - $refund_amount_float ) < 0.01 ) {
					$refund->delete( true );
					$refund_deleted = true;
					self::log_message(
						sprintf(
							'Deleted WC refund #%d for failed Straumur refund on order %d',
							$refund->get_id(),
							$order->get_id()
						)
					);
					break;
				}
			}
		}

		$note = $refund_deleted
			? sprintf(
				/* translators: 1: failure reason, 2: payfac reference */
				esc_html__( 'Straumur refund failed: %1$s. Reference: %2$s. The refund record has been removed. You may retry the refund.', 'straumur-payments-for-woocommerce' ),
				esc_html( $reason ),
				esc_html( $payfac_reference )
			)
			: sprintf(
				/* translators: 1: event type, 2: reason text, 3: payfac reference */
				esc_html__( 'Straumur %1$s failed: %2$s. Reference: %3$s', 'straumur-payments-for-woocommerce' ),
				esc_html( 'Refund' ),
				esc_html( $reason ),
				esc_html( $payfac_reference )
			);

		$order->add_order_note( $note );
		$order->save();

		self::log_message(
			sprintf(
				'Refund failed for order %d: %s (responseIdentifier: %s)',
				$order->get_id(),
				$reason,
				$response_id
			),
			'error'
		);

		return true;
	}

	/**
	 * Handle a confirmed refund event from Straumur.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order            The order object.
	 * @param string    $display_amount   Formatted refunded amount.
	 * @param string    $payfac_reference Payfac reference.
	 * @return true True on success.
	 */
	private static function handle_refund( $order, string $display_amount, string $payfac_reference ): bool {
		$note = sprintf(
			/* translators: 1: refunded amount, 2: payfac reference ID */
			esc_html__( 'A refund amount of %1$s has been processed by Straumur. Reference: %2$s.', 'straumur-payments-for-woocommerce' ),
			esc_html( $display_amount ),
			esc_html( $payfac_reference )
		);

		$order->add_order_note( $note );
		$order->delete_meta_data( '_straumur_refund_requested' );
		$order->save();

		self::log_message(
			sprintf(
				'Refund processed for order %d: %s',
				$order->get_id(),
				$display_amount
			)
		);

		return true;
	}

	/**
	 * Handle a confirmed cancellation event from Straumur.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order            The order object.
	 * @param string    $payfac_reference Payfac reference.
	 * @return true True on success.
	 */
	private static function handle_cancellation( $order, string $payfac_reference ): bool {
		$note = sprintf(
			/* translators: %s: payfac reference */
			esc_html__( 'Cancellation confirmed by Straumur. Reference: %s.', 'straumur-payments-for-woocommerce' ),
			esc_html( $payfac_reference )
		);

		$order->add_order_note( $note );
		$order->delete_meta_data( '_straumur_cancel_requested' );
		$order->save();

		self::log_message(
			sprintf(
				'Cancellation processed for order %d',
				$order->get_id()
			)
		);

		return true;
	}

	/**
	 * Handle a capture event from Straumur (e.g., after manual capture).
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order           The order object.
	 * @param string    $display_amount  Formatted capture amount.
	 * @param string    $payfac_reference Payfac reference.
	 * @return true True on success.
	 */
	private static function handle_capture_event( $order, string $display_amount, string $payfac_reference ): bool {
		$note = sprintf(
			/* translators: 1: captured amount, 2: payfac reference ID */
			esc_html__( 'Manual capture completed for %1$s via Straumur (reference: %2$s).', 'straumur-payments-for-woocommerce' ),
			esc_html( $display_amount ),
			esc_html( $payfac_reference )
		);

		self::maybe_mark_order_paid( $order, $note );

		self::log_message(
			sprintf(
				'Capture processed for order %d: %s',
				$order->get_id(),
				$display_amount
			)
		);

		return true;
	}

	/**
	 * Handle a tokenization event from Straumur.
	 *
	 * @since 1.0.0
	 * @since 2.3.0 Takes $card_held_back.
	 *
	 * @param \WC_Order $order          The order object.
	 * @param array     $data           Webhook data.
	 * @param bool      $card_held_back Optional. Whether the card was left unsaved because the
	 *                                  customer has saved a card from a later session. Default false.
	 * @return true True on success.
	 */
	private static function handle_tokenization_event( $order, array $data, bool $card_held_back = false ): bool {
		$additional_data = isset( $data['additionalData'] ) && is_array( $data['additionalData'] )
			? $data['additionalData'] : array();

		$card_summary = isset( $additional_data['cardSummary'] )
			? sanitize_text_field( $additional_data['cardSummary'] ) : '';

		if ( $card_held_back ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: last four digits of the card paid with, 2: last four digits of the card in use */
					esc_html__( 'Card ending in %1$s was not saved for automatic subscription payments: the customer has saved another card since starting this payment. The card ending in %2$s is the one in use.', 'straumur-payments-for-woocommerce' ),
					esc_html( $card_summary ),
					esc_html( self::card_in_use_summary( (int) $order->get_user_id() ) )
				)
			);
			$order->save();

			return true;
		}

		$auth_code = isset( $additional_data['authCode'] )
			? sanitize_text_field( $additional_data['authCode'] ) : '';

		$three_d_auth = isset( $additional_data['threeDAuthenticated'] )
			? sanitize_text_field( $additional_data['threeDAuthenticated'] ) : 'false';

		$three_d_text = ( 'true' === $three_d_auth )
			? esc_html__( 'verified by 3D Secure', 'straumur-payments-for-woocommerce' )
			: esc_html__( 'not verified by 3D Secure', 'straumur-payments-for-woocommerce' );

		$note = sprintf(
			/* translators: 1: last four digits of the card, 2: 3D Secure status text, 3: authorization code */
			esc_html__( 'Card ending in %1$s has been saved for automatic subscription payments, %2$s (Auth code: %3$s).', 'straumur-payments-for-woocommerce' ),
			esc_html( $card_summary ),
			esc_html( $three_d_text ),
			esc_html( $auth_code )
		);

		$order->add_order_note( $note );
		$order->save();

		return true;
	}

	/**
	 * Set card type, last four digits and expiry on a saved card from a tokenization event.
	 *
	 * @since 2.3.0
	 *
	 * @param \WC_Payment_Token_CC $token      The card to update. The caller saves.
	 * @param array                $data       Decoded JSON payload.
	 * @param bool                 $keep_known Only replace the details the event carries.
	 * @return void
	 */
	private static function set_card_details( $token, array $data, bool $keep_known = false ): void {
		$additional_data = isset( $data['additionalData'] ) && is_array( $data['additionalData'] )
			? $data['additionalData'] : array();

		$card_type = isset( $additional_data['paymentMethod'] )
			? sanitize_text_field( $additional_data['paymentMethod'] ) : '';
		$last4     = isset( $additional_data['cardSummary'] )
			? sanitize_text_field( $additional_data['cardSummary'] ) : '';

		// The card's own expiry is "cardExpiryDate" (MM/YYYY). The "reason" field also ends in an
		// expiry ("x:y:MM/YYYY"), but for a card with a network token that is the token's expiry,
		// not the one printed on the card, so it is only used when the event has nothing better.
		$expiry_month = '';
		$expiry_year  = '';
		$expiry       = '';

		if ( ! empty( $additional_data['cardExpiryDate'] ) && is_string( $additional_data['cardExpiryDate'] ) ) {
			$expiry = $additional_data['cardExpiryDate'];
		} elseif ( ! empty( $data['reason'] ) && is_string( $data['reason'] ) ) {
			$parts = explode( ':', $data['reason'] );
			if ( count( $parts ) >= 3 ) {
				$expiry = $parts[2];
			}
		}

		$expiry_parts = explode( '/', $expiry );
		if ( 2 === count( $expiry_parts ) && ctype_digit( trim( $expiry_parts[0] ) ) && ctype_digit( trim( $expiry_parts[1] ) ) ) {
			$expiry_month = trim( $expiry_parts[0] );
			$expiry_year  = trim( $expiry_parts[1] );
		}

		if ( $keep_known ) {
			// A card that is already saved keeps what the event does not carry.
			if ( '' !== $card_type ) {
				$token->set_card_type( $card_type );
			}
			if ( '' !== $last4 ) {
				$token->set_last4( $last4 );
			}
			if ( '' !== $expiry_month && '' !== $expiry_year ) {
				$token->set_expiry_month( $expiry_month );
				$token->set_expiry_year( $expiry_year );
			}

			return;
		}

		$token->set_card_type( $card_type );
		$token->set_last4( $last4 );
		$token->set_expiry_month( '' !== $expiry_month ? $expiry_month : '00' );
		$token->set_expiry_year( '' !== $expiry_year ? $expiry_year : '00' );
	}

	/**
	 * Save the token data from a tokenization event.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order The order or subscription the card was saved with.
	 * @param array     $data  Decoded JSON payload.
	 * @return true|WP_Error True on success, WP_Error on failure.
	 */
	private static function save_token_data( $order, array $data ) {
		$additional_data = isset( $data['additionalData'] ) && is_array( $data['additionalData'] )
			? $data['additionalData'] : array();

		if ( empty( $additional_data['token'] ) ) {
			return new WP_Error(
				'straumur_missing_token',
				esc_html__( 'Token value is missing in tokenization event.', 'straumur-payments-for-woocommerce' ),
				array( 'status' => 400 )
			);
		}

		$token_value = sanitize_text_field( $additional_data['token'] );
		$user_id     = $order->get_user_id();

		if ( ! $user_id ) {
			self::log_message(
				sprintf(
					'Cannot save token for order %d: No user associated with order',
					$order->get_id()
				)
			);
			return true; // Not an error, just skip token saving
		}

		try {
			// Straumur returns the same token when a card it already knows is saved again (a
			// customer who re-enters the same card). Use the saved card instead of adding a copy.
			foreach ( \WC_Payment_Tokens::get_customer_tokens( $user_id, 'straumur' ) as $saved_token ) {
				if ( hash_equals( (string) $saved_token->get_token(), $token_value ) ) {
					// A reissued card keeps its token but gets a new expiry date.
					if ( $saved_token instanceof \WC_Payment_Token_CC ) {
						self::set_card_details( $saved_token, $data, true );
						$saved_token->save();
					}

					\WC_Payment_Tokens::set_users_default( $user_id, $saved_token->get_id() );
					update_user_meta( $user_id, '_straumur_payment_token', $saved_token->get_id() );

					self::log_message( sprintf( 'Card already saved for user %d: made it the default', $user_id ) );

					return true;
				}
			}

			if ( class_exists( '\WC_Payment_Token_CC' ) ) {
				$token = new \WC_Payment_Token_CC();
				self::set_card_details( $token, $data );
			} else {
				// Fallback if \WC_Payment_Token_CC is not available
				$token = new \WC_Payment_Token();
			}

			$token->set_gateway_id( 'straumur' );
			$token->set_token( $token_value );
			$token->set_user_id( $user_id );
			$token->set_default( true );
			$token->update_meta_data( 'subscription_only', 'yes' );
			$token->save();

			update_user_meta( $user_id, '_straumur_payment_token', $token->get_id() );

			// No part of the token or the card goes to the log: IDs only.
			self::log_message(
				sprintf( 'Saved card %d for user %d', $token->get_id(), $user_id )
			);

			return true;
		} catch ( \Exception $e ) {
			self::log_message(
				sprintf(
					'Error saving token for order %d: %s',
					$order->get_id(),
					$e->getMessage()
				)
			);

			return new WP_Error(
				'straumur_token_save_error',
				esc_html__( 'Error saving payment token.', 'straumur-payments-for-woocommerce' ),
				array( 'status' => 500 )
			);
		}
	}

	/**
	 * When the session whose card the customer uses now was started.
	 *
	 * @since 2.3.0
	 *
	 * @param int $customer_id The customer.
	 * @return int Unix time, or 0 when it is not known.
	 */
	private static function customer_card_started( int $customer_id ): int {
		if ( $customer_id <= 0 ) {
			return 0;
		}

		$started = get_user_meta( $customer_id, WC_Straumur_Return_Guard::CUSTOMER_CARD_CHANGE_META, true );

		return is_numeric( $started ) ? max( 0, (int) $started ) : 0;
	}

	/**
	 * Whether the customer already uses a card from a session started after this one.
	 *
	 * The saved card belongs to the customer, so every session that saves a card is put in
	 * the order the customer started them: card changes on any subscription, and orders whose
	 * payment page saves the card. Webhooks can arrive late or be retried, and the card of an
	 * earlier session must not replace the card of a later one. A session without a known
	 * start time (created by an earlier version) is never held back.
	 *
	 * @since 2.3.0
	 *
	 * @param int $customer_id The customer.
	 * @param int $started     When the session of the event was started (Unix time), 0 when not known.
	 * @return bool
	 */
	private static function customer_has_later_card( int $customer_id, int $started ): bool {
		return $started > 0 && self::customer_card_started( $customer_id ) > $started;
	}

	/**
	 * Record that the customer now uses the card of a session started at the given time.
	 *
	 * @since 2.3.0
	 *
	 * @param int $customer_id The customer.
	 * @param int $started     When the session was started (Unix time), 0 when not known.
	 * @return void
	 */
	private static function remember_customer_card( int $customer_id, int $started ): void {
		if ( $customer_id > 0 && $started > self::customer_card_started( $customer_id ) ) {
			update_user_meta( $customer_id, WC_Straumur_Return_Guard::CUSTOMER_CARD_CHANGE_META, $started );
		}
	}

	/**
	 * The last four digits of the card the customer uses for automatic payments.
	 *
	 * @since 2.3.0
	 *
	 * @param int $customer_id The customer.
	 * @return string The digits, or an empty string when they are not known.
	 */
	private static function card_in_use_summary( int $customer_id ): string {
		if ( $customer_id <= 0 ) {
			return '';
		}

		foreach ( \WC_Payment_Tokens::get_customer_tokens( $customer_id, 'straumur' ) as $saved_token ) {
			if ( $saved_token instanceof \WC_Payment_Token_CC && $saved_token->is_default() ) {
				return (string) $saved_token->get_last4();
			}
		}

		return '';
	}

	/**
	 * Check if an event key has already been processed for this order.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order     The order object.
	 * @param string    $event_key A unique string for this event.
	 * @return bool True if it was already processed, false otherwise.
	 */
	private static function is_already_processed( $order, string $event_key ): bool {
		$processed = $order->get_meta( '_straumur_processed_webhooks', true );
		if ( ! is_array( $processed ) ) {
			$processed = array();
		}

		return in_array( $event_key, $processed, true );
	}

	/**
	 * Mark this webhook event as processed to avoid duplicates.
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order     The order object.
	 * @param string    $event_key A unique string for this event.
	 * @return void
	 */
	private static function mark_as_processed( $order, string $event_key ): void {
		$processed = $order->get_meta( '_straumur_processed_webhooks', true );
		if ( ! is_array( $processed ) ) {
			$processed = array();
		}

		// Add the event key to the processed list
		$processed[] = $event_key;

		// Keep only the last 20 events to prevent meta data from growing too large
		if ( count( $processed ) > 20 ) {
			$processed = array_slice( $processed, -20 );
		}

		$order->update_meta_data( '_straumur_processed_webhooks', $processed );
	}

	/**
	 * Sanitize webhook data for storage, removing sensitive information.
	 *
	 * @since 1.0.0
	 *
	 * @param array $data The raw webhook data.
	 * @return array Sanitized data.
	 */
	private static function sanitize_webhook_data( array $data ): array {
		$sanitized = array();

		// Safe fields to copy directly
		$safe_fields = array(
			'merchantReference',
			'payfacReference',
			'checkoutReference',
			'amount',
			'currency',
			'reason',
			'success',
			'timestamp',
		);

		foreach ( $safe_fields as $field ) {
			if ( isset( $data[ $field ] ) ) {
				$sanitized[ $field ] = sanitize_text_field( $data[ $field ] );
			}
		}

		// Handle additional data separately to redact sensitive info
		if ( isset( $data['additionalData'] ) && is_array( $data['additionalData'] ) ) {
			$sanitized['additionalData'] = array();

			// Copy most fields
			foreach ( $data['additionalData'] as $key => $value ) {
				// Skip or redact sensitive fields
				if ( in_array( $key, array( 'token', 'cardNumber' ), true ) ) {
					continue; // Skip completely
				}

				$sanitized['additionalData'][ $key ] = sanitize_text_field( $value );
			}

			// Add redacted versions of sensitive fields
			if ( isset( $data['additionalData']['cardNumber'] ) ) {
				$card                                      = sanitize_text_field( $data['additionalData']['cardNumber'] );
				$sanitized['additionalData']['cardNumber'] = preg_replace( '/\d(?=\d{4})/', '*', $card );
			}
		}

		return $sanitized;
	}



	/**
	 * Conditionally mark an order as paid (processing or completed).
	 *
	 * @since 1.0.0
	 *
	 * @param \WC_Order $order The order object.
	 * @param string    $note  Reason note to add to the order status update.
	 * @return void
	 */
	private static function maybe_mark_order_paid( $order, string $note ): void {
		$order->payment_complete();

		// Add the custom note
		$order->add_order_note( $note );

		// If configured to complete orders on payment or if the order doesn't need processing
		$mark_as_complete = WC_Straumur_Settings::is_complete_order_on_payment();

		if ( $mark_as_complete || ! $order->needs_processing() ) {
			$order->update_status( 'completed' );
		}
	}

	/**
	 * Format a numeric amount (in minor units) with currency.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $raw_amount Minor units.
	 * @param string $currency   Currency code (e.g., "ISK", "USD").
	 * @return string Readable amount with currency code, or "N/A" if invalid.
	 */
	private static function format_amount( int $raw_amount, string $currency ): string {
		if ( $raw_amount <= 0 ) {
			return esc_html__( 'N/A', 'straumur-payments-for-woocommerce' );
		}

		if ( 'ISK' === $currency ) {
			// ISK typically has zero decimal places
			return number_format( $raw_amount / 100, 0, ',', '.' ) . ' ISK';
		}

		// Default to two decimal places for other currencies
		return number_format( $raw_amount / 100, 2, '.', '' ) . ' ' . $currency;
	}

	/**
	 * Validate the HMAC signature in the webhook payload.
	 *
	 * @since 1.0.0
	 *
	 * @param array  $data      The decoded JSON payload.
	 * @param string $signature The base64-encoded signature.
	 * @return bool True if valid, false otherwise.
	 */
	private static function validate_hmac_signature( array $data, string $signature ): bool {
		$hmac_key = WC_Straumur_Settings::get_hmac_key();

		if ( empty( $hmac_key ) ) {
			self::log_message( esc_html__( 'No HMAC secret configured in settings.', 'straumur-payments-for-woocommerce' ) );
			return false;
		}

		// Validate the HMAC key is a valid hex string
		if ( ! ctype_xdigit( $hmac_key ) ) {
			self::log_message( esc_html__( 'Invalid HMAC key format. Must be a hexadecimal string.', 'straumur-payments-for-woocommerce' ) );
			return false;
		}

		// Prepare values for HMAC calculation
		$values = array(
			$data['checkoutReference'] ?? '',
			$data['payfacReference'] ?? '',
			$data['merchantReference'] ?? '',
			$data['amount'] ?? '',
			$data['currency'] ?? '',
			$data['reason'] ?? '',
			$data['success'] ?? '',
		);

		$payload = implode( ':', $values );

		// Convert hex key to binary safely
		try {
			$binary_key = hex2bin( $hmac_key );
			if ( false === $binary_key ) {
				throw new \Exception( 'Invalid hex value' );
			}
		} catch ( \Exception $e ) {
			self::log_message( esc_html__( 'Invalid HMAC key configured in settings.', 'straumur-payments-for-woocommerce' ) );
			return false;
		}

		// Calculate HMAC
		$computed_hash = hash_hmac( 'sha256', $payload, $binary_key, true );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Needed for API data encoding, not for obfuscation
		$computed_signature = base64_encode( $computed_hash );

		// Compare signatures
		$result = hash_equals( $computed_signature, $signature );

		if ( ! $result ) {
			self::log_message( esc_html__( 'HMAC signature validation failed.', 'straumur-payments-for-woocommerce' ) );
		}

		return $result;
	}

	/**
	 * Log a message if conditions are met, using WooCommerce's logger.
	 *
	 * - Errors are always logged.
	 * - Warnings (and below) are only logged if WP_DEBUG is true.
	 *
	 * @since 1.0.0
	 *
	 * @param string $message Debug or error message to log.
	 * @param string $level   Log level (info, warning, error).
	 * @return void
	 */
	private static function log_message( string $message, string $level = 'info' ): void {
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}

		$logger = wc_get_logger();

		// Always log errors. Warnings/info are only logged if WP_DEBUG is on.
		if (
			'error' === $level
			|| ( defined( 'WP_DEBUG' ) && WP_DEBUG && in_array( $level, array( 'warning', 'info' ), true ) )
		) {
			if ( ! method_exists( $logger, $level ) ) {
				$level = 'info';
			}
			$logger->{$level}( $message, array( 'source' => 'straumur_webhook' ) );
		}
	}
}
