<?php
/**
 * CapabilityCatalog
 *
 * Single source of truth for the *human-facing* metadata of every FFC
 * capability: a stable label, a one-line description, the domain group it
 * belongs to, and whether the group is end-user or admin-level.
 *
 * Why this exists: the cap *slugs* live in {@see CapabilityManager} (the
 * authoritative machine list consumed by `grant_*`, role registration, the
 * REST permission callbacks, etc.). What was missing was a place that maps
 * each slug to a label + description + grouping so the admin UI can render
 * the full set coherently — and so the render path and the save path read
 * from the *same* list (previously the user-edit screen rendered only 10 of
 * the ~26 caps while the save loop iterated all of them, silently calling
 * `remove_cap()` on every cap that had no checkbox).
 *
 * Grouping: end-user (self-service) caps and the admin caps are each split
 * **per module** (certificates, appointments, audiences, reregistration,
 * custom fields, short URLs, settings, system, recruitment) so the editor
 * reads like the plugin's module map rather than one flat tier-ordered list.
 * `level` separates the two visual sections (self-service vs administration)
 * and drives the per-card collapse + warning badge.
 *
 * Invariant: {@see self::all_slugs()} must equal
 * {@see CapabilityManager::get_all_capabilities()} as a set. The
 * `CapabilityCatalogTest` enforces this, so adding a cap to the registry
 * without giving it catalog metadata fails CI.
 *
 * @package FreeFormCertificate\UserDashboard
 * @since   6.9.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\UserDashboard;

use FreeFormCertificate\Core\LabelSorter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Human-readable catalog of FFC capabilities, grouped by module.
 *
 * @phpstan-type CapMeta array{label: string, description: string, surface?: string}
 * @phpstan-type CapGroup array{key: string, label: string, level: 'user'|'admin', caps: array<string, CapMeta>}
 */
final class CapabilityCatalog {

	/** Group key: end-user certificate features. */
	public const GROUP_CERTIFICATE = 'certificate';

	/** Group key: end-user appointment features. */
	public const GROUP_APPOINTMENT = 'appointment';

	/** Group key: end-user audience features. */
	public const GROUP_AUDIENCE = 'audience';

	/** Group key: admin certificate management. */
	public const GROUP_ADMIN_CERTIFICATES = 'admin_certificates';

	/** Group key: admin self-scheduling / appointment management. */
	public const GROUP_ADMIN_APPOINTMENTS = 'admin_appointments';

	/** Group key: admin-level certificate-form structure management (#739). */
	public const GROUP_ADMIN_FORMS = 'admin_forms';

	/** Group key: admin-level self-scheduling calendar structure management (#739). */
	public const GROUP_ADMIN_CALENDARS = 'admin_calendars';

	/** Group key: admin audience management. */
	public const GROUP_ADMIN_AUDIENCES = 'admin_audiences';

	/** Group key: admin reregistration management. */
	public const GROUP_ADMIN_REREGISTRATION = 'admin_reregistration';

	/** Group key: admin custom-field management. */
	public const GROUP_ADMIN_CUSTOM_FIELDS = 'admin_custom_fields';

	/** Group key: admin short-URL management. */
	public const GROUP_ADMIN_URL_SHORTENER = 'admin_url_shortener';

	/** Group key: admin plugin settings. */
	public const GROUP_ADMIN_SETTINGS = 'admin_settings';

	/** Group key: cross-cutting system / tooling caps (audit log, impersonation, REST API). */
	public const GROUP_ADMIN_SYSTEM = 'admin_system';

	/** Group key: admin-level recruitment management. */
	public const GROUP_ADMIN_RECRUITMENT = 'admin_recruitment';

	/** Group key: date-based messages (#1538). */
	public const GROUP_ADMIN_DATE_MESSAGES = 'admin_date_messages';

