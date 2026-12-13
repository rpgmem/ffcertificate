<?php
/**
 * SubmissionPersister — pipeline stage 14 (#563 Sprint 1, PR 1b).
 *
 * Persists the submission and resolves the reprint/quiz outcome. Covers both
 * the quiz flow (score, attempt limits, status transitions, reprint of an
 * already-passed certificate) and the normal flow (reprint detection, fresh
 * insert, one-use ticket consumption, schedule-exception override). Rejects
 * via SubmissionRejected for exhausted quiz attempts, a failed quiz attempt
 * (feedback payload), or a repository save error — preserving the exact
 * wp_send_json_error payloads the monolith emitted.
 *
 * Takes the SubmissionHandler as an instance dependency (it is already an
 * object, not a static hub) — the first pipeline stage to carry a collaborator
 * by constructor.
 *
 * @package FreeFormCertificate\Frontend\Submission
 */

declare(strict_types=1);

namespace FreeFormCertificate\Frontend\Submission;

use FreeFormCertificate\Core\ArrayValue;
use FreeFormCertificate\Core\SubmissionStatus;
use FreeFormCertificate\Submissions\SubmissionHandler;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Submission persistence + reprint/quiz resolution stage.
 */
class SubmissionPersister {

	/**
	 * Highest window-leave count a submission records (#1731).
	 */
	public const MAX_FOCUS_LOSSES = 999;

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
	 * Persist the submission, and settle the ticket it claimed (#2341).
	 *
	 * A ticket claimed by AccessRestrictionGuard leaves the form's list once
	 * a row holds it; a request that ends without one, refused or failed,
	 * gives the claim back, so the participant can use the ticket again.
	 *
	 * @param SubmissionContext $ctx Submission context.
	 * @throws \Throwable A SubmissionRejected on exhausted/failed quiz attempts or a
	 *                    save error, or whatever the save throws, after the
	 *                    claim is given back.
	 */
	public function apply( SubmissionContext $ctx ): void {
		try {
			$this->persist( $ctx );
		} catch ( \Throwable $e ) {
			if ( $ctx->ticket_claim_open ) {
				$ctx->ticket_claim_open = false;
				\FreeFormCertificate\Frontend\AccessRestrictionChecker::release_ticket( $ctx->form_id, $ctx->val_ticket );
			}
			throw $e;
		}
		// A reprint writes no row, and keeps the old behaviour: the ticket
		// that reached it leaves the list.
		$this->settle_ticket( $ctx );
	}

	/**
	 * Remove the claimed ticket from the form's list, once a row holds it.
	 *
	 * @param SubmissionContext $ctx Submission context.
	 */
	private function settle_ticket( SubmissionContext $ctx ): void {
		if ( ! $ctx->ticket_claim_open ) {
			return;
		}
		$ctx->ticket_claim_open = false;
		\FreeFormCertificate\Frontend\AccessRestrictionChecker::consume_ticket( $ctx->form_id, $ctx->val_ticket );
	}

	/**
	 * Persist the submission, populating the context for the response stages.
	 *
	 * @param SubmissionContext $ctx Submission context.
	 * @throws SubmissionRejected On exhausted/failed quiz attempts or a save error.
	 */
	private function persist( SubmissionContext $ctx ): void {
		$form_id                    = $ctx->form_id;
		$form_config                = $ctx->form_config;
		$fields_config              = $ctx->fields_config;
		$user_email                 = $ctx->user_email;
		$val_cpf                    = $ctx->val_cpf;
		$val_ticket                 = $ctx->val_ticket;
		$has_exception              = $ctx->has_exception;
		$schedule_exception_payload = $ctx->schedule_exception_payload;

		// Operate on a local copy (process_submission mutates it by reference);
		// written back to the context at the end for the response stages.
		$submission_data = $ctx->submission_data;

		// === Quiz Mode Processing (v4.9.0) ===.
		$is_quiz         = ! empty( $form_config['quiz_enabled'] ) && '1' === $form_config['quiz_enabled'];
		$form_post       = get_post( $form_id );
		$form_post_title = $form_post ? (string) $form_post->post_title : '';
		$is_reprint      = false;
		$quiz_score      = null;
		$awaiting        = false;

		if ( $is_quiz ) {
			// Calculate quiz score.
			$quiz_score    = $this->calculate_quiz_score( $fields_config, $submission_data );
			$passing_score = ArrayValue::int( $form_config, 'quiz_passing_score', 70 );
			$max_attempts  = ArrayValue::int( $form_config, 'quiz_max_attempts', 0 );
			$passed        = $quiz_score['percent'] >= $passing_score;

			// Store quiz data in submission.
			$submission_data['_quiz_score']     = $quiz_score['score'];
			$submission_data['_quiz_max_score'] = $quiz_score['max_score'];
			$submission_data['_quiz_percent']   = $quiz_score['percent'];
			$submission_data['_quiz_passed']    = $passed ? '1' : '0';
			// Read by `{{correct_count}}` / `{{question_count}}` (#1730).
			$submission_data['_quiz_correct_count']  = $quiz_score['correct_count'];
			$submission_data['_quiz_question_count'] = $quiz_score['question_count'];
			// How many times the participant left the window (#1731). The
			// browser counts it, so it is a record, not evidence: it is kept
			// only when the form asks for it, and capped.
			if ( \FreeFormCertificate\Core\QuizLeaveLevel::OFF !== \FreeFormCertificate\Core\QuizLeaveLevel::of( $form_config ) ) {
				$submission_data['_quiz_focus_losses'] = min( self::MAX_FOCUS_LOSSES, SubmissionInput::int( $ctx, 'ffc_quiz_focus_losses' ) );
			}

			// An open answer a person grades holds the result back (#1732).
			$awaiting_grading = array() !== $quiz_score['pending'];
			$awaiting         = $awaiting_grading;
			if ( $awaiting_grading ) {
				$submission_data['_quiz_pending'] = $quiz_score['pending'];
			}

			// Find existing quiz submission for this CPF + form. Without a
			// ticket it is the row the rate-limit guard already fetched (#2241).
			/**
			 * A submissions row as `$wpdb` returns it.
			 *
			 * @var (\stdClass&object{id: numeric-string, status: string, data: string|null, submission_date: string, auth_code?: string|null})|null $existing
			 */
			$existing = '' === $val_ticket
				? \FreeFormCertificate\Frontend\ReprintDetector::row_for( $ctx )
				: $this->find_quiz_submission( $form_id, $val_cpf );

			// While an attempt waits to be graded, its result is not known, so
			// neither is whether another attempt is needed (#1732).
			if ( $existing && SubmissionStatus::QUIZ_PENDING === $existing->status ) {
				throw new SubmissionRejected(
					array(
						'message' => __( 'Your previous answers are still being graded. The result will be sent to your email.', 'ffcertificate' ),
						'quiz'    => array( 'awaiting_grading' => true ),
					)
				);
			}

			// If already passed (status=publish), treat as reprint.
			if ( $existing && 'publish' === $existing->status ) {
				$submission_id        = (int) $existing->id;
				$real_submission_date = $existing->submission_date;
				$is_reprint           = true;

				// A passed quiz is a certificate like any other: without a
				// ticket, only its logged-in owner gets it on screen (#2342).
				if ( '' === $val_ticket ) {
					$this->send_to_stranger( $ctx, \FreeFormCertificate\Frontend\ReprintDetector::for_context( $ctx ), $submission_id );
				}

				// Surface the stored auth_code for the success card/message.
				if ( ! empty( $existing->auth_code ) && empty( $submission_data['auth_code'] ) ) {
					$submission_data['auth_code'] = $existing->auth_code;
				}
			} else {
				// Count attempts.
				$prev_attempt                     = $existing ? self::previous_attempt( $existing ) : 0;
				$attempt_number                   = $prev_attempt + 1;
				$submission_data['_quiz_attempt'] = $attempt_number;

				// Check attempt limit.
				if ( $max_attempts > 0 && $attempt_number > $max_attempts ) {
					throw new SubmissionRejected(
						array(
							'message' => __( 'Maximum quiz attempts reached for this CPF/RF.', 'ffcertificate' ),
							'quiz'    => array( 'attempts_exhausted' => true ),
						)
					);
				}

				// Determine status.
				if ( $awaiting_grading ) {
					$quiz_status = SubmissionStatus::QUIZ_PENDING;
				} elseif ( $passed ) {
					$quiz_status = 'publish';
				} elseif ( $max_attempts > 0 && $attempt_number >= $max_attempts ) {
					$quiz_status = 'quiz_failed';
				} else {
					$quiz_status = 'quiz_in_progress';
				}

				if ( $existing ) {
					// UPDATE existing submission.
					$submission_id = (int) $existing->id;
					$repo          = $this->submission_handler->get_repository();

					// Build updated data JSON.
					$mandatory_keys = array( 'email', 'cpf_rf', 'auth_code', 'ffc_lgpd_consent' );
					$extra_data     = array_diff_key( $submission_data, array_flip( $mandatory_keys ) );
					$data_json_raw  = wp_json_encode( $extra_data );
					$data_json      = $data_json_raw ? $data_json_raw : '{}';

					// `submission_date` is a unix UTC int (Category A); a MySQL
					// date string here was truncated to its year (#2241).
					$now           = time();
					$update_fields = array(
						'status'          => $quiz_status,
						'submission_date' => $now,
					);
					if ( class_exists( '\FreeFormCertificate\Core\Encryption' ) && \FreeFormCertificate\Core\Encryption::is_configured() ) {
						$update_fields['data_encrypted'] = \FreeFormCertificate\Core\Encryption::encrypt( $data_json );
					} else {
						$update_fields['data'] = $data_json;
					}

					if ( false === $repo->update( $submission_id, $update_fields ) ) {
						throw new SubmissionRejected(
							array(
								'code'    => 'db_error',
								'message' => __( "We couldn't save your submission. Try again — if the problem persists, contact the organizer.", 'ffcertificate' ),
							)
						);
					}
					$real_submission_date = (string) $now;
					$this->settle_ticket( $ctx );

					// A retry that passes is the moment the certificate exists,
					// so it is e-mailed now, as a first attempt's insert is.
					if ( 'publish' === $quiz_status ) {
						$this->submission_handler->schedule_async_pipeline( $submission_id );
					}
				} else {
					// INSERT new submission via existing handler.
					$submission_id = $this->submission_handler->process_submission(
						$form_id,
						$form_post_title,
						$submission_data,
						$user_email,
						$fields_config,
						$form_config,
						$ctx->account_user_id > 0 ? array( 'account' => $ctx->account_user_id ) : array()
					);

					if ( is_wp_error( $submission_id ) ) {
						// 6.6.4 Sprint 7 — wrap the raw repository error with
						// empathetic guidance. The raw message is often a
						// SQL/wpdb string ("Duplicate entry"…) actionable only
						// for admins. Surface the original as `code` for support
						// triage and give the user a recovery path.
						throw new SubmissionRejected(
							array(
								'code'    => $submission_id->get_error_code(),
								'message' => __( "We couldn't save your submission. Try again — if the problem persists, contact the organizer.", 'ffcertificate' ),
								'detail'  => $submission_id->get_error_message(),
							)
						);
					}

					$this->settle_ticket( $ctx );

					// Update status if not publish.
					if ( 'publish' !== $quiz_status ) {
						$this->submission_handler->get_repository()->updateStatus( $submission_id, $quiz_status );
					}

					// An instant, as the row stores it: a site-time string read
					// back as UTC moved the success card's time by the offset (#2695).
					$real_submission_date = (string) time();
				}

				// If not passed, return quiz feedback (no certificate). An
				// attempt awaiting grading has no result yet (#1732).
				if ( ! $passed && ! $awaiting_grading ) {
					$remaining  = ( $max_attempts > 0 ) ? max( 0, $max_attempts - $attempt_number ) : -1;
					$show_score = ( $form_config['quiz_show_score'] ?? '1' ) === '1';

					if ( 'quiz_failed' === $quiz_status ) {
						$msg = $show_score
							/* translators: %d: quiz score percentage */
							? sprintf( __( 'Quiz failed. Score: %d%%. Maximum attempts reached.', 'ffcertificate' ), $quiz_score['percent'] )
							: __( 'Quiz failed. Maximum attempts reached.', 'ffcertificate' );
					} else {
						$msg = $show_score
							/* translators: 1: score percentage, 2: remaining attempts */
							? sprintf( __( 'Score: %1$d%%. You can try again (%2$d attempts remaining).', 'ffcertificate' ), $quiz_score['percent'], $remaining )
							/* translators: %d: number of remaining quiz attempts */
							: sprintf( __( 'Not passed. You can try again (%d attempts remaining).', 'ffcertificate' ), $remaining );

						if ( -1 === $remaining ) {
							$msg = $show_score
								/* translators: %d: quiz score percentage */
								? sprintf( __( 'Score: %d%%. You can try again.', 'ffcertificate' ), $quiz_score['percent'] )
								: __( 'Not passed. You can try again.', 'ffcertificate' );
						}
					}

					$shown = self::shown_results( $form_config, $quiz_score );
					if ( null !== $shown ) {
						$msg .= ' ' . sprintf(
							/* translators: 1: questions answered right, 2: questions scored. */
							_n( '%1$s of %2$s question answered correctly.', '%1$s of %2$s questions answered correctly.', $shown['question_count'], 'ffcertificate' ),
							number_format_i18n( $shown['correct_count'] ),
							number_format_i18n( $shown['question_count'] )
						);
					}

					throw new SubmissionRejected(
						array(
							'message' => $msg,
							'quiz'    => array(
								'passed'    => false,
								'score'     => $show_score ? $quiz_score['score'] : null,
								'max_score' => $show_score ? $quiz_score['max_score'] : null,
								'percent'   => $show_score ? $quiz_score['percent'] : null,
								'attempt'   => $attempt_number,
								'remaining' => $remaining,
								'status'    => $quiz_status,
								'results'   => $shown,
							),
						)
					);
				}
			}
		} else {
			// === Normal (non-quiz) flow ===.

			// Detect reprint, from the submission's single lookup (#2241).
			$reprint_result = \FreeFormCertificate\Frontend\ReprintDetector::for_context( $ctx );
			$is_reprint     = $reprint_result['is_reprint'];

			// A sign-up for a target that counts a person only once they
			// check out is a check-in (#2974), and so is one whose day does
			// not yet meet the booking's attendance rule (#3231): the
			// account is made or reached, and the certificate waits.
			$join_hold = $is_reprint ? '' : self::join_hold( $ctx );
			if ( '' !== $join_hold ) {
				$ctx->join_awaits_attendance = 'attendance' === $join_hold;
				$this->join_check_in( $ctx, $submission_data );
				$ctx->submission_data = $submission_data;
				$ctx->submission_id   = 0;
				$ctx->is_quiz         = false;
				return;
			}

			if ( $is_reprint ) {
				// Reprint - use existing submission ID (convert to int from wpdb string).
				$submission_id        = (int) $reprint_result['id'];
				$real_submission_date = $reprint_result['date'];

				// A certificate in the trash is revoked (#2241): it is not
				// handed back, and a new one is not issued in its place.
				if ( SubmissionStatus::TRASH === $reprint_result['status'] ) {
					throw new SubmissionRejected(
						array(
							'code'    => 'certificate_revoked',
							'message' => \FreeFormCertificate\Frontend\VerificationHandler::revoked_message( $reprint_result['revoked_at'] ),
						)
					);
				}

				// Anyone can type a CPF/RF, so only its logged-in owner gets
				// the certificate on screen; anyone else gets its link sent to
				// the address stored on it (#2241). A ticket is a code its
				// holder was given, and keeps handing the certificate over.
				if ( '' === $val_ticket ) {
					$this->send_to_stranger( $ctx, $reprint_result, $submission_id );
				}

				// Surface the existing auth_code so the success card and message can show it.
				if ( isset( $reprint_result['data']['auth_code'] ) && empty( $submission_data['auth_code'] ) ) {
					$submission_data['auth_code'] = $reprint_result['data']['auth_code'];
				}
			} else {
				// New submission - save to database. A certificate completed
				// through a terminal reading's link takes the code the reading
				// reserved and the reading's time as its issue time (#2938).
				$reserved = self::reserved_by_reading( $ctx );
				if ( null !== $reserved ) {
					$submission_data['auth_code'] = $reserved['code'];
				}
				$submission_id = $this->submission_handler->process_submission(
					$form_id,
					$form_post_title,
					$submission_data,
					$user_email,
					$fields_config,
					$form_config,
					array_merge(
						null !== $reserved ? array( 'submission_date' => $reserved['read_at'] ) : array(),
						'' !== $ctx->join_password ? array( 'join_password' => $ctx->join_password ) : array()
					)
				);
				if ( '' !== $ctx->join_password ) {
					$ctx->join_account = $this->submission_handler->join_account();
				}

				if ( is_wp_error( $submission_id ) ) {
					// 6.6.4 Sprint 7 — see the quiz branch above for the
					// rationale. Empathetic top-level message; raw repo error
					// preserved under `detail` for admin triage.
					throw new SubmissionRejected(
						array(
							'code'    => $submission_id->get_error_code(),
							'message' => __( "We couldn't save your submission. Try again — if the problem persists, contact the organizer.", 'ffcertificate' ),
							'detail'  => $submission_id->get_error_message(),
						)
					);
				}

				// The submission's instant, as the row stores it (#2695).
				$real_submission_date = (string) ( null !== $reserved ? $reserved['read_at'] : time() );

				// The row holds the ticket now, so it leaves the list (#2341).
				$this->settle_ticket( $ctx );

				// #366 Sprint 6 — persist the override TIME columns on the
				// freshly inserted row + emit the two audit log entries. Runs
				// only on new submissions (reprint path returns the original
				// row unmodified — exceptions are strictly one-use).
				// `$has_exception` and `$schedule_exception_payload` are
				// correlated (both set together in ScheduleExceptionGuard), so
				// the null payload case is already excluded by the boolean.
				if ( $has_exception ) {
					$this->maybe_persist_schedule_exception(
						(int) $submission_id,
						$form_id,
						(array) $schedule_exception_payload,
						(string) $val_cpf
					);
				}
			}
		}

		// An invited submission names its booking (#1948). A reprint already
		// carries it from the first time.
		if ( null !== $ctx->invite && ! empty( $ctx->invite['completion'] ) && (int) $submission_id > 0 ) {
			// A terminal's completion link is spent by the certificate it
			// leads to (#2891), a reprint of one already issued included.
			\FreeFormCertificate\Frontend\CertificateCompletionLink::complete( $form_id, $ctx->invite['user_id'], (int) $submission_id );
		} elseif ( null !== $ctx->invite && ! $is_reprint && (int) $submission_id > 0 ) {
			$this->submission_handler->get_repository()->update( (int) $submission_id, array( 'audience_booking_id' => $ctx->invite['booking_id'] ) );
		}

		// The group the person declared (#3209) is joined once the
		// certificate exists: never on a reprint, which changes nothing, and
		// never while a quiz attempt waits to be graded.
		if ( ! $is_reprint && ! $awaiting && $ctx->audience_id > 0 && (int) $submission_id > 0 ) {
			$this->join_audience( $ctx, (int) $submission_id );
		}

		$ctx->submission_data      = $submission_data;
		$ctx->submission_id        = (int) $submission_id;
		$ctx->real_submission_date = (string) $real_submission_date;
		$ctx->is_reprint           = $is_reprint;
		$ctx->is_quiz              = $is_quiz;
		$ctx->quiz_score           = $quiz_score;
		$ctx->awaiting_grading     = $awaiting && ! $is_reprint;
	}

	/**
	 * Place the account in the group the person declared (#3209).
	 *
	 * A signed-in person joins with their own account, whatever identifier
	 * they typed; anyone else with the account the submission was linked to,
	 * and a submission linked to none joins nobody.
	 *
	 * @param SubmissionContext $ctx           Submission context.
	 * @param int               $submission_id The certificate's submission.
	 * @return void
	 */
	private function join_audience( SubmissionContext $ctx, int $submission_id ): void {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			$row     = $this->submission_handler->get_repository()->findById( $submission_id );
			$user_id = is_array( $row ) ? (int) ( $row['user_id'] ?? 0 ) : 0;
		}
		\FreeFormCertificate\Frontend\FormAudience::join( $user_id, $ctx->audience_id, $ctx->form_id, $submission_id );
	}

