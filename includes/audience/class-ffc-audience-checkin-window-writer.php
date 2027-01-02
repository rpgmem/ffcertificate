<?php
/**
 * Audience Check-in Window Writer
 *
 * Write-side of the check-in window repository (#1947). Reads live in
 * {@see AudienceCheckinWindowReader}.
 *
 * @package FreeFormCertificate\Audience
 * @since 6.42.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Every statement in this class runs against the plugin's own ffc_audience_checkin_windows table, which WordPress exposes no API for; its reader caches nothing.
/**
 * Write operations for check-in windows.
 *
 * @since 6.42.0
 */
class AudienceCheckinWindowWriter {
	use \FreeFormCertificate\Core\StaticRepositoryTrait;

	/**
	 * How long after the day's end time a window closes by itself, when the
	 * event sets no time of its own.
	 *
	 * @var int
	 */
	public const AUTO_CLOSE_GRACE = AudienceCheckinPolicy::CLOSES_AFTER * 60;

	/**
	 * When a window opened for one day of a booking closes by itself: the
	 * event's closing distance after that day's end time (30 minutes unless
	 * the event sets its own, #2782), read in the site's timezone. An all-day
	 * booking ends when its space closes that day (#3378).
	 *
	 * @param object $booking Booking row.
	 * @param string $date    Day (Y-m-d).
	 * @return int Unix time.
	 */
	public static function auto_close_at( object $booking, string $date ): int {
		return self::day_moment( $booking, $date, 'end_time' ) + AudienceCheckinPolicy::closes_after( $booking ) * 60;
	}

	/**
	 * The earliest moment check-in may open for one day of a booking: the
	 * event's opening distance before that day's start (the start itself
	 * unless the event sets its own, #2782). An all-day booking starts when
	 * its space opens that day (#3378).
	 *
	 * @param object $booking Booking row.
	 * @param string $date    Day (Y-m-d).
	 * @return int Unix time.
	 */
	public static function planned_open_at( object $booking, string $date ): int {
		return self::day_moment( $booking, $date, 'start_time' ) - AudienceCheckinPolicy::opens_before( $booking ) * 60;
	}

	/**
	 * A day's start or end time as a moment in the site's timezone.
	 *
	 * @param object $booking Booking row.
	 * @param string $date    Day (Y-m-d).
	 * @param string $which   `start_time` or `end_time`.
	 * @return int Unix time.
	 */
	public static function day_moment( object $booking, string $date, string $which ): int {
		$fallback = 'start_time' === $which ? '00:00' : '23:59';
		if ( ! empty( $booking->is_all_day ) ) {
			// An all-day event takes the space's hours that day, as its booking does (#3378).
			$environment_id = (int) ( $booking->environment_id ?? 0 );
			$time           = $environment_id > 0 ? AudienceBookingRules::all_day_window( $environment_id, $date )[ 'start_time' === $which ? 'start' : 'end' ] : $fallback;
		} else {
			$time = (string) ( AudienceBookingRules::stored_day_times( $booking, $date )[ $which ] ?? '' );
		}
		if ( ! preg_match( '/^\d{2}:\d{2}$/', $time ) ) {
			$time = $fallback;
		}

		$moment = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i', $date . ' ' . $time, wp_timezone() );
		return false === $moment ? time() : $moment->getTimestamp();
	}

	/**
	 * Open check-in for one day of a booking.
	 *
	 * A window still open for that day is closed first, so a day has at most
	 * one open window and a reopened day gets a new id, which invalidates
	 * every code shown under the old one.
	 *
	 * @param int      $booking_id Booking ID.
	 * @param string   $date       Day (Y-m-d).
	 * @param int      $rotation   Seconds between codes ({@see AudienceCheckinCode::ROTATIONS}).
	 * @param int      $closes_at  Automatic close (Unix time).
	 * @param int|null $opened_by  Operator.
	 * @param int      $now        Unix time.
	 * @param string[] $geofence   Saved geofence location ids a check-in must fall inside; empty for none.
	 * @return int The new window's ID, or 0 on failure.
	 */
	public static function open( int $booking_id, string $date, int $rotation, int $closes_at, ?int $opened_by, int $now, array $geofence = array() ): int {
		if ( $booking_id <= 0 || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) || $closes_at <= $now ) {
			return 0;
		}

		$current = AudienceCheckinWindowReader::open_for( $booking_id, $date, $now );
		if ( null !== $current ) {
			self::close( $current['id'], $opened_by, $now );
		}

		$wpdb   = self::db();
		$data   = array(
			'booking_id'       => $booking_id,
			'window_date'      => $date,
			'rotation_seconds' => AudienceCheckinCode::normalize_rotation( $rotation ),
			'opened_at'        => $now,
			'closes_at'        => $closes_at,
		);
		$format = array( '%d', '%s', '%d', '%d', '%d' );
		if ( null !== $opened_by ) {
			$data['opened_by'] = $opened_by;
			$format[]          = '%d';
		}
		$locations = implode( ',', self::location_ids( implode( ',', $geofence ) ) );
		if ( '' !== $locations ) {
			$data['geofence_locations'] = $locations;
			$format[]                   = '%s';
		}

		$inserted = $wpdb->insert( AudienceCheckinWindowReader::get_table_name(), $data, $format );
		if ( false === $inserted ) {
			return 0;
		}
		$id = (int) $wpdb->insert_id;

		\FreeFormCertificate\Core\ActivityLog::log(
			'checkin_window_opened',
			\FreeFormCertificate\Core\ActivityLog::LEVEL_INFO,
			array(
				'window_id'  => $id,
				'booking_id' => $booking_id,
				'date'       => $date,
				'closes_at'  => $closes_at,
			),
			$opened_by ?? 0
		);

