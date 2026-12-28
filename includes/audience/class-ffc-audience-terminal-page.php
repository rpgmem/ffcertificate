<?php
/**
 * Audience Terminal Page
 *
 * The check-in terminal's own page (#2744): what a tablet at an event's
 * entrance opens.
 *
 * @package FreeFormCertificate\Audience
 * @since 7.0.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

use FreeFormCertificate\Core\AppDevice;
use FreeFormCertificate\Core\AssetHelper;
use FreeFormCertificate\Core\AttendanceTargetRegistry;
use FreeFormCertificate\Core\TerminalJoinPass;
use FreeFormCertificate\Core\SettingsReader;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `/terminal/`: a page of its own, outside the site's theme and the app,
 * because a terminal never signs in with anyone's account. It has its own
 * web app manifest (`/terminal/manifest.webmanifest`, scope `/terminal/`,
 * full screen, landscape), so a tablet can install it as an app that needs
 * no login: the pairing QR code is what binds it. `/?ffc_terminal=1` keeps
 * working, and is the address on a site without pretty permalinks.
 *
 * With pretty permalinks the page also serves a service worker at
 * `/terminal/sw.js` (#2783), whose scope is `/terminal/` only: it keeps the
 * page shell so a paired terminal reopens without a connection. The query
 * form has no worker, because a worker served from `/?ffc_terminal=…` would
 * claim the whole site.
 *
 * No address registers a rewrite rule: the request path is read on
 * `parse_request`, the way the short URLs are (#2693), so nothing is stored
 * and no flush is needed. Every response is kept out of search engines
 * (`X-Robots-Tag: noindex`) and out of caches (#2780).
 *
 * Unpaired, it rests on "This terminal is not paired" (#2900): the operator
 * taps the lock, holds their operator QR code to the reader and pairs it
 * there, by event or by place. The terminal keeps the token it receives in
 * this browser, and then reads presence codes (#2745).
 *
 * The page builds its own document but loads its sheets and scripts through
 * their registered handles, so the asset guards see them like any other.
 *
 * The camera reader and the screen kept on are Site PWA's device helpers
 * (#3173), loaded through `Core\AppDevice`. Without them the terminal
 * cannot work, so it is not installable: the manifest and the worker are
 * not served, and the page and the install page say why instead
 * ({@see self::unavailable_document()}), answering 503 so the worker of a
 * tablet already paired never keeps that answer as its shell.
 */
final class AudienceTerminalPage {

	/**
	 * The query variable that opens the page.
	 */
	public const QUERY_VAR = 'ffc_terminal';

	/**
	 * The path, under the home URL, the terminal answers on.
	 */
	public const PATH = 'terminal';

	/**
	 * The manifest's file name under {@see self::PATH}.
	 */
	public const MANIFEST = 'manifest.webmanifest';

	/**
	 * The service worker's file name under {@see self::PATH} (#2783).
	 */
	public const WORKER = 'sw.js';

	/**
	 * The install page's segment under {@see self::PATH} (#2813), and the
	 * query value that asks for it on a site without pretty permalinks.
	 */
	public const INSTALL = 'install';

	/**
	 * The files the cached shell is made of, relative to the plugin, whose
	 * modification times version the cache on a testes site.
	 */
	private const SHELL_FILES = array(
		'assets/css/ffc-common.css',
		'assets/css/ffc-terminal-kiosk.css',
		'assets/js/ffc-terminal-kiosk.js',
		'assets/js/ffc-presence-verifier.js',
		'assets/js/ffc-terminal-join.js',
		'assets/js/ffc-terminal-sw.js',
		'assets/js/ffc-terminal-install.js',
		'templates/public/terminal/kiosk.php',
	);

	/**
	 * The query value that asks for the manifest on a site without pretty
	 * permalinks.
	 */
	private const MANIFEST_QUERY = 'manifest';

	/**
	 * The terminal's ground, which is the dark palette's `--ffc-bg`: the
	 * manifest takes a literal colour, and the page is always dark.
	 */
	private const BACKGROUND = '#1d2327';

	/**
	 * How often, in seconds, the page asks again while Site PWA is missing.
	 */
	private const RETRY_SECONDS = 60;

	/**
	 * What every response tells search engines.
	 */
	private const ROBOTS = 'noindex, nofollow, noarchive';

	/**
	 * Whether a terminal may read codes with its own camera. Off unless an
	 * administrator turned it on: the wedge reader is the recommended mode.
	 *
	 * @return bool
	 */
	public static function camera_allowed(): bool {
		return AudienceCheckinSettings::camera_allowed();
	}

	/**
	 * Hook the page in.
	 *
	 * `/terminal/` is answered on `parse_request` at priority 1, before any
	 * query runs, so a missing rewrite rule cannot turn it into a 404. The
	 * query form renders on `template_redirect` at priority 1, ahead of the
	 * canonical redirect at 10, so `/?ffc_terminal=1` is never rewritten
	 * before it is answered.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_filter( 'query_vars', array( self::class, 'query_vars' ) );
		add_action( 'parse_request', array( self::class, 'maybe_route' ), 1 );
		add_action( 'template_redirect', array( self::class, 'maybe_render' ), 1 );
	}

	/**
	 * Register the query variable.
	 *
	 * @param mixed $vars Query variables.
	 * @return mixed
	 */
	public static function query_vars( $vars ) {
		if ( is_array( $vars ) ) {
			$vars[] = self::QUERY_VAR;
			// The on-site sign-up code a phone opens (#2968).
			$vars[] = AudienceTerminalJoinCode::QUERY_VAR;
		}
		return $vars;
	}

	/**
	 * Whether the site serves pretty permalinks, which is what routes
	 * `/terminal/` to WordPress at all.
	 *
	 * @return bool
	 */
	private static function pretty(): bool {
		$structure = get_option( 'permalink_structure', '' );
		return is_string( $structure ) && '' !== $structure;
	}

	/**
	 * The page's address: `/terminal/`, or the query form on a site without
	 * pretty permalinks.
	 *
	 * @return string
	 */
	public static function url(): string {
		return self::pretty() ? home_url( '/' . self::PATH . '/' ) : add_query_arg( self::QUERY_VAR, '1', home_url( '/' ) );
	}

	/**
	 * The manifest's address.
	 *
	 * @return string
	 */
	public static function manifest_url(): string {
		return self::pretty() ? home_url( '/' . self::PATH . '/' . self::MANIFEST ) : add_query_arg( self::QUERY_VAR, self::MANIFEST_QUERY, home_url( '/' ) );
	}

