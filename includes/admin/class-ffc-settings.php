<?php
/**
 * Settings
 *
 * Manages plugin settings with modular tab system
 * Acts as coordinator, delegating save operations to SettingsSaveHandler
 *
 * Responsibilities:
 * - Load and manage settings tabs
 * - Render settings page UI
 * - Delegate saving to Save Handler (v3.1.1)
 * - Handle cache actions and QR cache clearing
 * - Handle migration execution
 * - AJAX handlers
 *
 * @package FreeFormCertificate\Admin
 * @since 1.0.0
 * @version 3.3.0 - Added strict types and type hints
 * @version 3.2.0 - Migrated to namespace
 */

declare(strict_types=1);

namespace FreeFormCertificate\Admin;

use FreeFormCertificate\Core\LabelSorter;
use FreeFormCertificate\Core\RequestInput;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings.
 */
class Settings {

	/**
	 * `?page=` of the Settings screen.
	 */
	public const MENU_SLUG = 'ffc-settings';

	/**
	 * Tab ids that were renamed, old id => current id, so a bookmarked
	 * `?tab=` still opens the tab it named (#2990: `modulos` became `modules`).
	 *
	 * @removal 7.2.0
	 */
	private const RENAMED_TABS = array( 'modulos' => 'modules' );

	/**
	 * Tabs.
	 *
	 * @var array<string, object>
	 */
	/**
	 * Loaded settings tabs, keyed by tab id.
	 *
	 * @var array<string, \FreeFormCertificate\Settings\SettingsTab>
	 */
	private $tabs = array();
	/**
	 * Save handler.
	 *
	 * @var \FreeFormCertificate\Admin\SettingsSaveHandler
	 */
	private $save_handler;

	/**
	 * Action / maintenance request handler.
	 *
	 * @var \FreeFormCertificate\Admin\SettingsActionHandler
	 */
	private $action_handler;

	/**
	 * Constructor.
	 *
	 * @param \FreeFormCertificate\Submissions\SubmissionHandler $handler Handler.
	 */
	public function __construct( \FreeFormCertificate\Submissions\SubmissionHandler $handler ) {
		$this->save_handler   = new \FreeFormCertificate\Admin\SettingsSaveHandler( $handler );
		$this->action_handler = new \FreeFormCertificate\Admin\SettingsActionHandler( $this->save_handler );

		// Hooks.
		add_action( 'admin_menu', array( $this, 'add_settings_page' ), 20 );
		// Tabs MUST be instantiated before `admin_enqueue_scripts` fires so
		// each tab's own enqueue hook (registered in its constructor via
		// SettingsTab::init()) actually catches the event. The previous
		// lazy-load inside display_settings_page ran during the render
		// callback — long after admin_enqueue_scripts — and silently
		// dropped every tab's script enqueue. admin_init fires after init
		// (so __() in tab metadata is safe) and before admin_enqueue_scripts.
		add_action( 'admin_init', array( $this, 'load_tabs' ), 5 );
		// Before the tabs' own enqueue callbacks (priority 10), so is_active() sees the tab shown.
		add_action( 'admin_enqueue_scripts', array( $this, 'record_active_tab' ), 1 );
		add_action( 'admin_init', array( $this, 'handle_settings_submission' ) );
		add_action( 'admin_init', array( $this, 'handle_clear_qr_cache' ) );
		add_action( 'admin_init', array( $this, 'handle_cron_times_save' ) );
		add_action( 'admin_init', array( $this, 'handle_send_test_email' ) );
		add_action( 'admin_init', array( $this, 'handle_migration_execution' ) );
		add_action( 'admin_init', array( $this, 'handle_migration_rearm' ) );
		add_action( 'admin_init', array( $this, 'handle_obsolete_shortcode_cleanup' ) );
		add_action( 'admin_init', array( $this, 'handle_url_shortener_cleanup' ) );
		add_action( 'admin_init', array( $this, 'handle_public_access_disabler' ) );
		add_action( 'admin_init', array( $this, 'handle_submission_link_audit' ) );
		add_action( 'admin_init', array( $this, 'handle_cache_actions' ) );

		// Resolve the virtual `ffc_view_settings_page` menu cap dynamically:
		// the Settings menu appears iff the user can see at least one tab (see
		// grant_settings_page_meta_cap()).
		add_filter( 'user_has_cap', array( $this, 'grant_settings_page_meta_cap' ), 10, 3 );
	}

	/**
	 * Capabilities that, when held, grant access to the Settings page — i.e.
	 * that make at least one tab visible. The computed `ffc_view_settings_page`
	 * menu cap is `manage_options` ∪ these. Single place to widen the page's
	 * entry as tabs backed by their own cap are added (e.g. the Activity Log's
	 * `ffc_view_activity_log`).
	 *
	 * @return array<int, string>
	 */
	public static function page_entry_caps(): array {
		/**
		 * Filter the capabilities that grant entry to the FFC Settings page.
		 *
		 * @since 6.16.0
		 * @param array<int, string> $caps Capability slugs.
		 */
		return (array) apply_filters(
			'ffc_settings_page_entry_caps',
			array(
				// Config tabs.
				'ffc_view_settings',
				// Activity Log tab — audit-only operators (e.g. ffc_readonly) hold
				// this without ffc_view_settings and must still reach the page.
				'ffc_view_activity_log',
			)
		);
	}

	/**
	 * Dynamically grant the virtual `ffc_view_settings_page` capability.
	 *
	 * `ffc_view_settings_page` is NOT a real, role-granted capability (it is
	 * deliberately absent from CapabilityManager/CapabilityCatalog) — it is a
	 * computed meta-cap resolved here so the Settings menu registration under it
	 * appears exactly when the user holds `manage_options` or any page-entry cap.
	 *
	 * @param array<string, bool> $allcaps All caps the user currently has.
	 * @param array<int, string>  $caps    Required primitive caps (unused).
	 * @param array<int, mixed>   $args    [ requested_cap, user_id, ... ].
	 * @return array<string, bool>
	 */
	public function grant_settings_page_meta_cap( array $allcaps, array $caps, array $args ): array {
		$requested = $args[0] ?? '';
		if ( 'ffc_view_settings_page' !== $requested ) {
			return $allcaps;
		}
		if ( ! empty( $allcaps['manage_options'] ) ) {
			$allcaps['ffc_view_settings_page'] = true;
			return $allcaps;
		}
		foreach ( self::page_entry_caps() as $entry_cap ) {
			if ( ! empty( $allcaps[ $entry_cap ] ) ) {
				$allcaps['ffc_view_settings_page'] = true;
				return $allcaps;
			}
		}
		return $allcaps;
	}

