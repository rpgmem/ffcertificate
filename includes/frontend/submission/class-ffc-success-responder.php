<?php
/**
 * SuccessResponder — pipeline stages 16–17 (#563 Sprint 1, PR 1b).
 *
 * Builds the success message and the final response payload (message, PDF
 * data, rendered success HTML, and the quiz block when applicable) onto the
 * context. The thin orchestrator emits it via wp_send_json_success() — the
 * success-side mirror of the SubmissionRejected → wp_send_json_error() path.
 *
 * @package FreeFormCertificate\Frontend\Submission
 */

declare(strict_types=1);

namespace FreeFormCertificate\Frontend\Submission;

use FreeFormCertificate\Submissions\SubmissionHandler;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Success message + response assembly stage.
 */
class SuccessResponder {

	/**
	 * Submission handler.
	 *
	 * @var SubmissionHandler
	 */
	private $submission_handler;

	/**
	 * Constructor.
	 *
	 * @param SubmissionHandler $submission_handler Submission handler.
	 */
	public function __construct( SubmissionHandler $submission_handler ) {
		$this->submission_handler = $submission_handler;
	}

	/**
	 * Assemble the success response onto the context.
	 *
	 * @param SubmissionContext $ctx Submission context.
	 */
	public function apply( SubmissionContext $ctx ): void {
		if ( $ctx->awaiting_grading ) {
			$ctx->response = self::awaiting_grading_response();
			return;
		}
		if ( null !== $ctx->reprint_notice ) {
			$ctx->response = self::reprint_notice_response( $ctx->reprint_notice );
			return;
		}
		if ( $ctx->join_checkin ) {
			$user          = get_userdata( $ctx->join_user_id );
			$ctx->response = self::join_checkin_response(
				null !== $ctx->join_account && $ctx->join_account['created'],
				null !== $ctx->join_account && ! $ctx->join_account['created'] && $user instanceof \WP_User ? (string) $user->user_email : '',
				null !== $ctx->join_target && \FreeFormCertificate\Frontend\CertificateFormTarget::TYPE === $ctx->join_target['target_type'],
				\FreeFormCertificate\Frontend\CertificateCompletionLink::app_screen_url(),
				$ctx->join_awaits_attendance
			);
			return;
		}
		if ( null !== $ctx->join_account ) {
			$user          = get_userdata( $ctx->join_account['user_id'] );
			$ctx->response = self::join_response(
				$ctx->join_account['created'],
				$user instanceof \WP_User ? (string) $user->user_email : '',
				\FreeFormCertificate\Frontend\CertificateCompletionLink::app_screen_url()
			);
			return;
		}

		$form_config = $ctx->form_config;
		$is_reprint  = $ctx->is_reprint;
		$is_quiz     = $ctx->is_quiz;
		$quiz_score  = $ctx->quiz_score;

		// Success message. The auth code is rendered in the success card by
		// templates/submission-success.php, so it is deliberately kept out of
		// $msg to avoid showing the same code twice on reprint.
		$custom_message = isset( $form_config['success_message'] ) ? trim( $form_config['success_message'] ) : '';
		$msg            = $is_reprint
			? __( 'Certificate previously issued (Reprint).', 'ffcertificate' )
			: ( ! empty( $custom_message ) ? $custom_message : __( 'Success!', 'ffcertificate' ) );

		// Quiz passed message.
		if ( $is_quiz && ! $is_reprint && null !== $quiz_score ) {
			$show_score = ( $form_config['quiz_show_score'] ?? '1' ) === '1';
			$msg        = $show_score
				/* translators: %d: quiz score percentage */
				? sprintf( __( 'Congratulations! Score: %d%%. Certificate generated.', 'ffcertificate' ), $quiz_score['percent'] )
				: __( 'Congratulations! Quiz passed. Certificate generated.', 'ffcertificate' );

			$shown = SubmissionPersister::shown_results( $form_config, $quiz_score );
			if ( null !== $shown ) {
				$msg .= ' ' . sprintf(
					/* translators: 1: questions answered right, 2: questions scored. */
					_n( '%1$s of %2$s question answered correctly.', '%1$s of %2$s questions answered correctly.', $shown['question_count'], 'ffcertificate' ),
					number_format_i18n( $shown['correct_count'] ),
					number_format_i18n( $shown['question_count'] )
				);
			}
		}

		$response = array(
			'message'  => $msg,
			'pdf_data' => $ctx->pdf_data,
			'html'     => SuccessHtmlRenderer::generate_success_html(
				$ctx->submission_data,
				$ctx->form_id,
				$ctx->real_submission_date,
				$msg,
				$ctx->submission_id,
				$this->submission_handler,
				is_array( $ctx->pdf_data ) && isset( $ctx->pdf_data['filename'] ) ? (string) $ctx->pdf_data['filename'] : ''
			),
		);

		// Add quiz data to success response.
		if ( $is_quiz && null !== $quiz_score ) {
			$show_score       = ( $form_config['quiz_show_score'] ?? '1' ) === '1';
			$response['quiz'] = array(
				'passed'    => true,
				'score'     => $show_score ? $quiz_score['score'] : null,
				'max_score' => $show_score ? $quiz_score['max_score'] : null,
				'percent'   => $show_score ? $quiz_score['percent'] : null,
			);
		}

		$ctx->response = $response;
	}

