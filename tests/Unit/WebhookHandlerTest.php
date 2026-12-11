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

		$this->orders       = array();
		$this->transients   = array();
		$this->stored_since = array();
		$this->order_reads  = array();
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
	// Helpers
	// -----------------------------------------------------------------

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
