<?php
/**
 * This side of the contract with Site PWA (rpgmem/site-pwa) (#2871).
 *
 * Site PWA reads this plugin defensively, through `class_exists()` and
 * `is_callable()`, and this plugin reaches Site PWA through hooks that do
 * nothing when the other plugin is absent. So a rename here breaks nothing
 * visibly: the app falls back to its own defaults, and no test in either
 * repository fails. This test pins the names Site PWA depends on, read from
 * the source as text, so it loads no class and stubs nothing.
 *
 * This plugin offers its look through Site PWA's source filters
 * (`Shortcodes\AppLook`, #2873), and the source id `ffc` is a value Site PWA
 * stores, so it is pinned too. Site PWA no longer reads any class of this
 * plugin by name (rpgmem/site-pwa#49, #2877).
 *
 * It pins this side only and cannot see the other repository; the two run
 * together in `.github/scripts/site-pwa-integration-check.php` (#2875). The contract is written down in
 * `.claude/rules/pwa-contract.md`; a red test here means the contract moved,
 * so change both sides together, never just the expectation.
 *
 * @package FreeFormCertificate\Tests\Unit
 */

declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * @coversNothing
 */
final class SitePwaContractTest extends TestCase {

	/**
	 * Reads a repository file.
	 *
	 * @param string $path Path relative to the root.
	 * @return string
	 */
	private static function source( string $path ): string {
		$file = dirname( __DIR__, 2 ) . '/' . $path;
		self::assertFileExists( $file, $path . ' moved: update the contract in .claude/rules/pwa-contract.md and Site PWA.' );
		return (string) file_get_contents( $file );
	}

	/**
	 * Every Dark Mode value the settings accept is one `AppLook` maps to the
	 * app's words, and the other way round. A value added to one list and not
	 * the other reaches the app as null, and the app falls back to `auto` in
	 * silence.
	 */
	public function test_dark_mode_values_and_the_look_map_agree(): void {
		$save = self::source( 'includes/admin/class-ffc-settings-save-handler.php' );
		$this->assertSame( 1, preg_match( '/\$allowed_modes\s*=\s*array\(([^)]*)\)/', $save, $m ), 'The save handler no longer lists the Dark Mode values.' );
		preg_match_all( "/'([a-z]+)'/", $m[1], $allowed );

		$look = self::source( 'includes/shortcodes/class-ffc-app-look.php' );
		$this->assertSame( 1, preg_match( '/private const SCHEMES = array\((.*?)\);/s', $look, $n ), 'AppLook no longer maps the Dark Mode values.' );
		preg_match_all( "/'([a-z]+)'\s*=>/", $n[1], $mapped );

		$this->assertSame( $allowed[1], $mapped[1], 'AppLook::SCHEMES must map exactly the Dark Mode values the settings accept.' );
	}

	/**
	 * The root class `AppLook` offers the app is the one this plugin's dark palette hangs off.
	 */
	public function test_the_dark_palette_hangs_off_the_class_the_look_offers(): void {
		$this->assertMatchesRegularExpression( "/public const DARK_ROOT_CLASS = 'ffc-dark-mode';/", self::source( 'includes/shortcodes/class-ffc-app-look.php' ) );
		$this->assertStringContainsString( "classList.add('ffc-dark-mode')", self::source( 'assets/js/ffc-dark-mode.js' ) );
		$this->assertMatchesRegularExpression( '/:root\.ffc-dark-mode\s*\{/', self::source( 'assets/css/ffc-common.css' ) );
	}

	/**
	 * The hooks this plugin registers on Site PWA, each with the arity Site PWA passes.
	 *
	 * @return array<string, array{0: string, 1: string, 2: int}>
	 */
	public static function hooks(): array {
		return array(
			'register screens, dashboard' => array( 'includes/shortcodes/class-ffc-dashboard-app-screens.php', 'site_pwa_register_screens', 2 ),
			'register screens, audience'  => array( 'includes/audience/class-ffc-audience-app-screens.php', 'site_pwa_register_screens', 2 ),
			'profile line'                => array( 'includes/shortcodes/class-ffc-dashboard-app-screens.php', 'site_pwa_profile_line', 2 ),
			'details screen'              => array( 'includes/shortcodes/class-ffc-dashboard-app-screens.php', 'site_pwa_details_screen', 1 ),
			'preference sections'         => array( 'includes/shortcodes/class-ffc-dashboard-app-screens.php', 'site_pwa_preference_sections', 2 ),
			'home'                        => array( 'includes/shortcodes/class-ffc-app-home.php', 'site_pwa_home', 3 ),
			'home, recruitment call'      => array( 'includes/recruitment/class-ffc-recruitment-app-home.php', 'site_pwa_home', 3 ),
			'badge'                       => array( 'includes/shortcodes/class-ffc-app-badge.php', 'site_pwa_badge', 3 ),
			'lock required'               => array( 'includes/audience/class-ffc-audience-app-screens.php', 'site_pwa_lock_required', 2 ),
			'identity sources'            => array( 'includes/shortcodes/class-ffc-app-look.php', 'site_pwa_identity_sources', 1 ),
			'scheme sources'              => array( 'includes/shortcodes/class-ffc-app-look.php', 'site_pwa_scheme_sources', 1 ),
			'dark root classes'           => array( 'includes/shortcodes/class-ffc-app-look.php', 'site_pwa_dark_root_classes', 1 ),
			'contrast root classes'       => array( 'includes/shortcodes/class-ffc-app-look.php', 'site_pwa_contrast_root_classes', 1 ),
			'post actions'                => array( 'includes/frontend/class-ffc-frontend.php', 'site_pwa_post_actions', 2 ),
			'push types'                  => array( 'includes/core/class-ffc-app-push.php', 'site_pwa_push_types', 1 ),
			'notice segments'             => array( 'includes/audience/class-ffc-audience-notice-segments.php', 'site_pwa_notice_segments', 1 ),
		);
	}

