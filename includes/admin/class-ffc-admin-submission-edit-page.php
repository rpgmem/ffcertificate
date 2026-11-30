<?php
/**
 * AdminSubmissionEditPage
 *
 * Manages the submission edit page rendering and saving.
 * Extracted from FFC_Admin class to follow Single Responsibility Principle.
 *
 * @package FreeFormCertificate\Admin
 * @since 3.2.0 (Extracted from FFC_Admin)
 * @version 3.3.0 - Added strict types and type hints
 * @version 3.2.0 - Migrated to namespace
 */

declare(strict_types=1);

namespace FreeFormCertificate\Admin;

use FreeFormCertificate\Core\RequestInput;

use FreeFormCertificate\Submissions\SubmissionHandler;
use FreeFormCertificate\Core\AdminUI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin page for admin submission edit.
 */
class AdminSubmissionEditPage {

	/**
	 * Answer keys the edit form neither shows nor posts, carried over from
	 * the stored answers on save: the grading records of a quiz attempt
	 * (#1732), which are lists the text fields of this form would flatten.
	 * The save rebuilds the answers from the POST, so without this they would
	 * be lost by any save.
	 *
	 * @var array<int, string>
	 */
	private const PRESERVED_KEYS = array( '_quiz_pending', '_quiz_grades', AnswerCorrectionHandler::CORRECTED_KEY );

	/**
	 * Submission handler instance
	 *
	 * @var \FreeFormCertificate\Submissions\SubmissionHandler
	 */
	private $submission_handler;

	/**
	 * Submission data (array format)
	 *
	 * @var array<string, mixed>
	 */
	private $sub_array;

	/**
	 * Decoded JSON data
	 *
	 * @var array<string, mixed>
	 */
	private $data;

	/**
	 * Form fields configuration
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private $fields;

	/**
	 * Whether the current user may reveal this submission's PII, resolved
	 * once per render by {@see self::reveal_context()}.
	 *
	 * @var bool|null
	 */
	private $can_reveal = null;

	/**
	 * The `ffc_reveal_pii_nonce` the reveal buttons carry, or '' when the
	 * user may not reveal.
	 *
	 * @var string
	 */
	private $reveal_nonce = '';

	/**
	 * Constructor
	 *
	 * @param SubmissionHandler $handler Submission handler instance.
	 */
	public function __construct( SubmissionHandler $handler ) {
		$this->submission_handler = $handler;
	}

	/**
	 * Check if current user can edit submissions
	 *
	 * @since 4.3.0
	 * @return bool True if user can edit submissions
	 */
	private function can_edit_submission(): bool {
		return \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_edit_certificates' );
	}

	/**
	 * Whether the current user may change which account owns the submission.
	 *
	 * The owner reads the certificate unmasked, so relinking hands its data
	 * to an account of the editor's choosing, their own included: it takes
	 * the module's manage capability, not the edit one (#2241).
	 */
	private function can_change_owner(): bool {
		return \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_manage_certificates' );
	}

	/**
	 * Render the edit page
	 *
	 * Main entry point that delegates to specialized render methods.
	 *
	 * @param int $submission_id Submission ID to edit.
	 */
	public function render( int $submission_id ): void {
		// Permission check.
		if ( ! $this->can_edit_submission() ) {
			echo '<div class="wrap ffc-admin-page ffc-page-submissions">';
			\FreeFormCertificate\Core\AdminNotice::render(
				'error',
				esc_html__( 'You do not have permission to edit submissions.', 'ffcertificate' )
			);
			echo '</div>';
			return;
		}

		// Get submission data.
		$sub = $this->submission_handler->get_submission( $submission_id );

		if ( ! $sub ) {
			echo '<div class="wrap ffc-admin-page ffc-page-submissions"><p>' . esc_html__( 'Submission not found.', 'ffcertificate' ) . '</p></div>';
			return;
		}

		// Prepare data (convert form_id to int - wpdb returns strings).
		$this->sub_array = (array) $sub;
		$decoded_data    = json_decode( $this->sub_array['data'], true );
		$this->data      = $decoded_data ? $decoded_data : array();
		$this->fields    = get_post_meta( (int) $this->sub_array['form_id'], '_ffc_form_fields', true );

		// Render page.
		?>
		<div class="wrap ffc-admin-page ffc-page-submissions">
			<h1>
			<?php
				/* translators: %s: submission ID */
				echo esc_html( sprintf( __( 'Edit Submission #%s', 'ffcertificate' ), $this->sub_array['id'] ) );
			?>
			</h1>

			<?php $this->render_edit_warning(); ?>

			<form method="POST" class="ffc-edit-submission-form">
				<?php wp_nonce_field( 'ffc_edit_submission_nonce', 'ffc_edit_submission_action' ); ?>
				<input type="hidden" name="submission_id" value="<?php echo esc_attr( $this->sub_array['id'] ); ?>">
				<?php
				/*
				 * The marker `handle_save()` gates on is a FIELD, not the submit
				 * button's name.
				 *
				 * It was the button's `name`, and a submit button contributes its
				 * name/value only when the browser ACTIVATES it. The unlink
				 * control calls `form.submit()` instead, which submits with no
				 * activated button -- so the POST arrived without the marker,
				 * `handle_save()` returned on its first line, and unlinking a
				 * user did nothing at all, silently, for as long as the button
				 * existed. Every test of this handler set the key by hand, which
				 * is why none of them could see it.
				 */
				?>
				<input type="hidden" name="ffc_save_edit" value="1">

				<div class="ffc-edit-layout">
					<div class="ffc-edit-main">
						<?php
						$this->render_participant_data_section();
						$this->render_dynamic_fields();
						$this->render_system_info_section();
						$this->render_consent_section();
						?>
					</div>
					<div class="ffc-edit-side">
						<?php
						$this->render_actions_card();
						$this->render_magic_link_card();
						$this->render_user_link_section();
						?>
					</div>
				</div>
			</form>
			<?php $this->render_grading_form(); ?>
			<?php $this->render_correction_form(); ?>
		</div>
		<?php
	}

	/**
	 * Whether this attempt waits for grading and the current user may grade it.
	 */
	private function shows_grading(): bool {
		return QuizGradingHandler::current_user_can_grade()
			&& ( $this->awaits_grading() || $this->can_regrade() );
	}

	/**
	 * Whether the attempt waits for a person's grade (#1732).
	 */
	private function awaits_grading(): bool {
		return \FreeFormCertificate\Core\SubmissionStatus::QUIZ_PENDING === ( $this->sub_array['status'] ?? '' );
	}

	/**
	 * Whether the attempt was graded by a person and its grades may change (#2241).
	 */
	private function can_regrade(): bool {
		return ! $this->awaits_grading() && QuizGradingHandler::has_grades( $this->data );
	}

