<?php
/**
 * AudienceOperatorAccess
 *
 * The operator access of one event (#3361): a secret link and a six-digit
 * code that let whoever booked it follow its attendance and certificates
 * without a WordPress role.
 *
 * @package FreeFormCertificate\Audience
 * @since 7.10.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Issues, checks and revokes an event's operator access, and reads what it
 * shows.
 *
 * The key travels in the link and is never stored: the booking keeps only
 * its keyed hash (`operator_key`), so the database alone opens nothing, and
 * issuing a new key is the only way to send it again. The code is derived
 * from the key, so a link and its code always rotate together. An event is
 * reached through its lead booking ({@see self::lead()}), the one that
 * announced it, whatever space or date the link was issued from.
 *
 * @since 7.10.0
 */
final class AudienceOperatorAccess {

	/**
	 * Days the access stays open after the event's certificate form closes,
	 * or after its last day when it has none.
	 */
	public const GRACE_DAYS = 30;

	/**
	 * How long a code, once accepted, keeps the list and its CSV open.
	 */
	public const SESSION_SECONDS = 1800;

	/**
	 * Context of the keyed hashes, so they cannot be replayed elsewhere.
	 */
	private const CONTEXT = 'ffc-event-operator-access';

	/**
	 * The event a booking belongs to: its series' first date, then its
	 * group's first space.
	 *
	 * @param object $booking Booking row.
	 * @return object The lead booking.
	 */
	public static function lead( object $booking ): object {
		foreach ( array( 'series_id', 'group_id' ) as $column ) {
			$lead_id = (int) ( $booking->{$column} ?? 0 );
			if ( $lead_id > 0 && (int) ( $booking->id ?? 0 ) !== $lead_id ) {
				$row = AudienceBookingReader::get_by_id( $lead_id );
				if ( null !== $row ) {
					$booking = $row;
				}
			}
		}

		return $booking;
	}

	/**
	 * Whether the booking is the lead of its event.
	 *
	 * @param object $booking Booking row.
	 * @return bool
	 */
	public static function is_lead( object $booking ): bool {
		return (int) ( self::lead( $booking )->id ?? 0 ) === (int) ( $booking->id ?? 0 );
	}

	/**
	 * When the access ends: the certificate form's close, or the event's
	 * last day when it has no form, plus {@see self::GRACE_DAYS}.
	 *
	 * @param object $lead Lead booking.
	 * @return int Unix time; 0 when the event has no day.
	 */
	public static function expires_at( object $lead ): int {
		$settings = AudiencePostEventForm::settings( $lead );
		$end      = AudiencePostEventForm::is_form( $settings['form_id'] )
			? AudiencePostEventForm::closes_at( $lead, $settings['window_days'] )
			: AudiencePostEventForm::opens_at( $lead );

		return 0 === $end ? 0 : $end + self::GRACE_DAYS * DAY_IN_SECONDS;
	}

	/**
	 * Whether the event has a live access: issued, not revoked, not expired.
	 *
	 * @param object $lead Lead booking.
	 * @param int    $now  Unix time.
	 * @return bool
	 */
	public static function active( object $lead, int $now ): bool {
		if ( '' === (string) ( $lead->operator_key ?? '' ) ) {
			return false;
		}
		$expires = self::expires_at( $lead );

		return $expires > 0 && $now <= $expires && ! AudienceSeriesCertificate::cancelled( $lead );
	}

	/**
	 * Issue a new key, replacing any earlier one.
	 *
	 * @param object $lead Lead booking.
	 * @return string The key, or '' when the booking could not be written.
	 */
	public static function issue( object $lead ): string {
		$key = bin2hex( random_bytes( 16 ) );

		return AudienceBookingWriter::update( (int) ( $lead->id ?? 0 ), array( 'operator_key' => self::hash( $key ) ) ) ? $key : '';
	}

	/**
	 * End the access: the link, its code and every open session stop working.
	 *
	 * @param object $lead Lead booking.
	 * @return bool False when the database refused the write.
	 */
	public static function revoke( object $lead ): bool {
		return AudienceBookingWriter::update( (int) ( $lead->id ?? 0 ), array( 'operator_key' => null ) );
	}

	/**
	 * The six-digit code that goes with a key.
	 *
	 * @param string $key Key from the link.
	 * @return string
	 */
	public static function code( string $key ): string {
		return sprintf( '%06d', hexdec( substr( hash_hmac( 'sha256', 'code|' . $key, self::secret() ), 0, 8 ) ) % 1000000 );
	}

	/**
	 * The lead booking a link opens, or null.
	 *
	 * @param int    $booking_id Booking id from the link.
	 * @param string $key        Key from the link.
	 * @param int    $now        Unix time.
	 * @return object|null
	 */
	public static function find( int $booking_id, string $key, int $now ): ?object {
		if ( $booking_id <= 0 || 1 !== preg_match( '/^[0-9a-f]{32}$/', $key ) ) {
			return null;
		}

		$booking = AudienceBookingReader::get_by_id( $booking_id );
		if ( null === $booking || ! hash_equals( (string) ( $booking->operator_key ?? '' ), self::hash( $key ) ) ) {
			return null;
		}

		return self::active( $booking, $now ) ? $booking : null;
	}

	/**
	 * Whether a typed code is the one that goes with the key.
	 *
	 * @param string $key  Key from the link.
	 * @param string $code Code typed.
	 * @return bool
	 */
	public static function code_matches( string $key, string $code ): bool {
		$code = preg_replace( '/\D/', '', $code ) ?? '';

		return hash_equals( self::code( $key ), $code );
	}