	/**
	 * Settings tabs that belong to a module, by tab id. The Templates tab
	 * edits the certificate-template pool, whose post type is registered
	 * only while the certificate module is on.
	 */
	public const TAB_MODULES = array(
		'certificates'   => 'certificates',
		'templates'      => 'certificates',
		'reregistration' => 'reregistration',
		'url_shortener'  => 'url_shortener',
	);

	/**
	 * Load all tab classes
	 *
	 * @since 4.0.0 Uses autoloader and namespaces (Hotfix 9)
	 */
	public function load_tabs(): void {
		// Idempotent — admin_init may call this and display_settings_page
		// keeps a defensive fallback below for any code path that bypasses
		// the hook chain.
		if ( ! empty( $this->tabs ) ) {
			return;
		}

		// Autoloader handles class loading - no require_once needed.

		// Tab classes with proper namespaces.
		// v4.6.16: Reorganized tabs for better UX.
		$tab_classes = array(
			'general'         => '\\FreeFormCertificate\\Settings\\Tabs\\TabGeneral',
			'public_design'   => '\\FreeFormCertificate\\Settings\\Tabs\\TabPublicDesign',
			'certificates'    => '\\FreeFormCertificate\\Settings\\Tabs\\TabCertificates',
			'templates'       => '\\FreeFormCertificate\\Settings\\Tabs\\TabTemplates',
			'reregistration'  => '\\FreeFormCertificate\\Settings\\Tabs\\TabReregistration',
			'modules'         => '\\FreeFormCertificate\\Settings\\Tabs\\TabModules',
			'smtp'            => '\\FreeFormCertificate\\Settings\\Tabs\\TabSMTP',
			'email_model'     => '\\FreeFormCertificate\\Settings\\Tabs\\TabEmailModel',
			'email_texts'     => '\\FreeFormCertificate\\Settings\\Tabs\\TabEmailTexts',
			'cache'           => '\\FreeFormCertificate\\Settings\\Tabs\\TabCache',
			'url_shortener'   => '\\FreeFormCertificate\\Settings\\Tabs\\TabUrlShortener',
			'qr_code'         => '\\FreeFormCertificate\\Settings\\Tabs\\TabQrCode',
			'captcha'         => '\\FreeFormCertificate\\Settings\\Tabs\\TabCaptcha',
			'rate_limit'      => '\\FreeFormCertificate\\Settings\\Tabs\\TabRateLimit',
			'geolocation'     => '\\FreeFormCertificate\\Settings\\Tabs\\TabGeolocation',
			'ip_diagnostics'  => '\\FreeFormCertificate\\Settings\\Tabs\\TabIpDiagnostics',
			'user_access'     => '\\FreeFormCertificate\\Settings\\Tabs\\TabUserAccess',
			'activity_log'    => '\\FreeFormCertificate\\Settings\\Tabs\\TabActivityLog',
			'advanced'        => '\\FreeFormCertificate\\Settings\\Tabs\\TabAdvanced',
			'migrations'      => '\\FreeFormCertificate\\Settings\\Tabs\\TabMigrations',
			'scheduled_tasks' => '\\FreeFormCertificate\\Settings\\Tabs\\TabScheduledTasks',
			'documentation'   => '\\FreeFormCertificate\\Settings\\Tabs\\TabDocumentation',
		);

		// Instantiate each tab.
		foreach ( $tab_classes as $tab_id => $class_name ) {
			if ( class_exists( $class_name ) ) {
				$this->tabs[ $tab_id ] = new $class_name();
			}
		}

		// Order tabs alphabetically by their translated title, with the
		// entry-point tab (General) pinned first and the advanced/maintenance
		// tabs pinned last, via the shared LabelSorter (same rule the sub-tab
		// bars and capability catalog use). The per-tab tab_order/get_order()
		// values are retained as a legacy hint but no longer drive display
		// order — the alphabetical order follows the active translation.
		$this->tabs = LabelSorter::sort(
			$this->tabs,
			static function ( $tab ): string {
				return (string) $tab->get_title();
			},
			array( 'general' ),
			array( 'advanced', 'migrations', 'scheduled_tasks', 'documentation' )
		);

		// Allow plugins to add custom tabs.
		$this->tabs = apply_filters( 'ffc_settings_tabs', $this->tabs );
	}

	/**
	 * Add settings page.
	 */
	public function add_settings_page(): void {
		// Dedicated top-level menu (was a submenu of the `ffc_form` CPT until
		// the module-toggle work): the Settings surface — which now hosts the
		// "Modules" tab that can enable/disable the Certificate module itself —
		// cannot live inside the very menu it governs. Promoting it to a
		// top-level `admin.php?page=ffc-settings` gives it a module-agnostic
		// home. The page hook suffix consequently changes from the old
		// `ffc_form_page_ffc-settings` to `toplevel_page_ffc-settings`.
		$hook = add_menu_page(
			\FreeFormCertificate\Core\PluginAreas::label( 'settings' ),
			\FreeFormCertificate\Core\PluginAreas::label( 'settings' ),
			// Virtual meta-cap resolved in grant_settings_page_meta_cap(): the
			// menu shows iff the user can see at least one tab, rather than being
			// tied to `ffc_view_settings` alone (which would hide the page from
			// operators who only hold a per-tab cap such as ffc_view_activity_log).
			'ffc_view_settings_page',
			self::MENU_SLUG,
			array( $this, 'display_settings_page' ),
			'none' // Drawn from the icon registry by AdminMenuIcons (#1640).
		);

		if ( $hook ) {
			// Render the floating "Back to top" button in the admin footer so it
			// lives at <body> level — outside `.wrap`, outside `.ffc-tab-content`
			// and outside any per-tab <form> or animated container — guaranteeing
			// `position: fixed` resolves against the viewport on every settings
			// tab. The page hook scopes the action to ffc-settings only.
			add_action( "admin_footer-{$hook}", array( $this, 'render_back_to_top_link' ) );
		}
	}

