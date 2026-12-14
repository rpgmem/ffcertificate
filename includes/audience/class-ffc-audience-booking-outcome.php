<?php
/**
 * Audience Booking Outcome
 *
 * What a booking service decided, as a status and the body the calendar reads
 * (#3031). The services decide without knowing they answer over REST; the
 * controller turns an outcome into its response in one place, so the shape the
 * calendar reads is built where the rule is and sent where the route is.
 *
 * @package FreeFormCertificate\Audience
 * @since 7.0.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * An HTTP status and the body that goes with it.
 */
final class AudienceBookingOutcome {

	/**
	 * Constructor.
	 *
	 * @param int                  $status HTTP status.
	 * @param array<string, mixed> $body   What the calendar reads.
	 *
	 * @phpstan-param int<100, 599> $status
	 */
	public function __construct(
		public readonly int $status,
		public readonly array $body
	) {
	}

	/**
	 * A refused booking, in the shape the calendar reads.
	 *
	 * @param int                                             $status  HTTP status.
	 * @param string                                          $message What the person reads.
	 * @param string                                          $code    Machine-readable reason, '' for none.
	 * @param list<array{code: string, message: string}>|null $reasons Every rule broken, when known.
	 * @return self
	 *
	 * @phpstan-param int<100, 599> $status
	 */
	public static function refusal( int $status, string $message, string $code = '', ?array $reasons = null ): self {
		$body = array(
			'success' => false,
			'message' => $message,
		);
		if ( '' !== $code ) {
			$body['code'] = $code;
		}
		if ( null !== $reasons ) {
			$body['reasons'] = $reasons;
		}

		return new self( $status, $body );
	}

	/**
	 * The same outcome with one more key in its body.
	 *
	 * @param string $key   Body key.
	 * @param mixed  $value Its value.
	 * @return self
	 */
	public function with( string $key, $value ): self {
		$body         = $this->body;
		$body[ $key ] = $value;

		return new self( $this->status, $body );
	}
}
