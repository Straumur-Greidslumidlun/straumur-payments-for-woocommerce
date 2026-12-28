<?php
/**
 * Straumur API Class
 *
 * Communicates with Straumur's API to handle payment sessions, status retrieval,
 * captures, cancellations, and reversals.
 *
 * @package Straumur\Payments
 * @since   1.0.0
 */

declare(strict_types=1);

namespace Straumur\Payments;

use Straumur\Payments\WC_Straumur_Settings;
use WC_Logger_Interface;
use WP_Error;

use function wc_get_logger;
use function trailingslashit;
use function wp_remote_request;
use function wp_remote_retrieve_response_code;
use function wp_remote_retrieve_body;
use function json_decode;
use function json_last_error;
use function json_last_error_msg;
use function is_wp_error;
use function wp_json_encode;

/**
 * Class WC_Straumur_API
 *
 * @since 1.0.0
 */
class WC_Straumur_API {

	/**
	 * API key for authentication.
	 *
	 * @var string
	 */
	private $api_key;

	/**
	 * Whether test mode is active.
	 *
	 * @var bool
	 */
	private $test_mode;

	/**
	 * Terminal identifier provided by Straumur (non-token transactions).
	 *
	 * @var string
	 */
	private $terminal_identifier;

	/**
	 * Gateway terminal identifier (used for tokenized payments).
	 *
	 * @var string
	 */
	private $gateway_terminal_identifier;

	/**
	 * Theme key for customizing the hosted checkout interface.
	 *
	 * @var string
	 */
	private $theme_key;

	/**
	 * If true, payments are authorized only and require manual capture.
	 *
	 * @var bool
	 */
	private $authorize_only;

	/**
	 * Timeout for requests (in seconds).
	 *
	 * @var int
	 */
	private $timeout = 60;

	/**
	 * Base URL for the API endpoint.
	 *
	 * @var string
	 */
	private $base_url;

	/**
	 * WooCommerce logger instance.
	 *
	 * @var WC_Logger_Interface
	 */
	private $logger;

	/**
	 * Logging context array.
	 *
	 * @var array
	 */
	private $context = array(
		'source' => 'straumur-api',
	);

	/**
	 * Whether line items should be included in the hosted checkout request.
	 *
	 * @var bool
	 */
	private $send_items;

	/**
	 * The checkout language (culture code) sent to the hosted checkout.
	 *
	 * @var string
	 */
	private $checkout_language;

	/**
	 * The checkout expiry in fractional hours (e.g., 0.0833 for 5 minutes).
	 *
	 * @var float
	 */
	private $checkout_expiry;

	/**
	 * Straumur error code of the last refused request, '' when the last request was not refused.
	 *
	 * @var string
	 */
	private $last_error_code = '';

	/**
	 * HTTP status of the last answer from Straumur, 0 when the last request got no answer.
	 *
	 * @var int
	 */
	private $last_http_code = 0;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $authorize_only Whether to authorize only (no auto-capture).
	 */
	public function __construct( bool $authorize_only = false ) {
		$this->authorize_only              = $authorize_only;
		$this->api_key                     = WC_Straumur_Settings::get_api_key();
		$this->theme_key                   = WC_Straumur_Settings::get_theme_key();
		$this->terminal_identifier         = WC_Straumur_Settings::get_terminal_identifier();
		$this->gateway_terminal_identifier = WC_Straumur_Settings::get_gateway_terminal_identifier();
		$this->test_mode                   = WC_Straumur_Settings::is_test_mode();
		$this->send_items                  = WC_Straumur_Settings::send_items();
		$this->checkout_language           = WC_Straumur_Settings::get_checkout_language();

		// Retrieve checkout expiry from settings, ensuring it's within a valid range.
		$hours = (float) WC_Straumur_Settings::get_checkout_expiry();
		if ( $hours < 0.0833 ) {
			$hours = 0.0833;
		} elseif ( $hours > 24 ) {
			$hours = 24;
		}
		$this->checkout_expiry = $hours;

		// Determine the base URL (test vs. production).
		$production_url = WC_Straumur_Settings::get_production_url();
		$this->base_url = $this->test_mode
			? 'https://checkout-api.staging.straumur.is/api/v1/'
			: trailingslashit( $production_url );

		$this->logger = wc_get_logger();
	}