	/**
	 * Echo the floating "Back to top" link. Hooked to `admin_footer-{hook}`
	 * for the settings page so the markup ends up at the bottom of <body>,
	 * with no ancestor that could create a containing block for the
	 * `position: fixed` styling.
	 */
	public function render_back_to_top_link(): void {
		?>
		<a href="#ffc-settings-top" class="ffc-settings-back-to-top" aria-label="<?php esc_attr_e( 'Back to top', 'ffcertificate' ); ?>" title="<?php esc_attr_e( 'Back to top', 'ffcertificate' ); ?>">
			<span class="ffc-icon-chevron-up" aria-hidden="true"></span>
		</a>
		<?php
	}

	/**
	 * Get default settings
	 *
	 * @return array<string, mixed>
	 */
	public function get_default_settings(): array {
		return array(
			'cleanup_enabled'                   => false,
			'validate_rf_check_digit'           => false,
			// Settings → General: the address lookup by CEP (#2234). Off by
			// default -- it sends each CEP typed to a third party.
			'cep_lookup_enabled'                => false,
			'cep_lookup_primary'                => 'viacep',
			'cleanup_days'                      => 365,
			// Settings → Advanced: the activity log's retention (#2338).
			'activity_log_retention_days'       => 90,
			'activity_log_max_records'          => 100000,
			'quiz_focus_grace_ms'               => 1000,
			// Settings → Certificates: check the visitor's browser (#2030).
			'browser_check'                     => true,
			// The "Required data" table on Settings → Certificates (#1759).
			// Empty reads as "not built yet": RequiredData::maybe_migrate()
			// builds it from the two legacy keys, and until then the readers
			// fall back to them, so nothing is required by an empty default.
			'required_data'                     => array(),
			// The two settings that table was built from, read only until
			// it exists. Empty tags read as the historical defaults; absent
			// fields read as the fields those tags require, so the field
			// list has no stored default to declare.
			'required_certificate_tags'         => '',
			'required_form_fields'              => null,
			'smtp_mode'                         => 'wp',
			'smtp_host'                         => '',
			'smtp_port'                         => 587,
			'smtp_user'                         => '',
			'smtp_pass'                         => '',
			'smtp_secure'                       => 'tls',
			'smtp_from_email'                   => '',
			'smtp_from_name'                    => '',
			'qr_cache_enabled'                  => 0,
			'qr_default_size'                   => 200,
			'qr_default_margin'                 => 2,
			'qr_default_error_level'            => 'M',
			// Global QR design (#1563). Plain by default and applied to
			// nothing, so an upgrade changes no QR until an admin opts in.
			'qr_design_dots'                    => 'square',
			'qr_design_eye_frame'               => 'square',
			'qr_design_eye_ball'                => 'square',
			'qr_design_color'                   => '#000000',
			'qr_design_gradient'                => 0,
			'qr_design_color_end'               => '#2271b1',
			'qr_design_background'              => '#ffffff',
			'qr_design_eye_frame_color'         => '#000000',
			'qr_design_eye_ball_color'          => '#000000',
			'qr_design_logo_id'                 => 0,
			// On by default, so a logo already set keeps being drawn (#2686).
			'qr_design_logo_enabled'            => 1,
			'qr_design_frame'                   => 'none',
			'qr_design_frame_text'              => '',
			'qr_design_frame_color'             => '#1d2327',
			'qr_design_frame_icon'              => 'scan',
			'qr_design_transparent'             => 0,
			'qr_design_on_certificate'          => 0,
			'qr_design_on_short_urls'           => 0,
			// Settings → Public Design: off, and at the stylesheet's own look.
			'public_design'                     => 0,
			'public_design_accent'              => '#2271b1',
			'public_design_border'              => '#8e8f91',
			'public_design_muted'               => '#646970',
			'public_design_error'               => '#d63638',
			'public_design_info'                => '#006ba1',
			'public_design_radius'              => 4,
			'public_design_card_radius'         => 8,
			'public_design_width'               => 600,
			'public_design_font'                => 'theme',
			// `d/m/Y` default since #244 — Brazilian-locale friendly. Pre-
			// #244 default was 'F j, Y'; installs that explicitly saved
			// 'F j, Y' keep it because get_option() returns the persisted
			// value, not the default. Fresh installs and any user who
			// never visited Settings → General pick up `d/m/Y` now.
			'date_format'                       => 'd/m/Y',
			'date_format_custom'                => '',
			// New in #244 — time-of-day formatting + per-context PDF
			// overrides. Empty `_pdf` values inherit the base format.
			// `*_custom` companions hold the user-typed format when
			// `date_format_pdf` / `time_format_pdf` equals 'custom'
			// (#248, same idiom as date_format / date_format_custom).
			'time_format'                       => 'H:i',
			'time_format_custom'                => '',
			'date_format_pdf'                   => '',
			'date_format_pdf_custom'            => '',
			'time_format_pdf'                   => '',
			'time_format_pdf_custom'            => '',
			'public_csv_default_limit'          => 1,    // Default limit for public CSV downloads.
			'obsolete_shortcode_days'           => 90,   // Grace window (days) for obsolete shortcode cleanup.
			'url_cleanup_days'                  => 90,   // Grace window (days) for the short-URL never-clicked criterion.
			'url_cleanup_orphaned'              => 1,    // Short-URL cleanup: target post deleted.
			'url_cleanup_never_clicked'         => 0,   // Short-URL cleanup: never clicked + older than the grace window.
			'url_cleanup_trashed'               => 1,    // Short-URL cleanup: status = 'trashed'.
			'public_access_disable_days'        => 90, // Grace window (days) for disabling Public Operator Access on old forms.
			'code_editor_theme'                 => 'dark', // 'dark' | 'light' | 'auto' (auto follows dark_mode).
			// Window of the invitation's password-set link, in hours (#1212).
			// Clamped to 1..720 on read and on save by `PasswordInvite`.
			'invite_password_link_hours'        => 168,
			// Days the dashboard keeps an approved reregistration's banner after
			// the later of the campaign's end and the approval (#1887); 0 never
			// hides. Clamped to 0..365 by `ReregistrationBannerWindow`.
			'rereg_approved_banner_days'        => 30,
			// Captcha (#1053). `math` on upgrade: the arithmetic challenge is
			// the only one that runs without JavaScript and without a secure
			// context, so it is the choice that cannot lock anyone out of a
			// form they could use before. A NEW install is seeded instead
			// (Activator, #1758): ALTCHA only on HTTPS, math otherwise.
			'captcha_provider'                  => 'math', // 'math' | 'altcha' | 'both'.
			// Work factor for the ALTCHA proof of work — the upper bound of
			// the secret number the solver has to find, so expected work is
			// about half of it. Bounded by CaptchaSettings, not here.
			'captcha_altcha_complexity'         => 200000,
			'captcha_altcha_ttl'                => 600,  // Seconds a challenge stays valid.
			'captcha_altcha_type'               => 'checkbox', // 'checkbox' | 'switch'.
			'captcha_altcha_auto'               => 'off', // 'off' | 'onfocus' | 'onload' | 'onsubmit'.
			'captcha_altcha_hide_logo'          => 0,
			// Shown on upgrade; a new install starts with it hidden (#1758).
			'captcha_altcha_hide_footer'        => 0,
			// #1123. Read since the "Access granted" email was written, but
			// never written by anything, so `get_bool()` returned false on
			// every install and the email was unreachable. `0` keeps that
			// state as the *declared* one — the fix is the SMTP-tab toggle
			// that now writes the key, not a default that starts mailing
			// every existing install on upgrade.
			'notify_capability_grant'           => 0,
			// Keys read across the plugin with these fallbacks and declared
			// here so the list and the reads agree (#2338). Each value is the
			// one its read sites already use; declaring it changes nothing an
			// install sees.
			'activity_log_min_level'            => 'debug',
			'audience_csv_create_users_default' => 1,
			// Scheduling → Settings → Check-in: a terminal may read codes with
			// its own camera (#2747). Off: the wedge reader is recommended.
			'terminal_camera'                   => 0,
			// The same tab (#2748): terminal limits and how long a terminal
			// outlives its last event.
			'terminal_site_limit'               => 10,
			'terminal_event_limit'              => 3,
			'terminal_auto_end_hours'           => 2,
			'terminal_location_max_days'        => 28,
			// The check-in paths a new event starts with; each event keeps
			// its own switches afterwards.
			'checkin_path_qr'                   => 1,
			'checkin_path_terminal'             => 1,
			'csv_download_page_url'             => '',
			'dangerzone_reset_counter_default'  => 1,
			'dark_mode'                         => 'off',
			'delete_data_on_uninstall'          => 0,
			'disable_all_emails'                => 0,
			// On by default, on fresh installs and on upgrade (#2340).
			'enable_activity_log'               => 1,
			'logo_gov'                          => '',
			'logo_org'                          => '',
			'main_address'                      => '',
			'public_csv_sync_max_rows'          => 2000,
			'url_shortener_auto_create'         => 1,
			'url_shortener_code_length'         => 6,
			'url_shortener_enabled'             => 1,
			// Debug::is_enabled() reads each area as on only when it holds 1.
			'debug_activity_log'                => 0,
			'debug_admin'                       => 0,
			'debug_audience'                    => 0,
			'debug_browser_env'                 => 0,
			'debug_email_handler'               => 0,
			'debug_encryption'                  => 0,
			'debug_form_processor'              => 0,
			'debug_frontend'                    => 0,
			'debug_geofence'                    => 0,
			'debug_migrations'                  => 0,
			'debug_pdf_generator'               => 0,
			'debug_qrcode'                      => 0,
			'debug_rest_api'                    => 0,
			'debug_self_scheduling'             => 0,
			'debug_user_manager'                => 0,
		);
	}

