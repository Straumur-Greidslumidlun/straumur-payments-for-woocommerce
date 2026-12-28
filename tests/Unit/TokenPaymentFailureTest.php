<?php
/**
 * Tests for what is recorded when an automatic renewal cannot be charged.
 *
 * @package Straumur\Payments
 */

declare(strict_types=1);

namespace Straumur\Payments\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use Straumur\Payments\WC_Straumur_API;
use Test_Logger;
use WP_Error;

/**
 * A failed token payment says what kind of failure it was: a decline, a refused request or no
 * answer at all. Before 2.4.0 all three ended as "Response: []" in the log.
 */
final class TokenPaymentFailureTest extends TestCase {

	private const TOKEN = 'tok_secret_value_123';

	/** @var Test_Logger */
	private $logger;

	/** @var mixed What wp_remote_request() returns. */
	private $http_answer;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->logger = new Test_Logger();

		Functions\stubTranslationFunctions();
		Functions\stubs(
			array(
				'get_option'                      => array(),
				'get_locale'                      => 'is_IS',
				'esc_url_raw'                     => null,
				'sanitize_text_field'             => null,
				'trailingslashit'                 => static function ( $value ) {
					return rtrim( (string) $value, '/' ) . '/';
				},
				'wc_get_logger'                   => function () {
					return $this->logger;
				},
				'wp_json_encode'                  => static function ( $data ) {
					return json_encode( $data );
				},
				'wp_parse_url'                    => static function ( $url, $component = -1 ) {
					return parse_url( $url, $component );
				},
				'is_wp_error'                     => static function ( $thing ) {
					return $thing instanceof WP_Error;
				},
				'wp_remote_request'               => function () {
					return $this->http_answer;
				},
				'wp_remote_retrieve_response_code' => static function ( $response ) {
					return $response['response']['code'];
				},
				'wp_remote_retrieve_body'         => static function ( $response ) {
					return $response['body'];
				},
			)
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * @param mixed $http_answer What wp_remote_request() returns.
	 * @return array{0: WC_Straumur_API, 1: array<string, mixed>}
	 */
	private function pay( $http_answer ): array {
		$this->http_answer = $http_answer;

		$api      = new WC_Straumur_API();
		$response = $api->process_token_payment( self::TOKEN, 499000, 'ISK', '3224', '', 'https://shop.test/', 'Web', 'https://shop.test/?key=wc_order_abc' );

		return array( $api, $response );
	}

	/**
	 * @param array<string, mixed>|string $body
	 * @return array<string, mixed>
	 */
	private function http( int $code, $body ): array {
		return array(
			'response' => array( 'code' => $code ),
			'body'     => is_array( $body ) ? json_encode( $body ) : $body,
		);
	}

	public function test_a_refused_request_gives_the_http_status_and_error_code(): void {
		list( $api, $response ) = $this->pay(
			$this->http(
				400,
				array(
					'errorCode'    => '2004',
					'errorMessage' => 'Field [TokenDetails.TokenValue] cannot be resolved. Value: [' . self::TOKEN . '].',
				)
			)
		);

		$this->assertSame( array(), $response );
		$this->assertSame( 400, $api->get_last_http_code() );
		$this->assertSame( '2004', $api->get_last_error_code() );

		$note = $api->describe_token_payment_failure( $response );
		$this->assertSame( 'Straumur refused the request (HTTP 400, error code 2004).', $note );
		$this->assertStringNotContainsString( self::TOKEN, $note );
		$this->assertStringNotContainsString( self::TOKEN, $this->logger->text() );
	}

	public function test_a_refusal_without_an_error_code_gives_the_http_status(): void {
		list( $api, $response ) = $this->pay( $this->http( 401, array() ) );

		$this->assertSame( 401, $api->get_last_http_code() );
		$this->assertSame( 'Straumur refused the request (HTTP 401).', $api->describe_token_payment_failure( $response ) );
	}

	public function test_no_answer_is_told_apart_from_a_refusal(): void {
		list( $api, $response ) = $this->pay( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) );

		$this->assertSame( array(), $response );
		$this->assertSame( 0, $api->get_last_http_code() );
		$this->assertSame(
			'No answer from Straumur: the connection failed or timed out.',
			$api->describe_token_payment_failure( $response )
		);
	}

	public function test_a_decline_gives_the_result_code(): void {
		list( $api, $response ) = $this->pay(
			$this->http(
				200,
				array(
					'resultCode' => 'Refused',
					'reference'  => '3224',
				)
			)
		);

		$this->assertSame( 200, $api->get_last_http_code() );
		$this->assertSame( 'Straumur answered: Refused.', $api->describe_token_payment_failure( $response ) );
	}

	public function test_an_unreadable_answer_is_reported_as_such(): void {
		list( $api, $response ) = $this->pay( $this->http( 200, '<html>Bad gateway</html>' ) );

		$this->assertSame( array(), $response );
		$this->assertSame(
			'The answer from Straumur could not be read (HTTP 200).',
			$api->describe_token_payment_failure( $response )
		);
	}

	public function test_the_status_of_an_earlier_request_does_not_carry_over(): void {
		list( $api ) = $this->pay( $this->http( 400, array( 'errorCode' => '2004' ) ) );

		$this->http_answer = new WP_Error( 'http_request_failed', 'Could not resolve host' );
		$response          = $api->process_token_payment( self::TOKEN, 499000, 'ISK', '3224', '', 'https://shop.test/', 'Web', 'https://shop.test/' );

		$this->assertSame( 0, $api->get_last_http_code() );
		$this->assertSame( '', $api->get_last_error_code() );
		$this->assertSame(
			'No answer from Straumur: the connection failed or timed out.',
			$api->describe_token_payment_failure( $response )
		);
	}
}
