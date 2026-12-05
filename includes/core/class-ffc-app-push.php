<?php
/**
 * Push notifications to the installed app, through Site PWA.
 *
 * @package FreeFormCertificate\Core
 */

declare(strict_types=1);

namespace FreeFormCertificate\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The one place this plugin sends a push notification (#3093).
 *
 * Site PWA delivers Web Push to the installed app: a consumer sends through
 * the `site_pwa_push` action and declares its kinds on `site_pwa_push_types`
 * (Site PWA's `docs/screens.md` "Sending notifications"). The modules call
 * {@see self::send()} beside the e-mail they already send, never instead of
 * it, so the hook names live here and nowhere else; without Site PWA the
 * action is not hooked and nothing happens.
 *
 * A notification shows on a locked screen, so the message names no person,
 * document, call position or appointment: it says where to look, and the
 * address opens the matching app screen. Site PWA checks, per account,
 * that the app is there for it and that it wants the kind.
 *
 * Each kind is an area a person can switch off on the app's Preferences;
 * an event names what happened inside it and picks the wording (#3152), so
 * a new event joins an existing area without a new switch.
 *
 * Decided with the maintainer on #3093: the appointment reminder obeys both
 * preferences (the dashboard's "Appointment reminder" is the master switch,
 * because the reminder is only sent while it is on; the app's kind only
 * decides whether it also reaches the app); the call, the reminder and the
 * reregistration deadline are declared on by default; the presence-device
 * notice is not declared, so the app always sends it, being a security
 * signal no switch should hide.
 */
final class AppPush {

	/**
	 * A candidate was called in a recruitment.
	 */
	public const RECRUITMENT_CALL = 'ffc_recruitment_call';

	/**
	 * A personal-calendar appointment is coming up.
	 */
	public const APPOINTMENT_REMINDER = 'ffc_appointment_reminder';

	/**
	 * A reregistration the person must complete is still open.
	 */
	public const REREGISTRATION_DEADLINE = 'ffc_reregistration_deadline';

	/**
	 * Presence was activated for the account on another device. Not
	 * declared to the app, so it is always sent.
	 */
	public const PRESENCE_DEVICE = 'ffc_presence_device';

	/**
	 * An audience booking of the person changed (#3152).
	 */
	public const AUDIENCE_BOOKING = 'ffc_audience_booking';

	/**
	 * A certificate or a quiz result of the person (#3152).
	 */
	public const CERTIFICATE = 'ffc_certificate';

	/**
	 * An announcement for the person (#3152).
	 */
	public const ANNOUNCEMENT = 'ffc_announcement';

	/**
	 * Events inside a kind (#3152). The empty event is the kind's original
	 * notice.
	 */
	public const EVENT_APPROVED     = 'approved';
	public const EVENT_CANCELLED    = 'cancelled';
	public const EVENT_PROMOTED     = 'promoted';
	public const EVENT_CREATED      = 'created';
	public const EVENT_CHANGED      = 'changed';
	public const EVENT_FORM         = 'form';
	public const EVENT_FORM_CLOSING = 'form_closing';
	public const EVENT_ISSUED       = 'issued';
	public const EVENT_GRADED       = 'graded';
	public const EVENT_RETURNED     = 'returned';
	public const EVENT_REJECTED     = 'rejected';

	/**
	 * Kind => the app screen its notification opens (the ids the dashboard
	 * and the audience module register).
	 */
	public const SCREENS = array(
		self::RECRUITMENT_CALL        => 'recruitment',
		self::APPOINTMENT_REMINDER    => 'calendar',
		self::REREGISTRATION_DEADLINE => 'reregistration',
		self::PRESENCE_DEVICE         => 'presence',
		self::AUDIENCE_BOOKING        => 'calendar',
		self::CERTIFICATE             => 'certificates',
		self::ANNOUNCEMENT            => 'messages',
	);

	/**
	 * Declare the kinds to the app. Priority 10: the app reads the list when
	 * it draws Preferences and when it delivers, long after every plugin
	 * hooked it.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_filter( 'site_pwa_push_types', array( self::class, 'types' ) );
	}

	/**
	 * The kinds a person can switch off on the app's Preferences. A label
	 * names the area only, because it sits under "On this device" on a
	 * phone and its description says the rest (#3100).
	 *
	 * @param mixed $types What the app or another plugin declared.
	 * @return mixed
	 */
	public static function types( $types ) {
		if ( ! is_array( $types ) ) {
			return $types;
		}
		$types[ self::RECRUITMENT_CALL ]        = array(
			'label'       => __( 'Recruitment calls', 'ffcertificate' ),
			'description' => __( 'When you are called in a recruitment, or a call is cancelled.', 'ffcertificate' ),
			'default'     => true,
		);
		$types[ self::APPOINTMENT_REMINDER ]    = array(
			'label'       => __( 'Appointments', 'ffcertificate' ),
			'description' => __( 'When an appointment is approved, cancelled or leaves the waiting list, and reminders while Appointment reminder is on.', 'ffcertificate' ),
			'default'     => true,
		);
		$types[ self::AUDIENCE_BOOKING ]        = array(
			'label'       => __( 'Events', 'ffcertificate' ),
			'description' => __( 'When you are booked for an event, a booking changes or is cancelled, and when a post-event form waits for you or is about to close.', 'ffcertificate' ),
			'default'     => true,
		);
		$types[ self::CERTIFICATE ]             = array(
			'label'       => __( 'Certificates', 'ffcertificate' ),
			'description' => __( 'When a certificate is issued to you or a quiz is graded.', 'ffcertificate' ),
			'default'     => true,
		);
		$types[ self::REREGISTRATION_DEADLINE ] = array(
			'label'       => __( 'Reregistration', 'ffcertificate' ),
			'description' => __( 'While a reregistration you must complete is open, and when yours is returned, approved or rejected.', 'ffcertificate' ),
			'default'     => true,
		);
		$types[ self::ANNOUNCEMENT ]            = array(
			'label'       => __( 'Announcements', 'ffcertificate' ),
			'description' => __( 'When the site sends you an announcement.', 'ffcertificate' ),
			'default'     => true,
		);
		return $types;
	}

	/**
	 * Send one kind of notification to the given accounts.
	 *
	 * @param string    $kind     One of the class constants.
	 * @param int|int[] $user_ids An account or a list of accounts.
	 * @param string    $event    One of the EVENT_* constants, or '' for the kind's own notice.
	 * @return int How many accounts it was handed to the app for.
	 */
	public static function send( string $kind, $user_ids, string $event = '' ): int {
		if ( ! self::listening() ) {
			return 0;
		}
		$message = self::message( $kind, $event );
		if ( null === $message ) {
			return 0;
		}
		$ids = array_values(
			array_unique(
				array_filter(
					array_map( 'intval', (array) $user_ids ),
					static fn( int $id ): bool => $id > 0
				)
			)
		);
		if ( array() === $ids ) {
			return 0;
		}
		do_action( 'site_pwa_push', $ids, $message, $kind );
		return count( $ids );
	}

	/**
	 * Whether anything delivers a push: Site PWA hooks the action only while
	 * it is active, so without it a caller skips the lookups a send needs.
	 *
	 * @return bool
	 */
	public static function listening(): bool {
		return false !== has_action( 'site_pwa_push' );
	}

	/**
	 * The message for a kind and an event: where to look, never who or what.
	 *
	 * @param string $kind  One of the class constants.
	 * @param string $event One of the EVENT_* constants, or ''.
	 * @return array{title: string, body: string, url: string, tag: string}|null
	 */
	public static function message( string $kind, string $event = '' ): ?array {
		$text = self::text( $kind, $event );
		if ( null === $text ) {
			return null;
		}
		return array(
			'title' => $text[0],
			'body'  => $text[1],
			'url'   => self::screen_url( self::SCREENS[ $kind ] ),
			// A newer notice of the same kind and event replaces the older one.
			'tag'   => '' === $event ? $kind : $kind . '-' . $event,
		);
	}

	/**
	 * Every kind and event that has a message, as `kind => events`.
	 *
	 * @return array<string, list<string>>
	 */
	public static function events(): array {
		return array(
			self::RECRUITMENT_CALL        => array( '', self::EVENT_CANCELLED ),
			self::APPOINTMENT_REMINDER    => array( '', self::EVENT_APPROVED, self::EVENT_CANCELLED, self::EVENT_PROMOTED ),
			self::REREGISTRATION_DEADLINE => array( '', self::EVENT_RETURNED, self::EVENT_APPROVED, self::EVENT_REJECTED ),
			self::PRESENCE_DEVICE         => array( '' ),
			self::AUDIENCE_BOOKING        => array( self::EVENT_CREATED, self::EVENT_CHANGED, self::EVENT_CANCELLED, self::EVENT_FORM, self::EVENT_FORM_CLOSING ),
			self::CERTIFICATE             => array( self::EVENT_ISSUED, self::EVENT_GRADED ),
			self::ANNOUNCEMENT            => array( '' ),
		);
	}

	/**
	 * The title and the body for a kind and an event.
	 *
	 * @param string $kind  One of the class constants.
	 * @param string $event One of the EVENT_* constants, or ''.
	 * @return array{0: string, 1: string}|null
	 */
	private static function text( string $kind, string $event ): ?array {
		switch ( $kind . '|' . $event ) {
			case self::RECRUITMENT_CALL . '|':
				return array( __( 'New recruitment call', 'ffcertificate' ), __( 'You have been called. Open the app to see the call.', 'ffcertificate' ) );
			case self::RECRUITMENT_CALL . '|' . self::EVENT_CANCELLED:
				return array( __( 'Recruitment call cancelled', 'ffcertificate' ), __( 'A call you received was cancelled. Open the app to see your calls.', 'ffcertificate' ) );
			case self::APPOINTMENT_REMINDER . '|':
				return array( __( 'Appointment reminder', 'ffcertificate' ), __( 'You have an appointment coming up. Open the app to see it.', 'ffcertificate' ) );
			case self::APPOINTMENT_REMINDER . '|' . self::EVENT_APPROVED:
				return array( __( 'Appointment confirmed', 'ffcertificate' ), __( 'An appointment of yours was approved. Open the app to see it.', 'ffcertificate' ) );
			case self::APPOINTMENT_REMINDER . '|' . self::EVENT_CANCELLED:
				return array( __( 'Appointment cancelled', 'ffcertificate' ), __( 'An appointment of yours was cancelled. Open the app to see your agenda.', 'ffcertificate' ) );
			case self::APPOINTMENT_REMINDER . '|' . self::EVENT_PROMOTED:
				return array( __( 'A place opened up', 'ffcertificate' ), __( 'You left the waiting list and have an appointment. Open the app to see it.', 'ffcertificate' ) );
			case self::REREGISTRATION_DEADLINE . '|':
				return array( __( 'Reregistration deadline', 'ffcertificate' ), __( 'Your reregistration is still open. Open the app to complete it before the deadline.', 'ffcertificate' ) );
			case self::REREGISTRATION_DEADLINE . '|' . self::EVENT_RETURNED:
				return array( __( 'Reregistration returned', 'ffcertificate' ), __( 'Your reregistration needs a correction. Open the app to see what to change.', 'ffcertificate' ) );
			case self::REREGISTRATION_DEADLINE . '|' . self::EVENT_APPROVED:
				return array( __( 'Reregistration approved', 'ffcertificate' ), __( 'Your reregistration was approved. Open the app to see it.', 'ffcertificate' ) );
			case self::REREGISTRATION_DEADLINE . '|' . self::EVENT_REJECTED:
				return array( __( 'Reregistration rejected', 'ffcertificate' ), __( 'Your reregistration was not accepted. Open the app to see why.', 'ffcertificate' ) );
			case self::PRESENCE_DEVICE . '|':
				return array( __( 'Presence on a new device', 'ffcertificate' ), __( 'Your presence was activated on another device. If it was not you, open the app and tell the event staff.', 'ffcertificate' ) );
			case self::AUDIENCE_BOOKING . '|' . self::EVENT_CREATED:
				return array( __( 'New event booking', 'ffcertificate' ), __( 'You were booked for an event. Open the app to see your agenda.', 'ffcertificate' ) );
			case self::AUDIENCE_BOOKING . '|' . self::EVENT_CHANGED:
				return array( __( 'Event booking changed', 'ffcertificate' ), __( 'An event you are booked for changed. Open the app to see the details.', 'ffcertificate' ) );
			case self::AUDIENCE_BOOKING . '|' . self::EVENT_CANCELLED:
				return array( __( 'Event booking cancelled', 'ffcertificate' ), __( 'An event you were booked for was cancelled. Open the app to see your agenda.', 'ffcertificate' ) );
			case self::AUDIENCE_BOOKING . '|' . self::EVENT_FORM:
				return array( __( 'Post-event form', 'ffcertificate' ), __( 'A form about an event you attended is waiting for you. Open the app to fill it in.', 'ffcertificate' ) );
			case self::AUDIENCE_BOOKING . '|' . self::EVENT_FORM_CLOSING:
				return array( __( 'Post-event form closing', 'ffcertificate' ), __( 'A form about an event you attended closes within a day. Open the app to fill it in.', 'ffcertificate' ) );
			case self::CERTIFICATE . '|' . self::EVENT_ISSUED:
				return array( __( 'New certificate', 'ffcertificate' ), __( 'A certificate was issued to you. Open the app to see it.', 'ffcertificate' ) );
			case self::CERTIFICATE . '|' . self::EVENT_GRADED:
				return array( __( 'Quiz graded', 'ffcertificate' ), __( 'A quiz of yours was graded. Open the app to see the result.', 'ffcertificate' ) );
			case self::ANNOUNCEMENT . '|':
				return array( __( 'New announcement', 'ffcertificate' ), __( 'The site sent you an announcement. Open the app to read it.', 'ffcertificate' ) );
		}
		return null;
	}

	/**
	 * The address of an app screen, or '' without Site PWA, which then
	 * opens the app's home.
	 *
	 * Site PWA draws a screen at `<app>/s/<id>/` and `Routes::url( 'home' )`
	 * is the app's address under the prefix the site chose; the class is
	 * asked for by name and the call is guarded, as
	 * `Frontend\CertificateCompletionLink::app_screen_url()` does.
	 *
	 * @param string $screen The screen id.
	 * @param string $routes Site PWA's routes class; a parameter so a test can name a double.
	 * @return string
	 */
	public static function screen_url( string $screen, string $routes = '\\SitePwa\\App\\Routes' ): string {
		$routes = array( $routes, 'url' );
		if ( ! is_callable( $routes ) ) {
			return '';
		}
		$home = call_user_func( $routes, 'home' );
		return is_string( $home ) && '' !== $home ? trailingslashit( $home ) . 's/' . rawurlencode( $screen ) . '/' : '';
	}
}