	/**
	 * Get option value
	 *
	 * @param string $key Option key.
	 * @return mixed Option value (string|int|array|bool|'')
	 */
	public function get_option( string $key ) {
		$settings = get_option( 'ffc_settings', array() );
		$defaults = $this->get_default_settings();

		if ( isset( $settings[ $key ] ) ) {
			return $settings[ $key ];
		}

		if ( isset( $defaults[ $key ] ) ) {
			return $defaults[ $key ];
		}

		return '';
	}

	/**
	 * Handle settings form submission
	 */
	public function handle_settings_submission(): void {
		$this->action_handler->handle_settings_submission();
	}

	/**
	 * Handle QR Code cache clearing
	 */
	public function handle_clear_qr_cache(): void {
		$this->action_handler->handle_clear_qr_cache();
	}

	/**
	 * Save the Scheduled Tasks run times (#2338).
	 */
	public function handle_cron_times_save(): void {
		$this->action_handler->handle_cron_times_save();
	}

	/**
	 * Handle the "Send a test email" action (Settings → SMTP).
	 */
	public function handle_send_test_email(): void {
		$this->action_handler->handle_send_test_email();
	}

	/**
	 * Resolve the display-time page state for {@see display_settings_page()}.
	 *
	 * Pure LOGIC pass — no markup. Reads the display-only URL parameters and
	 * the current user's capability to decide which tab is active and whether
	 * the page is editable. The message notices stay in the render method (they
	 * echo at order-dependent positions) and are emitted via dedicated helpers.
	 *
	 * @return array{active_tab: string, can_edit: bool} Resolved page state.
	 */
	private function resolve_page_state(): array {
		$visible_tabs = $this->visible_tabs();
		$active_tab   = $this->resolve_active_tab( $visible_tabs );

		// 3-state Settings, now PER TAB: saving requires the active tab's manage
		// cap (default `ffc_manage_settings`). For a view-only user the tab body
		// is wrapped in a disabled <fieldset> so the page is a *real* read-only
		// surface. A tab with its own tier (e.g. the Activity Log) overrides the
		// manage cap so the settings lock never disables its legitimate actions.
		$can_edit = false;
		if ( isset( $visible_tabs[ $active_tab ] ) ) {
			$can_edit = \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or(
				$this->tab_manage_cap( $visible_tabs[ $active_tab ] )
			);
		}

		return array(
			'active_tab' => $active_tab,
			'can_edit'   => $can_edit,
		);
	}

