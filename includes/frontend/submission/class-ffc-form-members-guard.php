<?php
/**
 * FormMembersGuard — the members-only stage of the submission pipeline (#3210).
 *
 * Runs after InviteGuard, so an invitation's account is known.
 *
 * @package FreeFormCertificate\Frontend\Submission
 */

declare(strict_types=1);

namespace FreeFormCertificate\Frontend\Submission;

use FreeFormCertificate\Frontend\FormAudience;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admits only the members of the audiences a form names, by the account's
 * membership now, never by what the page drew.
 *
 * The account is the one an invitation is for, or else the signed-in one;
 * through the REST API that is the calling account.
 */
class FormMembersGuard {

	/**
	 * Reject the request when the form admits members only and the account
	 * is not one.
	 *
	 * @param SubmissionContext $ctx Submission context.
	 * @throws SubmissionRejected When the account is missing or not a member.
	 */
	public function apply( SubmissionContext $ctx ): void {
		if ( ! FormAudience::members_only( $ctx->form_config ) ) {
			return;
		}
		$user_id = null !== $ctx->invite ? (int) $ctx->invite['user_id'] : get_current_user_id();
		if ( ! FormAudience::admits( $user_id, $ctx->form_config ) ) {
			throw new SubmissionRejected(
				array(
					'message' => $user_id > 0
						? FormAudience::refusal()
						: __( 'Sign in to submit this form.', 'ffcertificate' ),
				)
			);
		}
	}
}