	/**
	 * Why a sign-up at the event must not issue its certificate now, or ''
	 * when it may: `checkout` for a target that counts a person only once
	 * they check out (#2974); `attendance` for one whose attendance rule
	 * the day being recorded does not yet meet (#3231).
	 *
	 * The person is known here only when signed in; otherwise only the day
	 * being recorded counts, so the check fails closed and the certificate
	 * comes through the post-event form once the rule is met.
	 *
	 * @param SubmissionContext $ctx Submission context.
	 * @return string
	 */
	private static function join_hold( SubmissionContext $ctx ): string {
		if ( null === $ctx->join_target ) {
			return '';
		}
		$found = \FreeFormCertificate\Core\AttendanceTargetRegistry::terminal(
			\FreeFormCertificate\Core\TerminalTargetKey::of( $ctx->join_target['target_type'], $ctx->join_target['target_id'] )
		);
		if ( null === $found ) {
			return '';
		}
		if ( $found['target']->terminal_requires_checkout( $found['id'] ) ) {
			return 'checkout';
		}
		$user_id = is_user_logged_in() ? get_current_user_id() : 0;
		return $found['target']->terminal_join_completes_attendance( $found['id'], $user_id, time() ) ? '' : 'attendance';
	}

	/**
	 * Take a sign-up at the event as a check-in (#2974): make or reach the
	 * account and save no certificate. For a stand-alone form the reading
	 * waits on the check-out and keeps what the person typed, and the
	 * ticket, for the certificate; for a booking the attendance is the
	 * booking's to record, and its post-event form follows the day.
	 *
	 * @param SubmissionContext    $ctx             Submission context.
	 * @param array<string, mixed> $submission_data Sanitized submission data.
	 * @throws SubmissionRejected When no account could be made or reached.
	 */
	private function join_check_in( SubmissionContext $ctx, array $submission_data ): void {
		$account = '' !== $ctx->join_password
			? $this->submission_handler->join_account_only( $submission_data, $ctx->user_email, $ctx->join_password )
			: null;
		$user_id = null !== $account ? $account['user_id'] : ( is_user_logged_in() ? get_current_user_id() : 0 );
		if ( $user_id <= 0 ) {
			throw new SubmissionRejected(
				array(
					'code'    => 'join_account_failed',
					'message' => __( "We couldn't save your submission. Try again — if the problem persists, contact the organizer.", 'ffcertificate' ),
				)
			);
		}
		$ctx->join_account = $account;
		$ctx->join_checkin = true;
		$ctx->join_user_id = $user_id;
		if ( null !== $ctx->join_target && \FreeFormCertificate\Frontend\CertificateFormTarget::TYPE === $ctx->join_target['target_type'] ) {
			\FreeFormCertificate\Frontend\CertificateFormTarget::hold_join( $ctx->form_id, $user_id, $ctx->join_terminal, time(), $submission_data, $ctx->ticket_claim_open ? $ctx->val_ticket : '' );
		}
	}