	/**
	 * The questions the grading part of "Form answers" lists: those waiting
	 * for a grade (#1732), or those already graded, to amend (#2241, #2356).
	 *
	 * @return array<string, array{label: string, worth: int, answer: string}>
	 */
	private function grading_questions(): array {
		if ( ! $this->shows_grading() ) {
			return array();
		}
		return $this->can_regrade()
			? QuizGrading::graded_questions( $this->data, (array) $this->fields )
			: QuizGrading::pending_questions( $this->data, (array) $this->fields );
	}

	/**
	 * The passing percentage of the submission's form.
	 */
	private function passing_score(): int {
		$config = get_post_meta( (int) $this->sub_array['form_id'], '_ffc_form_config', true );
		return \FreeFormCertificate\Core\ArrayValue::int( is_array( $config ) ? $config : array(), 'quiz_passing_score', 70 );
	}

	/**
	 * The chip of "Form answers" while it holds grading: what is pending, or
	 * the result (#2356).
	 *
	 * @param int $open Open answers waiting for a grade.
	 */
	private function grading_chip( int $open ): string {
		if ( ! $this->can_regrade() ) {
			/* translators: %d: open answers waiting for a grade */
			return sprintf( _n( 'Awaiting grading · %d open answer', 'Awaiting grading · %d open answers', $open, 'ffcertificate' ), $open );
		}
		$score  = \FreeFormCertificate\Core\ArrayValue::int( $this->data, '_quiz_score', 0 );
		$max    = \FreeFormCertificate\Core\ArrayValue::int( $this->data, '_quiz_max_score', 0 );
		$pct    = \FreeFormCertificate\Core\ArrayValue::int( $this->data, '_quiz_percent', 0 );
		$passed = '1' === (string) ( $this->data['_quiz_passed'] ?? '0' );
		return $passed
			/* translators: 1: points earned, 2: maximum points, 3: percentage */
			? sprintf( __( 'Passed · %1$d of %2$d (%3$d%%)', 'ffcertificate' ), $score, $max, $pct )
			/* translators: 1: points earned, 2: maximum points, 3: percentage */
			: sprintf( __( 'Not passed · %1$d of %2$d (%3$d%%)', 'ffcertificate' ), $score, $max, $pct );
	}

	/**
	 * The quiz summary at the top of "Form answers".
	 */
	private function render_grading_summary(): void {
		if ( $this->can_regrade() ) {
			$text = sprintf(
				/* translators: 1: the attempt's percentage, 2: passing percentage */
				__( 'The attempt scored %1$d%%. The passing score is %2$d%%. Amend a grade only to fix a mistake.', 'ffcertificate' ),
				\FreeFormCertificate\Core\ArrayValue::int( $this->data, '_quiz_percent', 0 ),
				$this->passing_score()
			);
		} else {
			$text = sprintf(
				/* translators: 1: points earned by the automatically scored questions, 2: maximum points, 3: passing percentage */
				__( 'The automatically scored questions earned %1$d of %2$d points. The passing score is %3$d%%.', 'ffcertificate' ),
				\FreeFormCertificate\Core\ArrayValue::int( $this->data, '_quiz_score', 0 ),
				\FreeFormCertificate\Core\ArrayValue::int( $this->data, '_quiz_max_score', 0 ),
				$this->passing_score()
			);
		}
		echo '<p class="description ffc-grade-summary">' . esc_html( $text ) . '</p>';
	}

	/**
	 * An open answer's text and its points field, for its row.
	 *
	 * Its input belongs to the grading form printed after the edit form,
	 * through its `form` attribute: forms cannot nest, and the edit form's
	 * save must not decide a result.
	 *
	 * @param string                                                        $name     Question name.
	 * @param array{label: string, worth: int, answer: string, given?: int} $question The question.
	 */
	private function grade_cell( string $name, array $question ): string {
		$id    = 'ffc-grade-' . sanitize_key( $name );
		$value = isset( $question['given'] ) && $this->can_regrade() ? (string) $question['given'] : '';
		return sprintf(
			'<blockquote class="ffc-grade-answer">%1$s</blockquote><p class="ffc-grade-points"><label for="%2$s">%3$s</label> <input type="number" id="%2$s" name="ffc_grade[%4$s]" form="ffc-grade-form" value="%5$s" min="0" max="%6$s" step="1" required class="small-text"> %7$s</p>',
			'' !== $question['answer'] ? nl2br( esc_html( $question['answer'] ) ) : esc_html__( '(no answer)', 'ffcertificate' ),
			esc_attr( $id ),
			esc_html__( 'Points', 'ffcertificate' ),
			esc_attr( $name ),
			esc_attr( $value ),
			esc_attr( (string) $question['worth'] ),
			/* translators: %d: points the question is worth */
			esc_html( sprintf( __( 'of %d', 'ffcertificate' ), $question['worth'] ) )
		);
	}

	/**
	 * The foot of "Form answers" while it holds grading: the save that
	 * grades the attempt, or the reason and the save that amends the grades.
	 */
	private function render_grading_footer(): void {
		$regrade = $this->can_regrade();
		echo '<div class="ffc-grade-footer">';
		if ( $regrade ) {
			?>
			<p>
				<label for="ffc-grade-reason"><strong><?php esc_html_e( 'Reason for amending the grades', 'ffcertificate' ); ?></strong></label><br>
				<textarea id="ffc-grade-reason" name="ffc_grade_reason" form="ffc-grade-form" rows="2" class="large-text" required minlength="<?php echo esc_attr( (string) QuizGradingHandler::MIN_REASON_LENGTH ); ?>"></textarea>
			</p>
			<?php
		}
		?>
		<p class="ffc-edit-actions">
			<?php
			$attrs = array(
				'form'         => 'ffc-grade-form',
				'data-confirm' => $regrade
					? __( 'Amend the grades? The amendment is recorded in the activity log, and the participant is e-mailed only if the result changes between passed and not passed.', 'ffcertificate' )
					: __( 'Save the grades and send the result to the participant? This decides the attempt.', 'ffcertificate' ),
			);
			if ( ! $regrade ) {
				// The label the script shows while an open answer is being amended with the grades.
				$attrs['data-label-amend'] = __( 'Save the amendment and grades and send the result', 'ffcertificate' );
			}
			AdminUI::render_button(
				array(
					'label'    => $regrade ? __( 'Amend grades', 'ffcertificate' ) : __( 'Save grades and send the result', 'ffcertificate' ),
					'category' => $regrade ? 'caution' : 'primary',
					'icon'     => $regrade ? 'edit' : 'award',
					'type'     => 'submit',
					'class'    => 'ffc-grade-save',
					'attrs'    => $attrs,
				)
			);
			?>
		</p>
		<p class="description">
			<?php
			echo $regrade
				? esc_html__( 'The reason and both grades are recorded in the activity log.', 'ffcertificate' )
				: esc_html__( 'Saving decides the attempt: a pass issues the document, and the participant is emailed the result either way.', 'ffcertificate' );
			?>
		</p>
		</div>
		<?php
	}

