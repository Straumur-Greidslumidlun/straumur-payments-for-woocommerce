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
	 * Order meta holding the ID of the gateway that created that session.
	 *
	 * The order's own payment method cannot answer this: WooCommerce can change it while the
	 * shopper is away or after they come back (seen on the order's pay page, which a shopper
	 * returning from an abandoned payment lands on).
	 */
	const SESSION_GATEWAY_META = '_straumur_session_gateway';

	/**
	 * Remember the payment session a gateway created for an order. The caller saves the order.
	 *
	 * @since 2.3.0
	 *
	 * @param \WC_Order $order              The order.
	 * @param string    $checkout_reference The checkout reference of the new session.
	 * @param string    $gateway_id         The gateway that created it.
	 * @return void
	 */
	public static function remember_session( $order, string $checkout_reference, string $gateway_id ): void {
		$order->update_meta_data( self::CHECKOUT_REFERENCE_META, $checkout_reference );
		$order->update_meta_data( self::SESSION_GATEWAY_META, $gateway_id );
	}

	/**
	 * The gateway that created the session stored on an order.
	 *
	 * An order whose session was created before this was recorded answers with its payment method.
	 *
	 * @since 2.3.0
	 *
	 * @param \WC_Order $order The order.
	 * @return string Gateway ID.
	 */
	public static function session_gateway( $order ): string {
		$recorded = $order->get_meta( self::SESSION_GATEWAY_META );

		if ( is_string( $recorded ) && WC_Straumur_Settings::is_straumur_gateway( $recorded ) ) {
			return $recorded;
		}

		return (string) $order->get_payment_method();
	}

	/**
	 * The checkout reference a return may use for an order, or '' when the return must be refused.
	 *
	 * @since 2.2.4
	 *
	 * @param \WC_Order $order         The order named in the return URL.
	 * @param string    $order_key     The order key sent with the return.
	 * @param string    $url_reference The checkoutReference sent with the return, '' when absent.
	 * @param string    $gateway_id    The gateway whose return URL was requested. A return to one
	 *                                 gateway cannot act on an order paid with the other.
	 * @return string The checkout reference stored on the order, or '' to refuse the return.
	 */
	public static function bound_checkout_reference( $order, string $order_key, string $url_reference, string $gateway_id = 'straumur' ): string {
		$expected_key = (string) $order->get_order_key();

		if ( '' === $expected_key || '' === $order_key || ! hash_equals( $expected_key, $order_key ) ) {
			return '';
		}

		// An order that has since been moved to another provider's payment method is left alone.
		if ( ! WC_Straumur_Settings::is_straumur_gateway( (string) $order->get_payment_method() ) ) {
			return '';
		}

		// The session, not the order's current payment method, decides which gateway may ask about it.
		if ( $gateway_id !== self::session_gateway( $order ) ) {
			return '';
		}

		$stored_reference = (string) $order->get_meta( self::CHECKOUT_REFERENCE_META );

		if ( '' === $stored_reference ) {
			return '';
		}

		// Straumur adds the reference to the return URL. It is never trusted, only compared.
		if ( '' !== $url_reference && ! hash_equals( $stored_reference, $url_reference ) ) {
			return '';
		}

		return $stored_reference;
	}
}
