<?php
/**
 * Tests for the Straumur webhook endpoint.
 *
 * @package Straumur\Payments
 */

declare(strict_types=1);

namespace Straumur\Payments\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Straumur\Payments\WC_Straumur_Return_Guard;
use Straumur\Payments\WC_Straumur_Settings;
use Straumur\Payments\WC_Straumur_Webhook_Handler;
use Test_Logger;
use WC_Order;
use WC_Payment_Token_CC;
use WC_Payment_Tokens;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Sends webhooks through the endpoint the way WordPress's REST server does: the permission
 * callback (signature check) first, and the callback only when it passes.
 */
final class WebhookHandlerTest extends TestCase {

	private const HMAC_KEY = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

	/** @var array<int, WC_Order> Orders wc_get_order() can find, by ID. */
	private array $orders = array();

	/** @var int[] IDs in $orders that are subscriptions. */
	private array $subscriptions = array();

	/** @var array<int, array<string, mixed>> User meta, by user ID and key. */
	private array $user_meta = array();

	private Test_Logger $logger;

	/** @var array<string, mixed> Transients. */
	private array $transients = array();

	/** @var array<int, WC_Order> Orders as another request stored them after this one read them. */
	private array $stored_since = array();

	/** @var array<int, int> How often wc_get_order() was asked for an order. */
	private array $order_reads = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->orders        = array();
		$this->transients    = array();
		$this->stored_since  = array();
		$this->order_reads   = array();
		$this->user_meta     = array();
		$this->subscriptions = array();
		WC_Payment_Tokens::reset();
		$this->logger = new Test_Logger();
		$this->use_settings( array( 'hmac_key' => self::HMAC_KEY ) );