	/**
	 * The response to a reprint whose link went by e-mail (#2241): a notice
	 * in place of the form, with no PDF and none of the certificate's data.
	 *
	 * @param string $message What the screen says.
	 * @return array{message: string, pdf_data: null, html: string, notice: true}
	 */
	public static function reprint_notice_response( string $message ): array {
		return array(
			'message'  => $message,
			'pdf_data' => null,
			'html'     => \FreeFormCertificate\Core\Notice::render(
				'info',
				'email',
				$message,
				'',
				array(
					'role' => 'status',
					'hook' => 'reprint-link',
				)
			),
			'notice'   => true,
		);
	}

	/**
	 * The response to a sign-up at the event (#2968): a notice in place of
	 * the form, with no PDF, leading to the certificate in the app.
	 *
	 * @param bool   $created Whether the submission made the account.
	 * @param string $email   The address the account keeps, shown masked.
	 * @param string $app     The app's Certificates screen, or '' without the app.
	 * @return array{message: string, pdf_data: null, html: string, notice: true}
	 */
	public static function join_response( bool $created, string $email, string $app ): array {
		if ( $created ) {
			$title = __( 'Your account was created', 'ffcertificate' );
			$text  = array( __( 'You are signed in, and your certificate was issued. Open the app to see it.', 'ffcertificate' ) );
		} else {
			$title = __( 'You already have an account', 'ffcertificate' );
			$text  = array(
				__( 'Your certificate was issued and linked to it. Sign in to the app to see it.', 'ffcertificate' ),
				'' !== $email
					/* translators: %s: the account's e-mail address, masked */
					? sprintf( __( 'If you do not remember the password, use the link we sent to %s to set a new one.', 'ffcertificate' ), \FreeFormCertificate\Core\DocumentFormatter::mask( \FreeFormCertificate\Core\DocumentFormatter::MASK_EMAIL, $email ) )
					: __( 'If you do not remember the password, use the link we sent to the account\'s e-mail to set a new one.', 'ffcertificate' ),
			);
		}
		$open = \FreeFormCertificate\Core\Button::html(
			array(
				'label'    => __( 'Open the app', 'ffcertificate' ),
				'category' => 'primary',
				'icon'     => 'award',
				'href'     => '' !== $app ? $app : \FreeFormCertificate\Core\PasswordInvite::dashboard_url(),
			)
		);
		return array(
			'message'  => $title,
			'pdf_data' => null,
			'html'     => \FreeFormCertificate\Core\Notice::render(
				'success',
				$created ? 'success' : 'user',
				$text,
				$title,
				array(
					'role'    => 'status',
					'hook'    => 'terminal-join',
					'actions' => $open,
				)
			),
			'notice'   => true,
		);
	}

