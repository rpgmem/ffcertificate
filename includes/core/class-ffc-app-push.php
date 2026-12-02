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
	 * Kind => the app screen its notification opens (the ids the dashboard
	 * and the audience module register).
	 */
	public const SCREENS = array(
		self::RECRUITMENT_CALL        => 'recruitment',
		self::APPOINTMENT_REMINDER    => 'calendar',
		self::REREGISTRATION_DEADLINE => 'reregistration',
		self::PRESENCE_DEVICE         => 'presence',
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
			'description' => __( 'When you are called in a recruitment.', 'ffcertificate' ),
			'default'     => true,
		);
		$types[ self::APPOINTMENT_REMINDER ]    = array(
			'label'       => __( 'Appointments', 'ffcertificate' ),
			'description' => __( 'Only while Appointment reminder is on.', 'ffcertificate' ),
			'default'     => true,
		);
		$types[ self::REREGISTRATION_DEADLINE ] = array(
			'label'       => __( 'Reregistration', 'ffcertificate' ),
			'description' => __( 'While a reregistration you must complete is open.', 'ffcertificate' ),
			'default'     => true,
		);
		return $types;
	}

	/**
	 * Send one kind of notification to the given accounts.
	 *
	 * @param string    $kind     One of the class constants.
	 * @param int|int[] $user_ids An account or a list of accounts.
	 * @return int How many accounts it was handed to the app for.
	 */
	public static function send( string $kind, $user_ids ): int {
		if ( ! self::listening() ) {
			return 0;
		}
		$message = self::message( $kind );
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
	 * The message for a kind: where to look, never who or what.
	 *
	 * @param string $kind One of the class constants.
	 * @return array{title: string, body: string, url: string, tag: string}|null
	 */
	public static function message( string $kind ): ?array {
		switch ( $kind ) {
			case self::RECRUITMENT_CALL:
				$title = __( 'New recruitment call', 'ffcertificate' );
				$body  = __( 'You have been called. Open the app to see the call.', 'ffcertificate' );
				break;
			case self::APPOINTMENT_REMINDER:
				$title = __( 'Appointment reminder', 'ffcertificate' );
				$body  = __( 'You have an appointment coming up. Open the app to see it.', 'ffcertificate' );
				break;
			case self::REREGISTRATION_DEADLINE:
				$title = __( 'Reregistration deadline', 'ffcertificate' );
				$body  = __( 'Your reregistration is still open. Open the app to complete it before the deadline.', 'ffcertificate' );
				break;
			case self::PRESENCE_DEVICE:
				$title = __( 'Presence on a new device', 'ffcertificate' );
				$body  = __( 'Your presence was activated on another device. If it was not you, open the app and tell the event staff.', 'ffcertificate' );
				break;
			default:
				return null;
		}
		return array(
			'title' => $title,
			'body'  => $body,
			'url'   => self::screen_url( self::SCREENS[ $kind ] ),
			// A newer notice of the same kind replaces the older one.
			'tag'   => $kind,
		);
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
