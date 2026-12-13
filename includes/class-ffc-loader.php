<?php
/**
 * Loader v3.0.0
 * Fixed textdomain loading + REST API integration
 *
 * @package FreeFormCertificate
 * @version 4.0.0 - Removed alias usage
 * @version 3.3.0 - Added strict types and type hints
 * @version 3.2.0 - Migrated to namespace - Removed require_once (autoloader handles)
 */

declare(strict_types=1);

namespace FreeFormCertificate;

use FreeFormCertificate\Submissions\SubmissionHandler;
use FreeFormCertificate\Integrations\EmailHandler;
use FreeFormCertificate\Admin\AdminLoader;
use FreeFormCertificate\Admin\CPT;
use FreeFormCertificate\Frontend\Frontend;
use FreeFormCertificate\API\RestController;
use FreeFormCertificate\Shortcodes\DashboardShortcode;
use FreeFormCertificate\UserDashboard\AccessControl;
use FreeFormCertificate\UserDashboard\IdentifierLogin;
use FreeFormCertificate\UserDashboard\UserCleanup;
use FreeFormCertificate\SelfScheduling\SelfSchedulingLoader;
use FreeFormCertificate\Audience\AudienceLoader;
use FreeFormCertificate\Privacy\PrivacyHandler;
use FreeFormCertificate\Core\ActivityLogSubscriber;
use FreeFormCertificate\Reregistration\ReregistrationLoader;
use FreeFormCertificate\Reregistration\ReregistrationRepository;
use FreeFormCertificate\Reregistration\ReregistrationEmailHandler;
use FreeFormCertificate\Reregistration\ReregistrationSubmissionWriter;
use FreeFormCertificate\UrlShortener\UrlShortenerActivator;
use FreeFormCertificate\UrlShortener\UrlShortenerLoader;
use FreeFormCertificate\Core\SettingsReader;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loader for plugin module.
 */
class Loader {

	/**
	 * Submission handler.
	 *
	 * @var \FreeFormCertificate\Submissions\SubmissionHandler
	 */
	protected $submission_handler;
	/**
	 * Email handler.
	 *
	 * @var \FreeFormCertificate\Integrations\EmailHandler
	 */
	protected $email_handler;
	/**
	 * Admin module loader.
	 *
	 * @var \FreeFormCertificate\Admin\AdminLoader|null
	 */
	protected $admin_loader;
	/**
	 * Cpt.
	 *
	 * @var \FreeFormCertificate\Admin\CPT
	 */
	protected $cpt;
	/**
	 * Frontend.
	 *
	 * @var \FreeFormCertificate\Frontend\Frontend
	 */
	protected $frontend;
	/**
	 * Self-Scheduling module loader.
	 *
	 * @var \FreeFormCertificate\SelfScheduling\SelfSchedulingLoader|null
	 */
	protected $self_scheduling_loader;
	/**
	 * Audience loader.
	 *
	 * @var \FreeFormCertificate\Audience\AudienceLoader
	 */
	protected $audience_loader;

