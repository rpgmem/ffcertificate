<?php
/**
 * PdfGenerator
 *
 * Centralized PDF generation for all contexts:
 * - Form submission (frontend)
 * - Manual verification
 * - Magic link verification
 * - Admin PDF download
 * - Certificate reprint
 *
 * v3.3.0: Added strict types and type hints
 * v3.2.0: Migrated to namespace
 * v2.9.2: Single source of truth for PDF generation
 * v2.9.14: REFACTORED - Moved generate_html logic from FFC_Email_Handler
 *
 * @package FreeFormCertificate\Generators
 */

declare(strict_types=1);

namespace FreeFormCertificate\Generators;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Generator for pdf output.
 */
class PdfGenerator {

	/**
	 * HTML renderer / placeholder processor.
	 *
	 * Owns the HTML-building and placeholder-substitution step that this
	 * data-assembly class delegates to (#589 phase-2 split).
	 *
	 * @var PdfHtmlRenderer
	 */
	private $html_renderer;

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->html_renderer = new PdfHtmlRenderer();
	}

	/**
	 * The tag names of a form's input fields.
	 *
	 * @param int $form_id Form ID.
	 * @return array<int, string>
	 */
	public static function field_names( int $form_id ): array {
		$fields = get_post_meta( $form_id, '_ffc_form_fields', true );
		$names  = array();
		foreach ( is_array( $fields ) ? $fields : array() as $field ) {
			$name = is_array( $field ) && is_string( $field['name'] ?? null ) ? $field['name'] : '';
			if ( '' !== $name ) {
				$names[] = $name;
			}
		}
		return $names;
	}

	/**
	 * Generate PDF data for any context
	 *
	 * @param int    $submission_id Submission ID.
	 * @param object $submission_handler Submission handler instance.
	 * @phpstan-param \FreeFormCertificate\Submissions\SubmissionHandler $submission_handler
	 * @return array<string, mixed>|\WP_Error PDF data array or error
	 */
	public function generate_pdf_data( int $submission_id, object $submission_handler ) {
		// Get submission.
		$submission = $submission_handler->get_submission( $submission_id );

		if ( ! $submission ) {
			return new WP_Error( 'submission_not_found', __( 'Submission not found.', 'ffcertificate' ) );
		}

		// Convert to array.
		$sub_array = (array) $submission;

		// Rebuild complete data (columns + JSON).
		$data = array(
			'email' => $sub_array['email'],
		);

		if ( ! empty( $sub_array['auth_code'] ) ) {
			$data['auth_code'] = $sub_array['auth_code'];
		}

		if ( ! empty( $sub_array['cpf_rf'] ) ) {
			$data['cpf_rf'] = $sub_array['cpf_rf'];
		}

		// Extra fields from JSON.
		$extra_data = json_decode( $sub_array['data'], true );
		if ( ! is_array( $extra_data ) ) {
			$extra_data = json_decode( wp_unslash( $sub_array['data'] ), true );
		}

		// Merge — columns have priority over JSON fields.
		if ( is_array( $extra_data ) && ! empty( $extra_data ) ) {
			$data = array_merge( $extra_data, $data );
		}

		// Enrich data with submission metadata.
		$data = $this->enrich_submission_data( $data, $sub_array );

		// Get form data (convert form_id to int - wpdb returns strings).
		$form_id    = (int) $sub_array['form_id'];
		$form_title = get_the_title( $form_id );
		// The layout of the template the form references, or its own copy (#2581).
		$form_template = \FreeFormCertificate\Core\CertificateTemplateLink::template_id( $form_id );

		/**
		 * Filters the certificate template a certificate prints with.
		 *
		 * A template that is not a usable certificate template is ignored and
		 * the form's own layout prints. A certificate from an audience booking
		 * prints the booking's template when it names one (#3357).
		 *
		 * @since 7.10.0
		 * @param int   $template_id The template the form references, 0 for its own layout.
		 * @param int   $form_id     Form ID.
		 * @param array $sub_array   Raw submission database row.
		 */
		$template_id  = (int) apply_filters( 'ffc_certificate_template_id', $form_template, $form_id, $sub_array );
		$form_config  = \FreeFormCertificate\Core\CertificateTemplateLink::form_config( $form_id, $template_id );
		$bg_image_url = \FreeFormCertificate\Core\FormBackground::url( $form_id, $template_id );

		// `{{schedule}}` / `{{schedule_total}}` (#366 Sprint 7). Resolve
		// the effective wall-clock range — per-submission override wins,
		// then form-level `class_time_*`, then the geofence `time_*`
		// baseline, then empty string. Injecting into `$data` makes
		// the existing template loop substitute them like any other
		// field, so the email pipeline (which also funnels through
		// `generate_html()`) gets the placeholder for free.
		list( $sched_start, $sched_end ) = $this->resolve_effective_schedule( $form_id, $sub_array );
		$data['schedule']                = \FreeFormCertificate\Core\DateFormatter::format_schedule( $sched_start, $sched_end );
		$data['schedule_total']          = \FreeFormCertificate\Core\DateFormatter::format_schedule_total( $sched_start, $sched_end );
		// {{schedule:list}} (#3359) names the days a participant attended, which
		// only a certificate from a booking knows; without one it prints blank.
		$data['schedule:list'] = '';
		// The event's date (#2579), read by the renderer for {{schedule:date}}
		// and {{schedule:dates}}. Never the opening window.
		list( $event_start, $event_end )                         = \FreeFormCertificate\Core\EventDate::range( $form_id );
		$data[ \FreeFormCertificate\Core\EventDate::DATA_START ] = $event_start;
		$data[ \FreeFormCertificate\Core\EventDate::DATA_END ]   = $event_end;

		/**
		 * Filters certificate template data before HTML generation.
		 *
		 * Runs after the schedule and the event date are set, so a filter can
		 * replace them: a certificate from a booking prints the booking's (#3241).
		 *
		 * @since 4.6.4
		 * @param array $data          Enriched submission data used as template variables.
		 * @param int   $submission_id Submission ID.
		 * @param array $sub_array     Raw submission database row.
		 */
		$data = apply_filters( 'ffc_certificate_data', $data, $submission_id, $sub_array );

		// A field the form has but this submission lacks prints blank, not as
		// a literal `{{tag}}` (#2241): the layout is regenerated from its
		// current version, so a field added later, or an optional one left
		// empty, would otherwise show its tag on certificates already issued.
		// An unknown tag is not a field and stays visible, so a typo in the
		// layout is still noticed.
		$data += array_fill_keys( self::field_names( $form_id ), '' );

		// {{signerN:name|rf|role|signature}} and the {{signer:…}} alias of
		// position 1 (#2582, #2620): the form's signers, read from their
		// profiles now. The RF prints in full on the certificate, a
		// documented exception (CLAUDE.md "Security & PII conventions").
		$form_signers = \FreeFormCertificate\Core\CertificateSigners::ids_for_form( $form_id );

		/**
		 * Filters the signers a certificate prints, by id, position by position.
		 *
		 * Runs after `ffc_certificate_data`, so a submitted field named like a
		 * signer token cannot replace a signer. A certificate from an audience
		 * booking prints the booking's signers, else its calendar's, before
		 * the form's (#3357).
		 *
		 * @since 7.10.0
		 * @param array<int, int> $ids       Position → signer id, 0 for none.
		 * @param int             $form_id   Form ID.
		 * @param array           $sub_array Raw submission database row.
		 */
		$signer_ids = apply_filters( 'ffc_certificate_signer_ids', $form_signers, $form_id, $sub_array );
		$signers    = \FreeFormCertificate\Core\CertificateSigners::positions_of( \FreeFormCertificate\Core\CertificateSigners::normalize_ids( $signer_ids ) );
		$data       = array_merge( $data, \FreeFormCertificate\Core\CertificateSigners::positions_token_values( $signers ) );

		// `submission_date` is unix UTC int since 6.6.0 (#249 sub-escopo a).
		$submission_ts = isset( $sub_array['submission_date'] ) ? (int) $sub_array['submission_date'] : null;
		$html          = $this->html_renderer->generate_html( $data, $form_title, $form_config, $submission_ts );

		/**
		 * Filters the generated certificate HTML before it is returned.
		 *
		 * @since 4.6.4
		 * @param string $html          Generated certificate HTML.
		 * @param array  $data          Template data.
		 * @param int    $submission_id Submission ID.
		 * @param int    $form_id       Form ID.
		 */
		$html = apply_filters( 'ffc_certificate_html', $html, $data, $submission_id, $form_id );

		// Get verification code from submission data.
		$auth_code = isset( $data['auth_code'] ) ? $data['auth_code'] : '';

		// 6.6.11 — standardized filename pattern shared across all FFC PDFs:
		// `{translated-prefix}_{entity_id}_{auth_code}.pdf`. The per-type
		// filter below still fires AFTER the central `ffc_pdf_filename`
		// (applied inside the helper) so existing customizations keep working.
		$filename = \FreeFormCertificate\Core\FilenameHelper::build_pdf_filename( 'certificate', (int) $form_id, (string) $auth_code );

		/**
		 * Filters the certificate PDF filename.
		 *
		 * @since 4.6.4
		 * @param string $filename      Generated filename.
		 * @param string $form_title    Form title.
		 * @param string $auth_code     Authentication code.
		 * @param int    $submission_id Submission ID.
		 */
		$filename = apply_filters( 'ffc_certificate_filename', $filename, $form_title, $auth_code, $submission_id );

		// Log generation.
		\FreeFormCertificate\Core\Debug::log_pdf(
			'PDF data generated',
			array(
				'submission_id' => $submission_id,
				'form_id'       => $form_id,
				'form_title'    => \FreeFormCertificate\Core\Utils::truncate( $form_title, 50 ),
				'auth_code'     => $auth_code,
				// The sink masks `auth_code` and cannot know that a FILENAME
				// embeds one: `filename` is not sensitive in general, since a
				// CSV export does not carry a code, so the redaction belongs
				// here, where the code is in hand. Observed beside a correctly
				// masked `auth_code` in the same payload on the testes host.
				'filename'      => str_replace( $auth_code, '[redacted]', $filename ),
				'html_length'   => strlen( $html ),
				'has_bg_image'  => ! empty( $bg_image_url ),
			)
		);

		// The payload reaches the browser, the public verification page
		// included, so it carries only what the PDF needs: the rendered HTML.
		// The decrypted answers stay on the server (#2241).
		$pdf_data = array(
			'html'          => $html,
			'filename'      => $filename,
			'form_title'    => $form_title,
			'auth_code'     => $auth_code,
			'submission_id' => $submission_id,
			'bg_image'      => $bg_image_url,
			'bg_color'      => \FreeFormCertificate\Core\FormBackground::color( $form_id, $template_id ),
		);
		// A portrait page, which a visual template can declare (#2584); the
		// capture prints landscape otherwise.
		if ( 'portrait' === ( $form_config['orientation'] ?? '' ) ) {
			$pdf_data['orientation'] = 'portrait';
		}

		/**
		 * Fires after PDF data is fully generated.
		 *
		 * `submission` carries the decrypted answers for listeners only; it is
		 * not part of the payload returned to the browser.
		 *
		 * @since 4.6.4
		 * @param array $pdf_data     Complete PDF data array.
		 * @param int   $submission_id Submission ID.
		 */
		do_action( 'ffc_after_pdf_generation', $pdf_data + array( 'submission' => $data ), $submission_id );

		return $pdf_data;
	}

	/**
	 * Enrich submission data with metadata
	 *
	 * @param array<string, mixed> $data Original submission data.
	 * @param array<string, mixed> $submission Submission database row.
	 * @return array<string, mixed> Enriched data
	 */
	private function enrich_submission_data( array $data, array $submission ): array {
		// Add email if missing.
		if ( ! isset( $data['email'] ) && ! empty( $submission['email'] ) ) {
			$data['email'] = $submission['email'];
		}

		// Add formatted date if missing. `submission_date` is unix UTC int
		// since 6.6.0 (#249 sub-escopo a) — DateFormatter::format_date
		// accepts int directly.
		if ( ! isset( $data['fill_date'] ) ) {
			$data['fill_date'] = \FreeFormCertificate\Core\DateFormatter::format_date( (int) $submission['submission_date'], 'pdf' );
		}

		// Add date alias.
		if ( ! isset( $data['date'] ) ) {
			$data['date'] = $data['fill_date'];
		}

		// Add submission ID (convert to int - wpdb returns strings).
		if ( ! isset( $data['submission_id'] ) ) {
			$data['submission_id'] = (int) $submission['id'];
		}

		// Add magic token if exists.
		if ( ! isset( $data['magic_token'] ) && ! empty( $submission['magic_token'] ) ) {
			$data['magic_token'] = $submission['magic_token'];
		}

		return $data;
	}

	/**
	 * Generate QR code for submission magic link
	 *
	 * Thin static delegator kept at this FQN
	 * (`PdfGenerator::generate_magic_link_qr`) for backward compatibility —
	 * the implementation moved to {@see PdfHtmlRenderer::generate_magic_link_qr()}
	 * in the #589 phase-2 split.
	 *
	 * @param int $submission_id Submission ID.
	 * @param int $size QR code size (default: 200).
	 * @return string QR code image URL or data URI
	 */
	public static function generate_magic_link_qr( int $submission_id, int $size = 200 ): string {
		return PdfHtmlRenderer::generate_magic_link_qr( $submission_id, $size );
	}

	/**
	 * Generate PDF data for appointment receipt
	 *
	 * Uses the same HTML→canvas→PDF pipeline as certificates.
	 * Template loaded from plugin default or overridden via filter.
	 *
	 * @since 4.2.0
	 * @param array<string, mixed> $appointment Appointment data array from database.
	 * @param array<string, mixed> $calendar Calendar data array from database.
	 * @param bool                 $masked   Staff copy (#2244): the e-mail and CPF/RF are masked and the
	 *                                       confirmation token, which the QR code would carry, is left out.
	 * @return array{html: string, filename: string, form_title: string, bg_image: mixed, type: string} PDF data array (html, template, filename, bg_image)
	 */
	public function generate_appointment_pdf_data( array $appointment, array $calendar, bool $masked = false ): array {
		$formatted_date = __( 'N/A', 'ffcertificate' );
		if ( ! empty( $appointment['appointment_date'] ) ) {
			$ts = strtotime( $appointment['appointment_date'] );
			if ( false !== $ts ) {
				$formatted_date = \FreeFormCertificate\Core\DateFormatter::format_date( $ts, 'pdf' );
			}
		}

		$formatted_time  = __( 'N/A', 'ffcertificate' );
		$formatted_start = '';
		$formatted_end   = '';
		if ( ! empty( $appointment['start_time'] ) ) {
			$ts = strtotime( $appointment['start_time'] );
			if ( false !== $ts ) {
				$formatted_start = \FreeFormCertificate\Core\DateFormatter::format_time( $ts, 'pdf' );
				$formatted_time  = $formatted_start;
			}
			if ( ! empty( $appointment['end_time'] ) ) {
				$ts2 = strtotime( $appointment['end_time'] );
				if ( false !== $ts2 ) {
					$formatted_end   = \FreeFormCertificate\Core\DateFormatter::format_time( $ts2, 'pdf' );
					$formatted_time .= ' - ' . $formatted_end;
				}
			}
		}
		// #945: an explicit start–end range token, useful for custom-mode session
		// receipts. Falls back to the start alone when no end is stored.
		$formatted_range = '' !== $formatted_end ? $formatted_start . ' – ' . $formatted_end : $formatted_start;

		// An instant (#2679); a legacy DATETIME reads in the site's timezone.
		$formatted_created = __( 'N/A', 'ffcertificate' );
		$created_ts        = \FreeFormCertificate\Core\DateFormatter::instant_of( $appointment['created_at'] ?? null );
		if ( $created_ts > 0 ) {
			$formatted_created = \FreeFormCertificate\Core\DateFormatter::format_datetime( $created_ts, 'pdf' );
		}

		// Decrypt sensitive data if needed.
		$email = \FreeFormCertificate\Core\Encryption::decrypt_field( $appointment, 'email' );

		// CPF/RF: data lives in the split cpf_encrypted / rf_encrypted columns.
		$cpf_rf = \FreeFormCertificate\Core\Encryption::decrypt_field( $appointment, 'cpf', 'cpf_encrypted' );
		if ( '' === $cpf_rf ) {
			$cpf_rf = \FreeFormCertificate\Core\Encryption::decrypt_field( $appointment, 'rf', 'rf_encrypted' );
		}
		if ( $masked ) {
			$email  = '' === $email ? '' : \FreeFormCertificate\Core\DocumentFormatter::mask_email( $email );
			$cpf_rf = '' === $cpf_rf ? '' : \FreeFormCertificate\Core\DocumentFormatter::mask_any( 'cpf_rf', $cpf_rf );
		}

		// Status labels.
		$status_labels = array(
			'pending'   => __( 'Pending Approval', 'ffcertificate' ),
			'confirmed' => __( 'Confirmed', 'ffcertificate' ),
			'cancelled' => __( 'Cancelled', 'ffcertificate' ),
			'completed' => __( 'Completed', 'ffcertificate' ),
			'no_show'   => __( 'No Show', 'ffcertificate' ),
		);
		$status        = $appointment['status'] ?? 'pending';
		$status_label  = $status_labels[ $status ] ?? $status;
		// The badge's colours follow the status (#2732): the default receipts
		// printed every status, Cancelled included, in the Confirmed green.
		$status_colors = self::receipt_status_colors( (string) $status );

		// Build data array for placeholder replacement.
		$data = array(
			'name'                   => $appointment['name'] ?? '',
			'email'                  => $email,
			'cpf_rf'                 => $cpf_rf,
			'calendar_title'         => $calendar['title'] ?? __( 'N/A', 'ffcertificate' ),
			// The appointment's session (#2405); '' when it has none.
			'session_name'           => \FreeFormCertificate\Scheduling\CalendarSessions::name_of_appointment( $calendar, $appointment ),
			// The calendar's word for a session (#2413).
			'session_label'          => \FreeFormCertificate\Scheduling\CalendarSessions::label( $calendar ),
			'appointment_date'       => $formatted_date,
			'appointment_time'       => $formatted_time,
			'appointment_end'        => $formatted_end,
			'appointment_time_range' => $formatted_range,
			'created_at'             => $formatted_created,
			'status'                 => $status_label,
			'status_bg'              => $status_colors['bg'],
			'status_color'           => $status_colors['text'],
			'validation_code'        => ! empty( $appointment['validation_code'] )
				? \FreeFormCertificate\Core\DocumentFormatter::format_auth_code( $appointment['validation_code'], \FreeFormCertificate\Core\DocumentFormatter::PREFIX_APPOINTMENT )
				: '',
			'auth_code'              => ! empty( $appointment['validation_code'] )
				? $appointment['validation_code']
				: '',
			'site_name'              => get_bloginfo( 'name' ),
		);

		// Add magic_token (confirmation_token) for QR code / validation URL.
		if ( ! $masked && ! empty( $appointment['confirmation_token'] ) ) {
			$data['magic_token'] = $appointment['confirmation_token'];
		}

		// Load receipt template, resolved per scheduling mode (#945): an
		// admin-selected pool template for Regular vs Custom, falling back to the
		// shipped default.
		$schedule_type = (string) ( $calendar['schedule_type'] ?? 'regular' );
		$template      = $this->html_renderer->get_appointment_receipt_template( $schedule_type );

		// Build form_config-like structure for generate_html.
		$form_config = array(
			'pdf_layout' => $template,
		);

		// Generate HTML using the existing generate_html() method.
		//
		// `generate_html()` takes the PDF date stamp as unix seconds, which
		// `created_at` stores (#2679).
		$calendar_title = $calendar['title'] ?? __( 'Appointment Receipt', 'ffcertificate' );
		$created_at_ts  = \FreeFormCertificate\Core\DateFormatter::instant_of( $appointment['created_at'] ?? null );
		$html           = $this->html_renderer->generate_html( $data, $calendar_title, $form_config, $created_at_ts > 0 ? $created_at_ts : null );

		// 6.6.11 — standardized filename pattern via the shared helper
		// (`recibo_{calendar_id}_{validation_code}.pdf` in PT-BR sites).
		// Old code used `generate_filename(__('Appointment_Receipt'), …)`
		// which produced locale-dependent prefixes; the helper now resolves
		// the translated prefix internally and supports the central
		// `ffc_pdf_filename` override hook.
		$validation_code = (string) ( $appointment['validation_code'] ?? '' );
		$calendar_id     = (int) ( $calendar['id'] ?? 0 );
		$filename        = \FreeFormCertificate\Core\FilenameHelper::build_pdf_filename( 'appointment_receipt', $calendar_id, $validation_code );

		/**
		 * Filters the appointment receipt PDF filename.
		 *
		 * Paired with `ffc_certificate_filename` and
		 * `ffc_record_filename`. New in 6.6.11 — this hook
		 * did not exist in pre-6.6.11 releases.
		 *
		 * @since 6.6.11
		 * @param string               $filename        Generated filename.
		 * @param int                  $calendar_id     Calendar post ID.
		 * @param string               $validation_code Validation code (raw, pre-format).
		 * @param array<string, mixed> $appointment     Appointment row data.
		 */
		$filename = (string) apply_filters( 'ffc_appointment_receipt_filename', $filename, $calendar_id, $validation_code, $appointment );

		// Allow background image customization via filter.
		// A filter can return anything, so the URL is cleaned before it reaches the page (#2344).
		$bg_image = esc_url_raw( (string) apply_filters( 'ffc_appointment_receipt_bg_image', '', $appointment, $calendar ) );

		return array(
			'html'       => $html,
			'filename'   => $filename,
			'form_title' => $calendar_title,
			'bg_image'   => $bg_image,
			'type'       => 'appointment_receipt',
		);
	}

	/**
	 * Resolve the effective wall-clock schedule range for a submission
	 * — the 3-tier hybrid from #366:
	 *
	 *   1. Per-submission override (`schedule_start_override` /
	 *      `schedule_end_override` columns) — if either is set,
	 *      it wins for that side and the other side falls back.
	 *   2. Form-level baseline (`_ffc_geofence_config['class_time_start' / 'class_time_end']`).
	 *   3. Geofence open window (`_ffc_geofence_config['time_start' / 'time_end']`).
	 *
	 * Each side is resolved INDEPENDENTLY. A form with only
	 * `class_time_end` set + a submission with only
	 * `schedule_start_override` set yields effective range
	 * `(override_start, class_time_end)` — picking from whichever
	 * tier has a value on each side.
	 *
	 * @param int                  $form_id   Form post id.
	 * @param array<string, mixed> $sub_array Raw `ffc_submissions` row.
	 * @return array{0: string, 1: string} `[start, end]` HH:MM strings, '' when no value resolves.
	 */
	private function resolve_effective_schedule( int $form_id, array $sub_array ): array {
		$geofence = get_post_meta( $form_id, '_ffc_geofence_config', true );
		if ( ! is_array( $geofence ) ) {
			$geofence = array();
		}

		$start = '';
		if ( ! empty( $sub_array['schedule_start_override'] ) ) {
			$start = (string) $sub_array['schedule_start_override'];
		} elseif ( ! empty( $geofence['class_time_start'] ) ) {
			$start = (string) $geofence['class_time_start'];
		} elseif ( ! empty( $geofence['time_start'] ) ) {
			$start = (string) $geofence['time_start'];
		}

		$end = '';
		if ( ! empty( $sub_array['schedule_end_override'] ) ) {
			$end = (string) $sub_array['schedule_end_override'];
		} elseif ( ! empty( $geofence['class_time_end'] ) ) {
			$end = (string) $geofence['class_time_end'];
		} elseif ( ! empty( $geofence['time_end'] ) ) {
			$end = (string) $geofence['time_end'];
		}

		return array( $start, $end );
	}

	/**
	 * The receipt badge's colours for a status (#2732), for the
	 * `{{status_bg}}` and `{{status_color}}` placeholders. A PDF is a printed
	 * document, light by definition, so these are literals, not theme tokens.
	 *
	 * @param string $status Appointment status.
	 * @return array{bg: string, text: string}
	 */
	public static function receipt_status_colors( string $status ): array {
		$colors = array(
			'pending'   => array(
				'bg'   => '#f0f0f1',
				'text' => '#50575e',
			),
			'confirmed' => array(
				'bg'   => '#d5e8d4',
				'text' => '#1e5a22',
			),
			'cancelled' => array(
				'bg'   => '#f8d7da',
				'text' => '#8a1f1f',
			),
			'completed' => array(
				'bg'   => '#cfe2ff',
				'text' => '#004085',
			),
			'no_show'   => array(
				'bg'   => '#fff3cd',
				'text' => '#6b4e00',
			),
		);

		return $colors[ $status ] ?? $colors['pending'];
	}
}
