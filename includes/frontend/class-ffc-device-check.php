<?php
/**
 * DeviceCheck
 *
 * The "Test my device" mode of the verification page (#2040).
 *
 * `[ffc_verification]` shows this instead of its form when the URL carries
 * `?ffc_device_check=1`, so the test lives on a page the site already has,
 * inside its theme, with no route of its own. It lists the checks a form runs
 * before it is used (secure connection, browser, cookies, location, PDF) and
 * `assets/js/ffc-device-check.js` writes each result into the page. Nothing is
 * sent or stored, and the position is never shown: only how precise it is.
 *
 * The verification form links here from its footer, and the test's script
 * and stylesheet load only in this mode.
 *
 * @package FreeFormCertificate\Frontend
 */

declare(strict_types=1);

namespace FreeFormCertificate\Frontend;

use FreeFormCertificate\Core\Button;
use FreeFormCertificate\Core\Captcha\AltchaCaptcha;
use FreeFormCertificate\Core\Captcha\CaptchaProvider;
use FreeFormCertificate\Core\Icons;
use FreeFormCertificate\Core\Notice;
use FreeFormCertificate\Core\RequestInput;
use FreeFormCertificate\Core\WindowThrottle;
use FreeFormCertificate\Core\GeolocationSettingsReader;
use FreeFormCertificate\Core\RateLimitSettingsReader;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders and wires the device test.
 */
final class DeviceCheck {

	/**
	 * The query argument that switches the verification page to the test.
	 */
	public const QUERY_VAR = 'ffc_device_check';

	/**
	 * The AJAX action of the test's one server request (#2064).
	 */
	public const AJAX_ACTION = 'ffc_device_check_ping';

	/**
	 * Transient prefix of the ping's per-address counter: `ffc_` with no
	 * leading underscore, so the uninstall sweep matches it.
	 */
	private const PING_PREFIX = 'ffc_dcping_';

	/**
	 * Radius, in metres, of the area the location row grades a reading
	 * against (#2074): a common size for a school or an office building.
	 */
	public const REFERENCE_RADIUS = 50;

	/**
	 * The checks, in the order shown, each with its icon: the network, the
	 * browser, the forms' protections, the device's settings, the display,
	 * and the PDF last, as the step a form ends with (#2062).
	 *
	 * @var array<string, string>
	 */
	private const CHECKS = array(
		'secure'     => 'lock',
		'connection' => 'wifi',
		'server'     => 'server',
		'browser'    => 'monitor',
		'mode'       => 'phone',
		'cookies'    => 'cookie',
		'storage'    => 'database',
		'captcha'    => 'robot',
		'device'     => 'id-card',
		'clock'      => 'clock',
		'locale'     => 'globe',
		'location'   => 'map-pin',
		'screen'     => 'layout',
		'theme'      => 'palette',
		'pdf'        => 'file',
	);

	/**
	 * The sections the rows are drawn in, each a collapsible `<details>`
	 * with its icon and its rows, in the order of CHECKS (#2065).
	 *
	 * @var array<string, array{icon: string, checks: list<string>}>
	 */
	private const GROUPS = array(
		'network'     => array(
			'icon'   => 'network',
			'checks' => array( 'secure', 'connection', 'server' ),
		),
		'browser'     => array(
			'icon'   => 'monitor',
			'checks' => array( 'browser', 'mode', 'cookies', 'storage' ),
		),
		'protections' => array(
			'icon'   => 'shield',
			'checks' => array( 'captcha', 'device' ),
		),
		'device'      => array(
			'icon'   => 'clock',
			'checks' => array( 'clock', 'locale', 'location' ),
		),
		'display'     => array(
			'icon'   => 'layout',
			'checks' => array( 'screen', 'theme' ),
		),
		'pdf'         => array(
			'icon'   => 'file',
			'checks' => array( 'pdf' ),
		),
	);

	/**
	 * Register the test's server request, for visitors and signed-in users
	 * alike: the test runs for both (#2064).
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( self::class, 'handle_ping' ) );
		add_action( 'wp_ajax_nopriv_' . self::AJAX_ACTION, array( self::class, 'handle_ping' ) );
	}

	/**
	 * Whether this request asks for the test.
	 *
	 * @return bool
	 */
	public static function requested(): bool {
		return '1' === RequestInput::get_get_string( self::QUERY_VAR );
	}

