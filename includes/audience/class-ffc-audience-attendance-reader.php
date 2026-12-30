<?php
/**
 * Audience Attendance Reader
 *
 * Read-side of the attendance repository (#1947). Writes live in
 * {@see AudienceAttendanceWriter}.
 *
 * @package FreeFormCertificate\Audience
 * @since 6.42.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

use FreeFormCertificate\Core\ArrayValue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Every statement in this class runs against the plugin's own ffc_audience_attendance table, which WordPress exposes no API for. Nothing is cached: the attendance list is read live while check-in is open.
/**
 * Read operations for attendance records.
 *
 * @phpstan-type AttendanceRow array{id: int, booking_id: int, user_id: int|null, attendance_date: string, checked_at: int, method: string, marked_by: int|null, checkout_due: bool, checked_out_at: int|null, checkout_method: string, checkout_by: int|null, mark_reason: string, entry: int|null}
 *
 * @since 6.42.0
 */
class AudienceAttendanceReader {
	use \FreeFormCertificate\Core\StaticRepositoryTrait;

	// A row's day counts (#2974) when the event did not require a check-out
	// when the person checked in, or the check-out was recorded:
	// `(checkout_due = 0 OR checked_out_at IS NOT NULL)` in every query that
	// counts days. A day waiting on its check-out is shown, never counted.

	/**
	 * Attendance table name.
	 *
	 * @return string
	 */
	public static function get_table_name(): string {
		return self::db()->prefix . 'ffc_audience_attendance';
	}