	/**
	 * A session token for an accepted code, so the CSV can be asked for
	 * without the code again. It is bound to the stored key, so issuing a
	 * new one or revoking ends it.
	 *
	 * @param object $lead Lead booking.
	 * @param int    $now  Unix time.
	 * @return string
	 */
	public static function session( object $lead, int $now ): string {
		$expires = $now + self::SESSION_SECONDS;

		return $expires . '.' . self::session_signature( $lead, $expires );
	}

	/**
	 * The lead booking a session token opens, or null.
	 *
	 * @param int    $booking_id Booking id.
	 * @param string $token      Token from {@see self::session()}.
	 * @param int    $now        Unix time.
	 * @return object|null
	 */
	public static function from_session( int $booking_id, string $token, int $now ): ?object {
		if ( $booking_id <= 0 || 1 !== preg_match( '/^(\d{1,12})\.([0-9a-f]{64})$/', $token, $parts ) ) {
			return null;
		}

		$expires = (int) $parts[1];
		$booking = AudienceBookingReader::get_by_id( $booking_id );
		if ( null === $booking || $now > $expires || ! self::active( $booking, $now ) ) {
			return null;
		}

		return hash_equals( self::session_signature( $booking, $expires ), $parts[2] ) ? $booking : null;
	}

	/**
	 * Every booking of the event: its spaces, and each space's dates.
	 *
	 * @param object $lead Lead booking.
	 * @return list<object> One row per space, each the first date of its series.
	 */
	public static function spaces( object $lead ): array {
		$group_id = (int) ( $lead->group_id ?? 0 );
		if ( $group_id <= 0 ) {
			return array( $lead );
		}

		$spaces = array();
		foreach ( AudienceBookingReader::get_group( $group_id ) as $row ) {
			$booking = (int) ( $lead->id ?? 0 ) === (int) $row->id ? $lead : AudienceBookingReader::get_by_id( (int) $row->id );
			if ( null !== $booking ) {
				$spaces[] = $booking;
			}
		}

		return array() === $spaces ? array( $lead ) : $spaces;
	}

	/**
	 * The event's days and hours, as the certificate's `{{schedule:list}}`
	 * writes them: "16/11/2026, 17h–21h", a series' dates grouped by hours.
	 *
	 * @param object $lead Lead booking.
	 * @return string
	 */
	public static function schedule( object $lead ): string {
		$booked   = array();
		$attended = array();
		foreach ( AudienceSeriesCertificate::occurrences( $lead ) as $occurrence ) {
			foreach ( AudienceAttendanceRule::counted_days( $occurrence ) as $day ) {
				$booked[]   = $day;
				$attended[] = array(
					'booking' => $occurrence,
					'day'     => $day,
				);
			}
		}

		return AudienceBookingTokens::schedule_values( $lead, $booked, $attended )[ AudienceBookingTokens::DAY_LIST ];
	}

	/**
	 * What the operator sees: one row per person on the event, with the days
	 * they were present, whether they met the rule and their certificate.
	 *
	 * @param object $lead Lead booking.
	 * @return list<array{name: string, days: int, met: bool, code: string}>
	 */
	public static function roster( object $lead ): array {
		$spaces = self::spaces( $lead );
		$ids    = array();
		$people = array();
		foreach ( $spaces as $space ) {
			foreach ( AudienceSeriesCertificate::occurrences( $space ) as $occurrence ) {
				$ids[] = (int) ( $occurrence->id ?? 0 );
			}
			foreach ( AudienceSeriesCertificate::people( $space ) as $user_id ) {
				$people[ $user_id ] = true;
			}
		}

		$codes = AudienceFormInviteReader::issued_codes( $ids );
		foreach ( array_keys( $codes ) as $user_id ) {
			$people[ $user_id ] = true;
		}

		$rows = array();
		foreach ( array_keys( $people ) as $user_id ) {
			$days = array();
			$met  = false;
			foreach ( $spaces as $space ) {
				foreach ( AudienceSeriesCertificate::present( $space, $user_id ) as $dates ) {
					$days = array_merge( $days, $dates );
				}
				$met = $met || AudienceSeriesCertificate::met( $space, $user_id );
			}
			$user   = get_userdata( $user_id );
			$rows[] = array(
				'name' => false === $user ? '#' . $user_id : (string) $user->display_name,
				'days' => count( array_unique( $days ) ),
				'met'  => $met,
				'code' => $codes[ $user_id ] ?? '',
			);
		}

		usort(
			$rows,
			static fn( array $a, array $b ): int => strnatcasecmp( $a['name'], $b['name'] )
		);

		return $rows;
	}

	/**
	 * The stored form of a key.
	 *
	 * @param string $key Key.
	 * @return string
	 */
	private static function hash( string $key ): string {
		return hash_hmac( 'sha256', 'key|' . $key, self::secret() );
	}

	/**
	 * Signature of a session token.
	 *
	 * @param object $lead    Lead booking.
	 * @param int    $expires Unix time the session ends.
	 * @return string
	 */
	private static function session_signature( object $lead, int $expires ): string {
		return hash_hmac( 'sha256', 'session|' . (int) ( $lead->id ?? 0 ) . '|' . $expires . '|' . (string) ( $lead->operator_key ?? '' ), self::secret() );
	}

	/**
	 * The signing key.
	 *
	 * @return string
	 */
	private static function secret(): string {
		return hash_hmac( 'sha256', self::CONTEXT, wp_salt( 'nonce' ) );
	}
}