	/**
	 * Ordered list of capability groups with full metadata.
	 *
	 * The order here is the render order. All `user` (self-service) groups
	 * come first, then every `admin` group, one per module. `level` drives
	 * the UI affordance: it separates the two sections and every group starts
	 * collapsed. A per-cap optional `surface` tags the handful of caps whose
	 * execution context isn't obvious from the section (`api` for the REST
	 * cap, `frontend` for the booking-flow bypass).
	 *
	 * @return list<array<string, mixed>>
	 * @phpstan-return list<CapGroup>
	 */
	public static function groups(): array {
		$groups = array(
			// ---------------------------------------------------------------
			// Self-service (end-user, frontend) — one group per module.
			// ---------------------------------------------------------------
			array(
				'key'   => self::GROUP_CERTIFICATE,
				'label' => __( 'Certificates', 'ffcertificate' ),
				'level' => 'user',
				'caps'  => array(
					'ffc_view_own_certificates'        => array(
						'label'       => __( 'View own certificates', 'ffcertificate' ),
						'description' => __( 'Shows the certificates tab in the user dashboard.', 'ffcertificate' ),
					),
					'ffc_download_own_certificates'    => array(
						'label'       => __( 'Download own certificates', 'ffcertificate' ),
						'description' => __( 'Enables the certificate PDF download button.', 'ffcertificate' ),
					),
					'ffc_view_own_certificate_history' => array(
						'label'       => __( 'View certificate history', 'ffcertificate' ),
						'description' => __( "Lists the user's previous certificate emissions.", 'ffcertificate' ),
					),
				),
			),
			array(
				'key'   => self::GROUP_APPOINTMENT,
				'label' => __( 'Personal Calendars', 'ffcertificate' ),
				'level' => 'user',
				'caps'  => array(
					'ffc_book_own_appointments'   => array(
						'label'       => __( 'Book appointments', 'ffcertificate' ),
						'description' => __( 'Allows reserving slots on public calendars.', 'ffcertificate' ),
					),
					'ffc_view_own_appointments'   => array(
						'label'       => __( 'View own appointments', 'ffcertificate' ),
						'description' => __( 'Shows the slots the user has already booked.', 'ffcertificate' ),
					),
					'ffc_cancel_own_appointments' => array(
						'label'       => __( 'Cancel own appointments', 'ffcertificate' ),
						'description' => __( 'Enables cancellation from the dashboard or the e-mail link.', 'ffcertificate' ),
					),
				),
			),
			array(
				'key'   => self::GROUP_AUDIENCE,
				'label' => __( 'Audience Calendars', 'ffcertificate' ),
				'level' => 'user',
				'caps'  => array(
					'ffc_view_own_audience_bookings' => array(
						'label'       => __( 'View audience bookings', 'ffcertificate' ),
						'description' => __( 'Shows group/audience bookings in the dashboard.', 'ffcertificate' ),
					),
				),
			),

			// ---------------------------------------------------------------
			// Administration (wp-admin) — one group per module. Within each
			// group the caps follow the tier progression: view → manage →
			// edit → export → import → delete.
			// ---------------------------------------------------------------
			array(
				'key'   => self::GROUP_ADMIN_CERTIFICATES,
				'label' => __( 'Certificates - Submissions', 'ffcertificate' ),
				'level' => 'admin',
				'caps'  => array(
					'ffc_view_certificates'     => array(
						'label'       => __( 'View certificates', 'ffcertificate' ),
						'description' => __( 'Read-only access to the submissions list and certificates dashboard.', 'ffcertificate' ),
					),
					'ffc_manage_certificates'   => array(
						'label'       => __( 'Manage certificates', 'ffcertificate' ),
						'description' => __( 'Everything View certificates allows, plus trashing and restoring submissions, bulk actions, changing a submission\'s owner, correcting answers and issuing certificates through the operator API.', 'ffcertificate' ),
					),
					'ffc_edit_certificates'     => array(
						'label'       => __( 'Edit submission data on issued certificates', 'ffcertificate' ),
						'description' => __( 'Fix typos on already-issued certificates without holding manage_options.', 'ffcertificate' ),
					),
					'ffc_checkin_certificates'  => array(
						'label'       => __( 'See terminal readings', 'ffcertificate' ),
						'description' => __( 'See what the event terminals read for a certificate form: issued, awaiting profile data and refused, with personal data masked.', 'ffcertificate' ),
					),
					'ffc_grade_certificates'    => array(
						'label'       => __( 'Grade quiz answers', 'ffcertificate' ),
						'description' => __( 'Grade the open answers of a quiz attempt awaiting grading, which issues the certificate or records the attempt as not passed.', 'ffcertificate' ),
					),
					'ffc_export_certificates'   => array(
						'label'       => __( 'Export certificates', 'ffcertificate' ),
						'description' => __( 'Download bulk certificate exports.', 'ffcertificate' ),
					),
					'ffc_import_certificates'   => array(
						'label'       => __( 'Issue certificates in bulk', 'ffcertificate' ),
						'description' => __( 'Issue certificates for a list of participants from a CSV file, without each of them submitting the form.', 'ffcertificate' ),
					),
					'ffc_delete_certificates'   => array(
						'label'       => __( 'Delete certificates', 'ffcertificate' ),
						'description' => __( 'Permanently delete certificate submissions (bulk delete).', 'ffcertificate' ),
					),
					'ffc_view_certificates_pii' => array(
						'label'       => __( 'Reveal certificate PII', 'ffcertificate' ),
						'description' => __( 'Reveal the decrypted CPF / RF / email on a submission (audited). Without it the values stay masked.', 'ffcertificate' ),
					),
				),
			),
			array(
				'key'   => self::GROUP_ADMIN_FORMS,
				'label' => __( 'Certificates - Forms', 'ffcertificate' ),
				'level' => 'admin',
				'caps'  => array(
					'ffc_view_forms'   => array(
						'label'       => __( 'View forms', 'ffcertificate' ),
						'description' => __( 'Read-only access to certificate forms — structure, fields and options — without the ability to edit them.', 'ffcertificate' ),
					),
					'ffc_manage_forms' => array(
						'label'       => __( 'Manage forms', 'ffcertificate' ),
						'description' => __( 'Everything View forms allows, plus creating, editing, duplicating and deleting forms and certificate templates — PDF layout, fields and options.', 'ffcertificate' ),
					),
				),
			),
			array(
				'key'   => self::GROUP_ADMIN_APPOINTMENTS,
				'label' => __( 'Personal Calendars - Bookings', 'ffcertificate' ),
				'level' => 'admin',
				'caps'  => array(
					'ffc_view_appointments'           => array(
						'label'       => __( 'View appointments', 'ffcertificate' ),
						'description' => __( 'Read-only access to all scheduled appointments.', 'ffcertificate' ),
					),
					'ffc_manage_appointments'         => array(
						'label'       => __( 'Manage appointments', 'ffcertificate' ),
						'description' => __( 'Everything View appointments allows, plus confirming and cancelling appointments, marking no-shows, closing old ones and booking on someone\'s behalf. Setting up the calendars is Manage calendars.', 'ffcertificate' ),
					),
					'ffc_bypass_appointments'         => array(
						'label'       => __( 'Scheduling bypass', 'ffcertificate' ),
						'description' => __( 'Private calendars, past dates, out-of-hours and blocked dates.', 'ffcertificate' ),
						'surface'     => 'frontend',
					),
					'ffc_bypass_appointment_capacity' => array(
						'label'       => __( 'Overbook capacity', 'ffcertificate' ),
						'description' => __( 'Book a slot or custom block that is already full — the only manual override of the always-enforced per-slot/per-block capacity.', 'ffcertificate' ),
						'surface'     => 'frontend',
					),
					'ffc_export_appointments'         => array(
						'label'       => __( 'Export appointments', 'ffcertificate' ),
						'description' => __( 'Download the bulk appointments CSV.', 'ffcertificate' ),
					),
					'ffc_delete_appointments'         => array(
						'label'       => __( 'Delete appointments', 'ffcertificate' ),
						'description' => __( 'Permanently delete a single appointment from the list.', 'ffcertificate' ),
					),
					'ffc_purge_appointments'          => array(
						'label'       => __( 'Purge appointments', 'ffcertificate' ),
						'description' => __( 'Clean up a personal calendar in bulk: delete its past, cancelled or every appointment, and cancel its future ones with notice. Each run is written to the activity log.', 'ffcertificate' ),
					),
					'ffc_view_appointments_pii'       => array(
						'label'       => __( 'Reveal appointment PII', 'ffcertificate' ),
						'description' => __( 'Reveal the decrypted CPF / RF / email on an appointment, and the account email on the audience screens (audited). Without it the values stay masked.', 'ffcertificate' ),
					),
				),
			),
			array(
				'key'   => self::GROUP_ADMIN_CALENDARS,
				'label' => __( 'Personal Calendars - Setup', 'ffcertificate' ),
				'level' => 'admin',
				'caps'  => array(
					'ffc_view_calendars'   => array(
						'label'       => __( 'View calendars', 'ffcertificate' ),
						'description' => __( 'Read-only access to personal calendars — structure, working hours and options — without the ability to edit them.', 'ffcertificate' ),
					),
					'ffc_manage_calendars' => array(
						'label'       => __( 'Manage calendars', 'ffcertificate' ),
						'description' => __( 'Everything View calendars allows, plus creating, editing, duplicating and deleting personal calendars — working hours, blocked dates and options — and the global holidays. The bookings are Manage appointments.', 'ffcertificate' ),
					),
				),
			),
			array(
				'key'   => self::GROUP_ADMIN_AUDIENCES,
				'label' => __( 'Audience Calendars', 'ffcertificate' ),
				'level' => 'admin',
				'caps'  => array(
					'ffc_view_audiences'             => array(
						'label'       => __( 'View audiences', 'ffcertificate' ),
						'description' => __( 'Read-only access to audiences and their members.', 'ffcertificate' ),
					),
					'ffc_manage_audiences'           => array(
						'label'       => __( 'Manage audiences', 'ffcertificate' ),
						'description' => __( 'Everything View audiences allows, plus saving audiences, their members and audience calendars, cancelling audience bookings and setting who may book a schedule.', 'ffcertificate' ),
					),
					'ffc_import_audiences'           => array(
						'label'       => __( 'Import audiences', 'ffcertificate' ),
						'description' => __( 'Bulk-load members and audiences from CSV.', 'ffcertificate' ),
					),
					'ffc_checkin_audiences'          => array(
						'label'       => __( 'Run attendance check-in', 'ffcertificate' ),
						'description' => __( 'Open and close check-in for a day of a booking, project its rotating QR and mark attendance by hand.', 'ffcertificate' ),
					),
					'ffc_manage_audiences_presence'  => array(
						'label'       => __( 'Manage presence devices', 'ffcertificate' ),
						'description' => __( 'Release a phone reserved to another account, allow one more device change, dismiss a shared-signals alert and deactivate a participant\'s presence device.', 'ffcertificate' ),
					),
					'ffc_manage_audiences_terminals' => array(
						'label'       => __( 'Manage check-in terminals', 'ffcertificate' ),
						'description' => __( 'Pair a self-service check-in terminal with events, list the terminals you paired and end them. A paired terminal records attendance with nobody from staff beside it.', 'ffcertificate' ),
					),
					'ffc_edit_audiences_attendance'  => array(
						'label'       => __( 'Correct attendance', 'ffcertificate' ),
						'description' => __( 'Mark or remove a presence after the day\'s check-in has closed. Each correction asks for a reason, kept with the attendance and in the activity log.', 'ffcertificate' ),
					),
					'ffc_export_audiences'           => array(
						'label'       => __( 'Export audiences', 'ffcertificate' ),
						'description' => __( 'Download the members and audiences CSV exports.', 'ffcertificate' ),
					),
					'ffc_delete_audiences'           => array(
						'label'       => __( 'Delete audiences', 'ffcertificate' ),
						'description' => __( 'Delete audiences, calendars, environments and bookings.', 'ffcertificate' ),
					),
					'ffc_view_audiences_pii'         => array(
						'label'       => __( 'Reveal audience PII', 'ffcertificate' ),
						'description' => __( 'Reveal the email of a person listed on the audience screens and the sensitive custom fields on a user\'s profile, and export them in clear (audited). Without it they stay masked.', 'ffcertificate' ),
					),
					'ffc_bypass_audiences'           => array(
						'label'       => __( 'Audience calendar bypass', 'ffcertificate' ),
						'description' => __( 'Book a shared space on closed days and holidays, outside opening hours, in the past, beyond the advance window or over an existing booking, after confirming a warning — on calendars whose Admin bypass toggle is on.', 'ffcertificate' ),
						'surface'     => 'frontend',
					),
				),
			),
			array(
				'key'   => self::GROUP_ADMIN_REREGISTRATION,
				'label' => __( 'Reregistration', 'ffcertificate' ),
				'level' => 'admin',
				'caps'  => array(
					'ffc_view_reregistration'     => array(
						'label'       => __( 'View reregistration campaigns', 'ffcertificate' ),
						'description' => __( 'Read-only access to the Reregistration admin page.', 'ffcertificate' ),
					),
					'ffc_manage_reregistration'   => array(
						'label'       => __( 'Manage reregistration campaigns', 'ffcertificate' ),
						'description' => __( 'Everything View reregistration campaigns allows, plus creating and editing campaigns and their submissions.', 'ffcertificate' ),
					),
					'ffc_export_reregistration'   => array(
						'label'       => __( 'Export reregistration submissions', 'ffcertificate' ),
						'description' => __( 'Download a campaign\'s submissions as CSV.', 'ffcertificate' ),
					),
					'ffc_import_reregistration'   => array(
						'label'       => __( 'Import reregistration submissions', 'ffcertificate' ),
						'description' => __( 'Bulk-load a campaign\'s answers from CSV, creating the users a row needs.', 'ffcertificate' ),
					),
					'ffc_delete_reregistration'   => array(
						'label'       => __( 'Delete reregistration campaigns', 'ffcertificate' ),
						'description' => __( 'Delete campaigns and their submissions (cascade).', 'ffcertificate' ),
					),
					'ffc_view_reregistration_pii' => array(
						'label'       => __( 'Reveal reregistration PII', 'ffcertificate' ),
						'description' => __( 'Reveal a submitter\'s email and open a submission\'s details, with the decrypted CPF / RF / RG (audited). Without it the email stays masked and the details stay closed.', 'ffcertificate' ),
					),
				),
			),
			array(
				'key'   => self::GROUP_ADMIN_CUSTOM_FIELDS,
				'label' => __( 'Custom fields', 'ffcertificate' ),
				'level' => 'admin',
				'caps'  => array(
					'ffc_view_custom_fields'   => array(
						'label'       => __( 'View custom fields', 'ffcertificate' ),
						'description' => __( 'Read-only access to user/audience custom field definitions.', 'ffcertificate' ),
					),
					'ffc_manage_custom_fields' => array(
						'label'       => __( 'Manage user custom fields', 'ffcertificate' ),
						'description' => __( 'Everything View custom fields allows, plus defining, editing and replicating user and audience fields.', 'ffcertificate' ),
					),
					'ffc_delete_custom_fields' => array(
						'label'       => __( 'Delete custom fields', 'ffcertificate' ),
						'description' => __( 'Delete user/audience custom field definitions.', 'ffcertificate' ),
					),
				),
			),
			array(
				'key'   => self::GROUP_ADMIN_URL_SHORTENER,
				'label' => __( 'Short URLs', 'ffcertificate' ),
				'level' => 'admin',
				'caps'  => array(
					'ffc_view_url_shortener'   => array(
						'label'       => __( 'View short URLs', 'ffcertificate' ),
						'description' => __( 'Read-only access to the Short URLs admin page.', 'ffcertificate' ),
					),
					'ffc_manage_url_shortener' => array(
						'label'       => __( 'Manage short URLs', 'ffcertificate' ),
						'description' => __( 'Everything View short URLs allows, plus creating, editing and toggling short URLs and using the QR generator. Deleting is Delete short URLs.', 'ffcertificate' ),
					),
					'ffc_delete_url_shortener' => array(
						'label'       => __( 'Delete short URLs', 'ffcertificate' ),
						'description' => __( 'Trash, restore, permanently delete and empty the short-URL trash.', 'ffcertificate' ),
					),
					'ffc_export_url_shortener' => array(
						'label'       => __( 'Export short URLs', 'ffcertificate' ),
						'description' => __( 'Download the short-URL list (codes, targets, click counts) as CSV.', 'ffcertificate' ),
					),
				),
			),
			array(
				'key'   => self::GROUP_ADMIN_DATE_MESSAGES,
				'label' => __( 'Date Messages', 'ffcertificate' ),
				'level' => 'admin',
				'caps'  => array(
					'ffc_view_date_messages'     => array(
						'label'       => __( 'View date messages', 'ffcertificate' ),
						'description' => __( 'Read-only access to the date-message rules, their send history and recipient totals.', 'ffcertificate' ),
					),
					'ffc_manage_date_messages'   => array(
						'label'       => __( 'Manage date messages', 'ffcertificate' ),
						'description' => __( 'Create, edit and duplicate rules. Deleting one takes Delete date messages, and sending one, activating it or forcing it past opt-outs takes Send date messages; the daily send time belongs to Settings → Scheduled Tasks.', 'ffcertificate' ),
					),
					'ffc_delete_date_messages'   => array(
						'label'       => __( 'Delete date messages', 'ffcertificate' ),
						'description' => __( 'Delete a rule. Its history stays. The current managers receive it on upgrade.', 'ffcertificate' ),
					),
					'ffc_send_date_messages'     => array(
						'label'       => __( 'Send date messages', 'ffcertificate' ),
						'description' => __( 'Send a rule now, or schedule an announcement to its audience. Managing rules does not include it; the current managers receive it on upgrade.', 'ffcertificate' ),
					),
					'ffc_test_date_messages'     => array(
						'label'       => __( 'Send date-message tests', 'ffcertificate' ),
						'description' => __( 'Send a sample of a rule, with fictional values, to your own address. Managing date messages allows it too.', 'ffcertificate' ),
					),
					'ffc_view_date_messages_pii' => array(
						'label'       => __( 'See who receives date messages', 'ffcertificate' ),
						'description' => __( 'Lists people by name with their birthday (day and month) in the recipient preview and the upcoming-dates panel.', 'ffcertificate' ),
					),
				),
			),
			array(
				'key'   => self::GROUP_ADMIN_SETTINGS,
				'label' => __( 'FFC Settings', 'ffcertificate' ),
				'level' => 'admin',
				'caps'  => array(
					'ffc_view_settings'              => array(
						'label'       => __( 'View settings', 'ffcertificate' ),
						'description' => __( 'Read-only access to the plugin Settings page.', 'ffcertificate' ),
					),
					'ffc_manage_settings'            => array(
						'label'       => __( 'Manage settings', 'ffcertificate' ),
						'description' => __( 'Everything View settings allows, plus saving settings, the scheduled task times, the cache actions and the locations. SMTP and the Danger Zone take their own capabilities.', 'ffcertificate' ),
					),
					'ffc_manage_settings_smtp'       => array(
						'label'       => __( 'Manage SMTP / email settings', 'ffcertificate' ),
						'description' => __( 'Save the SMTP transport and the Email Model configuration.', 'ffcertificate' ),
					),
					'ffc_manage_settings_dangerzone' => array(
						'label'       => __( 'Run destructive maintenance', 'ffcertificate' ),
						'description' => __( 'Execute the Settings danger-zone actions: data deletion, cleanup and migrations.', 'ffcertificate' ),
					),
					'ffc_test_settings_smtp'         => array(
						'label'       => __( 'Send the SMTP test email', 'ffcertificate' ),
						'description' => __( 'Send the Email Model test message to your own address, without being able to change the transport. Managing SMTP settings allows it too.', 'ffcertificate' ),
					),
					'ffc_manage_email_templates'     => array(
						'label'       => __( 'Manage email templates', 'ffcertificate' ),
						'description' => __( 'Edit the global default body and subject of the plugin emails.', 'ffcertificate' ),
					),
					'ffc_view_settings_pii'          => array(
						'label'       => __( 'Reveal settings PII', 'ffcertificate' ),
						'description' => __( 'Reveal a blocked address listed on the Rate Limit tab (audited). Without it the address stays masked.', 'ffcertificate' ),
					),
				),
			),
			array(
				'key'   => self::GROUP_ADMIN_SYSTEM,
				'label' => __( 'System & tools', 'ffcertificate' ),
				'level' => 'admin',
				'caps'  => array(
					'ffc_view_activity_log'     => array(
						'label'       => __( 'View activity log', 'ffcertificate' ),
						'description' => __( 'Inspect the audit trail.', 'ffcertificate' ),
					),
					'ffc_export_activity_log'   => array(
						'label'       => __( 'Export activity log', 'ffcertificate' ),
						'description' => __( 'Download the audit trail as CSV.', 'ffcertificate' ),
					),
					'ffc_view_activity_log_pii' => array(
						'label'       => __( 'Reveal activity log PII', 'ffcertificate' ),
						'description' => __( 'Reveal the client address of an activity log entry, and export it in clear (audited). Without it the address stays masked.', 'ffcertificate' ),
					),
					'ffc_view_as_user'          => array(
						'label'       => __( 'View as user', 'ffcertificate' ),
						'description' => __( "Open the dashboard from another user's perspective.", 'ffcertificate' ),
					),
					'ffc_view_forms_api'        => array(
						'label'       => __( 'Read forms via REST API', 'ffcertificate' ),
						'description' => __( 'For external integrators authenticating with Application Passwords.', 'ffcertificate' ),
						'surface'     => 'api',
					),
					'ffc_submit_forms_api'      => array(
						'label'       => __( 'Submit forms via REST API', 'ffcertificate' ),
						'description' => __( 'Lets an integration submit a form through the REST API, with the same checks as the public form. Creates submissions and may create accounts and send email.', 'ffcertificate' ),
						'surface'     => 'api',
					),
					'ffc_manage_identities'     => array(
						'label'       => __( 'Resolve identity conflicts', 'ffcertificate' ),
						'description' => __( 'Work the identity queue: correct a stored CPF/RF, and move records to the account they belong to. Does not reveal a stored identifier — that stays with the PII capability. Opening an account and merging two are separate capabilities.', 'ffcertificate' ),
					),
					'ffc_split_identities'      => array(
						'label'       => __( 'Open an account from the identity queue', 'ffcertificate' ),
						'description' => __( 'Give records carrying one identifier an account of their own. Creates a WordPress user, so it is granted apart from the queue itself.', 'ffcertificate' ),
					),
					'ffc_merge_identities'      => array(
						'label'       => __( 'Merge two identity accounts', 'ffcertificate' ),
						'description' => __( 'Consolidate two logins that are one person. The only action on this screen that no other undoes: afterwards nothing can say which record came from which login.', 'ffcertificate' ),
					),
				),
			),
			array(
				'key'   => self::GROUP_ADMIN_RECRUITMENT,
				'label' => __( 'Recruitment', 'ffcertificate' ),
				'level' => 'admin',
				'caps'  => array(
					'ffc_view_recruitment'            => array(
						'label'       => __( 'View recruitment', 'ffcertificate' ),
						'description' => __( 'Read-only access to notices and classifications.', 'ffcertificate' ),
					),
					'ffc_view_recruitment_reasons'    => array(
						'label'       => __( 'View reasons', 'ffcertificate' ),
						'description' => __( 'Read-only access to the status-reason catalog.', 'ffcertificate' ),
					),
					'ffc_view_recruitment_settings'   => array(
						'label'       => __( 'View recruitment settings', 'ffcertificate' ),
						'description' => __( 'Read-only access to the recruitment Settings tab.', 'ffcertificate' ),
					),
					'ffc_view_recruitment_pii'        => array(
						'label'       => __( 'View sensitive data (PII)', 'ffcertificate' ),
						'description' => __( "Reveal candidates' CPF / RG.", 'ffcertificate' ),
					),
					'ffc_export_recruitment'          => array(
						'label'       => __( 'Export recruitment CSV', 'ffcertificate' ),
						'description' => __( "Download a notice's definitive list and its calls as CSV.", 'ffcertificate' ),
					),
					'ffc_view_recruitment_history'    => array(
						'label'       => __( 'See who called', 'ffcertificate' ),
						'description' => __( 'Show who made and who cancelled each call on the notice screen.', 'ffcertificate' ),
					),
					'ffc_import_recruitment'          => array(
						'label'       => __( 'Import recruitment CSV', 'ffcertificate' ),
						'description' => __( 'Upload candidate lists.', 'ffcertificate' ),
					),
					'ffc_call_recruitment'            => array(
						'label'       => __( 'Call candidates', 'ffcertificate' ),
						'description' => __( 'Issue and cancel convocations.', 'ffcertificate' ),
					),
					'ffc_manage_recruitment'          => array(
						'label'       => __( 'Manage recruitment (umbrella)', 'ffcertificate' ),
						'description' => __( 'Create and edit notices, candidates and classifications. Importing, deleting and the reasons take their own capabilities.', 'ffcertificate' ),
					),
					'ffc_manage_recruitment_reasons'  => array(
						'label'       => __( 'Manage reasons', 'ffcertificate' ),
						'description' => __( 'The status-reason catalog.', 'ffcertificate' ),
					),
					'ffc_manage_recruitment_settings' => array(
						'label'       => __( 'Configure recruitment', 'ffcertificate' ),
						'description' => __( "Adjust the recruitment module's settings.", 'ffcertificate' ),
					),
					'ffc_delete_recruitment'          => array(
						'label'       => __( 'Delete recruitment records', 'ffcertificate' ),
						'description' => __( 'Permanently delete notices, candidates, adjutancies and classifications (reason deletion stays under Manage reasons).', 'ffcertificate' ),
					),
				),
			),
		);

		// Render the "parent" groups alphabetically by their (translated) label
		// within each section — self-service groups still precede every admin
		// group (the section split the UI relies on), but inside each section
		// the colour-coded rows read A→Z instead of module-map order. The label
		// tie-break delegates to LabelSorter::compare_labels so accented labels
		// collate correctly under the active locale (shared with the Settings
		// tabs, sub-tab bars, etc.). usort is stable on PHP 8.0+ (the project's
		// floor), so equal-label ties keep their definition order.
		usort(
			$groups,
			static function ( array $a, array $b ): int {
				if ( $a['level'] !== $b['level'] ) {
					return 'user' === $a['level'] ? -1 : 1;
				}
				return LabelSorter::compare_labels( (string) $a['label'], (string) $b['label'] );
			}
		);

		return $groups;
	}

