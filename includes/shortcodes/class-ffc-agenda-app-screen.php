<?php
/**
 * AgendaAppScreen
 *
 * The Calendar screen of the installable app (#2781): the person's personal
 * appointments and audience bookings, the next one highlighted and the rest
 * by month, with what to do next on each, and the calendars they can book
 * (#3221). It is drawn with Site PWA's screen components. It reads the same two routes as the
 * dashboard, so every rule about what a person sees stays in one place.
 *
 * @package FreeFormCertificate\Shortcodes
 * @since   7.0.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Shortcodes;

use FreeFormCertificate\Audience\AudienceAppScreens;
use FreeFormCertificate\Audience\AudiencePresenceEvents;
use FreeFormCertificate\Audience\AudienceScheduleRepository;
use FreeFormCertificate\Core\AssetHelper;
use FreeFormCertificate\Core\DateFormatter;
use FreeFormCertificate\Core\ShortcodePage;
use FreeFormCertificate\Core\SettingsReader;
use FreeFormCertificate\SelfScheduling\NextFreeSlot;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Draws the app's Calendar screen; the dashboard outside the app keeps its
 * tables.
 */
final class AgendaAppScreen {

	/**
	 * The most calendars the Book view lists.
	 */
	public const BOOK_LIMIT = 20;

	/**
	 * The screen's markup, with its sheet and script enqueued.
	 *
	 * @param array<int, string> $tabs The dashboard tabs this person sees
	 *                                 among `appointments` and `audience`.
	 * @return string
	 */
	public static function render( array $tabs ): string {
		AssetHelper::enqueue_common_style();
		AssetHelper::enqueue_dark_mode();

		$suffix = AssetHelper::asset_suffix();
		wp_enqueue_style(
			'ffc-app-agenda',
			FFC_PLUGIN_URL . "assets/css/ffc-app-agenda{$suffix}.css",
			array( 'ffc-common' ),
			FFC_VERSION
		);
		wp_enqueue_script(
			'ffc-app-agenda',
			FFC_PLUGIN_URL . "assets/js/ffc-app-agenda{$suffix}.js",
			array(),
			FFC_VERSION,
			true
		);

		$routes = array();
		if ( in_array( 'appointments', $tabs, true ) ) {
			$routes['appointments'] = esc_url_raw( rest_url( 'ffc/v1/user/appointments' ) );
		}
		if ( in_array( 'audience', $tabs, true ) ) {
			$routes['audience'] = esc_url_raw( rest_url( 'ffc/v1/user/audience-bookings' ) );
		}

		wp_localize_script(
			'ffc-app-agenda',
			'ffcAppAgenda',
			array(
				'routes'   => $routes,
				'nonce'    => wp_create_nonce( 'wp_rest' ),
				'today'    => current_time( 'Y-m-d' ),
				'dates'    => DateFormatter::script_config(),
				'presence' => self::presents(),
				'book'     => array_merge(
					in_array( 'appointments', $tabs, true ) ? self::bookable() : array(),
					in_array( 'audience', $tabs, true ) ? self::audience_bookable() : array()
				),
				'forms'    => self::forms(),
				'nextDays' => NextFreeSlot::DAYS,
				'strings'  => array(
					'loading'    => __( 'Loading your calendar…', 'ffcertificate' ),
					'failed'     => __( 'Your calendar could not be loaded. Check the connection and try again.', 'ffcertificate' ),
					'next'       => __( 'Next booking', 'ffcertificate' ),
					'today'      => __( 'Today', 'ffcertificate' ),
					'tomorrow'   => __( 'Tomorrow', 'ffcertificate' ),
					'confirmed'  => __( 'Confirmed', 'ffcertificate' ),
					'enrolled'   => __( 'Enrolled', 'ffcertificate' ),
					'pending'    => __( 'Pending', 'ffcertificate' ),
					'presence'   => __( 'Presence QR', 'ffcertificate' ),
					/* translators: %s: when the post-event form closes */
					'form'       => __( 'Fill in the form · until %s', 'ffcertificate' ),
					'receipt'    => __( 'Receipt', 'ffcertificate' ),
					'toCalendar' => __( 'Add to calendar', 'ffcertificate' ),
					'noBook'     => __( 'No calendar is open for booking here. Book from the calendar\'s page on the site.', 'ffcertificate' ),
					'personal'   => __( 'Appointments', 'ffcertificate' ),
					'rooms'      => __( 'Rooms and spaces', 'ffcertificate' ),
					/* translators: %s: the day and time of the calendar's next free slot */
					'nextFree'   => __( 'Next free: %s', 'ffcertificate' ),
					/* translators: %s: a time of day */
					'todayAt'    => __( 'today, %s', 'ffcertificate' ),
					/* translators: %d: how many days ahead were searched */
					'noneFree'   => __( 'Nothing free in the next %d days', 'ffcertificate' ),
					'groups'     => __( 'You can book for groups', 'ffcertificate' ),
					'onTheSpot'  => __( 'Certificate on the spot', 'ffcertificate' ),
					'issued'     => __( 'Certificate issued', 'ffcertificate' ),
					'showQr'     => __( 'Show my QR', 'ffcertificate' ),
					'ticket'     => __( 'Have your ticket code ready: the terminal asks for it before the QR.', 'ffcertificate' ),
					/* translators: %s: the text of the form's consent field */
					'consent'    => __( 'Showing the QR accepts: %s', 'ffcertificate' ),
					'terms'      => __( 'Read the full terms', 'ffcertificate' ),
					'howTo'      => __( 'At the entrance, show your QR to the terminal. The certificate is issued on the spot and appears in Certificates.', 'ffcertificate' ),
					'toComplete' => __( 'To complete', 'ffcertificate' ),
					'recorded'   => __( 'Attendance recorded. Fill in what is missing on Certificates to receive the certificate.', 'ffcertificate' ),
					'completeIn' => __( 'Complete in Certificates', 'ffcertificate' ),
					'viewIn'     => __( 'View in Certificates', 'ffcertificate' ),
				),
			)
		);

		ob_start();
		include FFC_PLUGIN_DIR . 'templates/public/app/agenda.php';
		return (string) ob_get_clean();
	}

