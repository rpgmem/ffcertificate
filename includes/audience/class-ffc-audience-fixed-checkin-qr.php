<?php
/**
 * Audience Fixed Check-in QR
 *
 * What the owner of an event receives about its fixed check-in codes (#3372).
 *
 * @package FreeFormCertificate\Audience
 * @since 7.10.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

use FreeFormCertificate\Core\DateFormatter;
use FreeFormCertificate\Generators\QrEncoder;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The fixed check-in codes of an event's spaces: one per space, sent to its
 * owner as images, replaced when a new operator access is sent.
 *
 * A space takes part only when its first date allows the projected code and
 * keeps it fixed; a space whose code rotates has nothing to put on a slide.
 *
 * @since 7.10.0
 */
final class AudienceFixedCheckinQr {

	/**
	 * Pixels per module of an attached code. A version 4 code, the size a
	 * check-in URL takes, is about 330 pixels square with its quiet zone.
	 *
	 * @var int
	 */
	private const POINT = 8;

	/**
	 * Quiet-zone modules around an attached code.
	 *
	 * @var int
	 */
	private const MARGIN = 4;

	/**
	 * The spaces of an event whose projected code is fixed.
	 *
	 * @param object $lead The event's first booking.
	 * @return list<object> Each space's first booking.
	 */
	public static function spaces( object $lead ): array {
		$out = array();
		foreach ( AudienceOperatorAccess::spaces( $lead ) as $head ) {
			if ( AudienceCheckinPolicy::qr_allowed( $head ) && AudienceCheckinPolicy::qr_fixed( $head ) ) {
				$out[] = $head;
			}
		}
		return $out;
	}

	/**
	 * The spaces of an event whose projected code rotates, so no image of
	 * it can be sent.
	 *
	 * @param object $lead The event's first booking.
	 * @return list<object> Each space's first booking.
	 */
	public static function rotating( object $lead ): array {
		$out = array();
		foreach ( AudienceOperatorAccess::spaces( $lead ) as $head ) {
			if ( AudienceCheckinPolicy::qr_allowed( $head ) && ! AudienceCheckinPolicy::qr_fixed( $head ) ) {
				$out[] = $head;
			}
		}
		return $out;
	}

	/**
	 * Give every fixed space a new secret, so the codes shown before stop
	 * working, and read the spaces back with it.
	 *
	 * @param object $lead The event's first booking.
	 * @return list<object> Each space's first booking, as stored now.
	 */
	public static function replace( object $lead ): array {
		$out = array();
		foreach ( self::spaces( $lead ) as $head ) {
			$id = (int) ( $head->id ?? 0 );
			AudienceBookingWriter::update( $id, array( 'checkin_qr_key' => bin2hex( random_bytes( 16 ) ) ) );
			$out[] = AudienceBookingReader::get_by_id( $id ) ?? $head;
		}
		return $out;
	}

	/**
	 * A space's code as a PNG.
	 *
	 * @param object $head The space's first booking.
	 * @return string PNG bytes, or '' when GD is missing.
	 */
	public static function png( object $head ): string {
		return QrEncoder::png( QrEncoder::matrix( AudienceCheckinCode::fixed_url( $head ), 'M' ), self::POINT, self::MARGIN );
	}

