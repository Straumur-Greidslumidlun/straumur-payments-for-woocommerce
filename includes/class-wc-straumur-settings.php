<?php
/**
 * Straumur Settings Class
 *
 * Provides and validates the settings fields used by the Straumur payment gateway.
 *
 * @package Straumur\Payments
 * @since   1.0.0
 */

declare(strict_types=1);

namespace Straumur\Payments;

use WC_Admin_Settings;
use function esc_html__;
use function esc_url_raw;
use function home_url;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class WC_Straumur_Settings
 *
 * @since 1.0.0
 */
class WC_Straumur_Settings {

	/**
	 * ID of the gateway that sends shoppers to the Straumur payment page.
	 *
	 * @since 2.3.0
	 */
	const GATEWAY_ID = 'straumur';

	/**
	 * ID of the gateway that sends shoppers straight to Straumur Kortalán.
	 *
	 * @since 2.3.0
	 */
	const KORTALAN_GATEWAY_ID = 'straumur_kortalan';

	/**
	 * Option key for the Straumur Kortalán gateway's own settings.
	 *
	 * @since 2.3.0
	 */
	const KORTALAN_OPTION_KEY = 'woocommerce_straumur_kortalan_settings';

	/**
	 * Option key for Straumur settings.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	private static string $option_key = 'woocommerce_straumur_settings';

	/**
	 * Caches the Straumur settings to prevent repeated database calls.
	 *
	 * @since 1.1.0
	 * @var array
	 */
	private static array $cached_settings = array();

	/**
	 * Payment method logos the checkout can show, in display order.
	 * Each entry is the logo label and its file under assets/images.
	 *
	 * @since 2.2.0
	 * @since 2.4.0 Maestro and AliPay.
	 * @var array
	 */
	private static array $payment_logos = array(
		'visa'       => array( 'Visa', 'visa-logo.png' ),
		'mastercard' => array( 'Mastercard', 'mastercard.png' ),
		'maestro'    => array( 'Maestro', 'maestro.svg' ),
		'amex'       => array( 'American Express', 'amex.svg' ),
		'diners'     => array( 'Diners', 'diners.svg' ),
		'discover'   => array( 'Discover', 'discover.svg' ),
		'jcb'        => array( 'JCB', 'jcb.svg' ),
		'unionpay'   => array( 'UnionPay', 'unionpay.svg' ),
		'googlepay'  => array( 'Google Pay', 'googlepay.png' ),
		'applepay'   => array( 'Apple Pay', 'applepay.png' ),
		'wechatpay'  => array( 'WeChat Pay', 'wechatpay.svg' ),
		'alipay'     => array( 'AliPay', 'alipay.svg' ),
		'kortalan'   => array( 'Straumur Kortalán', 'kortalan.svg' ),
	);

	/**
	 * Logos shown while Straumur has not yet said what the store has, on a store that never
	 * chose any with the picker of 2.2.0 to 2.3.0.
	 *
	 * @since 2.2.0
	 * @var array
	 */
	private static array $default_payment_logos = array( 'visa', 'mastercard', 'googlepay', 'applepay' );