		return $id;
	}

	/**
	 * Open the day's window of an event that opens it on its own (#3358),
	 * when its opening time has come and nobody opened or closed one that
	 * day: a window an operator touched decides the day.
	 *
	 * The window opens at its planned time, not at the moment somebody
	 * first asked, so a terminal reading made offline since then falls
	 * inside it. Its areas are the location of the booking's space, so a
	 * space without one checks no position. Nothing runs on a schedule: the
	 * first read of the day opens it, and a day nobody read stays without
	 * one for a day after it closes, which is as far back as a reading is
	 * sent.
	 *
	 * Two requests can both find the day empty. Each inserts, then keeps
	 * the day's lowest id: the later insert reads the earlier one and
	 * removes its own, so every request ends on the same window.
	 *
	 * @param object $booking Booking row.
	 * @param string $date    Day (Y-m-d).
	 * @param int    $now     Unix time.
	 * @return int The window's ID, or 0 when the day opens none on its own.
	 */
	public static function open_planned( object $booking, string $date, int $now ): int {
		$booking_id = (int) ( $booking->id ?? 0 );
		if ( $booking_id <= 0 || 'active' !== ( $booking->status ?? '' ) || ! AudienceCheckinPolicy::opens_itself( $booking ) ) {
			return 0;
		}
		$opens  = self::planned_open_at( $booking, $date );
		$closes = self::auto_close_at( $booking, $date );
		if ( $now < $opens || $now >= $closes + DAY_IN_SECONDS || $closes <= $opens ) {
			return 0;
		}
		if ( ! in_array( $date, AudienceAttendanceRule::counted_days( $booking ), true ) || AudienceCheckinWindowReader::has_any( $booking_id, $date ) ) {
			return 0;
		}

		$wpdb   = self::db();
		$table  = AudienceCheckinWindowReader::get_table_name();
		$data   = array(
			'booking_id'       => $booking_id,
			'window_date'      => $date,
			'rotation_seconds' => AudienceCheckinCode::DEFAULT_ROTATION,
			'opened_at'        => $opens,
			'closes_at'        => $closes,
		);
		$format = array( '%d', '%s', '%d', '%d', '%d' );
		$area   = self::space_location( $booking );
		if ( '' !== $area ) {
			$data['geofence_locations'] = $area;
			$format[]                   = '%s';
		}
		if ( false === $wpdb->insert( $table, $data, $format ) ) {
			return 0;
		}
		$id    = (int) $wpdb->insert_id;
		$first = AudienceCheckinWindowReader::first_id( $booking_id, $date );
		if ( $first > 0 && $first !== $id ) {
			$wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) );
			return $first;
		}

		\FreeFormCertificate\Core\ActivityLog::log(
			'checkin_window_opened',
			\FreeFormCertificate\Core\ActivityLog::LEVEL_INFO,
			array(
				'window_id'  => $id,
				'booking_id' => $booking_id,
				'date'       => $date,
				'closes_at'  => $closes,
				'automatic'  => 1,
			),
			0
		);

		return $id;
	}

	/**
	 * The saved location of the booking's space, when it has one the
	 * geofence registry still knows.
	 *
	 * @param object $booking Booking row.
	 * @return string Location id, or '' for none.
	 */
	public static function space_location( object $booking ): string {
		$environment = AudienceEnvironmentRepository::get_by_id( (int) ( $booking->environment_id ?? 0 ) );
		$location    = null === $environment ? '' : trim( (string) ( $environment->location_id ?? '' ) );
		if ( '' === $location ) {
			return '';
		}
		foreach ( \FreeFormCertificate\Security\GeofenceLocationRegistry::get_all() as $known ) {
			if ( (string) ( $known['id'] ?? '' ) === $location ) {
				return $location;
			}
		}
		return '';
	}

	/**
	 * The geofence location ids a stored list names: trimmed, without empty
	 * or duplicate entries, and only the characters a registry id is made of.
	 *
	 * @param string $stored Comma-separated ids.
	 * @return list<string>
	 */
	public static function location_ids( string $stored ): array {
		$ids = array();
		foreach ( explode( ',', $stored ) as $id ) {
			$id = trim( $id );
			if ( '' !== $id && preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $id ) && ! in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	/**
	 * Close a window by hand. A window already closed is left as it was.
	 *
	 * @param int      $id        Window ID.
	 * @param int|null $closed_by Operator.
	 * @param int      $now       Unix time.
	 * @return bool Whether the window was open and is now closed.
	 */
	public static function close( int $id, ?int $closed_by, int $now ): bool {
		global $wpdb;

		$updated = null === $closed_by
			? $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET closed_at = %d WHERE id = %d AND closed_at IS NULL',
					AudienceCheckinWindowReader::get_table_name(),
					$now,
					$id
				)
			)
			: $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET closed_at = %d, closed_by = %d WHERE id = %d AND closed_at IS NULL',
					AudienceCheckinWindowReader::get_table_name(),
					$now,
					$closed_by,
					$id
				)
			);

		if ( ! is_int( $updated ) || $updated <= 0 ) {
			return false;
		}

		// A window that closes by itself at its end writes nothing: only a
		// close somebody asked for is an event (#2340).
		\FreeFormCertificate\Core\ActivityLog::log(
			'checkin_window_closed',
			\FreeFormCertificate\Core\ActivityLog::LEVEL_INFO,
			array( 'window_id' => $id ),
			$closed_by ?? 0
		);

		return true;
	}
}