	/**
	 * Options read on every request that are not autoloaded, or do not exist
	 * until something writes them (#3129). Read together at `plugins_loaded`,
	 * one query instead of one each: WordPress keeps an option's absence for
	 * the request only, so an absent option cost a query on every request.
	 * The presence keys stay out: they are key material, and only the app's
	 * home reads them.
	 *
	 * @var list<string>
	 */
	private const PRIMED_OPTIONS = array(
		\FreeFormCertificate\UserDashboard\RoleRegistrar::OVERRIDES_OPTION,
		'ffc_user_access_settings',
		\FreeFormCertificate\Frontend\EventSignUpPage::OPTION,
		\FreeFormCertificate\Reregistration\CustomFieldAnswerMerge::MAP_OPTION,
	);

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'plugins_loaded', array( $this, 'init_plugin' ), 10 );
		// The shared scripts, registered on the front end and on every admin
		// request so an enqueue anywhere can name the handle (#1924).
		\FreeFormCertificate\Core\AssetRegistry::init();
		// Push notifications to the installed app, declared to Site PWA and
		// sent beside the e-mails; nothing happens without it (#3093).
		\FreeFormCertificate\Core\AppPush::init();
		// Development installs (SCRIPT_DEBUG) version assets by file time, so
		// a merge reaches the browser without a release bump.
		\FreeFormCertificate\Core\AssetHelper::register_dev_cache_busting();

		// The administrator's public design, printed after `ffc-common` on
		// public pages (Settings → Public Design).
		\FreeFormCertificate\Core\PublicDesign::init();
		// The page each form or calendar is embedded on, kept as pages are
		// saved, so the CSV screen does not search post content (#2341).
		\FreeFormCertificate\Core\ShortcodePage::init();
		$this->define_activation_hooks();
	}

	/**
	 * Initialize plugin.
	 */
	public function init_plugin(): void {
		wp_prime_option_caches( self::PRIMED_OPTIONS );

		// Core schema an in-place update never received from activate(): the
		// submissions table, its UNIQUE auth_code, composite indexes and the
		// user foreign keys (#2343). Once per FFC_VERSION.
		\FreeFormCertificate\Activator::maybe_upgrade_schema();

		// Ensure submissions table schema is current (runs add_columns on version change).
		\FreeFormCertificate\Activator::maybe_add_columns();

		// 6.5.0: idx_created on candidate / notice / reregistration_submissions
		// for ORDER BY created_at queries (issue #144 S1). Idempotent — gated
		// on FFC_VERSION so the ALTER TABLE runs once per release.
		\FreeFormCertificate\Activator::maybe_add_perf_indexes();

		// 6.6.0: `submission_date` DATETIME → unix UTC BIGINT (#249 sub-escopo a).
		// Idempotent — gated on a one-shot option flag.
		\FreeFormCertificate\Activator::maybe_migrate_submission_date_to_unix();

		// 6.6.0: `submitted_at` (ffc_reregistration_submissions) DATETIME → unix UTC
		// BIGINT NULL (#249 sub-escopo b). Idempotent — option-flag gated.
		\FreeFormCertificate\Activator::maybe_migrate_submitted_at_to_unix();

		// 6.6.0: sibling instant columns (#249 sub-escopo d) — consent_date,
		// edited_at, reviewed_at, cancelled_at × 2, approved_at, reminder_sent_at.
		// Idempotent — option-flag gated.
		\FreeFormCertificate\Activator::maybe_migrate_sibling_instants_to_unix();

		// Ensure rate-limit tables (incl. ffc_device_signals added in 6.3.0) exist
		// even after in-place plugin updates that bypass register_activation_hook.
		if ( class_exists( '\FreeFormCertificate\Security\RateLimitActivator' ) ) {
			\FreeFormCertificate\Security\RateLimitActivator::maybe_create_tables();
		}

		// Bulk-issue staging tables (#1945). Same heal-on-request pattern.
		\FreeFormCertificate\Submissions\BulkIssueActivator::maybe_create_tables();

		// Signed certificate records (#2639). Same heal-on-request pattern;
		// the signer listens on the submission save, update and delete hooks.
		\FreeFormCertificate\Submissions\CertificateSignatureActivator::maybe_create_table();
		\FreeFormCertificate\Submissions\CertificateSigner::init();

		// A certificate form as a terminal target (#2891): the readings
		// table heals on request, and the target is registered on every
		// request, REST included, because a terminal reads outside wp-admin.
		\FreeFormCertificate\Frontend\CertificateTerminalActivator::maybe_create_table();
		\FreeFormCertificate\Core\AttendanceTargetRegistry::register(
			\FreeFormCertificate\Frontend\CertificateFormTarget::TYPE,
			static fn(): \FreeFormCertificate\Frontend\CertificateFormTarget => new \FreeFormCertificate\Frontend\CertificateFormTarget()
		);
		// The link that completes a certificate a terminal could not issue.
		\FreeFormCertificate\Frontend\CertificateCompletionLink::register();
		// Says on a trashed or restored submission's log entry that a
		// terminal issued it, which is how an on-site sign-up is undone
		// (#2973). Default priority: nothing else adds to that context.
		add_filter( 'ffc_submission_log_context', array( \FreeFormCertificate\Frontend\CertificateTerminalReadingRepository::class, 'log_context' ), 10, 2 );

		// Ensure activity_log schema is healed. Installs created in a
		// pre-`action`-column plugin version skipped dbDelta on every
		// upgrade because create_table() used to early-return on
		// `table_exists`. Without this, PreflightStatsService queries
		// fail with `Unknown column 'action'`.
		if ( class_exists( '\FreeFormCertificate\Core\ActivityLog' ) ) {
			\FreeFormCertificate\Core\ActivityLog::maybe_create_table();
		}

		// In-place plugin updates (drop new files via `wp-admin/plugins.php`'s
		// "Update" button) DO NOT fire `register_activation_hook`. Re-register
		// the canonical FFC role + the 6.2.0 module-manager / recruitment-tier
		// roles so they survive upgrades that bumped the role catalog without
		// a full deactivate/reactivate cycle.
		//
		// Hooked on `init` priority 1 (NOT `plugins_loaded`) because
		// `register_role()` / `register_module_roles()` call `__()` for the
		// translated role labels, and WordPress 6.7+ emits a "translation
		// loading … too early" notice when text-domain translations are
		// resolved before `init` fires. Running at `init:1` is still very
		// early but after WP loads the textdomain.
		add_action( 'init', array( $this, 'register_ffc_roles_safe' ), 1 );

		// Keep `ffc_administrator` on every administrator, for users who do not
		// exist yet. The back-fill below is one-shot by design; this is the half
		// that stays true afterwards (#1302). Registered here rather than inside
		// `register_ffc_roles_safe()` because these are `add_action` calls with
		// no translated string, so they need no `init` deferral.
		if ( class_exists( '\FreeFormCertificate\UserDashboard\RoleRegistrar' ) ) {
			\FreeFormCertificate\UserDashboard\RoleRegistrar::init_admin_role_sync();
		}

		if ( class_exists( '\FreeFormCertificate\SelfScheduling\SelfSchedulingActivator' ) ) {
			\FreeFormCertificate\SelfScheduling\SelfSchedulingActivator::maybe_migrate();
		}
		if ( class_exists( '\FreeFormCertificate\Audience\AudienceActivator' ) ) {
			\FreeFormCertificate\Audience\AudienceActivator::maybe_migrate();
		}
		if ( class_exists( UrlShortenerActivator::class ) ) {
			UrlShortenerActivator::maybe_migrate();
		}

		// The two modules whose schema only ever existed after an ACTIVATION
		// (#1311). Plugin activation is not something an update or an rsync
		// deploy performs, so a table added to either one reached a fresh
		// install and nothing else -- which is how the reregistration CSV
		// import shipped with no tables on every upgraded install. Each method
		// is gated on `FFC_VERSION` and is a no-op once current; the
		// user-dashboard one heals SCHEMA only, for the reason written on it.
		if ( class_exists( '\FreeFormCertificate\Reregistration\ReregistrationActivator' ) ) {
			\FreeFormCertificate\Reregistration\ReregistrationActivator::maybe_migrate();
		}
		if ( class_exists( '\FreeFormCertificate\UserDashboard\UserDashboardActivator' ) ) {
			\FreeFormCertificate\UserDashboard\UserDashboardActivator::maybe_migrate();
		}

		// Recruitment schema — orchestrator-level lifecycle (relocated out of
		// RecruitmentLoader so the Modules-tab toggle can skip the recruitment
		// feature bootstrap without dropping its tables). create → migrate order;
		// runs regardless of the `recruitment` module toggle. The role
		// registration is relocated to register_ffc_roles_safe() (init:1).
		if ( class_exists( '\FreeFormCertificate\Recruitment\RecruitmentActivator' ) ) {
			\FreeFormCertificate\Recruitment\RecruitmentActivator::create_tables();
			\FreeFormCertificate\Recruitment\RecruitmentActivator::maybe_migrate();
		}

		// Date-messages schema (#1538) -- orchestrator lifecycle like the one
		// above: it runs whether or not the module is toggled on, so turning
		// it off never strands its tables.
		if ( class_exists( '\FreeFormCertificate\DateMessages\DateMessagesActivator' ) ) {
			\FreeFormCertificate\DateMessages\DateMessagesActivator::maybe_migrate();
		}

		// Recruitment adoption — orchestrator-level for the SAME reason as the
		// schema above. `UserCreator::link_orphaned_records_dual()` fires this
		// action whenever a person is resolved; the recruitment writer claims
		// their unlinked candidacies. It cannot live in `RecruitmentLoader`:
		// that loader is gated on the Modules-tab toggle, and an adoption a
		// toggle can skip leaves a candidacy orphaned with nothing to ever
		// claim it -- `UserCleanup` will still NULL the link on deletion
		// either way. Nor can `UserCreator` call the writer directly:
		// `Recruitment > UserDashboard` already exists, so that would close a
		// cycle (#1345).
		if ( class_exists( '\FreeFormCertificate\Recruitment\RecruitmentCandidateWriter' ) ) {
			add_action(
				'ffc_adopt_orphaned_identity_records',
				array( '\FreeFormCertificate\Recruitment\RecruitmentCandidateWriter', 'adopt_orphaned_identity_records' ),
				10,
				3
			);
		}

		// Certificate-capability repair -- orchestrator-level for the SAME
		// reason, one module further round. The backfill migration announces
		// `ffc_grant_certificate_capabilities` per account it repairs, and
		// `CapabilityManager` subscribes: naming it from `Migrations` would
		// add `Migrations > UserDashboard` while `UserDashboard > Migrations`
		// already exists, which is a cycle. Registered here rather than in a
		// module loader because the card is on the Migrations tab, which no
		// Modules-tab toggle gates -- a listener a toggle could skip would
		// leave the card counting accounts nothing ever repairs (#1345).
		if ( class_exists( '\FreeFormCertificate\UserDashboard\CapabilityManager' ) ) {
			add_action(
				'ffc_grant_certificate_capabilities',
				array( '\FreeFormCertificate\UserDashboard\CapabilityManager', 'grant_certificate_capabilities' ),
				10,
				1
			);
		}

		// Identity split -- the same shape, one module further round again.
		// `IdentitySplit` needs an account created WITHOUT resolving the
		// identifier first, because the identifier resolves to the account the
		// records are being taken off. `UserCreator` owns that exception, since
		// `IdentityConvergenceGuardTest` holds that a WordPress user is created
		// in one place; naming the class from `Maintenance` would add a
		// `Maintenance > UserDashboard` edge the module baseline does not carry
		// (#1386).
		if ( class_exists( '\FreeFormCertificate\UserDashboard\UserCreator' ) ) {
			add_filter(
				'ffc_create_identity_account',
				static function ( $created, $email ) {
					return null === $created
						? \FreeFormCertificate\UserDashboard\UserCreator::create_for_identity_split( (string) $email )
						: $created;
				},
				10,
				2
			);
		}

		// Orphan adoption -- the same inversion once more, and this time two
		// filters rather than one, because the screen has to say whether a
		// login was OPENED or merely matched. `get_or_create_user_dual()`
		// returns an id whichever of its three branches ran, so the question
		// is asked separately, before the call that would create (#1397).
		if ( class_exists( '\FreeFormCertificate\UserDashboard\UserCreator' ) ) {
			add_filter(
				'ffc_resolve_identity_account',
				static function ( $found, $cpf_hash, $rf_hash, $email ) {
					return $found > 0
						? $found
						// An empty hash is "not supplied", never a value to
						// match: `cpf_hash = ''` would find a row that stored
						// an empty string (#3243).
						: \FreeFormCertificate\UserDashboard\UserCreator::resolve_existing_user(
							'' === (string) $cpf_hash ? null : (string) $cpf_hash,
							'' === (string) $rf_hash ? null : (string) $rf_hash,
							(string) $email
						);
				},
				10,
				4
			);

			add_filter(
				'ffc_adopt_identity_account',
				static function ( $account, $cpf_hash, $rf_hash, $email ) {
					return null === $account
						? \FreeFormCertificate\UserDashboard\UserCreator::get_or_create_user_dual(
							(string) $cpf_hash,
							(string) $rf_hash,
							(string) $email
						)
						: $account;
				},
				10,
				4
			);
		}

		// The contract with other plugins (#3243): which account an
		// identifier belongs to, and the activity-log entries they write
		// under this plugin's audit. Registered after the resolver above,
		// which the lookup asks.
		\FreeFormCertificate\Core\IdentityContract::init();
		\FreeFormCertificate\Core\ExternalActivity::init();

		// Shared classes (needed in both admin and frontend contexts).
		$this->submission_handler = new SubmissionHandler();
		$this->email_handler      = new EmailHandler();

		// wp-cron schedules `ffc_process_submission_async` with an integer; the
		// listener rehydrates the submission and fires the eight-argument public
		// hook `EmailHandler` listens on (#1248). Called from here because this
		// is the single instance -- the reason is in the method itself.
		$this->submission_handler->register_async_pipeline();

		// Certificates module — the `ffc_form` CPT + public form rendering.
		// Toggleable via the Modules tab (default on). The certificate ADMIN
		// screens (Submissions, Dashboard) hang off the CPT menu, so they
		// self-hide when the CPT is gated; the always-on admin infrastructure
		// below (Settings, the AJAX endpoints, role editor) is unaffected —
		// keeping the Modules tab reachable to re-enable the module.
		$ffc_certificates_enabled = SettingsReader::module_enabled( 'certificates' );
		if ( $ffc_certificates_enabled ) {
			$this->cpt = new CPT();
			// Certificate-template pool (#865): the reusable-template CPT + a
			// non-destructive, versioned seed of the shipped defaults (admin
			// only — the pool is authored/consumed in wp-admin).
			new \FreeFormCertificate\Admin\CertTemplateCpt();
			// Appointment-receipt template resolution (#945): when a comprovante
			// PDF is generated (frontend/AJAX included), pick the admin-selected
			// pool template for the calendar's mode. Harmless when unconfigured
			// (falls back to the shipped default file).
			( new \FreeFormCertificate\Admin\CertTemplateReceiptResolver() )->register();
			// Record template resolution (#951 phase 2): the reregistration record
			// PDF (frontend verification + admin AJAX) picks the admin-selected
			// pool template. Harmless when unconfigured (falls back to the bundled
			// default file).
			( new \FreeFormCertificate\Admin\CertTemplateRecordResolver() )->register();
			if ( is_admin() ) {
				add_action( 'admin_init', array( \FreeFormCertificate\Admin\CertTemplateSeeder::class, 'maybe_seed' ) );
				// Management UI: list-table columns + visibility toggle (#865).
				new \FreeFormCertificate\Admin\CertTemplateAdminScreen();
				// Fields a template declares for the forms that reference it (#2581).
				new \FreeFormCertificate\Admin\CertTemplateFieldsMetabox();
				// Global per-mode appointment-receipt template selection (#945).
				new \FreeFormCertificate\Admin\CertTemplateReceiptSettings();
			}
		}

		// Admin-only classes skipped on frontend.
		if ( is_admin() ) {
			// Settings surface — a cross-cutting service (SMTP, cache,
			// migrations, Modules), NOT part of the Certificates module. Wired
			// here at the composition root, always on and decoupled from
			// AdminLoader, so the Modules tab can never disable the very screen
			// that hosts it out of reach.
			new \FreeFormCertificate\Admin\Settings( $this->submission_handler );

			// Admin module — single bootstrap entry point (#563 B3): wires
			// every admin-only Admin\… class behind one symbol instead of
			// newing-up ~20 classes here. Mirrors AudienceLoader/RecruitmentLoader.
			// Always on: it carries the settings-autosave endpoint, role editor
			// and menu-visibility infra; the certificate-specific screens inside
			// it self-hide without the CPT above.
			$this->admin_loader = new AdminLoader( $this->submission_handler );
			$this->admin_loader->init();
		}

		// Frontend certificate form rendering — gated with the Certificates module.
		if ( $ffc_certificates_enabled ) {
			$this->frontend = new Frontend( $this->submission_handler );
		}

		// Unified batched-CSV-export dispatcher (#772): one `type`-routed AJAX
		// trio (`ffc_export_start` / `_batch` / `_download`) for every export
		// source. Concrete sources register a factory in the admin / frontend
		// bootstraps; the dispatcher (Core) references none of them. Registered
		// unconditionally so both priv and nopriv admin-ajax requests reach it.
		( new \FreeFormCertificate\Core\BatchedExportDispatcher() )->register();

		// Self-hosted updater — teaches WordPress's plugin-update check to see
		// this plugin's GitHub Releases (#820). Always-on and NOT gated by
		// is_admin(): the update scan runs in cron, outside the admin context.
		\FreeFormCertificate\Integrations\GithubUpdater::init();

		// Screenshot viewer in that update's "View details" modal. Its hook
		// only fires in wp-admin, so it needs no is_admin() gate of its own.
		\FreeFormCertificate\Integrations\ScreenshotViewer::init();

		// Challenge endpoint for the ALTCHA strategy. Registered
		// unconditionally: the strategy can be switched at any moment, and a
		// handler that only exists while its provider is selected leaves the
		// widget on an already-rendered page fetching a 400.
		\FreeFormCertificate\Core\Captcha\AltchaChallengeEndpoint::init();

		DashboardShortcode::init();

		// The invitation's password-setting link (#1212). Registered
		// unconditionally, next to the dashboard that hosts it: the handler
		// serves a link that has already gone out by email, and turning the
		// reregistration module off after the send would leave those links at a
		// silent 400 instead of the screen explaining they expired.
		\FreeFormCertificate\Core\PasswordInvite::init();

		// Reregistration module — single bootstrap entry point (#563 B3).
		// Toggleable via the Modules tab (default on).
		if ( SettingsReader::module_enabled( 'reregistration' ) ) {
			( new ReregistrationLoader() )->init();
		}
		// UserDashboard has no module loader by design (#563 B3): these
		// init() calls are its only bootstrap wiring. Its larger
		// Root→UserDashboard surface is capability/role lifecycle
		// (register_ffc_roles_safe() / ensure_*_caps() below) — orchestrator
		// responsibility, not module bootstrap, so a loader would narrow
		// nothing. See CLAUDE.md "Module bootstrap (per-module loaders)".
		AccessControl::init();
		IdentifierLogin::init();
		UserCleanup::init();
		// WordPress's first / last name back into the plugin's full name.
		// Not behind is_admin(): wp_update_user() also runs from REST and
		// WP-CLI.
		\FreeFormCertificate\UserDashboard\NameSync::init();
		PrivacyHandler::init();
		// A signer whose account is deleted keeps a copy of name and RF
		// (#2582). Not behind is_admin(): accounts are deleted from REST and
		// WP-CLI too.
		\FreeFormCertificate\Core\CertificateSigners::register();

		// Client-IP resolution (#899 phase 2): feed ClientIpResolver's filters
		// from stored config, and keep Cloudflare's published CIDR list fresh.
		// Registered unconditionally — IP resolution and WP-Cron both run
		// outside is_admin(), so this must not sit behind an admin-only gate.
		\FreeFormCertificate\Settings\IpResolverSettingsBridge::init();
		// Counts the requests whose forwarded header the legacy strategy
		// trusted and the secure one would not (#2339), for IP Diagnostics.
		\FreeFormCertificate\Core\IpHeaderDivergence::init();

		// Saving a form purges the page caches that embed it. Wired here,
		// explicitly, rather than by an `add_action( 'init', … )` at the
		// bottom of the class file, which ran only when something happened to
		// load the class first (#1541). The daily warming is retired (#2241):
		// an event an install still carries is cleared on the next request.
		\FreeFormCertificate\Submissions\FormCache::register_hooks();
		\FreeFormCertificate\Submissions\FormCache::retire_warming_schedule();
		\FreeFormCertificate\Integrations\CloudflareCidrRefresh::init();
		// The address lookup by CEP (#2234): the form's AJAX action and the
		// Settings test. Registered whatever the toggle says, so the test
		// works before the lookup is turned on; the form action refuses
		// while it is off.
		\FreeFormCertificate\Integrations\CepLookupEndpoint::init();

		// #739 §3.2 read-only viewer gate: forms/calendars list-read primitives
		// map to the view caps, so this forces the per-post write meta-caps back
		// to the manage cap (viewing must never imply editing). Permanent.
		\FreeFormCertificate\Admin\CptCapPolicy::init();

		// Self-Scheduling module — single bootstrap entry point (#563 B3).
		// Toggleable via the Modules tab (default on).
		if ( SettingsReader::module_enabled( 'self_scheduling' ) ) {
			$this->self_scheduling_loader = new SelfSchedulingLoader();
			$this->self_scheduling_loader->init();
		}

		// Audiences / Scheduling module — toggleable via the Modules tab (default on).
		if ( SettingsReader::module_enabled( 'audiences' ) ) {
			$this->audience_loader = AudienceLoader::get_instance();
			$this->audience_loader->init();
		}

		// URL Shortener module (v5.1.0) — toggleable via the Modules tab (default
		// on). The loader also self-gates on the same `url_shortener_enabled`
		// slot (UrlShortenerService::is_enabled()); the outer guard keeps every
		// module visibly gated in one place.
		if ( class_exists( UrlShortenerLoader::class ) && SettingsReader::module_enabled( 'url_shortener' ) ) {
			$url_shortener = new UrlShortenerLoader();
			$url_shortener->init();
		}

		// Recruitment module (v6.0.0) — toggleable via the Modules tab (default
		// on). Its schema + role registration are relocated above (orchestrator
		// lifecycle), so a disabled module keeps its tables and manager role.
		if ( class_exists( '\FreeFormCertificate\Recruitment\RecruitmentLoader' ) && SettingsReader::module_enabled( 'recruitment' ) ) {
			$recruitment_loader = new \FreeFormCertificate\Recruitment\RecruitmentLoader();
			$recruitment_loader->init();
		}

		// Date Messages module (#1538) — toggleable via the Modules tab
		// (default off). The loader wires the screens only; the daily cron and
		// the unsubscribe link are wired in define_admin_hooks().
		if ( SettingsReader::module_enabled( 'date_messages' ) ) {
			( new \FreeFormCertificate\DateMessages\DateMessagesLoader() )->init();
		}

		new ActivityLogSubscriber();

		// Ensure daily cleanup cron is scheduled.
		if ( ! wp_next_scheduled( 'ffc_daily_cleanup' ) ) {
			wp_schedule_event( \FreeFormCertificate\Core\ScheduledTasks::first_run( 'ffc_daily_cleanup', time() ), 'daily', 'ffc_daily_cleanup' );
		}

		// Ensure the daily expiry of unfinished bulk-issue jobs is scheduled (#1945).
		add_action( \FreeFormCertificate\Submissions\BulkIssueRunner::PURGE_HOOK, array( \FreeFormCertificate\Submissions\BulkIssueRunner::class, 'run_purge' ) );
		if ( ! wp_next_scheduled( \FreeFormCertificate\Submissions\BulkIssueRunner::PURGE_HOOK ) ) {
			wp_schedule_event( \FreeFormCertificate\Core\ScheduledTasks::first_run( \FreeFormCertificate\Submissions\BulkIssueRunner::PURGE_HOOK, time() ), 'daily', \FreeFormCertificate\Submissions\BulkIssueRunner::PURGE_HOOK );
		}

		// Ensure reregistration expiry cron is scheduled.
		if ( ! wp_next_scheduled( 'ffc_reregistration_expire' ) ) {
			wp_schedule_event( \FreeFormCertificate\Core\ScheduledTasks::first_run( 'ffc_reregistration_expire', time() ), 'daily', 'ffc_reregistration_expire' );
		}

		// Ensure the self-scheduling appointment-reminder scan cron is scheduled
		// (hourly, since reminders fire N hours before an appointment) (#650).
		if ( ! wp_next_scheduled( \FreeFormCertificate\SelfScheduling\AppointmentReminderScanner::CRON_HOOK ) ) {
			wp_schedule_event( time(), 'hourly', \FreeFormCertificate\SelfScheduling\AppointmentReminderScanner::CRON_HOOK );
		}

		// Ensure the daily old-appointment close-out is scheduled (#2285). It
		// stays scheduled with the setting at 0: the run reads the setting and
		// returns, so turning it back on needs no reschedule.
		if ( ! wp_next_scheduled( \FreeFormCertificate\SelfScheduling\AppointmentCloseout::CRON_HOOK ) ) {
			wp_schedule_event( \FreeFormCertificate\Core\ScheduledTasks::first_run( \FreeFormCertificate\SelfScheduling\AppointmentCloseout::CRON_HOOK, time() ), 'daily', \FreeFormCertificate\SelfScheduling\AppointmentCloseout::CRON_HOOK );
		}

		// Ensure the hourly post-event form invitation run is scheduled (#1948).
		\FreeFormCertificate\Audience\AudienceFormInviteScanner::schedule();

		// Ensure the daily Cloudflare CIDR refresh cron is scheduled (#901).
		\FreeFormCertificate\Integrations\CloudflareCidrRefresh::schedule();

		// Ensure the daily date-messages send is scheduled (#1538). Like the
		// others it stays scheduled with the module off; the callback is what
		// the toggle gates.
		\FreeFormCertificate\DateMessages\DateMessagesCron::schedule();

		// Record when each recurring task last actually ran, for the Scheduled
		// tasks screen (#1538). On every request, like the schedules above:
		// WP-Cron never runs with is_admin() true.
		\FreeFormCertificate\Core\ScheduledTasks::init();

		// Build the "Required data" table from the two settings it replaces
		// (#1759). One-shot and option-flagged like the `ensure_*` migrations
		// below, but on `init`: the default labels it may write are
		// translated, and translations load too early before `init`.
		add_action( 'init', array( \FreeFormCertificate\Core\RequiredData::class, 'maybe_migrate' ), 5 );

		// Copy each form's single out-of-window message into the three that
		// replace it (#2241). One-shot and option-flagged like the step above;
		// `init` because it queries the form post type.
		add_action( 'init', array( \FreeFormCertificate\Security\GeofenceWindowMessages::class, 'maybe_migrate' ), 20 );

		// Carry the activity log's categories onto its items and switch the
		// log on, once (#2340). A flag in `ffc_settings` makes every later
		// request a read of the already-loaded option.
		add_action( 'init', array( \FreeFormCertificate\Core\ActivityLogItems::class, 'maybe_migrate' ), 20 );

		// Encrypt an SMTP password saved before it was encrypted at rest
		// (#2342). `admin_init` so a front-end request never writes the
		// option; no flag, because an encrypted value returns at once.
		add_action( 'admin_init', array( \FreeFormCertificate\Integrations\SmtpPassword::class, 'maybe_encrypt_stored' ) );

		$this->ensure_recruitment_email_migrated();

		// `init` priority 2, right after register_ffc_roles_safe() (init:1):
		// several of these migrations register roles, whose labels call
		// `__()`, and WordPress 6.7+ reports translations loaded before
		// `init` (#2340). The roles they act on exist by then.
		add_action( 'init', array( $this, 'run_capability_migrations' ), 2 );
		$this->define_admin_hooks();
		$this->init_rest_api();
	}

	/**
	 * Register the FFC user-side role + the 6.2.0 module-manager /
	 * recruitment-tier roles. Hooked on `init` priority 1 from
	 * `init_plugin()` because the role labels are translated via
	 * `__( …, 'ffcertificate' )` and WP 6.7+ emits a notice when
	 * translation lookups happen before the `init` hook fires.
	 *
	 * Idempotent: existing roles are upgraded with any newly
	 * introduced caps; manually granted caps are preserved.
	 *
	 * @since 6.2.0
	 * @return void
	 */
	public function register_ffc_roles_safe(): void {
		if ( class_exists( '\FreeFormCertificate\UserDashboard\CapabilityManager' ) ) {
			\FreeFormCertificate\UserDashboard\RoleRegistrar::register_role();
			\FreeFormCertificate\UserDashboard\RoleRegistrar::register_module_roles();

			// Re-apply translated labels every time WP loads its roles.
			// Without this, `users.php` would show the verbatim English
			// label that was stored in the database at registration time.
			// See `RoleRegistrar::relabel_ffc_roles()` for full
			// rationale.
			add_action( 'wp_roles_init', array( '\FreeFormCertificate\UserDashboard\RoleRegistrar', 'relabel_ffc_roles' ) );

			// `wp_roles_init` usually fires during early auth (on
			// `plugins_loaded`, when `current_user_can()` first builds
			// `WP_Roles`) — i.e. BEFORE this `init:1` hook is added, so the
			// hook above never runs and the FFC role names stay frozen in
			// their English source (the reported "roles not translated in the
			// admin" bug). Re-apply the relabel directly now: at `init` the
			// plugin textdomain resolves via just-in-time loading, so `__()`
			// returns the translated labels and `WP_Roles::$role_names` is
			// updated for the rest of the request (users list, role dropdown).
			if ( function_exists( 'wp_roles' ) ) {
				\FreeFormCertificate\UserDashboard\RoleRegistrar::relabel_ffc_roles( wp_roles() );
			}

			// Recruitment-manager role — relocated from RecruitmentLoader::init()
			// (which the Modules-tab toggle can now skip) so the role survives a
			// disabled recruitment module. Same init:1 timing as before, after the
			// textdomain loads (the label uses __()). Idempotent.
			if ( class_exists( '\FreeFormCertificate\Recruitment\RecruitmentActivator' ) ) {
				\FreeFormCertificate\UserDashboard\RoleRegistrar::register_recruitment_manager_role();
			}

			$this->ensure_role_tiers_applied();
			$this->ensure_module_role_labels_applied();
		}
	}

	/**
	 * Rewrite the stored FFC role names after a module label changed (#1949).
	 * Flagged by `ffc_module_role_labels_v1`; the tier migration above may
	 * already have run on this install, so it cannot carry the rename.
	 *
	 * @since 6.42.0
	 * @return void
	 */
	private function ensure_module_role_labels_applied(): void {
		$flag = 'ffc_module_role_labels_v1';
		if ( '1' === get_option( $flag, '' ) ) {
			return;
		}
		\FreeFormCertificate\UserDashboard\CapabilityMigrator::migrate_module_role_labels();
		update_option( $flag, '1', true );
	}

	/**
	 * One-time alignment of the stored FFC roles with the #1860 tiers and
	 * labels: removes the caps a tier no longer owns and rewrites the stored
	 * role names. Flagged by `ffc_role_tiers_v1`.
	 *
	 * Here rather than with the other one-shots on `plugins_loaded` for two
	 * reasons: the labels are translated, which must wait for `init`; and it
	 * has to come AFTER every seeding migration, which on a fresh install
	 * hands an FFC role caps its tier does not own (see
	 * `CapabilityMigrator::role_tier_removals()`).
	 *
	 * @since 6.40.0
	 * @return void
	 */
	private function ensure_role_tiers_applied(): void {
		$flag = 'ffc_role_tiers_v1';
		if ( '1' === get_option( $flag, '' ) ) {
			return;
		}
		\FreeFormCertificate\UserDashboard\CapabilityMigrator::migrate_role_tiers();
		update_option( $flag, '1', true );
	}

	/**
	 * One-time migration that removes every stale `ffc_* => false` denial from
	 * the FFC-managed roles. Such entries (a legacy pre-#86 artifact, sometimes
	 * carried onto renamed caps) mask the same cap granted `true` by a peer role
	 * for multi-role users — e.g. an `ffc_administrator` + `ffc_end_user` user
	 * losing `ffc_view_forms` / `ffc_view_calendars` because `ffc_end_user`
	 * (ordered last in the WP role merge) still denies them. Idempotent +
	 * version-flagged via `ffc_false_caps_stripped_v1`; runs on `plugins_loaded`
	 * so in-place updates self-heal without a deactivate/reactivate cycle.
	 *
	 * @since 6.16.0
	 */
	private function ensure_false_ffc_caps_stripped(): void {
		$flag = 'ffc_false_caps_stripped_v1';
		if ( '1' === get_option( $flag, '' ) ) {
			return;
		}
		if ( class_exists( '\FreeFormCertificate\UserDashboard\CapabilityManager' ) ) {
			\FreeFormCertificate\UserDashboard\RoleRegistrar::strip_false_ffc_caps();
		}
		update_option( $flag, '1', true );
	}

	/**
	 * Grants `ffc_import_certificates` (#1945) to the roles that hold the
	 * Submissions Manager and Administrator tiers on installs that predate it.
	 *
	 * Registration only adds what a role definition grants, so re-running it
	 * here is the whole change. Flagged by `ffc_import_certificates_granted_v1`.
	 *
	 * @since 6.42.0
	 * @return void
	 */
	private function ensure_import_capability_granted(): void {
		$flag = 'ffc_import_certificates_granted_v1';

		if ( '1' === get_option( $flag, '' ) ) {
			return;
		}

		\FreeFormCertificate\UserDashboard\RoleRegistrar::register_role();
		\FreeFormCertificate\UserDashboard\RoleRegistrar::register_module_roles();
		update_option( $flag, '1', true );
	}

	/**
	 * Option holding the capability migrations' lock (#2340).
	 */
	public const CAPABILITY_MIGRATIONS_LOCK = 'ffc_capability_migrations_lock';

	/**
	 * Seconds after which a lock left by a request that died is taken over.
	 */
	private const CAPABILITY_MIGRATIONS_LOCK_TTL = 600;

	/**
	 * The option that records the set has run for this version and list.
	 *
	 * @var string
	 */
	public const CAPABILITY_MIGRATIONS_DONE = 'ffc_capability_migrations_done';

	/**
	 * The capability and role migrations, in the order they run.
	 *
	 * The list is part of the completion stamp, so adding a step here runs
	 * the set again on every install, with no version bump.
	 *
	 * @var list<string>
	 */
	private const CAPABILITY_MIGRATIONS = array(
		'ensure_admin_capabilities',
		'ensure_admin_role_assigned',
		'ensure_taxonomy_renamed',
		'ensure_delete_caps_granted',
		'ensure_export_caps_granted',
		'ensure_import_caps_granted',
		'ensure_reasons_caps_wired',
		'ensure_settings_split_caps_granted',
		'ensure_email_templates_cap_granted',
		'ensure_identities_cap_granted',
		'ensure_identity_verbs_cap_granted',
		'ensure_grade_cap_granted',
		'ensure_reregistration_pii_cap_granted',
		'ensure_audiences_pii_cap_granted',
		'ensure_ip_pii_caps_granted',
		'ensure_forms_api_submit_cap_granted',
		'ensure_presence_cap_granted',
		'ensure_terminals_cap_granted',
		'ensure_checkin_certificates_cap_granted',
		'ensure_edit_attendance_cap_granted',
		'ensure_activity_log_export_cap_granted',
		'ensure_url_shortener_export_cap_granted',
		'ensure_date_messages_send_cap_granted',
		'ensure_date_messages_delete_cap_granted',
		'ensure_rbac_caps_renamed',
		'ensure_rbac_roles_renamed',
		'ensure_false_ffc_caps_stripped',
		'ensure_import_capability_granted',
	);

	/**
	 * The completion stamp for this version and list of migrations.
	 *
	 * @return string
	 */
	private static function capability_migrations_stamp(): string {
		return FFC_VERSION . '|' . md5( implode( ',', self::CAPABILITY_MIGRATIONS ) );
	}

	/**
	 * Run the one-shot capability and role migrations (#2340).
	 *
	 * Each keeps its own completion flag and returns at once when it is set,
	 * so on an up-to-date install this costs one option read per migration.
	 * The work itself runs only in wp-admin, in a cron run or under WP-CLI,
	 * never in a front-end request, and one request at a time: the first
	 * request after an update takes the lock, and a concurrent one skips the
	 * whole set rather than repeating it. A request that dies mid-way leaves
	 * the later flags unset and its lock expires, so the next one resumes
	 * where it stopped.
	 *
	 * Once the whole set has run, the stamp in `ffc_capability_migrations_done`
	 * says so, and every later request returns on that one autoloaded read,
	 * without the lock's write and delete or the flags' reads (#3145). The
	 * stamp names the version and the list of steps, so an update or a new
	 * step runs the set again, and each step still decides from its own flag.
	 *
	 * @return void
	 */
	public function run_capability_migrations(): void {
		if ( ! self::may_run_capability_migrations() ) {
			return;
		}
		if ( self::capability_migrations_stamp() === get_option( self::CAPABILITY_MIGRATIONS_DONE, '' ) ) {
			return;
		}
		if ( ! self::take_capability_migrations_lock() ) {
			return;
		}
		try {
			foreach ( self::CAPABILITY_MIGRATIONS as $migration ) {
				$this->{$migration}();
			}
			update_option( self::CAPABILITY_MIGRATIONS_DONE, self::capability_migrations_stamp(), true );
		} finally {
			delete_option( self::CAPABILITY_MIGRATIONS_LOCK );
		}
	}

	/**
	 * Whether this request may run the capability migrations: wp-admin
	 * (admin-ajax included), a cron run or WP-CLI, never the front end.
	 *
	 * @return bool
	 */
	private static function may_run_capability_migrations(): bool {
		return is_admin()
			|| ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() )
			|| ( defined( 'WP_CLI' ) && WP_CLI );
	}

	/**
	 * Take the capability migrations' lock, or say another request holds it.
	 *
	 * `add_option()` is atomic on its unique key, so of two requests that
	 * arrive together only one creates the row. A lock older than its TTL
	 * belongs to a request that died and is taken over.
	 *
	 * @return bool
	 */
	private static function take_capability_migrations_lock(): bool {
		$now = time();
		if ( add_option( self::CAPABILITY_MIGRATIONS_LOCK, (string) $now, '', false ) ) {
			return true;
		}
		$stored = get_option( self::CAPABILITY_MIGRATIONS_LOCK, 0 );
		$held   = is_numeric( $stored ) ? (int) $stored : 0;
		if ( $held > 0 && $now - $held < self::CAPABILITY_MIGRATIONS_LOCK_TTL ) {
			return false;
		}
		update_option( self::CAPABILITY_MIGRATIONS_LOCK, (string) $now, false );
		return true;
	}

	/**
	 * One-time migration that renames capabilities to the plugin-wide naming
	 * standard (`ffc_<action>_[own_]<domain>[_<qualifier>]`) across every user
	 * and role. Idempotent + version-flagged via `ffc_taxonomy_caps_renamed_v1`.
	 *
	 * Separate flag from the 4.5.0 rename migration: one of its pairs
	 * (`ffc_view_own_appointments` → `ffc_view_own_appointments`) reverses that
	 * historical rename, so the two must never share a completion flag.
	 *
	 * @since 6.9.0
	 */
	private function ensure_taxonomy_renamed(): void {
		$flag = 'ffc_taxonomy_caps_renamed_v1';
		if ( '1' === get_option( $flag, '' ) ) {
			return;
		}
		if ( class_exists( '\FreeFormCertificate\UserDashboard\CapabilityManager' ) ) {
			\FreeFormCertificate\UserDashboard\CapabilityMigrator::migrate_taxonomy_renames();
		}
		update_option( $flag, '1', true );
	}

	/**
	 * One-time migration that seeds the destructive `ffc_delete_<domain>` caps
	 * (GAP E) onto every user/role already holding the matching
	 * `ffc_manage_<domain>` cap, preserving current delete behavior when the
	 * delete tier is split out of `manage`. Idempotent + version-flagged via
	 * `ffc_delete_caps_granted_v1`.
	 *
	 * @since 6.9.0
	 */
	private function ensure_delete_caps_granted(): void {
		$flag = 'ffc_delete_caps_granted_v1';
		if ( '1' === get_option( $flag, '' ) ) {
			return;
		}
		if ( class_exists( '\FreeFormCertificate\UserDashboard\CapabilityManager' ) ) {
			\FreeFormCertificate\UserDashboard\CapabilityMigrator::migrate_delete_caps_grant();
		}
		update_option( $flag, '1', true );
	}

	/**
	 * One-time migration that seeds the settings sub-caps (#711) —
	 * `ffc_manage_settings_smtp` + `ffc_manage_settings_dangerzone` — onto every
	 * user/role already holding `ffc_manage_settings`, preserving current SMTP /
	 * danger-zone behavior when those surfaces are split out of the blanket cap.
	 * Idempotent + version-flagged via `ffc_settings_split_caps_v1`.
	 *
	 * @since 6.15.0
	 */
	private function ensure_settings_split_caps_granted(): void {
		$flag = 'ffc_settings_split_caps_v1';
		if ( '1' === get_option( $flag, '' ) ) {
			return;
		}
		if ( class_exists( '\FreeFormCertificate\UserDashboard\CapabilityManager' ) ) {
			\FreeFormCertificate\UserDashboard\CapabilityMigrator::migrate_settings_split_caps_grant();
		}
		update_option( $flag, '1', true );
	}

	/**
	 * One-time grant (#1368) seeding `ffc_manage_identities` onto every holder
	 * of `ffc_manage_settings_dangerzone`, so the identity queue is reachable
	 * by whoever could already run the destructive maintenance -- and can then
	 * be delegated on its own, which is the point of carving it out.
	 *
	 * @return void
	 */
	private function ensure_identities_cap_granted(): void {
		$flag = 'ffc_identities_cap_v1';
		if ( '1' === get_option( $flag, '' ) ) {
			return;
		}
		if ( class_exists( '\FreeFormCertificate\UserDashboard\CapabilityManager' ) ) {
			\FreeFormCertificate\UserDashboard\CapabilityMigrator::migrate_identities_cap_grant();
		}
		update_option( $flag, '1', true );
	}

	/**
	 * One-time migration seeding `ffc_split_identities` and
	 * `ffc_merge_identities` (#1397) onto every user and role already holding
	 * `ffc_manage_identities`, so nobody working the queue loses a verb the
	 * moment those two get gates of their own.
	 *
	 * @since 6.28.4
	 * @return void
	 */
	private function ensure_identity_verbs_cap_granted(): void {
		$flag = 'ffc_identity_verbs_cap_v1';
		if ( '1' === get_option( $flag, '' ) ) {
			return;
		}
		if ( class_exists( '\FreeFormCertificate\UserDashboard\CapabilityManager' ) ) {
			\FreeFormCertificate\UserDashboard\CapabilityMigrator::migrate_identity_verbs_cap_grant();
		}
		update_option( $flag, '1', true );
	}

	/**
	 * One-time migration seeding `ffc_grade_certificates` (#1732) onto every
	 * user and role already holding `ffc_edit_certificates`.
	 *
	 * @since 6.39.0
	 * @return void
	 */
	private function ensure_grade_cap_granted(): void {
		$flag = 'ffc_grade_cap_v1';
		if ( '1' === get_option( $flag, '' ) ) {
			return;
		}
		if ( class_exists( '\FreeFormCertificate\UserDashboard\CapabilityManager' ) ) {
			\FreeFormCertificate\UserDashboard\CapabilityMigrator::migrate_grade_cap_grant();
		}
		update_option( $flag, '1', true );
	}

	/**
	 * One-time migration seeding `ffc_submit_forms_api` (#1861) onto every
	 * user and role already holding `ffc_view_forms_api`.
	 *
	 * @since 6.40.0
	 * @return void
	 */
	private function ensure_forms_api_submit_cap_granted(): void {
		$flag = 'ffc_forms_api_submit_cap_v1';
		if ( '1' === get_option( $flag, '' ) ) {
			return;
		}
		if ( class_exists( '\FreeFormCertificate\UserDashboard\CapabilityManager' ) ) {
			\FreeFormCertificate\UserDashboard\CapabilityMigrator::migrate_forms_api_submit_cap_grant();
		}
		update_option( $flag, '1', true );
	}

	/**
	 * One-time migration seeding `ffc_checkin_certificates` (#2892) onto
	 * every user and role already holding `ffc_edit_certificates` or
	 * `ffc_manage_forms`.
	 *
	 * @since 7.0.0
	 * @return void
	 */
	private function ensure_checkin_certificates_cap_granted(): void {
		$flag = 'ffc_checkin_certificates_cap_v1';
		if ( '1' === get_option( $flag, '' ) ) {
			return;
		}
		if ( class_exists( '\FreeFormCertificate\UserDashboard\CapabilityManager' ) ) {
			\FreeFormCertificate\UserDashboard\CapabilityMigrator::migrate_checkin_certificates_cap_grant();
		}
		update_option( $flag, '1', true );
	}

	/**
	 * One-time migration seeding `ffc_edit_audiences_attendance` (#3240)
	 * onto every user and role already holding `ffc_manage_audiences`.
	 *
	 * @since 7.5.0
	 * @return void
	 */
	private function ensure_edit_attendance_cap_granted(): void {
		$flag = 'ffc_edit_attendance_cap_v1';
		if ( '1' === get_option( $flag, '' ) ) {
			return;
		}
		if ( class_exists( '\FreeFormCertificate\UserDashboard\CapabilityManager' ) ) {
			\FreeFormCertificate\UserDashboard\CapabilityMigrator::migrate_edit_attendance_cap_grant();
		}
		update_option( $flag, '1', true );
	}

	/**
	 * One-time migration seeding `ffc_manage_audiences_terminals` (#2744)
	 * onto every user and role already holding `ffc_manage_audiences`.
	 *
	 * @since 7.0.0
	 * @return void
	 */
	private function ensure_terminals_cap_granted(): void {
		$flag = 'ffc_terminals_cap_v1';
		if ( '1' === get_option( $flag, '' ) ) {
			return;
		}
		if ( class_exists( '\FreeFormCertificate\UserDashboard\CapabilityManager' ) ) {
			\FreeFormCertificate\UserDashboard\CapabilityMigrator::migrate_terminals_cap_grant();
		}
		update_option( $flag, '1', true );
	}

	/**
	 * One-time migration seeding `ffc_manage_audiences_presence` (#2743)
	 * onto every user and role already holding `ffc_manage_audiences`.
	 *
	 * @since 7.0.0
	 * @return void
	 */
	private function ensure_presence_cap_granted(): void {
		$flag = 'ffc_presence_cap_v1';
		if ( '1' === get_option( $flag, '' ) ) {
			return;
		}
		if ( class_exists( '\FreeFormCertificate\UserDashboard\CapabilityManager' ) ) {
			\FreeFormCertificate\UserDashboard\CapabilityMigrator::migrate_presence_cap_grant();
		}
		update_option( $flag, '1', true );
	}

	/**
	 * One-time migration seeding `ffc_view_reregistration_pii` (#1815) onto
	 * every user and role already holding `ffc_manage_reregistration`.
	 *
	 * @since 6.40.0
	 * @return void
	 */
	private function ensure_reregistration_pii_cap_granted(): void {
		$flag = 'ffc_reregistration_pii_cap_v1';
		if ( '1' === get_option( $flag, '' ) ) {
			return;
		}
		if ( class_exists( '\FreeFormCertificate\UserDashboard\CapabilityManager' ) ) {
			\FreeFormCertificate\UserDashboard\CapabilityMigrator::migrate_reregistration_pii_cap_grant();
		}
		update_option( $flag, '1', true );
	}

	/**
	 * One-time migration seeding `ffc_view_audiences_pii` (#1863) onto every
	 * user and role already holding `ffc_manage_audiences`.
	 *
	 * @since 6.40.0
	 * @return void
	 */
	private function ensure_audiences_pii_cap_granted(): void {
		$flag = 'ffc_audiences_pii_cap_v1';
		if ( '1' === get_option( $flag, '' ) ) {
			return;
		}
		if ( class_exists( '\FreeFormCertificate\UserDashboard\CapabilityManager' ) ) {
			\FreeFormCertificate\UserDashboard\CapabilityMigrator::migrate_audiences_pii_cap_grant();
		}
		update_option( $flag, '1', true );
	}

	/**
	 * One-time migration seeding the address reveal caps (#2109):
	 * `ffc_view_activity_log_pii` onto activity log viewers and
	 * `ffc_view_settings_pii` onto settings managers.
	 *
	 * @since 6.43.0
	 * @return void
	 */
	private function ensure_ip_pii_caps_granted(): void {
		$flag = 'ffc_ip_pii_caps_v1';
		if ( '1' === get_option( $flag, '' ) ) {
			return;
		}
		if ( class_exists( '\FreeFormCertificate\UserDashboard\CapabilityManager' ) ) {
			\FreeFormCertificate\UserDashboard\CapabilityMigrator::migrate_ip_pii_caps_grant();
		}
		update_option( $flag, '1', true );
	}

	/**
	 * One-time migration that seeds the dedicated `ffc_manage_email_templates`
	 * cap (#964) onto every user/role already holding `ffc_manage_settings`, so
	 * existing settings managers keep editing email copy after the email-template
	 * hub is carved out of the blanket cap. Flagged by `ffc_email_templates_cap_v1`.
	 *
	 * @return void
	 */
	private function ensure_email_templates_cap_granted(): void {
		$flag = 'ffc_email_templates_cap_v1';
		if ( '1' === get_option( $flag, '' ) ) {
			return;
		}
		if ( class_exists( '\FreeFormCertificate\UserDashboard\CapabilityManager' ) ) {
			\FreeFormCertificate\UserDashboard\CapabilityMigrator::migrate_email_templates_cap_grant();
		}
		update_option( $flag, '1', true );
	}

	/**
	 * One-time migration (#964) that moves a customised recruitment convocation
	 * subject/body out of `ffc_recruitment_settings` and into the global
	 * email-body hub (`ffc_email_bodies`), so the hub UI now owns that text. A
	 * default (unchanged) email migrates nothing — the hub stays empty and the
	 * shipped file default still applies. Flagged by `ffc_recruitment_email_hub_v1`.
	 *
	 * @return void
	 */
	private function ensure_recruitment_email_migrated(): void {
		$flag = 'ffc_recruitment_email_hub_v1';
		if ( '1' === get_option( $flag, '' ) ) {
			return;
		}
		if ( class_exists( '\FreeFormCertificate\Recruitment\RecruitmentSettings' ) ) {
			\FreeFormCertificate\Recruitment\RecruitmentSettings::migrate_email_to_hub();
		}
		update_option( $flag, '1', true );
	}

	/**
	 * One-time migration that seeds the dedicated `ffc_export_activity_log` cap
	 * (#711 §5) onto every user/role already holding `ffc_view_activity_log`,
	 * preserving their audit-trail export ability when export is split out of the
	 * read-only view cap. Idempotent + version-flagged via
	 * `ffc_activity_log_export_cap_v1`.
	 *
	 * @since 6.15.0
	 */
	private function ensure_activity_log_export_cap_granted(): void {
		$flag = 'ffc_activity_log_export_cap_v1';
		if ( '1' === get_option( $flag, '' ) ) {
			return;
		}
		if ( class_exists( '\FreeFormCertificate\UserDashboard\CapabilityManager' ) ) {
			\FreeFormCertificate\UserDashboard\CapabilityMigrator::migrate_activity_log_export_cap_grant();
		}
		update_option( $flag, '1', true );
	}

	/**
	 * One-time migration that seeds the dedicated `ffc_export_url_shortener` cap
	 * onto every user/role already holding `ffc_manage_url_shortener`, preserving
	 * their bulk short-URL export ability when export is split out of `manage`.
	 * Idempotent + version-flagged via `ffc_url_shortener_export_cap_v1`.
	 *
	 * @since 6.16.0
	 */
	private function ensure_url_shortener_export_cap_granted(): void {
		$flag = 'ffc_url_shortener_export_cap_v1';
		if ( '1' === get_option( $flag, '' ) ) {
			return;
		}
		if ( class_exists( '\FreeFormCertificate\UserDashboard\CapabilityManager' ) ) {
			\FreeFormCertificate\UserDashboard\CapabilityMigrator::migrate_url_shortener_export_cap_grant();
		}
		update_option( $flag, '1', true );
	}

	/**
	 * Seed `ffc_send_date_messages` onto the current date-message managers (#1949).
	 * Idempotent + version-flagged via `ffc_date_messages_send_cap_v1`.
	 *
	 * @since 6.42.0
	 */
	private function ensure_date_messages_send_cap_granted(): void {
		$flag = 'ffc_date_messages_send_cap_v1';
		if ( '1' === get_option( $flag, '' ) ) {
			return;
		}
		if ( class_exists( '\FreeFormCertificate\UserDashboard\CapabilityManager' ) ) {
			\FreeFormCertificate\UserDashboard\CapabilityMigrator::migrate_date_messages_send_cap_grant();
		}
		update_option( $flag, '1', true );
	}

	/**
	 * Seed `ffc_delete_date_messages` onto the current date-message managers
	 * (#2336). Idempotent + version-flagged via `ffc_date_messages_delete_cap_v1`.
	 */
	private function ensure_date_messages_delete_cap_granted(): void {
		$flag = 'ffc_date_messages_delete_cap_v1';
		if ( '1' === get_option( $flag, '' ) ) {
			return;
		}
		if ( class_exists( '\FreeFormCertificate\UserDashboard\CapabilityManager' ) ) {
			\FreeFormCertificate\UserDashboard\CapabilityMigrator::migrate_date_messages_delete_cap_grant();
		}
		update_option( $flag, '1', true );
	}

	/**
	 * One-time migration that seeds the granular `ffc_export_<domain>` caps
	 * (GAP G) onto every user/role already holding the matching
	 * `ffc_manage_<domain>` cap, preserving current bulk-export behavior when the
	 * export tier is split out of `manage`. Idempotent + version-flagged via
	 * `ffc_export_caps_granted_v1`.
	 *
	 * @since 6.9.0
	 */
	private function ensure_export_caps_granted(): void {
		$flag = 'ffc_export_caps_granted_v1';
		if ( '1' === get_option( $flag, '' ) ) {
			return;
		}
		if ( class_exists( '\FreeFormCertificate\UserDashboard\CapabilityManager' ) ) {
			\FreeFormCertificate\UserDashboard\CapabilityMigrator::migrate_export_caps_grant();
		}
		update_option( $flag, '1', true );
	}

	/**
	 * One-time migration that seeds the granular import caps (GAP H) onto every
	 * user/role already holding the matching `manage` cap, preserving current
	 * bulk-import behavior when the import tier is enforced strictly (new
	 * `ffc_import_audiences`, and `ffc_import_recruitment` losing its umbrella
	 * fallback). Idempotent + version-flagged via `ffc_import_caps_granted_v1`.
	 *
	 * @since 6.9.0
	 */
	private function ensure_import_caps_granted(): void {
		// _v2 (#1214): the map gained `ffc_import_reregistration`, and a flagged
		// one-shot never revisits an install that already recorded _v1 — so the
		// new cap would have reached only fresh installs. Re-running is safe by
		// construction: every grant in `migrate_import_caps_grant()` is guarded
		// on the cap not already being present.
		$flag = 'ffc_import_caps_granted_v2';
		if ( '1' === get_option( $flag, '' ) ) {
			return;
		}
		if ( class_exists( '\FreeFormCertificate\UserDashboard\CapabilityManager' ) ) {
			\FreeFormCertificate\UserDashboard\CapabilityMigrator::migrate_import_caps_grant();
		}
		update_option( $flag, '1', true );
	}

	/**
	 * One-time migration that seeds the recruitment-reasons caps (GAP I) onto
	 * every user/role that already holds the matching source cap, so nobody
	 * loses read or edit access when the Reasons tab is carved onto its own
	 * strict 3-state tier. Idempotent + version-flagged via
	 * `ffc_reasons_caps_wired_v1`.
	 *
	 * @since 6.9.0
	 */
	private function ensure_reasons_caps_wired(): void {
		$flag = 'ffc_reasons_caps_wired_v1';
		if ( '1' === get_option( $flag, '' ) ) {
			return;
		}
		if ( class_exists( '\FreeFormCertificate\UserDashboard\CapabilityManager' ) ) {
			\FreeFormCertificate\UserDashboard\CapabilityMigrator::migrate_reasons_caps_grant();
		}
		update_option( $flag, '1', true );
	}

	/**
	 * Initialize REST API
	 *
	 * @since 3.0.0
	 */
	private function init_rest_api(): void {
		if ( class_exists( RestController::class ) ) {
			new RestController();
		}
	}

	/**
	 * Define activation hooks.
	 */
	private function define_activation_hooks(): void {
		// Autoloader handles class loading.
		register_activation_hook( FFC_PLUGIN_DIR . 'ffcertificate.php', array( '\\FreeFormCertificate\Activator', 'activate' ) );
		register_deactivation_hook( FFC_PLUGIN_DIR . 'ffcertificate.php', array( '\\FreeFormCertificate\Deactivator', 'deactivate' ) );
	}

	/**
	 * Ensure admin-level FFC capabilities are granted to the administrator role.
	 *
	 * Capabilities added in updates (e.g. ffc_manage_reregistration) are only
	 * granted during plugin activation.  For sites that update without
	 * reactivating, this one-time check fills the gap.
	 *
	 * @since 4.12.0
	 */
	private function ensure_admin_capabilities(): void {
		// v2: added cleanup of user-level false overrides for admin users.
		// v4: added the GAP E destructive `ffc_delete_*` caps — bumping the key
		// forces the administrator role to pick them up once even on installs
		// (e.g. the testes site) that don't change FFC_VERSION per batch.
		// v5: added the settings sub-caps `ffc_manage_settings_smtp` +
		// `ffc_manage_settings_dangerzone` (#711) — same one-time re-grant.
		// v6: added the dedicated `ffc_export_activity_log` cap (#711 §5).
		$version_key = 'ffc_admin_caps_version_v6';
		$current     = get_option( $version_key, '' );

		if ( FFC_VERSION === $current ) {
			return;
		}

		$admin_role = get_role( 'administrator' );
		if ( $admin_role && class_exists( '\FreeFormCertificate\UserDashboard\UserManager' ) ) {
			$all_ffc_caps = \FreeFormCertificate\UserDashboard\CapabilityManager::get_all_capabilities();

			// FFC admin caps are no longer granted to the native `administrator`
			// role — admins receive them through the `ffc_administrator` role
			// assigned by `CapabilityMigrator::migrate_admin_role_assignment()`
			// (wired via `ensure_admin_role_assigned()`). This method now only
			// runs the legacy user-meta cleanups below.

			// 1. Clean up user-level overrides for admin users.
			// A previous bug in save_capability_fields() used add_cap(false)
			// which stored explicit denials in user_meta, overriding the role.
			$admins = get_users(
				array(
					'role'   => 'administrator',
					'fields' => 'ID',
				)
			);
			foreach ( $admins as $admin_id ) {
				$user = get_userdata( (int) $admin_id );
				if ( ! $user ) {
					continue;
				}
				foreach ( $all_ffc_caps as $cap ) {
					// Remove only explicit false values (user-level denials).
					if ( isset( $user->caps[ $cap ] ) && ! $user->caps[ $cap ] ) {
						$user->remove_cap( $cap );
					}
				}
			}

			// 2. Strip legacy `=> false` cap entries from the `ffc_end_user` role
			// itself. Pre-6.0.3 the role was registered with every FFC cap as
			// `=> false`, which broke multi-role users (admin + ffc_end_user) via
			// `array_merge()` capability resolution. Issue #86. Idempotent:
			// only removes caps that exist with the `false` value; per-user
			// `add_cap($cap, true)` user-meta grants are unaffected.
			$ffc_user_role = get_role( 'ffc_end_user' );
			if ( $ffc_user_role ) {
				foreach ( $all_ffc_caps as $cap ) {
					if ( isset( $ffc_user_role->capabilities[ $cap ] ) && false === $ffc_user_role->capabilities[ $cap ] ) {
						$ffc_user_role->remove_cap( $cap );
					}
				}
			}
		}

		update_option( $version_key, FFC_VERSION );
	}

	/**
	 * Switch admins to the role model: assign `ffc_administrator` to existing
	 * administrators and stop granting FFC caps to the native `administrator`
	 * role. Idempotent + one-shot via the `ffc_admin_role_assigned_v1` option.
	 *
	 * New administrators created after this runs are NOT auto-elevated — the
	 * `ffc_administrator` role is granted explicitly from then on.
	 *
	 * @since 6.16.0
	 * @return void
	 */
	private function ensure_admin_role_assigned(): void {
		// v2 (#1302): re-run once. Between the v1 run and the continuous sync
		// added in the same release, any administrator created on this install
		// received neither `ffc_administrator` nor the FFC capabilities that had
		// been stripped from the native role — so they saw FFC Settings and none
		// of the six feature menus. Re-running catches exactly those users; the
		// migration is idempotent for everyone else.
		$flag = 'ffc_admin_role_assigned_v2';
		if ( '1' === get_option( $flag, '' ) ) {
			return;
		}
		if ( class_exists( '\FreeFormCertificate\UserDashboard\CapabilityMigrator' ) ) {
			\FreeFormCertificate\UserDashboard\CapabilityMigrator::migrate_admin_role_assignment();
		}
		update_option( $flag, '1', true );
	}

	/**
	 * Apply the #739 RBAC capability renames (grammar/consistency pass).
	 * Idempotent + one-shot via the `ffc_rbac_caps_renamed_v1` option.
	 *
	 * @since 6.16.0
	 * @return void
	 */
	private function ensure_rbac_caps_renamed(): void {
		$flag = 'ffc_rbac_caps_renamed_v1';
		if ( '1' === get_option( $flag, '' ) ) {
			return;
		}
		if ( class_exists( '\FreeFormCertificate\UserDashboard\CapabilityMigrator' ) ) {
			\FreeFormCertificate\UserDashboard\CapabilityMigrator::migrate_rbac_cap_renames();
		}
		update_option( $flag, '1', true );
	}

	/**
	 * Apply the #739 RBAC role renames (reassign users, drop old roles).
	 * Idempotent + one-shot via the `ffc_rbac_roles_renamed_v1` option.
	 *
	 * @since 6.16.0
	 * @return void
	 */
	private function ensure_rbac_roles_renamed(): void {
		$flag = 'ffc_rbac_roles_renamed_v1';
		if ( '1' === get_option( $flag, '' ) ) {
			return;
		}
		if ( class_exists( '\FreeFormCertificate\UserDashboard\CapabilityMigrator' ) ) {
			\FreeFormCertificate\UserDashboard\CapabilityMigrator::migrate_role_renames();
		}
		update_option( $flag, '1', true );
	}

	/**
	 * Define admin hooks.
	 */
	private function define_admin_hooks(): void {
		// Issue in bulk (#1945, #1967): the form editor tab's preview endpoint and the template download.
		\FreeFormCertificate\Admin\BulkIssuePage::register();
		add_action(
			'ffc_daily_cleanup',
			function () {
				$this->submission_handler->run_data_cleanup();
			}
		);
		// 6.5.0: scrub stale CSV-export temp files + transient rows
		// left behind by users who abandoned an export mid-flight (#144 S6).
		// Wrapped in a void closure because cleanup_stale_export_jobs()
		// returns an int (count of reclaimed jobs) — useful for logging
		// or programmatic invocation, but action callbacks must return
		// void per PHPStan's `return.void` rule.
		add_action(
			'ffc_daily_cleanup',
			static function (): void {
				\FreeFormCertificate\Admin\CsvExporter::cleanup_stale_export_jobs();
			}
		);
		// #Item11: reap spent schedule-exception jti markers whose 30-min
		// expiry has lapsed. Returns the reaped count; wrapped void per
		// PHPStan's return.void rule on action callbacks.
		add_action(
			'ffc_daily_cleanup',
			static function (): void {
				\FreeFormCertificate\Frontend\ScheduleExceptionSession::cleanup_expired_consumed();
			}
		);
		// #2341: a ticket's claim row outlives the ticket once the list no
		// longer holds it. Daily is enough: a row is only reaped a day after
		// its claim, and the default priority keeps it beside the jti reap.
		add_action(
			'ffc_daily_cleanup',
			static function (): void {
				\FreeFormCertificate\Frontend\AccessRestrictionChecker::reap_stale_claims();
			}
		);
		// #2343: import staging holds cleartext identifiers until its TTL; the
		// sweeps ran only at the next import. Same TTLs, so nothing is deleted
		// that the next import would not; outside the module gates, because a
		// module turned off must not keep its abandoned rows.
		add_action( 'ffc_daily_cleanup', array( \FreeFormCertificate\Reregistration\ReregistrationImportStagingService::class, 'sweep_stale_jobs' ) );
		add_action( 'ffc_daily_cleanup', array( \FreeFormCertificate\Recruitment\CsvStagingService::class, 'sweep_stale_jobs' ) );
		// #2985: expired terminal pairing codes, which nothing reads again.
		add_action( 'ffc_daily_cleanup', array( \FreeFormCertificate\Audience\AudienceTerminalWriter::class, 'purge_expired_pairings' ) );
		// #2339: a captcha that does not verify counts against the caller's
		// address, so guessing it spends the per-address budget. Fired from
		// SecurityService, which sits in Core and cannot reach Security.
		add_action( 'ffc_captcha_failed', array( \FreeFormCertificate\Security\RateLimitChecker::class, 'record_captcha_failure' ) );
		// #2339: expired rate-limit windows and device signals past their
		// retention. The cleanup existed and nothing called it, so the counter
		// table grew forever and device fingerprints were never let go.
		add_action(
			'ffc_daily_cleanup',
			static function (): void {
				\FreeFormCertificate\Security\RateLimitLogger::cleanup_expired();
			}
		);
		// Module-specific cron callbacks are bound to their module toggle, so a
		// disabled module stops its scheduled work (expiring registrations,
		// emailing reminders) rather than running silently. The cron events stay
		// scheduled; with no callback registered they fire as harmless no-ops and
		// resume the moment the module is re-enabled (init runs every request).
		if ( SettingsReader::module_enabled( 'reregistration' ) ) {
			add_action( 'ffc_reregistration_expire', array( ReregistrationRepository::class, 'expire_overdue' ) );
			// Late joiners get their row before the reminders and invitations
			// read the table, so both reach them on the same run (#2242).
			add_action( 'ffc_reregistration_expire', array( ReregistrationSubmissionWriter::class, 'seed_active_campaigns' ) );
			add_action( 'ffc_reregistration_expire', array( ReregistrationEmailHandler::class, 'run_automated_reminders' ) );
			// Invitations wait for this run since #1762, instead of going out
			// the moment a campaign is activated. After `expire_overdue`, so a
			// campaign that has just closed is not swept.
			add_action( 'ffc_reregistration_expire', array( ReregistrationEmailHandler::class, 'run_pending_invitations' ) );

			// Continuation of a reminder batch (#1232 step 2). It needs `2`
			// accepted arguments: the payload carries the campaign id and the
			// keyset cursor. It sits under the same module gate as its siblings
			// above -- an event already enqueued when the module is turned off
			// fires as a no-op and resumes when it comes back.
			add_action( ReregistrationEmailHandler::REMINDER_BATCH_HOOK, array( ReregistrationEmailHandler::class, 'send_reminder_batch' ), 10, 2 );
			add_action( ReregistrationEmailHandler::INVITATION_BATCH_HOOK, array( ReregistrationEmailHandler::class, 'send_invitation_batch' ), 10, 2 );
		}
		if ( SettingsReader::module_enabled( 'self_scheduling' ) ) {
			add_action( \FreeFormCertificate\SelfScheduling\AppointmentReminderScanner::CRON_HOOK, array( \FreeFormCertificate\SelfScheduling\AppointmentReminderScanner::class, 'run' ) );
			add_action( \FreeFormCertificate\SelfScheduling\AppointmentCloseout::CRON_HOOK, array( \FreeFormCertificate\SelfScheduling\AppointmentCloseout::class, 'run_scheduled' ) );
		}
		if ( SettingsReader::module_enabled( 'audiences' ) ) {
			add_action( \FreeFormCertificate\Audience\AudienceFormInviteScanner::CRON_HOOK, array( \FreeFormCertificate\Audience\AudienceFormInviteScanner::class, 'run' ) );
			add_action( \FreeFormCertificate\Audience\AudienceFormInviteScanner::INVITE_ALL_HOOK, array( \FreeFormCertificate\Audience\AudienceFormInviteScanner::class, 'run_invite_all' ), 10, 2 );
		}
		if ( SettingsReader::module_enabled( 'date_messages' ) ) {
			\FreeFormCertificate\DateMessages\DateMessagesCron::init();
		}
		// The unsubscribe link is honoured whatever the toggle says: a person
		// holding a message must always be able to say "no more" (#1538).
		\FreeFormCertificate\DateMessages\Unsubscribe::init();

		// The expired-ticket sweep comes from `AdminLoader` (#1234), and the
		// move IS the fix: there it never ran.
		//
		// WHY IT NEVER RAN
		//
		// `AdminLoader` is only constructed inside `if ( is_admin() )`.
		// `wp-cron.php` defines `DOING_CRON` and NEVER `WP_ADMIN`, which is what
		// `is_admin()` reads -- the same holds for `wp cron event run`. So in
		// every context that EXECUTES the hook the guard was false: the
		// activator scheduled the event, it fired every day, and there was no
		// callback.
		//
		// The comment that used to sit in `AdminLoader` claimed to follow "the
		// same pattern as the reregistration / self-scheduling crons in
		// `define_admin_hooks()`". The pattern is this method, which despite its
		// name runs on every request -- and that was exactly the difference that
		// was missing.
		//
		// The MODULE gate stays, and that one is deliberate: a module turned off
		// stops the sweep, the event remains scheduled and fires as a no-op
		// until it comes back.
		if ( SettingsReader::module_enabled( 'certificates' ) ) {
			// Through the class's own `init()`, and not a bare `add_action` like
			// its siblings above: it already encapsulates the hook/callback
			// pair, and duplicating it here would be a second source for the
			// same name.
			\FreeFormCertificate\Admin\ExpiredTicketsCleanup::init();
		}
	}
}
