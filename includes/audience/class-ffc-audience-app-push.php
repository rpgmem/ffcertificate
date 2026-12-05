<?php
/**
 * AudienceAppPush
 *
 * Tells the people on an audience booking, in the installed app, that they
 * were booked, that the booking changed or that it was cancelled (#3152).
 *
 * @package FreeFormCertificate\Audience
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

use FreeFormCertificate\Core\AppPush;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The booking half of the app's notifications.
 *
 * It listens to the booking actions, not to the e-mails, so the app hears of
 * a booking whether or not the calendar sends e-mails; each person can switch
 * the area off on the app's Preferences. The person who made the change is
 * left out, since they know.
 */
final class AudienceAppPush {

	/**
	 * Hook the booking actions.
	 *
	 * Priority 20, after the e-mail queue at the default 10, so the order of
	 * the two never matters to the e-mail's own job.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'ffc_audience_booking_created', array( __CLASS__, 'created' ), 20 );
		add_action( 'ffc_audience_booking_changed', array( __CLASS__, 'changed' ), 20 );
		add_action( 'ffc_audience_booking_cancelled', array( __CLASS__, 'cancelled' ), 20, 3 );
		add_action( 'ffc_audience_booking_overridden', array( __CLASS__, 'overridden' ), 20, 4 );
	}

	/**
	 * A booking was made.
	 *
	 * @param int $booking_id The booking.
	 * @return int How many accounts the notice was handed to the app for.
	 */
	public static function created( int $booking_id ): int {
		if ( ! AppPush::listening() ) {
			return 0;
		}
		return self::send( AudienceBookingReader::get_all_affected_users( $booking_id ), AppPush::EVENT_CREATED );
	}

	/**
	 * A booking was edited or moved.
	 *
	 * @param int $booking_id The booking.
	 * @return int How many accounts the notice was handed to the app for.
	 */
	public static function changed( int $booking_id ): int {
		if ( ! AppPush::listening() ) {
			return 0;
		}
		return self::send( AudienceBookingReader::get_all_affected_users( $booking_id ), AppPush::EVENT_CHANGED );
	}

	/**
	 * A booking was cancelled. A series cancelled together is told once,
	 * on its lead, as its e-mail is.
	 *
	 * @param int                  $booking_id The booking.
	 * @param string               $reason     Cancellation reason (unused: the notice names nothing).
	 * @param array<string, mixed> $context    `series_lead` when a series was cancelled together.
	 * @return int How many accounts the notice was handed to the app for.
	 */
	public static function cancelled( int $booking_id, string $reason = '', array $context = array() ): int {
		unset( $reason );
		if ( ! AppPush::listening() ) {
			return 0;
		}
		$lead = (int) ( $context['series_lead'] ?? 0 );
		if ( $lead > 0 && $lead !== $booking_id ) {
			return 0;
		}

		return self::send( AudienceBookingReader::get_booking_users( $booking_id ), AppPush::EVENT_CANCELLED );
	}

	/**
	 * A booking gave way to an override: cancelled when it lost every day,
	 * changed when it lost some.
	 *
	 * @param int      $booking_id     The booking that gave way.
	 * @param int      $new_booking_id The booking that took the slot (unused).
	 * @param string   $reason         The operator's reason (unused).
	 * @param string[] $lost_days      The days it lost; empty when cancelled whole.
	 * @return int How many accounts the notice was handed to the app for.
	 */
	public static function overridden( int $booking_id, int $new_booking_id = 0, string $reason = '', array $lost_days = array() ): int {
		unset( $new_booking_id, $reason );
		if ( ! AppPush::listening() ) {
			return 0;
		}

		return array() === $lost_days
			? self::send( AudienceBookingReader::get_booking_users( $booking_id ), AppPush::EVENT_CANCELLED )
			: self::send( AudienceBookingReader::get_all_affected_users( $booking_id ), AppPush::EVENT_CHANGED );
	}

	/**
	 * Hand the people to the app, the acting account left out.
	 *
	 * @param array<int, int> $user_ids The people on the booking.
	 * @param string          $event    The AppPush event.
	 * @return int How many accounts the notice was handed to the app for.
	 */
	private static function send( array $user_ids, string $event ): int {
		$actor = get_current_user_id();

		return AppPush::send(
			AppPush::AUDIENCE_BOOKING,
			array_values( array_filter( $user_ids, static fn( $id ): bool => (int) $id !== $actor ) ),
			$event
		);
	}
}
