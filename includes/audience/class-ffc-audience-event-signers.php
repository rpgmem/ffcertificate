<?php
/**
 * AudienceEventSigners
 *
 * Who signs the certificate of an audience event (#3357). A booking may name
 * its own signers, a calendar names the default for its bookings, and the
 * certificate form's signers apply when neither does. The PDF generator asks
 * through the `ffc_certificate_signer_ids` filter, so it names no audience
 * class.
 *
 * Stored as signer ids by position, comma-separated, in the
 * `certificate_signers` column of the calendar and of the booking. A row
 * whose positions are all empty stores NULL and follows the level above, so
 * choosing no signer at all on an event means "as the calendar says".
 *
 * @package FreeFormCertificate\Audience
 * @since   7.10.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

use FreeFormCertificate\Core\ActivityLog;
use FreeFormCertificate\Core\CertificateSigners;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads, resolves and writes the signers of calendars and bookings.
 */
final class AudienceEventSigners {

	/**
	 * Column holding the signer ids on both tables.
	 */
	public const COLUMN = 'certificate_signers';

	/**
	 * What separates the positions in the stored value.
	 */
	public const SEPARATOR = ',';

	/**
	 * Record autosave key of a position, followed by the position number.
	 */
	public const FIELD_PREFIX = 'certificate_signer_';

	/**
	 * Activity-log action written when an event's or a calendar's signers change.
	 */
	public const LOG_ACTION = 'audience_signers_changed';

	/**
	 * Hook the certificate's signers. The default priority: a later filter
	 * may still adjust them.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_filter( 'ffc_certificate_signer_ids', array( self::class, 'filter' ), 10, 3 );
	}

	/**
	 * The signer ids of a stored value, or null when it names none.
	 *
	 * @param mixed $raw Stored column value.
	 * @return array<int, int>|null Position → signer id.
	 */
	public static function decode( $raw ): ?array {
		if ( ! is_string( $raw ) || '' === $raw ) {
			return null;
		}
		$parts = explode( self::SEPARATOR, $raw );
		$ids   = CertificateSigners::normalize_ids( array_combine( range( 1, count( $parts ) ), $parts ) );
		return array_sum( $ids ) > 0 ? $ids : null;
	}

	/**
	 * The stored value of a set of signer ids, NULL when every position is empty.
	 *
	 * @param array<int, int> $ids Position → signer id.
	 */
	public static function encode( array $ids ): ?string {
		$ids = CertificateSigners::normalize_ids( $ids );
		return array_sum( $ids ) > 0 ? implode( self::SEPARATOR, $ids ) : null;
	}

	/**
	 * The signers a row names itself, every position present.
	 *
	 * @param object|null $row Calendar or booking row.
	 * @return array<int, int> Position → signer id, 0 for none.
	 */
	public static function own( ?object $row ): array {
		$column = self::COLUMN;
		return self::decode( null !== $row && isset( $row->$column ) ? $row->$column : null ) ?? CertificateSigners::normalize_ids( array() );
	}

	/**
	 * The signers an event's certificate prints: the booking's, else its
	 * calendar's, else null for the form's own.
	 *
	 * @param object|null $booking  Booking row.
	 * @param object|null $schedule Its calendar.
	 * @return array<int, int>|null Position → signer id.
	 */
	public static function resolve( ?object $booking, ?object $schedule ): ?array {
		$column = self::COLUMN;
		foreach ( array( $booking, $schedule ) as $row ) {
			$ids = self::decode( null !== $row && isset( $row->$column ) ? $row->$column : null );
			if ( null !== $ids ) {
				return $ids;
			}
		}
		return null;
	}

	/**
	 * Replace the form's signers with the event's on a certificate drawn
	 * from a booking.
	 *
	 * @param mixed $ids        Position → signer id the form names.
	 * @param mixed $form_id    Form id (unused).
	 * @param mixed $submission Raw submission row.
	 * @return mixed The event's signer ids, or what was given.
	 */
	public static function filter( $ids, $form_id = 0, $submission = array() ) {
		unset( $form_id );
		$booking_id = is_array( $submission ) && isset( $submission['audience_booking_id'] ) ? (int) $submission['audience_booking_id'] : 0;
		$booking    = $booking_id > 0 ? AudienceBookingReader::get_by_id( $booking_id ) : null;
		if ( null === $booking ) {
			return $ids;
		}
		$schedule_id = isset( $booking->schedule_id ) ? (int) $booking->schedule_id : 0;
		$schedule    = $schedule_id > 0 ? AudienceScheduleRepository::get_by_id( $schedule_id ) : null;
		return self::resolve( $booking, $schedule ) ?? $ids;
	}