	/**
	 * Hand a reprint to a caller who is not its logged-in owner by e-mail.
	 *
	 * Anyone can type a CPF/RF, so the certificate goes to the address stored
	 * on it and the screen only says where, masked (#2241). The quiz path
	 * reaches here too: a passed attempt is a certificate (#2342).
	 *
	 * @param SubmissionContext                                              $ctx            Submission context.
	 * @param array{user_id: int, email: string, data: array<string, mixed>} $reprint_result The stored submission.
	 * @param int                                                            $submission_id  Submission ID.
	 * @return void
	 */
	private function send_to_stranger( SubmissionContext $ctx, array $reprint_result, int $submission_id ): void {
		$owner = $reprint_result['user_id'];
		if ( $owner > 0 && get_current_user_id() === $owner ) {
			return;
		}

		$stored_email        = '' !== $reprint_result['email'] ? $reprint_result['email'] : ArrayValue::string( $reprint_result['data'], 'email' );
		$sent                = ( new \FreeFormCertificate\Submissions\ReprintLinkMailer() )->send( $submission_id, $stored_email );
		$ctx->reprint_notice = \FreeFormCertificate\Submissions\ReprintLinkMailer::message( $sent );
	}

	/**
	 * Which questions were answered right, when the form shows it (#1730).
	 *
	 * Names the question and whether it was right — never the right
	 * answer, which a participant with attempts left would simply copy.
	 *
	 * @param array<string, mixed> $form_config Form configuration.
	 * @param array<string, mixed> $quiz_score  Score, as {@see QuizScorer::score()} returns it.
	 * @return array{correct_count: int, question_count: int, fields: array<string, bool>}|null
	 */
	public static function shown_results( array $form_config, array $quiz_score ): ?array {
		if ( '1' !== ArrayValue::string( $form_config, 'quiz_show_correct', '0' ) ) {
			return null;
		}
		$fields = array();
		foreach ( is_array( $quiz_score['results'] ?? null ) ? $quiz_score['results'] : array() as $name => $right ) {
			$fields[ (string) $name ] = true === $right;
		}
		return array(
			'correct_count'  => ArrayValue::int( $quiz_score, 'correct_count', 0 ),
			'question_count' => ArrayValue::int( $quiz_score, 'question_count', 0 ),
			'fields'         => $fields,
		);
	}