	/**
	 * Retrieve the gateway form fields for the settings page (all fields).
	 * We'll split these into tabs in the gateway class.
	 *
	 * @since 1.0.0
	 * @return array Settings fields.
	 */
	public static function get_form_fields(): array {
		$webhook_url = home_url( '/wp-json/straumur/v1/payment-callback' );

		return array(
			'enabled'                     => array(
				'title'   => esc_html__( 'Enable/Disable', 'straumur-payments-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => esc_html__( 'Enable Straumur Payments', 'straumur-payments-for-woocommerce' ),
				'default' => 'yes',
			),
			'test_mode'                   => array(
				'title'       => esc_html__( 'Test Mode', 'straumur-payments-for-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => esc_html__( 'Enable Test Mode', 'straumur-payments-for-woocommerce' ),
				'default'     => 'yes',
				'description' => esc_html__( 'If enabled, the gateway will use the sandbox URL.', 'straumur-payments-for-woocommerce' ),
				'desc_tip'    => false,
			),
			'title'                       => array(
				'title'       => esc_html__( 'Title', 'straumur-payments-for-woocommerce' ),
				'type'        => 'text',
				'description' => esc_html__(
					'This controls the title which the user sees during checkout.',
					'straumur-payments-for-woocommerce'
				),
				'default'     => esc_html__( 'Straumur Payments', 'straumur-payments-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'description'                 => array(
				'title'       => esc_html__( 'Description', 'straumur-payments-for-woocommerce' ),
				'type'        => 'text',
				'description' => esc_html__(
					'This controls the description which the user sees during checkout.',
					'straumur-payments-for-woocommerce'
				),
				'default'     => esc_html__( 'Pay via Straumur Hosted Checkout.', 'straumur-payments-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'hidden_payment_logos'        => array(
				'title'             => esc_html__( 'Hide payment method logos', 'straumur-payments-for-woocommerce' ),
				'type'              => 'multiselect',
				'class'             => 'wc-enhanced-select',
				// Keep the dropdown open while picking, so several logos can be chosen in one go.
				'custom_attributes' => array( 'data-close-on-select' => 'false' ),
				'default'           => array(),
				'options'           => array_map(
					static function ( array $logo ): string {
						return $logo[0];
					},
					self::$payment_logos
				),
				'description'       => esc_html__(
					'The logos next to the Straumur payment option at checkout follow the payment methods and card brands Straumur has enabled for your store. The list is fetched again once a day and when these settings are saved. Choose the logos you do not want to show.',
					'straumur-payments-for-woocommerce'
				) . '<br>' . esc_html( self::payment_logo_status() ),
				'desc_tip'          => false,
			),
			'theme_key'                   => array(
				'title'       => esc_html__( 'Theme key', 'straumur-payments-for-woocommerce' ),
				'type'        => 'text',
				'description' => esc_html__( 'Theme key, logo colors, etc.', 'straumur-payments-for-woocommerce' ),
				'default'     => '',
				'desc_tip'    => true,
			),
			'authorize_only'              => array(
				'title'       => esc_html__( 'Authorize Only (Manual Capture)', 'straumur-payments-for-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => esc_html__( 'Enable authorize only mode. Payments will require manual capture.', 'straumur-payments-for-woocommerce' ),
				'default'     => 'no',
				'description' => esc_html__( 'If enabled, payments will be authorized but not captured automatically.', 'straumur-payments-for-woocommerce' ),
				'desc_tip'    => false,
			),
			'complete_order_on_payment'   => array(
				'title'       => esc_html__( 'Mark Order as Completed', 'straumur-payments-for-woocommerce' ),
				'type'        => 'checkbox',
				'description' => esc_html__(
					'If enabled, orders will be marked as Completed after a successful payment instead of Processing.',
					'straumur-payments-for-woocommerce'
				),
				'default'     => 'no',
			),
			'items'                       => array(
				'title'       => esc_html__( 'Send cart items', 'straumur-payments-for-woocommerce' ),
				'type'        => 'checkbox',
				'description' => esc_html__(
					'Send cart items to the checkout page. Disable if using incompatible plugins.',
					'straumur-payments-for-woocommerce'
				),
				'default'     => 'yes',
				'desc_tip'    => false,
			),
			'checkout_language'           => array(
				'title'       => esc_html__( 'Checkout Language', 'straumur-payments-for-woocommerce' ),
				'type'        => 'select',
				'default'     => 'is',
				'options'     => array(
					'is' => esc_html__( 'Icelandic', 'straumur-payments-for-woocommerce' ),
					'en' => esc_html__( 'English', 'straumur-payments-for-woocommerce' ),
				),
				'description' => esc_html__( 'Default language shown on the hosted checkout page. Shoppers can still switch languages manually.', 'straumur-payments-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'checkout_expiry'             => array(
				'title'       => esc_html__( 'Checkout Expiry (hours)', 'straumur-payments-for-woocommerce' ),
				'type'        => 'select',
				'default'     => '1',
				'options'     => array(
					'0.0833' => esc_html__( '5 minutes', 'straumur-payments-for-woocommerce' ),
					'0.1667' => esc_html__( '10 minutes', 'straumur-payments-for-woocommerce' ),
					'0.25'   => esc_html__( '15 minutes', 'straumur-payments-for-woocommerce' ),
					'0.5'    => esc_html__( '30 minutes', 'straumur-payments-for-woocommerce' ),
					'1'      => esc_html__( '1 hour', 'straumur-payments-for-woocommerce' ),
					'2'      => esc_html__( '2 hours', 'straumur-payments-for-woocommerce' ),
					'4'      => esc_html__( '4 hours', 'straumur-payments-for-woocommerce' ),
					'6'      => esc_html__( '6 hours', 'straumur-payments-for-woocommerce' ),
					'12'     => esc_html__( '12 hours', 'straumur-payments-for-woocommerce' ),
					'24'     => esc_html__( '24 hours', 'straumur-payments-for-woocommerce' ),
				),
				'description' => esc_html__( 'How long before checkout sessions expire (approx).', 'straumur-payments-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'abandon_url'                 => array(
				'title'       => esc_html__( 'Abandon URL', 'straumur-payments-for-woocommerce' ),
				'type'        => 'text',
				'description' => esc_html__( 'Optional URL to redirect shoppers if they cancel or abandon the payment page.', 'straumur-payments-for-woocommerce' ),
				'desc_tip'    => true,
				'default'     => '',
			),
			'custom_success_url'          => array(
				'title'       => esc_html__( 'Custom Success URL', 'straumur-payments-for-woocommerce' ),
				'type'        => 'text',
				'description' => esc_html__( 'Optional URL to redirect shoppers after a successful payment. If left empty, the default WooCommerce thank-you page is used.', 'straumur-payments-for-woocommerce' ),
				'desc_tip'    => true,
				'default'     => '',
			),
			'terminal_identifier'         => array(
				'title'       => esc_html__( 'Payment Page Terminal Identifier', 'straumur-payments-for-woocommerce' ),
				'type'        => 'text',
				'description' => esc_html__( 'The Terminal Identifier provided by Straumur.', 'straumur-payments-for-woocommerce' ),
				'default'     => 'd67efaf00c8c',
				'desc_tip'    => true,
			),
			'gateway_terminal_identifier' => array(
				'title'       => esc_html__( 'Payment Gateway Terminal Identifier', 'straumur-payments-for-woocommerce' ),
				'type'        => 'text',
				'description' => esc_html__( 'The Terminal Identifier provided by Straumur.', 'straumur-payments-for-woocommerce' ),
				'default'     => '0531e49886d1',
				'desc_tip'    => true,
			),
			'api_key'                     => array(
				'title'       => esc_html__( 'API Key', 'straumur-payments-for-woocommerce' ),
				'type'        => 'text',
				'description' => esc_html__( 'The API Key provided by Straumur.', 'straumur-payments-for-woocommerce' ),
				'default'     => '8ee1da747aafad5a281807dd837489172370ad5b710b8d9625',
				'desc_tip'    => true,
			),
			'hmac_key'                    => array(
				'title'       => esc_html__( 'HMAC Key', 'straumur-payments-for-woocommerce' ),
				'type'        => 'text',
				'description' => esc_html__( 'Your HMAC secret key used to validate incoming webhooks.', 'straumur-payments-for-woocommerce' ),
				'default'     => '',
				'desc_tip'    => true,
			),
			'webhook_url'                 => array(
				'title'             => esc_html__( 'Webhook URL', 'straumur-payments-for-woocommerce' ),
				'type'              => 'text',
				'description'       => esc_html__(
					'Use this URL in your Straumur dashboard to configure webhooks. Click the field to select all.',
					'straumur-payments-for-woocommerce'
				),
				'default'           => $webhook_url,
				'desc_tip'          => false,
				'custom_attributes' => array(
					'readonly' => 'readonly',
					'onclick'  => 'this.select()',
				),
			),
		);
	}

	/**
	 * Whether a payment method ID belongs to one of this plugin's gateways.
	 *
	 * @since 2.3.0
	 *
	 * @param string $gateway_id Payment method ID stored on an order.
	 * @return bool
	 */
	public static function is_straumur_gateway( string $gateway_id ): bool {
		return in_array( $gateway_id, array( self::GATEWAY_ID, self::KORTALAN_GATEWAY_ID ), true );
	}

	/**
	 * Settings fields of the Straumur Kortalán gateway.
	 *
	 * The gateway has no API key, HMAC key or test mode of its own: it uses those of the
	 * Straumur Payments gateway, whether or not that gateway is switched on. It may name its
	 * own terminal, for a merchant whose Kortalán is on another terminal than card payments.
	 *
	 * @since 2.3.0
	 * @return array Settings fields.
	 */
	public static function get_kortalan_form_fields(): array {
		return array(
			'enabled'             => array(
				'title'       => esc_html__( 'Enable/Disable', 'straumur-payments-for-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => esc_html__( 'Enable Straumur Kortalán', 'straumur-payments-for-woocommerce' ),
				'default'     => 'no',
				'description' => esc_html__(
					'Shows Straumur Kortalán as its own payment option at checkout. Shoppers who pick it go straight to the Kortalán application. Kortalán must be enabled on the terminal by Straumur. It is offered only for order amounts Kortalán will finance. It can be used with or without the Straumur Payments option.',
					'straumur-payments-for-woocommerce'
				),
				'desc_tip'    => false,
			),
			'title'               => array(
				'title'       => esc_html__( 'Title', 'straumur-payments-for-woocommerce' ),
				'type'        => 'text',
				'description' => esc_html__(
					'This controls the title which the user sees during checkout.',
					'straumur-payments-for-woocommerce'
				),
				'default'     => 'Straumur Kortalán',
				'desc_tip'    => true,
			),
			'description'         => array(
				'title'       => esc_html__( 'Description', 'straumur-payments-for-woocommerce' ),
				'type'        => 'text',
				'description' => esc_html__(
					'This controls the description which the user sees during checkout.',
					'straumur-payments-for-woocommerce'
				),
				'default'     => esc_html__( 'Spread the payment with Straumur Kortalán. You complete the application on the next page.', 'straumur-payments-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'connection'          => array(
				'title'       => esc_html__( 'Connection to Straumur', 'straumur-payments-for-woocommerce' ),
				'type'        => 'title',
				'description' => self::get_kortalan_connection_summary(),
			),
			'inherit_terminal'    => array(
				'title'       => esc_html__( 'Terminal', 'straumur-payments-for-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => esc_html__( 'Use the Payment Page Terminal Identifier from the Straumur Payments settings', 'straumur-payments-for-woocommerce' ),
				'default'     => 'yes',
				'description' => esc_html__(
					'Uncheck only when Straumur Kortalán is on a different terminal than your card payments, then enter that terminal below.',
					'straumur-payments-for-woocommerce'
				),
				'desc_tip'    => false,
			),
			'terminal_identifier' => array(
				'title'             => esc_html__( 'Kortalán Terminal Identifier', 'straumur-payments-for-woocommerce' ),
				'type'              => 'text',
				'description'       => esc_html__(
					'The terminal Straumur Kortalán uses. While the box above is ticked, this shows the terminal from the Straumur Payments settings and cannot be changed here.',
					'straumur-payments-for-woocommerce'
				),
				'default'           => '',
				'desc_tip'          => false,
				// Read by the settings page script, which shows this value while the box above is ticked.
				'custom_attributes' => array( 'data-card-terminal' => self::get_terminal_identifier() ),
			),
		);
	}

	/**
	 * Saved settings of the Straumur Kortalán gateway.
	 *
	 * @since 2.3.0
	 * @return array
	 */
	private static function get_kortalan_settings(): array {
		$settings = get_option( self::KORTALAN_OPTION_KEY, array() );
		return is_array( $settings ) ? $settings : array();
	}

	/**
	 * Whether the merchant has switched the Straumur Kortalán option on. Off until they do.
	 *
	 * @since 2.3.0
	 * @return bool
	 */
	public static function is_kortalan_enabled(): bool {
		$settings = self::get_kortalan_settings();
		return isset( $settings['enabled'] ) && 'yes' === $settings['enabled'];
	}

	/**
	 * The terminal identifier entered for Straumur Kortalán, '' while the option uses the
	 * card terminal: the "use the Straumur Payments terminal" box is ticked (the default),
	 * or it is unticked with nothing entered.
	 *
	 * @since 2.3.0
	 * @return string
	 */
	private static function get_kortalan_own_terminal_identifier(): string {
		$settings = self::get_kortalan_settings();

		if ( ! isset( $settings['inherit_terminal'] ) || 'no' !== $settings['inherit_terminal'] ) {
			return '';
		}

		return isset( $settings['terminal_identifier'] ) && is_string( $settings['terminal_identifier'] )
			? trim( $settings['terminal_identifier'] )
			: '';
	}

	/**
	 * Terminal the Straumur Kortalán option uses: its own when the merchant chose to enter one,
	 * otherwise the Payment Page Terminal Identifier of the Straumur Payments gateway.
	 *
	 * @since 2.3.0
	 * @return string
	 */
	public static function get_kortalan_terminal_identifier(): string {
		$own = self::get_kortalan_own_terminal_identifier();

		return '' !== $own ? $own : self::get_terminal_identifier();
	}

	/**
	 * What the Straumur Kortalán settings page says about the settings it shares with
	 * Straumur Payments. Says only whether each is filled in, never its value.
	 *
	 * @since 2.3.0
	 * @return string HTML, escaped.
	 */
	private static function get_kortalan_connection_summary(): string {
		$set     = esc_html__( 'set', 'straumur-payments-for-woocommerce' );
		$missing = esc_html__( 'missing', 'straumur-payments-for-woocommerce' );

		$has_own_terminal = '' !== self::get_kortalan_own_terminal_identifier();

		if ( $has_own_terminal ) {
			$terminal = esc_html__( 'the Kortalán Terminal Identifier below', 'straumur-payments-for-woocommerce' );
		} elseif ( '' !== self::get_terminal_identifier() ) {
			$terminal = esc_html__( 'the Payment Page Terminal Identifier from Straumur Payments', 'straumur-payments-for-woocommerce' );
		} else {
			$terminal = $missing;
		}

		$lines = array(
			esc_html__( 'Terminal', 'straumur-payments-for-woocommerce' ) => $terminal,
			esc_html__( 'API Key', 'straumur-payments-for-woocommerce' ) => '' !== self::get_api_key() ? $set : $missing,
			esc_html__( 'HMAC Key', 'straumur-payments-for-woocommerce' ) => '' !== self::get_hmac_key() ? $set : $missing,
			esc_html__( 'Mode', 'straumur-payments-for-woocommerce' ) => self::is_test_mode()
				? esc_html__( 'test', 'straumur-payments-for-woocommerce' )
				: esc_html__( 'live', 'straumur-payments-for-woocommerce' ),
		);

		$html = esc_html__(
			'Straumur Kortalán uses the API key, HMAC key and test mode from the Straumur Payments settings. They apply here even when the Straumur Payments option itself is switched off.',
			'straumur-payments-for-woocommerce'
		);

		foreach ( $lines as $label => $value ) {
			$html .= '<br />' . $label . ': <strong>' . $value . '</strong>';
		}

		$html .= '<br /><a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=' . self::GATEWAY_ID ) ) . '">'
			. esc_html__( 'Open the Straumur Payments settings', 'straumur-payments-for-woocommerce' )
			. '</a>';

		return $html;
	}

	/**
	 * Title of the Straumur Kortalán option at checkout.
	 *
	 * @since 2.3.0
	 * @return string
	 */
	public static function get_kortalan_title(): string {
		$settings = self::get_kortalan_settings();
		return isset( $settings['title'] ) && '' !== $settings['title']
			? (string) $settings['title']
			: 'Straumur Kortalán';
	}

	/**
	 * Description of the Straumur Kortalán option at checkout.
	 *
	 * @since 2.3.0
	 * @return string
	 */
	public static function get_kortalan_description(): string {
		$settings = self::get_kortalan_settings();
		return isset( $settings['description'] )
			? (string) $settings['description']
			: esc_html__( 'Spread the payment with Straumur Kortalán. You complete the application on the next page.', 'straumur-payments-for-woocommerce' );
	}

	/**
	 * Validate the production URL field.
	 *
	 * @since 1.0.0
	 *
	 * @param bool   $test_mode True if test mode is enabled.
	 * @param string $value     The production URL value.
	 *
	 * @return string The validated or sanitized production URL.
	 */
	public static function validate_production_url_field( bool $test_mode, string $value ): string {
		if ( ! $test_mode && empty( $value ) ) {
			WC_Admin_Settings::add_error(
				esc_html__(
					'Production URL is required when Test Mode is disabled.',
					'straumur-payments-for-woocommerce'
				)
			);
			return '';
		}
		// Sanitize the URL before saving.
		return esc_url_raw( $value );
	}

	/**
	 * Retrieve the saved settings for the Straumur gateway.
	 * Caches after first load.
	 *
	 * @since 1.0.0
	 * @return array
	 */
	private static function get_settings(): array {
		if ( empty( self::$cached_settings ) ) {
			self::$cached_settings = get_option( self::$option_key, array() );
		}
		return self::$cached_settings;
	}

	/**
	 * Check if the gateway is enabled.
	 *
	 * @since 1.0.0
	 * @return bool
	 */
	public static function is_enabled(): bool {
		$settings = self::get_settings();
		return ( isset( $settings['enabled'] ) && 'yes' === $settings['enabled'] );
	}

	/**
	 * Get the gateway title.
	 *
	 * @since 1.0.0
	 * @return string
	 */
	public static function get_title(): string {
		$settings = self::get_settings();
		return $settings['title'] ?? esc_html__( 'Straumur Payments', 'straumur-payments-for-woocommerce' );
	}

	/**
	 * Get the gateway description.
	 *
	 * @since 1.0.0
	 * @return string
	 */
	public static function get_description(): string {
		$settings = self::get_settings();
		return $settings['description'] ?? esc_html__(
			'Pay securely using Straumur hosted checkout.',
			'straumur-payments-for-woocommerce'
		);
	}

	/**
	 * Get the payment method logos to show at checkout.
	 *
	 * They are the payment methods and card brands Straumur has enabled for the store
	 * (WC_Straumur_Payment_Logos), without the ones the merchant hides. While Straumur has not
	 * answered yet, the logos the merchant chose with the picker of 2.2.0 to 2.3.0 are shown,
	 * or the default set on a store that never chose any, so an upgrade does not blank the
	 * checkout.
	 *
	 * @since 2.2.0
	 * @since 2.4.0 Follows what Straumur has enabled for the store.
	 * @return array Logo key => array with 'label' and 'url', in display order.
	 */
	public static function get_payment_logos(): array {
		$selected = WC_Straumur_Payment_Logos::for_checkout();

		if ( null === $selected ) {
			$selected = self::get_chosen_payment_logos();
		}

		$selected = array_diff( $selected, self::get_hidden_payment_logos() );

		$logos = array();
		foreach ( self::$payment_logos as $key => $logo ) {
			if ( in_array( $key, $selected, true ) ) {
				$logos[ $key ] = array(
					'label' => $logo[0],
					'url'   => STRAUMUR_PAYMENTS_PLUGIN_URL . 'assets/images/' . $logo[1],
				);
			}
		}
		return $logos;
	}

	/**
	 * The logos chosen with the picker of 2.2.0 to 2.3.0, or the default set when none were.
	 *
	 * The picker is gone, but its saved value stays in the option and is what the checkout
	 * shows until Straumur has said what the store has.
	 *
	 * @since 2.4.0
	 * @return array Logo keys.
	 */
	private static function get_chosen_payment_logos(): array {
		$settings = self::get_settings();
		$selected = array_key_exists( 'payment_logos', $settings )
			? (array) $settings['payment_logos']
			: self::$default_payment_logos;

		// 2.2.0 stored this logo under the key 'straumurpay'.
		return array_map(
			static function ( $key ) {
				return 'straumurpay' === $key ? 'kortalan' : $key;
			},
			$selected
		);
	}

	/**
	 * Get the logos the merchant does not want shown at checkout.
	 *
	 * @since 2.4.0
	 * @return array Logo keys.
	 */
	public static function get_hidden_payment_logos(): array {
		$settings = self::get_settings();
		$hidden   = $settings['hidden_payment_logos'] ?? array();

		return is_array( $hidden ) ? array_values( array_filter( $hidden, 'is_string' ) ) : array();
	}

	/**
	 * One line for the settings page saying what Straumur has enabled for the store.
	 *
	 * @since 2.4.0
	 * @return string Unescaped text.
	 */
	private static function payment_logo_status(): string {
		$currency = function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '';
		$entry    = '' === $currency ? null : WC_Straumur_Payment_Logos::stored( $currency );

		if ( null === $entry ) {
			return __( 'Straumur has not yet answered which payment methods your store has. Until it does, the logos shown before this version are kept. Check the API key, the terminal identifier and Test Mode, then save.', 'straumur-payments-for-woocommerce' );
		}

		$labels = array();
		foreach ( self::$payment_logos as $key => $logo ) {
			if ( in_array( $key, $entry['logos'], true ) ) {
				$labels[] = $logo[0];
			}
		}

		if ( empty( $labels ) ) {
			return __( 'Straumur lists no payment methods this plugin has a logo for.', 'straumur-payments-for-woocommerce' );
		}

		/* translators: %s: comma separated list of payment method names. */
		return sprintf( __( 'Enabled at Straumur: %s.', 'straumur-payments-for-woocommerce' ), implode( ', ', $labels ) );
	}

	/**
	 * Drop the copy of the settings kept for this request, after they were saved.
	 *
	 * @since 2.4.0
	 * @return void
	 */
	public static function forget_cached_settings(): void {
		self::$cached_settings = array();
	}

	/**
	 * Get the Straumur API key.
	 *
	 * @since 1.0.0
	 * @return string
	 */
	public static function get_api_key(): string {
		$settings = self::get_settings();
		return $settings['api_key'] ?? '';
	}

	/**
	 * Get the Straumur Gateway Terminal Identifier.
	 *
	 * @since 1.0.0
	 * @return string
	 */
	public static function get_gateway_terminal_identifier(): string {
		$settings = self::get_settings();
		return $settings['gateway_terminal_identifier'] ?? '';
	}

	/**
	 * Get the Straumur Payment Page Terminal Identifier.
	 *
	 * @since 1.0.0
	 * @return string
	 */
	public static function get_terminal_identifier(): string {
		$settings = self::get_settings();
		return $settings['terminal_identifier'] ?? '';
	}

	/**
	 * Get the Straumur theme key.
	 *
	 * @since 1.0.0
	 * @return string
	 */
	public static function get_theme_key(): string {
		$settings = self::get_settings();
		return $settings['theme_key'] ?? '';
	}

	/**
	 * Check if payments are authorize-only.
	 *
	 * @since 1.0.0
	 * @return bool
	 */
	public static function is_authorize_only(): bool {
		$settings = self::get_settings();
		return ( isset( $settings['authorize_only'] ) && 'yes' === $settings['authorize_only'] );
	}

	/**
	 * Check if orders should be marked as completed on payment.
	 *
	 * @since 1.0.0
	 * @return bool
	 */
	public static function is_complete_order_on_payment(): bool {
		$settings = self::get_settings();
		return ( isset( $settings['complete_order_on_payment'] ) && 'yes' === $settings['complete_order_on_payment'] );
	}

	/**
	 * Check if test mode is enabled.
	 *
	 * @since 1.0.0
	 * @return bool
	 */
	public static function is_test_mode(): bool {
		$settings = self::get_settings();
		return ( isset( $settings['test_mode'] ) && 'yes' === $settings['test_mode'] );
	}

	/**
	 * Get the Abandon URL.
	 *
	 * @since 1.0.0
	 * @return string
	 */
	public static function get_abandon_url(): string {
		$settings = self::get_settings();
		return ! empty( $settings['abandon_url'] ) ? $settings['abandon_url'] : '';
	}

	/**
	 * Get the Custom Success URL.
	 *
	 * @since 1.0.0
	 * @return string
	 */
	public static function get_custom_success_url(): string {
		$settings = self::get_settings();
		return ! empty( $settings['custom_success_url'] ) ? $settings['custom_success_url'] : '';
	}

	/**
	 * Get the production URL.
	 *
	 * @since 1.0.0
	 * @return string
	 */
	public static function get_production_url(): string {
		$settings = self::get_settings();
		// Default is the live Straumur endpoint, sanitized.
		return esc_url_raw( $settings['production_url'] ?? 'https://greidslugatt.straumur.is/api/v1/' );
	}

	/**
	 * Get the HMAC key for validating Straumur webhooks.
	 *
	 * @since 1.0.0
	 * @return string
	 */
	public static function get_hmac_key(): string {
		$settings = self::get_settings();
		return $settings['hmac_key'] ?? '';
	}

	/**
	 * Whether cart items should be sent to Straumur.
	 *
	 * @since 1.0.0
	 * @return bool
	 */
	public static function send_items(): bool {
		$settings = self::get_settings();
		return ( isset( $settings['items'] ) && 'yes' === $settings['items'] );
	}

	/**
	 * Get the Straumur webhook URL.
	 *
	 * @since 1.0.0
	 * @return string
	 */
	public static function get_webhook_url(): string {
		$settings = self::get_settings();
		return ! empty( $settings['webhook_url'] )
			? $settings['webhook_url']
			: home_url( '/wp-json/straumur/v1/payment-callback' );
	}

	/**
	 * Get the checkout language (culture code) from the settings.
	 *
	 * @since 2.0.3
	 * @return string Either 'is' (Icelandic) or 'en' (English).
	 */
	public static function get_checkout_language(): string {
		$settings = self::get_settings();
		$language = $settings['checkout_language'] ?? 'is';
		return in_array( $language, array( 'is', 'en' ), true ) ? $language : 'is';
	}

	/**
	 * Get the checkout expiry (in hours) from the settings.
	 *
	 * @since 1.0.0
	 * @return float
	 */
	public static function get_checkout_expiry(): float {
		$settings = self::get_settings();
		return isset( $settings['checkout_expiry'] )
			? (float) $settings['checkout_expiry']
			: 1.0;
	}
}
