<?php
/**
 * AssetRegistry
 *
 * Registers the scripts the plugin's screens share, so an enqueue elsewhere
 * can name a handle without re-declaring where its file lives (#1924).
 *
 * WHY THIS IS NOT IN LOADER ANY MORE
 *
 * `Loader` is the composition root: it wires modules, cron and capability
 * lifecycle. It also registered these scripts, and the registrations drifted
 * the way a second copy always does -- `ffcCoreConfig` was built in four
 * places until #1920 gave it one builder, and on an FFC admin screen it was
 * still localized twice, once here and once by `AdminAssetsManager`. One
 * class registers; everyone else enqueues by handle.
 *
 * Registration, plus one way to enqueue what is registered. Each screen and
 * shortcode still decides what it loads; what it no longer decides is where
 * a shared script lives or what it depends on. Those were restated at every
 * site, and the restatements disagreed: four sites asked for
 * `ffc-pdf-generator` with two dependency lists and two paths, and WordPress
 * kept whichever registered first, so the answer depended on which screen
 * ran first (#1931).
 *
 * @package FreeFormCertificate\Core
 * @since 6.41.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registration of the shared front-end and admin scripts.
 */
final class AssetRegistry {

	/**
	 * The shared scripts that draw a certificate: the PDF generator and the
	 * editor preview. Each takes the certificate's styles with it (#2569).
	 */
	private const CERTIFICATE_RENDERERS = array( 'ffc-pdf-generator', 'ffc-layout-preview' );