	/**
	 * The subset of loaded tabs the current user is allowed to view. A tab is
	 * visible when the user holds its view cap OR its manage cap (manage implies
	 * view in the 3-state model), or is a full WP admin. Tabs are duck-typed —
	 * third-party tabs added via the filter need not extend SettingsTab — so the
	 * cap getters fall back to the page-wide defaults when absent.
	 *
	 * @return array<string, \FreeFormCertificate\Settings\SettingsTab>
	 */
	private function visible_tabs(): array {
		return array_filter(
			$this->tabs,
			function ( $tab, $tab_id ): bool {
				// A tab of a module switched off is hidden (#2338): its screens
				// are gone, so its settings and links lead nowhere.
				if ( isset( self::TAB_MODULES[ $tab_id ] ) && ! \FreeFormCertificate\Settings\SettingsReader::module_enabled( self::TAB_MODULES[ $tab_id ] ) ) {
					return false;
				}
				return \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( $this->tab_view_cap( $tab ) )
					|| \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( $this->tab_manage_cap( $tab ) );
			},
			ARRAY_FILTER_USE_BOTH
		);
	}

	/**
	 * Record which tab this request shows, for the tabs' enqueue gates.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public function record_active_tab( string $hook ): void {
		if ( \FreeFormCertificate\Settings\SettingsTab::SETTINGS_PAGE_HOOK !== $hook ) {
			return;
		}
		\FreeFormCertificate\Settings\SettingsTab::set_resolved_active_tab( $this->resolve_active_tab( $this->visible_tabs() ) );
	}

	/**
	 * Resolve the active tab id to one the user can actually see: the requested
	 * `?tab=` when visible, otherwise the first visible tab.
	 *
	 * @param array<string, \FreeFormCertificate\Settings\SettingsTab> $visible_tabs Tabs the user can view.
	 * @return string
	 */
	private function resolve_active_tab( array $visible_tabs ): string {
		$requested = RequestInput::get_get_key( 'tab' );
		$requested = self::RENAMED_TABS[ $requested ] ?? $requested;
		if ( '' !== $requested && isset( $visible_tabs[ $requested ] ) ) {
			return $requested;
		}
		if ( ! empty( $visible_tabs ) ) {
			reset( $visible_tabs );
			return (string) key( $visible_tabs );
		}
		return '';
	}

	/**
	 * View cap for a (possibly duck-typed) tab, defaulting to the page-wide cap.
	 *
	 * @param object $tab Tab instance.
	 * @return string
	 */
	private function tab_view_cap( $tab ): string {
		return method_exists( $tab, 'get_view_cap' ) ? (string) $tab->get_view_cap() : 'ffc_view_settings';
	}

	/**
	 * Manage cap for a (possibly duck-typed) tab, defaulting to the page-wide cap.
	 *
	 * @param object $tab Tab instance.
	 * @return string
	 */
	private function tab_manage_cap( $tab ): string {
		return method_exists( $tab, 'get_manage_cap' ) ? (string) $tab->get_manage_cap() : 'ffc_manage_settings';
	}

	/**
	 * What a (possibly duck-typed) tab prints in the side column (#2486).
	 *
	 * A tab a plugin adds through `ffc_settings_tabs` need not
	 * extend SettingsTab, so one without `render_side()` leaves the column
	 * empty, as SettingsTab's own default does.
	 *
	 * @param object $tab Tab instance.
	 * @return string The widget markup, or '' when the tab has none.
	 */
	private function tab_side( $tab ): string {
		if ( ! method_exists( $tab, 'render_side' ) ) {
			return '';
		}
		ob_start();
		$tab->render_side();
		return trim( (string) ob_get_clean() );
	}

	/**
	 * Echo the QR-cache-cleared success notice when the `msg` URL parameter
	 * carries it. Split out of {@see display_settings_page()} so the render
	 * method reads as markup emission; emitted at the same position as before.
	 *
	 * @return void
	 */
	private function render_qr_cache_message(): void {
		if ( RequestInput::has_get( 'msg' ) ) {
			$msg = RequestInput::get_get_key( 'msg' );

			if ( 'qr_cache_cleared' === $msg ) {
				$cleared = RequestInput::get_get_int( 'cleared' );
				\FreeFormCertificate\Core\AdminNotice::render(
					'success',
					esc_html(
						sprintf(
							/* translators: %d: number of QR codes cleared */
							__( '%d QR Code(s) cleared from cache successfully.', 'ffcertificate' ),
							$cleared
						)
					)
				);
			}
		}
	}

	/**
	 * Echo the page-cache purge success notice when the `msg`
	 * URL parameter carries it. Split out of {@see display_settings_page()}
	 * so the render method reads as markup emission; emitted at the same
	 * position as before.
	 *
	 * @return void
	 */
	private function render_cache_messages(): void {
		if ( RequestInput::has_get( 'msg' ) ) {
			$msg = RequestInput::get_get_key( 'msg' );

			if ( 'cache_cleared' === $msg ) {
				\FreeFormCertificate\Core\AdminNotice::render(
					'success',
					esc_html__( 'Page caches purged.', 'ffcertificate' )
				);
			}
		}
	}

