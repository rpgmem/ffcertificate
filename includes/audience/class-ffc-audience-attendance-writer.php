<?php
/**
 * Audience Attendance Writer
 *
 * Write-side of the attendance repository (#1947). Reads live in
 * {@see AudienceAttendanceReader}.
 *
 * @package FreeFormCertificate\Audience
 * @since 6.42.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Every statement in this class runs against the plugin's own ffc_audience_attendance table, which WordPress exposes no API for; its reader caches nothing.
/**
 * Write operations for attendance records.
 *
 * @since 6.42.0
 */
class AudienceAttendanceWriter {
	use \FreeFormCertificate\Core\StaticRepositoryTrait;

	/**
	 * Recorded now.
	 *
	 * @var string
	 */
	public const RECORDED = \FreeFormCertificate\Core\Attendance::RECORDED;

	/**
	 * Already recorded for that day; nothing was written.
	 *
	 * @var string
	 */
	public const ALREADY = \FreeFormCertificate\Core\Attendance::ALREADY;

	/**
	 * The write failed.
	 *
	 * @var string
	 */
	public const FAILED = \FreeFormCertificate\Core\Attendance::FAILED;

	/**
	 * Check-in by the participant's own scan.
	 *
	 * @var string
	 */
	public const METHOD_QR = \FreeFormCertificate\Core\Attendance::METHOD_QR;

	/**
	 * Marked by an operator.
	 *
	 * @var string
	 */
	public const METHOD_MANUAL = \FreeFormCertificate\Core\Attendance::METHOD_MANUAL;

	/**
	 * Read by a self-service terminal (#2740).
	 *
	 * @var string
	 */
	public const METHOD_TERMINAL = \FreeFormCertificate\Core\Attendance::METHOD_TERMINAL;

	/**
	 * Record a person present on one day of a booking.
	 *
	 * Once per day is the table's unique key, not a read before the write: two
	 * scans arriving together cannot both insert, and the second reads as
	 * {@see self::ALREADY}.
	 *
	 * @param int      $booking_id Booking ID.
	 * @param int      $user_id    User ID.
	 * @param string   $date       Day (Y-m-d).
	 * @param string   $method     {@see self::METHOD_QR}, {@see self::METHOD_MANUAL} or {@see self::METHOD_TERMINAL}.
	 * @param int|null $marked_by    Operator who marked it, for a manual mark.
	 * @param int      $now          Unix time of the check-in.
	 * @param bool     $checkout_due Whether the day counts only once the person checks out (#2974).
	 * @param string   $reason       Why an operator marked it after the check-in window closed (#3240), or ''.
	 * @param int|null $entry        The space the person entered through, on an event-wide list (#3348), or null.
	 * @return string One of the result constants.
	 */
	public static function record( int $booking_id, int $user_id, string $date, string $method, ?int $marked_by, int $now, bool $checkout_due = false, string $reason = '', ?int $entry = null ): string {
		// An unknown method is refused rather than stored as a QR check-in,
		// which is what it used to fall back to before a third method existed.
		if ( $booking_id <= 0 || $user_id <= 0 || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) || ! \FreeFormCertificate\Core\Attendance::is_method( $method ) ) {
			return self::FAILED;
		}

		global $wpdb;

		$table = AudienceAttendanceReader::get_table_name();