	/**
	 * The scripts more than one screen enqueues: handle => array( path, deps ).
	 *
	 * The path is relative to the plugin directory and carries no suffix;
	 * `{$s}.js` is appended, so every one of them follows `SCRIPT_DEBUG`.
	 * The two vendored bundles are not here, because their file names carry
	 * a version rather than a suffix ({@see self::bundles()}).
	 *
	 * Dependencies are the union a script needs on every screen that loads
	 * it. Where one screen needs a script loaded BEFORE another for its own
	 * reasons, that screen enqueues it first; it is not added here, or every
	 * other screen would load it too.
	 *
	 * @var array<non-empty-string, array{0: non-empty-string, 1: list<non-empty-string>}>
	 */
	private const SCRIPTS = array(
		'ffc-core'                  => array( 'assets/js/ffc-core', array( 'jquery' ) ),
		// ffc-core dep: the helpers build their notices with FFC.notice() (#1842)
		// and their field messages with FFC.fieldMessage() (#1844).
		// ffc-field-behaviours dep: the CPF/RF mask and the CPF and RF
		// validators are the ones every screen shares (#1920).
		'ffc-field-behaviours'      => array( 'assets/js/ffc-field-behaviours', array( 'jquery', 'ffc-core' ) ),
		'ffc-rate-limit'            => array( 'assets/js/ffc-frontend-helpers', array( 'jquery', 'ffc-core', 'ffc-field-behaviours' ) ),
		'ffc-batched-export'        => array( 'assets/js/ffc-batched-export', array( 'jquery', 'ffc-core' ) ),
		'ffc-admin-js'              => array( 'assets/js/ffc-admin', array( 'jquery', 'ffc-core', 'ffc-batched-export' ) ),
		'ffc-admin-pdf'             => array( 'assets/js/ffc-admin-pdf', array( 'jquery', 'ffc-core' ) ),
		'ffc-admin-autosave'        => array( 'assets/js/ffc-admin-autosave', array( 'jquery', 'ffc-core', 'ffc-admin-js' ) ),
		'ffc-admin-sections'        => array( 'assets/js/ffc-admin-sections', array() ),
		// ffc-core dep: a section it hides takes its required fields with it,
		// through FFC.setRequiredWithin() (#2344).
		'ffc-section-collapse'      => array( 'assets/js/ffc-section-collapse', array( 'jquery', 'ffc-core' ) ),
		'ffc-email-restore-default' => array( 'assets/js/ffc-email-restore-default', array( 'jquery', 'ffc-core' ) ),
		'ffc-branding-media'        => array( 'assets/js/ffc-branding-media', array( 'jquery' ) ),
		'ffc-calendar-core'         => array( 'assets/js/ffc-calendar-core', array( 'jquery' ) ),
		'ffc-working-hours'         => array( 'assets/js/ffc-working-hours', array( 'jquery', 'ffc-core' ) ),
		'ffc-audience'              => array( 'assets/js/ffc-audience', array( 'jquery', 'ffc-core' ) ),
		// ffc-core dep: ffc-geofence-frontend.js calls FFC.request().
		// ffc-preflight dep: it registers its steps on the pre-flight queue
		// and runs it (#2030).
		'ffc-geofence-frontend'     => array( 'assets/js/ffc-geofence-frontend', array( 'jquery', 'ffc-core', 'ffc-preflight' ) ),
		// Validation modules split out of the former monolith. Each extends
		// window.FFC.Geofence (Object.assign), so each loads after it.
		'ffc-geofence-datetime'     => array( 'assets/js/ffc-geofence-datetime', array( 'jquery', 'ffc-geofence-frontend' ) ),
		'ffc-geofence-gps'          => array( 'assets/js/ffc-geofence-gps', array( 'jquery', 'ffc-geofence-frontend' ) ),
		'ffc-geofence-permission'   => array( 'assets/js/ffc-geofence-permission', array( 'jquery', 'ffc-geofence-frontend' ) ),
		'ffc-qr-raster'             => array( 'assets/js/ffc-qr-raster', array() ),
		'ffc-qr-design'             => array( 'assets/js/ffc-qr-design', array( 'jquery', 'ffc-core' ) ),
		// `ffc-core` carries `window.FFC.request()`, which the QR-download click
		// handler calls; declaring it keeps the load order through JS-combining
		// cache plugins that would otherwise drop it from the chain (#367).
		'ffc-url-shortener-admin'   => array( 'assets/js/ffc-url-shortener-admin', array( 'jquery', 'ffc-core', 'ffc-admin-js', 'ffc-qr-raster' ) ),
		// ffc-core dep: the PDF path asks FFC.Platform which browser it is in (#2030).
		// The two bundles are not dependencies: the generator fetches them
		// when a page is about to need them, from `ffcPdfLibraries` (#2241).
		// A screen that wants them at load enqueues `html2canvas` and `jspdf`.
		'ffc-certificate-render'    => array( 'assets/js/ffc-certificate-render', array() ),
		'ffc-pdf-generator'         => array( 'assets/js/ffc-pdf-generator', array( 'jquery', 'ffc-core', 'ffc-certificate-render' ) ),
		'ffc-layout-preview'        => array( 'assets/js/ffc-layout-preview', array( 'html2canvas', 'ffc-certificate-render' ) ),
		'ffc-bulk-issue'            => array( 'assets/js/ffc-bulk-issue', array() ),
		// The boot watchdog of the certificate form (#2030). No dependencies:
		// it has to run when the scripts it watches did not load.
		'ffc-preflight'             => array( 'assets/js/ffc-preflight', array() ),
		// Dynamic fragments: refresh captcha + nonces on cached pages (v4.12.0).
		// ffc-preflight dep: the refresh reports to the boot watchdog (#2030),
		// which therefore has to be on the page first. In the map, so a
		// shortcode that renders before `wp_enqueue_scripts` (a block theme's
		// template) still finds it registered (#2344).
		'ffc-dynamic-fragments'     => array( 'assets/js/ffc-dynamic-fragments', array( 'ffc-preflight' ) ),
	);

	/**
	 * Whether `ffcCoreConfig` was localized on this request.
	 *
	 * @var bool
	 */
	private static bool $core_config_attached = false;

	/**
	 * Hook the two registrations.
	 *
	 * Front end at the default priority of `wp_enqueue_scripts`: shortcodes
	 * enqueue while the content renders, well after that hook, so no earlier
	 * slot is needed.
	 *
	 * Admin at priority 1 of `admin_enqueue_scripts`, so the handles are
	 * resolvable before any module's own enqueue runs at the default 10.
	 * Every admin request, not only FFC screens: the URL Shortener metabox
	 * renders on ordinary post and page screens and depends on `ffc-core`,
	 * which used to be registered only when the screen was an FFC one, so the
	 * dependency was dropped in silence and `window.FFC` was undefined there
	 * (6.6.9).
	 *
	 * @return void
	 */
	public static function init(): void {
		\add_action( 'wp_enqueue_scripts', array( self::class, 'register_frontend' ) );
		\add_action( 'admin_enqueue_scripts', array( self::class, 'register_admin' ), 1 );
	}

