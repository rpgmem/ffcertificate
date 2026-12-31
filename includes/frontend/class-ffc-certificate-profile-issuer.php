<?php
/**
 * Issue a certificate from what a person's profile holds (#3242).
 *
 * @package FreeFormCertificate\Frontend
 * @since 7.5.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Frontend;

use FreeFormCertificate\Core\ActivityLog;
use FreeFormCertificate\Core\TermsAcceptance;
use FreeFormCertificate\Frontend\Submission\SubmissionContext;
use FreeFormCertificate\Frontend\Submission\SubmissionIdentityLock;
use FreeFormCertificate\Frontend\Submission\SubmissionRejected;
use FreeFormCertificate\Submissions\SubmissionHandler;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds a certificate form's submission from a person's profile, the way the
 * terminal does, and saves it for them with nobody at the form.
 *
 * The caller decides who is due; this class decides only whether the profile
 * is enough. A field the profile cannot fill, a consent nobody gave and a
 * quiz nobody answered each leave the person to fill the form themselves.
 * The site's terms of use, accepted by the person on the current version,
 * are the consent they gave (#3360).
 */
class CertificateProfileIssuer {

	/** The certificate was issued. */
	public const ISSUED = 'issued';

	/** The profile lacks a value the form asks for. */
	public const MISSING = 'missing';

	/** Another submission for the same person is being saved. */
	public const BUSY = 'busy';

	/** The caller's check, run under the lock, said the person is no longer due. */
	public const SKIPPED = 'skipped';

	/** The submission could not be saved. */
	public const FAILED = 'failed';

	/**
	 * Saves the submission: {@see SubmissionHandler::process_submission()}.
	 *
	 * @var callable
	 */
	private $save;

	/**
	 * Names the booking a submission came from: `( submission_id, booking_id ) => void`.
	 *
	 * @var callable
	 */
	private $mark;

	/**
	 * Build the issuer. Both collaborators default to the site's own; a test
	 * passes its own.
	 *
	 * @param callable|null $save Saves the submission.
	 * @param callable|null $mark Writes the booking on the submission.
	 */
	public function __construct( ?callable $save = null, ?callable $mark = null ) {
		$handler    = null;
		$handler_of = static function () use ( &$handler ): SubmissionHandler {
			$handler = $handler ?? new SubmissionHandler();
			return $handler;
		};
		$this->save = $save ?? static fn( ...$args ) => $handler_of()->process_submission( ...$args );
		$this->mark = $mark ?? static function ( int $submission_id, int $booking_id ) use ( $handler_of ): void {
			$handler_of()->get_repository()->update( $submission_id, array( 'audience_booking_id' => $booking_id ) );
		};
	}

	/**
	 * Issue a person's certificate for a booking.
	 *
	 * @param int      $form_id    Certificate form.
	 * @param int      $user_id    The person's account.
	 * @param int      $booking_id The booking the certificate comes from.
	 * @param callable $due        `() => bool`, asked again under the person's
	 *                             lock, so a certificate saved meanwhile by
	 *                             another path is not issued twice.
	 * @return string One of the class's result constants.
	 */
	public function issue( int $form_id, int $user_id, int $booking_id, callable $due ): string {
		$config = get_post_meta( $form_id, '_ffc_form_config', true );
		$config = is_array( $config ) ? $config : array();
		if ( '1' === (string) ( $config['quiz_enabled'] ?? '' ) ) {
			return self::MISSING;
		}

		$fields = get_post_meta( $form_id, '_ffc_form_fields', true );
		$fields = is_array( $fields ) ? array_values( array_filter( $fields, 'is_array' ) ) : array();
		$person = CertificateFormTarget::person( $user_id );
		if ( '' === $person['email'] ) {
			return self::MISSING;
		}

		$built    = CertificateFormTarget::submission_data( $fields, $person, CertificateProfileSource::values( $user_id, $fields ) );
		$data     = $built['data'];
		$missing  = $built['missing'];
		$accepted = TermsAcceptance::accepted( $user_id );
		foreach ( $fields as $field ) {
			// A consent is accepted by an act of the person: the terms they
			// accepted, or else a required one waits for them to tick it.
			if ( $accepted || CertificateProfileSource::CONSENT !== CertificateProfileSource::of( $field ) ) {
				continue;
			}
			$name = isset( $field['name'] ) && is_string( $field['name'] ) ? $field['name'] : '';
			unset( $data[ $name ] );
			if ( '' !== $name && ! empty( $field['required'] ) ) {
				$missing[] = $name;
			}
		}
		if ( array() !== CertificateFormTarget::missing_with_identifier( $fields, $person, $missing ) ) {
			return self::MISSING;
		}

		$ctx             = new SubmissionContext();
		$ctx->form_id    = $form_id;
		$ctx->val_cpf    = $person['cpf_rf'];
		$ctx->user_email = $person['email'];
		$lock            = new SubmissionIdentityLock();
		try {
			$lock->apply( $ctx );
		} catch ( SubmissionRejected $e ) {
			unset( $e );
			return self::BUSY;
		}

		try {
			if ( true !== $due() ) {
				return self::SKIPPED;
			}
			$submission_id = ( $this->save )(
				$form_id,
				(string) get_the_title( $form_id ),
				$data,
				$person['email'],
				$fields,
				$config,
				array(
					'record_ip' => false,
					'account'   => $user_id,
				)
			);
			if ( is_wp_error( $submission_id ) || (int) $submission_id <= 0 ) {
				return self::FAILED;
			}
			( $this->mark )( (int) $submission_id, $booking_id );
			ActivityLog::log(
				'certificate_auto_issued',
				ActivityLog::LEVEL_INFO,
				array(
					'form_id'    => $form_id,
					'booking_id' => $booking_id,
				),
				$user_id,
				(int) $submission_id
			);
		} finally {
			$lock->release();
		}

		return self::ISSUED;
	}
}
