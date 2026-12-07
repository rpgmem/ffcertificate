<?php
/**
 * RecruitmentAppHome
 *
 * A candidate's next recruitment call on the installable app's Home (#3160).
 *
 * @package FreeFormCertificate\Recruitment
 * @since   7.2.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Recruitment;

use FreeFormCertificate\Core\DateFormatter;
use FreeFormCertificate\Core\SettingsReader;
use FreeFormCertificate\Shortcodes\AppHome;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Answers Site PWA's `site_pwa_home` with the earliest active call as a
 * "Next commitment" candidate. Site PWA shows the candidate whose
 * `starts_at` is the earliest still ahead, so a call and an event booking
 * compete by date, whichever module added them.
 *
 * The module answers the filter itself rather than `AppHome` reading it,
 * because the Recruitment module already depends on Shortcodes and the
 * opposite edge would close a cycle (`CLAUDE.md` "The guards").
 */
final class RecruitmentAppHome {

	/**
	 * The version of Site PWA's home contract this class speaks.
	 */
	public const API_VERSION = 1;

	/**
	 * The app screen that lists the calls ("My Calls").
	 */
	public const SCREEN = 'recruitment';

	/**
	 * Hook the home filter. Priority 10, as `AppHome`: the card is appended
	 * as a candidate, so the order between the two does not matter.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_filter( 'site_pwa_home', array( self::class, 'feed' ), 10, 3 );
	}

	/**
	 * Add the call to what the app was handed.
	 *
	 * @param mixed $home The app's home items.
	 * @param mixed $user The signed-in user.
	 * @param mixed $api  The contract version the app speaks.
	 * @return mixed
	 */
	public static function feed( $home, $user = null, $api = 0 ) {
		if ( self::API_VERSION !== (int) $api || ! is_array( $home ) || ! $user instanceof \WP_User || $user->ID <= 0 ) {
			return $home;
		}
		if ( ! SettingsReader::module_enabled( 'recruitment' ) ) {
			return $home;
		}
		$card = self::card( RecruitmentDashboardSection::next_call( (int) $user->ID, time() ) );
		if ( null === $card ) {
			return $home;
		}
		return AppHome::merge( $home, array( 'next' => $card ) );
	}

	/**
	 * The "Next commitment" card of a call, or null without one.
	 *
	 * The presentation is a wall-clock date and time (Category B), read in
	 * the site's timezone for `starts_at`; `meta` is what the person reads.
	 *
	 * @param array{call_id: int, subject: string, notice: string, date: string, time: string}|null $call From {@see RecruitmentDashboardSection::next_call()}.
	 * @return array{title: string, starts_at: int, meta: string, actions: list<array<string, mixed>>}|null
	 */
	public static function card( ?array $call ): ?array {
		if ( null === $call || $call['call_id'] <= 0 ) {
			return null;
		}
		$date = DateFormatter::format_wallclock_date( $call['date'] );
		$time = DateFormatter::format_wallclock_time( $call['time'] );
		return array(
			/* translators: %s: the subject of the recruitment the person was called for */
			'title'     => sprintf( __( 'Recruitment call: %s', 'ffcertificate' ), $call['subject'] ),
			'starts_at' => AppHome::starts_at(
				array(
					'booking_date' => $call['date'],
					'start_time'   => $call['time'],
				)
			),
			'meta'      => implode( ' · ', array_filter( array( $call['notice'], $date, $time ), static fn( string $part ): bool => '' !== $part ) ),
			'actions'   => array(
				array(
					'label'   => __( 'Add to calendar', 'ffcertificate' ),
					'url'     => RecruitmentCallIcs::url( $call['call_id'] ),
					'icon'    => 'calendar',
					'primary' => true,
				),
				array(
					'label'  => __( 'Details', 'ffcertificate' ),
					'screen' => self::SCREEN,
				),
			),
		);
	}
}