	/**
	 * Flat list of every cataloged slug, in group/render order.
	 *
	 * @return list<string>
	 */
	public static function all_slugs(): array {
		$out = array();
		foreach ( self::groups() as $group ) {
			foreach ( array_keys( $group['caps'] ) as $slug ) {
				$out[] = $slug;
			}
		}
		return $out;
	}

	/**
	 * Metadata for a single capability slug, or null when not cataloged.
	 *
	 * @param string $slug Capability slug.
	 * @return array<string, string>|null
	 * @phpstan-return array{label: string, description: string, group: string}|null
	 */
	public static function get( string $slug ): ?array {
		foreach ( self::groups() as $group ) {
			if ( isset( $group['caps'][ $slug ] ) ) {
				return array(
					'label'       => $group['caps'][ $slug ]['label'],
					'description' => $group['caps'][ $slug ]['description'],
					'group'       => $group['key'],
				);
			}
		}
		return null;
	}

	/**
	 * Localized section header for a group `level`. Drives the visual
	 * Self-service / Administration divider rendered between the two tiers.
	 *
	 * @param string $level Group level (`user` or `admin`).
	 * @return string
	 */
	public static function level_section_label( string $level ): string {
		return 'admin' === $level
			? __( 'Administration', 'ffcertificate' )
			: __( 'Self-service', 'ffcertificate' );
	}