	/**
	 * Write each space's code to a temporary file for a mail attachment.
	 * The caller deletes them once the mail is sent.
	 *
	 * @param array<int, object> $heads Each space's first booking.
	 * @phpstan-param list<object> $heads
	 * @return list<string> File paths.
	 */
	public static function files( array $heads ): array {
		$files = array();
		foreach ( $heads as $head ) {
			$png = self::png( $head );
			if ( '' === $png ) {
				continue;
			}
			$dir  = trailingslashit( sys_get_temp_dir() ) . 'ffc-checkin-' . bin2hex( random_bytes( 6 ) );
			$name = sanitize_file_name( 'check-in-' . self::space_name( $head ) . '.png' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- A private directory beside tempnam()'s, for an attachment named after its space; WP_Filesystem would need credentials on a mail-send path.
			if ( ! mkdir( $dir, 0700 ) ) {
				continue;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Writes the generated PNG for the mail attachment, as SchedulingMailer does with an .ics.
			if ( false !== file_put_contents( $dir . '/' . $name, $png ) ) {
				$files[] = $dir . '/' . $name;
			}
		}
		return $files;
	}

	/**
	 * Delete the files {@see self::files()} wrote, and their directories.
	 *
	 * @param array<int, string> $files File paths.
	 * @phpstan-param list<string> $files
	 * @return void
	 */
	public static function delete( array $files ): void {
		foreach ( $files as $file ) {
			wp_delete_file( $file );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes the private directory files() made, now empty.
			rmdir( dirname( $file ) );
		}
	}

	/**
	 * The e-mail paragraph about the attached codes, in HTML: when they are
	 * accepted, and which spaces ask for no location. Empty when the event
	 * has no fixed code.
	 *
	 * @param object             $lead  The event's first booking.
	 * @param array<int, object> $heads Each fixed space's first booking.
	 * @phpstan-param list<object> $heads
	 * @return string
	 */
	public static function email_html( object $lead, array $heads ): string {
		if ( array() === $heads ) {
			return '';
		}

		$html  = '<p style="margin: 0 0 15px 0;">' . esc_html(
			count( $heads ) > 1
				? __( 'The check-in QR code of each space is attached. It stays the same on every date and can go on a slide; participants scan it with their own phone.', 'ffcertificate' )
				: __( 'The check-in QR code is attached. It stays the same on every date and can go on a slide; participants scan it with their own phone.', 'ffcertificate' )
		) . '</p>';
		$html .= '<p style="margin: 0 0 15px 0;">' . esc_html( self::hours( $lead ) ) . '</p>';

		$open = array();
		foreach ( $heads as $head ) {
			if ( '' === AudienceCheckinWindowWriter::space_location( $head ) ) {
				$open[] = self::space_name( $head );
			}
		}
		if ( array() !== $open ) {
			/* translators: %s: names of the spaces that have no location */
			$html .= '<p style="margin: 0 0 15px 0;"><strong>' . esc_html( sprintf( __( 'No location is set for %s, so the code asks for none there: anyone holding its image can check in from anywhere while check-in is open.', 'ffcertificate' ), wp_sprintf( '%l', $open ) ) ) . '</strong></p>';
		}

		return $html;
	}

	/**
	 * When the codes are accepted: each date's check-in hours when the
	 * window opens on its own, or that an organiser opens it.
	 *
	 * @param object $lead The event's first booking.
	 * @return string
	 */
	public static function hours( object $lead ): string {
		if ( ! AudienceCheckinPolicy::opens_itself( $lead ) ) {
			return __( 'It is accepted only while check-in is open, which an organiser opens on the event screen.', 'ffcertificate' );
		}

		$days = array();
		foreach ( AudienceSeriesCertificate::occurrences( $lead ) as $booking ) {
			foreach ( AudienceAttendanceRule::counted_days( $booking ) as $day ) {
				$days[ $day ] = DateFormatter::format_wallclock_date( $day, 'pdf' ) . ', '
					. DateFormatter::format_time( AudienceCheckinWindowWriter::planned_open_at( $booking, $day ) )
					. '–' . DateFormatter::format_time( AudienceCheckinWindowWriter::auto_close_at( $booking, $day ) );
			}
		}

		/* translators: %s: each date with the hours check-in is open */
		return sprintf( __( 'It is accepted only while check-in is open: %s.', 'ffcertificate' ), implode( '; ', $days ) );
	}

	/**
	 * The name a space shows.
	 *
	 * @param object $head The space's first booking.
	 * @return string
	 */
	private static function space_name( object $head ): string {
		return trim( (string) ( $head->environment_name ?? '' ) );
	}
}