	/**
	 * Each consumer still registers its hook with the arguments Site PWA passes.
	 *
	 * @dataProvider hooks
	 *
	 * @param string $path  The consumer.
	 * @param string $hook  The Site PWA hook.
	 * @param int    $arity The arguments Site PWA passes.
	 */
	public function test_each_consumer_registers_its_hook( string $path, string $hook, int $arity ): void {
		$tail = 1 === $arity ? '(?:,\s*10\s*,\s*1\s*)?\)\s*;' : ',\s*10\s*,\s*' . $arity . '\s*\)';
		$this->assertMatchesRegularExpression(
			'/add_(?:action|filter)\(\s*\'' . preg_quote( $hook, '/' ) . '\'\s*,\s*array\(\s*(?:self::class|\$this)\s*,\s*\'[a-z_]+\'\s*\)\s*' . $tail . '/',
			self::source( $path ),
			$hook . ' is no longer registered with ' . $arity . ' arguments in ' . $path . '.'
		);
	}

	/**
	 * The source id is stored in Site PWA's settings, and the root class names this plugin's palette.
	 */
	public function test_the_look_keeps_its_stored_source_id_and_root_class(): void {
		$src = self::source( 'includes/shortcodes/class-ffc-app-look.php' );
		$this->assertMatchesRegularExpression( "/public const SOURCE_ID = 'ffc';/", $src, 'Site PWA stores this id as the chosen source; renaming it drops every site back to the app defaults.' );
		$this->assertMatchesRegularExpression( "/public const DARK_ROOT_CLASS = 'ffc-dark-mode';/", $src );
		foreach ( array( "'accent'", "'radius'", "'control_radius'", "'light'", "'dark'", "'auto'" ) as $key ) {
			$this->assertStringContainsString( $key, $src, 'AppLook answers in Site PWA\'s shapes; ' . $key . ' is one of their keys or values.' );
		}
	}

	/**
	 * The URL filter is applied, not registered: this plugin asks Site PWA for the in-app URL.
	 */
	public function test_the_agenda_asks_the_app_for_its_url(): void {
		$this->assertStringContainsString( "apply_filters( 'site_pwa_app_url'", self::source( 'includes/shortcodes/class-ffc-agenda-app-screen.php' ) );
	}

	/**
	 * The e-mail toggles are a block of the app's one Notifications section
	 * (site-pwa#131): they name its id as their `parent`, the id Site PWA
	 * owns as `Frame::NOTIFICATIONS_SECTION`.
	 */
	public function test_the_email_toggles_join_the_apps_notifications_section(): void {
		$src = self::source( 'includes/shortcodes/class-ffc-dashboard-app-screens.php' );
		$this->assertMatchesRegularExpression( "/'parent'\s*=>\s*'notifications'/", $src );
		$this->assertSame( 'ffc-email', \FreeFormCertificate\Shortcodes\DashboardAppScreens::EMAIL_PREFERENCES );
	}

	/**
	 * Push notifications (#3093): sent through the action Site PWA hooks,
	 * with the three arguments it reads, the message keys it reads, and a
	 * screen id this plugin registers for every kind.
	 */
	public function test_push_goes_through_site_pwas_action_and_opens_registered_screens(): void {
		$src = self::source( 'includes/core/class-ffc-app-push.php' );
		$this->assertMatchesRegularExpression( '/do_action\(\s*\'site_pwa_push\',\s*\$ids,\s*\$message,\s*\$kind\s*\)/', $src );
		foreach ( array( "'title'", "'body'", "'url'", "'tag'", "'label'", "'description'", "'default'" ) as $key ) {
			$this->assertStringContainsString( $key, $src, $key . ' is a key Site PWA reads' );
		}
		$registered = self::source( 'includes/shortcodes/class-ffc-dashboard-app-screens.php' ) . self::source( 'includes/audience/class-ffc-audience-app-screens.php' );
		foreach ( \FreeFormCertificate\Core\AppPush::SCREENS as $kind => $screen ) {
			$this->assertMatchesRegularExpression( "/'" . preg_quote( $screen, '/' ) . "'\s*=>\s*array\(/", $registered, $kind . ' opens a screen this plugin registers' );
		}
	}