	/**
	 * Register the scripts shortcodes depend on.
	 *
	 * @return void
	 */
	public static function register_frontend(): void {
		self::register_shared();

		// Captcha widget + glue (#1053). Registered on every front-end request
		// and enqueued by the provider at render time, so it follows the
		// widget onto whichever surface renders it -- the certificate form,
		// the verification page, the public CSV download and the
		// self-scheduling booking form, the last of which is enqueued by a
		// different class entirely.
		Captcha\AltchaCaptcha::register_assets();
	}

	/**
	 * Register the shared scripts on every admin request.
	 *
	 * @return void
	 */
	public static function register_admin(): void {
		self::register_shared();
	}

	/**
	 * Enqueue shared scripts by handle, registering them first.
	 *
	 * Registering here as well as on the hooks is what lets a caller that runs
	 * before `wp_enqueue_scripts` -- a standalone receipt page, a handler
	 * printing its own document -- name a handle without knowing whether the
	 * registration hook has fired. Only the handle and the shared scripts it
	 * depends on are registered, so a dependency is never dropped for being
	 * unknown.
	 *
	 * @param non-empty-string ...$handles Handles from {@see self::SCRIPTS}, or `html2canvas` / `jspdf`.
	 * @return void
	 */
	public static function enqueue_scripts( string ...$handles ): void {
		$s = AssetHelper::asset_suffix();

		foreach ( $handles as $handle ) {
			self::register( $handle, $s );
			\wp_enqueue_script( $handle );

			// A script that draws a certificate takes the certificate's styles
			// with it (#2569): the template utility classes and the fonts the
			// site installed. The dashboard, the booking page and the receipt
			// loaded the generator without the sheet, so a template class did
			// nothing in a PDF downloaded there.
			if ( in_array( $handle, self::CERTIFICATE_RENDERERS, true ) ) {
				self::style( 'ffc-pdf-core', $s );
				CertificateFonts::enqueue();
			}
		}
	}

	/**
	 * Enqueue shared stylesheets by handle.
	 *
	 * Each sheet more than one screen loads is declared once, below, as a
	 * literal call rather than a map: the stylesheet guards
	 * (`StylesheetOwnershipTest`, `AdminStylesheetTokensTest`) read the
	 * dependency graph off `wp_enqueue_style()` calls, and a declaration they
	 * can read is a declaration they can hold (#1931).
	 *
	 * The palette is not here: `AssetHelper::enqueue_common_style` has been
	 * its one declaration since #1126, and the caller enqueues it first, as
	 * every sheet below depends on it.
	 *
	 * A handle this class does not declare is enqueued as given, so a caller
	 * can mix shared and local sheets in one call.
	 *
	 * @param non-empty-string ...$handles Stylesheet handles.
	 * @return void
	 */
	public static function enqueue_styles( string ...$handles ): void {
		$s = AssetHelper::asset_suffix();

		foreach ( $handles as $handle ) {
			self::style( $handle, $s );
		}
	}