	/**
	 * Localized short badge for a cap's optional `surface` tag. Only the caps
	 * whose execution context is not obvious from their section carry one
	 * (the REST-API cap and the frontend booking-flow bypass); everything else
	 * follows its section (self-service = frontend, administration = wp-admin)
	 * and gets no badge.
	 *
	 * @param string $surface Surface tag (`frontend`, `admin`, `api`).
	 * @return string Empty string for an unknown tag.
	 */
	public static function surface_label( string $surface ): string {
		switch ( $surface ) {
			case 'api':
				return __( 'API', 'ffcertificate' );
			case 'frontend':
				return __( 'frontend', 'ffcertificate' );
			case 'admin':
				return __( 'wp-admin', 'ffcertificate' );
			default:
				return '';
		}
	}

	/**
	 * Pre-escaped badge markup for a cap's optional `surface` tag, or an empty
	 * string when the cap carries none. Shared by both capability editors (the
	 * per-user screen and the role editor) so the badge renders identically.
	 *
	 * @param array<string, mixed> $meta Cap metadata from {@see self::groups()}.
	 * @return string
	 */
	public static function surface_badge_html( array $meta ): string {
		if ( empty( $meta['surface'] ) ) {
			return '';
		}
		$surface = (string) $meta['surface'];
		$label   = self::surface_label( $surface );
		if ( '' === $label ) {
			return '';
		}
		return '<span class="ffc-cap-badge-surface ffc-cap-badge-surface--' . esc_attr( $surface ) . '">'
			. esc_html( $label ) . '</span>';
	}