	/**
	 * Create a payment session for the hosted checkout.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $amount          Minor units (e.g. 50000 => 500.00).
	 * @param string $currency        ISO currency code (e.g., "ISK").
	 * @param string $return_url      URL to which Straumur will redirect after payment.
	 * @param string $reference       Merchant reference (order ID or similar).
	 * @param array  $items           Optional line items array.
	 * @param bool   $is_subscription True if this is a recurring subscription payment.
	 * @param string $abandon_url     Optional URL for the shopper if they abandon the payment.
	 *
	 * @return array|false Response array from Straumur on success, false otherwise.
	 */
	public function create_session(
		int $amount,
		string $currency,
		string $return_url,
		string $reference,
		array $items,
		bool $is_subscription = false,
		string $abandon_url = ''
	) {
		$endpoint   = 'hostedcheckout/';
		$expires_at = gmdate( 'Y-m-d\\TH:i:s.v\\Z', time() + (int) ( $this->checkout_expiry * HOUR_IN_SECONDS ) );

		$body = array(
			'amount'             => $amount,
			'currency'           => $currency,
			'returnUrl'          => $return_url,
			'reference'          => $reference,
			'terminalIdentifier' => $this->terminal_identifier,
			'expiresAt'          => $expires_at,
			'culture'            => $this->checkout_language,
		);

		// Include line items if requested. A session that only saves a card has none.
		if ( $this->send_items && ! empty( $items ) ) {
			$body['items'] = $items;
		}

		// Use the theme key only in production mode.
		if ( ! $this->test_mode && ! empty( $this->theme_key ) ) {
			$body['themeKey'] = $this->theme_key;
		}

		// If manual capture is requested. A zero amount only saves the card: nothing to capture.
		if ( $this->authorize_only && $amount > 0 ) {
			$body['isManualCapture'] = true;
		}

		// If subscription, set recurringProcessingModel.
		if ( $is_subscription ) {
			$body['recurringProcessingModel'] = 'Subscription';
		}

		// Include abandon URL if provided.
		if ( ! empty( $abandon_url ) ) {
			$body['abandonUrl'] = $abandon_url;
		}

		return $this->send_request( $endpoint, $body );
	}

	/**
	 * Retrieve the session status by checkout reference.
	 *
	 * @since 1.0.0
	 *
	 * @param string $checkout_reference The Straumur checkout reference ID.
	 * @return array|false Array on success, false otherwise.
	 */
	public function get_session_status( string $checkout_reference ) {
		$endpoint = "hostedcheckout/status/{$checkout_reference}";

		return $this->send_request( $endpoint, array(), 'GET' );
	}

	/**
	 * Ask which payment methods a terminal's store can take for an amount and currency.
	 *
	 * Checkout API (SD-4133). Nothing is created by the call:
	 * POST paymentmethods { terminalIdentifier, amount, currency }
	 * 200 { paymentMethods: [ { type, name, brands? } ], responseIdentifier }
	 * 400 { errorMessage, errorCode, responseIdentifier }; read the code with get_last_error_code().
	 *
	 * `type` is "scheme", "googlepay", "applepay", "wechatpay", "alipay" or "kortalan". Kortalán is
	 * listed only when the store has it and Kortalán will finance this amount. The list is empty
	 * when the merchant has no contract in the currency. The amount is refused when it is below
	 * the currency's minimum (2022) or, for ISK, does not end in 00 (2026).
	 *
	 * The call can run while the checkout page is built, so it gets a short timeout.
	 *
	 * @since 2.3.0
	 *
	 * @param string $terminal_identifier The terminal to ask about.
	 * @param int    $amount              Minor units.
	 * @param string $currency            ISO currency code.
	 * @return array|false Response array, false when the question was refused or not answered.
	 */
	public function get_payment_methods( string $terminal_identifier, int $amount, string $currency ) {
		$body = array(
			'terminalIdentifier' => $terminal_identifier,
			'amount'             => $amount,
			'currency'           => $currency,
		);

		return $this->send_request( 'paymentmethods', $body, 'POST', WC_Straumur_Kortalan::AVAILABILITY_TIMEOUT );
	}

