<?php
/**
 * Straumur Saved Card.
 *
 * Finds the card a customer's automatic payments are charged to, and describes it.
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
 * The saved card belongs to the customer, not to one subscription: every subscription the
 * customer pays with Straumur is charged to the same card. Renewals and the text shown on a
 * subscription both ask this class which card that is, so they cannot disagree.
 */
class WC_Straumur_Saved_Card {

	/**
	 * The gateway the saved cards belong to.
	 */
	const GATEWAY_ID = 'straumur';

	/**
	 * User meta holding the ID of the Straumur card the customer chose last.
	 */
	const CHOSEN_TOKEN_META = '_straumur_payment_token';

	/**
	 * Brand names for the card types Straumur reports.
	 *
	 * @var array<string, string>
	 */
	const BRANDS = array(
		'visa'       => 'Visa',
		'mc'         => 'Mastercard',
		'mastercard' => 'Mastercard',
		'maestro'    => 'Maestro',
		'amex'       => 'American Express',
		'diners'     => 'Diners',
		'discover'   => 'Discover',
		'jcb'        => 'JCB',
		'cup'        => 'UnionPay',
		'unionpay'   => 'UnionPay',
	);

	/**
	 * The card the customer's automatic payments are charged to.
	 *
	 * WooCommerce keeps one default card per customer across all payment methods, so a card
	 * saved with another gateway takes the default away. The order is therefore: the default
	 * Straumur card, then the Straumur card the customer chose last, then the newest one.
	 *
	 * @since 2.3.0
	 *
	 * @param int $customer_id The customer.
	 * @return \WC_Payment_Token|null The card, null when the customer has none.
	 */
	public static function in_use( int $customer_id ) {
		if ( $customer_id <= 0 ) {
			return null;
		}

		$tokens = \WC_Payment_Tokens::get_customer_tokens( $customer_id, self::GATEWAY_ID );
		if ( empty( $tokens ) ) {
			return null;
		}

		$newest = null;
		foreach ( $tokens as $token ) {
			if ( method_exists( $token, 'is_default' ) && $token->is_default() ) {
				return $token;
			}
			if ( null === $newest || $token->get_id() > $newest->get_id() ) {
				$newest = $token;
			}
		}

		$chosen_id = (int) get_user_meta( $customer_id, self::CHOSEN_TOKEN_META, true );
		if ( $chosen_id > 0 ) {
			foreach ( $tokens as $token ) {
				if ( (int) $token->get_id() === $chosen_id ) {
					return $token;
				}
			}
		}

		return $newest;
	}

	/**
	 * A short description of a saved card, such as "Visa ending in 1234".
	 *
	 * Only the brand and the last four digits are used. Nothing is returned for a card whose
	 * last four digits are not known, so no half-filled text is shown.
	 *
	 * @since 2.3.0
	 *
	 * @param mixed $token The saved card.
	 * @return string The description, or an empty string.
	 */
	public static function label( $token ): string {
		if ( ! is_object( $token ) || ! is_callable( array( $token, 'get_last4' ) ) ) {
			return '';
		}

		$last4 = (string) $token->get_last4();
		if ( 4 !== strlen( $last4 ) || ! ctype_digit( $last4 ) ) {
			return '';
		}

		$type  = is_callable( array( $token, 'get_card_type' ) ) ? strtolower( trim( (string) $token->get_card_type() ) ) : '';
		$brand = self::BRANDS[ $type ] ?? __( 'Card', 'straumur-payments-for-woocommerce' );

		return sprintf(
			/* translators: 1: card brand, for example Visa. 2: last four digits of the card number. */
			__( '%1$s ending in %2$s', 'straumur-payments-for-woocommerce' ),
			$brand,
			$last4
		);
	}

	/**
	 * Add the card to the payment method shown on a subscription.
	 *
	 * Hooked on woocommerce_subscription_payment_method_to_display, which WooCommerce
	 * Subscriptions uses in My account and in the admin. "Straumur Payments" becomes
	 * "Straumur Payments (Visa ending in 1234)". A subscription paid another way, one renewed
	 * by hand, and one whose customer has no saved card keep the text they had.
	 *
	 * @since 2.3.0
	 *
	 * @param mixed $text         The payment method text.
	 * @param mixed $subscription The subscription.
	 * @return mixed The text, with the card added when there is one.
	 */
	public static function show_on_subscription( $text, $subscription ) {
		if ( ! is_string( $text ) || ! is_object( $subscription ) || ! is_callable( array( $subscription, 'get_payment_method' ) ) ) {
			return $text;
		}

		if ( self::GATEWAY_ID !== $subscription->get_payment_method() ) {
			return $text;
		}

		if ( is_callable( array( $subscription, 'is_manual' ) ) && $subscription->is_manual() ) {
			return $text;
		}

		$label = self::label( self::in_use( (int) $subscription->get_user_id() ) );
		if ( '' === $label ) {
			return $text;
		}

		return sprintf( '%1$s (%2$s)', $text, $label );
	}
}