	/**
	 * One shared stylesheet, declared where the guards can read it.
	 *
	 * Dependencies are what every screen that loads the sheet needs. A screen
	 * that needs a sheet BEFORE this one for its own reasons -- the certificate
	 * page's `ffc-pdf-core`, the audience screen's `ffc-audience-admin` --
	 * enqueues it first; it is not added here, or every other screen would
	 * load it too.
	 *
	 * @param non-empty-string $handle Handle.
	 * @param string           $s      The asset suffix.
	 * @return void
	 */
	private static function style( string $handle, string $s ): void {
		switch ( $handle ) {
			case 'ffc-pdf-core':
				\wp_enqueue_style( 'ffc-pdf-core', FFC_PLUGIN_URL . "assets/css/ffc-pdf-core{$s}.css", array(), FFC_VERSION );
				return;
			case 'ffc-admin-components':
				\wp_enqueue_style( 'ffc-admin-components', FFC_PLUGIN_URL . "assets/css/ffc-admin-components{$s}.css", array( 'ffc-common' ), FFC_VERSION );
				return;
			case 'ffc-admin-settings':
				\wp_enqueue_style( 'ffc-admin-settings', FFC_PLUGIN_URL . "assets/css/ffc-admin-settings{$s}.css", array( 'ffc-common', 'ffc-admin-css' ), FFC_VERSION );
				return;
			case 'ffc-progress-overlay':
				\wp_enqueue_style( 'ffc-progress-overlay', FFC_PLUGIN_URL . "assets/css/ffc-progress-overlay{$s}.css", array( 'ffc-common' ), FFC_VERSION );
				return;
			case 'ffc-user-permissions':
				\wp_enqueue_style( 'ffc-user-permissions', FFC_PLUGIN_URL . "assets/css/ffc-user-permissions{$s}.css", array( 'ffc-common' ), FFC_VERSION );
				return;
			case 'ffc-qr-design-fields':
				\wp_enqueue_style( 'ffc-qr-design-fields', FFC_PLUGIN_URL . "assets/css/ffc-qr-design-fields{$s}.css", array( 'ffc-common' ), FFC_VERSION );
				return;
			case 'ffc-frontend-css':
				\wp_enqueue_style( 'ffc-frontend-css', FFC_PLUGIN_URL . "assets/css/ffc-frontend{$s}.css", array( 'ffc-common' ), FFC_VERSION );
				return;
			// The four below share a file name with a script. WordPress keeps
			// scripts and styles apart, so the bare names never collided, but a
			// reader of `wp_dequeue_*( 'ffc-audience' )` had to look up which
			// one was meant; the sheets take the `-css` suffix `ffc-admin-css`
			// and `ffc-frontend-css` already carry (#1931).
			case 'ffc-audience-css':
				\wp_enqueue_style( 'ffc-audience-css', FFC_PLUGIN_URL . "assets/css/ffc-audience{$s}.css", array( 'ffc-common' ), FFC_VERSION );
				return;
			case 'ffc-working-hours-css':
				\wp_enqueue_style( 'ffc-working-hours-css', FFC_PLUGIN_URL . "assets/css/ffc-working-hours{$s}.css", array( 'ffc-common' ), FFC_VERSION );
				return;
			case 'ffc-custom-fields-admin-css':
				\wp_enqueue_style( 'ffc-custom-fields-admin-css', FFC_PLUGIN_URL . "assets/css/ffc-custom-fields-admin{$s}.css", array( 'ffc-common' ), FFC_VERSION );
				return;
			case 'ffc-url-shortener-admin-css':
				\wp_enqueue_style( 'ffc-url-shortener-admin-css', FFC_PLUGIN_URL . "assets/css/ffc-url-shortener-admin{$s}.css", array( 'ffc-common' ), FFC_VERSION );
				return;
			default:
				\wp_enqueue_style( $handle );
		}
	}

	/**
	 * Register every shared script.
	 *
	 * @return void
	 */
	private static function register_shared(): void {
		$s = AssetHelper::asset_suffix();

		foreach ( array_keys( self::SCRIPTS + self::bundles() ) as $handle ) {
			self::register( $handle, $s );
		}
	}

	/**
	 * Register one shared script and the shared scripts it depends on.
	 *
	 * `wp_register_script()` refuses a handle that is already registered and
	 * says so by returning false, which is what keeps `ffcCoreConfig` from
	 * being localized twice: it is attached only by the call that registered.
	 *
	 * @param non-empty-string $handle A handle; one this class does not know is left alone.
	 * @param string           $s      The asset suffix, read once by the caller.
	 * @return void
	 */
	private static function register( string $handle, string $s ): void {
		$bundles = self::bundles();

		if ( isset( $bundles[ $handle ] ) ) {
			\wp_register_script( $handle, $bundles[ $handle ][0], array(), $bundles[ $handle ][1], true );
			return;
		}

		if ( ! isset( self::SCRIPTS[ $handle ] ) ) {
			return;
		}

		list( $path, $deps ) = self::SCRIPTS[ $handle ];

		foreach ( $deps as $dep ) {
			self::register( $dep, $s );
		}

		if ( ! \wp_register_script( $handle, FFC_PLUGIN_URL . $path . "{$s}.js", $deps, FFC_VERSION, true ) ) {
			return;
		}
		if ( 'ffc-core' === $handle ) {
			// Built only when ffc-core is about to print (#2344): the config
			// carries a nonce and runs a filter, which a request that never
			// prints the script has no use for.
			\add_filter( 'print_scripts_array', array( self::class, 'attach_core_config' ) );
		}
		if ( 'ffc-pdf-generator' === $handle ) {
			\wp_localize_script( 'ffc-pdf-generator', 'ffcPdfLibraries', self::pdf_library_urls() );
		}
		if ( 'ffc-dynamic-fragments' === $handle ) {
			\wp_localize_script( 'ffc-dynamic-fragments', 'ffcDynamic', array( 'ajaxUrl' => \admin_url( 'admin-ajax.php' ) ) );
		}
		if ( 'ffc-batched-export' === $handle ) {
			\wp_localize_script( 'ffc-batched-export', 'ffcBatchedExportStrings', self::batched_export_strings() );
		}
	}