	/**
	 * The install page's address: `/terminal/install/`, or the query form on
	 * a site without pretty permalinks (#2813).
	 *
	 * @return string
	 */
	public static function install_url(): string {
		return self::pretty() ? home_url( '/' . self::PATH . '/' . self::INSTALL . '/' ) : add_query_arg( self::QUERY_VAR, self::INSTALL, home_url( '/' ) );
	}

	/**
	 * Site PWA's app address (`https://example.com/app/`), or '' where the
	 * terminal has no address under it (#3237): without Site PWA, without
	 * pretty permalinks, or where the app's address is the home itself.
	 *
	 * `Routes::url( 'home' )` is the app's address under the prefix the site
	 * chose; the class is asked for by name and the call is guarded, so an
	 * older or absent Site PWA leaves the terminal at its own address only
	 * (`.claude/rules/pwa-contract.md` "The look: offered, not read").
	 *
	 * @param string $routes Site PWA's routes class; a parameter so a test can name a double.
	 * @return string
	 */
	public static function app_url( string $routes = '\\SitePwa\\App\\Routes' ): string {
		$call = array( $routes, 'url' );
		if ( ! self::pretty() || ! is_callable( $call ) ) {
			return '';
		}
		$app = call_user_func( $call, 'home' );
		if ( ! is_string( $app ) || '' === $app ) {
			return '';
		}
		return '' === self::path_of( $app ) || self::path_of( $app ) === self::path_of( home_url( '/' ) ) ? '' : trailingslashit( $app );
	}

	/**
	 * A URL's path without its slashes.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function path_of( string $url ): string {
		$path = wp_parse_url( $url, PHP_URL_PATH );
		return is_string( $path ) ? trim( $path, '/' ) : '';
	}

	/**
	 * What a request path under the app asks for: `page` for
	 * `<app>/terminal/`, `install` for `<app>/terminal/install/`, or ''
	 * (#3237). Nothing else under the app is claimed.
	 *
	 * @param string $path    Request path, as sent.
	 * @param string $app_url The app's address, from {@see self::app_url()}.
	 * @return string
	 */
	public static function alias_from_path( string $path, string $app_url ): string {
		if ( '' === $app_url ) {
			return '';
		}
		$path = trim( $path, '/' );
		$base = self::path_of( $app_url ) . '/' . self::PATH;
		if ( $base === $path ) {
			return 'page';
		}
		if ( $base . '/' . self::INSTALL === $path ) {
			return 'install';
		}
		return '';
	}

	/**
	 * The install page's address as operators are shown it: under the app
	 * where Site PWA gives it one (`/app/terminal/install/`, beside the
	 * app's own `/app/install/`), the terminal's own address otherwise
	 * (#3237). The short one redirects to the other.
	 *
	 * @param string $routes Site PWA's routes class; a parameter so a test can name a double.
	 * @return string
	 */
	public static function shown_install_url( string $routes = '\\SitePwa\\App\\Routes' ): string {
		$app = self::app_url( $routes );
		return '' === $app ? self::install_url() : $app . self::PATH . '/' . self::INSTALL . '/';
	}

	/**
	 * The service worker's address, or '' on a site without pretty
	 * permalinks, which gets none (#2783).
	 *
	 * @return string
	 */
	public static function worker_url(): string {
		return self::pretty() ? home_url( '/' . self::PATH . '/' . self::WORKER ) : '';
	}

	/**
	 * What a request path asks for: `page`, `manifest`, `worker`, `install`
	 * or '' (#2780, #2783, #2813).
	 *
	 * Only the home path followed by `terminal`, with or without a trailing
	 * slash, or by `terminal/manifest.webmanifest`, matches; `/docs/terminal`
	 * and `/terminal/anything` do not.
	 *
	 * @param string $path      Request path, as sent.
	 * @param string $home_path The home URL's path ('/' at the root, '/site/' in a sub-directory).
	 * @return string
	 */
	public static function route_from_path( string $path, string $home_path ): string {
		$path = trim( $path, '/' );
		$home = trim( $home_path, '/' );
		$base = ( '' === $home ? '' : $home . '/' ) . self::PATH;
		if ( $base === $path ) {
			return 'page';
		}
		if ( $base . '/' . self::MANIFEST === $path ) {
			return 'manifest';
		}
		if ( $base . '/' . self::WORKER === $path ) {
			return 'worker';
		}
		if ( $base . '/' . self::INSTALL === $path ) {
			return 'install';
		}
		return '';
	}

	/**
	 * Answer `/terminal/` and its manifest before WordPress queries anything,
	 * and send `<app>/terminal/` and `<app>/terminal/install/` to them (#3237).
	 *
	 * @return void
	 */
	public static function maybe_route(): void {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Server-set REQUEST_URI, parsed by wp_parse_url() and compared with two fixed paths.
		$raw   = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		$path  = wp_parse_url( is_string( $raw ) ? $raw : '', PHP_URL_PATH );
		$home  = wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$route = self::route_from_path( is_string( $path ) ? $path : '', is_string( $home ) ? $home : '' );
		if ( '' !== $route ) {
			self::serve( $route );
			return;
		}
		$alias = self::alias_from_path( is_string( $path ) ? $path : '', self::app_url() );
		if ( '' !== $alias && SettingsReader::module_enabled( 'audiences' ) ) {
			// Answered here, at priority 1 of parse_request, before Site
			// PWA's own routing on template_redirect would 404 the path.
			nocache_headers();
			wp_safe_redirect( 'install' === $alias ? self::install_url() : self::url(), 302 );
			exit;
		}
	}

