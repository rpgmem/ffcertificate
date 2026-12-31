<?php
/**
 * Audience Certificate Form
 *
 * The certificate form an audience calendar issues from, made from a
 * certificate template (#3357).
 *
 * @package FreeFormCertificate\Audience
 * @since 7.10.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

use FreeFormCertificate\Core\ActivityLog;
use FreeFormCertificate\Core\CertificateTemplateLink;
use FreeFormCertificate\Core\SettingsReader;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Makes a calendar's certificate form: a published form whose layout
 * references a template of the pool and whose fields are the ones every form
 * must carry (Settings → Certificates), on a published page of its own, set
 * as the calendar's post-event form. Changing the calendar's template is changing that form's, on the
 * form editor's Layout tab.
 *
 * A new calendar gets its form on creation when Scheduling → Settings →
 * Audience names a template; an existing calendar gets one only when asked.
 */
final class AudienceCertificateForm {

	/**
	 * Option: the template new calendars make their form from, 0 for none.
	 */
	public const OPTION = 'ffc_aud_certificate_template';

	/**
	 * Activity-log action written when a calendar's form is made.
	 */
	public const LOG_ACTION = 'audience_certificate_form_created';

	/**
	 * Submit button value that asks the calendar save to make the form.
	 */
	public const CREATE = 'create';

	/**
	 * The template new calendars make their form from, 0 when none is set or
	 * the one set is gone.
	 */
	public static function default_template(): int {
		$id = absint( get_option( self::OPTION, 0 ) );
		return CertificateTemplateLink::is_usable_template( $id ) ? $id : 0;
	}

	/**
	 * Store the template new calendars make their form from; 0, or an id that
	 * is not a certificate template, clears it.
	 *
	 * @param int $template_id Template post id.
	 */
	public static function save_default_template( int $template_id ): void {
		update_option( self::OPTION, CertificateTemplateLink::is_usable_template( $template_id ) ? $template_id : 0 );
	}

	/**
	 * Make a calendar's certificate form from a template and set it as the
	 * calendar's post-event form.
	 *
	 * @param int $schedule_id Calendar id.
	 * @param int $template_id Certificate template id.
	 * @return int|\WP_Error The form id.
	 */
	public static function create( int $schedule_id, int $template_id ) {
		$schedule = AudienceScheduleRepository::get_by_id( $schedule_id );
		if ( null === $schedule ) {
			return new \WP_Error( 'ffc_calendar_not_found', __( 'Calendar not found.', 'ffcertificate' ) );
		}
		if ( ! CertificateTemplateLink::is_usable_template( $template_id ) ) {
			return new \WP_Error( 'ffc_template_not_found', __( 'Choose a certificate template.', 'ffcertificate' ) );
		}

		/* translators: %s: calendar name */
		$title   = sprintf( __( 'Attendance certificate — %s', 'ffcertificate' ), (string) $schedule->name );
		$form_id = wp_insert_post(
			array(
				'post_type'   => 'ffc_form',
				'post_status' => 'publish',
				'post_title'  => $title,
			),
			true
		);
		if ( is_wp_error( $form_id ) ) {
			return $form_id;
		}
		$form_id = (int) $form_id;

		update_post_meta( $form_id, '_ffc_form_fields', self::fields() );
		update_post_meta( $form_id, '_ffc_form_config', array() );
		update_post_meta( $form_id, CertificateTemplateLink::META_TEMPLATE_ID, $template_id );

		// The invitations link to the page that embeds the form, so the form
		// gets one. A calendar's form takes invitations only, so the page
		// shows nothing to a visitor without one.
		$page_id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => $title,
				'post_content' => '[ffc_form id="' . $form_id . '"]',
			),
			true
		);
		if ( is_wp_error( $page_id ) ) {
			wp_delete_post( $form_id, true );
			return $page_id;
		}
		$page_id = (int) $page_id;

		if ( ! AudienceScheduleRepository::update( $schedule_id, array( 'post_event_form_id' => $form_id ) ) ) {
			wp_delete_post( $page_id, true );
			wp_delete_post( $form_id, true );
			return new \WP_Error( 'ffc_record_not_saved', __( 'The certificate form could not be set on the calendar.', 'ffcertificate' ) );
		}

		ActivityLog::log(
			self::LOG_ACTION,
			ActivityLog::LEVEL_INFO,
			array(
				'schedule_id' => $schedule_id,
				'form_id'     => $form_id,
				'page_id'     => $page_id,
				'template_id' => $template_id,
			)
		);
		return $form_id;
	}

	/**
	 * The fields a form made here starts with: every field Settings →
	 * Certificates requires, as the form editor starts a new form.
	 *
	 * @return list<array{type: string, label: string, name: string, required: string}>
	 */
	public static function fields(): array {
		$fields = array();
		foreach ( SettingsReader::required_form_fields() as $required ) {
			$fields[] = array(
				'type'     => $required['type'],
				'label'    => $required['label'],
				'name'     => $required['name'],
				'required' => '1',
			);
		}
		return $fields;
	}

	/**
	 * The template a calendar save asks for: the one chosen beside the Create
	 * button when it was pressed, the default one for a new calendar, 0
	 * otherwise. A calendar that already names a form asks for none.
	 *
	 * @param bool     $is_new   Whether the save creates the calendar.
	 * @param int|null $form_id  The post-event form the save sets.
	 * @param string   $pressed  The value of the Create button, '' when not pressed.
	 * @param int      $chosen   The template chosen beside the button.
	 */
	public static function requested_template( bool $is_new, ?int $form_id, string $pressed, int $chosen ): int {
		if ( null !== $form_id && $form_id > 0 ) {
			return 0;
		}
		if ( self::CREATE === $pressed ) {
			return CertificateTemplateLink::is_usable_template( $chosen ) ? $chosen : 0;
		}
		return $is_new ? self::default_template() : 0;
	}
}
