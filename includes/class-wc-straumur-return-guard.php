<?php
/**
 * Straumur Return Guard.
 *
 * Decides whether a shopper returning from Hosted Checkout may act on an order.
 *
 * @package Straumur\Payments
 * @since   2.2.4
 */

declare(strict_types=1);

namespace Straumur\Payments;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The return URL is public: anyone can request it with any order ID. A return is therefore
 * only accepted when it carries the order's own key, and the only payment session it can
 * read is the one this shop created for that order.
 */
class WC_Straumur_Return_Guard {

	/**
	 * Order meta holding the checkout reference of the session created for the order.
	 */
	const CHECKOUT_REFERENCE_META = '_straumur_checkout_reference';

	/**
	 * Subscription meta holding the checkout references of its recent card change sessions.
	 *
	 * @since 2.3.0
	 */
	const CARD_CHANGE_REFERENCES_META = '_straumur_card_change_references';

	/**
	 * How many card change sessions of a subscription are remembered.
	 *
	 * @since 2.3.0
	 */
	const CARD_CHANGE_REFERENCES_KEPT = 5;

	/**
	 * Subscription meta holding the checkout reference of the card change whose card was saved last.
	 *
	 * @since 2.3.0
	 */
	const CARD_CHANGE_APPLIED_META = '_straumur_card_change_applied';

	/**
	 * Subscription meta holding when each remembered card change session was started: reference => Unix time.
	 *
	 * @since 2.3.0
	 */
	const CARD_CHANGE_STARTED_META = '_straumur_card_change_started';

	/**
	 * Order meta holding when the payment session that saves the order's card was started (Unix time).
	 *
	 * Set for the first order of a subscription and for a renewal the customer pays by hand.
	 *
	 * @since 2.3.0
	 */
	const CARD_SAVE_STARTED_META = '_straumur_card_save_started';

	/**
	 * User meta holding when the session whose card the customer uses now was started (Unix time).
	 *
	 * The saved card belongs to the customer, not to one subscription or order, so the order
	 * of the sessions that save a card has to be known across all of them: card changes on
	 * any of the customer's subscriptions, and orders whose payment page saves the card.
	 *
	 * @since 2.3.0
	 */
	const CUSTOMER_CARD_CHANGE_META = '_straumur_card_change_applied_started';

	/**
	 * Remember a card change session created for a subscription. The caller saves.
	 *
	 * A customer can start a second card change before the webhook of the first arrives, so
	 * the last few sessions are kept, not only the newest.
	 *
	 * @since 2.3.0
	 *
	 * @param \WC_Order $subscription The subscription.
	 * @param string    $reference    The checkout reference of the new session.
	 * @param int       $started      Optional. When the session was started (Unix time). Default now.
	 * @return void
	 */
	public static function remember_card_change( $subscription, string $reference, int $started = 0 ): void {
		if ( '' === $reference ) {
			return;
		}

		$references   = self::card_change_references( $subscription );
		$references[] = $reference;
		$references   = array_slice( array_values( array_unique( $references ) ), -self::CARD_CHANGE_REFERENCES_KEPT );

		$subscription->update_meta_data( self::CARD_CHANGE_REFERENCES_META, $references );

		// Start times of the sessions still remembered, and of this one.
		$times = $subscription->get_meta( self::CARD_CHANGE_STARTED_META );
		$times = is_array( $times ) ? array_intersect_key( $times, array_flip( $references ) ) : array();

		if ( ! isset( $times[ $reference ] ) ) {
			$times[ $reference ] = $started > 0 ? $started : time();
		}

		$subscription->update_meta_data( self::CARD_CHANGE_STARTED_META, $times );
	}

	/**
	 * When a remembered card change session was started.
	 *
	 * @since 2.3.0
	 *
	 * @param \WC_Order $subscription The subscription.
	 * @param string    $reference    The checkout reference to look for.
	 * @return int Unix time, or 0 when it is not known.
	 */
	public static function card_change_started( $subscription, string $reference ): int {
		$times = $subscription->get_meta( self::CARD_CHANGE_STARTED_META );

		if ( '' === $reference || ! is_array( $times ) || ! isset( $times[ $reference ] ) || ! is_numeric( $times[ $reference ] ) ) {
			return 0;
		}

		return max( 0, (int) $times[ $reference ] );
	}

	/**
	 * When the payment session that saves an order's card was started.
	 *
	 * @since 2.3.0
	 *
	 * @param \WC_Order $order The order.
	 * @return int Unix time, or 0 when it is not known.
	 */
	public static function card_save_started( $order ): int {
		$started = $order->get_meta( self::CARD_SAVE_STARTED_META );

		return is_numeric( $started ) ? max( 0, (int) $started ) : 0;
	}

