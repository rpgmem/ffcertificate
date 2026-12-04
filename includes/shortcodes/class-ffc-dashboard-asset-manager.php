<?php
/**
 * DashboardAssetManager
 *
 * Extracted from DashboardShortcode (Sprint 18 refactoring).
 * Enqueues CSS/JS assets and localizes JavaScript for the user dashboard.
 *
 * @package FreeFormCertificate\Shortcodes
 * @since 4.12.19
 */

declare(strict_types=1);

namespace FreeFormCertificate\Shortcodes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manager for dashboard asset operations.
 */
class DashboardAssetManager {

	/**
	 * Check if user belongs to at least one audience group
	 *
	 * @since 4.9.7
	 * @param int $user_id WordPress user ID.
	 * @return bool
	 */
	public static function user_has_audience_groups( int $user_id ): bool {
		if ( ! class_exists( '\FreeFormCertificate\Audience\AudienceReader' ) ) {
			return false;
		}

		// Admins always see the audience tab (they can manage all audiences).
		if ( user_can( $user_id, 'manage_options' ) ) {
			return true;
		}

		$audiences = \FreeFormCertificate\Audience\AudienceReader::get_user_audiences( $user_id );
		return ! empty( $audiences );
	}

	/**
	 * Enqueue the dashboard's stylesheets and the dark-mode toggle, no script.
	 *
	 * The whole dashboard needs them, and so does what the shortcode prints
	 * when nobody is logged in: that notice used to load no plugin sheet at
	 * all, so it wore the theme's sizes and colours (#1832). It is also what
	 * `[ffc_recruitment_my_calls]` loads on a page of its own, because the
	 * rules for that section live in the dashboard's sheet.
	 */
	public static function enqueue_styles(): void {
		$s = \FreeFormCertificate\Core\AssetHelper::asset_suffix();

		// ffc-common carries the palette, the scale and the icon classes.
		\FreeFormCertificate\Core\AssetHelper::enqueue_common_style();
		wp_enqueue_style( 'ffc-dashboard', FFC_PLUGIN_URL . "assets/css/ffc-user-dashboard{$s}.css", array( 'ffc-common' ), FFC_VERSION );

		// Without the toggle, `.ffc-dark-mode` never reaches <html> (#1126).
		\FreeFormCertificate\Core\AssetHelper::enqueue_dark_mode();
	}

	/**
	 * Which data tabs the dashboard draws for a user.
	 *
	 * The shortcode and the localized script both read this, so a tab and the
	 * summary card that counts it can never disagree (#2246). A tab needs its
	 * capability AND its module switched on: a module turned off in Settings ->
	 * Modules takes its tab with it, whatever the account holds. The Messages
	 * tab (#2503) needs only its module: any account can be sent a message,
	 * and an empty tab says so.
	 *
	 * @param int $user_id Dashboard owner (the view-as target when there is one).
	 * @return array{certificates: bool, appointments: bool, audience: bool, reregistrations: bool, messages: bool}
	 */
	public static function tab_permissions( int $user_id ): array {
		$user = get_user_by( 'id', $user_id );
		$can  = static function ( string $cap ) use ( $user ): bool {
			return (bool) $user && ( user_can( $user, $cap ) || user_can( $user, 'manage_options' ) );
		};
		$on   = array( \FreeFormCertificate\Core\SettingsReader::class, 'module_enabled' );

		$audience = $on( 'audiences' ) && $can( 'ffc_view_own_audience_bookings' ) && self::user_has_audience_groups( $user_id );

		$reregistrations = $on( 'reregistration' )
			&& class_exists( '\FreeFormCertificate\Reregistration\ReregistrationSubmissionReader' )
			&& ! empty( \FreeFormCertificate\Reregistration\ReregistrationSubmissionReader::get_all_by_user( $user_id ) );

		return array(
			'certificates'    => $on( 'certificates' ) && $can( 'ffc_view_own_certificates' ),
			'appointments'    => $on( 'self_scheduling' ) && $can( 'ffc_view_own_appointments' ),
			'audience'        => $audience,
			'reregistrations' => $reregistrations,
			'messages'        => $on( 'date_messages' ),
		);
	}

