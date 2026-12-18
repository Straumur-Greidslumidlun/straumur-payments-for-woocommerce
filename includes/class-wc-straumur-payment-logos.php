<?php
/**
 * Which payment method logos Straumur has enabled for the store.
 *
 * @package Straumur\Payments
 * @since   2.4.0
 */

declare(strict_types=1);

namespace Straumur\Payments;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Asks Straumur which payment methods and card brands the store of the payment page terminal
 * can take, and keeps the answer so the checkout can draw its logos without asking.
 *
 * The checkout only ever reads the stored answer. Straumur is asked in the background (Action
 * Scheduler) when there is no answer yet or it is older than a day, and at once when the
 * settings are saved. An answer that does not arrive leaves the last one in place.
 *
 * @since 2.4.0
 */
class WC_Straumur_Payment_Logos {

	/**
	 * Option holding the last answer per currency, for one terminal and mode.
	 */
	const OPTION = 'straumur_detected_payment_logos';

	/**
	 * Action Scheduler hook that asks Straumur again. Its one argument is the currency.
	 */
	const REFRESH_ACTION = 'straumur_refresh_payment_logos';

	/**
	 * Action Scheduler group of the refresh.
	 */
	const REFRESH_GROUP = 'straumur-payments';

	/**
	 * Seconds an answer is used before Straumur is asked again.
	 */
	const MAX_AGE = 86400;

	/**
	 * Seconds to wait before a refresh is queued again for the same currency, answered or not.
	 */
	const RETRY_AFTER = 900;

	/**
	 * Prefix of the transient that marks a refresh as queued.
	 */
	const QUEUED_PREFIX = 'straumur_logo_refresh_';

	/**
	 * Seconds to wait for the answer. The question is never asked while a checkout is built.
	 */
	const TIMEOUT = 15;

	/**
	 * Card brand codes as Straumur lists them (Adyen's codes), and the logo of each.
	 */
	const BRANDS = array(
		'visa'     => 'visa',
		'mc'       => 'mastercard',
		'maestro'  => 'maestro',
		'amex'     => 'amex',
		'diners'   => 'diners',
		'discover' => 'discover',
		'jcb'      => 'jcb',
		'cup'      => 'unionpay',
	);

	/**
	 * Payment method types other than cards, and the logo of each.
	 */
	const METHODS = array(
		'googlepay' => 'googlepay',
		'applepay'  => 'applepay',
		'wechatpay' => 'wechatpay',
		'alipay'    => 'alipay',
		'kortalan'  => 'kortalan',
	);

	/**
	 * `type` of card payments in the list. Its logos are its brands.
	 */
	const CARD_TYPE = 'scheme';

	/**
	 * The logos to show for the shop's currency, from the stored answer.
	 *
	 * Never asks Straumur. When there is no answer, or it is older than a day, a refresh is
	 * queued for the background and the caller gets what is stored now.
	 *
	 * @since 2.4.0
	 * @return array|null Logo keys, or null when Straumur has not answered for this store yet.
	 */
	public static function for_checkout(): ?array {
		$currency = self::shop_currency();
		if ( '' === $currency ) {
			return null;
		}

		$entry = self::stored( $currency );

		if ( null === $entry || ( time() - $entry['checked'] ) > self::MAX_AGE ) {
			self::queue_refresh( $currency );
		}

		return null === $entry ? null : $entry['logos'];
	}

	/**
	 * The stored answer for a currency, when it is about the terminal and mode now in use.
	 *
	 * @since 2.4.0
	 *
	 * @param string $currency ISO currency code.
	 * @return array|null Array with 'logos' (logo keys) and 'checked' (timestamp), or null.
	 */
	public static function stored( string $currency ): ?array {
		$stored = get_option( self::OPTION, array() );

		if ( ! is_array( $stored ) || ! isset( $stored['scope'], $stored['currencies'] ) || self::scope() !== $stored['scope'] || ! is_array( $stored['currencies'] ) ) {
			return null;
		}

		$entry = $stored['currencies'][ strtoupper( $currency ) ] ?? null;
		if ( ! is_array( $entry ) || ! isset( $entry['logos'] ) || ! is_array( $entry['logos'] ) ) {
			return null;
		}

		return array(
			'logos'   => array_values( array_filter( $entry['logos'], 'is_string' ) ),
			'checked' => isset( $entry['checked'] ) && is_numeric( $entry['checked'] ) ? (int) $entry['checked'] : 0,
		);
	}

	/**
	 * Queue a background refresh for a currency, at most once per RETRY_AFTER.
	 *
	 * @since 2.4.0
	 *
	 * @param string $currency ISO currency code.
	 * @return void
	 */
	public static function queue_refresh( string $currency ): void {
		if ( '' === WC_Straumur_Settings::get_terminal_identifier() || ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}

		$currency = strtoupper( $currency );
		$marker   = self::QUEUED_PREFIX . md5( self::scope() . '|' . $currency );

		if ( false !== get_transient( $marker ) ) {
			return;
		}

		set_transient( $marker, 1, self::RETRY_AFTER );
		as_enqueue_async_action( self::REFRESH_ACTION, array( $currency ), self::REFRESH_GROUP );
	}