	/**
	 * The device helpers (#3173): the names Site PWA hooks and reads live in
	 * `Core\AppDevice` alone, every page that reaches the device goes
	 * through it, and the browser half calls the helpers by the names the
	 * app publishes on `window.SitePwa`.
	 */
	public function test_the_device_helpers_go_through_site_pwas_hooks(): void {
		$src = self::source( 'includes/core/class-ffc-app-device.php' );
		$this->assertStringContainsString( "ACTION = 'site_pwa_device';", $src );
		$this->assertStringContainsString( "API_FILTER = 'site_pwa_device_api';", $src );
		$this->assertStringContainsString( "ASSETS_FILTER = 'site_pwa_device_assets';", $src );
		$this->assertStringContainsString( 'API_VERSION = 1;', $src, 'window.SitePwa.api this plugin was written for' );
		foreach ( array( 'includes/audience/class-ffc-audience-terminal-page.php', 'includes/audience/class-ffc-audience-admin-attendance.php' ) as $path ) {
			$this->assertStringContainsString( 'AppDevice::request()', self::source( $path ), $path . ' loads the helpers' );
		}
		$kiosk = self::source( 'assets/js/ffc-terminal-kiosk.js' );
		foreach ( array( "supports('keepAwake')", "supports('qrReader')", '.keepAwake(', '.qrReader(', '.isAwake(' ) as $call ) {
			$this->assertStringContainsString( $call, $kiosk, 'the terminal calls ' . $call );
		}
		$projection = self::source( 'assets/js/ffc-audience-attendance.js' );
		foreach ( array( "supports('kiosk')", '.kiosk(', '.keepAwake(' ) as $call ) {
			$this->assertStringContainsString( $call, $projection, 'the projection calls ' . $call );
		}
	}

	/**
	 * The terminal answers under the app's path (#3237): it reads Site PWA's
	 * routes by name, guarded, so without the app it keeps its own address.
	 */
	public function test_the_terminal_names_the_apps_routes_for_its_short_address(): void {
		$src = self::source( 'includes/audience/class-ffc-audience-terminal-page.php' );
		$this->assertStringContainsString( "'\\\\SitePwa\\\\App\\\\Routes'", $src, 'the class name Site PWA ships' );
		$this->assertStringContainsString( 'is_callable( $call )', $src, 'an older or absent app leaves the terminal at its own address' );
		$this->assertStringContainsString( 'call_user_func( $call, \'home\' )', $src, 'the app\'s home route' );
	}

	/**
	 * The "complete your certificate" link opens the app's Certificates
	 * screen (#2936): it reads Site PWA's routes by name, guarded, and the
	 * screen id it appends is the one this plugin registers.
	 */
	public function test_the_completion_link_names_the_apps_routes_and_the_certificates_screen(): void {
		$src = self::source( 'includes/frontend/class-ffc-certificate-completion-link.php' );
		$this->assertStringContainsString( "'\\\\SitePwa\\\\App\\\\Routes'", $src, 'the class name Site PWA ships' );
		$this->assertStringContainsString( 'is_callable( $routes )', $src, 'an older or absent app falls back to the form page' );
		$this->assertStringContainsString( "'s/' . self::APP_SCREEN . '/'", $src, 'the screen address docs/screens.md documents' );
		$this->assertMatchesRegularExpression(
			"/'" . \FreeFormCertificate\Frontend\CertificateCompletionLink::APP_SCREEN . "'\s*=>\s*array\(/",
			self::source( 'includes/shortcodes/class-ffc-dashboard-app-screens.php' ),
			'the screen it opens is registered under that id'
		);
	}

	/**
	 * Every consumer speaks the same contract version, and it is the one Site PWA ships.
	 */
	public function test_every_consumer_speaks_api_version_one(): void {
		foreach ( array(
			'includes/shortcodes/class-ffc-dashboard-app-screens.php',
			'includes/audience/class-ffc-audience-app-screens.php',
			'includes/shortcodes/class-ffc-app-home.php',
		) as $path ) {
			$this->assertMatchesRegularExpression(
				'/public\s+const\s+API_VERSION\s*=\s*1\s*;/',
				self::source( $path ),
				$path . ' moved off contract version 1; Site PWA raises it only for a breaking change, so adapt both sides together.'
			);
		}
	}
}
