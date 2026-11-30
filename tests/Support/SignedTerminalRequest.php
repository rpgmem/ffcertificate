<?php
/**
 * A terminal's key for tests, and the proof it signs a request with (#3000).
 *
 * @package FreeFormCertificate\Tests
 */

declare(strict_types=1);

namespace FreeFormCertificate\Tests\Support;

use FreeFormCertificate\Audience\AudienceTerminalRequestProof;
use FreeFormCertificate\Core\EcdsaP256;

/**
 * One P-256 key pair for the run: tests pair a terminal with its public half
 * and sign the requests they make as that terminal with its secret half,
 * the way the kiosk does in the browser.
 */
final class SignedTerminalRequest {

	/**
	 * The key pair, made on first use.
	 *
	 * @var array{public: string, secret: string}|null
	 */
	private static ?array $keys = null;

	/**
	 * The key pair.
	 *
	 * @return array{public: string, secret: string}
	 */
	private static function keys(): array {
		if ( null === self::$keys ) {
			$made = EcdsaP256::generate();
			if ( null === $made ) {
				throw new \RuntimeException( 'openssl could not make a P-256 key.' );
			}
			self::$keys = $made;
		}
		return self::$keys;
	}

	/**
	 * The public half, base64url, as the terminal sends it at pairing.
	 *
	 * @return string
	 */
	public static function public_key(): string {
		return rtrim( strtr( base64_encode( self::keys()['public'] ), '+/', '-_' ), '=' );
	}

	/**
	 * The proof headers for a request.
	 *
	 * @param string      $method HTTP method.
	 * @param string      $route  REST route.
	 * @param string      $body   Raw body.
	 * @param int|null    $time   Signed time; now when null.
	 * @param string|null $nonce  Nonce; a fresh one when null.
	 * @return array<string, string>
	 */
	public static function headers( string $method, string $route, string $body = '', ?int $time = null, ?string $nonce = null ): array {
		$time      = $time ?? time();
		$nonce     = $nonce ?? rtrim( strtr( base64_encode( random_bytes( 16 ) ), '+/', '-_' ), '=' );
		$signature = EcdsaP256::sign( AudienceTerminalRequestProof::message( $method, $route, $body, $time, $nonce ), self::keys()['secret'] );
		return array(
			AudienceTerminalRequestProof::TIME_HEADER      => (string) $time,
			AudienceTerminalRequestProof::NONCE_HEADER     => $nonce,
			AudienceTerminalRequestProof::SIGNATURE_HEADER => rtrim( strtr( base64_encode( (string) $signature ), '+/', '-_' ), '=' ),
		);
	}

	/**
	 * Teach a mocked request the proof headers, its method, route and body.
	 * Each signed header is answered by default, so a test may still set
	 * the token and queue headers its own way.
	 *
	 * @param \Mockery\MockInterface $request The mocked WP_REST_Request.
	 * @param string                 $method  HTTP method.
	 * @param string                 $route   REST route.
	 * @param string                 $body    Raw body.
	 * @return \Mockery\MockInterface
	 */
	public static function sign( $request, string $method = 'GET', string $route = '/ffc/v1/terminal/self', string $body = '' ) {
		foreach ( self::headers( $method, $route, $body ) as $name => $value ) {
			$request->shouldReceive( 'get_header' )->with( $name )->andReturn( $value );
		}
		$request->shouldReceive( 'get_method' )->andReturn( $method )->byDefault();
		$request->shouldReceive( 'get_route' )->andReturn( $route )->byDefault();
		$request->shouldReceive( 'get_body' )->andReturn( $body )->byDefault();
		return $request;
	}
}
