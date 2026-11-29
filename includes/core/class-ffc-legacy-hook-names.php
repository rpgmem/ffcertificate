<?php
/**
 * Legacy Hook Names
 *
 * The hooks the plugin fires were renamed from `ffcertificate_*` to `ffc_*`
 * (#2994), the prefix every option, table, AJAX action, capability, cron
 * hook and shortcode already used. A listener on an old name keeps working
 * until the removal release: each new hook is bridged back to its old name
 * through WordPress's deprecation functions, which call the old listeners and
 * report the rename to whoever runs `WP_DEBUG`.
 *
 * The call sites fire only the new name, so removing this class is the whole
 * of the removal.
 *
 * @package FreeFormCertificate\Core
 * @since 7.0.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Bridges every renamed hook to the name it had before 7.0.0.
 */
final class LegacyHookNames {

	/**
	 * Prefix the hooks had before 7.0.0.
	 */
	public const OLD_PREFIX = 'ffcertificate_';

	/**
	 * Prefix every hook the plugin fires has now.
	 */
	public const PREFIX = 'ffc_';

	/**
	 * Renamed filters, by the name after the prefix.
	 *
	 * @var list<string>
	 */
	public const FILTERS = array(
		'admin_email_recipients',
		'allowed_html_tags',
		'appointment_receipt_bg_image',
		'appointment_receipt_filename',
		'appointment_receipt_template_file',
		'appointment_receipt_template_html',
		'available_slots',
		'cep_lookup_script_config',
		'certificate_data',
		'certificate_filename',
		'certificate_html',
		'email',
		'email_plain_text',
		'emit_source_headers',
		'form_invite',
		'geofence_location_users',
		'mail_queue_active',
		'migration_strategies',
		'migrations_registry',
		'pdf_filename',
		'qrcode_html',
		'qrcode_url',
		'record_data',
		'record_filename',
		'record_html',
		'record_template_file',
		'record_template_html',
		'rest_form_schema',
		'scheduling_email',
		'self_scheduling_cancel_appointments_on_delete',
		'self_scheduling_send_deletion_notification',
		'settings_before_save',
		'settings_page_entry_caps',
		'settings_tabs',
		'user_email_body',
		'user_email_recipients',
		'user_email_subject',
	);

	/**
	 * Renamed actions, by the name after the prefix.
	 *
	 * @var list<string>
	 */
	public const ACTIONS = array(
		'after_appointment_create',
		'after_pdf_generation',
		'after_submission_delete',
		'after_submission_save',
		'after_submission_update',
		'appointment_cancelled',
		'audience_booking_cancelled',
		'audience_booking_changed',
		'audience_booking_created',
		'audience_booking_overridden',
		'audience_register_capabilities',
		'before_appointment_create',
		'before_audience_booking_create',
		'before_data_deletion',
		'before_email_send',
		'before_short_redirect',
		'before_submission_delete',
		'before_submission_save',
		'before_submission_update',
		'captcha_failed',
		'ip_header_disagrees',
		'link_sent',
		'process_submission_hook',
		'self_scheduling_appointment_admin_notification',
		'self_scheduling_appointment_cancelled_email',
		'self_scheduling_appointment_confirmed_email',
		'self_scheduling_appointment_created_email',
		'self_scheduling_appointment_promoted_email',
		'self_scheduling_appointment_reminder_email',
		'self_scheduling_appointment_waitlisted_email',
		'settings_saved',
		'submission_restored',
		'submission_trashed',
	);

	/**
	 * Hook every new name so it also fires its old one.
	 *
	 * Registered from the plugin file, before the Loader, so a hook fired
	 * during bootstrap is bridged too. The bridge runs at priority 10 and
	 * passes every argument the new hook received.
	 *
	 * @removal 7.2.0
	 *
	 * @return void
	 */
	public static function register(): void {
		foreach ( self::FILTERS as $name ) {
			$old = self::OLD_PREFIX . $name;
			$new = self::PREFIX . $name;
			add_filter(
				$new,
				static function ( ...$args ) use ( $old, $new ) {
					return apply_filters_deprecated( $old, $args, '7.0.0', $new );
				},
				10,
				99
			);
		}

		foreach ( self::ACTIONS as $name ) {
			$old = self::OLD_PREFIX . $name;
			$new = self::PREFIX . $name;
			add_action(
				$new,
				static function ( ...$args ) use ( $old, $new ): void {
					do_action_deprecated( $old, $args, '7.0.0', $new );
				},
				10,
				99
			);
		}
	}
}
