<?php
/**
 * FormAudienceGuard — the audience stage of the submission pipeline (#3209).
 *
 * Runs after FieldSanitizer, so the submission's data exists to receive the
 * chosen group's snapshot.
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
 * Reads the group a person declares on a form with linked audiences.
 *
 * One group on offer is taken without asking; two or more need the posted
 * choice, which must be one of them, whatever the page drew. A form whose
 * linked audiences offer no group asks nothing and joins nobody.
 */
class FormAudienceGuard {

	/**
	 * Resolve the chosen group and write its snapshot into the context.
	 *
	 * @param SubmissionContext $ctx Submission context.
	 * @throws SubmissionRejected When a choice is needed and the posted one is missing or not on offer.
	 */
	public function apply( SubmissionContext $ctx ): void {
		$choices = FormAudience::choices( $ctx->form_id, $ctx->form_config );
		if ( array() === $choices ) {
			return;
		}
		$chosen = null;
		if ( 1 === count( $choices ) ) {
			$chosen = $choices[0];
		} else {
			$posted = SubmissionInput::int( $ctx, FormAudience::FIELD );
			foreach ( $choices as $choice ) {
				if ( $choice['id'] === $posted ) {
					$chosen = $choice;
					break;
				}
			}
		}
		if ( null === $chosen ) {
			throw new SubmissionRejected( array( 'message' => __( 'Choose the group you belong to.', 'ffcertificate' ) ) );
		}
		$ctx->submission_data = array_merge( $ctx->submission_data, FormAudience::data( $chosen ) );
		$ctx->audience_id     = $chosen['id'];
	}
}