	/**
	 * Render the page, or the manifest, when the query form asked for it.
	 *
	 * @return void
	 */
	public static function maybe_render(): void {
		$join = get_query_var( AudienceTerminalJoinCode::QUERY_VAR );
		$join = is_scalar( $join ) ? (string) $join : '';
		if ( '' !== $join && SettingsReader::module_enabled( 'audiences' ) ) {
			$now      = time();
			$verified = AudienceTerminalJoinCode::verify( $join, $now );
			$target   = is_array( $verified ) ? self::join_target( $verified, $now ) : '';
			if ( is_wp_error( $verified ) ) {
				// The page is public, so the log folds repeats, and a code
				// whose signature did not verify names no terminal: its id
				// is whatever the sender wrote (#2973).
				$data = $verified->get_error_data();
				\FreeFormCertificate\Core\TerminalJoinRefusals::record(
					(string) $verified->get_error_code(),
					array( 'terminal_id' => is_array( $data ) && isset( $data['terminal_id'] ) ? (int) $data['terminal_id'] : 0 ),
					$now
				);
			}
			if ( '' !== $target ) {
				// The code lives a rotation; the page takes it from here
				// with a pass that lives long enough to fill in a form.
				nocache_headers();
				wp_safe_redirect( $target, 303 );
				exit;
			}
			self::send_headers( 'text/html; charset=utf-8' );
			echo self::join_document( $verified ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- join_document() escapes every value it prints.
			exit;
		}
		$value = get_query_var( self::QUERY_VAR );
		$value = is_scalar( $value ) ? (string) $value : '';
		if ( '' === $value ) {
			return;
		}
		$route = 'page';
		if ( self::MANIFEST_QUERY === $value ) {
			$route = 'manifest';
		} elseif ( self::INSTALL === $value ) {
			$route = 'install';
		}
		self::serve( $route );
	}

	/**
	 * Send the page or the manifest and stop, while the module is on.
	 *
	 * @param string $route `page`, `manifest`, `worker` or `install`.
	 * @return void
	 */
	private static function serve( string $route ): void {
		if ( ! SettingsReader::module_enabled( 'audiences' ) ) {
			return;
		}
		if ( ! AppDevice::available() ) {
			// Nothing to install without Site PWA (#3173): the manifest and
			// the worker fall through to WordPress's 404, and an existing
			// worker keeps the shell it had for a tablet offline.
			if ( 'manifest' === $route || 'worker' === $route ) {
				return;
			}
			self::send_headers( 'text/html; charset=utf-8', 503 );
			if ( ! headers_sent() ) {
				header( 'Retry-After: ' . self::RETRY_SECONDS );
			}
			echo self::unavailable_document(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- unavailable_document() escapes every value it prints.
			exit;
		}
		if ( 'manifest' === $route ) {
			self::send_headers( 'application/manifest+json' );
			echo wp_json_encode( self::manifest(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a JSON document served as application/manifest+json, encoded by wp_json_encode().
			exit;
		}
		if ( 'worker' === $route ) {
			self::send_headers( 'text/javascript; charset=utf-8' );
			echo self::worker(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a script served as text/javascript: the plugin's own file after a JSON-encoded cache name.
			exit;
		}
		self::send_headers( 'text/html; charset=utf-8' );
		if ( 'install' === $route ) {
			echo self::install_document(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- install_document() escapes every value it prints.
			exit;
		}
		echo self::document(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- document() escapes every value it prints.
		exit;
	}

	/**
	 * The headers every terminal response carries: no cache may keep it (the
	 * page hands a terminal its credential), and no search engine may list
	 * it (#2780).
	 *
	 * The address is deliberately not barred in robots.txt: a crawler that
	 * may not fetch the page never reads its noindex.
	 *
	 * @param string $content_type The response's content type.
	 * @param int    $status       The response's status.
	 * @return void
	 */
	private static function send_headers( string $content_type, int $status = 200 ): void {
		if ( headers_sent() ) {
			return;
		}
		nocache_headers();
		status_header( $status );
		foreach ( self::headers( $content_type ) as $name => $value ) {
			header( $name . ': ' . $value );
		}
	}

	/**
	 * The headers {@see self::send_headers()} sends after WordPress's own
	 * no-cache set.
	 *
	 * @param string $content_type The response's content type.
	 * @return array<string, string>
	 */
	public static function headers( string $content_type ): array {
		return array(
			'Content-Type'    => $content_type,
			'Cache-Control'   => 'no-store, no-cache, must-revalidate, max-age=0, private',
			'X-Robots-Tag'    => self::ROBOTS,
			'Referrer-Policy' => 'no-referrer',
		);
	}

	/**
	 * The terminal's web app manifest: full screen, landscape, scoped to the
	 * terminal so it never claims the site or the app.
	 *
	 * @return array<string, mixed>
	 */
	public static function manifest(): array {
		$start = (string) wp_parse_url( self::url(), PHP_URL_PATH );
		$query = (string) wp_parse_url( self::url(), PHP_URL_QUERY );
		$scope = self::pretty() ? $start : (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$name  = __( 'Check-in terminal', 'ffcertificate' );
		$site  = (string) get_bloginfo( 'name' );

		$manifest = array(
			'name'                 => '' === $site ? $name : $name . ' — ' . $site,
			'short_name'           => __( 'Terminal', 'ffcertificate' ),
			'id'                   => $start . ( '' === $query ? '' : '?' . $query ),
			'start_url'            => $start . ( '' === $query ? '' : '?' . $query ),
			'scope'                => '' === $scope ? '/' : $scope,
			'display'              => 'fullscreen',
			'display_override'     => array( 'fullscreen', 'standalone' ),
			// Any orientation: every screen fits a tablet held either way (#2822).
			'orientation'          => 'any',
			'background_color'     => self::BACKGROUND,
			'theme_color'          => self::BACKGROUND,
			'lang'                 => (string) get_bloginfo( 'language' ),
			'icons'                => array(),
			// The terminal names itself, so its install page can ask the
			// browser whether it is already installed (#2813); it is not
			// preferred over itself, so the browser still offers it.
			'related_applications' => array(
				array(
					'platform' => 'webapp',
					'url'      => self::manifest_url(),
				),
			),
		);
		foreach ( array( 192, 512 ) as $size ) {
			$icon                = (string) get_site_icon_url( $size );
			$manifest['icons'][] = '' !== $icon
				? array(
					'src'   => $icon,
					'sizes' => $size . 'x' . $size,
					'type'  => 'image/png',
				)
				: array(
					'src'     => self::bundled_icon_url( $size ),
					'sizes'   => $size . 'x' . $size,
					'type'    => 'image/png',
					'purpose' => 'any maskable',
				);
		}
		return $manifest;
	}

	/**
	 * The plugin's own terminal icon, for a site with no site icon (#2818):
	 * a browser installs no app whose manifest has no icon.
	 *
	 * @param int $size 192 or 512.
	 * @return string
	 */
	public static function bundled_icon_url( int $size ): string {
		return FFC_PLUGIN_URL . 'assets/img/terminal/terminal-icon-' . ( 512 === $size ? 512 : 192 ) . '.png';
	}

	/**
	 * The cache name the worker keeps the shell under: the plugin version,
	 * and on a site with SCRIPT_DEBUG the newest modification time of the
	 * shell's files, so a merge reaches the testes site without a release
	 * (#2783).
	 *
	 * @param bool|null $debug Whether SCRIPT_DEBUG is on; read from the constant when null.
	 * @return string
	 */
	public static function cache_name( ?bool $debug = null ): string {
		$debug = $debug ?? ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG );
		$name  = 'ffc-terminal-' . FFC_VERSION;
		if ( $debug ) {
			$newest = 0;
			foreach ( self::SHELL_FILES as $file ) {
				$time = is_file( FFC_PLUGIN_DIR . $file ) ? filemtime( FFC_PLUGIN_DIR . $file ) : false;
				if ( false !== $time && $time > $newest ) {
					$newest = $time;
				}
			}
			$name .= '.' . $newest;
		}
		return $name;
	}

	/**
	 * The service worker's script: its cache name, then the plugin's file.
	 *
	 * @return string
	 */
	public static function worker(): string {
		$file   = FFC_PLUGIN_DIR . 'assets/js/ffc-terminal-sw' . AssetHelper::asset_suffix() . '.js';
		$source = is_readable( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a file of the plugin's own, read from disk.
		return 'self.ffcTerminalCache = ' . wp_json_encode( self::cache_name() ) . ";\n" . $source;
	}

	/**
	 * The whole document.
	 *
	 * @return string
	 */
	public static function document(): string {
		self::enqueue();

		ob_start();
		echo '<!DOCTYPE html><html ' . get_language_attributes() . self::root_class() . '><head>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- get_language_attributes() returns a safe attribute string; root_class() returns one of two literals.
		echo '<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
		echo '<meta name="robots" content="noindex,nofollow,noarchive">';
		echo '<meta name="theme-color" content="' . esc_attr( self::BACKGROUND ) . '">';
		echo '<link rel="manifest" href="' . esc_url( self::manifest_url() ) . '">';
		echo '<title>' . esc_html__( 'Check-in terminal', 'ffcertificate' ) . ' — ' . esc_html( get_bloginfo( 'name' ) ) . '</title>';
		wp_print_styles( array( 'ffc-terminal-kiosk' ) );
		// The kiosk's own body class: it lays the install banner and the
		// kiosk out as one screen (#2910); the install page scrolls.
		echo '</head><body class="ffc-shortcode ffc-terminal-page ffc-terminal-kiosk-page">';
		$ffc_terminal_logo        = (string) get_site_icon_url( 96 );
		$ffc_terminal_install_url = self::install_url();
		include FFC_PLUGIN_DIR . 'templates/public/terminal/kiosk.php';
		// The whole queue, so Site PWA's device helpers, queued under a
		// handle of its own by the action in enqueue(), print with the
		// terminal's scripts (#3173).
		wp_print_scripts();
		echo '</body></html>';
		return (string) ob_get_clean();
	}

	/**
	 * The install page's whole document (#2813): public, no pairing, no
	 * credential, in the terminal's own look. Every state is in the markup
	 * and hidden; `ffc-terminal-install.js` shows the one that fits.
	 *
	 * @return string
	 */
	public static function install_document(): string {
		AssetHelper::enqueue_common_style();
		AssetHelper::enqueue_dark_mode();
		self::enqueue_sheet();
		self::enqueue_install_script();

		ob_start();
		echo '<!DOCTYPE html><html ' . get_language_attributes() . self::root_class() . '><head>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- get_language_attributes() returns a safe attribute string; root_class() returns one literal.
		echo '<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
		echo '<meta name="robots" content="noindex,nofollow,noarchive">';
		echo '<meta name="theme-color" content="' . esc_attr( self::BACKGROUND ) . '">';
		echo '<link rel="manifest" href="' . esc_url( self::manifest_url() ) . '">';
		echo '<title>' . esc_html__( 'Install the check-in terminal', 'ffcertificate' ) . ' — ' . esc_html( get_bloginfo( 'name' ) ) . '</title>';
		wp_print_styles( array( 'ffc-terminal-kiosk' ) );
		echo '</head><body class="ffc-shortcode ffc-terminal-page">';
		$ffc_terminal_logo        = (string) get_site_icon_url( 192 );
		$ffc_terminal_logo        = '' !== $ffc_terminal_logo ? $ffc_terminal_logo : self::bundled_icon_url( 192 );
		$ffc_terminal_url         = self::url();
		$ffc_terminal_install_url = self::install_url();
		include FFC_PLUGIN_DIR . 'templates/public/terminal/install.php';
		wp_print_scripts( array( 'ffc-terminal-install' ) );
		echo '</body></html>';
		return (string) ob_get_clean();
	}

	/**
	 * What the page and the install page show while Site PWA is not active
	 * (#3173): why the terminal is paused, in the install page's look, and a
	 * refresh that asks again every {@see self::RETRY_SECONDS} seconds, so a
	 * paired tablet opens the terminal on its own once the plugin is back.
	 *
	 * @return string
	 */
	public static function unavailable_document(): string {
		AssetHelper::enqueue_common_style();
		AssetHelper::enqueue_dark_mode();
		self::enqueue_sheet();

		ob_start();
		echo '<!DOCTYPE html><html ' . get_language_attributes() . self::root_class() . '><head>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- get_language_attributes() returns a safe attribute string; root_class() returns one literal.
		echo '<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
		echo '<meta name="robots" content="noindex,nofollow,noarchive">';
		echo '<meta http-equiv="refresh" content="' . esc_attr( (string) self::RETRY_SECONDS ) . '">';
		echo '<meta name="theme-color" content="' . esc_attr( self::BACKGROUND ) . '">';
		echo '<title>' . esc_html__( 'Check-in terminal', 'ffcertificate' ) . ' — ' . esc_html( get_bloginfo( 'name' ) ) . '</title>';
		wp_print_styles( array( 'ffc-terminal-kiosk' ) );
		echo '</head><body class="ffc-shortcode ffc-terminal-page">';
		$ffc_terminal_logo = (string) get_site_icon_url( 192 );
		$ffc_terminal_logo = '' !== $ffc_terminal_logo ? $ffc_terminal_logo : self::bundled_icon_url( 192 );
		include FFC_PLUGIN_DIR . 'templates/public/terminal/needs-site-pwa.php';
		echo '</body></html>';
		return (string) ob_get_clean();
	}

	/**
	 * What a phone sees when it opens a terminal's on-site sign-up code
	 * (#2968), in the install page's look: the event the code is for, or why
	 * the code was refused.
	 *
	 * @param array{terminal_id: int, target_type: string, target_id: int, key: int|string, issued_at: int, title: string}|\WP_Error $ffc_join_result What the code verified to.
	 * @return string
	 */
	public static function join_document( $ffc_join_result ): string {
		AssetHelper::enqueue_common_style();
		AssetHelper::enqueue_dark_mode();
		self::enqueue_sheet();

		ob_start();
		echo '<!DOCTYPE html><html ' . get_language_attributes() . self::root_class() . '><head>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- get_language_attributes() returns a safe attribute string; root_class() returns one literal.
		echo '<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
		echo '<meta name="robots" content="noindex,nofollow,noarchive">';
		echo '<title>' . esc_html__( 'Sign up at the event', 'ffcertificate' ) . ' — ' . esc_html( get_bloginfo( 'name' ) ) . '</title>';
		wp_print_styles( array( 'ffc-terminal-kiosk' ) );
		echo '</head><body class="ffc-shortcode ffc-terminal-page">';
		$ffc_terminal_logo = (string) get_site_icon_url( 192 );
		$ffc_terminal_logo = '' !== $ffc_terminal_logo ? $ffc_terminal_logo : self::bundled_icon_url( 192 );
		include FFC_PLUGIN_DIR . 'templates/public/terminal/join.php';
		echo '</body></html>';
		return (string) ob_get_clean();
	}

	/**
	 * Where a verified code sends the phone: the target's sign-up page with
	 * a pass for the terminal and the target, or '' when it has none.
	 *
	 * @param array{terminal_id: int, target_type: string, target_id: int, key: int|string, issued_at: int, title: string} $verified What the code verified to.
	 * @param int                                                                                                          $now      Unix time.
	 * @return string
	 */
	public static function join_target( array $verified, int $now ): string {
		$resolved = AttendanceTargetRegistry::terminal( $verified['key'] );
		$page     = null === $resolved ? null : AudienceTerminalJoinCode::join_page( $resolved['target'], $resolved['id'] );
		if ( null === $page ) {
			return '';
		}
		return add_query_arg(
			TerminalJoinPass::QUERY_VAR,
			rawurlencode( TerminalJoinPass::issue( $verified['terminal_id'], $verified['target_type'], $verified['target_id'], $page['form_id'], $now ) ),
			$page['url']
		);
	}

	/**
	 * The terminal's stylesheet, shared by the page and the install page.
	 *
	 * @return void
	 */
	private static function enqueue_sheet(): void {
		$suffix = AssetHelper::asset_suffix();
		wp_enqueue_style(
			'ffc-terminal-kiosk',
			FFC_PLUGIN_URL . "assets/css/ffc-terminal-kiosk{$suffix}.css",
			array( 'ffc-common' ),
			FFC_VERSION
		);
	}

	/**
	 * Writes into the boot note, while it is still shown, why the terminal
	 * did not start (#2910, #2912): a script error with its file and line, a
	 * script or sheet that did not load, a rejected promise, and, three
	 * seconds after the page loaded, which of the terminal's globals exist,
	 * the browser and its version, and the moment. It stays in the plugin: a
	 * photo of the note is how a terminal that will not start gets reported.
	 * Plain ES5, so it runs on whatever browser the terminal failed on.
	 */
	private const BOOT_ERROR_SCRIPT = '(function(w,d){function note(){var n=d.querySelector(\'[data-ffc-terminal-part="boot"]\');return n&&!n.hidden?n:null;}function add(t){var n=note();if(!n){return;}var c=d.createElement(\'code\');c.textContent=t;n.appendChild(c);}function file(u){return String(u||\'\').split(\'?\')[0].split(\'/\').pop();}w.addEventListener(\'error\',function(e){var t=e.target;if(t&&t!==w&&(t.src||t.href)){add(\'not loaded: \'+file(t.src||t.href));return;}add(String(e.message||\'error\')+(e.filename?\' (\'+file(e.filename)+\':\'+(e.lineno||0)+\')\':\'\'));},true);w.addEventListener(\'unhandledrejection\',function(e){add(\'rejected: \'+String(e.reason&&e.reason.message||e.reason));});w.addEventListener(\'load\',function(){w.setTimeout(function(){if(note()){add(\'ffcTerminal \'+(w.ffcTerminal?\'yes\':\'no\')+\' · FFC.PresenceVerifier \'+((w.FFC&&w.FFC.PresenceVerifier)?\'yes\':\'no\')+\' · FFC.Terminal \'+((w.FFC&&w.FFC.Terminal)?\'yes\':\'no\')+\' · \'+d.querySelectorAll(\'script\').length+\' scripts\');var u=String(w.navigator&&w.navigator.userAgent||\'\');var m=u.match(/(Chrome|Firefox|Version)\\/[0-9.]+/);add((m?m[0]:u.slice(0,80))+(/Android [0-9.]+/.test(u)?\' · \'+u.match(/Android [0-9.]+/)[0]:\'\')+\' · \'+new Date().toISOString());}},3000);});}(window,document));';

	/**
	 * The install script: the banner on the page, the states on the install
	 * page (#2813). It reads its words from the markup, so it needs no data.
	 *
	 * @return void
	 */
	private static function enqueue_install_script(): void {
		self::enqueue_page_script( 'ffc-terminal-install', array() );
	}

	/**
	 * Put one of the terminal's scripts in the page itself (#2912).
	 *
	 * The terminal's markup and its scripts change together, and the page is
	 * never cached (`send_headers()`), while a script served from its own address
	 * can be: a tablet with no account was handed a kiosk script days older
	 * than the page under the new `?ver=`, so it looked for a part the markup
	 * no longer had and stopped with a blank screen. Printed in the document,
	 * a script always matches the markup it arrived with, offline too, since
	 * the worker keeps the document. The handle has no source, so WordPress
	 * still prints its dependencies, its data and its inline scripts in order.
	 *
	 * @param string   $handle Handle, which is also the file's name under `assets/js/`.
	 * @param string[] $deps   Handles printed first.
	 * @param string   $path   The file relative to the plugin, for one not named by its handle (a vendored bundle), or ''.
	 * @phpstan-param non-empty-string $handle
	 * @phpstan-param array<non-empty-string> $deps
	 * @return void
	 */
	private static function enqueue_page_script( string $handle, array $deps, string $path = '' ): void {
		// Registered with no source (`false`), then enqueued: WordPress
		// registers a handle only when it has a source or is registered
		// explicitly, so enqueueing with an empty source prints nothing at all
		// (#2918).
		wp_register_script( $handle, false, $deps, FFC_VERSION, true );
		wp_enqueue_script( $handle );
		$file = FFC_PLUGIN_DIR . ( '' !== $path ? $path : 'assets/js/' . $handle . AssetHelper::asset_suffix() . '.js' );
		$code = is_readable( $file ) ? (string) file_get_contents( $file ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A file of the plugin's own, read from disk.
		if ( '' === $code ) {
			return;
		}
		// The file's name in what an error reports, so the boot note says which
		// script stopped (#2910).
		wp_add_inline_script( $handle, $code . "\n//# sourceURL=" . $handle . '.js' );
	}

	/**
	 * Register the page's sheet and script, and what the script needs.
	 *
	 * @return void
	 */
	private static function enqueue(): void {
		// Site PWA's device helpers (#3173): the camera reader and the screen
		// kept on. First, so the library is in the queue ahead of the page's
		// own scripts.
		AppDevice::request();
		AssetHelper::enqueue_common_style();
		// Registered for the palette guard; the page prints the dark class itself
		// and never the toggle, so the site's setting cannot turn it light.
		AssetHelper::enqueue_dark_mode();

		self::enqueue_sheet();
		self::enqueue_install_script();

		self::enqueue_page_script( 'ffc-presence-verifier', array() );
		// Before the terminal's own scripts (#2910): an error while they load
		// or start is written into the boot note, so a terminal that cannot
		// start says why on its own screen, where the team can photograph it.
		wp_add_inline_script( 'ffc-presence-verifier', self::BOOT_ERROR_SCRIPT, 'before' );
		// The on-site sign-up code (#2968): the terminal signs it and draws
		// its QR offline, so both scripts are in the page.
		self::enqueue_page_script( 'ffc-terminal-qrcodegen', array(), 'libs/js/qrcodegen-' . FFC_QRCODEGEN_VERSION . '.min.js' );
		self::enqueue_page_script( 'ffc-terminal-join', array() );
		self::enqueue_page_script( 'ffc-terminal-kiosk', array( 'ffc-presence-verifier', 'ffc-terminal-join', 'ffc-terminal-qrcodegen' ) );
		wp_localize_script(
			'ffc-terminal-kiosk',
			'ffcTerminal',
			array(
				'rest'     => esc_url_raw( rest_url( AudienceTerminalRestController::NAMESPACE . '/' . AudienceTerminalRestController::REST_BASE . '/' ) ),
				'presence' => esc_url_raw( rest_url( AudiencePresenceRestController::NAMESPACE . '/' . AudiencePresenceRestController::REST_BASE . '/' ) ),
				'camera'   => self::camera_allowed(),
				// The device helpers' files, the QR decoder they load on a
				// browser without a reader of its own included, which the
				// worker keeps for a terminal offline (#3173).
				'device'   => AppDevice::assets(),
				'worker'   => self::worker_url(),
				// The shell version this page opened with (#3001): an answer
				// naming another one means a release reached the site.
				'shell'    => self::cache_name(),
				// The REST routes each base answers under, which the terminal
				// signs every request with (#3000).
				'routes'   => array(
					'rest'     => '/' . AudienceTerminalRestController::NAMESPACE . '/' . AudienceTerminalRestController::REST_BASE . '/',
					'presence' => '/' . AudiencePresenceRestController::NAMESPACE . '/' . AudiencePresenceRestController::REST_BASE . '/',
				),
				// The address a sign-up code opens on a phone (#2968).
				'joinBase' => esc_url_raw( home_url( '/' ) ),
				'strings'  => array(
					'offlinePairing'    => __( 'This terminal is offline. Pairing it needs a connection; once paired, it reads codes offline.', 'ffcertificate' ),
					'storage'           => __( 'This browser cannot keep the terminal\'s pairing. Allow this site to store data, or use another browser.', 'ffcertificate' ),
					'paired'            => __( 'Terminal paired.', 'ffcertificate' ),
					'failed'            => __( 'The terminal could not reach the site. Check the connection and try again.', 'ffcertificate' ),
					/* translators: %d: number of events */
					'events'            => __( 'Events: %d', 'ffcertificate' ),
					/* translators: %s: date and time */
					'until'             => __( 'Works until %s', 'ffcertificate' ),
					'expired'           => __( 'This terminal\'s pairing has ended. An operator pairs it again at the lock.', 'ffcertificate' ),
					// A terminal that cannot prove it is itself (#3000): its
					// readings stay on the tablet until it is paired again.
					'pairAgain'         => __( 'This terminal must be paired again. Its readings stay on the tablet and are sent once an operator pairs it at the lock.', 'ffcertificate' ),
					'noKey'             => __( 'This browser could not make the terminal\'s key. Allow this site to store data, reload the page and try again.', 'ffcertificate' ),
					'revoked'           => __( 'This terminal was revoked. The readings it took before that were sent. An operator pairs it again at the lock.', 'ffcertificate' ),
					/* translators: %s: the operator's short name, such as Maria S. */
					'operator'          => __( 'Unlocked by %s.', 'ffcertificate' ),
					/* translators: %d: seconds between this terminal's clock and the site's */
					'clockOff'          => __( 'This terminal\'s clock was %d s off the site\'s. Readings follow the site\'s clock; set the device\'s date and time to automatic.', 'ffcertificate' ),
					'ended'             => __( 'Terminal ended. An operator pairs it again at the lock.', 'ffcertificate' ),
					/* translators: %s: time left, such as 0:48 */
					'joinLeft'          => __( 'The code changes every 30 s. Back to reading in %s.', 'ffcertificate' ),
					'queued'            => __( 'Saved. It is sent to the site when the connection returns.', 'ffcertificate' ),
					/* translators: Offline: this person's reading for this event is already waiting to be sent. */
					'alreadyQueued'     => __( 'Already saved on this terminal.', 'ffcertificate' ),
					/* translators: %d: number of readings waiting to be sent */
					'queue'             => __( 'Readings waiting to be sent: %d', 'ffcertificate' ),
					/* translators: %d: number of readings sent */
					'sent'              => __( 'Readings sent: %d', 'ffcertificate' ),
					'nowChecking'       => __( 'Checking in now', 'ffcertificate' ),
					'nextEvent'         => __( 'Next event', 'ffcertificate' ),
					/* translators: %s: time check-in closes */
					'openUntil'         => __( 'Check-in open until %s', 'ffcertificate' ),
					'notOpen'           => __( 'Check-in opens when the organiser opens it.', 'ffcertificate' ),
					/* translators: %s: date and time check-in opens */
					'opensAt'           => __( 'Check-in opens at %s', 'ffcertificate' ),
					'noEvents'          => __( 'No more events on this terminal.', 'ffcertificate' ),
					'idleRefused'       => __( 'Terminal without events. An operator must release it first.', 'ffcertificate' ),
					'unpairedRefused'   => __( 'This terminal is not paired. An operator pairs it first, at the lock.', 'ffcertificate' ),
					'terminalTitle'     => __( 'Check-in terminal', 'ffcertificate' ),
					'notPaired'         => __( 'Not paired', 'ffcertificate' ),
					/* translators: %s: time check-in closes */
					'checkinUntil'      => __( 'check-in until %s', 'ffcertificate' ),
					/* translators: 1: people present, 2: people enrolled */
					'present'           => __( '%1$d of %2$d present', 'ffcertificate' ),
					/* translators: %d: people present */
					'presentOnly'       => __( '%d present', 'ffcertificate' ),
					/* translators: %s: time check-in opens */
					'opensIn'           => __( 'Check-in opens at %s, in', 'ffcertificate' ),
					'readyTitle'        => __( 'Hold your phone\'s QR code to the reader', 'ffcertificate' ),
					'readyLead'         => __( 'Open the app, tap Presence and show the screen to the reader.', 'ffcertificate' ),
					'cameraTitle'       => __( 'Show your phone\'s QR code to the camera', 'ffcertificate' ),
					'cameraLead'        => __( 'Hold the screen inside the frame, a hand\'s width from the tablet.', 'ffcertificate' ),
					'recordedTitle'     => __( 'Attendance recorded', 'ffcertificate' ),
					'alreadyTitle'      => __( 'Already recorded', 'ffcertificate' ),
					'queuedTitle'       => __( 'Attendance saved', 'ffcertificate' ),
					'refusedTitle'      => __( 'Not recorded', 'ffcertificate' ),
					'recordedDetail'    => __( 'The certificate is in the app after the event.', 'ffcertificate' ),
					'openBadge'         => __( 'Not enrolled beforehand', 'ffcertificate' ),
					'openDetail'        => __( 'Open event: your attendance counts as usual and shows to the organisers as attendance without enrolment.', 'ffcertificate' ),
					'help'              => __( 'Still a problem? Ask the team at the help desk.', 'ffcertificate' ),
					/* translators: %d: seconds left */
					'nextPerson'        => __( 'Next person in %d s', 'ffcertificate' ),
					/* translators: %d: seconds left */
					'unlockWait'        => __( 'Back to reading on its own in %d s', 'ffcertificate' ),
					'connIdle'          => __( 'Connected · no reading waiting', 'ffcertificate' ),
					/* translators: %d: readings waiting to be sent */
					'connQueue'         => __( 'Connected · %d readings to send', 'ffcertificate' ),
					/* translators: %d: readings kept on the terminal */
					'connOffline'       => __( 'Offline · %d readings saved here', 'ffcertificate' ),
					'connCamera'        => __( 'front camera', 'ffcertificate' ),
					'setup'             => array(
						/* translators: %s: the operator's short name, such as Maria S. */
						'operator'       => __( 'Operator: %s', 'ffcertificate' ),
						/* translators: 1: items chosen, 2: the most a terminal may hold */
						'count'          => __( '%1$d of %2$d chosen', 'ffcertificate' ),
						'full'           => __( 'Full', 'ffcertificate' ),
						'kindEvent'      => __( 'Event', 'ffcertificate' ),
						'kindForm'       => __( 'Certificate', 'ffcertificate' ),
						'listEvent'      => __( 'Next 7 days', 'ffcertificate' ),
						'listPlace'      => __( 'At this place, next 7 days', 'ffcertificate' ),
						'noneEvent'      => __( 'No event or certificate form in the next 7 days takes the terminal.', 'ffcertificate' ),
						'nonePlace'      => __( 'Nothing at this place in the next 7 days takes the terminal yet. What is created for it later joins on its own.', 'ffcertificate' ),
						/* translators: 1: the item it overlaps, 2: the time that item closes */
						'overlap'        => __( 'Crosses %1$s: it starts when that one closes, at %2$s.', 'ffcertificate' ),
						'chooseLocation' => __( 'Choose a place.', 'ffcertificate' ),
					),
					'checkouts'         => array(
						/* translators: %d: people who still owe a check-out */
						'pending' => __( 'Still to check out: %d', 'ffcertificate' ),
						'none'    => __( 'Nobody owes a check-out.', 'ffcertificate' ),
						/* translators: %d: people who checked out */
						'done'    => __( 'Checked out: %d', 'ffcertificate' ),
						/* translators: %s: time of the check-in */
						'since'   => __( 'In at %s', 'ffcertificate' ),
						/* translators: 1: time of the check-in, 2: time of the check-out */
						'inOut'   => __( 'In at %1$s · out at %2$s', 'ffcertificate' ),
					),
					'queueEdit'         => array(
						'now'           => __( 'Now', 'ffcertificate' ),
						'remove'        => __( 'Remove', 'ffcertificate' ),
						'confirmRemove' => __( 'Tap again to remove', 'ffcertificate' ),
						/* translators: %s: GPS location name */
						'follows'       => __( 'Follows %s: what is created for this place joins on its own, and what ends leaves.', 'ffcertificate' ),
						'add'           => __( 'Add', 'ffcertificate' ),
						'full'          => __( 'Full', 'ffcertificate' ),
						'saved'         => __( 'Events updated.', 'ffcertificate' ),
						/* translators: 1: events on this terminal, 2: the most it may hold */
						'summary'       => __( '%1$d of %2$d events', 'ffcertificate' ),
						'max'           => AudienceTerminalPairing::MAX_BOOKINGS,
					),
					/* translators: 1: the ticket code typed, 2: seconds left to show the QR */
					'ticketHeld'        => __( 'Ticket %1$s · show your QR within %2$d s', 'ffcertificate' ),
					'ticketEmpty'       => __( 'Type the code of your ticket.', 'ffcertificate' ),
					'queuedCertificate' => __( 'Attendance recorded. The certificate reaches your app when the terminal syncs.', 'ffcertificate' ),
					'pausedLead'        => __( 'This form asks for a ticket, which the terminal checks with the site, and the terminal is offline.', 'ffcertificate' ),
					'pausedMenu'        => __( 'Reading is paused: the form on screen asks for a ticket, which needs the connection. Restore it and reading resumes on its own.', 'ffcertificate' ),
					'ticketFirst'       => __( 'This form asks for a ticket. Type its code first, then show your QR.', 'ffcertificate' ),
					'titles'            => array(
						'ffc_terminal_issued'              => __( 'Certificate issued', 'ffcertificate' ),
						'ffc_terminal_checked_in'          => __( 'Check-in recorded', 'ffcertificate' ),
						'ffc_terminal_checked_out'         => __( 'Check-out recorded', 'ffcertificate' ),
						'ffc_terminal_checkout_early'      => __( 'Not time for the check-out yet', 'ffcertificate' ),
						'ffc_terminal_checkout_closed'     => __( 'Check-out closed', 'ffcertificate' ),
						'ffc_terminal_already_issued'      => __( 'Certificate already issued', 'ffcertificate' ),
						'ffc_terminal_awaiting_data'       => __( 'Attendance recorded', 'ffcertificate' ),
						'ffc_terminal_ticket_required'     => __( 'Ticket needed', 'ffcertificate' ),
						'ffc_terminal_ticket_refused'      => __( 'Ticket not accepted', 'ffcertificate' ),
						'ffc_terminal_ticket_offline'      => __( 'Ticket needs the connection', 'ffcertificate' ),
						'ffc_terminal_certificate_queued'  => __( 'Attendance recorded', 'ffcertificate' ),
						'ffc_terminal_not_today'           => __( 'No check-in today', 'ffcertificate' ),
						'ffc_terminal_path_off'            => __( 'No terminal check-in', 'ffcertificate' ),
						'ffc_terminal_window_not_open'     => __( 'Check-in not open yet', 'ffcertificate' ),
						'ffc_terminal_window_closed'       => __( 'Check-in closed', 'ffcertificate' ),
						'ffc_terminal_not_enrolled'        => __( 'Not enrolled', 'ffcertificate' ),
						'ffc_terminal_other_event'         => __( 'Another event', 'ffcertificate' ),
						'ffc_terminal_failed'              => __( 'Not saved', 'ffcertificate' ),
						'ffc_presence_code_stale'          => __( 'Code expired', 'ffcertificate' ),
						'ffc_presence_code_future'         => __( 'Check the phone\'s clock', 'ffcertificate' ),
						'ffc_presence_code_revoked'        => __( 'Phone replaced', 'ffcertificate' ),
						'ffc_presence_attestation_expired' => __( 'Activation expired', 'ffcertificate' ),
						'ffc_presence_ticket_expired'      => __( 'Ticket expired', 'ffcertificate' ),
						'ffc_presence_ticket_mismatch'     => __( 'Ticket for someone else', 'ffcertificate' ),
						'ffc_presence_code_malformed'      => __( 'Code not recognised', 'ffcertificate' ),
						'ffc_presence_code_signature'      => __( 'Code not recognised', 'ffcertificate' ),
						'invalid'                          => __( 'Code not recognised', 'ffcertificate' ),
						'full'                             => __( 'Terminal full', 'ffcertificate' ),
					),
					'wakeUnsupported'   => __( 'This browser cannot keep the screen on. Set the device\'s screen timeout so the screen does not turn off during the event.', 'ffcertificate' ),
					'check'             => array(
						'secureLabel'       => __( 'Secure page (HTTPS)', 'ffcertificate' ),
						'cameraLabel'       => __( 'Camera reading', 'ffcertificate' ),
						'wakeLabel'         => __( 'Screen kept on', 'ffcertificate' ),
						'browserLabel'      => __( 'Browser', 'ffcertificate' ),
						'screenLabel'       => __( 'Visible screen', 'ffcertificate' ),
						'yes'               => __( 'Yes', 'ffcertificate' ),
						'no'                => __( 'No', 'ffcertificate' ),
						'cameraOn'          => __( 'Supported and allowed', 'ffcertificate' ),
						'cameraOff'         => __( 'Supported, but off in Scheduling → Settings → Check-in', 'ffcertificate' ),
						'cameraInsecure'    => __( 'Needs HTTPS', 'ffcertificate' ),
						'cameraUnsupported' => __( 'Not supported by this browser', 'ffcertificate' ),
						'wakeActive'        => __( 'Active', 'ffcertificate' ),
						'wakeAvailable'     => __( 'Supported, not active now', 'ffcertificate' ),
						'wakeUnsupported'   => __( 'Not supported by this browser', 'ffcertificate' ),
					),
					'camera'            => array(
						'ready'       => __( 'The browser asks for permission to use the camera. Allow it, then hold the presence code inside the frame.', 'ffcertificate' ),
						'reading'     => __( 'Hold the presence code inside the frame.', 'ffcertificate' ),
						'insecure'    => __( 'The camera needs this page to be served over HTTPS. Use a reader connected to the device.', 'ffcertificate' ),
						'unsupported' => __( 'This browser cannot read QR codes with the camera. Use a reader connected to the device.', 'ffcertificate' ),
						'ask'         => __( 'To read presence codes with this device\'s camera, tap Use the camera. The browser asks once: choose Allow. A connected reader works without it.', 'ffcertificate' ),
						'denied'      => __( 'The camera was not allowed. Allow it in the browser\'s site settings, or use a reader connected to the device.', 'ffcertificate' ),
						// Where a refused camera is allowed again, by platform
						// and by browser tab or installed app (#2954).
						'how'         => array(
							'Ios'        => __( 'On iPhone or iPad: tap the "AA" button in the address bar → Website Settings → Camera → Allow.', 'ffcertificate' ),
							'Android'    => __( 'On Android Chrome: tap the padlock in the address bar → Permissions → Camera → Allow.', 'ffcertificate' ),
							'Desktop'    => __( 'On a computer: click the padlock in the address bar → Site settings → Camera → Allow.', 'ffcertificate' ),
							'IosApp'     => __( 'In the app on iPhone or iPad: Settings → Apps → Safari → Camera → Allow.', 'ffcertificate' ),
							'AndroidApp' => __( 'In the app on Android: touch and hold the app\'s icon → App info → Permissions (or Site settings) → Camera → Allow.', 'ffcertificate' ),
						),
						'failed'      => __( 'The camera could not be started. Use a reader connected to the device.', 'ffcertificate' ),
						'asleep'      => __( 'The camera is resting after a minute without a code. Tap Use the camera to read again; a connected reader keeps working.', 'ffcertificate' ),
					),
					'offline'           => array(
						'invalid'                          => __( 'This is not a valid presence code. Show the code on the phone again.', 'ffcertificate' ),
						'ffc_presence_code_stale'          => __( 'This presence code is old. Show the code on the phone again.', 'ffcertificate' ),
						'ffc_presence_code_future'         => __( 'This presence code is dated in the future. Check the phone\'s clock.', 'ffcertificate' ),
						'ffc_presence_code_revoked'        => __( 'This phone was replaced or revoked. Activate the new one in the app.', 'ffcertificate' ),
						'ffc_presence_attestation_expired' => __( 'This presence code has expired. Open the app while online to renew it.', 'ffcertificate' ),
						'ffc_presence_ticket_expired'      => __( 'The event ticket in this presence code has expired.', 'ffcertificate' ),
						'ffc_presence_ticket_mismatch'     => __( 'The event ticket in this presence code is for another person or event.', 'ffcertificate' ),
						'ffc_terminal_other_event'         => __( 'This code is for an event this terminal does not check in. Choose this event on the phone, or use the terminal at its entrance.', 'ffcertificate' ),
						'full'                             => __( 'This terminal cannot keep more readings offline. Connect it to the internet to send them.', 'ffcertificate' ),
					),
				),
			)
		);
	}

	/**
	 * The dark theme's class on the root element, always (#2780).
	 *
	 * A terminal is a display at an entrance, read from a step away in any
	 * light, so it uses the dark palette whatever the site's Dark Mode
	 * setting says, as the approved design does. The palette is the plugin's
	 * own dark theme, so the contrast guards measure it.
	 *
	 * @return string
	 */
	private static function root_class(): string {
		return ' class="ffc-dark-mode"';
	}
}