	/**
	 * Whether this person has the Presence screen: the conditions the app
	 * checks for it, not the audience tab. A certificate form is open to
	 * anyone it lists, so a person in no audience group still presents
	 * their QR for it (#2893).
	 *
	 * @return bool
	 */
	public static function presents(): bool {
		return SettingsReader::module_enabled( 'audiences' ) && current_user_can( AudienceAppScreens::PARTICIPANT_CAPABILITY );
	}

	/**
	 * The certificate forms a terminal reads that this person may present
	 * (#2893), as day cards: the same list the Presence screen draws.
	 *
	 * @return list<array{date: string, title: string, when: string, issued: bool, awaiting: bool, ticket: bool, consent: string, terms: string}>
	 */
	public static function forms(): array {
		if ( ! self::presents() ) {
			return array();
		}
		$out = array();
		foreach ( AudiencePresenceEvents::certificate_forms( get_current_user_id(), time() ) as $form ) {
			$out[] = array(
				'date'     => $form['first_date'],
				'title'    => $form['title'],
				'when'     => $form['time'],
				'issued'   => array() !== $form['recorded'],
				'awaiting' => ! empty( $form['awaiting'] ),
				'ticket'   => ! empty( $form['needs_ticket'] ),
				'consent'  => (string) ( $form['consent'] ?? '' ),
				'terms'    => (string) ( $form['terms'] ?? '' ),
			);
		}
		return $out;
	}

	/**
	 * The personal calendars a page on the site lets this person book.
	 *
	 * A calendar with no published page that embeds it cannot be booked
	 * from the app, so it is left out rather than linked to nothing. Each
	 * carries its next free slot (#3221), which the Book view prints under
	 * its name.
	 *
	 * @param NextFreeSlot|null $next The slot finder; a test hands one in.
	 * @return list<array{kind: string, title: string, url: string, next: array{date: string, time: string}|null}>
	 */
	public static function bookable( ?NextFreeSlot $next = null ): array {
		$next = $next ?? new NextFreeSlot();
		$ids  = get_posts(
			array(
				'post_type'      => 'ffc_self_scheduling',
				'post_status'    => 'publish',
				'posts_per_page' => self::BOOK_LIMIT,
				'orderby'        => 'title',
				'order'          => 'ASC',
				'fields'         => 'ids',
			)
		);
		$out  = array();
		foreach ( $ids as $id ) {
			$url = ShortcodePage::url( 'ffc_self_scheduling', (int) $id );
			// The app's own address for the page when Site PWA can draw it, so
			// booking stays inside the app instead of the theme; unchanged
			// without Site PWA (#2846).
			$url = '' === $url ? '' : (string) apply_filters( 'site_pwa_app_url', $url );
			if ( '' !== $url ) {
				$out[] = array(
					'kind'  => 'appointment',
					'title' => get_the_title( (int) $id ),
					'url'   => $url,
					'next'  => $next->of_post( (int) $id ),
				);
			}
		}
		return $out;
	}

	/**
	 * The audience calendars this person was added to with the right to
	 * book (#3217), after the personal calendars.
	 *
	 * The permission row is the reason: an administrator, or a holder of
	 * the bypass capability, sees only the calendars they were added to,
	 * like anyone else. A calendar opens the page that embeds it, or else
	 * the page that offers every audience calendar; with neither it is
	 * left out, as a personal calendar with no page is.
	 *
	 * @return list<array{kind: string, title: string, url: string}>
	 */
	public static function audience_bookable(): array {
		if ( ! SettingsReader::module_enabled( 'audiences' ) ) {
			return array();
		}
		$out = array();
		foreach ( AudienceScheduleRepository::get_bookable_by_user( get_current_user_id(), self::BOOK_LIMIT ) as $schedule ) {
			$url = ShortcodePage::url( 'ffc_audience', $schedule['id'] );
			if ( '' === $url ) {
				$url = ShortcodePage::unnamed_url( 'ffc_audience' );
			}
			// The app's own address, as for a personal calendar (#2846).
			$url = '' === $url ? '' : (string) apply_filters( 'site_pwa_app_url', $url );
			if ( '' !== $url ) {
				$out[] = array(
					'kind'  => 'audience',
					'title' => $schedule['name'],
					'url'   => $url,
				);
			}
		}
		return $out;
	}
}
