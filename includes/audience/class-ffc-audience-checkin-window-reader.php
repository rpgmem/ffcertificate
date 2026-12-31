<?php
/**
 * Audience Check-in Window Reader
 *
 * Read-side of the check-in window repository (#1947). Writes live in
 * {@see AudienceCheckinWindowWriter}.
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

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Every statement in this class runs against the plugin's own ffc_audience_checkin_windows table, which WordPress exposes no API for. Nothing is cached: whether a window is open is read at the moment of a scan.
/**
 * Read operations for check-in windows.
 *
 * @phpstan-type WindowRow array{id: int, booking_id: int, window_date: string, rotation_seconds: int, opened_at: int, opened_by: int|null, closes_at: int, closed_at: int|null, closed_by: int|null, geofence_locations: list<string>}
 *
 * @since 6.42.0
 */
class AudienceCheckinWindowReader {
	use \FreeFormCertificate\Core\StaticRepositoryTrait;

	/**
	 * Check-in windows table name.
	 *
	 * @return string
	 */
	public static function get_table_name(): string {
		return self::db()->prefix . 'ffc_audience_checkin_windows';
	}

	/**
	 * Whether a window is open at a given moment: not closed by hand and not
	 * past its automatic close.
	 *
	 * @param array<string, mixed> $window Window.
	 * @phpstan-param WindowRow $window
	 * @param int                  $now    Unix time.
	 * @return bool
	 */
	public static function is_open( array $window, int $now ): bool {
		return null === $window['closed_at'] && $now < $window['closes_at'];
	}

	/**
	 * One window by ID.
	 *
	 * @param int $id Window ID.
	 * @return WindowRow|null
	 */
	public static function get( int $id ): ?array {
		$wpdb = self::db();

		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::get_table_name(), $id ),
			ARRAY_A
		);

		return is_array( $row ) ? self::shape( $row ) : null;
	}

	/**
	 * The most recent window of one day of a booking, open or not.
	 *
	 * @param int    $booking_id Booking ID.
	 * @param string $date       Day (Y-m-d).
	 * @return WindowRow|null
	 */
	public static function latest_for( int $booking_id, string $date ): ?array {
		self::settle( $booking_id, $date );
		$wpdb = self::db();

		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE booking_id = %d AND window_date = %s ORDER BY id DESC LIMIT 1',
				self::get_table_name(),
				$booking_id,
				$date
			),
			ARRAY_A
		);

		return is_array( $row ) ? self::shape( $row ) : null;
	}

	/**
	 * The window open now for one day of a booking, if any.
	 *
	 * @param int    $booking_id Booking ID.
	 * @param string $date       Day (Y-m-d).
	 * @param int    $now        Unix time.
	 * @return WindowRow|null
	 */
	public static function open_for( int $booking_id, string $date, int $now ): ?array {
		$window = self::latest_for( $booking_id, $date );

		return null !== $window && self::is_open( $window, $now ) ? $window : null;
	}

	/**
	 * The window of one day of a booking that was open at a given moment, if
	 * any: opened at or before it, and neither closed by hand nor past its
	 * automatic close by then (#2745).
	 *
	 * A terminal that read a code offline sends the moment it read it, so
	 * the question is about that moment, not about now; a day can hold more
	 * than one window when an operator closes one and opens another.
	 *
	 * @param int    $booking_id Booking ID.
	 * @param string $date       Day (Y-m-d).
	 * @param int    $at         Unix time.
	 * @return WindowRow|null
	 */
	public static function covering( int $booking_id, string $date, int $at ): ?array {
		self::settle( $booking_id, $date );
		$wpdb = self::db();

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE booking_id = %d AND window_date = %s AND opened_at <= %d ORDER BY id DESC',
				self::get_table_name(),
				$booking_id,
				$date,
				$at
			),
			ARRAY_A
		);

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$window = self::shape( $row );
			$end    = null === $window['closed_at'] ? $window['closes_at'] : min( $window['closed_at'], $window['closes_at'] );
			if ( $at < $end ) {
				return $window;
			}
		}
		return null;
	}

	/**
	 * Whether any window of one day of a booking had opened by a given
	 * moment, so a reading outside every window can say "closed" rather than
	 * "not open yet" (#2745).
	 *
	 * @param int    $booking_id Booking ID.
	 * @param string $date       Day (Y-m-d).
	 * @param int    $at         Unix time.
	 * @return bool
	 */
	public static function opened_by( int $booking_id, string $date, int $at ): bool {
		self::settle( $booking_id, $date );
		$wpdb = self::db();

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE booking_id = %d AND window_date = %s AND opened_at <= %d',
				self::get_table_name(),
				$booking_id,
				$date,
				$at
			)
		) > 0;
	}

	/**
	 * Whether a day of a booking holds any window, open or not, opened by
	 * hand or on its own. Reads the table only, so it never opens one.
	 *
	 * @param int    $booking_id Booking ID.
	 * @param string $date       Day (Y-m-d).
	 * @return bool
	 */
	public static function has_any( int $booking_id, string $date ): bool {
		return self::first_id( $booking_id, $date ) > 0;
	}

	/**
	 * The lowest window id of a day of a booking, 0 when it holds none.
	 *
	 * @param int    $booking_id Booking ID.
	 * @param string $date       Day (Y-m-d).
	 * @return int
	 */
	public static function first_id( int $booking_id, string $date ): int {
		$wpdb = self::db();

		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT MIN(id) FROM %i WHERE booking_id = %d AND window_date = %s',
				self::get_table_name(),
				$booking_id,
				$date
			)
		);
	}

	/**
	 * Open the day's window first when the event opens it on its own and its
	 * time has come (#3358), so every read of a day sees it: the projected
	 * code, the terminal, the operator's screen. Asked of the clock, never
	 * of the moment a reading names, which may be in the past.
	 *
	 * @param int    $booking_id Booking ID.
	 * @param string $date       Day (Y-m-d).
	 * @return void
	 */
	private static function settle( int $booking_id, string $date ): void {
		$booking = $booking_id > 0 ? AudienceBookingReader::get_by_id( $booking_id ) : null;
		if ( null !== $booking && AudienceCheckinPolicy::opens_itself( $booking ) ) {
			AudienceCheckinWindowWriter::open_planned( $booking, $date, time() );
		}
	}

	/**
	 * Type one raw row.
	 *
	 * @param array<string, mixed> $row Raw row.
	 * @return WindowRow
	 */
	private static function shape( array $row ): array {
		$nullable = static function ( string $key ) use ( $row ): ?int {
			return null === ( $row[ $key ] ?? null ) ? null : ArrayValue::int( $row, $key );
		};

		return array(
			'id'                 => ArrayValue::int( $row, 'id' ),
			'booking_id'         => ArrayValue::int( $row, 'booking_id' ),
			'window_date'        => ArrayValue::string( $row, 'window_date' ),
			'rotation_seconds'   => ArrayValue::int( $row, 'rotation_seconds', AudienceCheckinCode::DEFAULT_ROTATION ),
			'opened_at'          => ArrayValue::int( $row, 'opened_at' ),
			'opened_by'          => $nullable( 'opened_by' ),
			'closes_at'          => ArrayValue::int( $row, 'closes_at' ),
			'closed_at'          => $nullable( 'closed_at' ),
			'closed_by'          => $nullable( 'closed_by' ),
			'geofence_locations' => AudienceCheckinWindowWriter::location_ids( ArrayValue::string( $row, 'geofence_locations' ) ),
		);
	}
}
