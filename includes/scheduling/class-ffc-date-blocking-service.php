<?php
/**
 * Date Blocking Service
 *
 * Shared service for checking if dates are blocked/holidays across both
 * self-scheduling and audience scheduling systems.
 *
 * Provides a unified API while delegating to system-specific repositories.
 *
 * @package FreeFormCertificate\Scheduling
 * @since 4.6.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Scheduling;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Service class for date blocking operations.
 */
class DateBlockingService {

	/**
	 * Check if a date is a global holiday (applies to all calendars/schedules).
	 *
	 * Global holidays are stored in wp_options as ffc_global_holidays.
	 *
	 * @param string $date Date (Y-m-d).
	 * @return bool
	 */
	public static function is_global_holiday( string $date ): bool {
		$holidays = get_option( 'ffc_global_holidays', array() );

		if ( ! is_array( $holidays ) || empty( $holidays ) ) {
			return false;
		}

		foreach ( $holidays as $holiday ) {
			if ( isset( $holiday['date'] ) && $holiday['date'] === $date ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get all global holidays, optionally filtered by date range.
	 *
	 * @param string|null $start_date Optional start date filter (Y-m-d).
	 * @param string|null $end_date Optional end date filter (Y-m-d).
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_global_holidays( ?string $start_date = null, ?string $end_date = null ): array {
		$holidays = get_option( 'ffc_global_holidays', array() );

		if ( ! is_array( $holidays ) ) {
			return array();
		}

		if ( $start_date || $end_date ) {
			$holidays = array_filter(
				$holidays,
				function ( $h ) use ( $start_date, $end_date ) {
					if ( ! isset( $h['date'] ) ) {
						return false;
					}
					if ( $start_date && $h['date'] < $start_date ) {
						return false;
					}
					if ( $end_date && $h['date'] > $end_date ) {
						return false;
					}
					return true;
				}
			);
		}

		return array_values( $holidays );
	}

	/**
	 * Check if a date is blocked for self-scheduling.
	 *
	 * Delegates to BlockedDateRepository if available.
	 *
	 * @param int         $calendar_id Calendar ID.
	 * @param string      $date Date (Y-m-d).
	 * @param string|null $time Optional time (H:i:s).
	 * @return bool
	 */
	public static function is_self_scheduling_blocked( int $calendar_id, string $date, ?string $time = null ): bool {
		if ( ! class_exists( '\FreeFormCertificate\Repositories\BlockedDateRepository' ) ) {
			return false;
		}

		$repo = new \FreeFormCertificate\Repositories\BlockedDateRepository();
		return $repo->isDateBlocked( $calendar_id, $date, $time );
	}

	/**
	 * Check if a date is a holiday for an audience schedule.
	 *
	 * Nothing in the plugin calls this: the audience code asks its own
	 * repository. It stays for a third party until the removal release, and
	 * names the repository as a string, resolved at run time, because this
	 * shared service sits below Audience and must not bind to it (#3029).
	 *
	 * @deprecated 7.0.0 Use `Audience\AudienceEnvironmentRepository::is_holiday()`.
	 * @removal 7.2.0
	 *
	 * @param int    $environment_id Environment ID.
	 * @param string $date Date (Y-m-d).
	 * @return bool
	 */
	public static function is_audience_holiday( int $environment_id, string $date ): bool {
		$repository = 'FreeFormCertificate\\Audience\\AudienceEnvironmentRepository';

		_deprecated_function( __METHOD__, '7.0.0', 'FreeFormCertificate\\Audience\\AudienceEnvironmentRepository::is_holiday()' );

		if ( ! class_exists( $repository ) ) {
			return false;
		}

		return (bool) call_user_func( array( $repository, 'is_holiday' ), $environment_id, $date );
	}
}