	/**
	 * The attempt number a stored quiz row records (#2241).
	 *
	 * With encryption on, the attempt lives in `data_encrypted` and `data` is
	 * NULL, so reading `data` alone counted every attempt as the first and
	 * the limit never held. A row that exists records one attempt at least,
	 * so a row whose payload cannot be read still counts as one.
	 *
	 * @param object $existing Stored submission row.
	 * @return int At least 1.
	 */
	public static function previous_attempt( object $existing ): int {
		$json = \FreeFormCertificate\Core\Encryption::decrypt_field( (array) $existing, 'data' );
		$data = json_decode( '' !== $json ? $json : '{}', true );
		return max( 1, ArrayValue::int( is_array( $data ) ? $data : array(), '_quiz_attempt', 0 ) );
	}

	/**
	 * Calculate the quiz score of a submission (#1730: {@see QuizScorer}).
	 *
	 * @param array<int, array<string, mixed>> $fields_config Form fields configuration.
	 * @param array<string, mixed>             $submission_data User's submitted data.
	 * @return array{score: int, max_score: int, percent: int, correct_count: int, question_count: int, results: array<string, bool>, pending: list<string>}
	 */
	public function calculate_quiz_score( array $fields_config, array $submission_data ): array {
		return ( new QuizScorer() )->score( $fields_config, $submission_data );
	}