	/**
	 * Start a payment that sends the shopper straight to the Straumur Kortalán application.
	 *
	 * It is an ordinary hosted checkout session with one extra field (SD-4075):
	 * POST hostedcheckout { ..., directPaymentMethod: "KOR" }
	 * 200 { url, checkoutReference, responseIdentifier }
	 * 400 { errorMessage, errorCode, responseIdentifier }; read the code with get_last_error_code().
	 *
	 * Straumur starts the Kortalán payment while it creates the session, and `url` is a Straumur
	 * address that passes the shopper on to the Kortalán application. The request is refused when
	 * the store does not have Kortalán (2040), Kortalán will not finance the amount (2042) or
	 * Kortalán rejects the payment (2043); it never falls back to the payment page.
	 *
	 * When Kortalán approves, the shopper is sent to the return URL. When Kortalán refuses or the
	 * shopper cancels, they stay on a Straumur page that offers only Kortalán again, and reach the
	 * abandon URL through its back button. The session stays open ("New") until it expires.
	 *
	 * A Kortalán payment is always captured, so isManualCapture is never sent. Line items and the
	 * theme key belong to the payment page the shopper does not see, so they are not sent either.
	 * recurringProcessingModel must not be sent: Straumur refuses it together with this field (2013).
	 *
	 * @since 2.3.0
	 *
	 * @param int    $amount      Minor units.
	 * @param string $currency    ISO currency code.
	 * @param string $return_url  Where Straumur sends the shopper when Kortalán approves.
	 * @param string $abandon_url Where the back button of the Straumur page leads after a refusal or a cancel.
	 * @param string $reference   Merchant reference (order ID).
	 * @return array|false Response array on success, false otherwise.
	 */
	public function create_kortalan_payment(
		int $amount,
		string $currency,
		string $return_url,
		string $abandon_url,
		string $reference
	) {
		$body = array(
			'terminalIdentifier' => WC_Straumur_Settings::get_kortalan_terminal_identifier(),
			'amount'             => $amount,
			'currency'           => $currency,
			'reference'          => $reference,
			'returnUrl'          => $return_url,
			'abandonUrl'         => $abandon_url,
			'culture'            => $this->checkout_language,
			'expiresAt'          => gmdate( 'Y-m-d\\TH:i:s.v\\Z', time() + $this->get_checkout_expiry_seconds() ),
		);

		$body[ WC_Straumur_Kortalan::DIRECT_PAYMENT_FIELD ] = WC_Straumur_Webhook_Handler::PAYMENT_METHOD_KORTALAN;

		return $this->send_request( 'hostedcheckout/', $body );
	}

	/**
	 * Retrieve the result of a Straumur Kortalán payment by its checkout reference.
	 *
	 * The same call as get_session_status(): a Kortalán payment is a hosted checkout session.
	 * 200 { status: New|Completed|Expired, payfacReference?, responseIdentifier }
	 * 400 when the reference is not one of this API key's sessions.
	 *
	 * "New" covers everything short of a confirmed payment, a refused or cancelled application
	 * included, until the session expires.
	 *
	 * @since 2.3.0
	 *
	 * @param string $checkout_reference The checkout reference returned when the payment was started.
	 * @return array|false Array on success, false otherwise.
	 */
	public function get_kortalan_status( string $checkout_reference ) {
		return $this->send_request( 'hostedcheckout/status/' . rawurlencode( $checkout_reference ), array(), 'GET' );
	}

	/**
	 * How long a payment session stays open, in seconds.
	 *
	 * @since 2.3.0
	 * @return int
	 */
	public function get_checkout_expiry_seconds(): int {
		return (int) ( $this->checkout_expiry * HOUR_IN_SECONDS );
	}

	/**
	 * The Straumur error code of the last request that was refused, '' when there was none.
	 *
	 * @since 2.3.0
	 * @return string
	 */
	public function get_last_error_code(): string {
		return $this->last_error_code;
	}

	/**
	 * HTTP status of the last answer from Straumur.
	 *
	 * @since 2.4.0
	 *
	 * @return int The status, 0 when the last request got no answer (connection failed or timed out).
	 */
	public function get_last_http_code(): int {
		return $this->last_http_code;
	}

