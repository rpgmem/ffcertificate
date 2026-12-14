<?php
/**
 * Proof that a terminal request comes from the paired tablet (#3000).
 *
 * @package FreeFormCertificate\Tests\Unit
 */

declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Audience\AudienceTerminalRequestProof;
use FreeFormCertificate\Core\EcdsaP256;
use FreeFormCertificate\Tests\Support\SignedTerminalRequest;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * @covers \FreeFormCertificate\Audience\AudienceTerminalRequestProof
 */
class AudienceTerminalRequestProofTest extends TestCase {

	use MockeryPHPUnitIntegration;

	private const ROUTE = '/ffc/v1/terminal/readings';

	private const BODY = '{"code":"QR-CODE"}';

	/**
	 * Nonces spent, through the object cache (#3272); where they are kept
	 * is AudienceTerminalNoncesTest's.
	 *
	 * @var array<string, mixed>
	 */
	private array $spent = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->spent = array();
		Functions\when( '__' )->returnArg();
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( true );
		Functions\when( 'wp_cache_add' )->alias(
			function ( $key, $value ) {
				if ( isset( $this->spent[ $key ] ) ) {
					return false;
				}
				$this->spent[ $key ] = $value;
				return true;
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * A terminal row with a key.
	 *
	 * @param string $key Base64url public point, '' for none.
	 * @return array<string, mixed>
	 */
	private function terminal( string $key ): array {
		return array(
			'id'              => 7,
			'join_public_key' => $key,
		);
	}

	/**
	 * A request carrying the given headers, method, route and body.
	 *
	 * @param array<string, string> $headers Headers.
	 * @param string                $method  Method.
	 * @param string                $route   Route.
	 * @param string                $body    Body.
	 * @return \Mockery\MockInterface
	 */
	private function request( array $headers, string $method = 'POST', string $route = self::ROUTE, string $body = self::BODY ) {
		$request = \Mockery::mock( 'WP_REST_Request' );
		$request->shouldReceive( 'get_header' )->andReturnUsing( static fn( $name ) => $headers[ $name ] ?? '' );
		$request->shouldReceive( 'get_method' )->andReturn( $method );
		$request->shouldReceive( 'get_route' )->andReturn( $route );
		$request->shouldReceive( 'get_body' )->andReturn( $body );
		return $request;
	}

	/**
	 * The error code of a check, or 'ok'.
	 *
	 * @param array<string, mixed>   $terminal Terminal row.
	 * @param \Mockery\MockInterface $request  Request.
	 * @return string
	 */
	private function outcome( array $terminal, $request ): string {
		$result = AudienceTerminalRequestProof::check( $terminal, $request, time() );
		return true === $result ? 'ok' : $result->get_error_code();
	}

	public function test_a_request_signed_by_the_paired_key_passes(): void {
		$headers = SignedTerminalRequest::headers( 'POST', self::ROUTE, self::BODY );
		$this->assertSame( 'ok', $this->outcome( $this->terminal( SignedTerminalRequest::public_key() ), $this->request( $headers ) ) );
	}

	// The token alone, as copied from the tablet's storage, is not enough.
	public function test_a_request_without_a_proof_is_refused(): void {
		$terminal = $this->terminal( SignedTerminalRequest::public_key() );
		$this->assertSame( 'ffc_terminal_proof', $this->outcome( $terminal, $this->request( array() ) ) );

		$headers = SignedTerminalRequest::headers( 'POST', self::ROUTE, self::BODY );
		unset( $headers[ AudienceTerminalRequestProof::SIGNATURE_HEADER ] );
		$this->assertSame( 'ffc_terminal_proof', $this->outcome( $terminal, $this->request( $headers ) ) );
	}

	// A key made anywhere else, with the stolen token, does not pass.
	public function test_a_request_signed_by_another_key_is_refused(): void {
		$other = EcdsaP256::generate();
		$this->assertIsArray( $other );
		$key = rtrim( strtr( base64_encode( $other['public'] ), '+/', '-_' ), '=' );

		$headers = SignedTerminalRequest::headers( 'POST', self::ROUTE, self::BODY );
		$this->assertSame( 'ffc_terminal_proof', $this->outcome( $this->terminal( $key ), $this->request( $headers ) ) );
	}

	// The signature covers the method, the route and the body.
	public function test_a_signed_request_cannot_be_turned_into_another(): void {
		$terminal = $this->terminal( SignedTerminalRequest::public_key() );
		$headers  = SignedTerminalRequest::headers( 'POST', self::ROUTE, self::BODY );

		$this->assertSame( 'ffc_terminal_proof', $this->outcome( $terminal, $this->request( $headers, 'POST', self::ROUTE, '{"code":"OTHER"}' ) ), 'another body' );
		$this->assertSame( 'ffc_terminal_proof', $this->outcome( $terminal, $this->request( $headers, 'POST', '/ffc/v1/terminal/self', self::BODY ) ), 'another route' );
		$this->assertSame( 'ffc_terminal_proof', $this->outcome( $terminal, $this->request( $headers, 'PUT', self::ROUTE, self::BODY ) ), 'another method' );
		$this->assertSame( array(), $this->spent, 'a forged request spends no nonce' );
	}

	// A request signed too long ago, or too far ahead, is refused as such,
	// so the terminal knows to sign again by the site's clock.
	public function test_a_stale_or_early_request_is_refused(): void {
		$terminal = $this->terminal( SignedTerminalRequest::public_key() );
		$late     = SignedTerminalRequest::headers( 'POST', self::ROUTE, self::BODY, time() - AudienceTerminalRequestProof::TOLERANCE - 5 );
		$early    = SignedTerminalRequest::headers( 'POST', self::ROUTE, self::BODY, time() + AudienceTerminalRequestProof::TOLERANCE + 5 );
		$edge     = SignedTerminalRequest::headers( 'POST', self::ROUTE, self::BODY, time() - AudienceTerminalRequestProof::TOLERANCE + 5 );

		$this->assertSame( 'ffc_terminal_clock', $this->outcome( $terminal, $this->request( $late ) ) );
		$this->assertSame( 'ffc_terminal_clock', $this->outcome( $terminal, $this->request( $early ) ) );
		$this->assertSame( 'ok', $this->outcome( $terminal, $this->request( $edge ) ), 'inside the window' );
	}

	// A captured request sent again is refused; the same request asked
	// about twice (permission, then handler) is one use.
	public function test_a_nonce_is_used_once(): void {
		$terminal = $this->terminal( SignedTerminalRequest::public_key() );
		$headers  = SignedTerminalRequest::headers( 'POST', self::ROUTE, self::BODY );
		$request  = $this->request( $headers );

		$this->assertSame( 'ok', $this->outcome( $terminal, $request ) );
		$this->assertSame( 'ok', $this->outcome( $terminal, $request ), 'the same request again' );
		$this->assertSame( 'ffc_terminal_replay', $this->outcome( $terminal, $this->request( $headers ) ), 'a replay' );
	}

	// A terminal paired before it registered a key cannot prove anything.
	public function test_a_terminal_without_a_key_is_told_to_pair_again(): void {
		$headers = SignedTerminalRequest::headers( 'POST', self::ROUTE, self::BODY );
		$result  = AudienceTerminalRequestProof::check( $this->terminal( '' ), $this->request( $headers ), time() );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'ffc_terminal_pair_again', $result->get_error_code() );
		$this->assertSame( 401, $result->get_error_data()['status'] );
	}

	public function test_the_signed_bytes_name_every_part(): void {
		$this->assertSame(
			"ffc-terminal-request-v1\nPOST\n/ffc/v1/terminal/sync\n" . hash( 'sha256', '{}' ) . "\n1800000000\nabc",
			AudienceTerminalRequestProof::message( 'post', '/ffc/v1/terminal/sync', '{}', 1800000000, 'abc' )
		);
	}
}