	/**
	 * Find existing quiz submission for a CPF + form combination
	 *
	 * Returns the most recent submission (any quiz status: in_progress, failed, or publish).
	 *
	 * Without encryption keys no identifier is stored at all — the insert
	 * writes neither the CPF/RF nor a hash of it — so there is nothing to find
	 * by, and attempt limits cannot hold on such an install. WordPress writes
	 * the keys at install, so this is a broken configuration, not a mode.
	 *
	 * @param int    $form_id Form ID.
	 * @param string $cpf     CPF/RF value.
	 * @return (\stdClass&object{id: numeric-string, status: string, data: string|null, submission_date: string})|null
	 */
	public function find_quiz_submission( int $form_id, string $cpf ): ?object {
		if ( '' === $cpf ) {
			return null;
		}
		/**
		 * A submissions row as `$wpdb` returns it.
		 *
		 * @var (\stdClass&object{id: numeric-string, status: string, data: string|null, submission_date: string})|null $row
		 */
		$row = ( new \FreeFormCertificate\Repositories\SubmissionRepository() )->findForReprint( $form_id, $cpf );
		return $row;
	}

	/**
	 * Atomically claim a schedule-exception token's one-time use, then
	 * persist the override only if the claim won (#Item11).
	 *
	 * The first submission to claim the payload's `jti` wins; a racing
	 * double-click (or a refreshed tab re-POSTing the still-valid token)
	 * loses the {@see ScheduleExceptionSession::try_consume_jti()} INSERT
	 * and is recorded at baseline, so the operator-issued exception mints
	 * exactly one adjusted certificate. The claim runs here, at the success
	 * point, rather than at token-verify time — otherwise a downstream
	 * validation failure would burn the one-use token before any
	 * certificate existed.
	 *
	 * @param int                  $submission_id         Newly inserted row.
	 * @param int                  $form_id               Form post id.
	 * @param array<string, mixed> $payload               Verified token payload.
	 * @param string               $participant_cpf_plain Plaintext participant CPF.
	 * @return bool True when the claim won and the override was persisted.
	 */
	public function maybe_persist_schedule_exception(
		int $submission_id,
		int $form_id,
		array $payload,
		string $participant_cpf_plain
	): bool {
		$jti = ArrayValue::string( $payload, 'jti' );
		$exp = ArrayValue::int( $payload, 'exp' );
		if ( ! \FreeFormCertificate\Frontend\ScheduleExceptionSession::try_consume_jti( $jti, $exp ) ) {
			return false;
		}
		$this->persist_schedule_exception( $submission_id, $form_id, $payload, $participant_cpf_plain );
		return true;
	}

