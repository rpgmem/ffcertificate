<?php
/**
 * Audience Booking Certificate
 *
 * What the booking dialog says about an event's certificate, and what a new
 * booking stores when the person booking changes it (#3357).
 *
 * @package FreeFormCertificate\Audience
 * @since 7.10.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

use FreeFormCertificate\Core\CertificateSigners;
use FreeFormCertificate\Core\CertificateTemplateLink;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The certificate line of the booking dialog.
 *
 * A calendar whose post-event form is a published form offers the line: who
 * signs and whether the participants answer the form before they are issued.
 * The dialog starts from the calendar's settings, with the person booking
 * added as a signer when they are an active one. A new booking stores only
 * what differs from its calendar, so a booking left as offered keeps
 * following the calendar when an operator changes it later.
 *
 * "Require evaluation" is the post-event form's auto-issue read the other
 * way: off, those who met the attendance rule are issued from their profile;
 * on, they are invited to answer the form and are issued when they do.
 */
final class AudienceBookingCertificate {

	/**
	 * Request parameter: position → signer id chosen.
	 */
	public const PARAM_SIGNERS = 'certificate_signers';

	/**
	 * Request parameter: whether the participants answer the form first.
	 */
	public const PARAM_EVALUATION = 'require_evaluation';

	/**
	 * Request parameter: days the form stays open after the event.
	 */
	public const PARAM_DAYS = 'evaluation_days';

	/**
	 * Request parameter: the certificate template.
	 */
	public const PARAM_TEMPLATE = 'certificate_template';

	/**
	 * Booking column: the certificate template, NULL for the form's.
	 */
	public const TEMPLATE_COLUMN = 'certificate_template_id';

	/**
	 * Hook the booking's template into the certificate.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_filter( 'ffc_certificate_template_id', array( self::class, 'filter_template' ), 10, 3 );
	}

	/**
	 * The template a certificate drawn from a booking prints with: the
	 * booking's when it names a usable one, else what was given.
	 *
	 * @param mixed $template_id The template the form references.
	 * @param mixed $form_id     Form id (unused).
	 * @param mixed $submission  Raw submission row.
	 * @return mixed
	 */
	public static function filter_template( $template_id, $form_id = 0, $submission = array() ) {
		unset( $form_id );
		$booking_id = is_array( $submission ) && isset( $submission['audience_booking_id'] ) ? (int) $submission['audience_booking_id'] : 0;
		$booking    = $booking_id > 0 ? AudienceBookingReader::get_by_id( $booking_id ) : null;
		$column     = self::TEMPLATE_COLUMN;
		$own        = null !== $booking && isset( $booking->$column ) ? (int) $booking->$column : 0;
		return CertificateTemplateLink::is_usable_template( $own ) ? $own : $template_id;
	}

	/**
	 * What the dialog starts from on a calendar, null when the calendar
	 * issues no certificate.
	 *
	 * @param object $schedule Calendar row.
	 * @param int    $user_id  The person booking.
	 * @return array{signers: array<int, int>, template: int, requireEvaluation: bool, windowDays: int, maxWindowDays: int}|null
	 */
	public static function config( object $schedule, int $user_id ): ?array {
		$settings = AudiencePostEventForm::of_schedule( $schedule );
		if ( ! AudiencePostEventForm::is_form( $settings['form_id'] ) ) {
			return null;
		}
		$signers = AudienceEventSigners::resolve( null, $schedule ) ?? CertificateSigners::ids_for_form( $settings['form_id'] );
		return array(
			'signers'           => self::with_booker( $signers, $user_id ),
			'template'          => CertificateTemplateLink::template_id( $settings['form_id'] ),
			'requireEvaluation' => ! $settings['auto_issue'],
			'windowDays'        => $settings['window_days'],
			'maxWindowDays'     => AudiencePostEventForm::MAX_WINDOW_DAYS,
		);
	}

