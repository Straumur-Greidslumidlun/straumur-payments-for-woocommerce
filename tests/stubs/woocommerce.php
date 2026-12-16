<?php
/**
 * Minimal in-memory stand-ins for the WooCommerce classes the webhook handler uses.
 *
 * The order records what the handler does to it (status, notes, meta, saves) so a test can
 * assert that an ignored event left it alone.
 *
 * @package Straumur\Payments
 */

declare(strict_types=1);

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound

class WC_Order {

	/** @var int */
	private $id;

	/** @var string */
	private $payment_method;

	/** @var string */
	public $payment_method_title = '';

	/** @var string */
	private $status = 'pending';

	/** @var array<string, mixed> */
	private $meta = array();

	/** @var string[] */
	public $notes = array();

	/** @var int */
	public $saves = 0;

	/** @var bool */
	public $paid = false;

	/** @var \Throwable|null Thrown from save(), to simulate a database failure. */
	public $fail_on_save;

	public function __construct( int $id, string $payment_method = 'straumur' ) {
		$this->id             = $id;
		$this->payment_method = $payment_method;
	}

	public function get_id(): int {
		return $this->id;
	}

	public function get_payment_method(): string {
		return $this->payment_method;
	}

	public function set_payment_method( string $payment_method ): void {
		$this->payment_method = $payment_method;
	}

	public function set_payment_method_title( string $title ): void {
		$this->payment_method_title = $title;
	}

	/** @var float */
	public $total = 0.0;

	public function get_total(): float {
		return $this->total;
	}

	public function get_currency(): string {
		return 'ISK';
	}

	/** @var bool A subscription the customer renews by hand. */
	public $manual = false;

	public function set_requires_manual_renewal( bool $manual ): void {
		$this->manual = $manual;
	}

	public function get_order_key(): string {
		return 'wc_order_key' . $this->id;
	}

	public function get_status(): string {
		return $this->status;
	}

	/** @var int The customer the order belongs to, 0 for a guest. */
	public $user_id = 0;

	public function get_user_id(): int {
		return $this->user_id;
	}

	public function get_meta( string $key, bool $single = true ) {
		return $this->meta[ $key ] ?? '';
	}

	public function update_meta_data( string $key, $value ): void {
		$this->meta[ $key ] = $value;
	}

	public function delete_meta_data( string $key ): void {
		unset( $this->meta[ $key ] );
	}

	public function add_order_note( string $note ): int {
		$this->notes[] = $note;
		return count( $this->notes );
	}

	public function payment_complete( string $transaction_id = '' ): bool {
		$this->paid   = true;
		$this->status = 'processing';
		return true;
	}

	public function is_paid(): bool {
		return $this->paid;
	}

	/**
	 * @param string|string[] $status
	 */
	public function has_status( $status ): bool {
		return in_array( $this->status, (array) $status, true );
	}

	public function needs_processing(): bool {
		return true;
	}

	public function update_status( string $status, string $note = '' ): bool {
		$this->status = $status;
		if ( '' !== $note ) {
			$this->notes[] = $note;
		}
		return true;
	}

	public function get_refunds(): array {
		return array();
	}

	public function save(): int {
		if ( null !== $this->fail_on_save ) {
			throw $this->fail_on_save;
		}
		++$this->saves;
		return $this->id;
	}

	/**
	 * Whether anything was written to the order.
	 */
	public function is_untouched(): bool {
		return 'pending' === $this->status && array() === $this->notes && array() === $this->meta && 0 === $this->saves && ! $this->paid;
	}
}

/**
 * A saved card. save() stores it in WC_Payment_Tokens and, as WooCommerce's data store does,
 * makes it the customer's only default when it is saved as the default.
 */
class WC_Payment_Token_CC {

	/** @var int */
	private $id = 0;

	/** @var array<string, mixed> */
	private $data = array(
		'gateway_id'   => '',
		'token'        => '',
		'user_id'      => 0,
		'is_default'   => false,
		'card_type'    => '',
		'last4'        => '',
		'expiry_month' => '',
		'expiry_year'  => '',
	);

	/** @var array<string, mixed> */
	private $meta = array();

