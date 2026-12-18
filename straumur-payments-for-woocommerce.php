<?php

/**
 * Plugin Name:     Straumur Payments For WooCommerce
 * Plugin URI:      https://straumur.is/veflausnir
 * Description:     Facilitates seamless payments using Straumur's Hosted Checkout in WooCommerce.
 * Author:          Straumur
 * Author URI:      https://straumur.is
 * Text Domain:     straumur-payments-for-woocommerce
 * Domain Path:     /languages
 * Version:         2.4.0
 * Requires Plugins: woocommerce
 * WC requires at least: 8.1
 * WC tested up to: 11.1.2
 * WC Payment Gateway: yes
 * WC Subscriptions Support: yes
 * WC Blocks Support: yes
 *
 * License:     GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package Straumur\Payments
 * @since   1.0.0
 */

declare(strict_types=1);

namespace Straumur\Payments;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * Define plugin constants.
 * Previous version: 2.0.4
 */
define( 'STRAUMUR_PAYMENTS_VERSION', '2.4.0' );
define( 'STRAUMUR_PAYMENTS_MAIN_FILE', __FILE__ );
define( 'STRAUMUR_PAYMENTS_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'STRAUMUR_PAYMENTS_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

/**
 * Show an admin notice if WooCommerce is not active.
 *
 * @since 1.0.0
 * @return void
 */
function woocommerce_missing_notice(): void {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	echo '<div class="error"><p><strong>' . esc_html__(
		'Straumur Payments for WooCommerce requires WooCommerce to be installed and active.',
		'straumur-payments-for-woocommerce'
	) . '</strong></p></div>';
}

/**
 * Enqueue scripts for block-based checkout integration.
 *
 * @since 2.0.0
 * @return void
 */
function straumur_enqueue_block_payment_scripts(): void {
	if ( ! function_exists( 'is_checkout' ) || ! function_exists( 'wc_enqueue_js' ) ) {
		return;
	}

	// Only enqueue on the block-based checkout page, if the function exists.
	if ( function_exists( 'wc_blocks_is_checkout' ) && wc_blocks_is_checkout() ) {
		wp_register_script(
			'straumur-block-integration',
			STRAUMUR_PAYMENTS_PLUGIN_URL . 'assets/js/straumur-block-payment-method.js',
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities', 'wp-i18n' ),
			STRAUMUR_PAYMENTS_VERSION,
			true
		);
		wp_enqueue_script( 'straumur-block-integration' );
	}
}

/**
 * Filter tokens for block-based checkout.
 *
 * @since 2.0.0
 * @param array  $tokens     Array of token data.
 * @param int    $user_id    User ID.
 * @param string $gateway_id Gateway ID.
 * @return array Filtered tokens.
 */
function straumur_filter_block_checkout_tokens( $tokens, $user_id, $gateway_id ) {
	if ( 'straumur' !== $gateway_id ) {
		return $tokens;
	}

	$is_renewal = function_exists( 'wcs_cart_contains_renewal' ) && wcs_cart_contains_renewal();

	if ( $is_renewal ) {
		return $tokens;
	}

	foreach ( $tokens as $token_id => $token ) {
		if ( $token instanceof \WC_Payment_Token && $token->get_meta( 'subscription_only' ) === 'yes' ) {
			unset( $tokens[ $token_id ] );
		}
	}

	return array_values( $tokens );
}

/**
 * Filter payment tokens at the core data source level.
 *
 * @since 2.0.0
 * @param array $tokens      Array of token objects.
 * @param int   $customer_id Customer ID.
 * @return array Filtered tokens.
 */
function straumur_filter_customer_payment_tokens( $tokens, $customer_id ) {
	unset( $customer_id ); // Intentionally unused parameter.

	if ( is_admin() || ! is_checkout() || is_wc_endpoint_url() ) {
		return $tokens;
	}

	$is_renewal = function_exists( 'wcs_cart_contains_renewal' ) && wcs_cart_contains_renewal();

	if ( $is_renewal ) {
		return $tokens;
	}

	foreach ( $tokens as $key => $token ) {
		if (
			$token instanceof \WC_Payment_Token
			&& $token->get_gateway_id() === 'straumur'
			&& $token->get_meta( 'subscription_only' ) === 'yes'
		) {
			unset( $tokens[ $key ] );
		}
	}

	return array_values( $tokens );
}

/**
 * Keep a payment session out of the orders and subscriptions copied from another.
 *
 * WooCommerce Subscriptions copies meta from the first order to its subscription, and from
 * the subscription to every renewal order. A payment session belongs to the one order or
 * card change it was created for and must not become the session of another: a return or
 * a card change webhook is only accepted for the session an order was given.
 *
 * @since 2.3.0
 * @param mixed $data Meta to copy, keyed by meta key.
 * @return mixed The meta without the payment session.
 */
function straumur_exclude_session_from_subscription_copies( $data ) {
	if ( is_array( $data ) ) {
		unset(
			$data[ WC_Straumur_Return_Guard::CHECKOUT_REFERENCE_META ],
			$data[ WC_Straumur_Return_Guard::CARD_CHANGE_REFERENCES_META ],
			$data[ WC_Straumur_Return_Guard::CARD_CHANGE_STARTED_META ],
			$data[ WC_Straumur_Return_Guard::CARD_CHANGE_APPLIED_META ],
			$data[ WC_Straumur_Return_Guard::CARD_SAVE_STARTED_META ]
		);
	}

	return $data;
}

/**
 * Initialize the Straumur Payments plugin.
 *
 * Checks if WooCommerce is active and loads the payment gateway and other classes.
 *
 * @since 1.0.0
 * @return void
 */
function init(): void {
	// Check if WooCommerce is active.
	if ( ! function_exists( 'WC' ) ) {
		add_action( 'admin_notices', __NAMESPACE__ . '\\woocommerce_missing_notice' );
		return;
	}

	// Load text domain for translations.
	load_plugin_textdomain(
		'straumur-payments-for-woocommerce',
		false,
		dirname( plugin_basename( STRAUMUR_PAYMENTS_MAIN_FILE ) ) . '/languages'
	);

	// Include required plugin files.
	require_once STRAUMUR_PAYMENTS_PLUGIN_DIR . 'includes/class-wc-straumur-settings.php';
	require_once STRAUMUR_PAYMENTS_PLUGIN_DIR . 'includes/class-wc-straumur-log-redactor.php';
	require_once STRAUMUR_PAYMENTS_PLUGIN_DIR . 'includes/class-wc-straumur-api.php';
	require_once STRAUMUR_PAYMENTS_PLUGIN_DIR . 'includes/class-wc-straumur-order-handler.php';
	require_once STRAUMUR_PAYMENTS_PLUGIN_DIR . 'includes/class-wc-straumur-return-guard.php';
	require_once STRAUMUR_PAYMENTS_PLUGIN_DIR . 'includes/class-wc-straumur-saved-card.php';
	require_once STRAUMUR_PAYMENTS_PLUGIN_DIR . 'includes/class-wc-straumur-payment-logos.php';
	require_once STRAUMUR_PAYMENTS_PLUGIN_DIR . 'includes/class-wc-straumur-payment-gateway.php';
	require_once STRAUMUR_PAYMENTS_PLUGIN_DIR . 'includes/class-wc-straumur-kortalan.php';
	require_once STRAUMUR_PAYMENTS_PLUGIN_DIR . 'includes/class-wc-straumur-kortalan-gateway.php';
	require_once STRAUMUR_PAYMENTS_PLUGIN_DIR . 'includes/class-wc-straumur-block-support.php';
	require_once STRAUMUR_PAYMENTS_PLUGIN_DIR . 'includes/class-wc-straumur-kortalan-block-support.php';
	require_once STRAUMUR_PAYMENTS_PLUGIN_DIR . 'includes/class-wc-straumur-webhook-handler.php';
	// Initialize the webhook handler.
	WC_Straumur_Webhook_Handler::init();

	// Register block-based checkout integrations if available.
	if ( class_exists( __NAMESPACE__ . '\\WC_Straumur_Block_Support' ) ) {
		WC_Straumur_Block_Support::init();
	}

	// Token filtering hooks
	add_filter(
		'woocommerce_store_api_get_customer_payment_tokens',
		__NAMESPACE__ . '\\straumur_filter_block_checkout_tokens',
		10,
		3
	);
	add_filter(
		'woocommerce_get_customer_payment_tokens',
		__NAMESPACE__ . '\\straumur_filter_customer_payment_tokens',
		10,
		2
	);

	// A subscription moves to Straumur when the new card arrives with the webhook, not when the
	// customer leaves for the payment page: they may never finish there.
	add_filter(
		'woocommerce_subscriptions_update_payment_via_pay_shortcode',
		static function ( $update, $new_payment_method = '' ) {
			return 'straumur' === $new_payment_method ? false : $update;
		},
		10,
		2
	);

	// A payment session is never copied between an order and a subscription, in either direction.
	add_filter( 'wc_subscriptions_object_data', __NAMESPACE__ . '\\straumur_exclude_session_from_subscription_copies' );

	// Show which card a subscription is charged to, in My account and in the admin.
	add_filter( 'woocommerce_subscription_payment_method_to_display', array( WC_Straumur_Saved_Card::class, 'show_on_subscription' ), 10, 2 );

	// A subscription that moves to another payment method drops its pending Straumur card changes.
	add_action(
		'woocommerce_subscription_payment_method_updated',
		array( WC_Straumur_Return_Guard::class, 'forget_card_changes_on_other_method' ),
		10,
		2
	);

	// Declare compatibility for WooCommerce Blocks (Cart and Checkout).
	add_action(
		'before_woocommerce_init',
		function () {
			if ( class_exists( '\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil' ) ) {
				\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
					'cart_checkout_blocks',
					__FILE__,
					true
				);
			}
		}
	);

	// Enqueue block scripts at the right time.
	add_action( 'enqueue_block_assets', __NAMESPACE__ . '\\straumur_enqueue_block_payment_scripts' );

	// Add the gateway to WooCommerce.
	add_filter( 'woocommerce_payment_gateways', __NAMESPACE__ . '\\add_straumur_payment_gateway' );

	// Follow-up check on a Straumur Kortalán order whose shopper never came back (Action Scheduler).
	add_action(
		WC_Straumur_Kortalan::CHECK_ACTION,
		array( __NAMESPACE__ . '\\WC_Straumur_Kortalan', 'check_order' ),
		10,
		3
	);

	// Checkout logos follow what Straumur has enabled for the store: asked in the background
	// (Action Scheduler) and at once after the Straumur Payments settings are saved.
	add_action( WC_Straumur_Payment_Logos::REFRESH_ACTION, array( WC_Straumur_Payment_Logos::class, 'refresh' ), 10, 1 );
	add_action(
		'woocommerce_update_options_payment_gateways_straumur',
		static function () {
			WC_Straumur_Payment_Logos::refresh_after_save();
		},
		30
	);

	// Declare HPOS (High Performance Order Storage) compatibility.
	add_action(
		'before_woocommerce_init',
		static function () {
			if ( class_exists( '\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil' ) ) {
				\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
					'custom_order_tables',
					STRAUMUR_PAYMENTS_MAIN_FILE,
					true
				);
			}
		}
	);

	// Add plugin action links.
	add_filter(
		'plugin_action_links_' . plugin_basename( STRAUMUR_PAYMENTS_MAIN_FILE ),
		__NAMESPACE__ . '\\action_links'
	);

	// Add plugin row meta.
	add_filter( 'plugin_row_meta', __NAMESPACE__ . '\\plugin_row_meta', 10, 2 );

	// Instantiate the order handler (manages captures, refunds, cancellations).
	$straumur_order_handler = new WC_Straumur_Order_Handler();

	// Hook into order status transitions without returning values explicitly.
	add_action(
		'woocommerce_order_status_on-hold_to_cancelled',
		static function ( $order_id ) use ( $straumur_order_handler ): void {
			try {
				$straumur_order_handler->handle_cancellation( $order_id );
			} catch ( \Exception $e ) {
				wc_get_logger()->error( 'Cancellation error: ' . $e->getMessage(), array( 'source' => 'straumur' ) );
			}
		}
	);

	add_action(
		'woocommerce_order_status_on-hold_to_processing',
		static function ( $order_id ) use ( $straumur_order_handler ): void {
			try {
				$straumur_order_handler->handle_capture( $order_id );
			} catch ( \Exception $e ) {
				wc_get_logger()->error( 'Capture error: ' . $e->getMessage(), array( 'source' => 'straumur' ) );
			}
		}
	);

	add_action(
		'woocommerce_order_status_on-hold_to_completed',
		static function ( $order_id ) use ( $straumur_order_handler ): void {
			try {
				$straumur_order_handler->handle_capture( $order_id );
			} catch ( \Exception $e ) {
				wc_get_logger()->error( 'Capture error: ' . $e->getMessage(), array( 'source' => 'straumur' ) );
			}
		}
	);

	add_action(
		'woocommerce_order_status_processing_to_refunded',
		static function ( $order_id ) use ( $straumur_order_handler ): void {
			try {
				$straumur_order_handler->handle_refund( $order_id );
			} catch ( \Exception $e ) {
				wc_get_logger()->error( 'Refund error: ' . $e->getMessage(), array( 'source' => 'straumur' ) );
			}
		}
	);

	add_action(
		'woocommerce_order_status_completed_to_refunded',
		static function ( $order_id ) use ( $straumur_order_handler ): void {
			try {
				$straumur_order_handler->handle_refund( $order_id );
			} catch ( \Exception $e ) {
				wc_get_logger()->error( 'Refund error: ' . $e->getMessage(), array( 'source' => 'straumur' ) );
			}
		}
	);
}

