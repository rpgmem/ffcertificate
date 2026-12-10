<?php
/**
 * FormProcessor
 * Handles form submission processing, validation, and restriction checks.
 *
 * V2.9.2: Unified PDF generation with FFC_PDF_Generator
 * v2.9.11: Using FFC_Utils for validation and sanitization
 * v2.9.13: Optimized detect_reprint() to use cpf_rf column with fallback
 * v2.10.0: LGPD - Validates consent checkbox (mandatory)
 * v3.3.0: Added strict types and type hints
 * v3.2.0: Migrated to namespace
 * v4.12.17: Extracted AccessRestrictionChecker and ReprintDetector for SRP compliance.
 *
 * @package FreeFormCertificate\Frontend
 */

declare(strict_types=1);

namespace FreeFormCertificate\Frontend;

use FreeFormCertificate\Submissions\SubmissionHandler;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Processor for form operations.
 */
class FormProcessor {

	/**
	 * Submission handler.
	 *
	 * @var SubmissionHandler
	 */
	private $submission_handler;

	/**
	 * Constructor
	 *
	 * @param SubmissionHandler $submission_handler Submission handler.
	 */
	public function __construct( SubmissionHandler $submission_handler ) {
		$this->submission_handler = $submission_handler;

		// AJAX hooks registered in Frontend::register_hooks() to avoid duplicate registration.
	}

	/**
	 * Handle form submission via AJAX
	 */
	public function handle_submission_ajax(): void {
		$ctx  = new Submission\SubmissionContext();
		$lock = new Submission\SubmissionIdentityLock();

		// #563 Sprint 1 — thin orchestrator over the submission pipeline.
		// Stages 1-13 (guards) validate/resolve into the context; stages
		// 14-17 persist the submission, render the PDF and assemble the
		// response. Any stage throws SubmissionRejected carrying the exact
		// wp_send_json_error payload; the single catch emits it. On success
		// SuccessResponder has populated $ctx->response, handed to
		// wp_send_json_success below.
		try {
			( new Submission\ScheduleExceptionGuard() )->apply( $ctx );
			( new Submission\IpRateLimitGuard() )->apply( $ctx );
			( new Submission\NonceGuard() )->apply( $ctx );
			( new Submission\SecurityFieldsGuard() )->apply( $ctx );
			( new Submission\FormConfigResolver() )->apply( $ctx );
			( new Submission\RequiredPresenceGuard() )->apply( $ctx );
			( new Submission\FieldSanitizer() )->apply( $ctx );
			( new Submission\InviteGuard() )->apply( $ctx );
			( new Submission\FormAudienceGuard() )->apply( $ctx );
			( new Submission\FormMembersGuard() )->apply( $ctx );
			( new Submission\TerminalJoinGuard() )->apply( $ctx );
			( new Submission\SignedInIdentity() )->apply( $ctx );
			( new Submission\FieldRulesGuard() )->apply( $ctx );
			( new Submission\DeviceSignalsResolver() )->apply( $ctx );
			( new Submission\GeofenceGuard() )->apply( $ctx );
			// From here to the response, one submission per form and person
			// at a time: the checks below read what earlier ones stored (#2695).
			$lock->apply( $ctx );
			( new Submission\RateLimitGuard() )->apply( $ctx );
			( new Submission\AccessRestrictionGuard() )->apply( $ctx );

			( new Submission\SubmissionPersister( $this->submission_handler ) )->apply( $ctx );
			( new Submission\TerminalJoinAccount( $this->submission_handler->get_repository() ) )->apply( $ctx );
			( new Submission\PdfStage( $this->submission_handler ) )->apply( $ctx );
			( new Submission\SuccessResponder( $this->submission_handler ) )->apply( $ctx );
		} catch ( Submission\SubmissionRejected $rejected ) {
			$lock->release();
			// Every rejection carries a usable challenge: SecurityFieldsGuard
			// redeems (and thereby spends) the one the client submitted, so a
			// later guard's rejection would otherwise leave the visitor unable
			// to retry. See SecurityService::with_fresh_challenge().
			// The replacement is bound to the form the visitor submitted to.
			wp_send_json_error(
				\FreeFormCertificate\Core\SecurityService::with_fresh_challenge( $rejected->get_payload(), \FreeFormCertificate\Core\Captcha\CaptchaContext::form( Submission\SubmissionInput::int( $ctx, 'form_id' ) ) )
			);
		}

		$lock->release();
		wp_send_json_success( $ctx->response );
	}
}