	/**
	 * The grading form the card's inputs post through, outside the edit form.
	 */
	private function render_grading_form(): void {
		if ( ! $this->shows_grading() ) {
			return;
		}
		$id = (int) $this->sub_array['id'];
		?>
		<form id="ffc-grade-form" method="POST" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( QuizGradingHandler::ACTION ); ?>">
			<input type="hidden" name="submission_id" value="<?php echo esc_attr( (string) $id ); ?>">
			<?php wp_nonce_field( QuizGradingHandler::nonce_action( $id ) ); ?>
		</form>
		<?php
	}

	/**
	 * Open a card of the edit layout, with an icon heading.
	 *
	 * @param string $title Card heading.
	 * @param string $icon  `.ffc-icon-*` class name, without the prefix.
	 */
	private static function card_open( string $title, string $icon ): void {
		printf(
			'<div class="ffc-edit-card"><h2 class="ffc-edit-card__title ffc-icon-%s">%s</h2>',
			esc_attr( $icon ),
			esc_html( $title )
		);
	}

	/**
	 * One read-only row of a facts list: a label and its value as text.
	 *
	 * A value nobody can edit reads as text, not as a disabled input that
	 * looks like a field to fill in (#1614).
	 *
	 * @param string $label Row label.
	 * @param string $value Plain-text value.
	 * @param string $note  Optional note under the value.
	 */
	private static function fact( string $label, string $value, string $note = '' ): void {
		printf(
			'<dt class="ffc-facts__label">%s</dt><dd class="ffc-facts__value">%s%s</dd>',
			esc_html( $label ),
			esc_html( $value ),
			'' !== $note ? '<span class="description ffc-edit-note">' . esc_html( $note ) . '</span>' : ''
		);
	}

	/**
	 * Resolve, once per render, whether the current user may reveal this
	 * submission's PII, and the nonce the reveal buttons carry. One gate for
	 * every masked value on the screen: email, CPF/RF and both IP displays.
	 */
	private function reveal_context(): bool {
		if ( null === $this->can_reveal ) {
			$this->can_reveal   = \FreeFormCertificate\Core\PiiAccessPolicy::can_reveal(
				'ffc_view_certificates_pii',
				(int) ( $this->sub_array['user_id'] ?? 0 )
			);
			$this->reveal_nonce = $this->can_reveal ? wp_create_nonce( 'ffc_reveal_pii_nonce' ) : '';
		}
		return $this->can_reveal;
	}

	/**
	 * The audited "Reveal" button for one masked field, or '' when the user
	 * may not reveal. Every reveal button on the screen comes from here, so
	 * they share one size and one gate.
	 *
	 * @param string $field Field the endpoint reveals: email, cpf, rf, ip or
	 *                      account_email (the linked account's, #1824).
	 * @return string Escaped HTML.
	 */
	private function reveal_button( string $field ): string {
		if ( ! $this->reveal_context() ) {
			return '';
		}
		return \FreeFormCertificate\Core\PiiReveal::field_button(
			array(
				'field'         => $field,
				'submission-id' => (string) ( $this->sub_array['id'] ?? 0 ),
				'nonce'         => $this->reveal_nonce,
			)
		);
	}

	/**
	 * A masked, read-only value on the row of its reveal button.
	 *
	 * The shared reveal script writes the clear value into the input it finds
	 * by `data-ffc-pii-field` inside the button's `.ffc-pii-row`, so the value
	 * stays an input, read-only and drawn as text.
	 *
	 * @param string $field  Field the endpoint reveals.
	 * @param string $masked The masked value.
	 * @param string $label  Accessible name of the value.
	 * @return string Escaped HTML.
	 */
	private function masked_value_row( string $field, string $masked, string $label ): string {
		return sprintf(
			'<span class="ffc-pii-row"><input type="text" value="%1$s" class="ffc-input-readonly ffc-edit-plain" data-ffc-pii-field="%2$s" readonly aria-label="%3$s">%4$s</span>',
			esc_attr( $masked ),
			esc_attr( $field ),
			esc_attr( $label ),
			$this->reveal_button( $field )
		);
	}

	/**
	 * The linked account's email, masked, with the same gate and button as
	 * the submission's own values (#1824). The clear address is fetched
	 * through `ffc_reveal_pii` with `field=account_email`, never printed.
	 *
	 * @param string $email The linked account's email.
	 * @return string Escaped HTML.
	 */
	private function masked_account_email( string $email ): string {
		$masked = \FreeFormCertificate\Core\DocumentFormatter::mask_email( $email );
		return '<span class="ffc-pii-value" data-field="account_email">' . esc_html( $masked ) . '</span>';
	}

	/**
	 * The stored IP the submission and its consent were recorded from,
	 * already decrypted by the handler. One value, shown in two sections.
	 */
	private function stored_ip(): string {
		return (string) ( $this->sub_array['user_ip'] ?? '' );
	}

	/**
	 * Side panel: save and cancel.
	 */
	private function render_actions_card(): void {
		self::card_open( __( 'Save', 'ffcertificate' ), 'save' );
		?>
		<p class="ffc-edit-actions">
			<?php
			AdminUI::render_button(
				array(
					'label'    => __( 'Save Changes', 'ffcertificate' ),
					'category' => 'primary',
					'icon'     => 'save',
					'type'     => 'submit',
				)
			);
			AdminUI::render_button(
				array(
					'label' => __( 'Cancel', 'ffcertificate' ),
					'icon'  => 'cross',
					'href'  => admin_url( 'edit.php?post_type=ffc_form&page=ffc-submissions' ),
				)
			);
			?>
		</p>
		</div>
		<?php
	}