	/**
	 * Enqueue dashboard assets
	 *
	 * @param int|false $view_as_user_id User ID in view-as mode.
	 * @return array{certificates: bool, appointments: bool, audience: bool, reregistrations: bool, messages: bool}
	 *         The tabs it worked out, so the shortcode draws the same ones
	 *         without reading them again (#3129).
	 */
	public static function enqueue_assets( $view_as_user_id = false ): array {
		// Get user permissions (based on capabilities, not just role).
		$user_id = $view_as_user_id ? $view_as_user_id : get_current_user_id();

		$tabs                       = self::tab_permissions( (int) $user_id );
		$can_view_certificates      = $tabs['certificates'];
		$can_view_appointments      = $tabs['appointments'];
		$can_view_audience_bookings = $tabs['audience'];
		$can_view_reregistrations   = $tabs['reregistrations'];

		$s = \FreeFormCertificate\Core\AssetHelper::asset_suffix();

		self::enqueue_styles();

		// Enqueue JavaScript. The dashboard is split across 8 files since 6.5.2:
		// `ffc-dashboard` is the core (handle preserved for backwards-compat with
		// external dependents like ffc-reregistration-frontend); the 7 sibling
		// files self-register panels into FFC.Dashboard.panels.
		wp_enqueue_script( 'ffc-dashboard', FFC_PLUGIN_URL . "assets/js/ffc-user-dashboard-core{$s}.js", array( 'jquery', 'ffc-core' ), FFC_VERSION, true );
		wp_enqueue_script( 'ffc-dashboard-cal-export', FFC_PLUGIN_URL . "assets/js/ffc-user-dashboard-cal-export{$s}.js", array( 'ffc-dashboard' ), FFC_VERSION, true );
		wp_enqueue_script( 'ffc-dashboard-certificates', FFC_PLUGIN_URL . "assets/js/ffc-user-dashboard-certificates{$s}.js", array( 'ffc-dashboard' ), FFC_VERSION, true );
		wp_enqueue_script( 'ffc-dashboard-appointments', FFC_PLUGIN_URL . "assets/js/ffc-user-dashboard-appointments{$s}.js", array( 'ffc-dashboard', 'ffc-dashboard-cal-export' ), FFC_VERSION, true );
		wp_enqueue_script( 'ffc-dashboard-audience', FFC_PLUGIN_URL . "assets/js/ffc-user-dashboard-audience{$s}.js", array( 'ffc-dashboard', 'ffc-dashboard-cal-export' ), FFC_VERSION, true );
		// The Record is built in the browser from the REST record route
		// (#2242), so the generator rides along; it fetches its PDF bundles
		// only on the first download.
		\FreeFormCertificate\Core\AssetRegistry::enqueue_scripts( 'ffc-pdf-generator' );
		wp_enqueue_script( 'ffc-dashboard-reregistrations', FFC_PLUGIN_URL . "assets/js/ffc-user-dashboard-reregistrations{$s}.js", array( 'ffc-dashboard', 'ffc-pdf-generator' ), FFC_VERSION, true );
		// `ffc-field-behaviours` masks the profile's phone like the
		// reregistration form's.
		\FreeFormCertificate\Core\AssetRegistry::enqueue_scripts( 'ffc-field-behaviours' );
		wp_enqueue_script( 'ffc-dashboard-profile', FFC_PLUGIN_URL . "assets/js/ffc-user-dashboard-profile{$s}.js", array( 'ffc-dashboard', 'ffc-field-behaviours' ), FFC_VERSION, true );
		// The Messages tab (#2503), only while the module sends anything.
		if ( $tabs['messages'] ) {
			wp_enqueue_script( 'ffc-dashboard-messages', FFC_PLUGIN_URL . "assets/js/ffc-user-dashboard-messages{$s}.js", array( 'ffc-dashboard' ), FFC_VERSION, true );
		}
		wp_enqueue_script( 'ffc-dashboard-audience-join', FFC_PLUGIN_URL . "assets/js/ffc-user-dashboard-audience-join{$s}.js", array( 'ffc-dashboard', 'ffc-dashboard-profile' ), FFC_VERSION, true );

		// Working hours field component (shared).
		\FreeFormCertificate\Core\AssetRegistry::enqueue_styles( 'ffc-working-hours-css' );
		\FreeFormCertificate\Core\AssetRegistry::enqueue_scripts( 'ffc-working-hours' );
		wp_localize_script(
			'ffc-working-hours',
			'ffcWorkingHours',
			array(
				// #1879 — the accessible name of a row's remove button.
				'strings' => array(
					'removeDay' => __( 'Remove day', 'ffcertificate' ),
					// #2964 — each cell's own label, for the stacked layout.
					'day'       => __( 'Day', 'ffcertificate' ),
					'entry1'    => __( 'Entry 1', 'ffcertificate' ),
					'exit1'     => __( 'Exit 1', 'ffcertificate' ),
					'entry2'    => __( 'Entry 2', 'ffcertificate' ),
					'exit2'     => __( 'Exit 2', 'ffcertificate' ),
				),
				'days'    => array(
					array(
						'value' => 0,
						'label' => __( 'Sunday', 'ffcertificate' ),
					),
					array(
						'value' => 1,
						'label' => __( 'Monday', 'ffcertificate' ),
					),
					array(
						'value' => 2,
						'label' => __( 'Tuesday', 'ffcertificate' ),
					),
					array(
						'value' => 3,
						'label' => __( 'Wednesday', 'ffcertificate' ),
					),
					array(
						'value' => 4,
						'label' => __( 'Thursday', 'ffcertificate' ),
					),
					array(
						'value' => 5,
						'label' => __( 'Friday', 'ffcertificate' ),
					),
					array(
						'value' => 6,
						'label' => __( 'Saturday', 'ffcertificate' ),
					),
				),
			)
		);

		// Reregistration frontend assets.
		//
		// `ffc-working-hours` is a declared dependency, not a decorative one
		// (#1162): this sheet redeclares `.ffc-working-hours`, `.ffc-wh-table`,
		// `.ffc-wh-add` and `.ffc-wh-remove` for the frontend form, and both
		// load on this same screen. Without the edge, the winner is enqueue
		// order -- which gets it right by accident today, and would invert if
		// these two lines swapped places.
		wp_enqueue_style( 'ffc-reregistration-frontend', FFC_PLUGIN_URL . "assets/css/ffc-reregistration-frontend{$s}.css", array( 'ffc-common', 'ffc-dashboard', 'ffc-working-hours-css' ), FFC_VERSION );
		// Masks, dependent selects and the dual-post toggle come from
		// `ffc-field-behaviours` (enqueued above), shared with the wp-admin
		// user screen so the two renderings of a field behave alike.
		wp_enqueue_script( 'ffc-reregistration-frontend', FFC_PLUGIN_URL . "assets/js/ffc-reregistration-frontend{$s}.js", array( 'jquery', 'ffc-dashboard', 'ffc-working-hours', 'ffc-field-behaviours' ), FFC_VERSION, true );
		wp_localize_script(
			'ffc-reregistration-frontend',
			'ffcReregistration',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'ffc_reregistration_frontend' ),
				'strings' => array(
					'loading'           => __( 'Loading form...', 'ffcertificate' ),
					'saving'            => __( 'Saving...', 'ffcertificate' ),
					'submitting'        => __( 'Submitting...', 'ffcertificate' ),
					'saveDraft'         => __( 'Save Draft', 'ffcertificate' ),
					'submit'            => __( 'Submit', 'ffcertificate' ),
					'draftSaved'        => __( 'Draft saved.', 'ffcertificate' ),
					'draftAutoSaved'    => __( 'Draft saved automatically.', 'ffcertificate' ),
					'cancelConfirm'     => __( 'Close the form? Changes not saved yet will be lost.', 'ffcertificate' ),
					'closeForm'         => __( 'Close', 'ffcertificate' ),
					'submitted'         => __( 'Reregistration submitted successfully!', 'ffcertificate' ),
					'errorLoading'      => __( 'Error loading form.', 'ffcertificate' ),
					'errorSaving'       => __( 'Error saving draft.', 'ffcertificate' ),
					'errorSubmitting'   => __( 'Error submitting.', 'ffcertificate' ),
					'fixErrors'         => __( 'Please fix the errors below.', 'ffcertificate' ),
					'required'          => __( 'This field is required.', 'ffcertificate' ),
					'invalidCpf'        => __( 'Invalid CPF.', 'ffcertificate' ),
					'invalidRf'         => __( 'Invalid RF.', 'ffcertificate' ),
					'invalidCep'        => __( 'Invalid CEP.', 'ffcertificate' ),
					'cepRepeated'       => __( 'Invalid CEP: all digits are the same.', 'ffcertificate' ),
					/* translators: %s: state abbreviation (UF) */
					'cepWrongUf'        => __( 'This CEP does not belong to %s. Check the CEP or the UF.', 'ffcertificate' ),
					'invalidEmail'      => __( 'Invalid email.', 'ffcertificate' ),
					'invalidPhone'      => __( 'Invalid phone number.', 'ffcertificate' ),
					'invalidFormat'     => __( 'Invalid format.', 'ffcertificate' ),
					'select'            => __( 'Select', 'ffcertificate' ),
					'sunday'            => __( 'Sunday', 'ffcertificate' ),
					'monday'            => __( 'Monday', 'ffcertificate' ),
					'tuesday'           => __( 'Tuesday', 'ffcertificate' ),
					'wednesday'         => __( 'Wednesday', 'ffcertificate' ),
					'thursday'          => __( 'Thursday', 'ffcertificate' ),
					'friday'            => __( 'Friday', 'ffcertificate' ),
					'saturday'          => __( 'Saturday', 'ffcertificate' ),
					'removeDay'         => __( 'Remove day', 'ffcertificate' ),
					'dualPostShowValue' => \FreeFormCertificate\Reregistration\ReregistrationFieldOptions::second_post_answers(),
					'importLoading'     => __( 'Bringing previous answers…', 'ffcertificate' ),
					'retractConfirm'    => __( 'Retract your submission? It goes back to draft and leaves the review queue. Your answers are kept, and you must submit again before the deadline for it to be reviewed.', 'ffcertificate' ),
					'retract'           => __( 'Retract submission', 'ffcertificate' ),
					'errorRetracting'   => __( 'Could not retract the submission.', 'ffcertificate' ),
				),
			)
		);

		// Localize script.
		wp_localize_script(
			'ffc-dashboard',
			'ffcDashboard',
			array(
				'ajaxUrl'                 => admin_url( 'admin-ajax.php' ),
				'restUrl'                 => rest_url( 'ffc/v1/' ),
				'nonce'                   => wp_create_nonce( 'wp_rest' ),
				'schedulingNonce'         => wp_create_nonce( 'ffc_self_scheduling_nonce' ),
				'viewAsUserId'            => $view_as_user_id ? $view_as_user_id : false,
				'isAdminViewing'          => $view_as_user_id && get_current_user_id() !== $view_as_user_id,
				'canViewCertificates'     => $can_view_certificates,
				'canViewAppointments'     => $can_view_appointments,
				'canViewAudienceBookings' => $can_view_audience_bookings,
				'canViewReregistrations'  => $can_view_reregistrations,
				'canViewMessages'         => $tabs['messages'],
				'siteName'                => get_bloginfo( 'name' ),
				'wpTimezone'              => wp_timezone_string(),
				// The site's zone for the .ics the dashboard builds (#2689).
				'icsZone'                 => \FreeFormCertificate\Scheduling\IcsGenerator::script_zone(),
				'mainAddress'             => \FreeFormCertificate\Core\SettingsReader::get( 'main_address', '' ),
				// WordPress's own reset, for a member who no longer knows the
				// current password the change form asks for (#2246).
				'lostPasswordUrl'         => wp_lostpassword_url(),
				'strings'                 => array(
					'loading'                    => __( 'Loading...', 'ffcertificate' ),
					'error'                      => __( 'Error loading data', 'ffcertificate' ),
					'noCertificates'             => __( 'No certificates found', 'ffcertificate' ),
					'noAppointments'             => __( 'No appointments found', 'ffcertificate' ),
					'noAudienceBookings'         => __( 'No scheduled activities found', 'ffcertificate' ),
					'fillPostEventForm'          => __( 'Fill in the form', 'ffcertificate' ),
					/* translators: %s: date and time the form closes */
					'postEventCloses'            => __( 'Open until %s', 'ffcertificate' ),
					/* translators: %s: why the booking was cancelled */
					'cancelReason'               => __( 'Reason: %s', 'ffcertificate' ),
					/* translators: %s: form title */
					'postEventWaiting'           => __( 'Form waiting: %s', 'ffcertificate' ),
					'downloadPdf'                => __( 'View PDF', 'ffcertificate' ),
					'yes'                        => __( 'Yes', 'ffcertificate' ),
					'no'                         => __( 'No', 'ffcertificate' ),
					// Table headers.
					'eventName'                  => __( 'Event Name', 'ffcertificate' ),
					'calendar'                   => __( 'Calendar', 'ffcertificate' ),
					'date'                       => __( 'Date', 'ffcertificate' ),
					'time'                       => __( 'Time', 'ffcertificate' ),
					'status'                     => __( 'Status', 'ffcertificate' ),
					'consent'                    => __( 'Consent (LGPD)', 'ffcertificate' ),
					'email'                      => __( 'Email', 'ffcertificate' ),
					'code'                       => __( 'Code', 'ffcertificate' ),
					'actions'                    => __( 'Actions', 'ffcertificate' ),
					'notes'                      => __( 'Notes', 'ffcertificate' ),
					// Profile fields.
					'name'                       => __( 'Name:', 'ffcertificate' ),
					'linkedEmails'               => __( 'Linked Emails:', 'ffcertificate' ),
					'cpfRf'                      => __( 'CPF/RF:', 'ffcertificate' ),
					'memberSince'                => __( 'Member Since:', 'ffcertificate' ),
					// Appointment actions.
					'cancelAppointment'          => __( 'Cancel', 'ffcertificate' ),
					'viewReceipt'                => __( 'View Receipt', 'ffcertificate' ),
					'viewDetails'                => __( 'View Details', 'ffcertificate' ),
					'cancelSuccess'              => __( 'Appointment cancelled successfully', 'ffcertificate' ),
					'cancelError'                => __( 'Error cancelling appointment', 'ffcertificate' ),
					// The cancellation dialog. Every literal below is the SAME
					// string the public cancellation page passes to `__()`, so
					// the two screens share one entry in the .po instead of
					// drifting into two wordings for the same question (#1140).
					'cancelTitle'                => __( 'Cancel appointment', 'ffcertificate' ),
					'cancelIntro'                => __( 'Please confirm that you want to cancel the following appointment.', 'ffcertificate' ),
					'cancelService'              => __( 'Service', 'ffcertificate' ),
					'cancelWhen'                 => __( 'When', 'ffcertificate' ),
					'cancelReasonLabel'          => __( 'Reason (optional)', 'ffcertificate' ),
					'cancelConfirmBtn'           => __( 'Confirm cancellation', 'ffcertificate' ),
					'cancelKeepBtn'              => __( 'Keep appointment', 'ffcertificate' ),
					'close'                      => __( 'Close', 'ffcertificate' ),
					// Rescheduling is cancel-then-book (#2244); the confirm label
					// and the recorded reason are the cancellation page's too.
					'reschedule'                 => __( 'Reschedule', 'ffcertificate' ),
					'rescheduleTitle'            => __( 'Reschedule appointment', 'ffcertificate' ),
					'rescheduleIntro'            => __( 'This appointment is cancelled first, then the calendar opens so you can pick a new time. The old time is released at once and may be taken by someone else.', 'ffcertificate' ),
					'rescheduleConfirmBtn'       => __( 'Cancel and book a new time', 'ffcertificate' ),
					'rescheduleReason'           => __( 'Rescheduled by the participant', 'ffcertificate' ),
					// Leaving the waitlist is a cancellation of a queue place (#2244).
					'leaveWaitlist'              => __( 'Leave waitlist', 'ffcertificate' ),
					'leaveWaitlistTitle'         => __( 'Leave the waitlist', 'ffcertificate' ),
					'leaveWaitlistIntro'         => __( 'You will lose your place in the queue for this time. If a place opens up later, it goes to the next person waiting.', 'ffcertificate' ),
					'leaveWaitlistConfirmBtn'    => __( 'Leave the waitlist', 'ffcertificate' ),
					'noPermission'               => __( 'You do not have permission to view this content.', 'ffcertificate' ),
					// Calendar export.
					'exportToCalendar'           => __( 'Export to Calendar', 'ffcertificate' ),
					'otherIcs'                   => __( 'Other (.ics)', 'ffcertificate' ),
					// Audience bookings.
					'environment'                => __( 'Environment', 'ffcertificate' ),
					'description'                => __( 'Description', 'ffcertificate' ),
					'audiences'                  => __( 'Audiences', 'ffcertificate' ),
					'upcoming'                   => __( 'Upcoming', 'ffcertificate' ),
					'past'                       => __( 'Past', 'ffcertificate' ),
					// A section heading over several items, so plural where the
					// language marks it (#1836); the status label stays the plain
					// "Cancelled".
					'cancelled'                  => _x( 'Cancelled', 'dashboard section heading: cancelled items', 'ffcertificate' ),
					// Profile.
					'audienceGroups'             => __( 'Groups:', 'ffcertificate' ),
					'notesLabel'                 => __( 'Notes:', 'ffcertificate' ),
					'notesPlaceholder'           => __( 'Personal notes...', 'ffcertificate' ),
					'birthDate'                  => __( 'Birth date:', 'ffcertificate' ),
					'phone'                      => __( 'Phone:', 'ffcertificate' ),
					'department'                 => __( 'Department:', 'ffcertificate' ),
					'organization'               => __( 'Organization:', 'ffcertificate' ),
					'editProfile'                => __( 'Edit Profile', 'ffcertificate' ),
					'save'                       => __( 'Save', 'ffcertificate' ),
					'cancel'                     => __( 'Cancel', 'ffcertificate' ),
					'saving'                     => __( 'Saving...', 'ffcertificate' ),
					'saveError'                  => __( 'Error saving profile', 'ffcertificate' ),
					// Masked personal data reveals on request: the owner (#1897) and
					// "view as user" (#1863).
					'reveal'                     => __( 'Reveal', 'ffcertificate' ),
					'revealError'                => __( 'Unable to reveal this value.', 'ffcertificate' ),
					'revealToEdit'               => __( 'Reveal the value to edit it.', 'ffcertificate' ),
					// Password change.
					'securitySection'            => __( 'Security', 'ffcertificate' ),
					'changePassword'             => __( 'Change Password', 'ffcertificate' ),
					'currentPassword'            => __( 'Current Password', 'ffcertificate' ),
					'forgotPassword'             => __( 'Forgot your password?', 'ffcertificate' ),
					'newPassword'                => __( 'New Password', 'ffcertificate' ),
					'confirmPassword'            => __( 'Confirm New Password', 'ffcertificate' ),
					'passwordChanged'            => __( 'Password changed successfully!', 'ffcertificate' ),
					'passwordMismatch'           => __( 'Passwords do not match', 'ffcertificate' ),
					'passwordTooShort'           => __( 'Password must be at least 8 characters', 'ffcertificate' ),
					'passwordError'              => __( 'Error changing password', 'ffcertificate' ),
					// LGPD.
					'privacySection'             => __( 'Privacy & Data (LGPD)', 'ffcertificate' ),
					'exportData'                 => __( 'Export My Data', 'ffcertificate' ),
					'requestDeletion'            => __( 'Request Data Deletion', 'ffcertificate' ),
					'exportDataDesc'             => __( 'Request a copy of all your personal data stored in the system.', 'ffcertificate' ),
					'deletionDataDesc'           => __( 'Request deletion of your personal data. An administrator will review your request.', 'ffcertificate' ),
					'privacyRequestSent'         => __( 'Check your e-mail to confirm the request. Nothing happens until you confirm it.', 'ffcertificate' ),
					'privacyRequestError'        => __( 'Error sending request', 'ffcertificate' ),
					'confirmDeletion'            => __( 'Are you sure you want to request deletion of your personal data? This will be reviewed by an administrator.', 'ffcertificate' ),
					// Audience self-join.
					'joinGroups'                 => __( 'Join Groups', 'ffcertificate' ),
					'joinGroupsDesc'             => __( 'Select up to {max} groups to participate in collective calendars.', 'ffcertificate' ),
					'joinGroup'                  => __( 'Join', 'ffcertificate' ),
					'leaveGroup'                 => __( 'Leave', 'ffcertificate' ),
					'confirmLeaveGroup'          => __( 'Are you sure you want to leave this group?', 'ffcertificate' ),
					'leaveAllGroups'             => __( 'Leave all groups', 'ffcertificate' ),
					/* translators: %d: number of groups the user will leave */
					'confirmLeaveAllGroups'      => __( 'Are you sure you want to leave all %d group(s)? This action cannot be undone.', 'ffcertificate' ),
					// Members-only trees that keep their members in a group (#1918).
					'switchGroup'                => __( 'Switch to this', 'ffcertificate' ),
					'switchConfirm'              => __( 'Switch', 'ffcertificate' ),
					/* translators: %s: name of the group the user switches to */
					'switchWhich'                => __( 'Replace which group with "%s"?', 'ffcertificate' ),
					/* translators: 1: group the user leaves, 2: group the user joins */
					'confirmSwitchGroup'         => __( 'Leave "%1$s" and join "%2$s"?', 'ffcertificate' ),
					'leaveLocked'                => __( 'This audience keeps its members in at least one group. Join or switch to another of its groups before leaving this one.', 'ffcertificate' ),
					'leaveAllKeptTitle'          => __( 'Some groups were kept', 'ffcertificate' ),
					/* translators: 1: group the user stays in, 2: top-level audience that requires at least one group */
					'leaveAllKeptLine'           => __( 'You stay in "%1$s" because "%2$s" requires at least one group.', 'ffcertificate' ),
					// Summary.
					'summaryTitle'               => __( 'Overview', 'ffcertificate' ),
					'totalCertificates'          => __( 'Certificates', 'ffcertificate' ),
					'nextAppointment'            => __( 'Next Appointment', 'ffcertificate' ),
					'upcomingGroupEvents'        => __( 'Group Events', 'ffcertificate' ),
					'noUpcoming'                 => __( 'None scheduled', 'ffcertificate' ),
					// Filters.
					'filterFrom'                 => __( 'From:', 'ffcertificate' ),
					'filterTo'                   => __( 'To:', 'ffcertificate' ),
					'filterSearch'               => __( 'Search...', 'ffcertificate' ),
					'filterApply'                => __( 'Filter', 'ffcertificate' ),
					'filterClear'                => __( 'Clear', 'ffcertificate' ),
					'filterSearchLabel'          => __( 'Search this list', 'ffcertificate' ),
					'noResults'                  => __( 'No results for these filters.', 'ffcertificate' ),
					'clearFilters'               => __( 'Clear filters', 'ffcertificate' ),
					'sessionExpired'             => __( 'Your session has expired. Reload the page to continue.', 'ffcertificate' ),
					'reloadPage'                 => __( 'Reload page', 'ffcertificate' ),
					// Notification preferences.
					'notificationSection'        => __( 'Notification Preferences', 'ffcertificate' ),
					'notifAppointmentReminder'   => __( 'Appointment reminder', 'ffcertificate' ),
					'notifDateMessages'          => __( 'Date messages', 'ffcertificate' ),
					'notifDateMessagesDesc'      => __( 'Such as birthday greetings.', 'ffcertificate' ),
					'notifDateAnnouncements'     => __( 'Announcements from this site', 'ffcertificate' ),
					'notifDateAnnouncementsDesc' => __( 'Off: new announcements are not e-mailed to you and do not show at the top of the dashboard.', 'ffcertificate' ),
					'notifDateMessagesHint'      => __( 'The unsubscribe link at the end of these e-mails turns off the same preference.', 'ffcertificate' ),
					// The Messages tab (#2503).
					'receivedMessages'           => __( 'Received messages', 'ffcertificate' ),
					'messagePreferences'         => __( 'Message preferences', 'ffcertificate' ),
					'messagesCurrent'            => __( 'Current', 'ffcertificate' ),
					/* translators: %d: number of days */
					'messagesCurrentHint'        => __( 'Announcements sent in the last %d days', 'ffcertificate' ),
					'messagesEarlier'            => __( 'Earlier', 'ffcertificate' ),
					'messagesEarlierHint'        => __( 'Date messages, and announcements past that window', 'ffcertificate' ),
					'noMessages'                 => __( 'No messages yet. Date messages and announcements sent to you will show here.', 'ffcertificate' ),
					'noCurrentMessages'          => __( 'No current announcements.', 'ffcertificate' ),
					'noEarlierMessages'          => __( 'No earlier messages.', 'ffcertificate' ),
					'kindAnnouncement'           => __( 'Announcement', 'ffcertificate' ),
					'kindDateMessage'            => __( 'Date message', 'ffcertificate' ),
					'alsoByEmail'                => __( 'Also sent by e-mail', 'ffcertificate' ),
					'openMessage'                => __( 'Open', 'ffcertificate' ),
					'closeMessage'               => __( 'Close', 'ffcertificate' ),
					'notifSaved'                 => __( 'Preferences saved', 'ffcertificate' ),
					// Pagination.
					'previous'                   => __( 'Previous', 'ffcertificate' ),
					'next'                       => __( 'Next', 'ffcertificate' ),
					'pageOf'                     => __( 'Page {current} of {total}', 'ffcertificate' ),
					'perPage'                    => __( 'Per page:', 'ffcertificate' ),
					// Per-section pager of the calendar tabs (#1836).
					/* translators: {start}, {end}: first and last item shown; {total}: items in the section. Keep the braces. */
					'sectionRange'               => __( '{start}–{end} of {total}', 'ffcertificate' ),
					/* translators: {section}: section heading, such as Upcoming. Keep the braces. */
					'sectionPagination'          => __( 'Pagination: {section}', 'ffcertificate' ),
					/* translators: {page}: page number. Keep the braces. */
					'pageNumber'                 => __( 'Page {page}', 'ffcertificate' ),
					'previousPage'               => __( 'Previous page', 'ffcertificate' ),
					'nextPage'                   => __( 'Next page', 'ffcertificate' ),
					// Reregistrations tab.
					'noReregistrations'          => __( 'No reregistrations found.', 'ffcertificate' ),
					'reregistrationTitle'        => __( 'Campaign', 'ffcertificate' ),
					'period'                     => __( 'Period', 'ffcertificate' ),
					'submittedAt'                => __( 'Submitted', 'ffcertificate' ),
					'validationCode'             => __( 'Validation Code', 'ffcertificate' ),
					'downloadRecord'             => __( 'Download Record', 'ffcertificate' ),
					'viewAnswers'                => __( 'View answers', 'ffcertificate' ),
					'active'                     => __( 'Active', 'ffcertificate' ),
					'completed'                  => __( 'Completed', 'ffcertificate' ),
					'editReregistration'         => __( 'Edit', 'ffcertificate' ),
				),
			)
		);

		return $tabs;
	}
}
