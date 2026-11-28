<?php
/**
 * TerminalJoinAccount — what a sign-up at the event does to the account once
 * the submission is saved (#2968).
 *
 * Runs after SubmissionPersister, which reports the account the submission
 * landed on and whether it made it.
 *
 * @package FreeFormCertificate\Frontend\Submission
 */

declare(strict_types=1);

namespace FreeFormCertificate\Frontend\Submission;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Signs in the person whose account the sign-up made, or sends the owner of
 * an account that already existed a link to set a new password.
 */
class TerminalJoinAccount {

	/**
	 * The transient, per account, that holds the reset link back for a day.
	 */
	public const RESET_TRANSIENT = 'ffc_join_reset_';

	/**
	 * Apply the sign-up to the account.
	 *
	 * @param SubmissionContext $ctx Submission context.
	 */
	public function apply( SubmissionContext $ctx ): void {
		if ( null === $ctx->join_account ) {
			return;
		}
		$user_id = $ctx->join_account['user_id'];

		if ( $ctx->join_account['created'] ) {
			// The password was chosen by the person in this same request,
			// so the session starts here, as an invitation's does.
			wp_set_current_user( $user_id );
			wp_set_auth_cookie( $user_id, false );
			return;
		}

		// Anyone can type a CPF/RF or an e-mail, so an existing account is
		// never signed in or changed: its owner gets the reset link, at the
		// address the account keeps, at most once a day.
		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User || false !== get_transient( self::RESET_TRANSIENT . $user_id ) ) {
			return;
		}
		set_transient( self::RESET_TRANSIENT . $user_id, 1, DAY_IN_SECONDS );
		retrieve_password( $user->user_login );
	}
}