	/**
	 * The days a person was recorded present at a booking.
	 *
	 * @param int $booking_id Booking ID.
	 * @param int $user_id    User ID.
	 * @return list<string> Y-m-d, oldest first.
	 */
	public static function days_present( int $booking_id, int $user_id ): array {
		$wpdb = self::db();

		$days = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT attendance_date FROM %i WHERE booking_id = %d AND user_id = %d AND (checkout_due = 0 OR checked_out_at IS NOT NULL) ORDER BY attendance_date ASC',
				self::get_table_name(),
				$booking_id,
				$user_id
			)
		);

		return array_map( 'strval', $days );
	}

	/**
	 * The days every recorded person was present at a booking, in one query.
	 *
	 * Lines whose person was deleted (`user_id` NULL) are left out: they
	 * count for nobody.
	 *
	 * @param int $booking_id Booking ID.
	 * @return array<int, list<string>> User ID => Y-m-d, oldest first.
	 */
	public static function days_by_user( int $booking_id ): array {
		$wpdb = self::db();

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT user_id, attendance_date FROM %i WHERE booking_id = %d AND user_id IS NOT NULL AND (checkout_due = 0 OR checked_out_at IS NOT NULL) ORDER BY attendance_date ASC',
				self::get_table_name(),
				$booking_id
			),
			ARRAY_A
		);

		$days = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$days[ ArrayValue::int( $row, 'user_id' ) ][] = ArrayValue::string( $row, 'attendance_date' );
		}

		return $days;
	}

	/**
	 * The space each person entered through on each day, on an event that
	 * keeps one list for all its spaces (#3348).
	 *
	 * @param int $booking_id The event's first booking, whose list it is.
	 * @return array<int, array<string, int>> User ID => day (Y-m-d) => environment ID.
	 */
	public static function entries_by_user( int $booking_id ): array {
		$wpdb = self::db();

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT user_id, attendance_date, entry_environment_id FROM %i WHERE booking_id = %d AND user_id IS NOT NULL AND entry_environment_id IS NOT NULL',
				self::get_table_name(),
				$booking_id
			),
			ARRAY_A
		);

		$entries = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$entries[ ArrayValue::int( $row, 'user_id' ) ][ ArrayValue::string( $row, 'attendance_date' ) ] = ArrayValue::int( $row, 'entry_environment_id' );
		}

		return $entries;
	}

	/**
	 * One person's attendance rows on several bookings, in one query (#2749).
	 *
	 * @param int        $user_id     User.
	 * @param array<int> $booking_ids Booking IDs.
	 * @return array<int, list<array{date: string, checked_at: int, method: string, complete: bool}>> Booking ID => rows, oldest first.
	 */
	public static function for_user( int $user_id, array $booking_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $booking_ids ) ) ) );
		if ( $user_id <= 0 || array() === $ids ) {
			return array();
		}

		$wpdb = self::db();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// The IN list is one %d per id, built here; the table is bound with %i.
				'SELECT booking_id, attendance_date, checked_at, method, checkout_due, checked_out_at FROM %i WHERE user_id = %d AND booking_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY attendance_date ASC, checked_at ASC',
				array_merge( array( self::get_table_name(), $user_id ), $ids )
			),
			ARRAY_A
		);

		$by_booking = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$by_booking[ ArrayValue::int( $row, 'booking_id' ) ][] = array(
				'date'       => ArrayValue::string( $row, 'attendance_date' ),
				'checked_at' => ArrayValue::int( $row, 'checked_at' ),
				'method'     => ArrayValue::string( $row, 'method' ),
				'complete'   => 0 === ArrayValue::int( $row, 'checkout_due' ) || ArrayValue::int( $row, 'checked_out_at' ) > 0,
			);
		}
		return $by_booking;
	}

	/**
	 * How many people checked in at least once, per booking, in one query
	 * (#2243): the bookings list shows it beside who the booking reaches.
	 *
	 * @param int[] $booking_ids Booking IDs.
	 * @return array<int, int> Booking ID => people present; a booking nobody attended is absent.
	 */
	public static function present_counts( array $booking_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $booking_ids ) ) ) );
		if ( array() === $ids ) {
			return array();
		}

		$wpdb = self::db();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// The IN list is one %d per id, built here; the table is bound with %i.
				'SELECT booking_id, COUNT(DISTINCT user_id) AS present FROM %i WHERE user_id IS NOT NULL AND (checkout_due = 0 OR checked_out_at IS NOT NULL) AND booking_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') GROUP BY booking_id',
				array_merge( array( self::get_table_name() ), $ids )
			),
			ARRAY_A
		);

		$counts = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$counts[ ArrayValue::int( $row, 'booking_id' ) ] = ArrayValue::int( $row, 'present' );
		}
		return $counts;
	}

	/**
	 * The attendance rows of one day of a booking.
	 *
	 * @param int    $booking_id Booking ID.
	 * @param string $date       Day (Y-m-d).
	 * @return list<AttendanceRow>
	 */
	public static function for_day( int $booking_id, string $date ): array {
		$wpdb = self::db();

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, booking_id, user_id, attendance_date, checked_at, method, marked_by, checkout_due, checked_out_at, checkout_method, checkout_by, mark_reason, entry_environment_id FROM %i WHERE booking_id = %d AND attendance_date = %s ORDER BY checked_at ASC, id ASC',
				self::get_table_name(),
				$booking_id,
				$date
			),
			ARRAY_A
		);

		return array_map( array( self::class, 'shape' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * How many attendances were recorded one way on one day (#2748).
	 *
	 * @param string $method {@see AudienceAttendanceWriter::METHOD_TERMINAL} or another method.
	 * @param string $date   Day (Y-m-d).
	 * @return int
	 */
	public static function count_by_method_on( string $method, string $date ): int {
		$wpdb = self::db();
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE attendance_date = %s AND method = %s',
				self::get_table_name(),
				$date,
				$method
			)
		);
	}

	/**
	 * Type one raw row.
	 *
	 * @param array<string, mixed> $row Raw row.
	 * @return AttendanceRow
	 */
	private static function shape( array $row ): array {
		return array(
			'id'              => ArrayValue::int( $row, 'id' ),
			'booking_id'      => ArrayValue::int( $row, 'booking_id' ),
			'user_id'         => null === ( $row['user_id'] ?? null ) ? null : ArrayValue::int( $row, 'user_id' ),
			'attendance_date' => ArrayValue::string( $row, 'attendance_date' ),
			'checked_at'      => ArrayValue::int( $row, 'checked_at' ),
			'method'          => ArrayValue::string( $row, 'method' ),
			'marked_by'       => null === ( $row['marked_by'] ?? null ) ? null : ArrayValue::int( $row, 'marked_by' ),
			'checkout_due'    => 1 === ArrayValue::int( $row, 'checkout_due' ),
			'checked_out_at'  => null === ( $row['checked_out_at'] ?? null ) ? null : ArrayValue::int( $row, 'checked_out_at' ),
			'checkout_method' => ArrayValue::string( $row, 'checkout_method' ),
			'checkout_by'     => null === ( $row['checkout_by'] ?? null ) ? null : ArrayValue::int( $row, 'checkout_by' ),
			'mark_reason'     => ArrayValue::string( $row, 'mark_reason' ),
			// The space a person entered through, on an event-wide list (#3348).
			'entry'           => null === ( $row['entry_environment_id'] ?? null ) ? null : ArrayValue::int( $row, 'entry_environment_id' ),
		);
	}
}