	/**
	 * The signers with the person booking in the first empty position, when
	 * they are an active signer the list does not name yet.
	 *
	 * @param array<int, int> $signers Position → signer id.
	 * @param int             $user_id The person booking.
	 * @return array<int, int>
	 */
	public static function with_booker( array $signers, int $user_id ): array {
		$own = self::signer_of( $user_id );
		if ( 0 === $own || in_array( $own, $signers, true ) ) {
			return $signers;
		}
		foreach ( $signers as $position => $id ) {
			if ( 0 === $id ) {
				$signers[ $position ] = $own;
				break;
			}
		}
		return $signers;
	}

	/**
	 * The active signer an account is, 0 when none.
	 *
	 * @param int $user_id Account.
	 */
	public static function signer_of( int $user_id ): int {
		if ( $user_id <= 0 ) {
			return 0;
		}
		foreach ( CertificateSigners::all() as $signer ) {
			if ( $signer['active'] && $signer['user_id'] === $user_id ) {
				return $signer['id'];
			}
		}
		return 0;
	}

	/**
	 * The certificate columns a new booking stores from the request: only
	 * what differs from its calendar, and nothing on a calendar that issues
	 * no certificate.
	 *
	 * @param array<string, mixed> $params   Request parameters.
	 * @param object               $schedule Calendar row.
	 * @return array<string, int|string|null>
	 */
	public static function columns( array $params, object $schedule ): array {
		$settings = AudiencePostEventForm::of_schedule( $schedule );
		if ( ! AudiencePostEventForm::is_form( $settings['form_id'] ) ) {
			return array();
		}

		$columns = array();
		$chosen  = self::chosen_signers( $params[ self::PARAM_SIGNERS ] ?? null );
		if ( array() !== $chosen ) {
			$value  = AudienceEventSigners::merged( null, $chosen );
			$column = AudienceEventSigners::COLUMN;
			$stored = isset( $schedule->$column ) && is_string( $schedule->$column ) && '' !== $schedule->$column ? $schedule->$column : null;
			// No signer at all is no value of the booking's own: it follows
			// its calendar, as a booking that names none does.
			if ( null !== $value && $value !== $stored ) {
				$columns[ $column ] = $value;
			}
		}

		// Another template than the form's, when it is one a form may use.
		$template = isset( $params[ self::PARAM_TEMPLATE ] ) && is_numeric( $params[ self::PARAM_TEMPLATE ] ) ? (int) $params[ self::PARAM_TEMPLATE ] : 0;
		if ( CertificateTemplateLink::is_usable_template( $template ) && CertificateTemplateLink::template_id( $settings['form_id'] ) !== $template ) {
			$columns[ self::TEMPLATE_COLUMN ] = $template;
		}

		if ( null !== ( $params[ self::PARAM_EVALUATION ] ?? null ) ) {
			$auto_issue = ! filter_var( $params[ self::PARAM_EVALUATION ], FILTER_VALIDATE_BOOLEAN );
			$days       = isset( $params[ self::PARAM_DAYS ] ) && is_numeric( $params[ self::PARAM_DAYS ] )
				? AudiencePostEventForm::normalize_window( (int) $params[ self::PARAM_DAYS ] )
				: $settings['window_days'];
			if ( $auto_issue !== $settings['auto_issue'] || $days !== $settings['window_days'] ) {
				$columns += array(
					'post_event_custom'         => 1,
					'post_event_form_id'        => $settings['form_id'],
					'post_event_window_days'    => $days,
					'post_event_attendees_only' => $settings['attendees_only'] ? 1 : 0,
					'post_event_auto_issue'     => $auto_issue ? 1 : 0,
				);
			}
		}

		return $columns;
	}

	/**
	 * Position → signer id from the request, only the positions it names.
	 *
	 * @param mixed $raw Request value.
	 * @return array<int, int>
	 */
	private static function chosen_signers( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$chosen = array();
		for ( $position = 1; $position <= CertificateSigners::MAX_PER_FORM; $position++ ) {
			// An id that names no active signer is kept out by the merge.
			if ( isset( $raw[ $position ] ) ) {
				$chosen[ $position ] = (int) $raw[ $position ];
			}
		}
		return $chosen;
	}
}
