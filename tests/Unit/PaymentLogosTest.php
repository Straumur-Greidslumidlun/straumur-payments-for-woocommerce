<?php
/**
 * Tests for the checkout logos that follow what Straumur has enabled for the store.
 *
 * @package Straumur\Payments
 */

declare(strict_types=1);

namespace Straumur\Payments\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Straumur\Payments\WC_Straumur_Payment_Logos;
use Straumur\Payments\WC_Straumur_Settings;

/**
 * The checkout reads a stored answer and never asks Straumur itself, an answer that does not
 * arrive leaves the last one in place, and the merchant can hide a logo but not add one.
 */
final class PaymentLogosTest extends TestCase {

	/**
	 * Options as WordPress would hold them.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = array();

	/**
	 * Transients as WordPress would hold them.
	 *
	 * @var array<string, mixed>
	 */
	private array $transients = array();

	/**
	 * Arguments of every background refresh that was queued.
	 *
	 * @var array<int, array>
	 */
	private array $queued = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		if ( ! defined( 'STRAUMUR_PAYMENTS_PLUGIN_URL' ) ) {
			define( 'STRAUMUR_PAYMENTS_PLUGIN_URL', 'https://shop.test/wp-content/plugins/straumur/' );
		}

		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();

		$this->options    = array(
			'woocommerce_straumur_settings' => array(
				'terminal_identifier' => 'abc123',
				'test_mode'           => 'no',
			),
		);
		$this->transients = array();
		$this->queued     = array();