	public function get_id(): int {
		return $this->id;
	}

	public function set_gateway_id( string $value ): void {
		$this->data['gateway_id'] = $value;
	}

	public function get_gateway_id(): string {
		return $this->data['gateway_id'];
	}

	public function set_token( string $value ): void {
		$this->data['token'] = $value;
	}

	public function get_token(): string {
		return $this->data['token'];
	}

	public function set_user_id( int $value ): void {
		$this->data['user_id'] = $value;
	}

	public function get_user_id(): int {
		return $this->data['user_id'];
	}

	public function set_default( bool $value ): void {
		$this->data['is_default'] = $value;
	}

	public function is_default(): bool {
		return $this->data['is_default'];
	}

	public function set_card_type( string $value ): void {
		$this->data['card_type'] = $value;
	}

	public function get_card_type(): string {
		return $this->data['card_type'];
	}

	public function set_last4( string $value ): void {
		$this->data['last4'] = $value;
	}

	public function get_last4(): string {
		return $this->data['last4'];
	}

	public function set_expiry_month( string $value ): void {
		$this->data['expiry_month'] = $value;
	}

	public function get_expiry_month(): string {
		return $this->data['expiry_month'];
	}

	public function set_expiry_year( string $value ): void {
		$this->data['expiry_year'] = $value;
	}

	public function get_expiry_year(): string {
		return $this->data['expiry_year'];
	}

	public function update_meta_data( string $key, $value ): void {
		$this->meta[ $key ] = $value;
	}

	public function save(): int {
		if ( 0 === $this->id ) {
			$this->id = WC_Payment_Tokens::add( $this );
		}
		if ( $this->is_default() ) {
			WC_Payment_Tokens::set_users_default( $this->get_user_id(), $this->id );
		}
		return $this->id;
	}
}

/**
 * The saved cards of all customers, in memory.
 */
class WC_Payment_Tokens {

	/** @var array<int, WC_Payment_Token_CC> */
	private static $tokens = array();

	public static function reset(): void {
		self::$tokens = array();
	}

	public static function add( WC_Payment_Token_CC $token ): int {
		$id                  = count( self::$tokens ) + 1;
		self::$tokens[ $id ] = $token;
		return $id;
	}

	/**
	 * @return array<int, WC_Payment_Token_CC>
	 */
	public static function get_customer_tokens( int $customer_id, string $gateway_id = '' ): array {
		$found = array();
		foreach ( self::$tokens as $id => $token ) {
			if ( $token->get_user_id() === $customer_id && ( '' === $gateway_id || $token->get_gateway_id() === $gateway_id ) ) {
				$found[ $id ] = $token;
			}
		}
		return $found;
	}

	public static function set_users_default( int $user_id, int $token_id ): void {
		foreach ( self::$tokens as $id => $token ) {
			if ( $token->get_user_id() === $user_id ) {
				$token->set_default( $id === $token_id );
			}
		}
	}
}

/**
 * The part of WooCommerce Subscriptions that moves a subscription to another payment method.
 */
class WC_Subscriptions_Change_Payment_Gateway {

	/** @var array<int, string> New payment method per subscription ID, in call order. */
	public static $updates = array();

	public static function update_payment_method( WC_Order $subscription, string $new_payment_method ): void {
		self::$updates[ $subscription->get_id() ] = $new_payment_method;
		$subscription->set_payment_method( $new_payment_method );
	}
}

/**
 * Collects log lines instead of writing them, so tests can check what reaches the log.
 */
class Test_Logger {

	/** @var array<int, array{level: string, message: string}> */
	public $entries = array();

	public function info( string $message, array $context = array() ): void {
		$this->entries[] = array( 'level' => 'info', 'message' => $message );
	}

	public function warning( string $message, array $context = array() ): void {
		$this->entries[] = array( 'level' => 'warning', 'message' => $message );
	}

	public function error( string $message, array $context = array() ): void {
		$this->entries[] = array( 'level' => 'error', 'message' => $message );
	}

	public function text(): string {
		return implode( "\n", array_column( $this->entries, 'message' ) );
	}
}