	/**
	 * Where the test's "Back to certificate verification" leads: the
	 * verification page on the site, or nowhere inside Site PWA's app
	 * (#2958), whose own Back already returns to the screen the person
	 * came from, Preferences, and where the link would leave the app for a
	 * page in the site's theme. The app is asked through its own
	 * `Frame::active()`, guarded, so an older or absent app keeps the link.
	 *
	 * @param string $page_url The verification page's address.
	 * @param string $frame    Site PWA's frame class; a test names its own.
	 */
	public static function back_url( string $page_url, string $frame = '\\SitePwa\\App\\Frame' ): string {
		$active = array( $frame, 'active' );
		return class_exists( $frame ) && is_callable( $active ) && true === call_user_func( $active ) ? '' : $page_url;
	}

	/**
	 * The address of the test on a verification page.
	 *
	 * @param string $page_url The verification page's address.
	 * @return string
	 */
	public static function url( string $page_url ): string {
		return add_query_arg( self::QUERY_VAR, '1', remove_query_arg( 'token', $page_url ) );
	}

	/**
	 * The checks' labels, keyed as the rows are.
	 *
	 * @return array<string, string>
	 */
	private static function labels(): array {
		return array(
			'secure'     => __( 'Secure connection', 'ffcertificate' ),
			'server'     => __( 'Server requests', 'ffcertificate' ),
			'browser'    => __( 'Browser', 'ffcertificate' ),
			'mode'       => __( 'Mode', 'ffcertificate' ),
			'cookies'    => __( 'Cookies', 'ffcertificate' ),
			'storage'    => __( 'Local storage', 'ffcertificate' ),
			'captcha'    => __( 'Captcha', 'ffcertificate' ),
			'device'     => __( 'Device ID', 'ffcertificate' ),
			'clock'      => __( 'Device clock', 'ffcertificate' ),
			'locale'     => __( 'Time zone and language', 'ffcertificate' ),
			'location'   => __( 'Device location', 'ffcertificate' ),
			'screen'     => __( 'Screen', 'ffcertificate' ),
			'connection' => __( 'Connection', 'ffcertificate' ),
			'theme'      => __( 'Theme', 'ffcertificate' ),
			'pdf'        => __( 'PDF download', 'ffcertificate' ),
		);
	}

	/**
	 * The sections' names, keyed as GROUPS is.
	 *
	 * @return array<string, string>
	 */
	private static function group_labels(): array {
		return array(
			'network'     => __( 'Network', 'ffcertificate' ),
			'browser'     => __( 'Browser', 'ffcertificate' ),
			'protections' => __( 'Form protections', 'ffcertificate' ),
			'device'      => __( 'Device settings', 'ffcertificate' ),
			'display'     => __( 'Display', 'ffcertificate' ),
			'pdf'         => __( 'PDF download', 'ffcertificate' ),
		);
	}

