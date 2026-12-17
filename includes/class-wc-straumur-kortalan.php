<?php
/**
 * Straumur Kortalán helper.
 *
 * What the Straumur Kortalán gateway knows about a payment outside the checkout request itself:
 * whether Kortalán can be offered for an amount, what a status answer means for an order, and
 * the follow-up check on an order whose shopper never came back.
 *
 * @package Straumur\Payments
 * @since   2.3.0
 */

declare(strict_types=1);

namespace Straumur\Payments;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class WC_Straumur_Kortalan
 *
 * @since 2.3.0
 */
final class WC_Straumur_Kortalan {

	/**
	 * Action Scheduler hook of the follow-up check on a pending order.
	 */
	const CHECK_ACTION = 'straumur_kortalan_check_order';

	/**
	 * Action Scheduler group of the follow-up checks.
	 */
	const CHECK_GROUP = 'straumur-payments';

	/**
	 * Kortalán confirmed the loan.
	 */
	const OUTCOME_PAID = 'paid';

	/**
	 * The payment can no longer be completed: the session expired without a confirmed loan.
	 */
	const OUTCOME_FAILED = 'failed';

	/**
	 * The session is still open: the shopper may be in the Kortalán application, or on the
	 * Straumur page after a refusal, where they can apply again.
	 */
	const OUTCOME_WAITING = 'waiting';

	/**
	 * Straumur did not answer, or answered with a status this version does not know.
	 */
	const OUTCOME_UNKNOWN = 'unknown';

	/**
	 * Straumur error codes a refused request can carry (Checkout API validation errors).
	 */
	const ERROR_NO_CURRENCY_CONTRACT = '2011'; // The merchant has no contract in the order's currency.
	const ERROR_NOT_CONFIGURED       = '2040'; // The terminal's store does not have Kortalán.
	const ERROR_NOT_AVAILABLE        = '2042'; // Kortalán will not finance the amount.
	const ERROR_REJECTED             = '2043'; // Kortalán rejected the payment when it was started.

	/**
	 * Straumur error codes a refused refund request can carry.
	 *
	 * @since 2.3.0
	 */
	const ERROR_ALREADY_REFUNDED = '2018'; // The payment is refunded, or its refund is waiting for Kortalán.
	const ERROR_NOT_REFUNDABLE   = '2020'; // Kortalán has not yet posted the payment's transaction.
	const ERROR_FULL_REFUND_ONLY = '2049'; // The amount is not the whole payment.

	/**
	 * Order meta listing the refund requests Straumur accepted and has not yet confirmed.
	 * The webhook handler reads the same meta for both gateways.
	 */
	const PENDING_REFUNDS_META = '_straumur_pending_refunds';

	/**
	 * Order meta set once a refund request was accepted by Straumur.
	 */
	const REFUND_REQUESTED_META = '_straumur_refund_requested';

	/**
	 * Hours after which an unconfirmed refund request no longer blocks a new one.
	 */
	const PENDING_REFUND_HOURS = 24;

	/**
	 * Field of the hosted checkout request that sends the shopper straight to one payment method
	 * (SD-4075). Its value for Kortalán is WC_Straumur_Webhook_Handler::PAYMENT_METHOD_KORTALAN,
	 * the code the webhook carries.
	 */
	const DIRECT_PAYMENT_FIELD = 'directPaymentMethod';

	/**
	 * How many times a pending order is checked before the merchant is asked to look at it.
	 */
	const MAX_CHECKS = 5;

	/**
	 * Transient that marks an order whose Kortalán payment is being finished, followed by the order ID.
	 */
	const FINALIZE_LOCK_PREFIX = '_straumur_kortalan_lock_';

	/**
	 * Seconds after which a lock left behind by a request that died is ignored.
	 */
	const FINALIZE_LOCK_SECONDS = 30;

	/**
	 * Seconds a refund lock lasts when the request that took it dies. Longer than the wait for Straumur's answer.
	 */
	const REFUND_LOCK_SECONDS = 90;

	/**
	 * Order statuses in which an order can still be marked paid.
	 */
	const PAYABLE_STATUSES = array( 'pending', 'failed', 'cancelled', 'on-hold' );

