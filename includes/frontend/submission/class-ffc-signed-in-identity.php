<?php
/**
 * SignedInIdentity — the signed-in stage of the web submission pipeline (#3212).
 *
 * Runs after InviteGuard and TerminalJoinGuard, which own their own
 * identities, and before FieldRulesGuard, which checks the CPF/RF.
 *
 * @package FreeFormCertificate\Frontend\Submission
 */

declare(strict_types=1);

namespace FreeFormCertificate\Frontend\Submission;

use FreeFormCertificate\Frontend\FormPrefill;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ties a signed-in person's submission to their own account.
 *
 * The form drew the account's CPF/RF masked and posted nothing for it, so the
 * account's value is written here, replacing any the request carries; and the
 * account is what the submission links to, so an identifier typed on the form
 * never reaches another person's account. Not part of the REST pipeline: a
 * caller there submits on someone else's behalf.
 */
class SignedInIdentity {

	/**
	 * Write the account's identity into the context.
	 *
	 * @param SubmissionContext $ctx Submission context.
	 * @return void
	 */
	public function apply( SubmissionContext $ctx ): void {
		if ( null !== $ctx->invite || null !== $ctx->join_target || ! is_user_logged_in() ) {
			return;
		}
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return;
		}
		$ctx->account_user_id = $user_id;

		if ( ! self::asks_identifier( $ctx->fields_config ) ) {
			return;
		}
		$cpf_rf = FormPrefill::identifier( $user_id );
		if ( '' !== $cpf_rf ) {
			$ctx->submission_data['cpf_rf'] = $cpf_rf;
			$ctx->val_cpf                   = $cpf_rf;
		}
	}

	/**
	 * Whether the form asks for a CPF/RF.
	 *
	 * @param array<int, array<string, mixed>> $fields Stored fields.
	 * @return bool
	 */
	private static function asks_identifier( array $fields ): bool {
		foreach ( $fields as $field ) {
			if ( 'cpf_rf' === ( $field['name'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}
}