	/**
	 * The test's markup.
	 *
	 * @param string $back_url Where "Back to verification" leads.
	 * @return string
	 */
	public static function render( string $back_url = '' ): string {
		$labels   = self::labels();
		$sections = self::group_labels();
		$groups   = '';
		foreach ( self::GROUPS as $group => $spec ) {
			$rows = '';
			foreach ( $spec['checks'] as $key ) {
				$rows .= '<li class="ffc-device-check-row is-info" data-ffc-check="' . esc_attr( $key ) . '">'
					. '<span class="ffc-device-check-label">' . Icons::svg( self::CHECKS[ $key ], 18 ) . esc_html( $labels[ $key ] ) . '</span>'
					. '<span class="ffc-device-check-result">' . esc_html__( 'Checking…', 'ffcertificate' ) . '</span>'
					. '</li>';
			}
			// The location is read only when the visitor asks, so its
			// button sits with its row (#2065).
			$extra = 'device' === $group ? '<div class="ffc-device-check-group-actions">' . Button::html(
				array(
					'label'    => __( 'Test my location', 'ffcertificate' ),
					'category' => 'primary',
					'icon'     => 'map-pin',
					'class'    => 'ffc-device-check-locate',
				)
			) . '</div>' : '';
			// A native <details>: the sections open and close without the
			// test's script, which a blocker may have stopped (#2065).
			$groups .= '<details class="ffc-device-check-group" data-ffc-group="' . esc_attr( $group ) . '">'
				. '<summary class="ffc-device-check-summary">'
				. '<span class="ffc-device-check-group-name">' . Icons::svg( $spec['icon'], 18 ) . esc_html( $sections[ $group ] ) . '</span>'
				. '<span class="ffc-device-check-chip is-info">' . esc_html__( 'Checking…', 'ffcertificate' ) . '</span>'
				. '<span class="ffc-device-check-chevron">' . Icons::svg( 'chevron-down', 18 ) . '</span>'
				. '</summary>'
				. '<ul class="ffc-device-check-list">' . $rows . '</ul>'
				. $extra
				. '</details>';
		}

		$html  = '<div class="ffc-shortcode ffc-device-check">';
		$html .= '<h2 class="ffc-device-check-title">' . Icons::svg( 'monitor', 24 ) . esc_html__( 'Test my device', 'ffcertificate' ) . '</h2>';
		$html .= '<p class="ffc-device-check-intro">' . esc_html__( 'This page runs the checks a form runs before it is used and shows each result. It sends one request to the server, to see whether a request gets through, and stores nothing; your position is never sent or shown: only how precise it is.', 'ffcertificate' ) . '</p>';
		$html .= '<noscript>' . Notice::render( 'warning', 'warning', __( 'JavaScript is off in this browser. The forms need it: turn it on and reload this page.', 'ffcertificate' ), '', array( 'hook' => BrowserGate::NOSCRIPT_HOOK ) ) . '</noscript>';
		// Shown by the stylesheet alone when the test's script has not
		// started after a while: a blocker that stops the script cannot be
		// reported by the script (#2062).
		$html .= '<div class="ffc-device-check-stalled">' . Notice::render(
			'warning',
			'warning',
			__( 'Reload the page. If this message comes back, a content or script blocker, or an optimization of this site, is stopping the plugin\'s scripts: turn the blocker off for this site or open the page in another browser. The forms will not work here until it does.', 'ffcertificate' ),
			__( 'The test could not run in this browser', 'ffcertificate' ),
			array(
				'hook' => 'device-check-stalled',
				'role' => 'alert',
			)
		) . '</div>';
		// The overall verdict, drawn by the script from the rows (#2062).
		$html .= '<div class="ffc-device-check-verdict" aria-live="polite"></div>';
		$html .= '<div class="ffc-device-check-groups">' . $groups . '</div>';
		$html .= '<div class="ffc-device-check-actions">';
		$html .= Button::html(
			array(
				'label' => __( 'Copy the results', 'ffcertificate' ),
				'icon'  => 'copy',
				'class' => 'ffc-device-check-copy',
			)
		);
		$html .= '</div>';
		$html .= '<p class="ffc-device-check-help">' . esc_html__( 'To ask for help, send a screenshot of this page or paste the copied results.', 'ffcertificate' ) . '</p>';
		if ( '' !== $back_url ) {
			$html .= '<p class="ffc-device-check-back"><a href="' . esc_url( $back_url ) . '">' . esc_html__( 'Back to certificate verification', 'ffcertificate' ) . '</a></p>';
		}
		$html .= '</div>';

		return $html;
	}

