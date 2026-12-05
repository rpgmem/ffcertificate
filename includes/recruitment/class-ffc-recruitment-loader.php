<?php
/**
 * Recruitment Loader
 *
 * Boot orchestrator for the recruitment module. Hooks `rest_api_init` to
 * register the REST controller (sprint 9.1). Future sprints extend this
 * loader: 9.2 wires the Settings tab, 11 registers the public shortcode,
 * 12 hooks the admin pages.
 *
 * The recruitment activator (sprint 1.1) and the cap/role registration
 * (sprint 3) run on plugin activation only — they don't need to live
 * here.
 *
 * @package FreeFormCertificate\Recruitment
 * @since   6.0.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Recruitment;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Recruitment module loader.
 *
 * Registers WP hooks. Each hook is justified inline:
 *
 *   - `rest_api_init` (priority 10) — canonical hook for REST registration.
 *     Default priority because no ordering constraint vs other plugins.
 */
final class RecruitmentLoader {

	/**
	 * The namespace the module's routes had before 7.0.0 (#2994).
	 */
	public const LEGACY_REST_NAMESPACE = 'ffcertificate/v1';

	/**
	 * Boot the module.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ), 10 );
		add_action( 'admin_init', array( $this, 'register_settings' ), 10 );
		add_action( 'init', array( $this, 'register_shortcode' ), 10 );
		add_action( 'init', array( $this, 'register_dashboard_section' ), 10 );
		// Added here, not on `init`, so the filter is in place before any
		// screen asks the dashboard for its tabs, the app's included (#3029).
		// Priority 10: it is the only callback, so nothing to order against.
		add_filter( \FreeFormCertificate\Shortcodes\DashboardShortcode::RECRUITMENT_SECTION_FILTER, array( RecruitmentDashboardSection::class, 'dashboard_html' ), 10, 2 );
		add_action( 'admin_menu', array( $this, 'register_admin_menu' ), 10 );
		RecruitmentAccountLinker::register();
		// The next call on the app's Home (#3160); Site PWA's filter, so
		// nothing runs without it.
		RecruitmentAppHome::init();
		RecruitmentCallMailQueue::register();
		RecruitmentAdminAssetsManager::register();
		RecruitmentNoticeEditPage::register();
		RecruitmentCandidateEditPage::register();
		RecruitmentReasonEditPage::register();
		RecruitmentAdjutancyEditPage::register();

		// Record autosave for the notice and reason edit screens (#1757).
		if ( is_admin() ) {
			RecruitmentRecordAutosave::register();
			// The definitive list and calls CSV (#2245). `is_admin()` holds on
			// admin-ajax, where the batched export runs.
			\FreeFormCertificate\Core\SourceRegistry::register(
				RecruitmentExportSource::TYPE,
				static fn(): RecruitmentExportSource => new RecruitmentExportSource()
			);
		}

		// NOTE: schema creation/migration (`RecruitmentActivator::create_tables`
		// / `maybe_migrate`) and the recruitment-manager role registration are
		// orchestrator-level lifecycle, NOT module bootstrap — they moved to
		// `Loader::init_plugin()` / `Loader::register_ffc_roles_safe()` so the
		// Modules-tab toggle can skip this feature bootstrap without dropping the
		// recruitment tables or role (they must survive a disabled module).
	}

	/**
	 * Instantiate and register REST routes.
	 *
	 * After sprint S2 of #141, the original god-object
	 * `RecruitmentRestController` was split into four domain controllers
	 * sharing a common `RecruitmentRestSupportTrait` trait. Each controller
	 * owns the `register_rest_route(...)` calls for its slice; the union
	 * across the four is identical to the pre-split route set.
	 *
	 * The module lived under `ffcertificate/v1` until 7.0.0 and now lives
	 * under `ffc/v1`, beside every other route of the plugin (#2994). The
	 * old namespace answers the same routes until the removal release, so an
	 * integration calling it keeps working while it moves.
	 *
	 * @removal 7.2.0
	 *
	 * @return void
	 */
	public function register_rest_routes(): void {
		$notices         = new RecruitmentNoticesRestController();
		$classifications = new RecruitmentClassificationsRestController();
		$adjutancies     = new RecruitmentAdjutanciesRestController();
		$candidates      = new RecruitmentCandidatesRestController();

		foreach ( array( RecruitmentNoticesRestController::NAMESPACE, self::LEGACY_REST_NAMESPACE ) as $ns ) {
			$notices->register_routes( $ns );
			$classifications->register_routes( $ns );
			$adjutancies->register_routes( $ns );
			$candidates->register_routes( $ns );
		}
	}

	/**
	 * Register the recruitment settings option with the WP Settings API.
	 *
	 * @return void
	 */
	public function register_settings(): void {
		RecruitmentSettings::register();
	}

	/**
	 * Register the public shortcode `[ffc_recruitment_queue]`.
	 *
	 * @return void
	 */
	public function register_shortcode(): void {
		RecruitmentPublicShortcode::register();
	}

	/**
	 * Register the candidate-self dashboard section shortcode
	 * `[ffc_recruitment_my_calls]`. Meant to live on the user-dashboard
	 * page alongside `[ffc_user_dashboard]`.
	 *
	 * @return void
	 */
	public function register_dashboard_section(): void {
		RecruitmentDashboardSection::register();
	}

	/**
	 * Register the wp-admin "Recrutamento" submenu page.
	 *
	 * @return void
	 */
	public function register_admin_menu(): void {
		RecruitmentAdminPage::register_menu();
	}
}