	/**
	 * Display settings page with modular tabs
	 */
	public function display_settings_page(): void {
		// Lazy-load tabs on first render (avoids translation calls before 'init' hook).
		if ( empty( $this->tabs ) ) {
			$this->load_tabs();
		}

		// Per-tab visibility: only the tabs the current user can view. The menu
		// cap already gates page entry, but a direct URL hit by someone with no
		// viewable tab must land on an access notice, not an empty shell.
		$visible_tabs = $this->visible_tabs();
		if ( empty( $visible_tabs ) ) {
			echo '<div class="wrap ffc-admin-page ffc-page-settings">';
			\FreeFormCertificate\Core\AdminNotice::render(
				'error',
				esc_html__( 'You do not have permission to view any settings.', 'ffcertificate' )
			);
			echo '</div>';
			return;
		}

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- These are display-only URL parameters from redirects.
		// Handle messages.
		$this->render_qr_cache_message();

		// Resolve the active tab + capability state up front (pure logic).
		$page_state = $this->resolve_page_state();
		$active_tab = $page_state['active_tab'];

		$this->render_cache_messages();

		?>
		<div class="wrap ffc-admin-page ffc-page-settings ffc-settings-wrap">
			<span id="ffc-settings-top" aria-hidden="true"></span>
			<h1><?php echo esc_html( \FreeFormCertificate\Core\PluginAreas::label( 'settings' ) ); ?></h1>
			<?php \FreeFormCertificate\Core\AdminNotice::settings_errors( 'ffc_settings' ); ?>
			<?php \FreeFormCertificate\Core\AdminNotice::settings_errors( 'ffc_user_access_settings' ); ?>
			<?php
			$ffc_settings_can_edit = $page_state['can_edit'];
			if ( ! $ffc_settings_can_edit ) {
				\FreeFormCertificate\Core\AdminNotice::callout(
					'info',
					esc_html__( 'Read-only — you can view these settings but do not have permission to change them.', 'ffcertificate' )
				);
			}
			?>

			<?php
			// Display migration messages: stored on the server, named by the
			// URL (#2338), so a link cannot put its own words here.
			$ffc_migration_notice = SettingsNotice::take( 'migration' );
			if ( null !== $ffc_migration_notice ) {
				\FreeFormCertificate\Core\AdminNotice::render( $ffc_migration_notice['type'], esc_html( $ffc_migration_notice['message'] ) );
			}
			?>
			
			<div class="ffc-settings-tabs">
				<nav class="ffc-settings-tabs__nav" aria-label="<?php echo esc_attr( __( 'Sections', 'ffcertificate' ) ); ?>"><ul class="ffc-settings-tabs__list">
					<?php
					// Grouped nav (#951): tabs render under domain subheadings,
					// staying alphabetical within each group. Bucket the already
					// alphabetically-sorted visible tabs by their group; the
					// `external` group is the module-settings links.
					$ffc_groups  = self::nav_group_labels();
					$ffc_links   = $this->module_settings_links();
					$ffc_buckets = array();
					foreach ( $visible_tabs as $ffc_tid => $ffc_tobj ) {
						$ffc_g = $ffc_tobj->get_group();
						if ( ! isset( $ffc_groups[ $ffc_g ] ) || 'external' === $ffc_g ) {
							$ffc_g = 'tools'; // Unknown/reserved group → neutral bucket.
						}
						$ffc_buckets[ $ffc_g ][ $ffc_tid ] = $ffc_tobj;
					}

					// Explicit intra-group order (#976): a group may pin a leading
					// sequence of tabs (e.g. the email family SMTP → Email Model →
					// Email texts) that should read as a unit instead of the default
					// alphabetical order; tabs not named stay after them in their
					// alphabetical order.
					foreach ( self::nav_group_order() as $ffc_ordk => $ffc_seq ) {
						if ( empty( $ffc_buckets[ $ffc_ordk ] ) ) {
							continue;
						}
						$ffc_pinned = array();
						foreach ( $ffc_seq as $ffc_pid ) {
							if ( isset( $ffc_buckets[ $ffc_ordk ][ $ffc_pid ] ) ) {
								$ffc_pinned[ $ffc_pid ] = $ffc_buckets[ $ffc_ordk ][ $ffc_pid ];
								unset( $ffc_buckets[ $ffc_ordk ][ $ffc_pid ] );
							}
						}
						$ffc_buckets[ $ffc_ordk ] = $ffc_pinned + $ffc_buckets[ $ffc_ordk ];
					}

					foreach ( $ffc_groups as $ffc_gkey => $ffc_glabel ) :
						if ( 'external' === $ffc_gkey ) {
							if ( empty( $ffc_links ) ) {
								continue;
							}
							?>
							<li class="ffc-settings-tabs__group">
								<span class="ffc-settings-tabs__group-label"><?php echo esc_html( $ffc_glabel ); ?></span>
							</li>
							<?php
							$this->render_module_settings_links();
							continue;
						}
						if ( empty( $ffc_buckets[ $ffc_gkey ] ) ) {
							continue;
						}
						?>
						<li class="ffc-settings-tabs__group">
							<span class="ffc-settings-tabs__group-label"><?php echo esc_html( $ffc_glabel ); ?></span>
						</li>
						<?php foreach ( $ffc_buckets[ $ffc_gkey ] as $tab_id => $tab_obj ) : ?>
							<?php $is_active = ( $active_tab === $tab_id ); ?>
							<li class="ffc-settings-tabs__nav-item">
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=ffc-settings&tab=' . $tab_id ) ); ?>"
									id="ffc-settings-tabnav-<?php echo esc_attr( $tab_id ); ?>"
									class="ffc-settings-tabs__tab<?php echo $is_active ? ' is-active' : ''; ?>"
									<?php echo $is_active ? 'aria-current="page"' : ''; ?>>
									<span class="ffc-settings-tabs__icon <?php echo esc_attr( $tab_obj->get_icon() ); ?>" aria-hidden="true"></span>
									<span class="ffc-settings-tabs__label"><?php echo esc_html( $tab_obj->get_title() ); ?></span>
								</a>
							</li>
						<?php endforeach; ?>
					<?php endforeach; ?>
				</ul></nav>

				<div id="ffc-settings-tabpanel-<?php echo esc_attr( $active_tab ); ?>" class="ffc-settings-tabs__panel">
					<div class="ffc-settings-tabs__body">
					<div class="ffc-settings-tabs__main">
					<?php
					// A disabled <fieldset> natively disables every descendant form
					// control (inputs, selects, textareas, submit + action buttons)
					// across whichever tab is active, so read-only is enforced for
					// all tabs without touching each tab's own template. The save
					// handlers + AJAX endpoints already gate on `ffc_manage_settings`
					// server-side; this just stops the UI from looking editable.
					if ( ! $ffc_settings_can_edit ) {
						echo '<fieldset disabled class="ffc-readonly-lock">';
					}
					// $active_tab is resolved to a visible tab above (the set is
					// guaranteed non-empty by the early-return at the top), so it is
					// always a key of $visible_tabs; the isset() is defensive.
					if ( isset( $visible_tabs[ $active_tab ] ) ) {
						if ( $ffc_settings_can_edit ) {
							$visible_tabs[ $active_tab ]->render();
						} else {
							// A disabled fieldset leaves a link button live:
							// the lock takes its href away too (#2338).
							ob_start();
							$visible_tabs[ $active_tab ]->render();
							// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The tab's own output, escaped by its template; lock_link_buttons() only removes an href and adds two attributes.
							echo self::lock_link_buttons( (string) ob_get_clean() );
						}
					}
					if ( ! $ffc_settings_can_edit ) {
						echo '</fieldset>';
					}
					// A tab may print a part the lock must not disable: an
					// action its own capability allows to a user who cannot
					// save the tab (the Email Model's test send, #1860).
					if ( isset( $visible_tabs[ $active_tab ] ) && method_exists( $visible_tabs[ $active_tab ], 'render_unlocked' ) ) {
						$visible_tabs[ $active_tab ]->render_unlocked();
					}
					?>
					</div>
					<?php
					// The side column is reserved on every tab (#2486); a tab
					// with a widget prints it there. Outside the read-only
					// lock: a widget shows, it does not save.
					$ffc_side = isset( $visible_tabs[ $active_tab ] ) ? $this->tab_side( $visible_tabs[ $active_tab ] ) : '';
					if ( '' !== $ffc_side ) {
						// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The tab's own output, escaped by its template.
						echo '<aside class="ffc-settings-tabs__side">' . $ffc_side . '</aside>';
					}
					?>
					</div>
				</div>
			</div>
		</div>
		<?php
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Ordered Settings-nav groups: group key => translated label.
	 *
	 * The nav renders tabs under these domain subheadings (tabs stay
	 * alphabetical WITHIN a group; each tab picks its group via
	 * {@see \FreeFormCertificate\Settings\SettingsTab::get_group()}). The order
	 * of this map IS the display order. The `external` key is reserved for the
	 * module-settings links (Scheduling / Recruitment) that leave this page —
	 * no tab uses it — and its heading is suppressed when no link is visible.
	 *
	 * @return array<string, string>
	 */
	public static function nav_group_labels(): array {
		return array(
			'general'       => __( 'General', 'ffcertificate' ),
			'content'       => __( 'Content', 'ffcertificate' ),
			'communication' => __( 'Communication', 'ffcertificate' ),
			'security'      => __( 'Security & Access', 'ffcertificate' ),
			'tools'         => __( 'Tools', 'ffcertificate' ),
			'external'      => __( 'Go to', 'ffcertificate' ),
			'system'        => __( 'System', 'ffcertificate' ),
		);
	}

	/**
	 * Per-group explicit tab order (#976). Most groups sort alphabetically by
	 * translated title ({@see \FreeFormCertificate\Core\LabelSorter}); a group
	 * listed here pins a *leading* sequence of tab ids that should read as a
	 * deliberate unit, with any unnamed tabs following in alphabetical order.
	 *
	 * The email family (SMTP transport → Email Model chrome → Email texts bodies)
	 * is a workflow, not an alphabetical list, so it is pinned in that order.
	 *
	 * @return array<string, array<int, string>> Group key => ordered tab ids.
	 */
	public static function nav_group_order(): array {
		return array(
			'communication' => array( 'smtp', 'email_model', 'email_texts' ),
		);
	}

	/**
	 * Build the module-settings links the current user may open. Split from the
	 * renderer so the grouped nav can gate the "Go to" group heading on whether
	 * any link exists (the heading is suppressed when the list is empty).
	 *
	 * @return array<int, array{url:string, icon:string, label:string, title:string}>
	 */
	protected function module_settings_links(): array {
		$links = array();

		// A link to a module switched off would open a screen that is gone
		// (#2338).
		$scheduling_on = \FreeFormCertificate\Settings\SettingsReader::module_enabled( 'self_scheduling' )
			|| \FreeFormCertificate\Settings\SettingsReader::module_enabled( 'audiences' );

		if ( $scheduling_on && \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_view_audiences' ) ) {
			$links[] = array(
				'url'   => admin_url( 'admin.php?page=ffc-scheduling-settings' ),
				'icon'  => 'ffc-icon-calendar',
				'label' => __( 'Scheduling', 'ffcertificate' ),
				'title' => __( 'Global holidays and Personal / Audience Calendars visibility.', 'ffcertificate' ),
			);
		}

		if ( \FreeFormCertificate\Settings\SettingsReader::module_enabled( 'recruitment' ) && \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_view_recruitment_settings' ) ) {
			$links[] = array(
				'url'   => admin_url( 'admin.php?page=ffc-recruitment&tab=settings' ),
				'icon'  => 'ffc-icon-users',
				'label' => __( 'Recruitment', 'ffcertificate' ),
				'title' => __( 'Convocation email, public listing tuning and status colors.', 'ffcertificate' ),
			);
		}

		return $links;
	}

	/**
	 * Render the module-settings links as items of the settings nav.
	 *
	 * A few modules keep their own settings next to the module rather than on
	 * this page (rpgmem/ffcertificate#711 — discoverability). Each link is
	 * gated by that module's own view cap so a user only sees links they can
	 * actually open, and navigates away from this page — hence a plain link
	 * with an external-link marker beside it.
	 *
	 * @return void
	 */
	protected function render_module_settings_links(): void {
		foreach ( $this->module_settings_links() as $link ) :
			?>
			<li class="ffc-settings-tabs__nav-item">
				<a href="<?php echo esc_url( $link['url'] ); ?>"
					class="ffc-settings-tabs__tab ffc-settings-tabs__tab--module"
					title="<?php echo esc_attr( $link['title'] ); ?>">
					<span class="ffc-settings-tabs__icon <?php echo esc_attr( $link['icon'] ); ?>" aria-hidden="true"></span>
					<span class="ffc-settings-tabs__label"><?php echo esc_html( $link['label'] ); ?></span>
					<span class="ffc-settings-tabs__external ffc-icon-external" aria-hidden="true"></span>
					<span class="screen-reader-text"><?php echo esc_html( $link['title'] ); ?></span>
				</a>
			</li>
			<?php
		endforeach;
	}

	/**
	 * Handle migration execution from settings page
	 */
	public function handle_migration_execution(): void {
		$this->action_handler->handle_migration_execution();
	}

	/**
	 * Send a migration's walk back to the start, on request.
	 *
	 * Wired on `admin_init` beside its sibling and delegating the same way;
	 * the gate and the nonce live in the handler.
	 *
	 * @since 6.33.0
	 * @return void
	 */
	public function handle_migration_rearm(): void {
		$this->action_handler->handle_migration_rearm();
	}

	/**
	 * Handle obsolete shortcode cleanup actions (preview / apply / save_days).
	 *
	 * Wired into `admin_init`. Reacts to `ffc_obsolete_cleanup=<mode>` coming
	 * either from GET (preview/apply links) or POST (save_days form submission).
	 * Each mode has its own nonce key (`ffc_obsolete_cleanup_<mode>`) and all
	 * modes require `manage_options`.
	 *
	 * Flow:
	 *  - `save_days`  → persist the grace window in `ffc_settings`.
	 *  - `preview`    → run `ObsoleteShortcodeCleaner::run()` in dry-run,
	 *                   store the report + a "preview OK" flag in transients
	 *                   so the UI can unlock the apply button.
	 *  - `apply`      → refuse unless a recent preview exists, then run the
	 *                   destructive pass and store the report.
	 *
	 * @since 5.1.0
	 */
	public function handle_obsolete_shortcode_cleanup(): void {
		$this->action_handler->handle_obsolete_shortcode_cleanup();
	}

	/**
	 * Handle the Short URL Cleanup maintenance action (Settings → Data Migrations).
	 *
	 * Two modes, each with its own nonce key (`ffc_url_cleanup_<mode>`), all
	 * requiring `ffc_manage_settings_dangerzone`:
	 *  - `preview` (POST): persist the chosen criteria + grace window into
	 *    `ffc_settings`, then run the {@see UrlShortenerCleaner} in dry-run and
	 *    store the report + a "preview OK" flag so the apply button unlocks.
	 *  - `apply`   (GET) : refuse unless a recent preview exists, then run the
	 *    destructive pass using the persisted options.
	 *
	 * @since 6.8.0
	 */
	public function handle_url_shortener_cleanup(): void {
		$this->action_handler->handle_url_shortener_cleanup();
	}

	/**
	 * Handle the "Disable Public Operator Access on old forms" maintenance
	 * action (Settings → Data Migrations).
	 *
	 * Two modes, each with its own nonce key (`ffc_pubaccess_<mode>`), all
	 * requiring `ffc_manage_settings_dangerzone`:
	 *  - `preview` (POST): persist the grace window into `ffc_settings`, then
	 *    run the {@see PublicOperatorAccessDisabler} in dry-run and store the
	 *    report + a "preview OK" flag so the apply button unlocks.
	 *  - `apply`   (GET) : refuse unless a recent preview exists, then run the
	 *    destructive pass using the persisted grace window.
	 *
	 * @since 6.8.0
	 */
	public function handle_public_access_disabler(): void {
		$this->action_handler->handle_public_access_disabler();
	}

	/**
	 * Handle the Submission ↔ user link audit (Settings → Data Migrations).
	 *
	 * Report-only: a single `scan` mode (nonce `ffc_submission_audit_scan`,
	 * `ffc_manage_settings`) runs the read-only {@see SubmissionLinkAuditor}
	 * and stores the report in a transient. Nothing is mutated.
	 *
	 * @since 6.8.0
	 */
	public function handle_submission_link_audit(): void {
		$this->action_handler->handle_submission_link_audit();
	}

	/**
	 * Handle cache actions.
	 */
	public function handle_cache_actions(): void {
		$this->action_handler->handle_cache_actions();
	}

	/**
	 * Link buttons in read-only markup, made inert (#2338).
	 *
	 * A disabled `<fieldset>` disables every form control under it and no
	 * link, so a view-only user could still follow Clear QR cache or Run
	 * Migration. Each `ffc-btn` link loses its href and takes the family's
	 * disabled state, which works without JavaScript.
	 *
	 * @param string $html Rendered tab.
	 * @return string
	 */
	public static function lock_link_buttons( string $html ): string {
		$locked = preg_replace_callback(
			'/<a\b([^>]*\bclass="[^"]*\bffc-btn\b[^"]*"[^>]*)>/i',
			static function ( array $m ): string {
				$attrs = (string) preg_replace( '/\shref=("[^"]*"|\'[^\']*\')/i', '', $m[1] );
				$attrs = (string) preg_replace( '/\s(aria-disabled|tabindex)=("[^"]*"|\'[^\']*\')/i', '', $attrs );
				return '<a' . $attrs . ' aria-disabled="true" tabindex="-1">';
			},
			$html
		);
		return is_string( $locked ) ? $locked : $html;
	}
}