	/**
	 * Why the last token payment did not go through, as one sentence for an order note.
	 *
	 * Built only from the result code, the HTTP status and Straumur's error code. The error
	 * message is left out on purpose: it repeats the value that was refused, which can be the
	 * saved card token.
	 *
	 * @since 2.4.0
	 *
	 * @param array $response What process_token_payment() returned.
	 * @return string
	 */
	public function describe_token_payment_failure( array $response ): string {
		if ( isset( $response['resultCode'] ) && is_scalar( $response['resultCode'] ) ) {
			return sprintf(
				/* translators: %s: result code from Straumur, e.g. Refused. */
				__( 'Straumur answered: %s.', 'straumur-payments-for-woocommerce' ),
				sanitize_text_field( (string) $response['resultCode'] )
			);
		}

		if ( 0 === $this->last_http_code ) {
			return __( 'No answer from Straumur: the connection failed or timed out.', 'straumur-payments-for-woocommerce' );
		}

		if ( $this->last_http_code >= 200 && $this->last_http_code < 300 ) {
			return sprintf(
				/* translators: %d: HTTP status code. */
				__( 'The answer from Straumur could not be read (HTTP %d).', 'straumur-payments-for-woocommerce' ),
				$this->last_http_code
			);
		}

		if ( '' !== $this->last_error_code ) {
			return sprintf(
				/* translators: 1: HTTP status code, 2: Straumur error code. */
				__( 'Straumur refused the request (HTTP %1$d, error code %2$s).', 'straumur-payments-for-woocommerce' ),
				$this->last_http_code,
				$this->last_error_code
			);
		}

		return sprintf(
			/* translators: %d: HTTP status code. */
			__( 'Straumur refused the request (HTTP %d).', 'straumur-payments-for-woocommerce' ),
			$this->last_http_code
		);
	}

	/**
	 * Capture an authorized payment.
	 *
	 * @since 1.0.0
	 *
	 * @param string $payfac_reference Payfac reference from Straumur.
	 * @param string $reference        Your internal (merchant) reference.
	 * @param int    $amount           Amount to capture (minor units).
	 * @param string $currency         Currency code.
	 * @return array|false Array on success, or false on failure.
	 */
	public function capture( string $payfac_reference, string $reference, int $amount, string $currency ) {
		$body = array(
			'reference'       => $reference,
			'payfacReference' => $payfac_reference,
			'amount'          => $amount,
			'currency'        => $currency,
		);

		return $this->send_request( 'modification/capture', $body );
	}

	/**
	 * Reverse an authorization or transaction (partial or full).
	 *
	 * @since 1.0.0
	 *
	 * @param string $reference        Your internal reference.
	 * @param string $payfac_reference Payfac reference from Straumur.
	 * @return bool True if the request was successful, false otherwise.
	 */
	public function reverse( string $reference, string $payfac_reference ): bool {
		$body = array(
			'reference'       => $reference,
			'payfacReference' => $payfac_reference,
		);

		$response = $this->send_request( 'modification/reverse', $body );
		return (bool) $response;
	}

	/**
	 * Refund a captured transaction (partial or full).
	 *
	 * Only transactions that have been captured can be refunded.
	 * The refund is processed asynchronously and confirmed via webhook.
	 *
	 * @since 2.1.0
	 *
	 * @param string $reference        Your internal reference (order ID).
	 * @param string $payfac_reference Payfac reference from the original transaction.
	 * @param int    $amount           Amount to refund in minor units.
	 * @param string $currency         ISO currency code (e.g., "ISK").
	 * @param string $refund_reason    Reason for refund. Valid values: OTHER, RETURN, DUPLICATE, FRAUD, CUSTOMER REQUEST.
	 * @return array|false Response array with responseIdentifier on success, false on failure.
	 */
	public function refund(
		string $reference,
		string $payfac_reference,
		int $amount,
		string $currency,
		string $refund_reason = 'CUSTOMER REQUEST'
	) {
		// Validate refund reason against allowed values.
		$allowed_reasons = array( 'OTHER', 'RETURN', 'DUPLICATE', 'FRAUD', 'CUSTOMER REQUEST' );
		if ( ! in_array( $refund_reason, $allowed_reasons, true ) ) {
			$refund_reason = 'CUSTOMER REQUEST';
		}

		$body = array(
			'reference'       => $reference,
			'payfacReference' => $payfac_reference,
			'amount'          => $amount,
			'currency'        => $currency,
			'refundReason'    => $refund_reason,
		);

		$this->log(
			"Sending refund request for reference {$reference}, amount {$amount} {$currency}",
			'info'
		);

		$response = $this->send_request( 'modification/refund', $body );

		if ( $response && isset( $response['responseIdentifier'] ) ) {
			$this->log(
				"Refund request accepted for reference {$reference}, responseIdentifier: {$response['responseIdentifier']}",
				'info'
			);
		} elseif ( ! $response ) {
			$this->log(
				"Refund request failed for reference {$reference}",
				'error'
			);
		}

		return $response;
	}