	/**
	 * Domain hue token for a group, driving the per-domain accent color the
	 * capability editors paint on each group card and cap row (#739 §3.4). The
	 * end-user and admin groups of the same domain share a hue so the grid reads
	 * as one domain across both sections. Unknown keys fall back to `neutral`.
	 *
	 * @param string $group_key A {@see self::groups()} `key` value.
	 * @return string Hue token (a stable CSS selector suffix).
	 */
	public static function group_hue( string $group_key ): string {
		// The end-user singular keys borrow their admin domain's hue.
		$aliases = array(
			self::GROUP_CERTIFICATE => 'certificates',
			self::GROUP_APPOINTMENT => 'appointments',
			self::GROUP_AUDIENCE    => 'audiences',
		);
		if ( isset( $aliases[ $group_key ] ) ) {
			return $aliases[ $group_key ];
		}
		// Admin keys are `admin_<domain>`; the domain segment is the hue token
		// (certificates, forms, calendars, reregistration, custom_fields, …).
		// Anything else (an unknown key) falls back to the neutral hue.
		if ( str_starts_with( $group_key, 'admin_' ) ) {
			$domain = substr( $group_key, 6 );
			if ( '' !== $domain ) {
				return $domain;
			}
		}
		return 'neutral';
	}

	/**
	 * Tier token for a capability, driving how strongly the domain hue is
	 * painted on its row (#739 §3.4) — read-only tiers stay faint, destructive
	 * ones saturate. Derived from the `ffc_<action>_…` grammar, with the `_pii`
	 * qualifier promoted to its own `reveal` tier. Unknown actions fall back to
	 * `view` (the faintest, safest assumption).
	 *
	 * @param string $slug Capability slug.
	 * @return string One of: view, reveal, book, submit, test, cancel, download,
	 *                call, checkin, grade, send, export, import, edit, manage,
	 *                bypass, delete, purge, merge, split.
	 */
	public static function cap_tier( string $slug ): string {
		if ( str_ends_with( $slug, '_pii' ) ) {
			return 'reveal';
		}
		$parts  = explode( '_', $slug );
		$action = $parts[1] ?? '';
		$known  = array(
			'view',
			'book',
			'submit',
			'test',
			'cancel',
			'download',
			'call',
			'checkin',
			'grade',
			'send',
			'export',
			'import',
			'edit',
			'manage',
			'bypass',
			'delete',
			'purge',
			'merge',
			'split',
		);
		return in_array( $action, $known, true ) ? $action : 'view';
	}