	/**
	 * The position a record autosave key names, 0 when it names none.
	 *
	 * @param string $key Field key.
	 */
	public static function position_of_field( string $key ): int {
		if ( 0 !== strpos( $key, self::FIELD_PREFIX ) ) {
			return 0;
		}
		$position = (int) substr( $key, strlen( self::FIELD_PREFIX ) );
		return $position >= 1 && $position <= CertificateSigners::MAX_PER_FORM ? $position : 0;
	}

	/**
	 * The stored value after a choice in some positions, each kept as
	 * {@see CertificateSigners::accept()} allows.
	 *
	 * @param object|null     $row    Calendar or booking row, null for a new calendar.
	 * @param array<int, int> $chosen Position → signer id chosen; a missing position keeps its value.
	 */
	public static function merged( ?object $row, array $chosen ): ?string {
		$ids = self::own( $row );
		foreach ( $chosen as $position => $requested ) {
			if ( isset( $ids[ $position ] ) ) {
				$ids[ $position ] = CertificateSigners::accept( $requested, $ids[ $position ] );
			}
		}
		return self::encode( $ids );
	}

	/**
	 * Write one position of a booking's or a calendar's signers, and log the
	 * change.
	 *
	 * @param string $kind      `booking` or `schedule`.
	 * @param int    $id        Row id.
	 * @param int    $position  1 to {@see CertificateSigners::MAX_PER_FORM}.
	 * @param int    $requested Signer id chosen, 0 for none.
	 * @return bool Whether the row exists and was written.
	 */
	public static function set( string $kind, int $id, int $position, int $requested ): bool {
		if ( $position < 1 || $position > CertificateSigners::MAX_PER_FORM ) {
			return false;
		}
		return self::set_many( $kind, $id, array( $position => $requested ) );
	}

	/**
	 * Write some positions of a booking's or a calendar's signers, and log
	 * the change when the stored value moved.
	 *
	 * @param string          $kind   `booking` or `schedule`.
	 * @param int             $id     Row id.
	 * @param array<int, int> $chosen Position → signer id chosen; a missing position keeps its value.
	 * @return bool Whether the row exists and was written.
	 */
	public static function set_many( string $kind, int $id, array $chosen ): bool {
		$row = 'booking' === $kind ? AudienceBookingReader::get_by_id( $id ) : AudienceScheduleRepository::get_by_id( $id );
		if ( null === $row ) {
			return false;
		}
		$column = self::COLUMN;
		$before = isset( $row->$column ) && is_string( $row->$column ) ? $row->$column : null;
		$value  = self::merged( $row, $chosen );
		$saved  = 'booking' === $kind
			? AudienceBookingWriter::set_certificate_signers( $id, $value )
			: AudienceScheduleRepository::update( $id, array( $column => $value ) );
		if ( $saved && $before !== $value ) {
			self::log( $kind, $id, $value );
		}
		return $saved;
	}

	/**
	 * The positions a POST names, read from `{prefix}certificate_signer_N`.
	 *
	 * @param string $prefix Field name prefix.
	 * @return array<int, int> Position → signer id chosen, only the positions posted.
	 */
	public static function posted( string $prefix ): array {
		$chosen = array();
		for ( $position = 1; $position <= CertificateSigners::MAX_PER_FORM; $position++ ) {
			$field = $prefix . self::FIELD_PREFIX . $position;
			if ( \FreeFormCertificate\Core\RequestInput::has_post( $field ) ) {
				$chosen[ $position ] = \FreeFormCertificate\Core\RequestInput::get_post_int( $field );
			}
		}
		return $chosen;
	}

	/**
	 * Write the change to the activity log: who set which signers on which
	 * event or calendar. Signer ids only; the names live in the signer list.
	 *
	 * @param string      $kind  `booking` or `schedule`.
	 * @param int         $id    Row id.
	 * @param string|null $value Stored value after the change.
	 * @return void
	 */
	public static function log( string $kind, int $id, ?string $value ): void {
		ActivityLog::log(
			self::LOG_ACTION,
			ActivityLog::LEVEL_INFO,
			array(
				'booking' === $kind ? 'booking_id' : 'schedule_id' => $id,
				'signer_ids' => array_values( array_filter( self::decode( $value ) ?? array() ) ),
			)
		);
	}
}
