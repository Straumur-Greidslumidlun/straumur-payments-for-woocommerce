<?php
/**
 * Tests for what the Straumur Kortalán gateway reads from Straumur's answers.
 *
 * @package Straumur\Payments
 */

declare(strict_types=1);

namespace Straumur\Payments\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Straumur\Payments\WC_Straumur_Kortalan;
use Straumur\Payments\WC_Straumur_Settings;
use WC_Order;

/**
 * The option is offered only on an explicit yes, an order is resolved only on a status the
 * plugin knows, and an order the webhook already paid is not paid again.
 */
final class KortalanTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
	}

	protected function tearDown(): void {
		// WC_Straumur_Settings caches the option per request.
		$cache = new \ReflectionProperty( WC_Straumur_Settings::class, 'cached_settings' );
		$cache->setValue( null, array() );

		Monkey\tearDown();
		parent::tearDown();
	}

	// -----------------------------------------------------------------
	// Availability: only an explicit yes shows the option.
	// -----------------------------------------------------------------

	/**
	 * @return array<string, array{mixed, bool}>
	 */
	public static function availability_answers(): array {
		return array(
			'listed'                  => array( array( 'paymentMethods' => array( array( 'type' => 'scheme', 'name' => 'Cards', 'brands' => array( 'visa', 'mc' ) ), array( 'type' => 'kortalan', 'name' => 'Kortalán' ) ) ), true ),
			'listed in another case'  => array( array( 'paymentMethods' => array( array( 'type' => 'Kortalan', 'name' => 'Kortalán' ) ) ), true ),
			'not listed'              => array( array( 'paymentMethods' => array( array( 'type' => 'scheme', 'name' => 'Cards' ), array( 'type' => 'applepay', 'name' => 'Apple Pay' ) ) ), false ),
			'empty list'              => array( array( 'paymentMethods' => array() ), false ),
			'list is not a list'      => array( array( 'paymentMethods' => 'kortalan' ), false ),
			'only a longer type'      => array( array( 'paymentMethods' => array( array( 'type' => 'kortalanpos', 'name' => 'Kortalán' ) ) ), false ),
			'only the name matches'   => array( array( 'paymentMethods' => array( array( 'type' => 'scheme', 'name' => 'kortalan' ) ) ), false ),
			'entry is a bare string'  => array( array( 'paymentMethods' => array( 'kortalan' ) ), false ),
			'type is not a string'    => array( array( 'paymentMethods' => array( array( 'type' => true ) ) ), false ),
			'field missing'           => array( array( 'responseIdentifier' => 'abc' ), false ),
			'no answer from Straumur' => array( false, false ),
		);
	}

	/**
	 * @param mixed $response
	 */
	#[DataProvider( 'availability_answers' )]
	public function test_only_a_store_that_lists_kortalan_makes_it_available( $response, bool $expected ): void {
		$this->assertSame( $expected, WC_Straumur_Kortalan::is_available_answer( $response ) );
	}

	public function test_without_a_terminal_it_is_never_available_and_straumur_is_not_asked(): void {
		Functions\when( 'get_option' )->justReturn( array() );

		// No get_transient() stub: reaching the cache or the API would fail the test.
		$this->assertFalse( WC_Straumur_Kortalan::is_available( 1490000, 'ISK' ) );
	}

	public function test_without_an_amount_to_pay_it_is_never_available_and_straumur_is_not_asked(): void {
		Functions\when( 'get_option' )->justReturn( array( 'terminal_identifier' => 'abc123', 'test_mode' => 'yes' ) );

		// No get_transient() stub here either.
		$this->assertFalse( WC_Straumur_Kortalan::is_available( 0, 'ISK' ) );
		$this->assertFalse( WC_Straumur_Kortalan::is_available( 1490000, '' ) );
	}

	public function test_a_cached_answer_is_used_without_asking_straumur(): void {
		Functions\when( 'get_option' )->justReturn( array( 'terminal_identifier' => 'abc123', 'test_mode' => 'yes' ) );
		Functions\when( 'get_transient' )->justReturn( 'yes' );

		$this->assertTrue( WC_Straumur_Kortalan::is_available( 1490000, 'ISK' ) );
	}

	public function test_cache_key_differs_by_mode(): void {
		Functions\when( 'get_option' )->justReturn( array( 'terminal_identifier' => 'abc123', 'test_mode' => 'yes' ) );
		$test_key = WC_Straumur_Kortalan::availability_cache_key( 1490000, 'ISK' );

		$cache = new \ReflectionProperty( WC_Straumur_Settings::class, 'cached_settings' );
		$cache->setValue( null, array() );
		Functions\when( 'get_option' )->justReturn( array( 'terminal_identifier' => 'abc123', 'test_mode' => 'no' ) );

		$this->assertNotSame( $test_key, WC_Straumur_Kortalan::availability_cache_key( 1490000, 'ISK' ) );
		// Transient names are limited to 172 characters.
		$this->assertLessThan( 172, strlen( $test_key ) );
	}

	// -----------------------------------------------------------------
	// Terminal: Kortalán's own when set, otherwise the card terminal.
	// -----------------------------------------------------------------

	/**
	 * Stub the two settings options separately.
	 *
	 * @param array $main     Straumur Payments settings.
	 * @param array $kortalan Straumur Kortalán settings.
	 */
	private function stub_settings( array $main, array $kortalan ): void {
		Functions\when( 'get_option' )->alias(
			static function ( $name ) use ( $main, $kortalan ) {
				return WC_Straumur_Settings::KORTALAN_OPTION_KEY === $name ? $kortalan : $main;
			}
		);
	}

	public function test_kortalan_uses_the_card_terminal_when_it_has_none_of_its_own(): void {
		$this->stub_settings( array( 'terminal_identifier' => 'card111' ), array( 'enabled' => 'yes' ) );

		$this->assertSame( 'card111', WC_Straumur_Settings::get_kortalan_terminal_identifier() );
	}

	public function test_kortalan_uses_its_own_terminal_when_one_is_set(): void {
		$this->stub_settings( array( 'terminal_identifier' => 'card111' ), array( 'inherit_terminal' => 'no', 'terminal_identifier' => ' kor222 ' ) );

		$this->assertSame( 'kor222', WC_Straumur_Settings::get_kortalan_terminal_identifier() );
	}

	public function test_a_blank_kortalan_terminal_falls_back_to_the_card_terminal(): void {
		$this->stub_settings( array( 'terminal_identifier' => 'card111' ), array( 'inherit_terminal' => 'no', 'terminal_identifier' => '   ' ) );

		$this->assertSame( 'card111', WC_Straumur_Settings::get_kortalan_terminal_identifier() );
	}

	public function test_a_kortalan_terminal_is_ignored_while_the_card_terminal_box_is_ticked(): void {
		$this->stub_settings( array( 'terminal_identifier' => 'card111' ), array( 'inherit_terminal' => 'yes', 'terminal_identifier' => 'kor222' ) );

		$this->assertSame( 'card111', WC_Straumur_Settings::get_kortalan_terminal_identifier() );
	}

	public function test_availability_is_cached_per_kortalan_terminal(): void {
		$this->stub_settings( array( 'terminal_identifier' => 'card111' ), array() );
		$on_card_terminal = WC_Straumur_Kortalan::availability_cache_key( 1490000, 'ISK' );

		$this->stub_settings( array( 'terminal_identifier' => 'card111' ), array( 'inherit_terminal' => 'no', 'terminal_identifier' => 'kor222' ) );

		$this->assertNotSame( $on_card_terminal, WC_Straumur_Kortalan::availability_cache_key( 1490000, 'ISK' ) );
	}

	public function test_availability_is_cached_per_amount_and_currency(): void {
		$this->stub_settings( array( 'terminal_identifier' => 'card111' ), array() );
		$key = WC_Straumur_Kortalan::availability_cache_key( 1490000, 'ISK' );

		$this->assertSame( $key, WC_Straumur_Kortalan::availability_cache_key( 1490000, 'isk' ) );
		$this->assertNotSame( $key, WC_Straumur_Kortalan::availability_cache_key( 1500000, 'ISK' ) );
		$this->assertNotSame( $key, WC_Straumur_Kortalan::availability_cache_key( 1490000, 'EUR' ) );
	}

	public function test_forgetting_availability_makes_every_cached_answer_unreachable(): void {
		$generation = 4;
		Functions\when( 'get_option' )->alias(
			static function ( $name ) use ( &$generation ) {
				return WC_Straumur_Kortalan::AVAILABILITY_GENERATION_OPTION === $name ? $generation : array( 'terminal_identifier' => 'card111' );
			}
		);
		Functions\when( 'update_option' )->alias(
			static function ( $name, $value ) use ( &$generation ) {
				$generation = $value;
				return true;
			}
		);

		$small = WC_Straumur_Kortalan::availability_cache_key( 500000, 'ISK' );
		$large = WC_Straumur_Kortalan::availability_cache_key( 1490000, 'ISK' );

		WC_Straumur_Kortalan::forget_availability();

		$this->assertSame( 5, $generation );
		$this->assertNotSame( $small, WC_Straumur_Kortalan::availability_cache_key( 500000, 'ISK' ) );
		$this->assertNotSame( $large, WC_Straumur_Kortalan::availability_cache_key( 1490000, 'ISK' ) );
	}

	// -----------------------------------------------------------------
	// Status answers.
	// -----------------------------------------------------------------

	/**
	 * @return array<string, array{mixed, string}>
	 */
	public static function status_answers(): array {
		return array(
			'completed'          => array( array( 'status' => 'Completed', 'payfacReference' => 'PF1' ), WC_Straumur_Kortalan::OUTCOME_PAID ),
			'still open'         => array( array( 'status' => 'New' ), WC_Straumur_Kortalan::OUTCOME_WAITING ),
			'expired'            => array( array( 'status' => 'Expired' ), WC_Straumur_Kortalan::OUTCOME_FAILED ),
			'expired, lower case' => array( array( 'status' => 'expired' ), WC_Straumur_Kortalan::OUTCOME_FAILED ),
			// Straumur has no status for a refusal: the session stays New until it expires.
			'not a Straumur status' => array( array( 'status' => 'Refused' ), WC_Straumur_Kortalan::OUTCOME_UNKNOWN ),
			'status not known'   => array( array( 'status' => 'SomethingNew' ), WC_Straumur_Kortalan::OUTCOME_UNKNOWN ),
			'status missing'     => array( array( 'payfacReference' => 'PF1' ), WC_Straumur_Kortalan::OUTCOME_UNKNOWN ),
			'status not a string' => array( array( 'status' => true ), WC_Straumur_Kortalan::OUTCOME_UNKNOWN ),
			'no answer'          => array( false, WC_Straumur_Kortalan::OUTCOME_UNKNOWN ),
		);
	}

	/**
	 * @param mixed $response
	 */
	#[DataProvider( 'status_answers' )]
	public function test_status_answer_maps_to_an_outcome( $response, string $expected ): void {
		$this->assertSame( $expected, WC_Straumur_Kortalan::outcome( $response ) );
	}

	// -----------------------------------------------------------------
	// Marking an order paid from a status answer.
	// -----------------------------------------------------------------

	public function test_unpaid_order_is_marked_paid_with_a_kortalan_note(): void {
		Functions\when( 'get_option' )->justReturn( array() );
		$order = new WC_Order( 2001, WC_Straumur_Settings::KORTALAN_GATEWAY_ID );

		$this->assertTrue( WC_Straumur_Kortalan::record_paid( $order, 'PF777' ) );

		$this->assertTrue( $order->paid );
		$this->assertSame( 'PF777', $order->get_meta( '_straumur_payfac_reference' ) );
		$this->assertSame(
			array( 'Straumur confirmed the Straumur Kortalán payment. Reference: PF777.' ),
			$order->notes
		);
	}

	public function test_order_woocommerce_moved_to_the_card_option_is_a_kortalan_order_again_when_paid(): void {
		Functions\when( 'get_option' )->justReturn( array() );
		$order = new WC_Order( 2003, WC_Straumur_Settings::GATEWAY_ID );

		$this->assertTrue( WC_Straumur_Kortalan::record_paid( $order, 'PF779' ) );

		$this->assertSame( WC_Straumur_Settings::KORTALAN_GATEWAY_ID, $order->get_payment_method() );
		$this->assertSame( 'Straumur Kortalán', $order->payment_method_title );
	}

	public function test_order_the_webhook_already_paid_gets_no_second_note(): void {
		$order = new WC_Order( 2002, WC_Straumur_Settings::KORTALAN_GATEWAY_ID );
		$order->payment_complete();

		$this->assertFalse( WC_Straumur_Kortalan::record_paid( $order, 'PF778' ) );

		$this->assertSame( array(), $order->notes );
		$this->assertSame( 'PF778', $order->get_meta( '_straumur_payfac_reference' ) );
	}

	// -----------------------------------------------------------------
	// Refunds: once, in full, and only what Straumur accepted is recorded.
	// -----------------------------------------------------------------

	public function test_full_refund_is_sent_and_recorded_as_awaiting_confirmation(): void {
		$this->stub_refund_functions();
		$order = $this->paid_order( 3001, 50200.0 );
		$api   = $this->refund_api( array( 'responseIdentifier' => 'resp-1', 'status' => 'Received' ) );

		$this->assertTrue( WC_Straumur_Kortalan::refund( $order, 50200.0, 'Returned', $api ) );

		$this->assertSame( array( array( '3001', 'PF3001', 5020000, 'ISK' ) ), $api->calls );
		$pending = $order->get_meta( '_straumur_pending_refunds' );
		$this->assertCount( 1, $pending );
		$this->assertSame( 'resp-1', $pending[0]['response_identifier'] );
		$this->assertSame( 5020000, $pending[0]['amount'] );
		$this->assertSame( 'yes', $order->get_meta( '_straumur_refund_requested' ) );
		$this->assertCount( 1, $order->notes );
		$this->assertStringContainsString( 'Reference: resp-1. Awaiting confirmation. Reason: Returned', $order->notes[0] );
		$this->assertSame( 1, $order->saves );
	}

	public function test_refund_without_an_amount_is_of_the_whole_order(): void {
		$this->stub_refund_functions();
		$order = $this->paid_order( 3002, 50010.0 );
		$api   = $this->refund_api( array( 'responseIdentifier' => 'resp-2' ) );

		$this->assertTrue( WC_Straumur_Kortalan::refund( $order, null, '', $api ) );

		$this->assertSame( 5001000, $api->calls[0][2] );
	}

	public function test_partial_refund_is_refused_and_nothing_is_sent(): void {
		$this->stub_refund_functions();
		$order = $this->paid_order( 3003, 50200.0 );
		$api   = $this->refund_api( array( 'responseIdentifier' => 'resp-3' ) );

		$result = WC_Straumur_Kortalan::refund( $order, 100.0, '', $api );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'full_refund_only', $result->get_error_code() );
		$this->assertStringContainsString( 'only be refunded in full', $result->get_error_message() );
		$this->assertSame( array(), $api->calls );
		$this->assert_order_unchanged_by_refund( $order );
	}

	public function test_second_refund_is_refused_while_the_first_awaits_confirmation(): void {
		$this->stub_refund_functions();
		$order = $this->paid_order( 3004, 50200.0 );
		$api   = $this->refund_api( array( 'responseIdentifier' => 'resp-4' ) );
		$this->assertTrue( WC_Straumur_Kortalan::refund( $order, 50200.0, '', $api ) );

		$result = WC_Straumur_Kortalan::refund( $order, 50200.0, '', $api );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'duplicate_refund', $result->get_error_code() );
		$this->assertCount( 1, $api->calls );
		$this->assertCount( 1, $order->notes );
	}

	public function test_refund_request_older_than_a_day_no_longer_blocks_a_new_one(): void {
		$this->stub_refund_functions();
		$order = $this->paid_order( 3005, 50200.0 );
		$order->update_meta_data(
			'_straumur_pending_refunds',
			array( array( 'response_identifier' => 'old', 'amount' => 5020000, 'requested_at' => gmdate( 'Y-m-d H:i:s', time() - 25 * 3600 ) ) )
		);
		$api = $this->refund_api( array( 'responseIdentifier' => 'resp-5' ) );

		$this->assertTrue( WC_Straumur_Kortalan::refund( $order, 50200.0, '', $api ) );
		$this->assertSame( 'resp-5', $order->get_meta( '_straumur_pending_refunds' )[0]['response_identifier'] );
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function refused_refunds(): array {
		return array(
			'not the whole payment'     => array( '2049', 'only be refunded in full' ),
			'already refunded'          => array( '2018', 'already been refunded' ),
			'no Kortalán transaction'   => array( '2020', 'cannot be refunded yet' ),
			'another error'             => array( '2014', 'Failed to send refund request' ),
			'no answer from Straumur'   => array( '', 'Failed to send refund request' ),
		);
	}

	#[DataProvider( 'refused_refunds' )]
	public function test_refund_straumur_refuses_leaves_the_order_as_it_was( string $error_code, string $expected ): void {
		$this->stub_refund_functions();
		$order = $this->paid_order( 3006, 50200.0 );
		$api   = $this->refund_api( false, $error_code );

		$result = WC_Straumur_Kortalan::refund( $order, 50200.0, '', $api );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'api_error', $result->get_error_code() );
		$this->assertStringContainsString( $expected, $result->get_error_message() );
		$this->assertCount( 1, $api->calls );
		$this->assert_order_unchanged_by_refund( $order );
	}

	public function test_answer_without_a_response_identifier_is_not_an_accepted_refund(): void {
		$this->stub_refund_functions();
		$order = $this->paid_order( 3007, 50200.0 );

		$result = WC_Straumur_Kortalan::refund( $order, 50200.0, '', $this->refund_api( array( 'status' => 'Received' ) ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assert_order_unchanged_by_refund( $order );
	}

	public function test_order_of_the_card_option_is_not_refunded_as_kortalan(): void {
		$this->stub_refund_functions();
		$order        = new WC_Order( 3008, WC_Straumur_Settings::GATEWAY_ID );
		$order->total = 50200.0;
		$order->update_meta_data( '_straumur_payfac_reference', 'PF3008' );
		$api = $this->refund_api( array( 'responseIdentifier' => 'resp-8' ) );

		$result = WC_Straumur_Kortalan::refund( $order, 50200.0, '', $api );

		$this->assertSame( 'invalid_payment_method', $result->get_error_code() );
		$this->assertSame( array(), $api->calls );
	}

	public function test_order_without_a_straumur_reference_is_not_refunded(): void {
		$this->stub_refund_functions();
		$order        = new WC_Order( 3009, WC_Straumur_Settings::KORTALAN_GATEWAY_ID );
		$order->total = 50200.0;
		$api          = $this->refund_api( array( 'responseIdentifier' => 'resp-9' ) );

		$result = WC_Straumur_Kortalan::refund( $order, 50200.0, '', $api );

		$this->assertSame( 'missing_reference', $result->get_error_code() );
		$this->assertSame( array(), $api->calls );
	}

	public function test_refund_already_in_flight_for_the_order_is_not_sent_twice(): void {
		$this->stub_refund_functions( true );
		$order = $this->paid_order( 3010, 50200.0 );
		$api   = $this->refund_api( array( 'responseIdentifier' => 'resp-10' ) );

		$result = WC_Straumur_Kortalan::refund( $order, 50200.0, '', $api );

		$this->assertSame( 'refund_in_progress', $result->get_error_code() );
		$this->assertSame( array(), $api->calls );
	}

	/**
	 * A paid Straumur Kortalán order with its Straumur reference.
	 */
	private function paid_order( int $id, float $total ): WC_Order {
		$order        = new WC_Order( $id, WC_Straumur_Settings::KORTALAN_GATEWAY_ID );
		$order->total = $total;
		$order->update_meta_data( '_straumur_payfac_reference', 'PF' . $id );

		return $order;
	}

	/**
	 * Stands in for WC_Straumur_API: records the refund calls and gives a fixed answer.
	 *
	 * @param array<string, mixed>|false $answer     What refund() returns.
	 * @param string                     $error_code What get_last_error_code() returns.
	 */
	private function refund_api( $answer, string $error_code = '' ): object {
		return new class( $answer, $error_code ) {
			/** @var array<int, array<int, mixed>> */
			public $calls = array();
			/** @var mixed */
			private $answer;
			/** @var string */
			private $error_code;

			public function __construct( $answer, string $error_code ) {
				$this->answer     = $answer;
				$this->error_code = $error_code;
			}

			public function refund( string $reference, string $payfac_reference, int $amount, string $currency ) {
				$this->calls[] = array( $reference, $payfac_reference, $amount, $currency );
				return $this->answer;
			}

			public function get_last_error_code(): string {
				return $this->error_code;
			}
		};
	}

	/**
	 * @param bool $locked Whether another refund request for the order is running right now.
	 */
	private function stub_refund_functions( bool $locked = false ): void {
		if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
			define( 'HOUR_IN_SECONDS', 3600 );
		}

		Functions\stubs(
			array(
				'get_transient'       => $locked,
				'set_transient'       => true,
				'delete_transient'    => true,
				'sanitize_text_field' => static function ( $value ) {
					return trim( (string) $value );
				},
				'current_time'        => static function () {
					return gmdate( 'Y-m-d H:i:s' );
				},
				'get_gmt_from_date'   => static function ( $date, $format ) {
					return (string) strtotime( $date . ' UTC' );
				},
				'wc_price'            => static function ( $amount ) {
					return number_format( (float) $amount, 0, ',', '.' ) . ' kr.';
				},
				'wc_get_logger'       => static function () {
					return new \Test_Logger();
				},
			)
		);
	}

	private function assert_order_unchanged_by_refund( WC_Order $order ): void {
		$this->assertSame( '', $order->get_meta( '_straumur_pending_refunds' ) );
		$this->assertSame( '', $order->get_meta( '_straumur_refund_requested' ) );
		$this->assertSame( array(), $order->notes );
		$this->assertSame( 0, $order->saves );
	}

	// -----------------------------------------------------------------
	// What the shopper is told when the payment cannot be started.
	// -----------------------------------------------------------------

	public function test_shopper_is_asked_to_pick_another_method_when_the_amount_is_not_financed(): void {
		$message = WC_Straumur_Kortalan::start_error_message( WC_Straumur_Kortalan::ERROR_NOT_AVAILABLE );

		$this->assertStringContainsString( 'not available for this order amount', $message );
		$this->assertStringContainsString( 'choose another payment method', $message );
	}

	public function test_every_start_error_asks_for_another_payment_method(): void {
		foreach ( array( '', '2040', '2011', '2043', '9999' ) as $code ) {
			$this->assertStringContainsString( 'another payment method', WC_Straumur_Kortalan::start_error_message( $code ) );
		}
	}

	public function test_both_gateway_ids_are_this_plugins(): void {
		$this->assertTrue( WC_Straumur_Settings::is_straumur_gateway( 'straumur' ) );
		$this->assertTrue( WC_Straumur_Settings::is_straumur_gateway( 'straumur_kortalan' ) );
		$this->assertFalse( WC_Straumur_Settings::is_straumur_gateway( 'bacs' ) );
		$this->assertFalse( WC_Straumur_Settings::is_straumur_gateway( '' ) );
	}
}