	/**
	 * The band a tier belongs to, written out on each row so the tier is
	 * read from text and not only from how strong the accent is (#2340).
	 *
	 * @param string $tier A {@see self::cap_tier()} token.
	 * @return array{band: string, label: string} Band key and its label.
	 */
	public static function tier_band( string $tier ): array {
		$bands  = array(
			'read'     => array( 'view', 'download' ),
			'act'      => array( 'book', 'submit', 'test', 'cancel', 'call', 'checkin', 'grade', 'send' ),
			'data'     => array( 'reveal', 'export' ),
			'change'   => array( 'import', 'edit', 'manage' ),
			'override' => array( 'bypass' ),
			'destroy'  => array( 'delete', 'purge', 'merge', 'split' ),
		);
		$labels = array(
			'read'     => __( 'Read', 'ffcertificate' ),
			'act'      => __( 'Act', 'ffcertificate' ),
			'data'     => __( 'Personal data', 'ffcertificate' ),
			'change'   => __( 'Change', 'ffcertificate' ),
			'override' => __( 'Override', 'ffcertificate' ),
			'destroy'  => __( 'Destructive', 'ffcertificate' ),
		);
		foreach ( $bands as $band => $tiers ) {
			if ( in_array( $tier, $tiers, true ) ) {
				return array(
					'band'  => $band,
					'label' => $labels[ $band ],
				);
			}
		}
		return array(
			'band'  => 'read',
			'label' => $labels['read'],
		);
	}

	/**
	 * Whether granting a capability asks first (#2340): it reaches personal
	 * data or destroys records, or it opens the activity log, which records
	 * what everybody else did.
	 *
	 * @param string $slug Capability slug.
	 * @return bool
	 */
	public static function needs_grant_confirmation( string $slug ): bool {
		$band = self::tier_band( self::cap_tier( $slug ) )['band'];
		return in_array( $band, array( 'data', 'destroy' ), true ) || str_contains( $slug, '_activity_log' );
	}

	/**
	 * The tier chip drawn beside a capability's name.
	 *
	 * @param string $slug Capability slug.
	 * @return string Escaped HTML.
	 */
	public static function tier_chip( string $slug ): string {
		$band = self::tier_band( self::cap_tier( $slug ) );
		return sprintf(
			'<span class="ffc-cap-tier ffc-cap-tier-%1$s">%2$s</span>',
			esc_attr( $band['band'] ),
			esc_html( $band['label'] )
		);
	}
}
