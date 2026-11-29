<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use FreeFormCertificate\Audience\AudienceBookingOutcome;
use PHPUnit\Framework\TestCase;

/**
 * What the booking services answer, before the controller sends it (#3031).
 *
 * @covers \FreeFormCertificate\Audience\AudienceBookingOutcome
 */
class AudienceBookingOutcomeTest extends TestCase {

	public function test_a_refusal_carries_only_the_keys_it_was_given(): void {
		$plain = AudienceBookingOutcome::refusal( 400, 'No.' );

		$this->assertSame( 400, $plain->status );
		$this->assertSame(
			array(
				'success' => false,
				'message' => 'No.',
			),
			$plain->body,
			'The calendar reads no code and no reasons when there are none.'
		);
	}

	public function test_a_refusal_with_a_code_and_reasons_keeps_the_calendar_shape(): void {
		$reasons = array(
			array(
				'code'    => 'closed',
				'message' => 'Closed that day.',
			),
		);

		$this->assertSame(
			array(
				'success' => false,
				'message' => 'Closed that day.',
				'code'    => 'closed',
				'reasons' => $reasons,
			),
			AudienceBookingOutcome::refusal( 400, 'Closed that day.', 'closed', $reasons )->body
		);
	}

	public function test_with_adds_a_key_to_a_copy(): void {
		$refused = AudienceBookingOutcome::refusal( 400, 'Taken.', 'conflict' );
		$wider   = $refused->with( 'colliding_dates', array( '2026-04-01' ) );

		$this->assertSame( array( '2026-04-01' ), $wider->body['colliding_dates'] );
		$this->assertSame( 400, $wider->status );
		$this->assertArrayNotHasKey( 'colliding_dates', $refused->body, 'The original outcome is not changed.' );
	}
}
