<?php
/**
 * TerminalJoinGuard — the on-site sign-up stage of the submission pipeline
 * (#2968).
 *
 * Runs after InviteGuard: a terminal's completion link is an invitation, and
 * it opens a form that opens only from the terminal as well.
 *
 * @package FreeFormCertificate\Frontend\Submission
 */

declare(strict_types=1);

namespace FreeFormCertificate\Frontend\Submission;

use FreeFormCertificate\Core\PasswordInvite;
use FreeFormCertificate\Core\TerminalJoinPass;
use FreeFormCertificate\Frontend\CertificateFormTarget;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admits a person sent by a terminal's sign-up code, with the password they
 * chose, or refuses a form that opens only from the terminal.
 *
 * The form's own rules still apply to the submission: the pass only says
 * where the phone came from.
 */
class TerminalJoinGuard {

	/**
	 * Read the pass and the password into the context.
	 *
	 * @param SubmissionContext $ctx Submission context.
	 * @param int|null          $now Unix time; the tests pass their own.
	 * @throws SubmissionRejected When the pass expired, the form needs one, or the password does not do.
	 */
	public function apply( SubmissionContext $ctx, ?int $now = null ): void {
		$pass     = trim( SubmissionInput::string( $ctx, TerminalJoinPass::QUERY_VAR ) );
		$read     = '' !== $pass ? CertificateFormTarget::join_pass( $ctx->form_id, $pass, $now ?? time() ) : null;
		$terminal = null === $read ? 0 : $read['terminal_id'];

		if ( null === $read ) {
			if ( '' !== $pass ) {
				\FreeFormCertificate\Core\TerminalJoinRefusals::record( 'pass_expired', array( 'form_id' => $ctx->form_id ), $now );
				throw new SubmissionRejected( array( 'message' => __( 'This sign-up link expired. Read the code on the event\'s terminal again.', 'ffcertificate' ) ) );
			}
			if ( null === $ctx->invite && CertificateFormTarget::opens_only_from_terminal( $ctx->form_id ) ) {
				throw new SubmissionRejected( array( 'message' => __( 'This form is filled in at the event: read the code on the event\'s terminal with your phone.', 'ffcertificate' ) ) );
			}
			return;
		}

		$ctx->join_terminal = $terminal;
		$ctx->join_target   = array(
			'target_type' => $read['target_type'],
			'target_id'   => $read['target_id'],
		);
		// A signed-in person already has the account the certificate links to.
		if ( is_user_logged_in() ) {
			return;
		}

		// A password is not sanitised: that would change it. It is only
		// compared and measured, then handed to wp_set_password().
		$password = SubmissionInput::raw( $ctx, 'ffc_join_password' );
		$confirm  = SubmissionInput::raw( $ctx, 'ffc_join_password_confirm' );
		$password = is_string( $password ) ? $password : '';
		$confirm  = is_string( $confirm ) ? $confirm : '';
		if ( strlen( $password ) < PasswordInvite::MIN_PASSWORD_LENGTH ) {
			throw new SubmissionRejected(
				array(
					/* translators: %d: minimum number of characters */
					'message' => sprintf( __( 'Choose a password of at least %d characters.', 'ffcertificate' ), PasswordInvite::MIN_PASSWORD_LENGTH ),
				)
			);
		}
		if ( $password !== $confirm ) {
			throw new SubmissionRejected( array( 'message' => __( 'The two passwords are not the same.', 'ffcertificate' ) ) );
		}
		$ctx->join_password = $password;
	}
}