	/**
	 * The strings the script writes into the rows.
	 *
	 * @return array<string, string>
	 */
	public static function strings(): array {
		return array(
			'secureYes'              => __( 'Yes', 'ffcertificate' ),
			'secureNo'               => __( 'No: the browser gives no location here, and forms that ask for it will stop.', 'ffcertificate' ),
			/* translators: %s: the kind of device (iPhone or iPad, Android, computer). */
			'browserOk'              => __( 'Ordinary browser (%s)', 'ffcertificate' ),
			// Where the test runs (#2956): a support reader learns from one
			// screenshot whether the settings are reached through the app.
			'modeApp'                => __( 'Installed app', 'ffcertificate' ),
			'modeTab'                => __( 'Browser tab', 'ffcertificate' ),
			/* translators: 1: the browser's name and version, such as "Chrome (v. 129.0.6668.81)", 2: the kind of device (iPhone or iPad, Android, computer). */
			'browserNamed'           => __( '%1$s — %2$s', 'ffcertificate' ),
			/* translators: %s: the kind of device (iPhone or iPad, Android, computer), after the app's name when it is known. */
			'browserInApp'           => __( 'An app\'s own browser (%s): the location and downloads often fail. Open the page in the phone\'s browser.', 'ffcertificate' ),
			'cookiesYes'             => __( 'Allowed', 'ffcertificate' ),
			'cookiesNo'              => __( 'Blocked: sending a form may fail.', 'ffcertificate' ),
			'locationGranted'        => __( 'Allowed', 'ffcertificate' ),
			'locationPrompt'         => __( 'Not decided yet: the browser will ask.', 'ffcertificate' ),
			'locationDenied'         => __( 'Blocked: allow it in the browser settings.', 'ffcertificate' ),
			'locationUnknown'        => __( 'The browser does not say until it asks.', 'ffcertificate' ),
			'noGeolocation'          => __( 'This browser cannot give a location.', 'ffcertificate' ),
			'accuracyReading'        => __( 'Reading your location…', 'ffcertificate' ),
			/* translators: 1: margin of error in metres, 2: seconds the reading took. */
			'accuracyPrecise'        => __( 'About %1$s m (precise), read in %2$s s', 'ffcertificate' ),
			/* translators: 1: margin of error in metres, 2: seconds the reading took. */
			'accuracyWeak'           => __( 'About %1$s m (low precision, but accepted), read in %2$s s', 'ffcertificate' ),
			/* translators: 1: margin of error in metres, 2: seconds the reading took. */
			'accuracyTooWeak'        => __( 'About %1$s m (too imprecise to confirm the area), read in %2$s s', 'ffcertificate' ),
			'accuracyDenied'         => __( 'Refused by the browser or by you.', 'ffcertificate' ),
			'accuracyFailed'         => __( 'Could not be read: move to an open area and try again.', 'ffcertificate' ),
			'accuracyTimeout'        => __( 'Took too long: move to an open area and try again.', 'ffcertificate' ),
			'pdfYes'                 => __( 'Supported: this browser can build and save the PDF.', 'ffcertificate' ),
			/* translators: %s: the browser features that are missing. */
			'pdfNo'                  => __( 'Not supported: missing %s.', 'ffcertificate' ),
			'copied'                 => __( 'Copied', 'ffcertificate' ),
			'copyFailed'             => __( 'Could not copy: take a screenshot instead.', 'ffcertificate' ),
			'deviceIos'              => __( 'iPhone or iPad', 'ffcertificate' ),
			'deviceAndroid'          => __( 'Android', 'ffcertificate' ),
			'deviceDesktop'          => __( 'computer', 'ffcertificate' ),
			'deviceOff'              => __( 'Not used on this site: the device limit is off.', 'ffcertificate' ),
			'deviceNone'             => __( 'Not available in this browser: it needs a secure connection and a recent browser.', 'ffcertificate' ),
			'deviceReading'          => __( 'Reading the device signals…', 'ffcertificate' ),
			/* translators: 1: short device code, 2: signals read, 3: signals the site uses. */
			'deviceStable'           => __( '%1$s · %2$s of %3$s signals · stable', 'ffcertificate' ),
			/* translators: 1: short device code, 2: signals read, 3: signals the site uses, 4: the signals that changed. */
			'deviceUnstable'         => __( '%1$s · %2$s of %3$s signals · changes on each read: %4$s', 'ffcertificate' ),
			'deviceFailed'           => __( 'The device signals could not be read.', 'ffcertificate' ),
			/* translators: 1: the theme shown (Light or Dark), 2: the site's setting, 3: the system preference. */
			'themeResult'            => __( '%1$s (site: %2$s; system: %3$s)', 'ffcertificate' ),
			'themeLight'             => __( 'Light', 'ffcertificate' ),
			'themeDark'              => __( 'Dark', 'ffcertificate' ),
			'themeSiteOff'           => __( 'always light', 'ffcertificate' ),
			'themeSiteOn'            => __( 'always dark', 'ffcertificate' ),
			'themeSiteAuto'          => __( 'follows the system', 'ffcertificate' ),
			'themeSystemDark'        => __( 'dark', 'ffcertificate' ),
			'themeSystemLight'       => __( 'light', 'ffcertificate' ),
			'themeSystemNone'        => __( 'not stated', 'ffcertificate' ),
			'storageYes'             => __( 'Allowed', 'ffcertificate' ),
			'storageNo'              => __( 'Blocked (a private window?): the "already submitted" notice and "Continue anyway" will not be remembered.', 'ffcertificate' ),
			'captchaYes'             => __( 'Supported', 'ffcertificate' ),
			/* translators: %s: the browser features that are missing. */
			'captchaNo'              => __( 'Not supported: missing %s. A form whose captcha is ALTCHA only cannot be sent.', 'ffcertificate' ),
			'clockReading'           => __( 'Comparing with the server…', 'ffcertificate' ),
			/* translators: %s: the difference, such as "2 s". */
			'clockOk'                => __( 'Correct (differs by %s)', 'ffcertificate' ),
			/* translators: %s: how far ahead, such as "7 min". */
			'clockAhead'             => __( 'Ahead by %s: date windows and the captcha may fail. Set the clock to automatic.', 'ffcertificate' ),
			/* translators: %s: how far behind, such as "7 min". */
			'clockBehind'            => __( 'Behind by %s: date windows and the captcha may fail. Set the clock to automatic.', 'ffcertificate' ),
			'clockUnknown'           => __( 'Could not compare with the server.', 'ffcertificate' ),
			/* translators: 1: viewport width × height, 2: screen width × height, 3: pixel density. */
			'screenResult'           => __( 'Window %1$s · screen %2$s · density %3$s×', 'ffcertificate' ),
			/* translators: 1: the network medium, such as "Wi-Fi", 2: the speed class, such as "Fast (like 4G or better)"; either may say it is not reported. */
			'connectionType'         => __( 'Online/Speed: %1$s / %2$s', 'ffcertificate' ),
			'connectionTypeUnknown'  => __( 'Connection type not reported', 'ffcertificate' ),
			'connectionSpeedUnknown' => __( 'Connection speed not reported', 'ffcertificate' ),
			'connectionWifi'         => __( 'Wi-Fi', 'ffcertificate' ),
			'connectionCellular'     => __( 'Mobile data', 'ffcertificate' ),
			'connectionEthernet'     => __( 'Wired', 'ffcertificate' ),
			'connectionBluetooth'    => __( 'Bluetooth', 'ffcertificate' ),
			'connectionOther'        => __( 'Other network', 'ffcertificate' ),
			'speedFast'              => __( 'Fast (like 4G or better)', 'ffcertificate' ),
			'speedSlow'              => __( 'Slow (like 3G)', 'ffcertificate' ),
			'speedVerySlow'          => __( 'Very slow (like 2G)', 'ffcertificate' ),
			'speedSlowest'           => __( 'Very slow (below 2G)', 'ffcertificate' ),
			'connectionOffline'      => __( 'Offline', 'ffcertificate' ),
			/* translators: 1: what is being checked, 2: seconds left. */
			'pendingCountdown'       => __( '%1$s (%2$s s)', 'ffcertificate' ),
			/* translators: %s: the seconds the check was given. */
			'pendingTimeout'         => __( 'No answer after %s s: reload the page to test again.', 'ffcertificate' ),
			'locationChecking'       => __( 'Asking the browser…', 'ffcertificate' ),
			'helpLabel'              => __( 'How to fix it', 'ffcertificate' ),
			'helpSecure'             => __( 'Open the site by its address starting with https://. If that address does not open, tell the site administrator.', 'ffcertificate' ),
			'helpInApp'              => __( 'Open the app\'s menu (⋮ or ···) and choose "Open in browser" or "Open in Safari". Or copy this page\'s address and paste it into Chrome, Safari, Firefox or Edge.', 'ffcertificate' ),
			'helpCookies'            => __( 'Allow cookies for this site in the browser\'s settings (Privacy or Site settings → Cookies), or leave the private (incognito) window.', 'ffcertificate' ),
			'helpStorage'            => __( 'Leave the private (incognito) window, or allow site data for this site in the browser\'s settings.', 'ffcertificate' ),
			'helpCaptcha'            => __( 'Update the browser, or use an up-to-date Chrome, Safari, Firefox or Edge, and open the site by its https:// address.', 'ffcertificate' ),
			'helpDeviceNone'         => __( 'Open the site by its https:// address in an up-to-date browser, and allow its scripts: a content blocker can stop them.', 'ffcertificate' ),
			'helpDeviceUnstable'     => __( 'A privacy setting or extension changes these signals on every read (the fingerprint protection of Brave, Firefox or Safari, for instance). A form with a device limit may then not recognise this device: use a browser without that protection, or ask the site administrator.', 'ffcertificate' ),
			'helpClock'              => __( 'Set the date, time and time zone to automatic in the device\'s settings (Date and time → Set automatically), then reload this page.', 'ffcertificate' ),
			'helpLocationIos'        => __( 'Turn on Settings → Privacy & Security → Location Services, then set the browser (Safari or Chrome) to "While Using the App". In Safari also tap "aA" next to the address → Website Settings → Location → Allow. Reload this page.', 'ffcertificate' ),
			'helpLocationAndroid'    => __( 'Turn on the phone\'s Location in the quick settings. Then tap the icon next to the address → Permissions (or Site settings) → Location → Allow, and reload this page.', 'ffcertificate' ),
			'helpLocationDesktop'    => __( 'Click the icon next to the address → Site settings (or Permissions) → Location → Allow, and reload this page. On Windows and macOS, the system\'s location services must be on too.', 'ffcertificate' ),
			// The installed app has no address bar (#2956).
			'helpLocationIosApp'     => __( 'Turn on Settings → Privacy & Security → Location Services, then set Safari Websites to "While Using the App". Close the app and open it again.', 'ffcertificate' ),
			'helpLocationAndroidApp' => __( 'Turn on the phone\'s Location in the quick settings. Then touch and hold the app\'s icon → App info → Permissions (or Site settings) → Location → Allow, and open the app again.', 'ffcertificate' ),
			'helpLocationAppSwitch'  => __( 'In the app, open More → Preferences and turn on Location under This device. If it is on already, allow location for the app in the phone\'s settings and try again.', 'ffcertificate' ),
			'helpNoGeolocation'      => __( 'Use an up-to-date Chrome, Safari, Firefox or Edge: this browser cannot give a location.', 'ffcertificate' ),
			'helpAccuracy'           => __( 'Turn on the device\'s location with high accuracy (Google Location Accuracy on Android, Precise Location on iPhone), go outdoors or near a window, wait a few seconds and test again.', 'ffcertificate' ),
			/* translators: %s: radius in metres of the reference area the test grades against. */
			'helpAccuracyWeak'       => __( 'In an area of %s m your location would be accepted, but with low precision. For more precision, turn on precise location or use your phone.', 'ffcertificate' ),
			/* translators: %s: radius in metres of the reference area the test grades against. */
			'helpAccuracyTooWeak'    => __( 'With this precision, a form with an area of %s m cannot confirm where you are, and access depends on the form\'s policy. Turn on precise location (Google Location Accuracy on Android, Precise Location on iPhone) or use a phone with GPS.', 'ffcertificate' ),
			'helpPdf'                => __( 'Update the browser, or use an up-to-date Chrome, Safari, Firefox or Edge.', 'ffcertificate' ),
			'helpOffline'            => __( 'Connect to the internet (Wi-Fi or mobile data) and reload this page.', 'ffcertificate' ),
			'helpDataSaver'          => __( 'Data saver is on: some scripts may not load. Turn it off (Lite mode) in the browser\'s or the phone\'s settings, then reload this page.', 'ffcertificate' ),
			'helpConnectionIos'      => __( 'iOS gives no browser these details. This does not affect the forms.', 'ffcertificate' ),
			'helpConnectionBrowser'  => __( 'This browser does not give these details. This does not affect the forms.', 'ffcertificate' ),
			'serverReading'          => __( 'Sending a test request…', 'ffcertificate' ),
			/* translators: %s: milliseconds the request took. */
			'serverOk'               => __( 'Reached, answered in %s ms', 'ffcertificate' ),
			/* translators: %s: the HTTP status code. */
			'serverRefused'          => __( 'Refused by the server or a firewall (code %s): sending a form will fail.', 'ffcertificate' ),
			'serverBlocked'          => __( 'Did not reach the server: sending a form will fail.', 'ffcertificate' ),
			'helpServerRefused'      => __( 'A firewall or security service in front of the site refused the request. Try another network (mobile data instead of Wi-Fi, or the other way round); if it keeps failing, send the copied results to the site administrator.', 'ffcertificate' ),
			'helpServerBlocked'      => __( 'A content blocker, a VPN or the network stopped the request. Turn the blocker off for this site, or try another network, and reload this page.', 'ffcertificate' ),
			/* translators: %s: how long to wait, such as "7 min". */
			'serverLimited'          => __( 'Too many tests from this network: wait %s, then reload the page.', 'ffcertificate' ),
			'helpServerLimited'      => __( 'The site limits how often one network can run this test. Wait, then reload this page. If a whole room is testing at once, ask the site administrator to raise the limit.', 'ffcertificate' ),
			/* translators: 1: milliseconds the request took, 2: the version the page was built with, 3: the version the site runs. */
			'serverStale'            => __( 'Reached in %1$s ms, but this page is an old copy (version %2$s; the site runs %3$s).', 'ffcertificate' ),
			'helpServerStale'        => __( 'The page came from an old copy kept in a cache. Reload it; if this message comes back, the site administrator should purge the site\'s cache.', 'ffcertificate' ),
			'deviceBlocked'          => __( 'Did not load: a content or script blocker may be stopping it.', 'ffcertificate' ),
			'helpDeviceBlocked'      => __( 'Turn the content or script blocker off for this site (or add the site to its allowed list) and reload this page. A form with a device limit cannot be sent while it is blocked.', 'ffcertificate' ),
			'captchaNotLoaded'       => __( 'Did not load: a content or script blocker may be stopping it. The forms cannot be sent.', 'ffcertificate' ),
			'helpCaptchaBlocked'     => __( 'Turn the content or script blocker off for this site (or add the site to its allowed list) and reload this page.', 'ffcertificate' ),
			/* translators: 1: the permission's answer, 2: the precision read. */
			'locationWithAccuracy'   => __( '%1$s · %2$s', 'ffcertificate' ),
			'locationTodo'           => __( 'precision not tested yet', 'ffcertificate' ),
			'verdictTodoTitle'       => __( 'One step left', 'ffcertificate' ),
			'verdictTodo'            => __( 'Press "Test my location" under Device settings to finish the test.', 'ffcertificate' ),
			/* translators: %s: how many checks passed. */
			'chipOk'                 => __( '%s OK', 'ffcertificate' ),
			'chipFailOne'            => __( '1 failure', 'ffcertificate' ),
			/* translators: %s: how many checks failed. */
			'chipFailMany'           => __( '%s failures', 'ffcertificate' ),
			'chipWarnOne'            => __( '1 warning', 'ffcertificate' ),
			/* translators: %s: how many checks warn. */
			'chipWarnMany'           => __( '%s warnings', 'ffcertificate' ),
			'chipChecking'           => __( 'Checking…', 'ffcertificate' ),
			'chipTodo'               => __( 'Test pending', 'ffcertificate' ),
			'verdictChecking'        => __( 'Running the checks…', 'ffcertificate' ),
			'verdictOkTitle'         => __( 'This device is ready', 'ffcertificate' ),
			'verdictOk'              => __( 'Every check passed: the forms should work here.', 'ffcertificate' ),
			'verdictWarnTitle'       => __( 'Ready, with warnings', 'ffcertificate' ),
			'verdictWarn'            => __( 'The forms should work, but the items in yellow may get in the way. Open "How to fix it" on each one.', 'ffcertificate' ),
			'verdictFailTitle'       => __( 'The forms may not work here', 'ffcertificate' ),
			'verdictFail'            => __( 'Fix the items in red: open "How to fix it" on each one, then reload this page.', 'ffcertificate' ),
			/* translators: %s: the plugin's version. */
			'summaryVersion'         => __( 'Plugin version: %s', 'ffcertificate' ),
			/* translators: %s: the captcha mode. */
			'summaryCaptcha'         => __( 'Captcha mode: %s', 'ffcertificate' ),
			'captchaModeMath'        => __( 'math question', 'ffcertificate' ),
			'captchaModeAltcha'      => __( 'ALTCHA', 'ffcertificate' ),
			'captchaModeBoth'        => __( 'ALTCHA with a math question when JavaScript is off', 'ffcertificate' ),
			/* translators: %s: on or off. */
			'summaryDeviceLimit'     => __( 'Device limit: %s', 'ffcertificate' ),
			'summaryOn'              => __( 'on', 'ffcertificate' ),
			'summaryOff'             => __( 'off', 'ffcertificate' ),
		);
	}