	/**
	 * Persist a verified schedule-exception payload onto an existing
	 * submission row and emit the matching audit pair.
	 *
	 * Two writes:
	 *   1. Repository UPDATE setting `schedule_start_override` /
	 *      `schedule_end_override` to the verified payload values. Either
	 *      column stays NULL when the operator left that end at baseline.
	 *   2. Two `ActivityLog::log()` rows (#366): `schedule_override_created`
	 *      carries the full context JSON (form_id, submission_id, participant
	 *      CPF hash, operator CPF hash + masked, the override range, and a `ts`
	 *      Category A unix UTC int); the companion `operator_ip_bypass` carries
	 *      the bypassed IP so a reviewer can correlate the exception with the
	 *      venue's outbound IP.
	 *
	 * @param int                  $submission_id         Newly inserted row.
	 * @param int                  $form_id               Form post id.
	 * @param array<string, mixed> $payload               Verified token payload.
	 * @param string               $participant_cpf_plain Plaintext participant CPF digits
	 *                                                    (already validated upstream); used
	 *                                                    to derive the audit hash.
	 */
	public function persist_schedule_exception(
		int $submission_id,
		int $form_id,
		array $payload,
		string $participant_cpf_plain
	): void {
		$start_override = isset( $payload['start'] ) && is_string( $payload['start'] ) ? $payload['start'] : null;
		$end_override   = isset( $payload['end'] ) && is_string( $payload['end'] ) ? $payload['end'] : null;

		$update_data = array();
		if ( null !== $start_override && '' !== $start_override ) {
			$update_data['schedule_start_override'] = $start_override;
		}
		if ( null !== $end_override && '' !== $end_override ) {
			$update_data['schedule_end_override'] = $end_override;
		}
		if ( ! empty( $update_data ) ) {
			$this->submission_handler->get_repository()->update( $submission_id, $update_data );
		}

		if ( ! class_exists( '\FreeFormCertificate\Core\ActivityLog' ) ) {
			return;
		}

		// Keyed, as every stored identifier hash is (#2339): a bare SHA-256 of
		// a CPF reverses by trying every CPF. Same context as the operator's,
		// so the two can still be compared in the audit line.
		$participant_cpf_hash = '' !== $participant_cpf_plain ? \FreeFormCertificate\Core\Encryption::keyed_hash( $participant_cpf_plain, 'schedule_exception_cpf' ) : '';

		\FreeFormCertificate\Core\ActivityLog::log(
			'schedule_override_created',
			'info',
			array(
				'form_id'               => $form_id,
				'submission_id'         => $submission_id,
				'participant_cpf_hash'  => $participant_cpf_hash,
				'operator_cpf_hash'     => ArrayValue::string( $payload, 'operator_cpf_hash' ),
				'operator_cpf_masked'   => ArrayValue::string( $payload, 'operator_cpf_masked' ),
				'schedule_start_before' => ArrayValue::string( $payload, 'baseline_start' ),
				'schedule_end_before'   => ArrayValue::string( $payload, 'baseline_end' ),
				'schedule_start_after'  => $start_override,
				'schedule_end_after'    => $end_override,
				'ts'                    => time(),
			),
			0,
			$submission_id
		);

		\FreeFormCertificate\Core\ActivityLog::log(
			'operator_ip_bypass',
			'info',
			array(
				'form_id'             => $form_id,
				'submission_id'       => $submission_id,
				'bypassed_ip'         => \FreeFormCertificate\Core\RequestInput::get_user_ip(),
				'operator_cpf_hash'   => ArrayValue::string( $payload, 'operator_cpf_hash' ),
				'operator_cpf_masked' => ArrayValue::string( $payload, 'operator_cpf_masked' ),
				'ts'                  => time(),
			),
			0,
			$submission_id
		);
	}

	/**
	 * The code and moment a terminal reading reserved for this person's
	 * certificate, when the submission completes it through its link
	 * (#2938), or null.
	 *
	 * @param SubmissionContext $ctx Submission context.
	 * @return array{code: string, read_at: int}|null
	 */
	private static function reserved_by_reading( SubmissionContext $ctx ): ?array {
		if ( null === $ctx->invite || empty( $ctx->invite['completion'] ) ) {
			return null;
		}
		$reading = \FreeFormCertificate\Frontend\CertificateTerminalReadingRepository::for_person( $ctx->form_id, (int) $ctx->invite['user_id'] );
		if ( null === $reading || \FreeFormCertificate\Frontend\CertificateTerminalReadingRepository::AWAITING_DATA !== $reading['result'] || '' === $reading['reserved_code'] ) {
			return null;
		}
		return array(
			'code'    => $reading['reserved_code'],
			'read_at' => $reading['read_at'],
		);
	}
}