		// The handler checks $wpdb before deciding whether to use a transaction.
		$GLOBALS['wpdb'] = new \stdClass();

		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
		Functions\stubs(
			array(
				'sanitize_text_field' => static function ( $value ) {
					return trim( (string) $value );
				},
				'absint'              => static function ( $value ) {
					return abs( (int) $value );
				},
				'wp_json_encode'      => static function ( $value ) {
					return json_encode( $value );
				},
				'wp_parse_url'        => static function ( $url, $component = -1 ) {
					return parse_url( $url, $component );
				},
				'is_wp_error'         => static function ( $thing ) {
					return $thing instanceof WP_Error;
				},
				'current_time'        => '2026-11-09 12:00:00',
				'wc_get_logger'       => function () {
					return $this->logger;
				},
				'wc_get_order'        => function ( $id ) {
					$id                       = (int) $id;
					$this->order_reads[ $id ] = ( $this->order_reads[ $id ] ?? 0 ) + 1;

					// The first read is the webhook finding the order; later reads see what was stored since.
					if ( $this->order_reads[ $id ] > 1 && isset( $this->stored_since[ $id ] ) ) {
						return $this->stored_since[ $id ];
					}

					return $this->orders[ $id ] ?? false;
				},
				'get_transient'       => function ( $key ) {
					return $this->transients[ $key ] ?? false;
				},
				'set_transient'       => function ( $key, $value ) {
					$this->transients[ $key ] = $value;
					return true;
				},
				'delete_transient'    => function ( $key ) {
					unset( $this->transients[ $key ] );
					return true;
				},
				// WooCommerce Subscriptions: a subscription is an order of its own type.
				'wcs_is_subscription' => function ( $order ) {
					return $order instanceof WC_Order && in_array( $order->get_id(), $this->subscriptions, true );
				},
				'update_user_meta'    => function ( $user_id, $key, $value ) {
					$this->user_meta[ (int) $user_id ][ $key ] = $value;
					return true;
				},
				'get_user_meta'       => function ( $user_id, $key = '', $single = false ) {
					return $this->user_meta[ (int) $user_id ][ $key ] ?? '';
				},
			)
		);
	}

	protected function tearDown(): void {
		$this->use_settings( array() );
		unset( $GLOBALS['wpdb'] );
		Monkey\tearDown();
		parent::tearDown();
	}

	// -----------------------------------------------------------------
	// Events that are not for an order of this shop: 200, nothing changed.
	// -----------------------------------------------------------------

	public function test_signed_event_without_merchant_or_checkout_reference_is_acknowledged(): void {
		// A terminal payment or payment link: Straumur signs the missing references as "".
		$payload = $this->event();
		unset( $payload['merchantReference'], $payload['checkoutReference'] );

		$response = $this->send( $payload );

		$this->assert_ignored( $response );
		$this->assertStringContainsString( 'Ignored webhook (no_reference)', $this->logger->text() );
	}

	public function test_signed_event_with_null_references_is_acknowledged(): void {
		$payload                      = $this->event();
		$payload['merchantReference'] = null;
		$payload['checkoutReference'] = null;

		$this->assert_ignored( $this->send( $payload ) );
	}

	/**
	 * References that are not an order ID, including ones that start with one: before 2.2.3
	 * "742eac9d-..." was read as order 742.
	 *
	 * @return array<string, array{string}>
	 */
	public static function references_that_are_not_order_ids(): array {
		return array(
			'uuid starting with digits' => array( '742eac9d-30b1-4c55-9a3e-1f0c2b7d8e11' ),
			'digits then letters'       => array( '742abc' ),
			'negative number'           => array( '-742' ),
			'leading zero'              => array( '0742' ),
			'exponent'                  => array( '7e2' ),
			'surrounding space'         => array( ' 742' ),
			'trailing newline'          => array( "742\n" ),
			'decimal'                   => array( '742.0' ),
			'zero'                      => array( '0' ),
			'too long'                  => array( '7420000000000000000000' ),
			'text'                      => array( 'POS-RECEIPT-0001' ),
		);
	}

	#[DataProvider( 'references_that_are_not_order_ids' )]
	public function test_reference_that_is_not_an_order_id_is_acknowledged_and_no_order_touched( string $reference ): void {
		$order               = new WC_Order( 742 );
		$this->orders[742]   = $order;
		$this->orders[7]     = new WC_Order( 7 );
		$this->orders[700]   = new WC_Order( 700 );

		$response = $this->send( $this->event( array( 'merchantReference' => $reference ) ) );

		$this->assert_ignored( $response );
		$this->assertTrue( $order->is_untouched() );
		$this->assertTrue( $this->orders[7]->is_untouched() );
		$this->assertTrue( $this->orders[700]->is_untouched() );
		$this->assertStringContainsString( 'Ignored webhook (not_an_order_id)', $this->logger->text() );
	}

	public function test_event_for_an_order_this_shop_does_not_have_is_acknowledged(): void {
		$response = $this->send( $this->event( array( 'merchantReference' => '4470' ) ) );

		$this->assert_ignored( $response );
		$this->assertStringContainsString( 'Ignored webhook (order_not_found)', $this->logger->text() );
	}

	public function test_event_for_an_order_paid_with_another_gateway_does_not_touch_it(): void {
		// A foreign payment whose reference happens to equal an unpaid bank transfer order.
		$order             = new WC_Order( 1234, 'bacs' );
		$this->orders[1234] = $order;

		$response = $this->send( $this->event( array( 'merchantReference' => '1234' ) ) );

		$this->assert_ignored( $response );
		$this->assertTrue( $order->is_untouched() );
		$this->assertFalse( $order->paid );
		$this->assertStringContainsString( 'Ignored webhook (other_payment_method)', $this->logger->text() );
	}

	public function test_failed_event_for_an_order_this_shop_does_not_have_is_acknowledged(): void {
		$payload = $this->event(
			array(
				'merchantReference' => 'a1b2c3',
				'success'           => 'false',
				'reason'            => 'Refused',
			)
		);

		$this->assert_ignored( $this->send( $payload ) );
	}

	public function test_ignored_event_log_holds_no_card_data(): void {
		$this->send( $this->event( array( 'merchantReference' => '742eac9d-30b1' ) ) );

		$log = $this->logger->text();
		$this->assertStringContainsString( 'Ignored webhook', $log );
		$this->assertStringNotContainsString( '411111', $log );
		$this->assertStringNotContainsString( 'A1B2C3', $log );
		$this->assertStringNotContainsString( 'hmacSignature', $log );
	}

	// -----------------------------------------------------------------
	// Requests that fail verification keep their 4xx and change nothing.
	// -----------------------------------------------------------------

	public function test_wrong_signature_is_rejected_with_403_and_order_untouched(): void {
		$order            = new WC_Order( 55 );
		$this->orders[55] = $order;

		$payload                  = $this->event( array( 'merchantReference' => '55' ) );
		$payload['hmacSignature'] = $this->sign( $payload, str_repeat( 'ab', 32 ) );

		$response = $this->send( $payload, false );

		$this->assertSame( 403, $this->status_of( $response ) );
		$this->assertSame( 'straumur_invalid_signature', $response->get_error_code() );
		$this->assertTrue( $order->is_untouched() );
	}

	public function test_signature_over_other_values_is_rejected(): void {
		// Moving an event to another order invalidates its signature.
		$this->orders[56]             = new WC_Order( 56 );
		$payload                      = $this->event( array( 'merchantReference' => '55' ) );
		$payload['hmacSignature']     = $this->sign( $payload );
		$payload['merchantReference'] = '56';

		$response = $this->send( $payload, false );

		$this->assertSame( 403, $this->status_of( $response ) );
		$this->assertTrue( $this->orders[56]->is_untouched() );
	}

	public function test_event_without_merchant_reference_and_wrong_signature_is_rejected(): void {
		$payload = $this->event();
		unset( $payload['merchantReference'] );
		$payload['hmacSignature'] = base64_encode( str_repeat( "\0", 32 ) );

		$this->assertSame( 403, $this->status_of( $this->send( $payload, false ) ) );
	}

	public function test_missing_signature_is_rejected_with_400(): void {
		$payload = $this->event();
		unset( $payload['hmacSignature'] );

		$response = $this->send( $payload, false );

		$this->assertSame( 400, $this->status_of( $response ) );
		$this->assertSame( 'straumur_missing_field', $response->get_error_code() );
	}

	public function test_non_string_signature_is_rejected_with_400(): void {
		$payload                  = $this->event();
		$payload['hmacSignature'] = array( 'not', 'a', 'signature' );

		$this->assertSame( 400, $this->status_of( $this->send( $payload, false ) ) );
	}

	public function test_missing_hmac_key_in_settings_rejects_with_403(): void {
		$this->use_settings( array() );

		$this->assertSame( 403, $this->status_of( $this->send( $this->event() ) ) );
	}

	public function test_invalid_json_is_rejected_with_400(): void {
		$request = new WP_REST_Request( 'POST', '/straumur/v1/payment-callback' );
		$request->set_body( '{not json' );

		$result = WC_Straumur_Webhook_Handler::check_webhook_hmac( $request );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 400, $result->get_error_data()['status'] );
	}

	// -----------------------------------------------------------------
	// Events for this shop's orders are processed as before.
	// -----------------------------------------------------------------

	public function test_authorization_for_a_straumur_order_marks_it_paid(): void {
		$order             = new WC_Order( 1001 );
		$this->orders[1001] = $order;

		$response = $this->send( $this->event( array( 'merchantReference' => '1001' ) ) );

		$this->assertSame( 200, $this->status_of( $response ) );
		$this->assertArrayNotHasKey( 'ignored', $response->get_data() );
		$this->assertTrue( $order->paid );
		$this->assertStringContainsString( 'Payment captured automatically', implode( "\n", $order->notes ) );
	}

	public function test_kortalan_authorization_for_a_straumur_kortalan_order_marks_it_paid(): void {
		// An order placed with the separate Straumur Kortalán option (2.3.0) is this shop's order too.
		$order              = new WC_Order( 1004, 'straumur_kortalan' );
		$this->orders[1004] = $order;

		$payload                   = $this->event( array( 'merchantReference' => '1004' ) );
		$payload['additionalData'] = array(
			'eventType'     => 'Authorization',
			'paymentMethod' => 'KOR',
		);

		$response = $this->send( $payload );

		$this->assertSame( 200, $this->status_of( $response ) );
		$this->assertArrayNotHasKey( 'ignored', $response->get_data() );
		$this->assertTrue( $order->paid );
		$this->assertStringContainsString( 'was paid with Straumur Kortalán. Reference: PF123456789.', implode( "\n", $order->notes ) );
		// A refund needs the reference, and this shopper may never return to the shop.
		$this->assertSame( 'PF123456789', $order->get_meta( '_straumur_payfac_reference' ) );
	}

	/**
	 * A Kortalán authorization event for an order.
	 */
	private function kortalan_event( int $order_id ): array {
		$payload                   = $this->event( array( 'merchantReference' => (string) $order_id ) );
		$payload['additionalData'] = array(
			'eventType'     => 'Authorization',
			'paymentMethod' => 'KOR',
		);

		return $payload;
	}

	public function test_kortalan_authorization_releases_the_order_lock(): void {
		$this->orders[1010] = new WC_Order( 1010, 'straumur_kortalan' );

		$this->send( $this->kortalan_event( 1010 ) );

		$this->assertTrue( $this->orders[1010]->paid );
		$this->assertSame( array(), $this->transients );
	}

	public function test_kortalan_authorization_does_not_pay_an_order_the_return_paid_while_the_event_was_read(): void {
		// The webhook reads the order unpaid. The shopper's return marks it paid before the webhook writes.
		$as_the_webhook_read_it = new WC_Order( 1011, 'straumur_kortalan' );
		$this->orders[1011]     = $as_the_webhook_read_it;

		$stored = new WC_Order( 1011, 'straumur_kortalan' );
		$stored->payment_complete();
		$stored->update_meta_data( '_straumur_payfac_reference', 'PF-FROM-RETURN' );
		$this->stored_since[1011] = $stored;

		$response = $this->send( $this->kortalan_event( 1011 ) );

		$this->assertSame( 200, $this->status_of( $response ) );
		$this->assertFalse( $as_the_webhook_read_it->paid, 'payment_complete() is not called a second time' );
		$this->assertSame( 'pending', $as_the_webhook_read_it->get_status() );
		$this->assertSame( '', (string) $as_the_webhook_read_it->get_meta( '_straumur_payfac_reference' ), 'the stored reference is kept' );
		$this->assertStringContainsString( 'was paid with Straumur Kortalán', implode( "\n", $as_the_webhook_read_it->notes ) );
		$this->assertGreaterThan( 0, $as_the_webhook_read_it->saves, 'the event is recorded as processed' );
	}

	public function test_kortalan_authorization_does_not_complete_a_refunded_order(): void {
		$this->use_settings( array( 'hmac_key' => self::HMAC_KEY, 'complete_order_on_payment' => 'yes' ) );
		$order = new WC_Order( 1012, 'straumur_kortalan' );
		$order->update_status( 'refunded' );
		$this->orders[1012] = $order;

		$this->send( $this->kortalan_event( 1012 ) );

		$this->assertSame( 'refunded', $order->get_status() );
		$this->assertFalse( $order->paid );
	}

	public function test_kortalan_authorization_saves_the_reference_on_an_order_the_return_already_paid(): void {
		$order = new WC_Order( 1013, 'straumur_kortalan' );
		$order->payment_complete();
		$this->orders[1013] = $order;
		$saves              = $order->saves;

		$this->send( $this->kortalan_event( 1013 ) );

		$this->assertSame( 'PF123456789', $order->get_meta( '_straumur_payfac_reference' ) );
		$this->assertGreaterThan( $saves, $order->saves );
	}

	public function test_waiting_for_the_order_lock_gives_up_and_leaves_the_other_requests_lock(): void {
		$this->orders[1014] = new WC_Order( 1014, 'straumur_kortalan' );
		$lock               = \Straumur\Payments\WC_Straumur_Kortalan::FINALIZE_LOCK_PREFIX . '1014';

		$this->transients[ $lock ] = 1;
		$this->assertFalse( \Straumur\Payments\WC_Straumur_Kortalan::lock_or_wait( 1014, 2, 1 ) );
		$this->assertArrayHasKey( $lock, $this->transients, 'the other request keeps its lock' );
	}

	public function test_kortalan_authorization_makes_an_order_woocommerce_moved_to_the_card_option_a_kortalan_order_again(): void {
		$order = new WC_Order( 1005, 'straumur' );
		WC_Straumur_Return_Guard::remember_session( $order, 'kortalan-session-1005', 'straumur_kortalan' );
		$this->orders[1005] = $order;

		$payload                   = $this->event( array( 'merchantReference' => '1005' ) );
		$payload['additionalData'] = array(
			'eventType'     => 'Authorization',
			'paymentMethod' => 'KOR',
		);

		$this->send( $payload );

		$this->assertTrue( $order->paid );
		$this->assertSame( 'straumur_kortalan', $order->get_payment_method() );
	}

	public function test_kortalan_chosen_on_the_payment_page_leaves_the_order_on_the_card_option(): void {
		$order = new WC_Order( 1006, 'straumur' );
		WC_Straumur_Return_Guard::remember_session( $order, 'card-session-1006', 'straumur' );
		$this->orders[1006] = $order;

		$payload                   = $this->event( array( 'merchantReference' => '1006' ) );
		$payload['additionalData'] = array(
			'eventType'     => 'Authorization',
			'paymentMethod' => 'KOR',
		);

		$this->send( $payload );

		$this->assertTrue( $order->paid );
		$this->assertSame( 'straumur', $order->get_payment_method() );
	}

	public function test_kortalan_refund_event_confirms_the_refund_requested_from_the_order(): void {
		$order              = new WC_Order( 1007, 'straumur_kortalan' );
		$this->orders[1007] = $order;
		$order->update_meta_data(
			'_straumur_pending_refunds',
			array( array( 'response_identifier' => 'resp-1', 'amount' => 5020000, 'requested_at' => '2026-11-09 11:00:00' ) )
		);
		$order->update_meta_data( '_straumur_refund_requested', 'yes' );

		// Straumur sends the amount of a Kortalán refund as it books it, which may be negative.
		$payload                   = $this->event(
			array(
				'merchantReference' => '1007',
				'payfacReference'   => 'KOR-REFUND-1',
				'amount'            => '-5020000',
			)
		);
		$payload['additionalData'] = array(
			'eventType'               => 'Refund',
			'paymentMethod'           => 'KOR',
			'paymentMethodType'       => 'Kortalan',
			'originalPayfacReference' => 'PF1007',
		);

		$response = $this->send( $payload );

		$this->assertSame( 200, $this->status_of( $response ) );
		$this->assertArrayNotHasKey( 'ignored', $response->get_data() );
		$this->assertSame( '', $order->get_meta( '_straumur_pending_refunds' ) );
		$this->assertStringContainsString( 'Refund of 50.200 ISK confirmed by Straumur. Reference: KOR-REFUND-1.', implode( "\n", $order->notes ) );
	}

	public function test_numeric_merchant_reference_in_json_is_an_order_id(): void {
		$order              = new WC_Order( 1002 );
		$this->orders[1002] = $order;

		$payload                      = $this->event( array( 'merchantReference' => '1002' ) );
		$payload['merchantReference'] = 1002;

		$this->assertSame( 200, $this->status_of( $this->send( $payload ) ) );
		$this->assertTrue( $order->paid );
	}

	public function test_failed_event_for_a_straumur_order_records_the_failure(): void {
		$order              = new WC_Order( 1003 );
		$this->orders[1003] = $order;

		$payload = $this->event(
			array(
				'merchantReference' => '1003',
				'success'           => 'false',
				'reason'            => 'Refused',
			)
		);

		$response = $this->send( $payload );

		$this->assertSame( 200, $this->status_of( $response ) );
		$this->assertFalse( $order->paid );
		$this->assertSame( 'pending', $order->get_status() );
		$this->assertStringContainsString( 'refused', implode( "\n", $order->notes ) );
		$this->assertNotSame( '', $order->get_meta( '_straumur_last_failure' ) );
	}

	public function test_processing_error_answers_500_so_straumur_retries(): void {
		$order               = new WC_Order( 1004 );
		$order->fail_on_save = new \RuntimeException( 'Deadlock found' );
		$this->orders[1004]  = $order;

		$payload = $this->event(
			array(
				'merchantReference' => '1004',
				'success'           => 'false',
				'reason'            => 'Refused',
			)
		);

		$response = $this->send( $payload );

		$this->assertSame( 500, $this->status_of( $response ) );
		$this->assertSame( 'straumur_processing_error', $response->get_error_code() );
	}

	public function test_type_error_while_processing_answers_500(): void {
		$order             = new WC_Order( 1005 );
		$order->fail_on_save = new \TypeError( 'Unexpected type' );
		$this->orders[1005] = $order;

		$payload = $this->event(
			array(
				'merchantReference' => '1005',
				'success'           => 'false',
			)
		);

		$this->assertSame( 500, $this->status_of( $this->send( $payload ) ) );
	}

	// -----------------------------------------------------------------
	// A customer changes the card on a subscription: the card is saved, nothing is paid.
	// -----------------------------------------------------------------

	public function test_card_change_saves_the_new_card_and_leaves_the_subscription_alone(): void {
		$subscription = $this->subscription( 2001 );
		$old_card     = $this->saved_card( 7, 'TOKEN-OLD-CARD', true );

		$response = $this->send( $this->tokenization( 2001 ) );

		$this->assertSame( 200, $this->status_of( $response ) );
		$this->assertArrayNotHasKey( 'ignored', $response->get_data() );

		$cards = WC_Payment_Tokens::get_customer_tokens( 7, 'straumur' );
		$this->assertCount( 2, $cards );
		$new_card = end( $cards );
		$this->assertSame( 'TOKEN-NEW-CARD', $new_card->get_token() );
		$this->assertSame( '2222', $new_card->get_last4() );
		$this->assertTrue( $new_card->is_default() );
		$this->assertFalse( $old_card->is_default() );

		$this->assertFalse( $subscription->paid );
		$this->assertSame( 'active', $subscription->get_status() );
		$this->assertCount( 1, $subscription->notes );
		$this->assertStringContainsString( 'card ending in 2222', $subscription->notes[0] );
	}

	public function test_zero_amount_authorization_of_a_card_change_is_not_a_payment(): void {
		$subscription = $this->subscription( 2002 );

		$payload = $this->event(
			array(
				'merchantReference' => '2002',
				'amount'            => '0',
			)
		);

		$response = $this->send( $payload );

		$this->assertSame( 200, $this->status_of( $response ) );
		$this->assertFalse( $subscription->paid );
		$this->assertSame( 'active', $subscription->get_status() );
		$this->assertSame( array(), $subscription->notes );
		$this->assertSame( '', $subscription->get_meta( '_straumur_last_webhook' ) );
	}

	public function test_refused_card_change_keeps_the_old_card(): void {
		$subscription = $this->subscription( 2003 );
		$old_card     = $this->saved_card( 7, 'TOKEN-OLD-CARD', true );

		$payload = $this->event(
			array(
				'merchantReference' => '2003',
				'amount'            => '0',
				'success'           => 'false',
				'reason'            => 'Refused',
			)
		);

		$response = $this->send( $payload );

		$this->assertSame( 200, $this->status_of( $response ) );
		$this->assertSame( 'active', $subscription->get_status() );
		$this->assertCount( 1, WC_Payment_Tokens::get_customer_tokens( 7, 'straumur' ) );
		$this->assertTrue( $old_card->is_default() );
		$this->assertStringContainsString( 'refused: Refused', $subscription->notes[0] );
		$this->assertSame( '', $subscription->get_meta( '_straumur_last_failure' ) );
	}

	public function test_event_from_another_session_does_not_touch_a_subscription(): void {
		// A payment from another channel whose reference happens to equal the subscription's ID.
		$subscription = $this->subscription( 2004 );

		$payload = $this->tokenization( 2004, array( 'checkoutReference' => 'deadbeef-0000-4000-8000-000000000009' ) );

		$this->assert_ignored( $this->send( $payload ) );
		$this->assertSame( array(), WC_Payment_Tokens::get_customer_tokens( 7, 'straumur' ) );
		$this->assertSame( array(), $subscription->notes );
		$this->assertSame( 0, $subscription->saves );
		$this->assertStringContainsString( 'Ignored webhook (not_the_card_change_session)', $this->logger->text() );
	}

	public function test_event_for_a_subscription_without_a_card_change_is_ignored(): void {
		$subscription = $this->subscription( 2005, '' );

		$this->assert_ignored( $this->send( $this->tokenization( 2005 ) ) );
		$this->assertSame( array(), WC_Payment_Tokens::get_customer_tokens( 7, 'straumur' ) );
		$this->assertSame( array(), $subscription->notes );
	}

	public function test_card_change_delivered_twice_saves_one_card(): void {
		$subscription = $this->subscription( 2006 );

		$this->send( $this->tokenization( 2006 ) );
		$response = $this->send( $this->tokenization( 2006 ) );

		$this->assertSame( 200, $this->status_of( $response ) );
		$this->assertCount( 1, WC_Payment_Tokens::get_customer_tokens( 7, 'straumur' ) );
		$this->assertCount( 1, $subscription->notes );
	}

	public function test_card_change_is_kept_when_a_second_one_was_started_before_its_webhook(): void {
		$subscription = $this->subscription( 2008 );
		// The customer clicked Change payment again: a newer session is now the stored one.
		$subscription->update_meta_data( '_straumur_checkout_reference', 'c0ffee00-0000-4000-8000-000000000002' );
		\Straumur\Payments\WC_Straumur_Return_Guard::remember_card_change( $subscription, 'c0ffee00-0000-4000-8000-000000000002' );

		$response = $this->send( $this->tokenization( 2008 ) );

		$this->assertSame( 200, $this->status_of( $response ) );
		$this->assertArrayNotHasKey( 'ignored', $response->get_data() );
		$this->assertCount( 1, WC_Payment_Tokens::get_customer_tokens( 7, 'straumur' ) );
	}

	public function test_late_webhook_of_an_earlier_card_change_does_not_replace_the_later_card(): void {
		$subscription = $this->subscription( 2014 );
		$subscription->update_meta_data( '_straumur_checkout_reference', 'c0ffee00-0000-4000-8000-000000000002' );
		\Straumur\Payments\WC_Straumur_Return_Guard::remember_card_change( $subscription, 'c0ffee00-0000-4000-8000-000000000002' );

		// The second card change arrives first.
		$later                               = $this->tokenization( 2014, array( 'checkoutReference' => 'c0ffee00-0000-4000-8000-000000000002' ) );
		$later['payfacReference']            = 'PF-LATER';
		$later['additionalData']['token']    = 'TOKEN-LATER-CARD';
		$later['additionalData']['cardSummary'] = '3333';
		$this->assertSame( 200, $this->status_of( $this->send( $this->event( $later ) ) ) );

		// Then the retried webhook of the first.
		$response = $this->send( $this->tokenization( 2014 ) );

		$this->assertSame( 200, $this->status_of( $response ) );
		$cards = WC_Payment_Tokens::get_customer_tokens( 7, 'straumur' );
		$this->assertCount( 1, $cards );
		$this->assertSame( 'TOKEN-LATER-CARD', end( $cards )->get_token() );
		$this->assertCount( 1, $subscription->notes );
	}

	public function test_subscription_renewed_by_hand_becomes_automatic_when_the_card_arrives(): void {
		$subscription         = $this->subscription( 2015 );
		$subscription->manual = true;

		$this->send( $this->tokenization( 2015 ) );

		$this->assertFalse( $subscription->manual );
	}

	public function test_refused_card_leaves_a_subscription_renewed_by_hand(): void {
		$subscription         = $this->subscription( 2016 );
		$subscription->manual = true;

		$this->send( $this->tokenization( 2016, array( 'success' => 'false', 'reason' => 'Refused' ) ) );

		$this->assertTrue( $subscription->manual );
	}

	public function test_saving_a_card_again_without_an_expiry_keeps_the_saved_one(): void {
		$this->subscription( 2017 );
		$card = $this->saved_card( 7, 'TOKEN-NEW-CARD', false );
		$card->set_last4( '2222' );
		$card->set_expiry_month( '01' );
		$card->set_expiry_year( '2029' );
		$card->save();

		$this->send( $this->tokenization( 2017, array( 'reason' => '' ) ) );

		$this->assertSame( '01', $card->get_expiry_month() );
		$this->assertSame( '2029', $card->get_expiry_year() );
		$this->assertTrue( $card->is_default() );
	}

	public function test_session_inherited_from_an_order_is_not_a_card_change(): void {
		// Before 2.3.0 a subscription inherited the checkout reference of its first order.
		$subscription = $this->subscription( 2009, '' );
		$subscription->update_meta_data( '_straumur_checkout_reference', 'c0ffee00-0000-4000-8000-000000000001' );

		$this->assert_ignored( $this->send( $this->tokenization( 2009 ) ) );
		$this->assertSame( array(), WC_Payment_Tokens::get_customer_tokens( 7, 'straumur' ) );
	}

	public function test_subscription_paid_another_way_moves_to_straumur_when_the_card_arrives(): void {
		\WC_Subscriptions_Change_Payment_Gateway::$updates = array();
		$subscription                                      = $this->subscription( 2010, 'c0ffee00-0000-4000-8000-000000000001', 'other_gateway' );

		$response = $this->send( $this->tokenization( 2010 ) );

		$this->assertSame( 200, $this->status_of( $response ) );
		$this->assertArrayNotHasKey( 'ignored', $response->get_data() );
		$this->assertCount( 1, WC_Payment_Tokens::get_customer_tokens( 7, 'straumur' ) );
		$this->assertSame( array( 2010 => 'straumur' ), \WC_Subscriptions_Change_Payment_Gateway::$updates );
		$this->assertSame( 'straumur', $subscription->get_payment_method() );
		$this->assertSame( 'active', $subscription->get_status() );
	}

	public function test_refused_card_leaves_a_subscription_on_its_other_payment_method(): void {
		\WC_Subscriptions_Change_Payment_Gateway::$updates = array();
		$subscription                                      = $this->subscription( 2011, 'c0ffee00-0000-4000-8000-000000000001', 'other_gateway' );

		$payload = $this->tokenization( 2011, array( 'success' => 'false', 'reason' => 'Refused' ) );

		$this->assertSame( 200, $this->status_of( $this->send( $payload ) ) );
		$this->assertSame( array(), \WC_Subscriptions_Change_Payment_Gateway::$updates );
		$this->assertSame( 'other_gateway', $subscription->get_payment_method() );
		$this->assertSame( array(), WC_Payment_Tokens::get_customer_tokens( 7, 'straumur' ) );
	}

	public function test_event_for_a_subscription_paid_another_way_without_a_card_change_is_ignored(): void {
		$subscription = $this->subscription( 2012, '', 'other_gateway' );

		$this->assert_ignored( $this->send( $this->tokenization( 2012 ) ) );
		$this->assertSame( array(), WC_Payment_Tokens::get_customer_tokens( 7, 'straumur' ) );
		$this->assertSame( 'other_gateway', $subscription->get_payment_method() );
		$this->assertStringContainsString( 'Ignored webhook (other_payment_method)', $this->logger->text() );
	}

	public function test_saving_a_reissued_card_again_updates_its_expiry(): void {
		$this->subscription( 2013 );
		$card = $this->saved_card( 7, 'TOKEN-NEW-CARD', false );
		$card->set_expiry_month( '01' );
		$card->set_expiry_year( '2026' );
		$card->save();

		$this->send( $this->tokenization( 2013 ) );

		$this->assertCount( 1, WC_Payment_Tokens::get_customer_tokens( 7, 'straumur' ) );
		$this->assertSame( '03', $card->get_expiry_month() );
		$this->assertSame( '2030', $card->get_expiry_year() );
		$this->assertTrue( $card->is_default() );
	}

	public function test_card_change_log_holds_no_token(): void {
		$this->subscription( 2007 );

		$this->send( $this->tokenization( 2007 ) );

		$this->assertStringNotContainsString( 'TOKEN-NEW-CARD', $this->logger->text() );
		// Not a part of it either, nor the card's last digits.
		$this->assertStringNotContainsString( 'TOKE', $this->logger->text() );
		$this->assertStringNotContainsString( '2222', $this->logger->text() );
	}

	// -----------------------------------------------------------------
	// Saving a card with an order (first purchase, or a renewal paid by hand).
	// -----------------------------------------------------------------

	public function test_card_saved_with_an_order_becomes_the_default(): void {
		$order              = new WC_Order( 3001 );
		$order->user_id     = 7;
		$this->orders[3001] = $order;
		$old_card           = $this->saved_card( 7, 'TOKEN-OLD-CARD', true );

		$response = $this->send( $this->tokenization( 3001, array( 'amount' => '2900' ) ) );

		$this->assertSame( 200, $this->status_of( $response ) );
		$cards = WC_Payment_Tokens::get_customer_tokens( 7, 'straumur' );
		$this->assertCount( 2, $cards );
		$this->assertTrue( end( $cards )->is_default() );
		$this->assertFalse( $old_card->is_default() );
	}

	public function test_saved_card_gets_the_cards_own_expiry_not_the_network_tokens(): void {
		$order              = new WC_Order( 3003 );
		$order->user_id     = 7;
		$this->orders[3003] = $order;

		// As Straumur sends it for a card with a network token: "reason" ends in the token's expiry.
		$this->send(
			$this->tokenization(
				3003,
				array(
					'amount'         => '2900',
					'reason'         => 'A1B2C3:3107:06/2028',
					'additionalData' => array(
						'eventType'           => 'Tokenization',
						'paymentMethod'       => 'MC',
						'cardSummary'         => '7114',
						'cardExpiryDate'      => '09/2029',
						'token'               => 'TOKEN-NEW-CARD',
						'authCode'            => 'A1B2C3',
						'threeDAuthenticated' => 'true',
					),
				)
			)
		);

		$cards = WC_Payment_Tokens::get_customer_tokens( 7, 'straumur' );
		$this->assertCount( 1, $cards );
		$this->assertSame( '09', end( $cards )->get_expiry_month() );
		$this->assertSame( '2029', end( $cards )->get_expiry_year() );
	}

	public function test_card_that_is_already_saved_is_not_saved_twice(): void {
		$order              = new WC_Order( 3002 );
		$order->user_id     = 7;
		$this->orders[3002] = $order;
		$newer_card         = $this->saved_card( 7, 'TOKEN-OTHER-CARD', true );
		$same_card          = $this->saved_card( 7, 'TOKEN-NEW-CARD', false );

		$response = $this->send( $this->tokenization( 3002, array( 'amount' => '2900' ) ) );

		$this->assertSame( 200, $this->status_of( $response ) );
		$this->assertCount( 2, WC_Payment_Tokens::get_customer_tokens( 7, 'straumur' ) );
		$this->assertTrue( $same_card->is_default() );
		$this->assertFalse( $newer_card->is_default() );
	}

	// -----------------------------------------------------------------
	// The saved card belongs to the customer: card changes on two subscriptions.
	// -----------------------------------------------------------------

	private const FIRST_CHANGE  = 'c0ffee00-0000-4000-8000-0000000000a1';
	private const SECOND_CHANGE = 'c0ffee00-0000-4000-8000-0000000000b2';

	/**
	 * A subscription of customer 7 with one card change session started at a known time.
	 */
	private function subscription_with_change( int $id, string $reference, int $started, string $payment_method = 'straumur' ): WC_Order {
		$subscription = $this->subscription( $id, '', $payment_method );
		$subscription->update_meta_data( '_straumur_checkout_reference', $reference );
		\Straumur\Payments\WC_Straumur_Return_Guard::remember_card_change( $subscription, $reference, $started );

		return $subscription;
	}

	/**
	 * The tokenization event of a card change, with its own card.
	 *
	 * @return array<string, mixed>
	 */
	private function card_change_event( int $subscription_id, string $reference, string $token, string $last4 = '2222' ): array {
		$event                                  = $this->tokenization( $subscription_id, array( 'checkoutReference' => $reference ) );
		$event['payfacReference']               = 'PF-' . $token;
		$event['additionalData']['token']       = $token;
		$event['additionalData']['cardSummary'] = $last4;

		return $event;
	}

	/**
	 * An order of customer 7 whose payment page saves the card, started at a known time.
	 */
	private function order_saving_a_card( int $id, int $started ): WC_Order {
		$order          = new WC_Order( $id );
		$order->user_id = 7;
		if ( $started > 0 ) {
			$order->update_meta_data( '_straumur_card_save_started', $started );
		}

		$this->orders[ $id ] = $order;

		return $order;
	}

	/**
	 * The tokenization event of a paid order, with its own card.
	 *
	 * @return array<string, mixed>
	 */
	private function order_card_event( int $order_id, string $token, string $last4 ): array {
		$event                                  = $this->tokenization( $order_id, array( 'amount' => '2900' ) );
		$event['payfacReference']               = 'PF-' . $token;
		$event['additionalData']['token']       = $token;
		$event['additionalData']['cardSummary'] = $last4;

		return $event;
	}

	/**
	 * The token of the customer's default Straumur card.
	 */
	private function default_card_of( int $user_id ): string {
		foreach ( WC_Payment_Tokens::get_customer_tokens( $user_id, 'straumur' ) as $card ) {
			if ( $card->is_default() ) {
				return $card->get_token();
			}
		}

		return '';
	}

	public function test_late_webhook_of_a_card_change_on_another_subscription_does_not_replace_the_later_card(): void {
		$first  = $this->subscription_with_change( 2101, self::FIRST_CHANGE, 1000 );
		$second = $this->subscription_with_change( 2102, self::SECOND_CHANGE, 2000 );

		// The card change the customer started last arrives first.
		$this->assertSame( 200, $this->status_of( $this->send( $this->card_change_event( 2102, self::SECOND_CHANGE, 'TOKEN-SECOND', '4444' ) ) ) );

		// Then the delayed webhook of the earlier one, on the other subscription.
		$response = $this->send( $this->card_change_event( 2101, self::FIRST_CHANGE, 'TOKEN-FIRST', '1111' ) );

		$this->assertSame( 200, $this->status_of( $response ) );
		$this->assertSame( 'TOKEN-SECOND', $this->default_card_of( 7 ) );
		$this->assertCount( 1, WC_Payment_Tokens::get_customer_tokens( 7, 'straumur' ), 'the earlier card is not saved' );
		$this->assertCount( 1, $second->notes );

		// The note on the earlier subscription names the card in use, not the one left unsaved.
		$this->assertCount( 1, $first->notes );
		$this->assertStringContainsString( '4444', $first->notes[0] );
		$this->assertStringNotContainsString( '1111', $first->notes[0] );
		$this->assertSame( 2000, $this->user_meta[7]['_straumur_card_change_applied_started'] );
	}

	public function test_late_card_change_still_moves_its_subscription_to_straumur(): void {
		\WC_Subscriptions_Change_Payment_Gateway::$updates = array();

		// Two subscriptions the customer moves to Straumur, one renewed by hand until now.
		$first         = $this->subscription_with_change( 2111, self::FIRST_CHANGE, 1000, 'other_gateway' );
		$first->manual = true;
		$this->subscription_with_change( 2112, self::SECOND_CHANGE, 2000, 'other_gateway' );

		$this->assertSame( 200, $this->status_of( $this->send( $this->card_change_event( 2112, self::SECOND_CHANGE, 'TOKEN-SECOND', '4444' ) ) ) );
		$response = $this->send( $this->card_change_event( 2111, self::FIRST_CHANGE, 'TOKEN-FIRST', '1111' ) );

		$this->assertSame( 200, $this->status_of( $response ) );
		$this->assertArrayNotHasKey( 'ignored', $response->get_data() );
		$this->assertSame( 'TOKEN-SECOND', $this->default_card_of( 7 ), 'the later card stays' );
		$this->assertSame(
			array(
				2112 => 'straumur',
				2111 => 'straumur',
			),
			\WC_Subscriptions_Change_Payment_Gateway::$updates
		);
		$this->assertSame( 'straumur', $first->get_payment_method() );
		$this->assertFalse( $first->manual, 'it renews automatically from now on' );
		$this->assertSame( self::FIRST_CHANGE, $first->get_meta( '_straumur_card_change_applied' ) );
	}

	public function test_late_card_change_delivered_twice_is_noted_once(): void {
		$first = $this->subscription_with_change( 2113, self::FIRST_CHANGE, 1000 );
		$this->subscription_with_change( 2114, self::SECOND_CHANGE, 2000 );

		$this->send( $this->card_change_event( 2114, self::SECOND_CHANGE, 'TOKEN-SECOND' ) );
		$this->send( $this->card_change_event( 2113, self::FIRST_CHANGE, 'TOKEN-FIRST' ) );
		$this->send( $this->card_change_event( 2113, self::FIRST_CHANGE, 'TOKEN-FIRST' ) );

		$this->assertCount( 1, $first->notes );
		$this->assertSame( 'TOKEN-SECOND', $this->default_card_of( 7 ) );
	}

	// -----------------------------------------------------------------
	// Orders that save a card take their place among the card changes.
	// -----------------------------------------------------------------

	public function test_late_webhook_of_an_order_does_not_replace_the_card_of_a_later_card_change(): void {
		// A renewal paid by hand, then a card change. The webhook of the renewal comes last.
		$order = $this->order_saving_a_card( 3101, 1000 );
		$this->subscription_with_change( 2121, self::SECOND_CHANGE, 2000 );

		$this->assertSame( 200, $this->status_of( $this->send( $this->card_change_event( 2121, self::SECOND_CHANGE, 'TOKEN-SECOND', '4444' ) ) ) );
		$response = $this->send( $this->order_card_event( 3101, 'TOKEN-RENEWAL', '3333' ) );

		$this->assertSame( 200, $this->status_of( $response ) );
		$this->assertSame( 'TOKEN-SECOND', $this->default_card_of( 7 ) );
		$this->assertCount( 1, WC_Payment_Tokens::get_customer_tokens( 7, 'straumur' ), 'the card of the order is not saved' );
		$this->assertSame( 2000, $this->user_meta[7]['_straumur_card_change_applied_started'] );

		// The order says which card was left out and which one is in use.
		$this->assertCount( 1, $order->notes );
		$this->assertStringContainsString( 'was not saved', $order->notes[0] );
		$this->assertStringContainsString( '3333', $order->notes[0] );
		$this->assertStringContainsString( '4444', $order->notes[0] );
	}

	public function test_late_webhook_of_a_card_change_does_not_replace_the_card_saved_with_a_later_order(): void {
		// A card change, then a renewal paid by hand. The webhook of the card change comes last.
		$subscription = $this->subscription_with_change( 2122, self::FIRST_CHANGE, 1000 );
		$this->order_saving_a_card( 3102, 2000 );

		$this->assertSame( 200, $this->status_of( $this->send( $this->order_card_event( 3102, 'TOKEN-RENEWAL', '3333' ) ) ) );
		$this->assertSame( 2000, $this->user_meta[7]['_straumur_card_change_applied_started'] );

		$response = $this->send( $this->card_change_event( 2122, self::FIRST_CHANGE, 'TOKEN-FIRST', '1111' ) );

		$this->assertSame( 200, $this->status_of( $response ) );
		$this->assertSame( 'TOKEN-RENEWAL', $this->default_card_of( 7 ) );
		$this->assertCount( 1, WC_Payment_Tokens::get_customer_tokens( 7, 'straumur' ), 'the earlier card is not saved' );
		$this->assertCount( 1, $subscription->notes );
		$this->assertStringContainsString( '3333', $subscription->notes[0] );
	}

	public function test_card_of_an_order_paid_after_a_card_change_replaces_it(): void {
		$this->subscription_with_change( 2123, self::FIRST_CHANGE, 1000 );
		$order = $this->order_saving_a_card( 3103, 2000 );

		$this->send( $this->card_change_event( 2123, self::FIRST_CHANGE, 'TOKEN-FIRST', '1111' ) );
		$this->send( $this->order_card_event( 3103, 'TOKEN-RENEWAL', '3333' ) );

		$this->assertSame( 'TOKEN-RENEWAL', $this->default_card_of( 7 ) );
		$this->assertSame( 2000, $this->user_meta[7]['_straumur_card_change_applied_started'] );
		$this->assertCount( 1, $order->notes );
		$this->assertStringContainsString( 'has been saved', $order->notes[0] );
	}

	public function test_card_of_an_order_without_a_start_time_is_still_saved(): void {
		// A payment page opened before the update: its order has no start time.
		$this->order_saving_a_card( 3104, 0 );
		$this->user_meta[7]['_straumur_card_change_applied_started'] = 5000;

		$this->assertSame( 200, $this->status_of( $this->send( $this->order_card_event( 3104, 'TOKEN-RENEWAL', '3333' ) ) ) );

		$this->assertSame( 'TOKEN-RENEWAL', $this->default_card_of( 7 ) );
		$this->assertSame( 5000, $this->user_meta[7]['_straumur_card_change_applied_started'], 'the order of card changes is not moved back' );
	}

	public function test_guest_order_is_never_held_back(): void {
		$order          = $this->order_saving_a_card( 3105, 1000 );
		$order->user_id = 0;
		$this->user_meta[0]['_straumur_card_change_applied_started'] = 5000;

		$this->assertSame( 200, $this->status_of( $this->send( $this->order_card_event( 3105, 'TOKEN-RENEWAL', '3333' ) ) ) );

		$this->assertCount( 1, $order->notes );
		$this->assertStringNotContainsString( 'was not saved', $order->notes[0] );
	}

	public function test_card_changes_on_two_subscriptions_arriving_in_order_end_on_the_later_card(): void {
		$this->subscription_with_change( 2103, self::FIRST_CHANGE, 1000 );
		$this->subscription_with_change( 2104, self::SECOND_CHANGE, 2000 );

		$this->assertSame( 200, $this->status_of( $this->send( $this->card_change_event( 2103, self::FIRST_CHANGE, 'TOKEN-FIRST' ) ) ) );
		$this->assertSame( 'TOKEN-FIRST', $this->default_card_of( 7 ) );

		$this->assertSame( 200, $this->status_of( $this->send( $this->card_change_event( 2104, self::SECOND_CHANGE, 'TOKEN-SECOND' ) ) ) );
		$this->assertSame( 'TOKEN-SECOND', $this->default_card_of( 7 ) );
	}

	public function test_late_card_change_of_another_customer_is_not_held_back(): void {
		$this->subscription_with_change( 2105, self::SECOND_CHANGE, 2000 );
		$other          = $this->subscription_with_change( 2106, self::FIRST_CHANGE, 1000 );
		$other->user_id = 8;

		$this->assertSame( 200, $this->status_of( $this->send( $this->card_change_event( 2105, self::SECOND_CHANGE, 'TOKEN-SECOND' ) ) ) );
		$this->assertSame( 200, $this->status_of( $this->send( $this->card_change_event( 2106, self::FIRST_CHANGE, 'TOKEN-OTHER-CUSTOMER' ) ) ) );

		$this->assertSame( 'TOKEN-SECOND', $this->default_card_of( 7 ) );
		$this->assertSame( 'TOKEN-OTHER-CUSTOMER', $this->default_card_of( 8 ) );
	}

	public function test_card_change_without_a_start_time_is_still_saved(): void {
		// A session remembered by an earlier build has no start time.
		$subscription = $this->subscription_with_change( 2107, self::FIRST_CHANGE, 1000 );
		$subscription->delete_meta_data( '_straumur_card_change_started' );
		$this->user_meta[7]['_straumur_card_change_applied_started'] = 5000;

		$this->assertSame( 200, $this->status_of( $this->send( $this->card_change_event( 2107, self::FIRST_CHANGE, 'TOKEN-FIRST' ) ) ) );

		$this->assertSame( 'TOKEN-FIRST', $this->default_card_of( 7 ) );
	}

	// -----------------------------------------------------------------
	// The customer chose another payment method after starting a Straumur card change.
	// -----------------------------------------------------------------

	public function test_card_change_webhook_after_a_move_to_another_method_does_not_move_the_subscription_back(): void {
		\WC_Subscriptions_Change_Payment_Gateway::$updates = array();
		$subscription                                      = $this->subscription( 2110, 'c0ffee00-0000-4000-8000-000000000001', 'other_gateway' );

		// WooCommerce Subscriptions reports the completed change to the other method.
		\Straumur\Payments\WC_Straumur_Return_Guard::forget_card_changes_on_other_method( $subscription, 'other_gateway' );

		$this->assert_ignored( $this->send( $this->tokenization( 2110 ) ) );

		$this->assertSame( array(), WC_Payment_Tokens::get_customer_tokens( 7, 'straumur' ) );
		$this->assertSame( array(), \WC_Subscriptions_Change_Payment_Gateway::$updates );
		$this->assertSame( 'other_gateway', $subscription->get_payment_method() );
		$this->assertSame( array(), $subscription->notes );
	}

	public function test_return_from_a_withdrawn_card_change_is_refused(): void {
		$subscription = $this->subscription( 2111, 'c0ffee00-0000-4000-8000-000000000001', 'other_gateway' );
		\Straumur\Payments\WC_Straumur_Return_Guard::forget_card_changes_on_other_method( $subscription, 'other_gateway' );

		$this->assertSame(
			'',
			\Straumur\Payments\WC_Straumur_Return_Guard::bound_checkout_reference( $subscription, $subscription->get_order_key(), 'c0ffee00-0000-4000-8000-000000000001' )
		);
	}

	public function test_move_to_straumur_keeps_the_card_change_sessions(): void {
		$subscription = $this->subscription( 2112, 'c0ffee00-0000-4000-8000-000000000001', 'other_gateway' );

		\Straumur\Payments\WC_Straumur_Return_Guard::forget_card_changes_on_other_method( $subscription, 'straumur' );

		$this->assertTrue( \Straumur\Payments\WC_Straumur_Return_Guard::is_card_change_reference( $subscription, 'c0ffee00-0000-4000-8000-000000000001' ) );
	}

	public function test_subscription_without_card_changes_is_not_written_when_its_method_changes(): void {
		$subscription = $this->subscription( 2113, '' );
		$saves        = $subscription->saves;

		\Straumur\Payments\WC_Straumur_Return_Guard::forget_card_changes_on_other_method( $subscription, 'other_gateway' );
		\Straumur\Payments\WC_Straumur_Return_Guard::forget_card_changes_on_other_method( 'not a subscription', 'other_gateway' );

		$this->assertSame( $saves, $subscription->saves );
	}

	// -----------------------------------------------------------------
	// Helpers
	// -----------------------------------------------------------------

	/**
	 * A subscription of customer 7 that a card change session was created for.
	 *
	 * @param int    $id                Subscription ID.
	 * @param string $session_reference The session stored on it, '' for none.
	 */
	private function subscription( int $id, string $session_reference = 'c0ffee00-0000-4000-8000-000000000001', string $payment_method = 'straumur' ): WC_Order {
		$subscription          = new WC_Order( $id, $payment_method );
		$subscription->user_id = 7;
		$subscription->update_status( 'active' );
		if ( '' !== $session_reference ) {
			$subscription->update_meta_data( '_straumur_checkout_reference', $session_reference );
			\Straumur\Payments\WC_Straumur_Return_Guard::remember_card_change( $subscription, $session_reference );
		}

		$this->orders[ $id ]    = $subscription;
		$this->subscriptions[] = $id;

		return $subscription;
	}

	/**
	 * A card the customer already has saved.
	 */
	private function saved_card( int $user_id, string $token_value, bool $is_default ): WC_Payment_Token_CC {
		$card = new WC_Payment_Token_CC();
		$card->set_gateway_id( 'straumur' );
		$card->set_token( $token_value );
		$card->set_user_id( $user_id );
		$card->set_default( $is_default );
		$card->save();

		return $card;
	}

	/**
	 * The tokenization event Straumur sends when a payment page saved a card.
	 *
	 * @param int                  $reference Order or subscription ID.
	 * @param array<string, mixed> $overrides Top-level fields to replace.
	 * @return array<string, mixed>
	 */
	private function tokenization( int $reference, array $overrides = array() ): array {
		return $this->event(
			array_merge(
				array(
					'merchantReference' => (string) $reference,
					'amount'            => '0',
					'reason'            => 'x:visa:03/2030',
					'additionalData'    => array(
						'eventType'           => 'Tokenization',
						'paymentMethod'       => 'visa',
						'cardSummary'         => '2222',
						'token'               => 'TOKEN-NEW-CARD',
						'authCode'            => 'A1B2C3',
						'threeDAuthenticated' => 'true',
					),
				),
				$overrides
			)
		);
	}

	/**
	 * A successful card authorization as Straumur sends it.
	 *
	 * @param array<string, mixed> $overrides Top-level fields to replace.
	 * @return array<string, mixed>
	 */
	private function event( array $overrides = array() ): array {
		return array_merge(
			array(
				'checkoutReference' => 'c0ffee00-0000-4000-8000-000000000001',
				'payfacReference'   => 'PF123456789',
				'merchantReference' => '1',
				'amount'            => '1000',
				'currency'          => 'ISK',
				'reason'            => '',
				'success'           => 'true',
				'hmacSignature'     => '',
				'additionalData'    => array(
					'eventType'           => 'Authorization',
					'paymentMethod'       => 'VI',
					'cardNumber'          => '411111******1111',
					'authCode'            => 'A1B2C3',
					'threeDAuthenticated' => 'true',
				),
			),
			$overrides
		);
	}

	/**
	 * Sign the payload the way Straumur's backend does (HmacHelpers.GetHmacSignature): the
	 * signed fields joined with ':', a missing or null field as an empty string, HMAC-SHA256
	 * with the hex key, base64.
	 */
	private function sign( array $payload, string $hex_key = self::HMAC_KEY ): string {
		$fields = array( 'checkoutReference', 'payfacReference', 'merchantReference', 'amount', 'currency', 'reason', 'success' );
		$values = array();
		foreach ( $fields as $field ) {
			$values[] = (string) ( $payload[ $field ] ?? '' );
		}

		return base64_encode( hash_hmac( 'sha256', implode( ':', $values ), (string) hex2bin( $hex_key ), true ) );
	}

	/**
	 * Run the payload through the permission callback and, if it passes, the callback.
	 *
	 * @param array<string, mixed> $payload Webhook body.
	 * @param bool                 $sign    Whether to sign the payload with the shop's key first.
	 * @return WP_REST_Response|WP_Error
	 */
	private function send( array $payload, bool $sign = true ) {
		if ( $sign ) {
			$payload['hmacSignature'] = $this->sign( $payload );
		}

		$request = new WP_REST_Request( 'POST', '/straumur/v1/payment-callback' );
		$request->set_body( (string) json_encode( $payload ) );

		$permission = WC_Straumur_Webhook_Handler::check_webhook_hmac( $request );
		if ( true !== $permission ) {
			return $permission;
		}

		return WC_Straumur_Webhook_Handler::handle_payment_callback( $request );
	}

	/**
	 * @param WP_REST_Response|WP_Error $response
	 */
	private function status_of( $response ): int {
		if ( $response instanceof WP_Error ) {
			return $response->get_error_data()['status'];
		}

		return $response->get_status();
	}

	/**
	 * @param WP_REST_Response|WP_Error $response
	 */
	private function assert_ignored( $response ): void {
		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'message' => 'Ignored: not an order of this shop.',
				'ignored' => true,
			),
			$response->get_data()
		);
	}

	/**
	 * Replace the stored gateway settings. WC_Straumur_Settings caches the option per request.
	 *
	 * @param array<string, mixed> $settings Gateway settings.
	 */
	private function use_settings( array $settings ): void {
		$cache = new \ReflectionProperty( WC_Straumur_Settings::class, 'cached_settings' );
		$cache->setValue( null, array() );

		Functions\when( 'get_option' )->justReturn( $settings );
	}
}