	/**
	 * Process a token-based subscription payment.
	 *
	 * @since 1.0.0
	 *
	 * @param string $token_value Token value stored in WooCommerce.
	 * @param int    $amount      Amount in minor units.
	 * @param string $currency    ISO currency code.
	 * @param string $reference   Unique order/merchant reference.
	 * @param string $shopper_ip  Shopper's IP address.
	 * @param string $origin      Origin URL (store domain).
	 * @param string $channel     Payment channel (e.g., 'Web').
	 * @param string $return_url  URL to handle 3DS or additional steps.
	 * @return array The Straumur API response as an associative array.
	 */
	public function process_token_payment(
		string $token_value,
		int $amount,
		string $currency,
		string $reference,
		string $shopper_ip,
		string $origin,
		string $channel,
		string $return_url
	): array {
		$body = array(
			'terminalIdentifier' => $this->gateway_terminal_identifier,
			'amount'             => $amount,
			'currency'           => $currency,
			'reference'          => $reference,
			'shopperIp'          => $shopper_ip,
			'origin'             => $origin,
			'channel'            => $channel,
			'returnUrl'          => $return_url,
			'tokenDetails'       => array(
				'tokenValue'               => $token_value,
				'recurringProcessingModel' => 'Subscription',
			),
		);

		$this->log(
			"Processing token payment for reference {$reference} and amount {$amount}",
			'info'
		);

		$endpoint = 'payment';
		$result   = $this->send_request( $endpoint, $body );

		if ( isset( $result['resultCode'] ) && 'Authorised' === $result['resultCode'] ) {
			// Process and normalize payment references for future operations like refunds
			$result = $this->normalize_payment_references( $result, $reference );
			$this->log( "Token payment authorised for reference {$reference}", 'info' );
		} elseif ( isset( $result['resultCode'] ) && 'RedirectShopper' === $result['resultCode'] ) {
			$this->log( "Token payment requires redirect for reference {$reference}", 'info' );
		} else {
			$this->log(
				"Token payment failed for reference {$reference} with response: " . wp_json_encode( WC_Straumur_Log_Redactor::summarize( (array) $result ) ),
				'error'
			);
		}

		return is_array( $result ) ? $result : array();
	}

	/**
	 * Common function to send an API request to Straumur.
	 *
	 * @param string $endpoint
	 * @param array  $body
	 * @param string $method
	 * @param int    $timeout Seconds to wait, 0 for the default.
	 * @return array|false
	 */
	private function send_request( string $endpoint, array $body = array(), string $method = 'POST', int $timeout = 0 ) {
		$url = $this->base_url . $endpoint;

		$this->last_error_code = '';
		$this->last_http_code  = 0;

		$args = array(
			'headers' => $this->get_request_headers(),
			'method'  => $method,
			'timeout' => $timeout > 0 ? $timeout : $this->timeout,
		);

		if ( 'GET' === $method && ! empty( $body ) ) {
			// Construct query string for GET requests
			$url                             = add_query_arg( $body, $url );
			$args['headers']['Content-Type'] = 'application/x-www-form-urlencoded';
		} elseif ( 'POST' === $method && ! empty( $body ) ) {
			// Encode body as JSON for POST requests
			$args['body'] = wp_json_encode( $body );
		}

		// Log outgoing request. Headers carry the API key and the body can carry card tokens and
		// shopper details, so only the redacted summary is written.
		$this->log(
			wp_json_encode(
				array(
					'straumur_request' => array(
						'method'   => $method,
						'endpoint' => WC_Straumur_Log_Redactor::endpoint( $url ),
						'body'     => WC_Straumur_Log_Redactor::summarize( $body ),
					),
				)
			),
			'info'
		);

		// Execute request
		$response = wp_remote_request( $url, $args );

		return $this->handle_response( $response, $url );
	}