/**
 * Add Straumur Payment Gateway to WooCommerce gateways.
 *
 * @since 1.0.0
 *
 * @param array $gateways Existing WooCommerce payment gateways.
 * @return array Modified list of payment gateways.
 */
function add_straumur_payment_gateway( array $gateways ): array {
	$gateways[] = '\\Straumur\\Payments\\WC_Straumur_Payment_Gateway';
	$gateways[] = '\\Straumur\\Payments\\WC_Straumur_Kortalan_Gateway';
	return $gateways;
}

/**
 * Add action links in the Plugins list page.
 *
 * @since 1.0.0
 *
 * @param array $links Existing plugin action links.
 * @return array Modified plugin action links.
 */
function action_links( array $links ): array {
	$settings_url  = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=straumur' );
	$settings_link = sprintf(
		'<a href="%s">%s</a>',
		esc_url( $settings_url ),
		esc_html__( 'Settings', 'straumur-payments-for-woocommerce' )
	);
	array_unshift( $links, $settings_link );

	return $links;
}

/**
 * Add plugin row meta links in the Plugins list page.
 *
 * @since 1.0.0
 *
 * @param array  $links Existing meta links.
 * @param string $file  Plugin file path.
 * @return array Modified plugin meta links.
 */
function plugin_row_meta( array $links, string $file ): array {
	if ( plugin_basename( STRAUMUR_PAYMENTS_MAIN_FILE ) === $file ) {
		$docs_link    = '<a href="https://docs.straumur.is" target="_blank" rel="noopener noreferrer">' .
			esc_html__( 'Documentation', 'straumur-payments-for-woocommerce' ) . '</a>';
		$support_link = '<a href="https://straumur.is/hafa-samband" target="_blank" rel="noopener noreferrer">' .
			esc_html__( 'Support', 'straumur-payments-for-woocommerce' ) . '</a>';

		$links[] = $docs_link;
		$links[] = $support_link;
	}

	return $links;
}


// Initialize the plugin after all plugins are loaded, ensuring WooCommerce is ready.
add_action( 'plugins_loaded', __NAMESPACE__ . '\\init' );