	/**
	 * Seconds between two checks of the same order.
	 */
	const RECHECK_DELAY = 900;

	/**
	 * Seconds after the payment was started at which an order is first looked at. This check
	 * only ever marks an order paid: it exists for the loan that was approved while the webhook
	 * was lost and the shopper never came back, so the order is not left unpaid until the
	 * payment session expires.
	 */
	const EARLY_CHECK_DELAY = 900;

	/**
	 * Attempt number of the early check. It is not part of the chain of checks after expiry.
	 */
	const EARLY_CHECK = 0;

	/**
	 * `type` of Kortalán in the payment methods Straumur lists for a store (SD-4133).
	 */
	const PAYMENT_METHOD_TYPE = 'kortalan';

	/**
	 * Option holding a counter that is part of every availability cache key. Raising it makes
	 * all cached answers unreachable at once; there is one per amount, so they cannot be
	 * deleted by name.
	 */
	const AVAILABILITY_GENERATION_OPTION = 'straumur_kortalan_availability_generation';

	/**
	 * Seconds to wait for an availability answer. The question can be asked while the checkout
	 * page is built, so a slow answer is treated as no answer.
	 */
	const AVAILABILITY_TIMEOUT = 3;

	/**
	 * Seconds a yes about availability is reused. Whether a store has Kortalán, and which
	 * amounts Kortalán finances, changes rarely, and saving the settings of either Straumur
	 * option asks again.
	 */
	const AVAILABILITY_TTL = 3600;

	/**
	 * Seconds a no is reused: shorter, so a shop that just had Kortalán enabled is not kept waiting.
	 */
	const UNAVAILABLE_TTL = 600;

	/**
	 * Seconds an unanswered availability question is treated as a no before it is asked again.
	 */
	const AVAILABILITY_ERROR_TTL = 120;

	/**
	 * Whether Kortalán can be offered for an amount on the Kortalán terminal.
	 *
	 * Straumur lists Kortalán for a terminal only when its store has Kortalán enabled and
	 * Kortalán will finance the amount, so the answer belongs to the amount and is cached per
	 * amount and currency.
	 *
	 * Only an explicit yes offers the option: an option that then fails is worse for the shopper
	 * than one fewer option. That includes Straumur not answering.
	 *
	 * @since 2.3.0
	 *
	 * @param int    $amount   Amount to pay, in minor units.
	 * @param string $currency ISO currency code.
	 * @return bool
	 */
	public static function is_available( int $amount, string $currency ): bool {
		$terminal = WC_Straumur_Settings::get_kortalan_terminal_identifier();
		if ( '' === $terminal || $amount <= 0 || '' === $currency ) {
			return false;
		}

		$cache_key = self::availability_cache_key( $amount, $currency );
		$cached    = get_transient( $cache_key );

		if ( 'yes' === $cached || 'no' === $cached ) {
			return 'yes' === $cached;
		}

		$api      = new WC_Straumur_API();
		$response = $api->get_payment_methods( $terminal, $amount, $currency );

		if ( ! is_array( $response ) ) {
			// A refusal with an error code is an answer (the amount is below the minimum, say).
			// Without one Straumur did not answer, and is asked again sooner.
			$refused = '' !== $api->get_last_error_code();
			set_transient( $cache_key, 'no', $refused ? self::UNAVAILABLE_TTL : self::AVAILABILITY_ERROR_TTL );
			return false;
		}

		$available = self::is_available_answer( $response );
		set_transient( $cache_key, $available ? 'yes' : 'no', $available ? self::AVAILABILITY_TTL : self::UNAVAILABLE_TTL );

		return $available;
	}

