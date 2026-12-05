<?php
/**
 * AppBadge
 *
 * The count this plugin puts on the installed app's icon (#3154): what
 * Home lists as waiting for the person to act.
 *
 * It answers Site PWA's `site_pwa_badge` filter. Without that plugin the
 * filter never runs, and nothing here does either.
 *
 * @package FreeFormCertificate\Shortcodes
 */

declare(strict_types=1);

namespace FreeFormCertificate\Shortcodes;

use FreeFormCertificate\Audience\AudienceAppScreens;
use FreeFormCertificate\Audience\AudiencePresenceEvents;
use FreeFormCertificate\Core\SettingsReader;
use FreeFormCertificate\Frontend\CertificateCompletionLink;
use FreeFormCertificate\Reregistration\ReregistrationFrontend;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Counts the items Home lists as something to do: a post-event form still
 * open, a reregistration the person can still submit and a certificate
 * waiting on profile data after a terminal reading.
 *
 * News is left out on purpose (a certificate just issued, an attendance
 * confirmed): the Certificates tab already carries its own badge, and a
 * number on the icon should mean that something waits for the person. The
 * sources are the ones `AppHome` reads, behind the same module switches and
 * capability, so the icon and Home never disagree.
 */
final class AppBadge {

	/**
	 * The version of Site PWA's badge contract this class speaks.
	 */
	public const API_VERSION = 1;

	/**
	 * This plugin's key among the consumers' counts.
	 */
	public const KEY = 'ffc';

	/**
	 * Hook the badge filter.
	 *
	 * Site PWA asks on every return to the app, so the count reads only what
	 * it needs and nothing Home reads for show (the next event, the newest
	 * certificate).
	 *
	 * @return void
	 */
	public static function init(): void {
		add_filter( 'site_pwa_badge', array( self::class, 'counts' ), 10, 3 );
	}

	/**
	 * Add this plugin's count to the consumers' counts.
	 *
	 * @param mixed $counts Consumer key => count.
	 * @param mixed $user   The signed-in user.
	 * @param mixed $api    The contract version the app speaks.
	 * @return mixed
	 */
	public static function counts( $counts, $user = null, $api = 0 ) {
		if ( self::API_VERSION !== (int) $api || ! is_array( $counts ) || ! $user instanceof \WP_User || $user->ID <= 0 ) {
			return $counts;
		}
		$counts[ self::KEY ] = self::waiting( (int) $user->ID, time() );
		return $counts;
	}

	/**
	 * How many things wait for one person, read from what the site holds.
	 *
	 * @param int $user_id User.
	 * @param int $now     Unix time.
	 * @return int
	 */
	public static function waiting( int $user_id, int $now ): int {
		$attendance = SettingsReader::module_enabled( 'audiences' ) && user_can( $user_id, AudienceAppScreens::PARTICIPANT_CAPABILITY );

		return self::tally(
			$attendance ? AudiencePresenceEvents::pending( $user_id, $now ) : array(),
			SettingsReader::module_enabled( 'reregistration' ) ? ReregistrationFrontend::get_user_reregistrations( $user_id ) : array(),
			SettingsReader::module_enabled( 'certificates' ) ? CertificateCompletionLink::pending_for_user( $user_id, $now ) : array()
		);
	}

	/**
	 * The count, from what was read: the same items `AppHome::build()`
	 * lists as something to do.
	 *
	 * @param array<int, array<string, mixed>> $pending     The Presence screen's pending list (confirmations and post-event forms).
	 * @param array<int, array<string, mixed>> $campaigns   The person's reregistration campaigns.
	 * @param array<int, mixed>                $to_complete Certificates waiting on profile data.
	 * @return int
	 */
	public static function tally( array $pending, array $campaigns, array $to_complete ): int {
		$forms = array_filter(
			$pending,
			static fn( array $item ): bool => 'form' === ( $item['type'] ?? '' ) && is_string( $item['url'] ?? null )
		);
		$open  = array_filter(
			$campaigns,
			static fn( array $campaign ): bool => ! empty( $campaign['can_submit'] )
		);

		return count( $forms ) + count( $open ) + count( $to_complete );
	}
}
