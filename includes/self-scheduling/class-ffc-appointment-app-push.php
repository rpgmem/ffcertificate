<?php
/**
 * AppointmentAppPush
 *
 * Tells the person booked on a personal calendar, in the installed app, that
 * their appointment was approved, cancelled or left the waiting list (#3152).
 *
 * @package FreeFormCertificate\SelfScheduling
 */

declare(strict_types=1);

namespace FreeFormCertificate\SelfScheduling;

use FreeFormCertificate\Core\AppPush;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The appointment half of the app's notifications.
 *
 * It runs beside the calendar's e-mail switches, never behind them: a person
 * may switch the area off on the app's Preferences, and the calendar's choice
 * of e-mails says nothing about the app. Nobody is told of what they did
 * themselves, so a person cancelling their own appointment gets no push.
 */
final class AppointmentAppPush {

	/**
	 * The appointment events the app hears of, by the handler's event name.
	 *
	 * @var array<string, string>
	 */
	private const EVENTS = array(
		'confirmed' => AppPush::EVENT_APPROVED,
		'cancelled' => AppPush::EVENT_CANCELLED,
		'promoted'  => AppPush::EVENT_PROMOTED,
	);

	/**
	 * Tell the people booked on the given appointments, in one send.
	 *
	 * @param array<int, array<string, mixed>> $appointments Appointment rows.
	 * @param string                           $event        The handler's event: confirmed, cancelled or promoted.
	 * @return int How many accounts the notice was handed to the app for.
	 */
	public static function notify( array $appointments, string $event ): int {
		if ( ! isset( self::EVENTS[ $event ] ) || ! AppPush::listening() ) {
			return 0;
		}

		$actor    = get_current_user_id();
		$user_ids = array();
		foreach ( $appointments as $appointment ) {
			$user_id = (int) ( $appointment['user_id'] ?? 0 );
			if ( $user_id > 0 && $user_id !== $actor ) {
				$user_ids[] = $user_id;
			}
		}

		return AppPush::send( AppPush::APPOINTMENT_REMINDER, $user_ids, self::EVENTS[ $event ] );
	}
}
