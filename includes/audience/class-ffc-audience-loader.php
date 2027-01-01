<?php
/**
 * Audience Loader
 *
 * Initializes and loads all components of the audience booking system.
 *
 * @package FreeFormCertificate\Audience
 * @since 4.5.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loader for audience module.
 */
class AudienceLoader {

	/**
	 * Singleton instance
	 *
	 * @var AudienceLoader|null
	 */
	private static ?AudienceLoader $instance = null;

	/**
	 * Admin page handler
	 *
	 * @var AudienceAdminPage|null
	 */
	private ?AudienceAdminPage $admin_page = null;

	/**
	 * Admin-ajax endpoint controller
	 *
	 * @var AudienceAjaxController|null
	 */
	private ?AudienceAjaxController $ajax_controller = null;

	/**
	 * Get singleton instance
	 *
	 * @return AudienceLoader
	 */
	public static function get_instance(): AudienceLoader {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Private constructor for singleton
	 */
	private function __construct() {
		// Empty.
	}

	/**
	 * Initialize the audience system
	 *
	 * @return void
	 */
	public function init(): void {
		// The booking is an attendance target (#2740). Registered on every
		// request, front end and REST included, because a terminal syncs
		// outside wp-admin; the factory builds nothing until a reading arrives.
		\FreeFormCertificate\Core\AttendanceTargetRegistry::register(
			AudienceAttendanceTarget::TYPE,
			static fn(): AudienceAttendanceTarget => new AudienceAttendanceTarget()
		);

		// The attendance screens in the installable app (#2750); a no-op
		// unless the Site PWA plugin fires its registration action.
		AudienceAppScreens::init();

		// The audiences as groups on Site PWA's App notice screen (#3107);
		// a no-op unless that plugin applies its segments filter.
		AudienceNoticeSegments::init();

		// The booking notices in the installable app (#3152); a no-op unless
		// the Site PWA plugin listens to its push action.
		AudienceAppPush::init();

		// The booking tokens and signers of a certificate (#3240, #3357), on
		// every request: a certificate is drawn on the front end, in AJAX and
		// in the REST API.
		AudienceBookingTokens::init();
		AudienceEventSigners::init();
		AudienceBookingCertificate::init();

		// A form a calendar or a booking uses as its post-event form takes
		// invitations only while it is bound (#3241), on every request.
		AudiencePostEventForm::init();

		// What another plugin may read of the public calendars (#3276), on
		// every request: a consumer asks it while building its own screens.
		AudienceContract::init();

		// An event's operator access (#3361), on every request: the owner's
		// e-mail goes out wherever a booking is made, and the page and its
		// CSV answer visitors who are not logged in.
		AudienceOperatorAccessMailer::init();
		AudienceOperatorPage::init();

		// Register hooks.
		$this->register_hooks();

		// Initialize admin components if in admin.
		if ( is_admin() ) {
			$this->init_admin();
		}

		// Initialize frontend components.
		$this->init_frontend();

		// Initialize REST API.
		$this->init_api();

		// Initialize notifications (email + ICS).
		$this->init_notifications();
	}

	/**
	 * Register WordPress hooks
	 *
	 * @return void
	 */
	private function register_hooks(): void {
		// Register custom capabilities.
		add_action( 'init', array( $this, 'register_capabilities' ) );

		// AJAX endpoints live in the dedicated controller (frontend-audit Item 3).
		$this->ajax_controller = new AudienceAjaxController();
		$this->ajax_controller->register();
	}

	/**
	 * Register capabilities
	 *
	 * @return void
	 */
	public function register_capabilities(): void {
		// Capabilities are added per-user via schedule permissions.
		// This hook is for future global capability registration if needed.
		do_action( 'ffc_audience_register_capabilities' );
	}

	/**
	 * Initialize admin components
	 *
	 * @return void
	 */
	private function init_admin(): void {
		// Record autosave for the calendar and audience edit screens (#1757).
		AudienceRecordAutosave::register();

		// A GPS location an environment names cannot be deleted under it
		// (#2900). Only admin screens delete a location, so the filter is
		// needed on admin requests only.
		add_filter( 'ffc_geofence_location_users', array( AudienceEnvironmentRepository::class, 'location_users' ), 10, 2 );

		// The forms list marks and filters the copies made for an event (#3362).
		AudienceEventForm::init();

		// Load admin page handler.
		if ( class_exists( '\FreeFormCertificate\Audience\AudienceAdminPage' ) ) {
			$this->admin_page = new AudienceAdminPage();
			$this->admin_page->init();
		}

		// Bookings CSV export — register the batched source with the shared
		// registry (#772); the unified dispatcher (wired in Loader) routes
		// `type=audience_bookings` start/batch/download requests to it. Runs
		// under is_admin(), which is true on admin-ajax, so the source is
		// reachable during the export job.
		\FreeFormCertificate\Core\SourceRegistry::register(
			AudienceBookingExportSource::TYPE,
			static function (): AudienceBookingExportSource {
				return new AudienceBookingExportSource();
			}
		);

		// The live state the attendance screen and the projected QR poll (#1947).
		AudienceAttendanceAjax::init();

		// Load admin assets.
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
	}

	/**
	 * Initialize frontend components
	 *
	 * @return void
	 */
	private function init_frontend(): void {
		// Register shortcode.
		if ( class_exists( '\FreeFormCertificate\Audience\AudienceShortcode' ) ) {
			AudienceShortcode::init();
		}

		// Enqueue frontend assets.
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_frontend_assets' ) );
		// The fallback for a calendar the post body does not carry: a widget,
		// a block template part, a theme's do_shortcode() (#2344). Priority
		// 10, two args; it returns the short-circuit value untouched.
		add_filter( 'pre_do_shortcode_tag', array( $this, 'enqueue_frontend_on_render' ), 10, 2 );

		// The URL a check-in QR opens (#1947).
		AudienceCheckinEndpoint::init();

		// The check-in terminal's own page (#2744).
		AudienceTerminalPage::init();

		// Presence for a person who signed up from the terminal's code
		// (#2968), told by the certificate form's submission pipeline.
		AudienceTerminalJoinPresence::init();

		// Who a post-event invitation is for, asked by the certificate form
		// on its page and on admin-ajax alike (#1948).
		AudienceFormInviteResolver::register();

		// The groups a certificate form offers, and the join once its
		// certificate exists (#3209), on the form's page, admin-ajax and REST.
		AudienceFormJoin::register();
	}

	/**
	 * Initialize REST API
	 *
	 * @return void
	 */
	private function init_api(): void {
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
	}

	/**
	 * Initialize notifications (email + ICS)
	 *
	 * @return void
	 */
	private function init_notifications(): void {
		if ( class_exists( '\FreeFormCertificate\Audience\AudienceNotificationHandler' ) ) {
			AudienceNotificationHandler::init();
		}
	}

	/**
	 * Register REST API routes
	 *
	 * @return void
	 */
	public function register_rest_routes(): void {
		if ( class_exists( '\FreeFormCertificate\Audience\AudienceRestController' ) ) {
			$controller = new AudienceRestController();
			$controller->register_routes();
		}
		// Presence devices of the app (#2741).
		( new AudiencePresenceRestController() )->register_routes();
		// Check-in terminals (#2744).
		( new AudienceTerminalRestController() )->register_routes();
	}

	/**
	 * Enqueue admin assets
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public function enqueue_admin_assets( string $hook ): void {
		// Only load on our admin pages.
		if ( strpos( $hook, 'ffc-audience' ) === false && strpos( $hook, 'ffc-scheduling' ) === false ) {
			return;
		}

		$s = \FreeFormCertificate\Core\AssetHelper::asset_suffix();

		// Admin CSS.
		\FreeFormCertificate\Core\AssetHelper::enqueue_common_style();
		wp_enqueue_style(
			'ffc-audience-admin',
			FFC_PLUGIN_URL . "assets/css/ffc-audience-admin{$s}.css",
			array( 'ffc-common' ),
			FFC_VERSION
		);
		// The admin lists draw the closed-date pills too, so the colours an
		// administrator picked reach them as they reach the calendars (#2210).
		\FreeFormCertificate\Scheduling\CalendarAppearance::enqueue_colors( 'ffc-audience-admin' );

		// Admin JS.
		wp_enqueue_script(
			'ffc-audience-admin',
			FFC_PLUGIN_URL . "assets/js/ffc-audience-admin{$s}.js",
			array( 'jquery', 'wp-util', 'ffc-core' ),
			FFC_VERSION,
			true
		);

		// Custom fields CSS + JS (on audiences page).
		$page = \FreeFormCertificate\Core\RequestInput::get_get_string( 'page' );

		// The calendar and audience editors are vertical tabs (#1761).
		AudienceEditorTabs::maybe_enqueue( $page, \FreeFormCertificate\Core\RequestInput::get_get_string( 'action' ) );

		// The calendar and environment lists — and the calendar editor's
		// Environments tab — print the shortcode copy button (#1814). Its
		// styles live in ffc-admin.css, which every `?page=ffc-*` screen loads.
		if ( 'ffc-scheduling-calendars' === $page ) {
			\FreeFormCertificate\Core\AdminUI::enqueue_shortcode_copy();
		}
		// The holiday colours (#2202) use the picker the Email Model uses.
		if ( 'ffc-scheduling-settings' === $page ) {
			wp_enqueue_style( 'wp-color-picker' );
			wp_enqueue_script( 'wp-color-picker' );
		}
		if ( 'ffc-scheduling-audiences' === $page ) {
			self::enqueue_field_editor();
		}

		// Attendance screen of one booking (#1947).
		if ( AudienceAdminPage::MENU_SLUG . '-attendance' === $page ) {
			( new AudienceAdminAttendance( AudienceAdminPage::MENU_SLUG ) )->maybe_enqueue();
		}

		// Bookings page: the batched CSV export button drives the shared
		// window.FFC.BatchedExport engine (#772) via the unified dispatcher.
		if ( 'ffc-scheduling-bookings' === $page ) {
			\FreeFormCertificate\Core\AssetRegistry::enqueue_scripts( 'ffc-core', 'ffc-batched-export' );
			// Shared progress-overlay modal styles (#786): the batched-export
			// driver renders window.FFC.ProgressOverlay, identical to the public
			// download.
			\FreeFormCertificate\Core\AssetRegistry::enqueue_styles( 'ffc-progress-overlay' );
		}

		// Localize script.
		wp_localize_script(
			'ffc-audience-admin',
			'ffcAudienceAdmin',
			array(
				'ajaxUrl'                  => admin_url( 'admin-ajax.php' ),
				'restUrl'                  => rest_url( 'ffc/v1/audience/' ),
				'restNonce'                => wp_create_nonce( 'wp_rest' ),
				'searchUsersNonce'         => wp_create_nonce( 'ffc_search_users' ),
				'schedulePermissionsNonce' => wp_create_nonce( 'ffc_schedule_permissions' ),
				'adminNonce'               => wp_create_nonce( 'ffc_admin_nonce' ),
				'exportNonce'              => wp_create_nonce( 'ffc_audience_bookings_export' ),
				'strings'                  => $this->get_admin_strings(),
				'cancelConfirm'            => AudienceBookingRules::cancel_strings(),
			)
		);

		// Autosave infra so the "Create users…" toggle on the CSV import tab
		// (and any future autosave-keyed input on scheduling pages) binds
		// to SettingsAjaxEndpoint. Mirrors SettingsTab::enqueue_autosave_infra().
		\FreeFormCertificate\Core\AssetRegistry::enqueue_scripts( 'ffc-core', 'ffc-admin-js', 'ffc-section-collapse' );
		\FreeFormCertificate\Core\AdminUI::enqueue_settings_autosave();
		// The calendar and audience edit screens save their toggles per record (#1757).
		\FreeFormCertificate\Core\RecordAutosave::enqueue();
	}

	/**
	 * The reregistration field editor: the audience editor's fields tab and
	 * the global list on Reregistration -> Custom Fields (#2502).
	 *
	 * @return void
	 */
	public static function enqueue_field_editor(): void {
		$s = \FreeFormCertificate\Core\AssetHelper::asset_suffix();

		wp_enqueue_script( 'jquery-ui-sortable' );

		\FreeFormCertificate\Core\AssetRegistry::enqueue_styles( 'ffc-custom-fields-admin-css' );
		\FreeFormCertificate\Core\AssetRegistry::enqueue_scripts( 'ffc-core' );

		wp_enqueue_script(
			'ffc-division-sector-editor',
			FFC_PLUGIN_URL . "assets/js/ffc-division-sector-editor{$s}.js",
			array( 'jquery', 'ffc-core' ),
			FFC_VERSION,
			true
		);
		wp_localize_script(
			'ffc-division-sector-editor',
			'ffcDivisionSectorEditor',
			array(
				'strings' => array(
					'divisionName'   => __( 'Division name', 'ffcertificate' ),
					'departmentName' => __( 'Department name', 'ffcertificate' ),
					'removeDivision' => __( 'Remove division', 'ffcertificate' ),
					'removeSector'   => __( 'Remove department', 'ffcertificate' ),
					'addSector'      => __( 'Add Department', 'ffcertificate' ),
				),
			)
		);

		wp_enqueue_script(
			'ffc-custom-fields-admin',
			FFC_PLUGIN_URL . "assets/js/ffc-custom-fields-admin{$s}.js",
			array( 'jquery', 'jquery-ui-sortable', 'wp-util', 'ffc-core', 'ffc-division-sector-editor' ),
			FFC_VERSION,
			true
		);
		wp_localize_script(
			'ffc-custom-fields-admin',
			'ffcFieldEditor',
			array(
				'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
				'adminNonce' => wp_create_nonce( 'ffc_admin_nonce' ),
				'strings'    => array(
					'saving'               => __( 'Saving...', 'ffcertificate' ),
					'saved'                => __( 'Saved!', 'ffcertificate' ),
					'error'                => __( 'An error occurred. Please try again.', 'ffcertificate' ),
					'confirmDelete'        => __( 'Are you sure you want to delete this item?', 'ffcertificate' ),
					'cannotDeleteStandard' => __( 'Standard fields cannot be deleted. Deactivate instead.', 'ffcertificate' ),
					'confirmReplicate'     => __( "Copy this audience's option lists to all child and grandchild audiences? This overwrites their current lists.", 'ffcertificate' ),
					'confirmRevert'        => __( "Discard this audience's changes to the field? It goes back to the inherited one.", 'ffcertificate' ),
				),
			)
		);
	}

	/**
	 * Whether this request already enqueued the public calendar's assets.
	 *
	 * @var bool
	 */
	private bool $frontend_assets_done = false;

	/**
	 * Enqueue the calendar's assets as it renders, when the post body did not
	 * carry the shortcode (#2344).
	 *
	 * @param false|string $short_circuit The value `pre_do_shortcode_tag` passes on; returned unchanged.
	 * @param string       $tag           The shortcode about to render.
	 * @return false|string
	 */
	public function enqueue_frontend_on_render( $short_circuit, $tag ) {
		if ( false === $short_circuit && 'ffc_audience' === $tag ) {
			$this->enqueue_frontend_assets( true );
		}
		return $short_circuit;
	}

	/**
	 * Enqueue frontend assets
	 *
	 * @param bool $force Enqueue without reading the post body (a render-time call).
	 * @return void
	 */
	public function enqueue_frontend_assets( bool $force = false ): void {
		if ( $this->frontend_assets_done ) {
			return;
		}
		// Only load when shortcode is present.
		global $post;
		if ( ! $force && ( ! $post || ! has_shortcode( $post->post_content, 'ffc_audience' ) ) ) {
			return;
		}
		$this->frontend_assets_done = true;

		$s = \FreeFormCertificate\Core\AssetHelper::asset_suffix();

		// Without this `.ffc-dark-mode` never reaches this page's <html> and the
		// palette stays frozen in the light theme (#1126).
		\FreeFormCertificate\Core\AssetHelper::enqueue_dark_mode();

		// Frontend CSS.
		\FreeFormCertificate\Core\AssetHelper::enqueue_common_style();
		\FreeFormCertificate\Core\AssetRegistry::enqueue_styles( 'ffc-audience-css' );

		// Frontend JS. `ffc-core` provides window.FFC.request() used by
		// ffc-audience.js — without it, the AJAX call near the bottom of
		// the file throws `FFC is not defined` and breaks the calendar.
		\FreeFormCertificate\Core\AssetRegistry::enqueue_scripts( 'ffc-audience' );
	}

	/**
	 * Get admin translation strings
	 *
	 * @return array<string, string>
	 */
	private function get_admin_strings(): array {
		return array(
			'confirmDelete'      => __( 'Are you sure you want to delete this item?', 'ffcertificate' ),
			'confirmCancel'      => __( 'Are you sure you want to cancel this booking?', 'ffcertificate' ),
			'saving'             => __( 'Saving...', 'ffcertificate' ),
			'saved'              => __( 'Saved!', 'ffcertificate' ),
			'error'              => __( 'An error occurred. Please try again.', 'ffcertificate' ),
			'loading'            => __( 'Loading...', 'ffcertificate' ),
			'noResults'          => __( 'No results found.', 'ffcertificate' ),
			'selectAudience'     => __( 'Select audience groups', 'ffcertificate' ),
			'selectUsers'        => __( 'Select users', 'ffcertificate' ),
			'requiredField'      => __( 'This field is required.', 'ffcertificate' ),
			'invalidTime'        => __( 'End time must be after start time.', 'ffcertificate' ),
			'allEnvironments'    => __( 'All Environments', 'ffcertificate' ),
			'environmentLabel'   => __( 'Environment', 'ffcertificate' ),
			'bookingCancelled'   => __( 'Booking cancelled successfully.', 'ffcertificate' ),
			'bookingDetails'     => __( 'Booking Details', 'ffcertificate' ),
			'date'               => __( 'Date', 'ffcertificate' ),
			'time'               => __( 'Time', 'ffcertificate' ),
			'description'        => __( 'Description', 'ffcertificate' ),
			'type'               => __( 'Type', 'ffcertificate' ),
			'status'             => __( 'Status', 'ffcertificate' ),
			'createdBy'          => __( 'Created By', 'ffcertificate' ),
			'audiences'          => __( 'Audiences', 'ffcertificate' ),
			'users'              => __( 'Users', 'ffcertificate' ),
			'cancelReasonLabel'  => __( 'Cancel Reason', 'ffcertificate' ),
			/* translators: %d: number of bookings selected for cancellation. */
			'bulkCancelSentence' => __( '%d bookings will be cancelled and their participants e-mailed.', 'ffcertificate' ),
			'close'              => __( 'Close', 'ffcertificate' ),
			'allDay'             => __( 'All Day', 'ffcertificate' ),
			'audience'           => __( 'Audience', 'ffcertificate' ),
			'customUsers'        => __( 'Custom Users', 'ffcertificate' ),
			'active'             => __( 'Active', 'ffcertificate' ),
			'cancelled'          => __( 'Cancelled', 'ffcertificate' ),
			'alreadyAdded'       => __( 'already added', 'ffcertificate' ),
			'noUsersFound'       => __( 'No users found.', 'ffcertificate' ),
			'errorAddingUser'    => __( 'Error adding user.', 'ffcertificate' ),
			'confirmRemoveUser'  => __( "Remove this user's access?", 'ffcertificate' ),
			'noUsersYet'         => __( 'No users have been granted access yet.', 'ffcertificate' ),
			'exportPreparing'    => __( 'Preparing…', 'ffcertificate' ),
			/* translators: %1$d processed, %2$d total */
			'exportProgress'     => __( 'Exporting %1$d/%2$d…', 'ffcertificate' ),
			'exportDone'         => __( 'Done!', 'ffcertificate' ),
		);
	}
}
