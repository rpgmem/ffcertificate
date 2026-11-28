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
 * an account that already existed a link to set a new password; then tells
 * the target the sign-up was for, so an audience booking records presence.
 */
class TerminalJoinAccount {

	/**
	 * Writes the booking onto the submission; null leaves it alone.
	 *
	 * @var \FreeFormCertificate\Repositories\SubmissionRepository|null
	 */
	private $repository;

	/**
	 * The transient, per account, that holds the reset link back for a day.
	 */
	public const RESET_TRANSIENT = 'ffc_join_reset_';

	/**
	 * The action fired once a sign-up at the event issued its certificate:
	 * `( string $target_type, int $target_id, int $user_id, int $terminal_id, int $submission_id )`.
	 * The Audience module records presence on the booking from it; the
	 * certificate module needs nothing more.
	 */
	public const SUBMITTED_ACTION = 'ffc_terminal_join_submitted';

	/**
	 * The target type of an audience booking, as the pass names it.
	 */
	private const BOOKING_TYPE = 'audience_booking';

	/**
	 * Build the stage.
	 *
	 * @param \FreeFormCertificate\Repositories\SubmissionRepository|null $repository Submissions; the pipeline passes the handler's.
	 */
	public function __construct( $repository = null ) {
		$this->repository = $repository;
	}

	/**
	 * Apply the sign-up to the account and tell its target.
	 *
	 * @param SubmissionContext $ctx Submission context.
	 */
	public function apply( SubmissionContext $ctx ): void {
		$user_id = $this->account( $ctx );
		if ( null === $ctx->join_target || $ctx->is_reprint || $ctx->submission_id <= 0 || $user_id <= 0 ) {
			return;
		}

		// A certificate issued through a booking's sign-up names the
		// booking, as an invited one does (#1948).
		if ( self::BOOKING_TYPE === $ctx->join_target['target_type'] && null !== $this->repository ) {
			$this->repository->update( $ctx->submission_id, array( 'audience_booking_id' => $ctx->join_target['target_id'] ) );
		}

		do_action( 'ffc_terminal_join_submitted', $ctx->join_target['target_type'], $ctx->join_target['target_id'], $user_id, $ctx->join_terminal, $ctx->submission_id );
	}

	/**
	 * Apply the sign-up to the account, and say whose it is: the account the
	 * submission made or reached, the signed-in person's, or 0.
	 *
	 * @param SubmissionContext $ctx Submission context.
	 * @return int
	 */
	private function account( SubmissionContext $ctx ): int {
		if ( null === $ctx->join_account ) {
			return 0 !== $ctx->join_terminal && is_user_logged_in() ? get_current_user_id() : 0;
		}
		$user_id = $ctx->join_account['user_id'];

		if ( $ctx->join_account['created'] ) {
			// The password was chosen by the person in this same request,
			// so the session starts here, as an invitation's does.
			wp_set_current_user( $user_id );
			wp_set_auth_cookie( $user_id, false );
			return $user_id;
		}

		// Anyone can type a CPF/RF or an e-mail, so an existing account is
		// never signed in or changed: its owner gets the reset link, at the
		// address the account keeps, at most once a day.
		$user = get_userdata( $user_id );
		if ( $user instanceof \WP_User && false === get_transient( self::RESET_TRANSIENT . $user_id ) ) {
			set_transient( self::RESET_TRANSIENT . $user_id, 1, DAY_IN_SECONDS );
			retrieve_password( $user->user_login );
		}
		return $user_id;
	}
}