	/**
	 * Answer the test's server request (#2064): the server's clock, for the
	 * clock row, and the plugin's version, which the script compares with
	 * the version the page was built with to spot an old cached page.
	 *
	 * Nonce-free on purpose: a cached page carries a stale nonce, and the
	 * answer is nothing a visitor could not read off any response header.
	 * What it costs is a WordPress boot, which is what the per-address
	 * counter bounds; over it the answer is a 429 with the seconds to wait.
	 *
	 * @return void
	 */
	public static function handle_ping(): void {
		// A cached answer would report a stale clock and a stale version.
		nocache_headers();

		$window = RateLimitSettingsReader::device_check_window();
		if ( ! WindowThrottle::take( self::PING_PREFIX, RateLimitSettingsReader::device_check_cap(), $window, RateLimitSettingsReader::device_check_counts_unresolved() ) ) {
			wp_send_json_error( array( 'retryAfter' => WindowThrottle::seconds_left( $window ) ), 429 );
		}

		wp_send_json_success(
			array(
				'time'    => time(),
				'version' => FFC_VERSION,
			)
		);
	}

	/**
	 * Enqueue the test's stylesheet and script. Called by the front-end
	 * enqueuer only when the verification page is in this mode, after it has
	 * enqueued the palette and the pre-flight queue the script reads.
	 *
	 * @return void
	 */
	public static function enqueue_assets(): void {
		$s = \FreeFormCertificate\Core\AssetHelper::asset_suffix();
		wp_enqueue_style( 'ffc-device-check', FFC_PLUGIN_URL . "assets/css/ffc-device-check{$s}.css", array( 'ffc-common' ), FFC_VERSION );
		// The device ID row reads the collector the forms use, when the
		// device limit has loaded it on this page (#2054).
		$deps = array( 'ffc-core', 'ffc-preflight' );
		if ( wp_script_is( 'ffc-device-signals', 'enqueued' ) ) {
			$deps[] = 'ffc-device-signals';
		}
		// The captcha row asks whether the ALTCHA widget defined itself, so
		// the page loads the bundle the forms use, before the script (#2062).
		// Only the bundle: the test never draws a challenge.
		$captcha = CaptchaProvider::resolve()->id();
		if ( 'math' !== $captcha ) {
			if ( ! wp_script_is( 'ffc-altcha', 'registered' ) ) {
				AltchaCaptcha::register_assets();
			}
			$deps[] = 'ffc-altcha';
		}
		wp_enqueue_script( 'ffc-device-check', FFC_PLUGIN_URL . "assets/js/ffc-device-check{$s}.js", $deps, FFC_VERSION, true );
		wp_localize_script(
			'ffc-device-check',
			'ffcDeviceCheck',
			array(
				'captcha' => $captcha,
				'ping'    => array(
					'url'    => admin_url( 'admin-ajax.php' ),
					'action' => self::AJAX_ACTION,
				),
				// The forms' precision settings, against a reference area, so
				// the location row grades a reading as a form would (#2074).
				'geo'     => array(
					'reference' => self::REFERENCE_RADIUS,
					'weakShare' => GeolocationSettingsReader::gps_weak_share(),
					'tolerance' => GeolocationSettingsReader::gps_accuracy_tolerance(),
				),
				'strings' => self::strings(),
			)
		);
	}
}