	/**
	 * Whether a payment methods response lists Kortalán.
	 *
	 * Each entry is an object shaped after Adyen's /paymentMethods: { type, name, brands? }.
	 *
	 * @since 2.3.0
	 *
	 * @param mixed $response Decoded response, or false.
	 * @return bool
	 */
	public static function is_available_answer( $response ): bool {
		if ( ! is_array( $response ) || ! isset( $response['paymentMethods'] ) || ! is_array( $response['paymentMethods'] ) ) {
			return false;
		}

		foreach ( $response['paymentMethods'] as $method ) {
			if ( is_array( $method ) && isset( $method['type'] ) && is_string( $method['type'] ) && 0 === strcasecmp( $method['type'], self::PAYMENT_METHOD_TYPE ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Transient name of the availability answer for an amount on the Kortalán terminal.
	 *
	 * @since 2.3.0
	 *
	 * @param int    $amount   Amount to pay, in minor units.
	 * @param string $currency ISO currency code.
	 * @return string
	 */
	public static function availability_cache_key( int $amount, string $currency ): string {
		$generation = get_option( self::AVAILABILITY_GENERATION_OPTION, 0 );

		$scope = implode(
			'|',
			array(
				WC_Straumur_Settings::get_kortalan_terminal_identifier(),
				WC_Straumur_Settings::is_test_mode() ? 'test' : 'live',
				strtoupper( $currency ),
				(string) $amount,
				is_scalar( $generation ) ? (string) $generation : '0',
			)
		);

		return 'straumur_kor_avail_' . md5( $scope );
	}

	/**
	 * Forget every availability answer, so Straumur is asked again the next time it matters.
	 *
	 * The cached answers are left to expire: they can no longer be reached.
	 *
	 * @since 2.3.0
	 * @return void
	 */
	public static function forget_availability(): void {
		$generation = get_option( self::AVAILABILITY_GENERATION_OPTION, 0 );

		update_option( self::AVAILABILITY_GENERATION_OPTION, ( is_numeric( $generation ) ? (int) $generation : 0 ) + 1 );
	}

	/**
	 * What a status answer means for the order.
	 *
	 * Straumur answers Completed, New or Expired. New is every session that is neither paid nor
	 * expired: the shopper may still be applying, or Kortalán refused and the shopper is on the
	 * Straumur page that offers Kortalán again. A refusal is therefore never final before the
	 * session expires.
	 *
	 * @since 2.3.0
	 *
	 * @param mixed $status_response Decoded status response, or false.
	 * @return string One of the OUTCOME_ constants.
	 */
	public static function outcome( $status_response ): string {
		if ( ! is_array( $status_response ) || ! isset( $status_response['status'] ) || ! is_string( $status_response['status'] ) ) {
			return self::OUTCOME_UNKNOWN;
		}

		switch ( strtolower( $status_response['status'] ) ) {
			case 'completed':
				return self::OUTCOME_PAID;

			case 'expired':
				return self::OUTCOME_FAILED;

			case 'new':
				return self::OUTCOME_WAITING;

			default:
				return self::OUTCOME_UNKNOWN;
		}
	}

	/**
	 * What to tell the shopper when Straumur refuses to start a Kortalán payment.
	 *
	 * @since 2.3.0
	 *
	 * @param string $error_code Straumur error code, '' when Straumur did not answer.
	 * @return string
	 */
	public static function start_error_message( string $error_code ): string {
		if ( self::ERROR_NOT_AVAILABLE === $error_code || self::ERROR_NO_CURRENCY_CONTRACT === $error_code ) {
			return esc_html__( 'Straumur Kortalán is not available for this order amount. Please choose another payment method.', 'straumur-payments-for-woocommerce' );
		}

		if ( self::ERROR_NOT_CONFIGURED === $error_code ) {
			return esc_html__( 'Straumur Kortalán is not available in this shop at the moment. Please choose another payment method.', 'straumur-payments-for-woocommerce' );
		}

		return esc_html__( 'Unable to start the Straumur Kortalán payment. Please try again or choose another payment method.', 'straumur-payments-for-woocommerce' );
	}

	/**
	 * What to tell the merchant when a Kortalán refund cannot be made.
	 *
	 * @since 2.3.0
	 *
	 * @param string $error_code Straumur error code, '' when Straumur did not answer.
	 * @return string
	 */
	public static function refund_error_message( string $error_code ): string {
		if ( self::ERROR_FULL_REFUND_ONLY === $error_code ) {
			return __( 'A Straumur Kortalán payment can only be refunded in full. Refund the whole order amount.', 'straumur-payments-for-woocommerce' );
		}

		if ( self::ERROR_ALREADY_REFUNDED === $error_code ) {
			return __( 'This Straumur Kortalán payment has already been refunded, or its refund is awaiting confirmation.', 'straumur-payments-for-woocommerce' );
		}

		if ( self::ERROR_NOT_REFUNDABLE === $error_code ) {
			return __( 'This Straumur Kortalán payment cannot be refunded yet. Please try again later, or contact Straumur if this continues.', 'straumur-payments-for-woocommerce' );
		}

		return __( 'Failed to send refund request to Straumur. Please try again.', 'straumur-payments-for-woocommerce' );
	}

	/**
	 * Ask Straumur to refund a Straumur Kortalán payment.
	 *
	 * Kortalán refunds a payment once and in full. Straumur answers at once whether the request
	 * was accepted, and confirms the refund later with a Refund webhook, which the webhook
	 * handler matches to the request recorded here.
	 *
	 * @since 2.3.0
	 *
	 * @param \WC_Order            $order  The order.
	 * @param float|null           $amount Amount to refund in the order's currency, null for the whole order.
	 * @param string               $reason The merchant's reason, for the order note.
	 * @param WC_Straumur_API|null $api    API client, created when not given.
	 * @return true|\WP_Error True when Straumur accepted the request.
	 */
	public static function refund( $order, $amount = null, string $reason = '', $api = null ) {
		$order_id = (int) $order->get_id();

		if ( WC_Straumur_Settings::KORTALAN_GATEWAY_ID !== $order->get_payment_method() ) {
			return new \WP_Error( 'invalid_payment_method', __( 'This order was not paid with Straumur Kortalán.', 'straumur-payments-for-woocommerce' ) );
		}

		$payfac_reference = (string) $order->get_meta( '_straumur_payfac_reference' );
		if ( '' === $payfac_reference ) {
			return new \WP_Error( 'missing_reference', __( 'Cannot refund: the Straumur reference of this Straumur Kortalán payment is missing.', 'straumur-payments-for-woocommerce' ) );
		}

		$total         = (float) $order->get_total();
		$refund_amount = null === $amount ? $total : (float) $amount;

		// Refused here, so nothing is sent for an amount Straumur would refuse anyway.
		if ( $total <= 0 || abs( $refund_amount - $total ) >= 0.005 ) {
			return new \WP_Error( 'full_refund_only', self::refund_error_message( self::ERROR_FULL_REFUND_ONLY ) );
		}

		// One request at a time, from the refund button or from the order being set to Refunded.
		// The lock is a transient, so two requests in the same instant can both get it; Straumur
		// refunds a Kortalán payment only once and refuses the second request (2018).
		$lock_key = '_straumur_refund_lock_' . $order_id;
		if ( get_transient( $lock_key ) ) {
			return new \WP_Error( 'refund_in_progress', __( 'A refund request is already being processed for this order. Please wait a moment and try again.', 'straumur-payments-for-woocommerce' ) );
		}
		set_transient( $lock_key, true, self::REFUND_LOCK_SECONDS );

		try {
			return self::send_refund( $order, $payfac_reference, $refund_amount, $reason, $api );
		} finally {
			delete_transient( $lock_key );
		}
	}

	/**
	 * Send a refund request and record the answer. The caller holds the order's refund lock.
	 *
	 * @since 2.3.0
	 *
	 * @param \WC_Order            $order            The order.
	 * @param string               $payfac_reference Straumur reference of the payment.
	 * @param float                $refund_amount    The whole order amount.
	 * @param string               $reason           The merchant's reason, for the order note.
	 * @param WC_Straumur_API|null $api              API client, created when not given.
	 * @return true|\WP_Error True when Straumur accepted the request.
	 */
	private static function send_refund( $order, string $payfac_reference, float $refund_amount, string $reason, $api ) {
		$order_id = (int) $order->get_id();

		// Read as stored now: another request may have recorded a refund since this one loaded the order.
		$stored = self::fresh_order( $order_id );
		if ( array() !== self::pending_refunds( $stored ? $stored : $order ) ) {
			return new \WP_Error( 'duplicate_refund', __( 'A refund of this order is already awaiting confirmation from Straumur. Please wait for it to be processed.', 'straumur-payments-for-woocommerce' ) );
		}

		// Straumur takes every currency with two decimals.
		$amount_minor = (int) round( $refund_amount * 100 );
		$api          = null === $api ? new WC_Straumur_API() : $api;
		$response     = $api->refund( (string) $order_id, $payfac_reference, $amount_minor, (string) $order->get_currency() );

		if ( ! is_array( $response ) || ! isset( $response['responseIdentifier'] ) || ! is_scalar( $response['responseIdentifier'] ) ) {
			$error_code = (string) $api->get_last_error_code();
			wc_get_logger()->error(
				sprintf( 'Straumur Kortalán refund request refused for order %d. Error code: %s', $order_id, '' === $error_code ? 'none' : $error_code ),
				array( 'source' => 'straumur' )
			);

			return new \WP_Error( 'api_error', self::refund_error_message( $error_code ) );
		}

		$response_identifier = sanitize_text_field( (string) $response['responseIdentifier'] );

		$order->update_meta_data(
			self::PENDING_REFUNDS_META,
			array(
				array(
					'response_identifier' => $response_identifier,
					'amount'              => $amount_minor,
					'requested_at'        => current_time( 'mysql' ),
				),
			)
		);
		$order->update_meta_data( self::REFUND_REQUESTED_META, 'yes' );

		$note = sprintf(
			/* translators: 1: refund amount, 2: response identifier */
			__( 'Refund request of %1$s sent to Straumur. Reference: %2$s. Awaiting confirmation.', 'straumur-payments-for-woocommerce' ),
			wc_price( $refund_amount, array( 'currency' => $order->get_currency() ) ),
			esc_html( $response_identifier )
		);
		if ( '' !== $reason ) {
			$note .= ' ' . sprintf(
				/* translators: %s: refund reason */
				__( 'Reason: %s', 'straumur-payments-for-woocommerce' ),
				esc_html( $reason )
			);
		}
		$order->add_order_note( $note );
		$order->save();

		wc_get_logger()->info(
			sprintf( 'Straumur Kortalán refund request sent for order %d: amount=%d, responseIdentifier=%s', $order_id, $amount_minor, $response_identifier ),
			array( 'source' => 'straumur' )
		);

		return true;
	}

	/**
	 * The refund requests of an order that Straumur accepted and has not yet confirmed.
	 *
	 * A request older than a day no longer counts: Straumur is asked again and answers whether
	 * the payment is refunded.
	 *
	 * @since 2.3.0
	 *
	 * @param \WC_Order $order The order.
	 * @return array<int, array<string, mixed>>
	 */
	public static function pending_refunds( $order ): array {
		$pending = $order->get_meta( self::PENDING_REFUNDS_META );

		if ( ! is_array( $pending ) ) {
			return array();
		}

		return array_values(
			array_filter(
				$pending,
				static function ( $request ) {
					if ( ! is_array( $request ) ) {
						return false;
					}
					if ( ! isset( $request['requested_at'] ) || ! is_string( $request['requested_at'] ) ) {
						return true;
					}
					$age = time() - (int) get_gmt_from_date( $request['requested_at'], 'U' );

					return $age < self::PENDING_REFUND_HOURS * HOUR_IN_SECONDS;
				}
			)
		);
	}

	/**
	 * Mark an order paid from a status answer, when the webhook has not already done so.
	 *
	 * The webhook is what normally marks the order paid. This is for a shop whose webhook did
	 * not arrive: the status comes from Straumur over the shop's own authenticated request.
	 *
	 * @since 2.3.0
	 *
	 * @param \WC_Order $order            The order.
	 * @param string    $payfac_reference Straumur reference of the payment, '' when not given.
	 * The caller asked Straumur for the status before calling this, and the webhook may have paid
	 * the order in the meantime. So the order is read again, and only one request at a time gets
	 * to mark it paid: the one that does not get the lock leaves the order to the one that has it.
	 *
	 * @return bool True when this call marked the order paid.
	 */
	public static function record_paid( $order, string $payfac_reference ): bool {
		$order_id = (int) $order->get_id();

		if ( ! self::lock( $order_id ) ) {
			return false;
		}

		try {
			$fresh = self::fresh_order( $order_id );

			// An order that can no longer be read is not written to from the copy read earlier.
			return null !== $fresh && self::mark_paid( $fresh, $payfac_reference );
		} finally {
			self::unlock( $order_id );
		}
	}

	/**
	 * Mark an order paid. The caller holds the order's lock and has read the order afresh.
	 *
	 * Straumur has confirmed the loan, so an unpaid order is marked paid even when the shopper has
	 * started another payment since: leaving it unpaid would invite a second payment.
	 *
	 * @since 2.3.0
	 *
	 * @param \WC_Order $order            The order.
	 * @param string    $payfac_reference Straumur reference of the payment, '' when not given.
	 * @return bool True when this call marked the order paid.
	 */
	private static function mark_paid( $order, string $payfac_reference ): bool {
		// Paid already, or no longer waiting for a payment: a refunded order is not "paid" to
		// WooCommerce, and a shopper who opens the return address again must not complete it.
		if ( $order->is_paid() || ! $order->has_status( self::PAYABLE_STATUSES ) ) {
			// The webhook may have paid it without this reference. A reference already stored is
			// kept: it can belong to a card payment made since, which refunds and captures use.
			if ( '' !== $payfac_reference && '' === (string) $order->get_meta( '_straumur_payfac_reference' ) ) {
				$order->update_meta_data( '_straumur_payfac_reference', $payfac_reference );
				$order->save();
			}

			return false;
		}

		// WooCommerce cancels unpaid orders after its hold-stock time and releases their stock.
		$was_cancelled = $order->has_status( 'cancelled' );

		if ( '' !== $payfac_reference ) {
			$order->update_meta_data( '_straumur_payfac_reference', $payfac_reference );
		}

		self::set_as_payment_method( $order );
		$order->payment_complete( $payfac_reference );
		$order->add_order_note(
			sprintf(
				/* translators: %s: payment reference */
				esc_html__( 'Straumur confirmed the Straumur Kortalán payment. Reference: %s.', 'straumur-payments-for-woocommerce' ),
				esc_html( $payfac_reference )
			)
		);

		if ( $was_cancelled ) {
			$order->add_order_note(
				esc_html__( 'This order had been cancelled as unpaid, but the Straumur Kortalán payment went through, so it was marked paid. Check stock before fulfilling it.', 'straumur-payments-for-woocommerce' )
			);
		}

		if ( WC_Straumur_Settings::is_complete_order_on_payment() || ! $order->needs_processing() ) {
			$order->update_status( 'completed' );
		}

		$order->save();

		return true;
	}

	/**
	 * Take the lock that lets one request at a time finish an order's Kortalán payment.
	 *
	 * A transient is not an atomic lock: two requests that ask within the same instant can both
	 * get it. It closes the window of seconds in which the follow-up check and the shopper's
	 * return each wait for Straumur's answer about the same order.
	 *
	 * @since 2.3.0
	 *
	 * @param int $order_id The order.
	 * @return bool False when another request holds it.
	 */
	private static function lock( int $order_id ): bool {
		$key = self::FINALIZE_LOCK_PREFIX . $order_id;

		if ( get_transient( $key ) ) {
			return false;
		}

		set_transient( $key, 1, self::FINALIZE_LOCK_SECONDS );

		return true;
	}

	/**
	 * Take the lock for the webhook, waiting a moment for a request that holds it.
	 *
	 * The return and the follow-up check hold the lock only while they write to the order. A
	 * webhook cannot leave the order to them the way they leave it to each other: its event
	 * would be lost. So it waits briefly, and goes on without the lock when it does not get it.
	 *
	 * @since 2.3.0
	 *
	 * @param int $order_id The order.
	 * @param int $tries    How many times to ask for the lock.
	 * @param int $pause_ms Milliseconds between two tries.
	 * @return bool True when the lock was taken: the caller releases it with unlock().
	 */
	public static function lock_or_wait( int $order_id, int $tries = 10, int $pause_ms = 200 ): bool {
		for ( $try = 1; $try <= $tries; $try++ ) {
			if ( self::lock( $order_id ) ) {
				return true;
			}

			if ( $try < $tries ) {
				usleep( $pause_ms * 1000 );
			}
		}

		return false;
	}

	/**
	 * Release the lock taken with lock().
	 *
	 * @since 2.3.0
	 *
	 * @param int $order_id The order.
	 * @return void
	 */
	public static function unlock( int $order_id ): void {
		delete_transient( self::FINALIZE_LOCK_PREFIX . $order_id );
	}

	/**
	 * The order as it is stored now, not as this request first read it.
	 *
	 * @since 2.3.0
	 *
	 * @param int $order_id The order.
	 * @return \WC_Order|null
	 */
	public static function fresh_order( int $order_id ) {
		// Orders stored as posts are cached per request.
		if ( function_exists( 'clean_post_cache' ) ) {
			clean_post_cache( $order_id );
		}

		// So are order objects, in shops that use the order tables.
		if ( function_exists( 'wc_get_container' ) && class_exists( '\Automattic\WooCommerce\Caches\OrderCache' ) ) {
			try {
				wc_get_container()->get( '\Automattic\WooCommerce\Caches\OrderCache' )->remove( $order_id );
			} catch ( \Throwable $e ) {
				unset( $e );
			}
		}

		$order = wc_get_order( $order_id );

		return $order instanceof \WC_Order ? $order : null;
	}

	/**
	 * The order a follow-up check may still act on, or null when the order has moved on.
	 *
	 * @since 2.3.0
	 *
	 * @param \WC_Order|null $order              The order.
	 * @param string         $checkout_reference The payment the check was scheduled for.
	 * @return \WC_Order|null
	 */
	private static function open_for_check( $order, string $checkout_reference ) {
		if ( ! $order instanceof \WC_Order ) {
			return null;
		}

		// The session checked is what makes this a Kortalán payment. The order's payment method
		// may no longer say so: WooCommerce changes it when the shopper opens the pay page.
		if ( WC_Straumur_Settings::KORTALAN_GATEWAY_ID !== WC_Straumur_Return_Guard::session_gateway( $order )
			|| ! WC_Straumur_Settings::is_straumur_gateway( (string) $order->get_payment_method() )
		) {
			return null;
		}

		// A new attempt has its own reference and its own checks.
		if ( '' === $checkout_reference || (string) $order->get_meta( WC_Straumur_Return_Guard::CHECKOUT_REFERENCE_META ) !== $checkout_reference ) {
			return null;
		}

		if ( $order->is_paid() || ! $order->has_status( array( 'pending', 'failed', 'cancelled' ) ) ) {
			return null;
		}

		return $order;
	}

	/**
	 * Make Straumur Kortalán the payment method of an order that was paid with it.
	 *
	 * WooCommerce can move an unpaid order to another payment method while the shopper is in the
	 * Kortalán application. A paid order must name the method that paid it: refunds and captures
	 * from the order screen are offered by payment method. The caller saves the order.
	 *
	 * @since 2.3.0
	 *
	 * @param \WC_Order $order The order.
	 * @return void
	 */
	public static function set_as_payment_method( $order ): void {
		if ( WC_Straumur_Settings::KORTALAN_GATEWAY_ID === $order->get_payment_method() ) {
			return;
		}

		$order->set_payment_method( WC_Straumur_Settings::KORTALAN_GATEWAY_ID );
		$order->set_payment_method_title( WC_Straumur_Settings::get_kortalan_title() );
	}

	/**
	 * The Straumur reference of the payment in a status answer, '' when there is none.
	 *
	 * @since 2.3.0
	 *
	 * @param mixed $status_response Decoded status response, or false.
	 * @return string
	 */
	public static function payfac_reference( $status_response ): string {
		return is_array( $status_response ) && isset( $status_response['payfacReference'] ) && is_scalar( $status_response['payfacReference'] )
			? sanitize_text_field( (string) $status_response['payfacReference'] )
			: '';
	}

	/**
	 * Schedule a check of an order whose shopper may never come back.
	 *
	 * @since 2.3.0
	 *
	 * @param int    $order_id           The order.
	 * @param string $checkout_reference The payment the check is for.
	 * @param int    $delay              Seconds from now.
	 * @param int    $attempt            Which check this is: EARLY_CHECK, or 1 and up after expiry.
	 * @return void
	 */
	public static function schedule_check( int $order_id, string $checkout_reference, int $delay, int $attempt = 1 ): void {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}

		as_schedule_single_action(
			time() + max( 60, $delay ),
			self::CHECK_ACTION,
			array( $order_id, $checkout_reference, $attempt ),
			self::CHECK_GROUP
		);
	}

	/**
	 * Resolve an order that is still unpaid after its Kortalán payment should have finished.
	 *
	 * Runs from Action Scheduler. Does nothing when the order has moved on: paid by the webhook
	 * or the return, or paid for again with another payment (a new attempt has its own reference).
	 *
	 * A cancelled order is still looked at. WooCommerce cancels unpaid orders after its
	 * "hold stock" time, by default sooner than the payment session expires, and the loan may
	 * have been approved all the same. Such an order is marked paid, as the webhook would have.
	 *
	 * @since 2.3.0
	 *
	 * @param int    $order_id           The order.
	 * @param string $checkout_reference The payment the check was scheduled for.
	 * @param int    $attempt            Which check this is: EARLY_CHECK, or 1 and up after expiry.
	 * @param object $api                Optional. The API client to use; tests pass their own.
	 * @return void
	 */
	public static function check_order( $order_id, $checkout_reference, $attempt = 1, $api = null ): void {
		$order_id           = absint( $order_id );
		$checkout_reference = (string) $checkout_reference;
		$attempt            = max( self::EARLY_CHECK, (int) $attempt );

		if ( null === self::open_for_check( wc_get_order( $order_id ), $checkout_reference ) ) {
			return;
		}

		if ( null === $api ) {
			$api = new WC_Straumur_API();
		}

		$status  = $api->get_kortalan_status( $checkout_reference );
		$outcome = self::outcome( $status );

		// Straumur took a moment to answer. The webhook or the shopper's return may have paid the
		// order since, or the shopper may have started a new payment: read the order again, and
		// let one request at a time act on it.
		if ( ! self::lock( $order_id ) ) {
			self::schedule_check( $order_id, $checkout_reference, self::RECHECK_DELAY, $attempt );
			return;
		}

		try {
			$order = self::open_for_check( self::fresh_order( $order_id ), $checkout_reference );

			if ( null !== $order ) {
				self::act_on_outcome( $order, $checkout_reference, $attempt, $outcome, self::payfac_reference( $status ) );
			}
		} finally {
			self::unlock( $order_id );
		}
	}

	/**
	 * Do what a follow-up check found. The caller holds the order's lock and has read the order afresh.
	 *
	 * @since 2.3.0
	 *
	 * @param \WC_Order $order              The order, unpaid and still on this payment.
	 * @param string    $checkout_reference The payment the check was scheduled for.
	 * @param int       $attempt            Which check this is.
	 * @param string    $outcome            One of the OUTCOME_ constants.
	 * @param string    $payfac_reference   Straumur reference of the payment, '' when not given.
	 * @return void
	 */
	private static function act_on_outcome( $order, string $checkout_reference, int $attempt, string $outcome, string $payfac_reference ): void {
		$was_cancelled = $order->has_status( 'cancelled' );

		if ( self::OUTCOME_PAID === $outcome ) {
			self::mark_paid( $order, $payfac_reference );
			return;
		}

		// The early check only looks for an approved loan.
		if ( self::EARLY_CHECK === $attempt ) {
			return;
		}

		// An expired session of a cancelled order needs nothing more: it stays cancelled.
		if ( self::OUTCOME_FAILED === $outcome ) {
			if ( ! $was_cancelled ) {
				$order->update_status(
					'cancelled',
					esc_html__( 'The Straumur Kortalán payment was not completed. Order cancelled.', 'straumur-payments-for-woocommerce' )
				);
			}
			return;
		}

		// No usable answer, or the shopper is still in the application: keep looking until the chain ends.
		if ( $attempt < self::MAX_CHECKS ) {
			self::schedule_check( $order->get_id(), $checkout_reference, self::RECHECK_DELAY, $attempt + 1 );
			return;
		}

		$order->add_order_note(
			$was_cancelled
				? esc_html__( 'This order was cancelled as unpaid, and Straumur could not confirm whether its Straumur Kortalán payment went through. Look the payment up in the Straumur merchant portal.', 'straumur-payments-for-woocommerce' )
				: esc_html__( 'Straumur could not confirm whether the Straumur Kortalán payment went through. Look the payment up in the Straumur merchant portal before fulfilling or cancelling this order.', 'straumur-payments-for-woocommerce' )
		);
	}
}