	/**
	 * Localize `ffcCoreConfig` on the request that prints `ffc-core`.
	 *
	 * Hooked on `print_scripts_array` at the default priority: it is the one
	 * point where WordPress has resolved every handle it is about to print,
	 * dependencies included, and has not yet printed their localisation, so
	 * a page that loads `ffc-core` only as a dependency gets the config too.
	 * It runs for each group WordPress prints (head, footer, a standalone
	 * document), and attaches the config once.
	 *
	 * @param mixed $handles The handles about to print.
	 * @return mixed The handles, unchanged.
	 */
	public static function attach_core_config( $handles ) {
		if ( ! self::$core_config_attached && is_array( $handles ) && in_array( 'ffc-core', $handles, true ) ) {
			self::$core_config_attached = true;
			\wp_localize_script( 'ffc-core', 'ffcCoreConfig', AssetHelper::core_script_config() );
		}
		return $handles;
	}

	/**
	 * Forget that the config was attached, for a test that starts a new request.
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$core_config_attached = false;
	}

	/**
	 * The CSV export dialog's words, localised once for every export (#2344).
	 * A caller passing its own string still wins.
	 *
	 * @return array<string, string>
	 */
	public static function batched_export_strings(): array {
		return array(
			'title'           => __( 'Exporting CSV', 'ffcertificate' ),
			'preparing'       => __( 'Preparing…', 'ffcertificate' ),
			/* translators: %d: number of records */
			'generating'      => __( 'Generating CSV — %d records…', 'ffcertificate' ),
			/* translators: 1: records exported so far, 2: total records */
			'exporting'       => __( 'Exporting %1$d / %2$d…', 'ffcertificate' ),
			'downloading'     => __( 'Starting download…', 'ffcertificate' ),
			'error'           => __( 'Export failed.', 'ffcertificate' ),
			'connectionError' => __( 'Connection error. Check your connection and try again.', 'ffcertificate' ),
			'close'           => __( 'Close', 'ffcertificate' ),
			/* translators: %d: percentage of the export done (25, 50, 75 or 100) */
			'percent'         => __( '%d percent done', 'ffcertificate' ),
		);
	}

	/**
	 * Where the generator fetches the PDF bundles from: handle => URL, with
	 * the version as the query string WordPress would have added (#2241).
	 *
	 * @return array<string, string>
	 */
	public static function pdf_library_urls(): array {
		$urls = array();
		foreach ( self::bundles() as $handle => $bundle ) {
			// The bundle URL carries no query string of its own.
			$urls[ $handle ] = $bundle[0] . '?ver=' . rawurlencode( $bundle[1] );
		}
		return $urls;
	}

	/**
	 * The two vendored PDF bundles: handle => array( url, version ).
	 *
	 * The file name carries the version, so bumping the constant without
	 * renaming the file 404s loudly instead of serving the old bundle (#1203).
	 * The `html2canvas` handle serves html2canvas-pro: it names the API the
	 * bundle exposes (`window.html2canvas`), which a third-party script may
	 * depend on, not the fork that provides it (#1952).
	 *
	 * @return array<non-empty-string, array{0: non-empty-string, 1: string}>
	 */
	private static function bundles(): array {
		return array(
			'html2canvas' => array( FFC_PLUGIN_URL . 'libs/js/html2canvas-pro-' . FFC_HTML2CANVAS_PRO_VERSION . '.min.js', FFC_HTML2CANVAS_PRO_VERSION ),
			'jspdf'       => array( FFC_PLUGIN_URL . 'libs/js/jspdf-' . FFC_JSPDF_VERSION . '.umd.min.js', FFC_JSPDF_VERSION ),
		);
	}
}
