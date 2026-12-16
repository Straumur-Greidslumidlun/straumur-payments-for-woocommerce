<?php
/**
 * Tests for the card shown on a subscription.
 *
 * @package Straumur\Payments
 */

declare(strict_types=1);

namespace Straumur\Payments\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Straumur\Payments\WC_Straumur_Saved_Card;
use WC_Order;
use WC_Payment_Token_CC;
use WC_Payment_Tokens;

/**
 * A subscription shows the card its renewals are charged to: the same card the renewal uses.
 */
final class SavedCardTest extends TestCase {

	private const CUSTOMER = 7;

	/** @var array<int, array<string, mixed>> */
	private $user_meta = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->user_meta = array();
		WC_Payment_Tokens::reset();

		Functions\stubTranslationFunctions();
		Functions\stubs(
			array(
				'get_user_meta' => function ( $user_id, $key = '', $single = false ) {
					return $this->user_meta[ (int) $user_id ][ $key ] ?? '';
				},
			)
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function card( string $type, string $last4, bool $is_default = false, string $gateway = 'straumur', int $user_id = self::CUSTOMER ): WC_Payment_Token_CC {
		$card = new WC_Payment_Token_CC();
		$card->set_gateway_id( $gateway );
		$card->set_token( 'token-' . $last4 );
		$card->set_user_id( $user_id );
		$card->set_card_type( $type );
		$card->set_last4( $last4 );
		$card->set_default( $is_default );
		$card->save();

		return $card;
	}

	/**
	 * A subscription of the customer, paid with the given method.
	 */
	private function subscription( string $payment_method = 'straumur', bool $manual = false ): WC_Order {
		$subscription = new class( 60, $payment_method ) extends WC_Order {

			/** @var bool */
			public $manual = false;

			public function is_manual(): bool {
				return $this->manual;
			}
		};

		$subscription->user_id = self::CUSTOMER;
		$subscription->manual  = $manual;

		return $subscription;
	}

	public function test_subscription_shows_the_default_card(): void {
		$this->card( 'mc', '1111' );
		$this->card( 'visa', '4242', true );

		$this->assertSame(
			'Straumur Payments (Visa ending in 4242)',
			WC_Straumur_Saved_Card::show_on_subscription( 'Straumur Payments', $this->subscription() )
		);
	}

	public function test_subscription_shows_the_new_card_after_a_change(): void {
		$old = $this->card( 'visa', '4242', true );
		$this->assertSame( $old, WC_Straumur_Saved_Card::in_use( self::CUSTOMER ) );

		// Saving a card as the default takes the default from the old one, as WooCommerce does.
		$this->card( 'mc', '5454', true );

		$this->assertSame(
			'Straumur Payments (Mastercard ending in 5454)',
			WC_Straumur_Saved_Card::show_on_subscription( 'Straumur Payments', $this->subscription() )
		);
	}

	public function test_card_of_another_gateway_as_default_falls_back_to_the_chosen_straumur_card(): void {
		$chosen = $this->card( 'visa', '4242' );
		$this->card( 'mc', '1111' );
		$this->card( 'visa', '9999', true, 'other_gateway' );
		$this->user_meta[ self::CUSTOMER ][ WC_Straumur_Saved_Card::CHOSEN_TOKEN_META ] = $chosen->get_id();

		$this->assertSame( $chosen, WC_Straumur_Saved_Card::in_use( self::CUSTOMER ) );
	}

	public function test_without_a_default_or_a_chosen_card_the_newest_straumur_card_is_used(): void {
		$this->card( 'visa', '4242' );
		$newest = $this->card( 'mc', '1111' );
		$this->card( 'visa', '9999', false, 'other_gateway' );

		$this->assertSame( $newest, WC_Straumur_Saved_Card::in_use( self::CUSTOMER ) );
	}

	public function test_card_of_another_customer_is_never_shown(): void {
		$this->card( 'visa', '4242', true, 'straumur', 8 );

		$this->assertNull( WC_Straumur_Saved_Card::in_use( self::CUSTOMER ) );
		$this->assertSame(
			'Straumur Payments',
			WC_Straumur_Saved_Card::show_on_subscription( 'Straumur Payments', $this->subscription() )
		);
	}

	public function test_subscription_paid_another_way_keeps_its_text(): void {
		$this->card( 'visa', '4242', true );

		$this->assertSame(
			'Other method',
			WC_Straumur_Saved_Card::show_on_subscription( 'Other method', $this->subscription( 'other_gateway' ) )
		);
	}

	public function test_subscription_renewed_by_hand_keeps_its_text(): void {
		$this->card( 'visa', '4242', true );

		$this->assertSame(
			'Manual Renewal',
			WC_Straumur_Saved_Card::show_on_subscription( 'Manual Renewal', $this->subscription( 'straumur', true ) )
		);
	}

	public function test_unknown_brand_is_shown_as_card(): void {
		$this->card( 'somethingnew', '4242', true );

		$this->assertSame(
			'Straumur Payments (Card ending in 4242)',
			WC_Straumur_Saved_Card::show_on_subscription( 'Straumur Payments', $this->subscription() )
		);
	}

	#[DataProvider( 'incomplete_digits' )]
	public function test_card_without_four_known_digits_adds_nothing( string $last4 ): void {
		$this->card( 'visa', $last4, true );

		$this->assertSame(
			'Straumur Payments',
			WC_Straumur_Saved_Card::show_on_subscription( 'Straumur Payments', $this->subscription() )
		);
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function incomplete_digits(): array {
		return array(
			'empty'      => array( '' ),
			'too short'  => array( '42' ),
			'too long'   => array( '4242424242424242' ),
			'not digits' => array( '<b>x' ),
		);
	}

	public function test_text_that_is_not_a_subscription_text_is_returned_as_it_came(): void {
		$this->assertNull( WC_Straumur_Saved_Card::show_on_subscription( null, $this->subscription() ) );
		$this->assertSame( 'Straumur Payments', WC_Straumur_Saved_Card::show_on_subscription( 'Straumur Payments', null ) );
	}
}