		// A day that waits on its check-out says so (#2974); any other row
		// keeps the column's default.
		$columns = 'booking_id, user_id, attendance_date, checked_at, method' . ( null === $marked_by ? '' : ', marked_by' ) . ( $checkout_due ? ', checkout_due' : '' ) . ( '' === $reason ? '' : ', mark_reason' ) . ( null === $entry ? '' : ', entry_environment_id' );
		$values  = array( $booking_id, $user_id, $date, $now, $method );
		$formats = '%d, %d, %s, %d, %s';
		if ( null !== $marked_by ) {
			$values[] = $marked_by;
			$formats .= ', %d';
		}
		if ( $checkout_due ) {
			$values[] = 1;
			$formats .= ', %d';
		}
		if ( '' !== $reason ) {
			$values[] = $reason;
			$formats .= ', %s';
		}
		if ( null !== $entry ) {
			$values[] = $entry;
			$formats .= ', %d';
		}
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $columns and $formats are built above from literals only, one placeholder per value.
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i ({$columns}) VALUES ({$formats})", $table, ...$values ) );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		if ( false === $inserted ) {
			return self::FAILED;
		}
		if ( 0 === $inserted ) {
			return self::ALREADY;
		}

		// The actor is whoever marked it: the operator by hand, the person
		// themself by QR or at a terminal (#2340). A mark made after the
		// window closed carries its reason (#3240).
		$details = array(
			'booking_id'     => $booking_id,
			'target_user_id' => $user_id,
			'date'           => $date,
			'method'         => $method,
		);
		if ( '' !== $reason ) {
			$details['reason'] = $reason;
		}
		\FreeFormCertificate\Core\ActivityLog::log(
			'attendance_recorded',
			\FreeFormCertificate\Core\ActivityLog::LEVEL_INFO,
			$details,
			$marked_by ?? $user_id
		);

		return self::RECORDED;
	}

	/**
	 * Record a person's check-out on one day of a booking (#2974).
	 *
	 * Only a row that waits on its check-out takes one, once: the condition is
	 * in the UPDATE, so two readings arriving together record one check-out
	 * and the second reads as {@see self::ALREADY}. Whether the moment meets
	 * the event's rule is the caller's to decide, before calling this.
	 *
	 * @param int      $booking_id  Booking ID.
	 * @param int      $user_id     User ID.
	 * @param string   $date        Day (Y-m-d).
	 * @param string   $method      {@see self::METHOD_QR}, {@see self::METHOD_MANUAL} or {@see self::METHOD_TERMINAL}.
	 * @param int|null $checkout_by Operator who recorded it by hand, or null.
	 * @param int      $at          Unix time of the check-out.
	 * @return string {@see self::RECORDED}, {@see self::ALREADY} (already out, or no check-out due) or {@see self::FAILED}.
	 */
	public static function check_out( int $booking_id, int $user_id, string $date, string $method, ?int $checkout_by, int $at ): string {
		if ( $booking_id <= 0 || $user_id <= 0 || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) || ! \FreeFormCertificate\Core\Attendance::is_method( $method ) ) {
			return self::FAILED;
		}

		global $wpdb;

		// NULLIF stores no operator for a check-out the person made.
		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET checked_out_at = %d, checkout_method = %s, checkout_by = NULLIF(%d, 0) WHERE booking_id = %d AND user_id = %d AND attendance_date = %s AND checkout_due = 1 AND checked_out_at IS NULL',
				AudienceAttendanceReader::get_table_name(),
				$at,
				$method,
				$checkout_by ?? 0,
				$booking_id,
				$user_id,
				$date
			)
		);

		if ( false === $updated ) {
			return self::FAILED;
		}
		if ( 0 === $updated ) {
			return self::ALREADY;
		}

		\FreeFormCertificate\Core\ActivityLog::log(
			'attendance_checked_out',
			\FreeFormCertificate\Core\ActivityLog::LEVEL_INFO,
			array(
				'booking_id'     => $booking_id,
				'target_user_id' => $user_id,
				'date'           => $date,
				'method'         => $method,
			),
			$checkout_by ?? $user_id
		);

		return self::RECORDED;
	}

	/**
	 * Remove a person's attendance on one day of a booking (an operator's
	 * correction).
	 *
	 * @param int    $booking_id Booking ID.
	 * @param int    $user_id    User ID.
	 * @param string $date       Day (Y-m-d).
	 * @param string $reason     Why it was removed after the check-in window closed (#3240), or ''.
	 * @return bool Whether a row was removed.
	 */
	public static function remove( int $booking_id, int $user_id, string $date, string $reason = '' ): bool {
		$removed = self::db()->delete(
			AudienceAttendanceReader::get_table_name(),
			array(
				'booking_id'      => $booking_id,
				'user_id'         => $user_id,
				'attendance_date' => $date,
			),
			array( '%d', '%d', '%s' )
		);

		if ( ! is_int( $removed ) || $removed <= 0 ) {
			return false;
		}

		$details = array(
			'booking_id'     => $booking_id,
			'target_user_id' => $user_id,
			'date'           => $date,
		);
		if ( '' !== $reason ) {
			$details['reason'] = $reason;
		}
		\FreeFormCertificate\Core\ActivityLog::log(
			'attendance_removed',
			\FreeFormCertificate\Core\ActivityLog::LEVEL_INFO,
			$details,
			get_current_user_id()
		);

		return true;
	}
}