	/**
	 * The response to a sign-up taken as a check-in (#2974): it replaces
	 * the form, with no certificate, and says what is still owed: the
	 * check-out, or the days the booking's attendance rule asks (#3231).
	 *
	 * @param bool   $created  Whether the submission made the account.
	 * @param string $email    For an account that already existed, the address it keeps, shown masked; '' otherwise.
	 * @param bool   $for_form Whether the certificate is this form's, issued at the check-out; false for a booking, whose day counts at the check-out.
	 * @param string $app      The app's Certificates screen, or '' without the app.
	 * @param bool   $awaits_attendance Whether the certificate waits on the booking's attendance rule rather than a check-out (#3231).
	 * @return array{message: string, pdf_data: null, html: string, notice: true}
	 */
	public static function join_checkin_response( bool $created, string $email, bool $for_form, string $app, bool $awaits_attendance = false ): array {
		if ( $awaits_attendance ) {
			$title  = __( 'Attendance recorded', 'ffcertificate' );
			$reason = __( 'The certificate is issued once your attendance meets what the event asks: come back on its other days and check in again, and you will be invited to the form that issues it.', 'ffcertificate' );
		} else {
			$title  = __( 'Check-in recorded', 'ffcertificate' );
			$reason = $for_form
				? __( 'The certificate is issued at the check-out: before you leave, show your presence code from the app to the terminal, or ask the team at the event.', 'ffcertificate' )
				: __( 'Your attendance counts once you check out: before you leave, show your presence code from the app to the terminal, or ask the team at the event.', 'ffcertificate' );
		}
		$text = array(
			$created ? __( 'Your account was created and you are signed in.', 'ffcertificate' ) : __( 'Your check-in is linked to your account.', 'ffcertificate' ),
			$reason,
		);
		if ( '' !== $email ) {
			/* translators: %s: the account's e-mail address, masked */
			$text[] = sprintf( __( 'If you do not remember the password, use the link we sent to %s to set a new one.', 'ffcertificate' ), \FreeFormCertificate\Core\DocumentFormatter::mask( \FreeFormCertificate\Core\DocumentFormatter::MASK_EMAIL, $email ) );
		}
		$open = \FreeFormCertificate\Core\Button::html(
			array(
				'label'    => __( 'Open the app', 'ffcertificate' ),
				'category' => 'primary',
				'icon'     => 'qr',
				'href'     => '' !== $app ? $app : \FreeFormCertificate\Core\PasswordInvite::dashboard_url(),
			)
		);
		return array(
			'message'  => $title,
			'pdf_data' => null,
			'html'     => \FreeFormCertificate\Core\Notice::render(
				'warning',
				'clock',
				$text,
				$title,
				array(
					'role'    => 'status',
					'hook'    => 'terminal-join',
					'actions' => $open,
				)
			),
			'notice'   => true,
		);
	}

	/**
	 * The response to an attempt a person has still to grade (#1732): it
	 * replaces the form, like a certificate does, but carries no PDF. The
	 * html is a system notice, which `ffc-frontend.js` places above the form
	 * title (#1842).
	 *
	 * @return array{message: string, pdf_data: null, html: string, quiz: array{pending: true}}
	 */
	public static function awaiting_grading_response(): array {
		$msg = __( 'Your answers were received. A person will grade the open answers; the result, and the certificate if you pass, will be sent to your email.', 'ffcertificate' );
		return array(
			'message'  => $msg,
			'pdf_data' => null,
			'html'     => \FreeFormCertificate\Core\Notice::render(
				'info',
				'clock',
				$msg,
				'',
				array(
					'role' => 'status',
					'hook' => 'awaiting-grading',
				)
			),
			'quiz'     => array( 'pending' => true ),
		);
	}
}