		Functions\when( 'get_woocommerce_currency' )->justReturn( 'ISK' );
		Functions\when( 'get_option' )->alias(
			function ( $name, $fallback = false ) {
				return $this->options[ $name ] ?? $fallback;
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) {
				$this->options[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'get_transient' )->alias(
			function ( $name ) {
				return $this->transients[ $name ] ?? false;
			}
		);
		Functions\when( 'set_transient' )->alias(
			function ( $name, $value ) {
				$this->transients[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'as_enqueue_async_action' )->alias(
			function ( $hook, $args = array(), $group = '' ) {
				$this->queued[] = array( $hook, $args, $group );
				return 1;
			}
		);
	}

	protected function tearDown(): void {
		WC_Straumur_Settings::forget_cached_settings();

		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Something that answers like WC_Straumur_API::get_payment_methods() and records the calls.
	 *
	 * @param mixed $answer What Straumur answers.
	 */
	private function api( $answer ): object {
		return new class( $answer ) {
			/** @var mixed */
			private $answer;

			/** @var array<int, array> */
			public array $calls = array();

			/**
			 * @param mixed $answer What Straumur answers.
			 */
			public function __construct( $answer ) {
				$this->answer = $answer;
			}

			/**
			 * @return mixed
			 */
			public function get_payment_methods( string $terminal, int $amount, string $currency, int $timeout = 0 ) {
				$this->calls[] = array( $terminal, $amount, $currency, $timeout );
				return $this->answer;
			}
		};
	}

	/**
	 * Store an answer the way refresh() does, for the terminal and mode in the settings.
	 *
	 * @param array<int, string> $logos Logo keys.
	 */
	private function store( array $logos, string $currency = 'ISK' ): void {
		WC_Straumur_Payment_Logos::refresh(
			$currency,
			$this->api( array( 'paymentMethods' => array( array( 'type' => 'scheme', 'brands' => $logos ) ) ) )
		);
	}

	/**
	 * Make every stored answer older than a day.
	 */
	private function age_stored_answers(): void {
		foreach ( array_keys( $this->options[ WC_Straumur_Payment_Logos::OPTION ]['currencies'] ) as $currency ) {
			$this->options[ WC_Straumur_Payment_Logos::OPTION ]['currencies'][ $currency ]['checked'] = time() - WC_Straumur_Payment_Logos::MAX_AGE - 60;
		}
	}

	// -----------------------------------------------------------------
	// Reading Straumur's answer.
	// -----------------------------------------------------------------

	/**
	 * @return array<string, array{mixed, array<int, string>|null}>
	 */
	public static function answers(): array {
		return array(
			'cards and wallets'             => array(
				array(
					'paymentMethods' => array(
						array( 'type' => 'scheme', 'name' => 'Cards', 'brands' => array( 'visa', 'mc', 'maestro', 'amex', 'diners', 'discover', 'jcb', 'cup' ) ),
						array( 'type' => 'googlepay', 'name' => 'Google Pay', 'brands' => array( 'visa', 'mc' ) ),
						array( 'type' => 'applepay', 'name' => 'Apple Pay', 'brands' => array( 'visa' ) ),
						array( 'type' => 'wechatpay', 'name' => 'WeChat Pay' ),
						array( 'type' => 'alipay', 'name' => 'AliPay' ),
						array( 'type' => 'kortalan', 'name' => 'Kortalán' ),
					),
				),
				array( 'visa', 'mastercard', 'maestro', 'amex', 'diners', 'discover', 'jcb', 'unionpay', 'googlepay', 'applepay', 'wechatpay', 'alipay', 'kortalan' ),
			),
			'a wallet adds no card logos'   => array(
				array( 'paymentMethods' => array( array( 'type' => 'applepay', 'brands' => array( 'visa', 'mc', 'amex' ) ) ) ),
				array( 'applepay' ),
			),
			'codes in another case'         => array(
				array( 'paymentMethods' => array( array( 'type' => 'Scheme', 'brands' => array( 'VISA', 'Mc' ) ), array( 'type' => 'ApplePay' ) ) ),
				array( 'visa', 'mastercard', 'applepay' ),
			),
			'unknown brands and types'      => array(
				array( 'paymentMethods' => array( array( 'type' => 'scheme', 'brands' => array( 'visa', 'bcmc', 7 ) ), array( 'type' => 'klarna' ) ) ),
				array( 'visa' ),
			),
			'cards without brands'          => array(
				array( 'paymentMethods' => array( array( 'type' => 'scheme', 'name' => 'Cards' ) ) ),
				array(),
			),
			'a brand listed twice'          => array(
				array( 'paymentMethods' => array( array( 'type' => 'scheme', 'brands' => array( 'visa', 'visa' ) ) ) ),
				array( 'visa' ),
			),
			'entries that are not objects'  => array(
				array( 'paymentMethods' => array( 'scheme', array( 'type' => true ), array( 'type' => 'applepay' ) ) ),
				array( 'applepay' ),
			),
			'no contract in the currency'   => array( array( 'paymentMethods' => array() ), null ),
			'list is not a list'            => array( array( 'paymentMethods' => 'scheme' ), null ),
			'field missing'                 => array( array( 'responseIdentifier' => 'abc' ), null ),
			'no answer from Straumur'       => array( false, null ),
		);
	}

	/**
	 * @param mixed                   $response
	 * @param array<int, string>|null $expected
	 */
	#[DataProvider( 'answers' )]
	public function test_answer_is_read_into_logos( $response, ?array $expected ): void {
		$this->assertSame( $expected, WC_Straumur_Payment_Logos::from_response( $response ) );
	}

	public function test_isk_is_asked_for_an_amount_ending_in_00(): void {
		$this->assertSame( 0, WC_Straumur_Payment_Logos::reference_amount( 'ISK' ) % 100 );
		$this->assertGreaterThan( 0, WC_Straumur_Payment_Logos::reference_amount( 'EUR' ) );
	}

	// -----------------------------------------------------------------
	// The checkout reads what is stored and never asks.
	// -----------------------------------------------------------------

	public function test_without_an_answer_the_checkout_gets_none_and_a_refresh_is_queued(): void {
		$this->assertNull( WC_Straumur_Payment_Logos::for_checkout() );

		$this->assertSame(
			array( array( WC_Straumur_Payment_Logos::REFRESH_ACTION, array( 'ISK' ), WC_Straumur_Payment_Logos::REFRESH_GROUP ) ),
			$this->queued
		);
	}

	public function test_a_fresh_answer_is_used_and_nothing_is_queued(): void {
		$this->store( array( 'visa', 'mc' ) );

		$this->assertSame( array( 'visa', 'mastercard' ), WC_Straumur_Payment_Logos::for_checkout() );
		$this->assertSame( array(), $this->queued );
	}

	public function test_an_answer_older_than_a_day_is_still_used_while_a_refresh_is_queued(): void {
		$this->store( array( 'visa' ) );
		$this->age_stored_answers();

		$this->assertSame( array( 'visa' ), WC_Straumur_Payment_Logos::for_checkout() );
		$this->assertCount( 1, $this->queued );
	}

	public function test_a_refresh_is_queued_once_however_often_the_checkout_is_shown(): void {
		WC_Straumur_Payment_Logos::for_checkout();
		WC_Straumur_Payment_Logos::for_checkout();
		WC_Straumur_Payment_Logos::for_checkout();

		$this->assertCount( 1, $this->queued );
	}

	public function test_without_a_terminal_nothing_is_queued(): void {
		$this->options['woocommerce_straumur_settings'] = array();

		$this->assertNull( WC_Straumur_Payment_Logos::for_checkout() );
		$this->assertSame( array(), $this->queued );
	}

	public function test_an_answer_about_another_terminal_is_not_used(): void {
		$this->store( array( 'visa', 'amex' ) );

		$this->options['woocommerce_straumur_settings']['terminal_identifier'] = 'other999';
		WC_Straumur_Settings::forget_cached_settings();

		$this->assertNull( WC_Straumur_Payment_Logos::for_checkout() );
	}

	public function test_an_answer_from_test_mode_is_not_used_in_live_mode(): void {
		$this->options['woocommerce_straumur_settings']['test_mode'] = 'yes';
		$this->store( array( 'visa', 'amex' ) );

		$this->options['woocommerce_straumur_settings']['test_mode'] = 'no';
		WC_Straumur_Settings::forget_cached_settings();

		$this->assertNull( WC_Straumur_Payment_Logos::for_checkout() );
	}

	public function test_each_currency_has_its_own_answer(): void {
		$this->store( array( 'visa' ), 'ISK' );
		$this->store( array( 'visa', 'amex' ), 'EUR' );

		$this->assertSame( array( 'visa' ), WC_Straumur_Payment_Logos::stored( 'ISK' )['logos'] );
		$this->assertSame( array( 'visa', 'amex' ), WC_Straumur_Payment_Logos::stored( 'eur' )['logos'] );
		$this->assertNull( WC_Straumur_Payment_Logos::stored( 'USD' ) );
	}

	// -----------------------------------------------------------------
	// Asking Straumur.
	// -----------------------------------------------------------------

	public function test_refresh_asks_for_the_payment_page_terminal_with_the_background_timeout(): void {
		$api = $this->api( array( 'paymentMethods' => array( array( 'type' => 'scheme', 'brands' => array( 'visa' ) ) ) ) );

		$this->assertTrue( WC_Straumur_Payment_Logos::refresh( 'isk', $api ) );

		$this->assertSame(
			array( array( 'abc123', WC_Straumur_Payment_Logos::reference_amount( 'ISK' ), 'ISK', WC_Straumur_Payment_Logos::TIMEOUT ) ),
			$api->calls
		);
	}

	/**
	 * @return array<string, array{mixed}>
	 */
	public static function unusable_answers(): array {
		return array(
			'no answer'  => array( false ),
			'empty list' => array( array( 'paymentMethods' => array() ) ),
			'no list'    => array( array( 'errorCode' => '2022' ) ),
		);
	}

	/**
	 * @param mixed $answer
	 */
	#[DataProvider( 'unusable_answers' )]
	public function test_an_answer_that_does_not_arrive_keeps_the_last_one( $answer ): void {
		$this->store( array( 'visa', 'mc' ) );

		$this->assertFalse( WC_Straumur_Payment_Logos::refresh( 'ISK', $this->api( $answer ) ) );

		$this->assertSame( array( 'visa', 'mastercard' ), WC_Straumur_Payment_Logos::for_checkout() );
	}

	public function test_a_method_straumur_switched_off_is_gone_after_the_next_answer(): void {
		$this->store( array( 'visa', 'mc', 'amex' ) );
		$this->store( array( 'visa', 'mc' ) );

		$this->assertSame( array( 'visa', 'mastercard' ), WC_Straumur_Payment_Logos::for_checkout() );
	}

	/**
	 * @return array<string, array{mixed}>
	 */
	public static function bad_currencies(): array {
		return array(
			'empty'        => array( '' ),
			'too long'     => array( 'ISKR' ),
			'not letters'  => array( 'I$K' ),
			'not a string' => array( array( 'ISK' ) ),
		);
	}

	/**
	 * @param mixed $currency
	 */
	#[DataProvider( 'bad_currencies' )]
	public function test_straumur_is_not_asked_about_something_that_is_not_a_currency( $currency ): void {
		$api = $this->api( array( 'paymentMethods' => array( array( 'type' => 'applepay' ) ) ) );

		$this->assertFalse( WC_Straumur_Payment_Logos::refresh( $currency, $api ) );
		$this->assertSame( array(), $api->calls );
	}

	public function test_saving_the_settings_asks_at_once_and_ages_the_other_currencies(): void {
		$this->store( array( 'visa' ), 'ISK' );
		$this->store( array( 'visa' ), 'EUR' );
		$api = $this->api( array( 'paymentMethods' => array( array( 'type' => 'scheme', 'brands' => array( 'visa', 'amex' ) ) ) ) );

		WC_Straumur_Payment_Logos::refresh_after_save( $api );

		$this->assertCount( 1, $api->calls );
		$this->assertSame( 'ISK', $api->calls[0][2] );
		$this->assertSame( array( 'visa', 'amex' ), WC_Straumur_Payment_Logos::stored( 'ISK' )['logos'] );
		$this->assertSame( 0, WC_Straumur_Payment_Logos::stored( 'EUR' )['checked'] );
	}

	public function test_saving_the_settings_reads_the_terminal_that_was_just_saved(): void {
		// The settings class has the old terminal cached for this request.
		$this->assertSame( 'abc123', WC_Straumur_Settings::get_terminal_identifier() );
		$this->options['woocommerce_straumur_settings']['terminal_identifier'] = 'new456';
		$api = $this->api( array( 'paymentMethods' => array( array( 'type' => 'applepay' ) ) ) );

		WC_Straumur_Payment_Logos::refresh_after_save( $api );

		$this->assertSame( 'new456', $api->calls[0][0] );
	}

	// -----------------------------------------------------------------
	// What the checkout shows.
	// -----------------------------------------------------------------

	public function test_checkout_shows_what_straumur_enabled_in_the_plugins_own_order(): void {
		$this->store( array( 'amex', 'mc', 'visa' ) );

		$this->assertSame( array( 'visa', 'mastercard', 'amex' ), array_keys( WC_Straumur_Settings::get_payment_logos() ) );
	}

	public function test_merchant_can_hide_a_logo_straumur_enabled(): void {
		$this->options['woocommerce_straumur_settings']['hidden_payment_logos'] = array( 'amex' );
		$this->store( array( 'visa', 'mc', 'amex' ) );

		$this->assertSame( array( 'visa', 'mastercard' ), array_keys( WC_Straumur_Settings::get_payment_logos() ) );
	}

	public function test_a_logo_chosen_with_the_old_picker_is_not_shown_when_straumur_does_not_list_it(): void {
		$this->options['woocommerce_straumur_settings']['payment_logos'] = array( 'visa', 'mastercard', 'kortalan', 'jcb' );
		$this->store( array( 'visa', 'mc' ) );

		$this->assertSame( array( 'visa', 'mastercard' ), array_keys( WC_Straumur_Settings::get_payment_logos() ) );
	}

	public function test_until_straumur_answers_the_logos_chosen_before_are_kept(): void {
		$this->options['woocommerce_straumur_settings']['payment_logos'] = array( 'visa', 'straumurpay' );

		$this->assertSame( array( 'visa', 'kortalan' ), array_keys( WC_Straumur_Settings::get_payment_logos() ) );
	}

	public function test_until_straumur_answers_a_store_that_never_chose_gets_the_four_default_logos(): void {
		$this->assertSame( array( 'visa', 'mastercard', 'googlepay', 'applepay' ), array_keys( WC_Straumur_Settings::get_payment_logos() ) );
	}

	public function test_every_logo_has_a_file(): void {
		$this->store( array( 'visa', 'mc', 'maestro', 'amex', 'diners', 'discover', 'jcb', 'cup' ) );
		$cards = WC_Straumur_Settings::get_payment_logos();
		$this->assertCount( 8, $cards );

		foreach ( $cards as $logo ) {
			$file = dirname( __DIR__, 2 ) . '/assets/images/' . basename( $logo['url'] );
			$this->assertFileExists( $file );
		}

		foreach ( array( 'maestro.svg', 'alipay.svg' ) as $file ) {
			$this->assertFileExists( dirname( __DIR__, 2 ) . '/assets/images/' . $file );
		}
	}
}