	/**
	 * Ask Straumur and store the answer. Runs from Action Scheduler and after a settings save.
	 *
	 * Only a list with at least one entry replaces what is stored: a refusal, no answer, or the
	 * empty list of a currency the merchant has no contract in leaves the last answer in place.
	 *
	 * @since 2.4.0
	 *
	 * @param mixed       $currency ISO currency code.
	 * @param object|null $api      Something with get_payment_methods(); a new WC_Straumur_API when null.
	 * @return bool Whether an answer was stored.
	 */
	public static function refresh( $currency, $api = null ): bool {
		$terminal = WC_Straumur_Settings::get_terminal_identifier();
		if ( '' === $terminal || ! is_string( $currency ) || 1 !== preg_match( '/^[A-Za-z]{3}$/', $currency ) ) {
			return false;
		}

		$currency = strtoupper( $currency );
		$api      = null === $api ? new WC_Straumur_API() : $api;
		$logos    = self::from_response( $api->get_payment_methods( $terminal, self::reference_amount( $currency ), $currency, self::TIMEOUT ) );

		if ( null === $logos ) {
			return false;
		}

		$scope  = self::scope();
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) || ! isset( $stored['scope'], $stored['currencies'] ) || $scope !== $stored['scope'] || ! is_array( $stored['currencies'] ) ) {
			$stored = array(
				'scope'      => $scope,
				'currencies' => array(),
			);
		}

		$stored['currencies'][ $currency ] = array(
			'logos'   => $logos,
			'checked' => time(),
		);

		update_option( self::OPTION, $stored );

		return true;
	}

	/**
	 * After the Straumur Payments settings are saved: ask at once for the shop's currency and
	 * let the answers for other currencies be asked for again when they are next shown.
	 *
	 * @since 2.4.0
	 *
	 * @param object|null $api Something with get_payment_methods(); a new WC_Straumur_API when null.
	 * @return void
	 */
	public static function refresh_after_save( $api = null ): void {
		// The save has just changed the option the settings class cached for this request.
		WC_Straumur_Settings::forget_cached_settings();

		$stored = get_option( self::OPTION, array() );
		if ( is_array( $stored ) && isset( $stored['currencies'] ) && is_array( $stored['currencies'] ) ) {
			foreach ( $stored['currencies'] as $code => $entry ) {
				if ( is_array( $entry ) ) {
					$stored['currencies'][ $code ]['checked'] = 0;
				}
			}
			update_option( self::OPTION, $stored );
		}

		$currency = self::shop_currency();
		if ( '' !== $currency ) {
			self::refresh( $currency, is_object( $api ) ? $api : null );
		}
	}

	/**
	 * The logos a payment methods answer stands for.
	 *
	 * Each entry is shaped after Adyen's /paymentMethods: { type, name, brands? }. Cards
	 * ("scheme") give one logo per brand; the other types give their own logo. Anything this
	 * plugin has no logo for is left out.
	 *
	 * @since 2.4.0
	 *
	 * @param mixed $response Decoded response, or false.
	 * @return array|null Logo keys without duplicates, or null when this is not a usable answer.
	 */
	public static function from_response( $response ): ?array {
		if ( ! is_array( $response ) || ! isset( $response['paymentMethods'] ) || ! is_array( $response['paymentMethods'] ) || array() === $response['paymentMethods'] ) {
			return null;
		}

		$logos = array();

		foreach ( $response['paymentMethods'] as $method ) {
			if ( ! is_array( $method ) || ! isset( $method['type'] ) || ! is_string( $method['type'] ) ) {
				continue;
			}

			$type = strtolower( $method['type'] );

			if ( self::CARD_TYPE === $type ) {
				$brands = isset( $method['brands'] ) && is_array( $method['brands'] ) ? $method['brands'] : array();
				foreach ( $brands as $brand ) {
					if ( is_string( $brand ) && isset( self::BRANDS[ strtolower( $brand ) ] ) ) {
						$logos[] = self::BRANDS[ strtolower( $brand ) ];
					}
				}
			} elseif ( isset( self::METHODS[ $type ] ) ) {
				$logos[] = self::METHODS[ $type ];
			}
		}

		return array_values( array_unique( $logos ) );
	}

	/**
	 * The amount the question is asked for, in minor units.
	 *
	 * Straumur wants an amount because Kortalán is listed only when it finances that amount;
	 * cards and wallets do not depend on it. Straumur counts every currency in hundredths, and
	 * an ISK amount must end in 00.
	 *
	 * @since 2.4.0
	 *
	 * @param string $currency ISO currency code.
	 * @return int
	 */
	public static function reference_amount( string $currency ): int {
		$amount = 'ISK' === strtoupper( $currency ) ? 5000000 : 10000;

		/**
		 * Filters the amount, in minor units, the store's payment methods are asked for.
		 *
		 * @since 2.4.0
		 *
		 * @param int    $amount   Minor units.
		 * @param string $currency ISO currency code.
		 */
		$filtered = apply_filters( 'straumur_payment_logos_reference_amount', $amount, $currency );

		return is_numeric( $filtered ) && (int) $filtered > 0 ? (int) $filtered : $amount;
	}

	/**
	 * What a stored answer is about: the terminal and whether it is the test or the live one.
	 *
	 * @since 2.4.0
	 * @return string
	 */
	private static function scope(): string {
		return md5( WC_Straumur_Settings::get_terminal_identifier() . '|' . ( WC_Straumur_Settings::is_test_mode() ? 'test' : 'live' ) );
	}

	/**
	 * The currency the shop is showing prices in.
	 *
	 * @since 2.4.0
	 * @return string ISO currency code, or '' when WooCommerce cannot say.
	 */
	private static function shop_currency(): string {
		$currency = function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '';

		return is_string( $currency ) ? strtoupper( $currency ) : '';
	}
}
