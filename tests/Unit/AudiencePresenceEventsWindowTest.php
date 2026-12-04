<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use FreeFormCertificate\Audience\AudiencePresenceEvents;
use PHPUnit\Framework\TestCase;

/**
 * The day filter the app home applies to one read of the person's bookings
 * (#3129) keeps exactly what the query's own date filter would.
 *
 * @covers \FreeFormCertificate\Audience\AudiencePresenceEvents::within
 */
class AudiencePresenceEventsWindowTest extends TestCase {

	/**
	 * A booking row.
	 *
	 * @param int         $id    Id.
	 * @param string      $first First day.
	 * @param string|null $last  End date, or null for a one-day booking.
	 * @return array<string, mixed>
	 */
	private static function booking( int $id, string $first, ?string $last = null ): array {
		return array(
			'id'           => $id,
			'booking_date' => $first,
			'end_date'     => $last,
		);
	}

	public function test_it_keeps_what_reaches_into_the_range_in_order(): void {
		$bookings = array(
			self::booking( 1, '2026-12-30' ),               // After the range.
			self::booking( 2, '2026-12-23' ),               // On the last day.
			self::booking( 3, '2026-12-18', '2026-12-21' ), // A span that ends inside.
			self::booking( 4, '2026-12-10', '2026-12-19' ), // A span that ends before it.
			self::booking( 5, '2026-12-20' ),               // On the first day.
			self::booking( 6, '2026-12-19' ),               // Before the range.
		);

		$kept = AudiencePresenceEvents::within( $bookings, '2026-12-20', '2026-12-23' );

		$this->assertSame( array( 2, 3, 5 ), array_column( $kept, 'id' ) );
	}

	public function test_an_empty_end_date_counts_as_the_query_reads_it(): void {
		// COALESCE() reads only NULL as missing: an empty string is a day
		// before every range, so the query leaves the row out.
		$kept = AudiencePresenceEvents::within(
			array( array( 'id' => 1, 'booking_date' => '2026-12-21', 'end_date' => '' ) ),
			'2026-12-20',
			'2026-12-23'
		);

		$this->assertSame( array(), $kept );
	}

	public function test_a_booking_with_no_end_date_key_is_read_by_its_day(): void {
		$kept = AudiencePresenceEvents::within(
			array( array( 'id' => 1, 'booking_date' => '2026-12-21' ) ),
			'2026-12-20',
			'2026-12-23'
		);

		$this->assertSame( array( 1 ), array_column( $kept, 'id' ) );
	}
}