	/**
	 * Side panel: the magic link, with copy and open.
	 */
	private function render_magic_link_card(): void {
		$magic_token = isset( $this->sub_array['magic_token'] ) ? (string) $this->sub_array['magic_token'] : '';
		self::card_open( __( 'Magic Link', 'ffcertificate' ), 'link' );
		if ( '' === $magic_token ) {
			echo '<p class="description">' . esc_html__( 'Submission created before magic links', 'ffcertificate' ) . '</p></div>';
			return;
		}

		/*
		 * The link opens the certificate and everything it prints, so it is
		 * personal data: masked here, revealed and audited on demand, and the
		 * certificate opens through the audited route (#2241).
		 */
		if ( ! $this->reveal_context() ) {
			echo '<p class="description">' . esc_html__( 'Opening the certificate or its link needs permission to reveal personal data.', 'ffcertificate' ) . '</p></div>';
			return;
		}
		?>
		<p class="ffc-edit-magic-link ffc-pii-row">
			<span class="ffc-pii-value ffc-magic-link" data-field="magic_link">&bull;&bull;&bull;&bull;&bull;&bull;&bull;&bull;</span>
			<?php echo $this->reveal_button( 'magic_link' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- PiiReveal::field_button() escapes every attribute. ?>
		</p>
		<p class="ffc-edit-actions">
			<?php
			AdminUI::render_button(
				array(
					'label' => __( 'Open certificate', 'ffcertificate' ),
					'icon'  => 'external',
					'href'  => CertificateOpenHandler::url( (int) $this->sub_array['id'] ),
					'attrs' => array(
						'target' => '_blank',
						'rel'    => 'noopener',
					),
				)
			);
			?>
		</p>
		<p class="description"><?php esc_html_e( 'Anyone with this link can download the certificate. Revealing it or opening the certificate is recorded in the activity log.', 'ffcertificate' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Render edit warning notice
	 *
	 * Shows if submission was previously edited.
	 */
	private function render_edit_warning(): void {
		$was_edited = ! empty( $this->sub_array['edited_at'] );

		if ( ! $was_edited ) {
			return;
		}

		// `edited_at` is unix UTC int since 6.6.0 (#249 sub-escopo d).
		$edited_at      = (int) $this->sub_array['edited_at'];
		$edited_by_id   = ! empty( $this->sub_array['edited_by'] ) ? (int) $this->sub_array['edited_by'] : 0;
		$edited_by_name = '';

		if ( $edited_by_id ) {
			$user           = get_userdata( $edited_by_id );
			$edited_by_name = $user ? $user->display_name : 'ID: ' . $edited_by_id;
		}

		ob_start();
		?>
			<p>
				<strong><?php esc_html_e( 'Warning:', 'ffcertificate' ); ?></strong>
				<?php
				echo wp_kses_post(
					sprintf(
					/* translators: %s: name */
						__( 'This record was manually edited on <strong>%s</strong>', 'ffcertificate' ),
						esc_html( \FreeFormCertificate\Core\DateFormatter::format_datetime( $edited_at ) )
					)
				);
				?>
				<?php if ( $edited_by_name ) : ?>
					<?php
					/* translators: %s: editor name */
					echo wp_kses_post( sprintf( __( ' by <strong>%s</strong>', 'ffcertificate' ), esc_html( $edited_by_name ) ) );
					?>
				<?php endif; ?>.
			</p>
		<?php
		\FreeFormCertificate\Core\AdminNotice::callout(
			'warning',
			(string) ob_get_clean(),
			array( 'classes' => array( 'ffc-edited-notice' ) )
		);
	}

	/**
	 * Render system information section
	 *
	 * Displays ID, date, status, magic token, user IP. The IP starts masked,
	 * behind the same audited Reveal as email and CPF/RF (#1760).
	 */
	private function render_system_info_section(): void {
		$formatted_date = isset( $this->sub_array['submission_date'] )
			? \FreeFormCertificate\Core\DateFormatter::format_datetime( $this->sub_array['submission_date'] )
			: __( 'Unknown', 'ffcertificate' );

		\FreeFormCertificate\Core\AdminUI::render_section_open(
			array(
				'title' => __( 'System Information', 'ffcertificate' ),
				'icon'  => 'info',
			)
		);
		echo '<dl class="ffc-facts">';
		self::fact( __( 'Submission ID', 'ffcertificate' ), (string) $this->sub_array['id'] );
		self::fact( __( 'Submission Date', 'ffcertificate' ), (string) $formatted_date );
		self::fact( __( 'Status', 'ffcertificate' ), (string) $this->sub_array['status'] );
		if ( ! empty( $this->sub_array['magic_token'] ) ) {
			self::fact( __( 'Magic Link Token', 'ffcertificate' ), (string) $this->sub_array['magic_token'] );
		}
		$ip = $this->stored_ip();
		if ( '' !== $ip ) {
			printf(
				'<dt class="ffc-facts__label">%1$s</dt><dd class="ffc-facts__value">%2$s%3$s</dd>',
				esc_html__( 'User IP', 'ffcertificate' ),
				$this->masked_value_row( 'ip', \FreeFormCertificate\Core\DocumentFormatter::mask_ip( $ip ), __( 'User IP', 'ffcertificate' ) ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- masked_value_row() escapes every value.
				empty( $this->sub_array['user_ip_encrypted'] ) ? '' : '<span class="description ffc-edit-note ffc-icon-lock">' . esc_html__( 'This IP is encrypted in the database.', 'ffcertificate' ) . '</span>'
			);
		}
		echo '</dl>';
		\FreeFormCertificate\Core\AdminUI::render_section_close();
	}

	/**
	 * Render user link section
	 *
	 * Simplified UI: Shows unlink button if linked, search field if not.
	 *
	 * @since 4.3.0
	 */
	private function render_user_link_section(): void {
		$current_user_id = isset( $this->sub_array['user_id'] ) ? (int) $this->sub_array['user_id'] : 0;
		$current_user    = $current_user_id ? get_userdata( $current_user_id ) : null;
		$nonce           = wp_create_nonce( 'ffc_user_search_nonce' );

		self::card_open( __( 'Linked User', 'ffcertificate' ), 'user' );
		?>
				<div class="ffc-user-link-container" data-submission-id="<?php echo esc_attr( $this->sub_array['id'] ); ?>">
					<?php
					/*
					 * ONE field carries the decision, and it has three states:
					 * `__keep__` (leave the link alone), `''` (unlink) and a
					 * user id (link or relink). The controls below all mutate
					 * this one input, which is why it is rendered once here and
					 * not inside either branch -- two inputs of the same name
					 * would let the later one silently win in the POST.
					 *
					 * It defaults to `__keep__` in BOTH states. When no user was
					 * linked it used to default to `''`, so every ordinary save
					 * of an unlinked submission called `update_user_link( id,
					 * null )`: a pointless write that bumped `edited_at` and
					 * logged a `user_unlinked` entry against a submission that
					 * never had a user.
					 */
					?>
					<input type="hidden" name="linked_user_id" id="ffc-selected-user-id" value="__keep__">

					<?php if ( $current_user ) : ?>
						<!-- User is linked: show info, unlink, and a way to relink. -->
						<div class="ffc-linked-user-display">
							<div class="ffc-current-user">
								<span class="ffc-user-info">
									<?php echo get_avatar( $current_user_id, 32 ); ?>
									<strong><?php echo esc_html( $current_user->display_name ); ?></strong>
									<?php
									/*
									 * The linked account's own email, masked for every tier
									 * like the submission's (#1824). It is the account's
									 * field, not a submission column, so the endpoint serves
									 * it as `account_email`; a field name of its own also
									 * keeps the script from writing it into the submission's
									 * email input on the same screen.
									 */
									?>
									<span class="ffc-user-email"><?php echo $this->masked_account_email( (string) $current_user->user_email ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- masked_account_email() escapes the value. ?></span>
									<span class="ffc-user-id">ID: <?php echo esc_html( (string) $current_user_id ); ?></span>
								</span>
							</div>
							<div class="ffc-unlink-action">
								<?php
								// Every action on the linked account sits in one row below
								// its card; the reveal script finds the masked address
								// through `.ffc-linked-user-display`.
								?>
								<div class="ffc-linked-user-actions">
								<?php
								if ( '' !== (string) $current_user->user_email ) {
									echo $this->reveal_button( 'account_email' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- PiiReveal::field_button() escapes every attribute.
								}
								AdminUI::render_button(
									array(
										'label' => __( 'View Profile', 'ffcertificate' ),
										'icon'  => 'external',
										'href'  => (string) get_edit_user_link( $current_user_id ),
										'attrs' => array(
											'target' => '_blank',
										),
									)
								);
								if ( $this->can_change_owner() ) {
									AdminUI::render_button(
										array(
											'label'    => __( 'Unlink User', 'ffcertificate' ),
											'category' => 'caution',
											'icon'     => 'unlink',
											'class'    => 'ffc-unlink-user-btn',
											'attrs'    => array(
												'data-confirm' => __( 'Are you sure you want to unlink this user from the submission?', 'ffcertificate' ),
											),
										)
									);
									AdminUI::render_button(
										array(
											'label' => __( 'Link to Another User', 'ffcertificate' ),
											'icon'  => 'link',
											'class' => 'ffc-relink-user-btn',
										)
									);
								}
								?>
								</div>
								<?php if ( $this->can_change_owner() ) : ?>
								<p class="description">
									<?php esc_html_e( 'Removes the link between this submission and the WordPress user.', 'ffcertificate' ); ?>
									<?php esc_html_e( 'An unlinked submission has no account, which is the state the identity queue adopts.', 'ffcertificate' ); ?>
								</p>
								<p class="description">
									<?php esc_html_e( 'Choose another user to own this submission. The change is applied when you save.', 'ffcertificate' ); ?>
								</p>
								<?php endif; ?>
							</div>
						</div>
					<?php endif; ?>

					<?php
					/*
					 * The search block is rendered in BOTH states. With a user
					 * linked it starts hidden and the relink button reveals it,
					 * so changing the account no longer means unlinking, saving,
					 * searching and saving again.
					 */
					if ( ! $this->can_change_owner() ) :
						if ( ! $current_user ) :
							?>
							<p class="ffc-no-user">
								<em><?php esc_html_e( 'No user linked to this submission.', 'ffcertificate' ); ?></em>
							</p>
							<?php
						endif;
					else :
						?>
					<div class="ffc-user-search-container<?php echo $current_user ? ' ffc-hidden' : ''; ?>">
						<?php if ( ! $current_user ) : ?>
							<p class="ffc-no-user">
								<em><?php esc_html_e( 'No user linked to this submission.', 'ffcertificate' ); ?></em>
							</p>
						<?php endif; ?>
						<div class="ffc-user-search-form">
							<input type="text" id="ffc-user-search-input" class="regular-text" placeholder="<?php esc_attr_e( 'Search by name, email, ID or CPF/RF...', 'ffcertificate' ); ?>">
							<?php
							AdminUI::render_button(
								array(
									'label' => __( 'Search', 'ffcertificate' ),
									'icon'  => 'search',
									'class' => 'ffc-search-user-btn',
									'attrs' => array(
										'data-nonce' => $nonce,
									),
								)
							);
							?>
							<span class="spinner" id="ffc-search-spinner"></span>
						</div>
						<div id="ffc-user-search-results" class="ffc-user-search-results ffc-hidden">
							<!-- Results will be populated via AJAX -->
						</div>
						<div id="ffc-selected-user-preview" class="ffc-selected-user-preview ffc-hidden">
							<!-- Selected user preview will be shown here -->
						</div>
						<p class="description">
							<?php esc_html_e( 'Search for a WordPress user to link to this submission. The user will see this certificate in their dashboard.', 'ffcertificate' ); ?>
						</p>
					</div>
					<?php endif; ?>
				</div>
		</div>
		<?php
	}


	/**
	 * Render LGPD consent status section (collapsible)
	 *
	 * @since 4.3.0 Made collapsible
	 */
	private function render_consent_section(): void {
		$consent_given = isset( $this->sub_array['consent_given'] ) ? (int) $this->sub_array['consent_given'] : 0;
		// `consent_date` is unix UTC int since 6.6.0 (#249 sub-escopo d).
		$consent_date = ! empty( $this->sub_array['consent_date'] )
			? \FreeFormCertificate\Core\DateFormatter::format_datetime( (int) $this->sub_array['consent_date'] )
			: '';
		$consent_ip   = $this->stored_ip();

		\FreeFormCertificate\Core\AdminUI::render_section_open(
			array(
				'title' => __( 'LGPD Consent Status', 'ffcertificate' ),
				'icon'  => $consent_given ? 'check' : 'warning',
				'chip'  => $consent_given ? __( 'Consent given', 'ffcertificate' ) : __( 'No consent recorded', 'ffcertificate' ),
			)
		);
		?>
		<div class="ffc-consent-details <?php echo esc_attr( $consent_given ? 'ffc-consent-given' : 'ffc-consent-not-given' ); ?>">
			<?php if ( $consent_given ) : ?>
				<p>
					<strong><?php esc_html_e( 'Consent given:', 'ffcertificate' ); ?></strong>
					<?php esc_html_e( 'User explicitly agreed to data storage and privacy policy.', 'ffcertificate' ); ?>
				</p>
				<?php if ( $consent_date ) : ?>
					<p class="description">
						<?php
						/* translators: %s: consent date/time */
						echo esc_html( sprintf( __( 'Date: %s', 'ffcertificate' ), $consent_date ) );
						?>
					</p>
				<?php endif; ?>

				<?php if ( '' !== $consent_ip ) : ?>
					<p class="description ffc-consent-ip">
						<?php esc_html_e( 'IP:', 'ffcertificate' ); ?>
						<?php echo $this->masked_value_row( 'ip', \FreeFormCertificate\Core\DocumentFormatter::mask_ip( $consent_ip ), __( 'Consent IP', 'ffcertificate' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- masked_value_row() escapes every value. ?>
					</p>
				<?php endif; ?>

				<p class="description">
					<?php esc_html_e( 'Sensitive data (email, CPF/RF, IP) is encrypted in the database.', 'ffcertificate' ); ?>
				</p>
			<?php else : ?>
				<p>
					<strong><?php esc_html_e( 'No consent recorded:', 'ffcertificate' ); ?></strong>
					<?php esc_html_e( 'This submission was created before LGPD consent feature (v2.10.0).', 'ffcertificate' ); ?>
				</p>
				<p class="description">
					<?php esc_html_e( 'Older submissions do not have explicit consent flag but may have been collected under privacy policy.', 'ffcertificate' ); ?>
				</p>
			<?php endif; ?>
		</div>
		<?php
		\FreeFormCertificate\Core\AdminUI::render_section_close();
	}

	/**
	 * Render participant data section
	 *
	 * Email, CPF/RF and auth code. Email and CPF/RF start masked for everyone,
	 * administrators included (#1655): the clear value never sits in the page,
	 * and a user who may see it fetches it through the audited "Reveal" button,
	 * so every disclosure on this screen leaves an Activity Log entry. The
	 * email becomes editable only once revealed; left masked, its input is
	 * disabled, is not posted, and the save keeps the stored address. Each
	 * Reveal sits on its value's row (#1760).
	 */
	private function render_participant_data_section(): void {
		\FreeFormCertificate\Core\AdminUI::render_section_open(
			array(
				'title' => __( 'Participant Data', 'ffcertificate' ),
				'icon'  => 'user',
			)
		);
		$ffc_email = (string) $this->sub_array['email'];
		?>
		<div class="ffc-edit-field">
			<label for="user_email"><?php esc_html_e( 'Email', 'ffcertificate' ); ?> <span class="ffc-required" aria-hidden="true">*</span></label>
			<span class="ffc-pii-row">
				<input type="email" name="user_email" id="user_email" value="<?php echo esc_attr( \FreeFormCertificate\Core\DocumentFormatter::mask_email( $ffc_email ) ); ?>" class="regular-text" data-ffc-pii-field="email" data-ffc-pii-editable="1" disabled required>
				<?php echo '' !== $ffc_email ? $this->reveal_button( 'email' ) : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- reveal_button() escapes every value. ?>
			</span>
			<?php if ( $this->reveal_context() && '' !== $ffc_email ) : ?>
				<span class="description ffc-edit-note ffc-pii-reveal-hint"><?php esc_html_e( 'Reveal the email to edit it.', 'ffcertificate' ); ?></span>
			<?php endif; ?>
			<?php if ( ! empty( $this->sub_array['email_encrypted'] ) ) : ?>
				<span class="description ffc-edit-note ffc-icon-lock"><?php esc_html_e( 'This email is encrypted in the database.', 'ffcertificate' ); ?></span>
			<?php endif; ?>
		</div>
		<dl class="ffc-facts">
		<?php
		if ( ! empty( $this->sub_array['cpf_rf'] ) ) :
			$ffc_is_rf       = ! empty( $this->sub_array['rf'] );
			$ffc_pii_field   = $ffc_is_rf ? 'rf' : 'cpf';
			$ffc_pii_label   = $ffc_is_rf ? __( 'RF', 'ffcertificate' ) : __( 'CPF', 'ffcertificate' );
			$ffc_pii_display = $ffc_is_rf
				? \FreeFormCertificate\Core\DocumentFormatter::mask_rf( $this->sub_array['cpf_rf'] )
				: \FreeFormCertificate\Core\DocumentFormatter::mask_cpf( $this->sub_array['cpf_rf'] );
			?>
			<dt class="ffc-facts__label"><?php echo esc_html( $ffc_pii_label ); ?></dt>
			<dd class="ffc-facts__value">
				<?php echo $this->masked_value_row( $ffc_pii_field, $ffc_pii_display, $ffc_pii_label ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- masked_value_row() escapes every value. ?>
				<?php if ( ! empty( $this->sub_array['cpf_encrypted'] ) || ! empty( $this->sub_array['rf_encrypted'] ) ) : ?>
					<span class="description ffc-edit-note ffc-icon-lock"><?php esc_html_e( 'This identifier is encrypted in the database.', 'ffcertificate' ); ?></span>
				<?php endif; ?>
			</dd>
		<?php endif; ?>
		<?php
		if ( ! empty( $this->sub_array['auth_code'] ) ) {
			self::fact(
				__( 'Auth Code', 'ffcertificate' ),
				\FreeFormCertificate\Core\DocumentFormatter::format_auth_code( $this->sub_array['auth_code'], \FreeFormCertificate\Core\DocumentFormatter::PREFIX_CERTIFICATE ),
				__( 'Protected authentication code.', 'ffcertificate' )
			);
		}
		?>
		</dl>
		<?php
		\FreeFormCertificate\Core\AdminUI::render_section_close();
	}

	/**
	 * Whether a data key is one the plugin writes itself (a leading underscore).
	 *
	 * @param string $key Data key.
	 * @return bool
	 */
	private static function is_internal_key( string $key ): bool {
		return '' !== $key && '_' === $key[0];
	}

	/**
	 * Labels of the quiz keys the plugin writes into a submission's data, so
	 * the screen names them instead of printing the key.
	 *
	 * @return array<string, string>
	 */
	private static function internal_labels(): array {
		return array(
			'_quiz_score'          => __( 'Quiz score (points)', 'ffcertificate' ),
			'_quiz_max_score'      => __( 'Quiz maximum score (points)', 'ffcertificate' ),
			'_quiz_percent'        => __( 'Quiz score (%)', 'ffcertificate' ),
			'_quiz_passed'         => __( 'Quiz passed', 'ffcertificate' ),
			'_quiz_correct_count'  => __( 'Questions answered correctly', 'ffcertificate' ),
			'_quiz_question_count' => __( 'Scored questions', 'ffcertificate' ),
			'_quiz_attempt'        => __( 'Quiz attempt', 'ffcertificate' ),
			'_quiz_focus_losses'   => __( 'Times the quiz window was left', 'ffcertificate' ),
			\FreeFormCertificate\Frontend\CertificateFormTarget::CONSENT_AT_KEY => __( 'Consent accepted at the terminal', 'ffcertificate' ),
			\FreeFormCertificate\Frontend\CertificateFormTarget::CONSENT_TERMINAL_KEY => __( 'Terminal that read the consent', 'ffcertificate' ),
		);
	}

	/**
	 * An internal value as a reader expects it: the pass flag in words, the
	 * percentage with its sign.
	 *
	 * @param string $key   Data key.
	 * @param string $value Stored value as text.
	 * @return string
	 */
	private static function internal_value( string $key, string $value ): string {
		if ( '_quiz_passed' === $key ) {
			return '1' === $value ? __( 'Yes', 'ffcertificate' ) : __( 'No', 'ffcertificate' );
		}
		if ( '_quiz_percent' === $key && is_numeric( $value ) ) {
			return $value . '%';
		}
		if ( \FreeFormCertificate\Frontend\CertificateFormTarget::CONSENT_AT_KEY === $key && ctype_digit( $value ) ) {
			return \FreeFormCertificate\Core\DateFormatter::format_datetime( (int) $value );
		}
		if ( \FreeFormCertificate\Frontend\CertificateFormTarget::CONSENT_TERMINAL_KEY === $key && ctype_digit( $value ) ) {
			/* translators: %s: terminal id */
			return sprintf( __( 'Terminal #%s', 'ffcertificate' ), $value );
		}
		return $value;
	}

	/**
	 * Render dynamic fields from JSON data
	 *
	 * The form answers as editable fields. A protected internal field
	 * (auth code, fill date, ticket) reads as text, and travels in a hidden
	 * input: the save handler rebuilds the data from what is posted, so a
	 * field left out of the POST would be deleted.
	 */
	private function render_dynamic_fields(): void {
		// Protected fields (read-only within JSON): the system keys, and every
		// key the plugin writes with a leading underscore — the quiz result
		// and the browser's record of the attempt (#1731) — none an answer.
		$protected_json_fields = array( 'auth_code', 'fill_date', 'ticket' );
		$internal_labels       = self::internal_labels();

		// One card for reading, amending and grading the answers (#2356): an
		// open answer carries its points field on its own row, and the
		// grading save sits at the foot.
		$questions = $this->grading_questions();
		$grading   = $this->shows_grading();
		$pending   = $grading && ! $this->can_regrade();

		\FreeFormCertificate\Core\AdminUI::render_section_open(
			array(
				'title' => __( 'Form answers', 'ffcertificate' ),
				'icon'  => 'list',
				'open'  => $grading,
				'chip'  => $grading ? $this->grading_chip( count( $questions ) ) : '',
			)
		);

		if ( $grading ) {
			$this->render_grading_summary();
		}

		// An answer is amended on its own row (#2354): a pencil opens the
		// editor under it. Its inputs belong to the correction form printed
		// after the edit form, as before: forms cannot nest.
		$correctable = $this->correctable_answers();
		if ( array() !== $correctable ) {
			echo '<p class="description">' . esc_html__( 'A typo in an answer? Use its pencil to amend it. The certificate shows the new value the next time it is generated, and the participant is not e-mailed. CPF/RF and e-mail are changed through identity resolution.', 'ffcertificate' ) . '</p>';
		}

		$answers   = '';
		$protected = '';
		foreach ( $this->data as $k => $v ) {
			// Skip old tracking fields (now in columns), and the grading
			// records, which are lists a text field would flatten (#1732).
			if ( 'is_edited' === $k || 'edited_at' === $k || in_array( $k, self::PRESERVED_KEYS, true ) ) {
				continue;
			}

			// Get field label.
			$lbl = $internal_labels[ $k ] ?? $k;
			foreach ( (array) $this->fields as $f ) {
				if ( isset( $f['name'] ) && $f['name'] === $k ) {
					$lbl = $f['label'];
				}
			}

			$display_value = is_array( $v ) ? implode( ', ', $v ) : (string) $v;

			if ( in_array( $k, $protected_json_fields, true ) || self::is_internal_key( (string) $k ) ) {
				$display_value = self::internal_value( (string) $k, $display_value );
				$protected    .= sprintf(
					'<dt class="ffc-facts__label">%1$s</dt><dd class="ffc-facts__value">%2$s<span class="description ffc-edit-note">%3$s</span></dd>',
					esc_html( (string) $lbl ),
					esc_html( $display_value ),
					esc_html__( 'Protected internal field.', 'ffcertificate' )
				);
				continue;
			}

			// An answer is locked: it reads as text, and the save keeps what is stored.
			// One changed through the audited correction says so (#2241).
			$answers .= $this->answer_row( (string) $k, (string) $lbl, $display_value, $correctable, $questions[ (string) $k ] ?? null, $pending );
			unset( $questions[ (string) $k ] );
		}

		// An open question the attempt holds no answer for still takes a grade.
		foreach ( $questions as $name => $question ) {
			$answers .= $this->answer_row( (string) $name, $question['label'], '', array(), $question, $pending );
		}

		if ( '' === $answers && '' === $protected ) {
			echo '<p class="description">' . esc_html__( 'This submission has no form answers.', 'ffcertificate' ) . '</p>';
		}
		if ( '' !== $answers ) {
			echo '<dl class="ffc-facts ffc-edit-answers">' . $answers . '</dl>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every value escaped where the markup is built above.
		}
		if ( '' !== $protected ) {
			echo '<dl class="ffc-facts ffc-edit-protected">' . $protected . '</dl>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every value escaped where the markup is built above.
		}
		if ( array() !== $correctable ) {
			$this->render_correction_editor();
		}
		if ( $grading ) {
			$this->render_grading_footer();
		}
		\FreeFormCertificate\Core\AdminUI::render_section_close();
	}

	/**
	 * One answer's row: its value (or, for an open answer being graded, its
	 * text and points field), the pencil that amends it, and the note when it
	 * was amended after issue.
	 *
	 * @param string                                                             $key         Data key.
	 * @param string                                                             $label       Field label.
	 * @param string                                                             $value       Value as shown.
	 * @param array<string, string>                                              $correctable Answers the current user may amend.
	 * @param array{label: string, worth: int, answer: string, given?: int}|null $question    The open question, when graded here.
	 * @param bool                                                               $pending     Whether the attempt awaits grading.
	 */
	private function answer_row( string $key, string $label, string $value, array $correctable, ?array $question, bool $pending ): string {
		$pencil = '';
		if ( isset( $correctable[ $key ] ) ) {
			$pencil = AdminUI::button(
				array(
					/* translators: %s: the answer's label */
					'label'     => sprintf( __( 'Amend %s', 'ffcertificate' ), $label ),
					'category'  => 'neutral',
					'icon'      => 'edit',
					'icon_only' => true,
					'class'     => 'ffc-correct-open',
					'attrs'     => array(
						'data-field'    => $key,
						'data-value'    => $value,
						// While the attempt awaits grading, amending an open
						// answer rides the grading save (#2356).
						'data-form'     => ( $pending && null !== $question ) ? 'ffc-grade-form' : 'ffc-correct-form',
						'aria-controls' => 'ffc-correct-inline',
						'aria-expanded' => 'false',
					),
				)
			);
		}

		$tag  = null !== $question ? ' <span class="ffc-answer-tag">' . esc_html_x( 'Open', 'quiz answer graded by hand', 'ffcertificate' ) . '</span>' : '';
		$body = null !== $question ? $this->grade_cell( $key, $question ) : nl2br( esc_html( $value ) );

		return sprintf(
			'<dt class="ffc-facts__label">%1$s%2$s</dt><dd class="ffc-facts__value"><div class="ffc-answer-row"><div class="ffc-answer-value">%3$s</div>%5$s</div>%4$s</dd>',
			esc_html( $label ),
			$tag,
			$body, // Escaped where it is built.
			in_array( $key, $this->corrected_fields(), true )
				? '<span class="description ffc-edit-note ffc-icon-edit">' . esc_html__( 'Amended after issue; see the activity log.', 'ffcertificate' ) . '</span>'
				: '',
			$pencil // Built by AdminUI::button(), which escapes every attribute.
		);
	}

	/**
	 * The answers changed through the audited correction (#2241).
	 *
	 * @return array<int, string>
	 */
	private function corrected_fields(): array {
		$list = $this->data[ AnswerCorrectionHandler::CORRECTED_KEY ] ?? array();
		return is_array( $list ) ? array_values( array_filter( $list, 'is_string' ) ) : array();
	}

	/**
	 * The answers the current user may amend, keyed by data key, with their label.
	 *
	 * @return array<string, string>
	 */
	private function correctable_answers(): array {
		$out = array();
		foreach ( $this->data as $k => $v ) {
			$k = (string) $k;
			if ( is_array( $v ) || ! AnswerCorrectionHandler::current_user_can_amend( $k, (array) $this->fields ) ) {
				continue;
			}
			$label = $k;
			foreach ( (array) $this->fields as $f ) {
				if ( isset( $f['name'], $f['label'] ) && $f['name'] === $k ) {
					$label = (string) $f['label'];
				}
			}
			$out[ $k ] = $label;
		}
		return $out;
	}

	/**
	 * The editor a row's pencil opens, under that row (#2241, #2354).
	 *
	 * Printed once, hidden; the script moves it into the row it corrects,
	 * names the answer in the hidden field and fills in the current value.
	 * Its inputs belong to the correction form printed after the edit form:
	 * forms cannot nest.
	 */
	private function render_correction_editor(): void {
		?>
		<div id="ffc-correct-inline" class="ffc-correct-inline" hidden>
			<input type="hidden" id="ffc-correct-field" name="ffc_correct_field" form="ffc-correct-form" value="">
			<p>
				<label for="ffc-correct-value"><strong><?php esc_html_e( 'New value', 'ffcertificate' ); ?></strong></label><br>
				<textarea id="ffc-correct-value" name="ffc_correct_value" form="ffc-correct-form" rows="2" class="large-text"></textarea>
			</p>
			<p>
				<label for="ffc-correct-reason"><strong><?php esc_html_e( 'Reason for the amendment', 'ffcertificate' ); ?></strong></label><br>
				<textarea id="ffc-correct-reason" name="ffc_correct_reason" form="ffc-correct-form" rows="2" class="large-text" required minlength="<?php echo esc_attr( (string) QuizGradingHandler::MIN_REASON_LENGTH ); ?>"></textarea>
			</p>
			<p class="ffc-edit-actions">
				<?php
				AdminUI::render_button(
					array(
						'label'    => __( 'Amend answer', 'ffcertificate' ),
						'category' => 'caution',
						'icon'     => 'edit',
						'type'     => 'submit',
						'class'    => 'ffc-amend-own',
						'attrs'    => array(
							'form'         => 'ffc-correct-form',
							'data-confirm' => __( 'Amend this answer? The old and new values and the reason are recorded in the activity log.', 'ffcertificate' ),
						),
					)
				);
				AdminUI::render_button(
					array(
						'label'    => __( 'Cancel', 'ffcertificate' ),
						'category' => 'neutral',
						'icon'     => 'cross',
						'class'    => 'ffc-correct-cancel',
					)
				);
				?>
			</p>
			<p class="description ffc-amend-with-grade" hidden><?php esc_html_e( 'While the attempt awaits grading, the amendment is saved with the grades: first the answer, then the grades. If the amendment cannot be saved, nothing is.', 'ffcertificate' ); ?></p>
		</div>
		<?php
	}

	/**
	 * The correction form the card's inputs post through, outside the edit form.
	 */
	private function render_correction_form(): void {
		if ( array() === $this->correctable_answers() ) {
			return;
		}
		$id = (int) $this->sub_array['id'];
		?>
		<form id="ffc-correct-form" method="POST" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( AnswerCorrectionHandler::ACTION ); ?>">
			<input type="hidden" name="submission_id" value="<?php echo esc_attr( (string) $id ); ?>">
			<?php wp_nonce_field( AnswerCorrectionHandler::nonce_action( $id ) ); ?>
		</form>
		<?php
	}

	/**
	 * Handle save request
	 *
	 * Processes submission edit form POST request.
	 */
	public function handle_save(): void {
		if ( ! isset( $_POST['ffc_save_edit'] ) ) {
			return;
		}

		// Permission check.
		if ( ! $this->can_edit_submission() ) {
			wp_die( esc_html__( 'You do not have permission to edit submissions.', 'ffcertificate' ) );
		}

		/**
		 * The stub types check_admin_referer() as always-truthy because it
		 * wp_die()s; the early return is defence-in-depth and is covered by
		 * test_handle_save_returns_on_bad_nonce.
		 *
		 * @phpstan-ignore booleanNot.alwaysFalse
		 */
		if ( ! check_admin_referer( 'ffc_edit_submission_nonce', 'ffc_edit_submission_action' ) ) {
			return;
		}

		$id = RequestInput::get_post_int( 'submission_id' );
		// Normalize email to lowercase for consistent storage and lookups.
		$new_email = isset( $_POST['user_email'] ) ? \FreeFormCertificate\Core\DataSanitizer::normalize_email( sanitize_email( wp_unslash( $_POST['user_email'] ) ) ) : '';
		// The participant's answers are locked (#1977): they come from the stored
		// submission, never from the request, so a crafted post cannot rewrite them.
		$clean_data = $this->stored_answers( $id );

		// Process user link change (simplified: value is user ID, empty string, or __keep__).
		$linked_user_id = \FreeFormCertificate\Core\RequestInput::get_post_string( 'linked_user_id', '__keep__' );

		// Update submission data (email + custom fields).
		$this->submission_handler->update_submission( $id, $new_email, $clean_data );

		// Update user link if changed (not __keep__). Changing the owner takes
		// the manage capability; a post from an editor without it is ignored (#2241).
		if ( '__keep__' !== $linked_user_id && $this->can_change_owner() ) {
			$new_user_id = '' === $linked_user_id ? null : (int) $linked_user_id;

			// Validate user exists if linking to a user.
			if ( null !== $new_user_id && ! get_userdata( $new_user_id ) ) {
				// Invalid user ID - skip user link update.
				\FreeFormCertificate\Core\Debug::log_admin(
					'Invalid user ID for linking',
					array(
						'submission_id' => $id,
						'user_id'       => $new_user_id,
					)
				);
			} else {
				$this->submission_handler->update_user_link( $id, $new_user_id );
			}
		}

		wp_safe_redirect( admin_url( 'edit.php?post_type=ffc_form&page=ffc-submissions&msg=updated' ) );
		exit;
	}

	/**
	 * The stored answers, which the save writes back unchanged. The old tracking
	 * keys are left out: they live in their own columns.
	 *
	 * @param int $id Submission ID.
	 * @return array<string, mixed>
	 */
	private function stored_answers( int $id ): array {
		$sub = $this->submission_handler->get_submission( $id );
		if ( ! is_array( $sub ) || ! is_string( $sub['data'] ?? null ) ) {
			return array();
		}
		$stored = json_decode( $sub['data'], true );
		if ( ! is_array( $stored ) ) {
			return array();
		}
		unset( $stored['is_edited'], $stored['edited_at'] );
		return $stored;
	}
}
