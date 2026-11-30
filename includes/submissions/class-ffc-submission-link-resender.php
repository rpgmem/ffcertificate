<?php
/**
 * Submission Link Resender
 *
 * Sends a submission's certificate link e-mail again when an operator asks
 * (#1945): one submission, or every one of a selection that has not received
 * its link yet. It moved here from the SMTP adapter (#3029), which kept the
 * rules of a submission inside the class that only sends mail.
 *
 * @package FreeFormCertificate\Submissions
 * @since 7.0.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Submissions;

use FreeFormCertificate\Integrations\EmailHandler;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resends certificate link e-mails from the stored rows.
 */
class SubmissionLinkResender {

	/**
	 * Sends the link e-mail; built on first use when none was given.
	 *
	 * @var EmailHandler|null
	 */
	private ?EmailHandler $email;

	/**
	 * Constructor.
	 *
	 * @param EmailHandler|null $email Sends the link e-mail; built on first use when null.
	 */
	public function __construct( ?EmailHandler $email = null ) {
		$this->email = $email;
	}

	/**
	 * Sends a submission's certificate link e-mail again, on the operator's request (#1945).
	 *
	 * Takes only the submission ID: the recipient, the token and the data come from
	 * the stored row, so a caller cannot send the link somewhere else. Whether the
	 * operator may ask for it is the caller's check. Unlike the automatic
	 * pipeline, the form's "send the user e-mail" switch does not apply: this is an
	 * explicit request, and the staff notification is not sent again.
	 *
	 * @param int $submission_id Submission ID.
	 * @return true|\WP_Error True when handed to the mailer, otherwise the reason.
	 */
	public function resend( int $submission_id ) {
		$submission = $this->fetch_submission( $submission_id );

		if ( null === $submission ) {
			return new \WP_Error( 'ffc_link_not_found', __( 'The submission could not be found.', 'ffcertificate' ) );
		}

		if ( \FreeFormCertificate\Core\SubmissionStatus::TRASH === ( $submission['status'] ?? '' ) ) {
			return new \WP_Error( 'ffc_link_trashed', __( 'This submission is in the trash, so its link is not sent.', 'ffcertificate' ) );
		}

		if ( \FreeFormCertificate\Core\SubmissionStatus::is_unpassed_quiz( $submission ) ) {
			return new \WP_Error( 'ffc_link_not_passed', __( 'This quiz attempt did not pass, so it has no certificate link.', 'ffcertificate' ) );
		}

		$to = isset( $submission['email'] ) ? trim( (string) $submission['email'] ) : '';

		if ( '' === $to ) {
			return new \WP_Error( 'ffc_link_no_email', __( 'This submission has no e-mail address.', 'ffcertificate' ) );
		}

		$magic_token = isset( $submission['magic_token'] ) ? (string) $submission['magic_token'] : '';

		if ( '' === $magic_token ) {
			return new \WP_Error( 'ffc_link_no_token', __( 'This submission has no certificate link.', 'ffcertificate' ) );
		}

		$form_id     = isset( $submission['form_id'] ) ? (int) $submission['form_id'] : 0;
		$form_config = $form_id > 0 ? get_post_meta( $form_id, '_ffc_form_config', true ) : array();

		$sent = $this->email()->send_user_link(
			$to,
			(string) get_the_title( $form_id ),
			is_array( $form_config ) ? $form_config : array(),
			SubmissionHandler::submission_data( $submission ),
			$magic_token,
			$submission_id
		);

		if ( ! $sent ) {
			return new \WP_Error( 'ffc_link_not_sent', __( 'The e-mail was not handed to the mailer. Check whether e-mails are enabled.', 'ffcertificate' ) );
		}

		return true;
	}

	/**
	 * Sends the link e-mail again to each submission that has not received one yet (#1945).
	 *
	 * A submission that already has a link record is left alone, which is what keeps
	 * a second click from mailing it twice. "Skipped" covers rows that cannot receive
	 * a link at all (no address, no token, an unpassed quiz attempt, a missing row);
	 * "failed" is a link the mailer refused.
	 *
	 * @param array<int, int> $ids Submission IDs.
	 * @return array{sent: int, already_sent: int, skipped: int, failed: int}
	 */
	public function resend_unsent( array $ids ): array {
		$counts = array(
			'sent'         => 0,
			'already_sent' => 0,
			'skipped'      => 0,
			'failed'       => 0,
		);

		foreach ( $ids as $id ) {
			$submission = $this->fetch_submission( $id );

			if ( null === $submission ) {
				++$counts['skipped'];
				continue;
			}

			if ( ! empty( $submission['link_sent_at'] ) ) {
				++$counts['already_sent'];
				continue;
			}

			$result = $this->resend( $id );

			if ( true === $result ) {
				++$counts['sent'];
			} elseif ( 'ffc_link_not_sent' === $result->get_error_code() ) {
				++$counts['failed'];
			} else {
				++$counts['skipped'];
			}
		}

		return $counts;
	}

	/**
	 * The stored row of a submission, decrypted, or null when there is none.
	 *
	 * Kept apart so the resend can be tested without a database.
	 *
	 * @param int $submission_id Submission ID.
	 * @return array<string, mixed>|null
	 */
	protected function fetch_submission( int $submission_id ): ?array {
		$submission = ( new SubmissionHandler() )->get_submission( $submission_id );

		return is_array( $submission ) ? $submission : null;
	}

	/**
	 * The adapter that sends the mail.
	 *
	 * @return EmailHandler
	 */
	private function email(): EmailHandler {
		$this->email ??= new EmailHandler();

		return $this->email;
	}
}
