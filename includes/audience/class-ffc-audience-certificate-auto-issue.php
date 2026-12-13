<?php
/**
 * Issue the certificates of a booking's attendees from their profiles (#3242).
 *
 * @package FreeFormCertificate\Audience
 * @since 7.5.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

use FreeFormCertificate\Frontend\CertificateProfileIssuer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs in the hourly post-event run, before the invitations: a booking whose
 * settings ask for it has the certificate of each participant who met its
 * attendance rule issued from their profile while its form is open, so
 * someone who attended gets it without filling the form.
 *
 * One certificate per person per booking: a person whose submission already
 * names the booking (an invitation answered, a sign-up at the event, an
 * earlier run) is passed over, and the check runs again under the person's
 * lock. A person already invited is passed over too: their profile lacked
 * something, and the invitation is how they complete it. The rule is always
 * enforced here, whatever "Attendees only" says (#3241).
 */
class AudienceCertificateAutoIssue {

	/**
	 * Most people tried per run, across bookings.
	 *
	 * @var int
	 */
	public const PER_RUN = 200;

	/**
	 * Issue the certificates due at a moment.
	 *
	 * @param int                           $now    Unix time.
	 * @param CertificateProfileIssuer|null $issuer The issuer; the site's own when omitted.
	 * @return int How many were issued.
	 */
	public static function scan( int $now, ?CertificateProfileIssuer $issuer = null ): int {
		$today = wp_date( 'Y-m-d', $now );
		$from  = wp_date( 'Y-m-d', $now - AudiencePostEventForm::MAX_WINDOW_DAYS * DAY_IN_SECONDS );
		if ( ! is_string( $today ) || ! is_string( $from ) ) {
			return 0;
		}

		$issuer = $issuer ?? new CertificateProfileIssuer();
		$tried  = 0;
		$issued = 0;
		foreach ( AudienceBookingReader::ended_between( $from, $today ) as $booking_id ) {
			if ( $tried >= self::PER_RUN ) {
				break;
			}
			$booking = AudienceBookingReader::get_by_id( (int) $booking_id );
			if ( null === $booking ) {
				continue;
			}
			$result  = self::issue_booking( $booking, $now, self::PER_RUN - $tried, $issuer );
			$tried  += $result['tried'];
			$issued += $result['issued'];
		}

		return $issued;
	}

	/**
	 * Issue one booking's due certificates.
	 *
	 * @param object                   $booking Booking row.
	 * @param int                      $now     Unix time.
	 * @param int                      $limit   Most people to try.
	 * @param CertificateProfileIssuer $issuer  The issuer.
	 * @return array{tried: int, issued: int}
	 */
	public static function issue_booking( object $booking, int $now, int $limit, CertificateProfileIssuer $issuer ): array {
		$out      = array(
			'tried'  => 0,
			'issued' => 0,
		);
		$settings = AudiencePostEventForm::settings( $booking );
		if ( ! $settings['auto_issue'] || ! AudiencePostEventForm::is_open( $booking, $now ) ) {
			return $out;
		}

		$booking_id = (int) ( $booking->id ?? 0 );
		$answers    = AudienceFormInviteReader::answers( $booking_id );
		$invited    = AudienceFormInviteReader::for_booking( $booking_id );
		foreach ( AudiencePostEventForm::participants( $booking_id ) as $user_id ) {
			if ( $out['tried'] >= $limit ) {
				break;
			}
			if ( isset( $answers[ $user_id ] ) || isset( $invited[ $user_id ] ) || ! self::met( $booking, $user_id ) ) {
				continue;
			}

			++$out['tried'];
			$due = static fn(): bool => ! isset( AudienceFormInviteReader::answers( $booking_id )[ $user_id ] );
			if ( CertificateProfileIssuer::ISSUED === $issuer->issue( $settings['form_id'], $user_id, $booking_id, $due ) ) {
				++$out['issued'];
			}
		}

		return $out;
	}

	/**
	 * How many people on a booking met its rule and still have no certificate
	 * from it: those whose profile lacked a value, and those the hourly run
	 * has not reached yet.
	 *
	 * @param object $booking Booking row.
	 * @return int
	 */
	public static function pending( object $booking ): int {
		$booking_id = (int) ( $booking->id ?? 0 );
		$answers    = AudienceFormInviteReader::answers( $booking_id );
		$pending    = 0;
		foreach ( AudiencePostEventForm::participants( $booking_id ) as $user_id ) {
			if ( 'publish' !== ( $answers[ $user_id ] ?? '' ) && self::met( $booking, $user_id ) ) {
				++$pending;
			}
		}
		return $pending;
	}

	/**
	 * Whether a person's attendance meets the booking's rule.
	 *
	 * @param object $booking Booking row.
	 * @param int    $user_id User ID.
	 * @return bool
	 */
	private static function met( object $booking, int $user_id ): bool {
		return AudienceAttendanceRule::satisfied_by( $booking, AudienceAttendanceReader::days_present( (int) ( $booking->id ?? 0 ), $user_id ) );
	}
}