	/**
	 * Handle the raw response from wp_remote_request().
	 *
	 * @since 1.0.0
	 *
	 * @param array|WP_Error $response The result of wp_remote_request().
	 * @param string         $url      The requested URL.
	 * @return array|false Decoded response on success, false on failure.
	 */
	private function handle_response( $response, string $url ) {
		if ( is_wp_error( $response ) ) {
			$this->log(
				wp_json_encode(
					array(
						'straumur_response' => array(
							'endpoint' => WC_Straumur_Log_Redactor::endpoint( $url ),
							'error'    => $response->get_error_message(),
						),
					)
				),
				'error'
			);
			return false;
		}

		$response_code        = (int) wp_remote_retrieve_response_code( $response );
		$this->last_http_code = $response_code;
		$response_body        = wp_remote_retrieve_body( $response );
		$response_data        = json_decode( $response_body, true );
		// Read now: the wp_json_encode() in the log call below would reset it.
		$json_error         = json_last_error();
		$json_error_message = json_last_error_msg();

		// The body can hold the payment page URL and token details, so log only the summary.
		$this->log(
			wp_json_encode(
				array(
					'straumur_response' => array(
						'endpoint' => WC_Straumur_Log_Redactor::endpoint( $url ),
						'code'     => $response_code,
						'body'     => is_array( $response_data )
							? WC_Straumur_Log_Redactor::summarize( $response_data )
							: sprintf( '[%d bytes, not JSON]', strlen( $response_body ) ),
					),
				)
			),
			'info'
		);

		if ( JSON_ERROR_NONE !== $json_error ) {
			$this->log(
				'JSON decode error: ' . $json_error_message,
				'error'
			);
			return false;
		}

		// Return data only if HTTP status is 2xx.
		if ( $response_code >= 200 && $response_code < 300 ) {
			return $response_data;
		}

		// A refusal carries a Straumur error code, e.g. 2042 when Kortalán will not finance the amount.
		if ( is_array( $response_data ) && isset( $response_data['errorCode'] ) && is_scalar( $response_data['errorCode'] ) ) {
			$this->last_error_code = sanitize_text_field( (string) $response_data['errorCode'] );
		}

		return false;
	}

	/**
	 * Build request headers, including the X-API-key.
	 *
	 * @since 1.0.0
	 *
	 * @return array Associative array of headers.
	 */
	private function get_request_headers(): array {
		return array(
			'Content-Type' => 'application/json',
			'X-API-key'    => $this->api_key,
		);
	}

	/**
	 * Normalize payment references in the API response.
	 *
	 * This function ensures that payfacReference is available in the response,
	 * which is required for refunding subscription payments.
	 *
	 * @since 1.1.0
	 *
	 * @param array  $response  The API response.
	 * @param string $reference The merchant reference.
	 * @return array The normalized response.
	 */
	private function normalize_payment_references( array $response, string $reference ): array {
		// Some API responses use pspReference instead of payfacReference
		if ( ! isset( $response['payfacReference'] ) && isset( $response['pspReference'] ) ) {
			$response['payfacReference'] = $response['pspReference'];
			$this->log(
				"Normalized pspReference to payfacReference ({$response['payfacReference']}) for reference {$reference}",
				'info'
			);
		}

		if ( ! isset( $response['payfacReference'] ) && isset( $response['additionalData']['payfacReference'] ) ) {
			$response['payfacReference'] = $response['additionalData']['payfacReference'];
			$this->log(
				"Extracted payfacReference ({$response['payfacReference']}) from additionalData for reference {$reference}",
				'info'
			);
		}

		if ( isset( $response['payfacReference'] ) ) {
			$this->log(
				"Payment has payfacReference: {$response['payfacReference']} for merchant reference {$reference}",
				'info'
			);
		} else {
			$this->log(
				"No payfacReference found in response for reference {$reference}. Refunds may not be possible.",
				'warning'
			);
		}

		return $response;
	}

	/**
	 * Log a message using WooCommerce's logger if WP_DEBUG is enabled.
	 *
	 * @since 1.0.0
	 *
	 * @param string $message Log message.
	 * @param string $level   Log level (e.g., 'info', 'error').
	 * @return void
	 */
	private function log( string $message, string $level = 'info' ): void {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			if ( method_exists( $this->logger, $level ) ) {
				$this->logger->{$level}( $message, $this->context );
			} else {
				$this->logger->info( $message, $this->context );
			}
		}
	}
}