	/**
	 * Withdraw the card change sessions of a subscription that has moved to another payment method.
	 *
	 * Hooked to woocommerce_subscription_payment_method_updated. A customer can start a card
	 * change with Straumur and then choose another payment method instead. The webhook of the
	 * Straumur session, arriving after that, would move the subscription back to Straumur and
	 * cancel the method the customer chose last. With its sessions forgotten, that webhook and
	 * a return from that payment page are refused.
	 *
	 * @since 2.3.0
	 *
	 * @param mixed $subscription       The subscription.
	 * @param mixed $new_payment_method The payment method it moved to.
	 * @return void
	 */
	public static function forget_card_changes_on_other_method( $subscription, $new_payment_method ): void {
		if ( ! is_object( $subscription ) || ! method_exists( $subscription, 'get_meta' ) || 'straumur' === $new_payment_method ) {
			return;
		}

		if ( array() === self::card_change_references( $subscription ) ) {
			return;
		}

		$subscription->delete_meta_data( self::CARD_CHANGE_REFERENCES_META );
		$subscription->delete_meta_data( self::CARD_CHANGE_STARTED_META );
		$subscription->save();
	}

	/**
	 * Whether a checkout reference is one of the card change sessions this shop created for a subscription.
	 *
	 * @since 2.3.0
	 *
	 * @param \WC_Order $subscription The subscription.
	 * @param string    $reference    The checkout reference to look for.
	 * @return bool
	 */
	public static function is_card_change_reference( $subscription, string $reference ): bool {
		if ( '' === $reference ) {
			return false;
		}

		$found = false;
		foreach ( self::card_change_references( $subscription ) as $known ) {
			// No early exit: every stored reference is compared.
			if ( hash_equals( $known, $reference ) ) {
				$found = true;
			}
		}

		return $found;
	}

	/**
	 * Where a card change session comes in the order the customer started them.
	 *
	 * @since 2.3.0
	 *
	 * @param \WC_Order $subscription The subscription.
	 * @param string    $reference    The checkout reference to look for.
	 * @return int Position from 0 (oldest remembered), or -1 when not remembered.
	 */
	public static function card_change_position( $subscription, string $reference ): int {
		$position = array_search( $reference, self::card_change_references( $subscription ), true );

		return false === $position ? -1 : (int) $position;
	}

	/**
	 * The card change references stored on a subscription.
	 *
	 * @since 2.3.0
	 *
	 * @param \WC_Order $subscription The subscription.
	 * @return string[]
	 */
	private static function card_change_references( $subscription ): array {
		$stored = $subscription->get_meta( self::CARD_CHANGE_REFERENCES_META );

		if ( ! is_array( $stored ) ) {
			return array();
		}

		return array_values(
			array_filter(
				$stored,
				static function ( $reference ) {
					return is_string( $reference ) && '' !== $reference;
				}
			)
		);
	}

	/**
	 * The checkout reference a return may use for an order, or '' when the return must be refused.
	 *
	 * @since 2.2.4
	 *
	 * @param \WC_Order $order         The order named in the return URL.
	 * @param string    $order_key     The order key sent with the return.
	 * @param string    $url_reference The checkoutReference sent with the return, '' when absent.
	 * @return string The checkout reference stored on the order, or '' to refuse the return.
	 */
	public static function bound_checkout_reference( $order, string $order_key, string $url_reference ): string {
		$expected_key = (string) $order->get_order_key();

		if ( '' === $expected_key || '' === $order_key || ! hash_equals( $expected_key, $order_key ) ) {
			return '';
		}

		$stored_reference = (string) $order->get_meta( self::CHECKOUT_REFERENCE_META );

		if ( '' === $stored_reference ) {
			return '';
		}

		// A customer can finish an earlier card change after starting another (two tabs, or the
		// back button). The return then carries that earlier session, which this shop created
		// for the same subscription, so it is the one to ask about.
		if ( '' !== $url_reference && self::is_card_change_reference( $order, $url_reference ) ) {
			return $url_reference;
		}

		// A subscription only moves to Straumur once the new card has arrived, so the return
		// from a card change is also accepted while it is still on another payment method.
		if ( 'straumur' !== $order->get_payment_method() && ! self::is_card_change_reference( $order, $stored_reference ) ) {
			return '';
		}

		// Straumur adds the reference to the return URL. It is never trusted, only compared.
		if ( '' !== $url_reference && ! hash_equals( $stored_reference, $url_reference ) ) {
			return '';
		}

		return $stored_reference;
	}
}
