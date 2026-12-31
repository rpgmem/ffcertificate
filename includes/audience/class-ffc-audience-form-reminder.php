<?php
/**
 * Audience Form Reminder
 *
 * The app's reminder that a post-event form is about to close (#3160).
 *
 * @package FreeFormCertificate\Audience
 * @since 7.2.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

use FreeFormCertificate\Core\AppPush;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sends one push per booking, in the last day of its post-event form, to
 * everyone the form would still take who has not answered.
 *
 * It runs inside the hourly invitation run ({@see AudienceFormInviteScanner}),
 * over the same bookings, and judges each person with the same
 * {@see AudiencePostEventForm::eligibility()} the form applies. It is a push
 * only: the invitation e-mail already went out, and the push follows the
 * person's "Events" switch in the app. A form open for less than
 * {@see self::MIN_WINDOW} seconds gets none, since its invitation is still
 * recent.
 *
 * A booking is reminded once: its id is kept in {@see self::OPTION} with the
 * moment its form closes, stamped before the send, and dropped once that
 * moment has passed, so the option holds only the forms still open.
 */
final class AudienceFormReminder {

	/**
	 * Booking id => when its form closes, for the bookings already reminded.
	 */
	public const OPTION = 'ffc_audience_form_reminders';

	/**
	 * How long before the form closes the reminder goes, in seconds.
	 */
	public const BEFORE = 86400;

	/**
	 * The shortest window that earns a reminder, in seconds.
	 */
	public const MIN_WINDOW = 172800;

	/**
	 * Send the reminders due at a moment.
	 *
	 * @param int $now Unix time.
	 * @return int How many accounts a reminder was handed to the app for.
	 */
	public static function scan( int $now ): int {
		// Without Site PWA nothing delivers a push, so nothing is read.
		if ( ! AppPush::listening() ) {
			return 0;
		}
		$today = wp_date( 'Y-m-d', $now );
		$from  = wp_date( 'Y-m-d', $now - AudiencePostEventForm::MAX_WINDOW_DAYS * DAY_IN_SECONDS );
		if ( ! is_string( $today ) || ! is_string( $from ) ) {
			return 0;
		}

		$raw      = get_option( self::OPTION, array() );
		$stored   = self::still_open( $raw, $now );
		$reminded = $stored;
		$sent     = 0;
		// A date of a weekly series stands for its first, which holds the form (#3359).
		foreach ( AudienceSeriesCertificate::owners( AudienceBookingReader::ended_between( $from, $today ) ) as $booking ) {
			$booking_id = (int) ( $booking->id ?? 0 );
			if ( isset( $reminded[ $booking_id ] ) ) {
				continue;
			}
			$closes = self::due( $booking, $now );
			if ( 0 === $closes ) {
				continue;
			}

			// Stamped before the send: this runs on wp-cron, inside a visitor's
			// request, and a timeout after the push must not send it twice.
			$reminded[ $booking_id ] = $closes;
			update_option( self::OPTION, $reminded, false );
			$sent += AppPush::send( AppPush::AUDIENCE_BOOKING, self::recipients( $booking, $now ), AppPush::EVENT_FORM_CLOSING );
		}

		if ( $reminded === $stored && $stored !== $raw ) {
			// Nothing new, but forms closed since: keep only the open ones.
			update_option( self::OPTION, $stored, false );
		}

		return $sent;
	}

	/**
	 * When a booking's form closes, if its reminder is due now; 0 otherwise.
	 *
	 * @param object $booking Booking row.
	 * @param int    $now     Unix time.
	 * @return int
	 */
	public static function due( object $booking, int $now ): int {
		if ( AudienceSeriesCertificate::cancelled( $booking ) ) {
			return 0;
		}
		$settings = AudiencePostEventForm::settings( $booking );
		if ( ! AudiencePostEventForm::is_form( $settings['form_id'] ) ) {
			return 0;
		}
		$opens  = AudiencePostEventForm::opens_at( $booking );
		$closes = AudiencePostEventForm::closes_at( $booking, $settings['window_days'] );
		if ( 0 === $opens || $closes - $opens < self::MIN_WINDOW ) {
			return 0;
		}
		if ( $now < $closes - self::BEFORE || $now >= $closes ) {
			return 0;
		}
		return $closes;
	}

	/**
	 * Everyone on a booking the form would take now who has not answered,
	 * or nobody when no published page embeds the form, since the screen
	 * the push opens would then have no form to offer.
	 *
	 * @param object $booking Booking row.
	 * @param int    $now     Unix time.
	 * @return list<int>
	 */
	public static function recipients( object $booking, int $now ): array {
		$booking_id   = (int) ( $booking->id ?? 0 );
		$settings     = AudiencePostEventForm::settings( $booking );
		$participants = AudiencePostEventForm::people( $booking );
		$answers      = AudienceFormInviteReader::answers( $booking_id );

		$out = array();
		foreach ( $participants as $user_id ) {
			$user_id = (int) $user_id;
			if ( isset( $answers[ $user_id ] ) || true !== AudiencePostEventForm::eligibility( $booking, $user_id, $now, $participants ) ) {
				continue;
			}
			if ( array() === $out && '' === AudienceFormInviteMailer::link( $booking_id, $user_id, $settings['form_id'] ) ) {
				return array();
			}
			$out[] = $user_id;
		}
		return $out;
	}

	/**
	 * The bookings already reminded whose form is still open.
	 *
	 * @param mixed $stored The option's value.
	 * @param int   $now    Unix time.
	 * @return array<int, int>
	 */
	private static function still_open( $stored, int $now ): array {
		$out = array();
		foreach ( is_array( $stored ) ? $stored : array() as $booking_id => $closes ) {
			if ( (int) $closes > $now ) {
				$out[ (int) $booking_id ] = (int) $closes;
			}
		}
		return $out;
	}
}
