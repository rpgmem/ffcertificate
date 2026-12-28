<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use FreeFormCertificate\Audience\AudienceAppScreens;
use FreeFormCertificate\Audience\AudiencePresenceDeviceCookie;
use FreeFormCertificate\Audience\AudienceScheduleRepository;
use FreeFormCertificate\SelfScheduling\NextFreeSlot;
use FreeFormCertificate\Shortcodes\AgendaAppScreen;
use FreeFormCertificate\Shortcodes\CertificatesAppScreen;
use FreeFormCertificate\Shortcodes\DashboardAppScreens;
use FreeFormCertificate\Shortcodes\VerifyAppScreen;
use FreeFormCertificate\Tests\Support\CallLog;
use FreeFormCertificate\Tests\Support\FakeCredentials;
use FreeFormCertificate\Tests\Support\FakeTerminalTables;
use PHPUnit\Framework\TestCase;

/**
 * The FFC screens registered with the Site PWA app (#2750): only through
 * the app's action, only the ones this person may open, with the contract
 * version checked.
 *
 * @covers \FreeFormCertificate\Shortcodes\DashboardAppScreens
 * @covers \FreeFormCertificate\Shortcodes\AgendaAppScreen
 * @covers \FreeFormCertificate\Shortcodes\CertificatesAppScreen
 * @covers \FreeFormCertificate\Shortcodes\VerifyAppScreen
 * @covers \FreeFormCertificate\Audience\AudienceAppScreens
 * @covers \FreeFormCertificate\Audience\AudiencePresenceDeviceCookie
 * @covers \FreeFormCertificate\Audience\AudienceScheduleRepository
 */
class AppScreensTest extends TestCase {

	/** @var array<string, mixed> The `ffc_settings` option. */
	private array $settings = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		// The offered forms prime their meta in one read (#2985).
		Functions\when( 'update_meta_cache' )->justReturn( true );
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html_x' )->returnArg();
		Functions\when( 'esc_html_e' )->alias( static function ( $text ) {
			echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- test stub.
		} );
		Functions\when( 'admin_url' )->alias( static fn ( $path = '' ) => 'https://example.com/wp-admin/' . $path );
		Functions\when( 'get_option' )->alias( fn ( $key, $default = false ) => 'ffc_settings' === $key ? $this->settings : $default );
		Functions\when( 'wp_cache_get' )->justReturn( false );
		Functions\when( 'wp_cache_set' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'get_user_by' )->justReturn( (object) array( 'ID' => 7 ) );
		Functions\when( 'user_can' )->justReturn( false );
		$this->settings = array(
			'module_recruitment_enabled'    => false,
			'module_reregistration_enabled' => false,
			'module_audiences_enabled'      => false,
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * A registry double that records what was added.
	 */
	private function registry(): object {
		return new class() {
			/** @var array<string, array<string, mixed>> */
			public array $added = array();

			/**
			 * @param array<string, mixed> $args Screen arguments.
			 */
			public function add( string $id, array $args ): bool {
				$this->added[ $id ] = $args;
				return true;
			}
		};
	}

	public function test_both_classes_hook_only_the_apps_action(): void {
		$hooks = array();
		Functions\when( 'add_action' )->alias(
			static function ( $hook, $callback, $priority = 10, $args = 1 ) use ( &$hooks ) {
				$hooks[] = array( $hook, $callback, $args );
				return true;
			}
		);

		DashboardAppScreens::init();
		AudienceAppScreens::init();

		$this->assertSame( 10, has_filter( 'site_pwa_profile_line', array( DashboardAppScreens::class, 'profile_line' ) ), 'the line under the name on More' );
		$this->assertSame( 10, has_filter( 'site_pwa_details_screen', array( DashboardAppScreens::class, 'details_screen' ) ), 'My details opens Profile (site-pwa#56)' );
		$this->assertSame( 10, has_filter( 'site_pwa_preference_sections', array( DashboardAppScreens::class, 'preference_sections' ) ), 'the message toggles in Preferences (site-pwa#66)' );
		$this->assertSame( 10, has_filter( 'map_meta_cap', array( AudienceAppScreens::class, 'map_app_caps' ) ), 'the operator screens wait for presence (#2828)' );
		$this->assertSame( 10, has_filter( 'site_pwa_lock_required', array( AudienceAppScreens::class, 'lock_required' ) ), 'operators must lock the app (#2830)' );
		$this->assertSame(
			array(
				array( 'site_pwa_register_screens', array( DashboardAppScreens::class, 'register' ), 2 ),
				array( 'site_pwa_register_screens', array( AudienceAppScreens::class, 'register' ), 2 ),
			),
			$hooks
		);
	}

	/**
	 * @dataProvider unknown_contracts
	 *
	 * @param mixed $screens Registry.
	 * @param mixed $api     Version.
	 */
	public function test_an_unknown_contract_registers_nothing( $screens, $api ): void {
		$this->settings['module_audiences_enabled'] = true;
		Functions\when( 'user_can' )->justReturn( true );

		DashboardAppScreens::register( $screens, $api );
		AudienceAppScreens::register( $screens, $api );

		$this->assertSame( array(), is_object( $screens ) && property_exists( $screens, 'added' ) ? $screens->added : array() );
	}

	/**
	 * @return array<string, array{0: mixed, 1: mixed}>
	 */
	public function unknown_contracts(): array {
		return array(
			'a newer version'  => array( $this->registry(), 2 ),
			'no version'       => array( $this->registry(), 0 ),
			'not a registry'   => array( new \stdClass(), 1 ),
			'not even objects' => array( 'screens', 1 ),
		);
	}

	public function test_a_person_gets_the_screens_of_the_tabs_they_see(): void {
		Functions\when( 'user_can' )->alias(
			static fn ( $user, $cap ) => in_array( $cap, array( 'ffc_view_own_certificates', 'ffc_view_own_appointments' ), true )
		);
		$registry = $this->registry();

		DashboardAppScreens::register( $registry, 1 );

		$this->assertSame( array( 'calendar', 'certificates', 'messages', 'verify', 'profile' ), array_keys( $registry->added ) );
		$this->assertSame( 'more', $registry->added['verify']['place'], 'the scanner follows the Certificates tab, under More (#3156)' );
		$this->assertSame( 'nav', $registry->added['calendar']['place'] );
		$this->assertSame( 1, $registry->added['calendar']['position'] );
		$this->assertSame( 'nav', $registry->added['certificates']['place'] );
		$this->assertSame( 'more', $registry->added['profile']['place'] );
		$this->assertIsCallable( $registry->added['certificates']['render'] );
		$this->assertSame( array( CertificatesAppScreen::class, 'render' ), DashboardAppScreens::definitions()['certificates']['render'], 'the app draws its own Certificates screen' );
		$this->assertSame( array( AgendaAppScreen::class, 'render' ), DashboardAppScreens::definitions()['calendar']['render'], 'the app draws its own Calendar screen' );
		$this->assertIsCallable( $registry->added['calendar']['render'] );
	}

	public function test_the_certificates_screen_reads_the_dashboard_route(): void {
		$styles    = array();
		$scripts   = array();
		$localized = array();
		Functions\when( 'wp_enqueue_style' )->alias( static function ( $handle, $src = '' ) use ( &$styles ) {
			$styles[ $handle ] = $src;
		} );
		Functions\when( 'wp_enqueue_script' )->alias( static function ( $handle, $src = '', $deps = array() ) use ( &$scripts ) {
			$scripts[ $handle ] = array( $src, $deps );
		} );
		Functions\when( 'wp_localize_script' )->alias( static function ( $handle, $name, $data ) use ( &$localized ) {
			$localized[ $handle ] = array( $name, $data );
			return true;
		} );
		Functions\when( 'wp_style_is' )->justReturn( false );
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_attr_e' )->alias( static function ( $text ) {
			echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- test stub.
		} );
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'rest_url' )->alias( static fn( $path ) => 'https://example.com/wp-json/' . $path );
		Functions\when( 'wp_create_nonce' )->justReturn( 'nonce' );
		Functions\when( 'home_url' )->alias( static fn( $path = '' ) => 'https://example.com' . $path );
		Filters\expectApplied( 'site_pwa_app_url' )->with( 'https://example.com/valid/' )->andReturn( 'https://example.com/app/?p=9' );

		Functions\when( 'is_user_logged_in' )->justReturn( false );
		$opened = CallLog::record( 'update_user_meta', true );

		$html = CertificatesAppScreen::render();
		$this->assertSame( 0, $opened->count(), 'signed out, nothing is remembered' );

		$this->assertStringContainsString( 'data-ffc-app-certificates', $html );
		$this->assertStringNotContainsString( 'ffc-app-certificates-complete', $html, 'nothing to complete, no section' );
		$this->assertStringContainsString( 'type="search"', $html );
		$this->assertStringContainsString( 'aria-label="Search by course or code"', $html );
		$this->assertStringContainsString( 'class="site-pwa-stats"', $html, 'the numbers are Site PWA\'s tiles (#3222)' );
		$this->assertStringContainsString( 'class="site-pwa-search"', $html );
		$this->assertStringContainsString( 'class="site-pwa-empty"', $html );
		$this->assertStringContainsString( 'data-ffc-app-part="list"', $html );
		$this->assertArrayHasKey( 'ffc-app-certificates', $styles );
		$this->assertStringContainsString( 'assets/js/ffc-app-certificates', $scripts['ffc-app-certificates'][0] );
		$this->assertSame( 'ffcAppCertificates', $localized['ffc-app-certificates'][0] );
		$config = $localized['ffc-app-certificates'][1];
		$this->assertSame( 'https://example.com/wp-json/ffc/v1/user/certificates', $config['rest'] );
		$this->assertSame( CertificatesAppScreen::NEW_DAYS, $config['newDays'] );
		$this->assertSame(
			array(
				'page' => 'https://example.com/valid/',
				'app'  => 'https://example.com/app/?p=9',
			),
			$config['verify'],
			'a certificate opens in the app when Site PWA can draw the verification page'
		);
		$this->assertStringContainsString( '%s', $config['strings']['issued'] );
	}

	public function test_the_verify_screen_draws_the_scanner_and_hands_the_script_both_addresses(): void {
		$this->assertSame( array( VerifyAppScreen::class, 'render' ), DashboardAppScreens::definitions()['verify']['render'] );
		$this->assertSame( array( 'certificates' ), DashboardAppScreens::definitions()['verify']['tabs'], 'shown to whoever sees the Certificates tab' );

		$styles    = array();
		$scripts   = array();
		$localized = array();
		Functions\when( 'wp_enqueue_style' )->alias( static function ( $handle, $src = '' ) use ( &$styles ) {
			$styles[ $handle ] = $src;
		} );
		Functions\when( 'wp_enqueue_script' )->alias( static function ( $handle, $src = '', $deps = array() ) use ( &$scripts ) {
			$scripts[ $handle ] = array( $src, $deps );
		} );
		Functions\when( 'wp_localize_script' )->alias( static function ( $handle, $name, $data ) use ( &$localized ) {
			$localized[ $handle ] = array( $name, $data );
			return true;
		} );
		Functions\when( 'wp_style_is' )->justReturn( false );
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'home_url' )->alias( static fn( $path = '' ) => 'https://example.com' . $path );
		Filters\expectApplied( 'site_pwa_app_url' )->once()->with( 'https://example.com/valid/' )->andReturn( 'https://example.com/app/?p=9' );

		$html = VerifyAppScreen::render();

		$this->assertStringContainsString( 'data-ffc-app-verify', $html );
		$this->assertStringNotContainsString( '<video', $html, 'the camera is the app\'s own dialog (#3165)' );
		$this->assertMatchesRegularExpression( '/<button[^>]*data-ffc-app-part="retry"[^>]*hidden/', $html, 'Scan again waits until a reading ends' );
		$this->assertStringContainsString( 'href="https://example.com/app/?p=9"', $html, 'the code is typed on the verification page inside the app' );
		$this->assertArrayHasKey( 'ffc-app-verify-css', $styles );
		$this->assertStringContainsString( 'assets/js/ffc-app-verify', $scripts['ffc-app-verify'][0] );
		$this->assertSame( 'ffcAppVerify', $localized['ffc-app-verify'][0] );
		$config = $localized['ffc-app-verify'][1];
		$this->assertSame(
			array(
				'page' => 'https://example.com/valid/',
				'app'  => 'https://example.com/app/?p=9',
			),
			$config['verify']
		);
		foreach ( array( 'scanning', 'opening', 'foreign', 'unsupported', 'denied' ) as $key ) {
			$this->assertNotSame( '', $config['strings'][ $key ] ?? '', $key );
		}
		$this->assertArrayNotHasKey( 'starting', $config['strings'], 'no camera of its own to start' );
	}

	public function test_the_certificates_badge_counts_what_was_issued_since_the_screen_was_last_opened(): void {
		$this->assertSame( array( CertificatesAppScreen::class, 'badge' ), DashboardAppScreens::definitions()['certificates']['badge'] );

		$count = 0;
		$since = array();
		$db    = new class( $count, $since ) extends \wpdb {
			/** @var int */
			public $count;
			/** @var list<int> */
			public $since;
			/**
			 * @param int       $count Rows the count answers.
			 * @param list<int> $since Moments asked for.
			 */
			public function __construct( int &$count, array &$since ) {
				$this->prefix = 'wp_';
				$this->count  = &$count;
				$this->since  = &$since;
			}
			/**
			 * @param string $query Query.
			 * @param mixed  ...$args Arguments.
			 * @return string
			 */
			public function prepare( $query, ...$args ) {
				$this->since[] = (int) $args[2];
				return (string) $query;
			}
			/**
			 * @param string|null $query Query.
			 * @param int         $x Column.
			 * @param int         $y Row.
			 * @return string
			 */
			public function get_var( $query = null, $x = 0, $y = 0 ) {
				return (string) $this->count;
			}
		};
		$seen = '';
		Functions\when( 'get_user_meta' )->alias( static function ( $user, $key ) use ( &$seen ) {
			return CertificatesAppScreen::SEEN_META === $key ? $seen : '';
		} );
		$had    = array_key_exists( 'wpdb', $GLOBALS );
		$backup = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = $db;
		try {
			$this->assertSame( '', CertificatesAppScreen::badge( 7 ), 'an account that cannot see its certificates' );
			$this->assertSame( array(), $since, 'and nothing is read for it' );
			$this->assertSame( '', CertificatesAppScreen::badge( 0 ), 'signed out' );

			Functions\when( 'user_can' )->justReturn( true );
			$count = 2;
			$seen  = (string) ( time() - 3600 );
			$this->assertSame( '2', CertificatesAppScreen::badge( 7 ) );
			$this->assertSame( (int) $seen, end( $since ), 'counted from the last opening' );

			$seen   = '';
			$before = time() - CertificatesAppScreen::NEW_DAYS * DAY_IN_SECONDS;
			CertificatesAppScreen::badge( 7 );
			$after = time() - CertificatesAppScreen::NEW_DAYS * DAY_IN_SECONDS;
			$this->assertGreaterThanOrEqual( $before, end( $since ), 'never opened: only the last week counts' );
			$this->assertLessThanOrEqual( $after, end( $since ) );

			$seen = '1';
			CertificatesAppScreen::badge( 7 );
			$this->assertGreaterThanOrEqual( $before, end( $since ), 'a long absence does not count a whole history' );

			$count = 12;
			$this->assertSame( '9+', CertificatesAppScreen::badge( 7 ) );
			$count = 0;
			$this->assertSame( '', CertificatesAppScreen::badge( 7 ), 'nothing new, no badge' );

			$this->settings['module_certificates_enabled'] = false;
			$this->assertSame( '', CertificatesAppScreen::badge( 7 ), 'the module is off' );
		} finally {
			if ( $had ) {
				$GLOBALS['wpdb'] = $backup;
			} else {
				unset( $GLOBALS['wpdb'] );
			}
		}
	}

	public function test_the_certificates_screen_lists_what_waits_on_profile_data(): void {
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'esc_html_e' )->alias( static function ( $text ) {
			echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- test stub.
		} );
		Functions\when( 'esc_attr_e' )->alias( static function ( $text ) {
			echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- test stub.
		} );
		$to_complete = array(
			array(
				'form_id' => 40,
				'title'   => 'Seminar',
				'missing' => array( 'School' ),
				'url'     => 'https://example.test/seminar/?ffc_invite=c.x',
				'until'   => '22/01/2027',
				'code'    => 'EWFV-1MZK-DUAD',
			),
		);

		ob_start();
		include dirname( __DIR__, 2 ) . '/templates/public/app/certificates.php';
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'To complete', $html );
		$this->assertStringContainsString( 'Seminar', $html );
		$this->assertStringContainsString( 'Missing: School', $html );
		$this->assertStringContainsString( '22/01/2027', $html );
		$this->assertMatchesRegularExpression( '/ffc-app-certificate-status-incomplete">Incomplete<\/span>\s*Code EWFV-1MZK-DUAD/', $html, 'the state beside the code' );
		$this->assertStringContainsString( 'href="https://example.test/seminar/?ffc_invite=c.x"', $html );
		$this->assertLessThan( strpos( $html, 'type="search"' ), strpos( $html, 'To complete' ), 'above the issued certificates' );
	}

	public function test_the_certificates_screen_opens_one_form_to_complete_or_says_why_not(): void {
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'esc_html_e' )->alias( static function ( $text ) {
			echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- test stub.
		} );
		$ffc_back  = 'https://example.test/app/s/certificates/';
		$ffc_title = 'Seminar';
		$ffc_error = '';
		$ffc_form  = '<form class="ffc-submission-form"></form>';
		$ffc_code  = 'EWFV-1MZK-DUAD';

		ob_start();
		include dirname( __DIR__, 2 ) . '/templates/public/app/certificate-complete.php';
		$open = (string) ob_get_clean();

		$this->assertStringContainsString( 'href="https://example.test/app/s/certificates/"', $open, 'a way back to the list' );
		$this->assertStringContainsString( 'Seminar', $open );
		$this->assertStringContainsString( '<form class="ffc-submission-form">', $open );
		$this->assertMatchesRegularExpression( '/ffc-app-certificate-status-incomplete">Incomplete<\/span>\s*Code EWFV-1MZK-DUAD/', $open, 'the state beside the code' );
		$this->assertStringNotContainsString( 'reading', $open, 'where the code came from is not the person\'s concern' );

		$ffc_error = 'This link has expired.';
		ob_start();
		include dirname( __DIR__, 2 ) . '/templates/public/app/certificate-complete.php';
		$refused = (string) ob_get_clean();

		$this->assertStringContainsString( 'This link has expired.', $refused );
		$this->assertStringNotContainsString( '<form', $refused, 'no form without a valid code' );
	}

	public function test_the_calendar_screen_reads_the_routes_of_the_tabs_the_person_sees(): void {
		$scripts   = array();
		$localized = array();
		Functions\when( 'wp_enqueue_style' )->justReturn( true );
		Functions\when( 'wp_enqueue_script' )->alias( static function ( $handle, $src = '' ) use ( &$scripts ) {
			$scripts[ $handle ] = $src;
		} );
		Functions\when( 'wp_localize_script' )->alias( static function ( $handle, $name, $data ) use ( &$localized ) {
			$localized[ $handle ] = array( $name, $data );
			return true;
		} );
		Functions\when( 'wp_style_is' )->justReturn( false );
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_html_e' )->alias( static function ( $text ) {
			echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- test stub.
		} );
		Functions\when( 'esc_attr_e' )->alias( static function ( $text ) {
			echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- test stub.
		} );
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'rest_url' )->alias( static fn( $path ) => 'https://example.com/wp-json/' . $path );
		Functions\when( 'wp_create_nonce' )->justReturn( 'nonce' );
		Functions\when( 'current_time' )->justReturn( '2026-11-21' );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_posts' )->justReturn( array( 11, 12 ) );
		Functions\when( 'get_the_title' )->alias( static fn( $id ) => 'Calendar ' . $id );
		Functions\when( 'determine_locale' )->justReturn( 'pt_BR' );
		// The ids above are calendars, not published certificate forms.
		Functions\when( 'get_post' )->justReturn( null );

		$this->settings['module_audiences_enabled'] = true;
		$asked  = array();
		$had    = array_key_exists( 'wpdb', $GLOBALS );
		$backup = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = $this->calendars_db( array(), $asked );
		try {
			$html = AgendaAppScreen::render( array( 'audience' ) );
		} finally {
			if ( $had ) {
				$GLOBALS['wpdb'] = $backup;
			} else {
				unset( $GLOBALS['wpdb'] );
			}
		}
		$this->assertSame( array( 7 ), $asked, 'the audience tab asks which audience calendars this person books' );

		$this->assertStringContainsString( 'data-ffc-app-agenda', $html );
		$this->assertStringContainsString( 'data-ffc-app-view="book"', $html );
		$this->assertStringContainsString( 'assets/js/ffc-app-agenda', $scripts['ffc-app-agenda'] );
		$config = $localized['ffc-app-agenda'][1];
		$this->assertSame( array(), $config['forms'], 'no certificate form open, no form card' );
		$this->assertArrayHasKey( 'showQr', $config['strings'] );
		$this->assertSame( array( 'audience' => 'https://example.com/wp-json/ffc/v1/user/audience-bookings' ), $config['routes'], 'only the tabs the person sees' );
		$this->assertTrue( $config['presence'] );
		$this->assertSame( array(), $config['book'], 'no personal calendars without the appointments tab, and no audience calendar this person may book' );
		$this->assertSame( '2026-11-21', $config['today'] );
		$this->assertSame( NextFreeSlot::DAYS, $config['nextDays'], 'the Book view names how far it looked' );
		$this->assertStringContainsString( '%d', $config['strings']['noneFree'] );
		$this->assertStringContainsString( 'class="site-pwa-tabs"', $html, 'drawn with Site PWA\'s components (#3221)' );
		$this->assertStringContainsString( 'data-ffc-app-open="book"', $html, 'the empty state opens the Book tab' );
	}

	public function test_the_agenda_offers_presence_by_the_screens_own_conditions_not_the_audience_tab(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->assertFalse( AgendaAppScreen::presents(), 'Audience Calendars off: no Presence screen' );
		$this->assertSame( array(), AgendaAppScreen::forms() );

		$this->settings['module_audiences_enabled'] = true;
		$this->assertTrue( AgendaAppScreen::presents(), 'a participant in no audience group still presents a certificate form (#2893)' );

		Functions\when( 'current_user_can' )->justReturn( false );
		$this->assertFalse( AgendaAppScreen::presents(), 'without the participant capability' );
		$this->assertSame( array(), AgendaAppScreen::forms() );
	}

	public function test_the_book_links_take_the_apps_address_when_site_pwa_gives_one(): void {
		Functions\when( 'get_posts' )->justReturn( array( 11, 12 ) );
		Functions\when( 'get_the_title' )->alias( static fn( $id ) => 'Calendar ' . $id );
		Functions\when( 'get_transient' )->justReturn( array( 'ffc_self_scheduling:11' => 101, 'ffc_self_scheduling:12' => 102 ) );
		Functions\when( 'get_post_status' )->justReturn( 'publish' );
		Functions\when( 'get_post_field' )->alias( static fn( $field, $page ) => '[ffc_self_scheduling id="' . ( $page - 90 ) . '"]' );
		Functions\when( 'get_permalink' )->alias( static fn( $page ) => 'https://example.com/page-' . $page . '/' );

		$next = \Mockery::mock( NextFreeSlot::class );
		$next->shouldReceive( 'of_post' )->with( 11 )->andReturn( array( 'date' => '2026-11-21', 'time' => '15:30' ) );
		$next->shouldReceive( 'of_post' )->with( 12 )->andReturn( null );

		$this->assertSame(
			array(
				array( 'kind' => 'appointment', 'title' => 'Calendar 11', 'url' => 'https://example.com/page-101/', 'next' => array( 'date' => '2026-11-21', 'time' => '15:30' ) ),
				array( 'kind' => 'appointment', 'title' => 'Calendar 12', 'url' => 'https://example.com/page-102/', 'next' => null ),
			),
			AgendaAppScreen::bookable( $next ),
			'without Site PWA the permalink stays; each carries its next free slot (#3221)'
		);

		Filters\expectApplied( 'site_pwa_app_url' )->twice()->andReturnUsing(
			static fn( $url ) => 'https://example.com/page-101/' === $url ? 'https://example.com/app/?p=101' : $url
		);

		$this->assertSame(
			array( 'https://example.com/app/?p=101', 'https://example.com/page-102/' ),
			array_column( AgendaAppScreen::bookable( $next ), 'url' ),
			'the app address where Site PWA can draw the page, the permalink where it cannot (#2846)'
		);
	}

	/**
	 * A `$wpdb` double whose calendar query answers the given rows.
	 *
	 * @param list<object> $rows Rows the query answers.
	 * @param list<int>    $asked The user ids the query was asked for.
	 */
	private function calendars_db( array $rows, array &$asked ): \wpdb {
		return new class( $rows, $asked ) extends \wpdb {
			/** @var list<object> */
			public $rows;
			/** @var list<int> */
			public $asked;
			/**
			 * @param list<object> $rows  Rows.
			 * @param list<int>    $asked User ids asked for.
			 */
			public function __construct( array $rows, array &$asked ) {
				$this->prefix = 'wp_';
				$this->rows   = $rows;
				$this->asked  = &$asked;
			}
			/**
			 * @param string $query Query.
			 * @param mixed  ...$args Arguments.
			 * @return string
			 */
			public function prepare( $query, ...$args ) {
				$this->asked[] = (int) $args[2];
				return (string) $query;
			}
			/**
			 * @param string|null $query  Query.
			 * @param string      $output Output shape.
			 * @return list<object>
			 */
			public function get_results( $query = null, $output = OBJECT ) {
				return $this->rows;
			}
		};
	}

	public function test_the_book_view_offers_the_audience_calendars_this_person_may_book(): void {
		$asked = array();
		$db    = $this->calendars_db(
			array(
				(object) array( 'id' => '5', 'name' => 'Auditorium' ),
				(object) array( 'id' => '6', 'name' => 'Library' ),
				(object) array( 'id' => '7', 'name' => 'Lab' ),
			),
			$asked
		);
		$pages = array(
			'ffc_audience:5' => 205,
			'ffc_audience:6' => 0,
			'ffc_audience:7' => 0,
			'ffc_audience:0' => 300,
		);
		Functions\when( 'get_transient' )->alias( static function () use ( &$pages ) {
			return $pages;
		} );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'get_post_status' )->justReturn( 'publish' );
		Functions\when( 'get_post_field' )->alias( static fn( $field, $page ) => 205 === $page ? '[ffc_audience schedule_id=5]' : '[ffc_audience]' );
		Functions\when( 'get_permalink' )->alias( static fn( $page ) => 'https://example.com/page-' . $page . '/' );

		$had    = array_key_exists( 'wpdb', $GLOBALS );
		$backup = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = $db;
		try {
			$this->assertSame( array(), AgendaAppScreen::audience_bookable(), 'Audience Calendars off: nothing' );
			$this->assertSame( array(), $asked, 'and nothing is read' );

			$this->settings['module_audiences_enabled'] = true;
			$this->assertSame(
				array(
					array( 'kind' => 'audience', 'title' => 'Auditorium', 'url' => 'https://example.com/page-205/' ),
					array( 'kind' => 'audience', 'title' => 'Library', 'url' => 'https://example.com/page-300/' ),
					array( 'kind' => 'audience', 'title' => 'Lab', 'url' => 'https://example.com/page-300/' ),
				),
				AgendaAppScreen::audience_bookable(),
				'its own page first, then the page that names no calendar'
			);
			$this->assertSame( array( 7 ), $asked, 'only the signed-in account is asked for' );

			$pages['ffc_audience:0'] = 0;
			$this->assertSame(
				array( array( 'kind' => 'audience', 'title' => 'Auditorium', 'url' => 'https://example.com/page-205/' ) ),
				AgendaAppScreen::audience_bookable(),
				'a calendar no page can open is left out'
			);

			Filters\expectApplied( 'site_pwa_app_url' )->once()->andReturnUsing( static fn( $url ) => str_replace( 'page-205/', 'app/?p=205', $url ) );
			$this->assertSame( 'https://example.com/app/?p=205', AgendaAppScreen::audience_bookable()[0]['url'], 'the app address where Site PWA gives one' );
		} finally {
			if ( $had ) {
				$GLOBALS['wpdb'] = $backup;
			} else {
				unset( $GLOBALS['wpdb'] );
			}
		}
	}

	public function test_the_calendar_query_needs_an_account_and_a_limit(): void {
		$asked = array();
		$had    = array_key_exists( 'wpdb', $GLOBALS );
		$backup = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = $this->calendars_db( array( (object) array( 'id' => '5', 'name' => 'Auditorium' ) ), $asked );
		try {
			$this->assertSame( array(), AudienceScheduleRepository::get_bookable_by_user( 0, 10 ) );
			$this->assertSame( array(), AudienceScheduleRepository::get_bookable_by_user( 7, 0 ) );
			$this->assertSame( array(), $asked, 'no query for either' );
			$this->assertSame( array( array( 'id' => 5, 'name' => 'Auditorium' ) ), AudienceScheduleRepository::get_bookable_by_user( 7, 10 ) );
		} finally {
			if ( $had ) {
				$GLOBALS['wpdb'] = $backup;
			} else {
				unset( $GLOBALS['wpdb'] );
			}
		}
	}

	public function test_a_signed_out_request_registers_nothing(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		$registry = $this->registry();

		DashboardAppScreens::register( $registry, 1 );

		$this->assertSame( array(), $registry->added );
	}

	public function test_the_calendar_screen_draws_only_the_calendar_tabs_this_person_has(): void {
		Functions\when( 'user_can' )->alias( static fn ( $user, $cap ) => 'ffc_view_own_appointments' === $cap );

		$this->assertSame( array( 'appointments', 'messages', 'profile' ), DashboardAppScreens::visible_tabs( 7 ) );
	}

	public function test_the_attendance_screens_wait_for_the_audience_module(): void {
		$registry = $this->registry();
		AudienceAppScreens::register( $registry, 1 );
		$this->assertSame( array(), $registry->added );

		$this->settings['module_audiences_enabled'] = true;
		AudienceAppScreens::register( $registry, 1 );

		$this->assertSame( array( 'presence', 'operator-terminals', 'operator-qr', 'operator-attendance' ), array_keys( $registry->added ), 'a terminal is paired on the terminal itself, so the app has no Pair terminal (#2900)' );
		$this->assertSame( 'ffc_view_own_audience_bookings', $registry->added['presence']['capability'] );
		$this->assertSame( 'nav', $registry->added['presence']['place'] );
		$this->assertSame( 'center', $registry->added['presence']['slot'], 'Presence is raised in the middle of the bar (site-pwa#23)' );
		$this->assertSame( 'qr', $registry->added['presence']['icon'] );
		$this->assertArrayNotHasKey( 'slot', $registry->added['operator-terminals'], 'only Presence asks for the centre' );
		$caps = array(
			'operator-terminals'  => 'ffc_app_pair_terminals',
			'operator-qr'         => 'ffc_app_checkin_audiences',
			'operator-attendance' => 'ffc_checkin_audiences',
		);
		foreach ( $caps as $id => $cap ) {
			$this->assertSame( $cap, $registry->added[ $id ]['capability'], $id );
			$this->assertSame( 'more', $registry->added[ $id ]['place'], $id );
		}
		$this->assertSame( 'https://example.com/wp-admin/admin.php?page=ffc-scheduling-bookings', $registry->added['operator-attendance']['url'] );
		$this->assertArrayNotHasKey( 'render', $registry->added['operator-attendance'] );
		$this->assertSame( array( AudienceAppScreens::class, 'render_presence' ), $registry->added['presence']['render'] );
		$this->assertSame( array( AudienceAppScreens::class, 'render_operator_terminals' ), $registry->added['operator-terminals']['render'] );
		$this->assertSame( array( AudienceAppScreens::class, 'render_operator_qr' ), $registry->added['operator-qr']['render'] );

		// More's Operator group (site-pwa#23): every operator screen, each with its line.
		foreach ( array_keys( $caps ) as $id ) {
			$this->assertSame( 'operator', $registry->added[ $id ]['section'], $id );
			$this->assertNotSame( '', $registry->added[ $id ]['subtitle'], $id );
		}
		$this->assertArrayNotHasKey( 'section', $registry->added['presence'], 'Presence is in the bar, not in a More group' );
		$this->assertSame( array( AudienceAppScreens::class, 'terminals_badge' ), $registry->added['operator-terminals']['badge'] );
		$this->assertArrayNotHasKey( 'badge', $registry->added['operator-qr'] );
	}

	public function test_the_operator_screens_show_only_on_the_phone_that_holds_the_active_presence(): void {
		Functions\when( 'wp_salt' )->justReturn( FakeCredentials::WP_SALT );
		Functions\when( 'wp_unslash' )->returnArg();
		$devices = array();
		$db      = new class( $devices ) extends \wpdb {
			/** @var array<string, array<string, mixed>> */
			public array $rows;
			/** @param array<string, array<string, mixed>> $rows Rows by key id. */
			public function __construct( array &$rows ) {
				$this->prefix = 'wp_';
				$this->rows   = &$rows;
			}
			/**
			 * @param string $query Query.
			 * @param mixed  ...$args Arguments.
			 * @return string
			 */
			public function prepare( $query, ...$args ) {
				return (string) $args[1];
			}
			/**
			 * @param string $query The key id, as prepared above.
			 * @param string $output Output shape.
			 * @param int    $y Row offset.
			 * @return array<string, mixed>|null
			 */
			public function get_row( $query = null, $output = OBJECT, $y = 0 ) {
				return $this->rows[ $query ] ?? null;
			}
		};
		$device = static fn( int $user, ?int $revoked ): array => array(
			'id'           => 1,
			'user_id'      => $user,
			'device_id'    => 'd',
			'key_id'       => 'k',
			'public_key'   => 'p',
			'is_change'    => 0,
			'activated_at' => 100,
			'revoked_at'   => $revoked,
		);
		$had    = array_key_exists( 'wpdb', $GLOBALS );
		$backup = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = $db;
		unset( $_COOKIE[ AudiencePresenceDeviceCookie::NAME ] );
		try {
			$this->assertSame( array( 'edit_posts' ), AudienceAppScreens::map_app_caps( array( 'edit_posts' ), 'edit_posts', 7 ), 'other capabilities pass through' );
			$this->assertSame( array( 'do_not_allow' ), AudienceAppScreens::map_app_caps( array(), 'ffc_app_pair_terminals', 7 ), 'a phone that never activated presence' );

			$devices['k-here']  = $device( 7, null );
			$devices['k-other'] = $device( 7, 500 );
			$_COOKIE[ AudiencePresenceDeviceCookie::NAME ] = AudiencePresenceDeviceCookie::value( 7, 'k-here' );
			$this->assertSame( array( 'ffc_manage_audiences_terminals' ), AudienceAppScreens::map_app_caps( array(), 'ffc_app_pair_terminals', 7 ), 'the phone holding the active key' );
			$this->assertSame( array( 'ffc_checkin_audiences' ), AudienceAppScreens::map_app_caps( array(), 'ffc_app_checkin_audiences', 7 ) );
			$this->assertSame( array( 'do_not_allow' ), AudienceAppScreens::map_app_caps( array(), 'ffc_app_pair_terminals', 8 ), 'the same cookie names another account' );

			$_COOKIE[ AudiencePresenceDeviceCookie::NAME ] = AudiencePresenceDeviceCookie::value( 7, 'k-other' );
			$this->assertSame( array( 'do_not_allow' ), AudienceAppScreens::map_app_caps( array(), 'ffc_app_pair_terminals', 7 ), 'a phone whose key was replaced' );

			$_COOKIE[ AudiencePresenceDeviceCookie::NAME ] = 'k-here.' . str_repeat( '0', 64 );
			$this->assertNull( AudiencePresenceDeviceCookie::active_key( 7 ), 'a forged signature' );
			$this->assertNull( AudiencePresenceDeviceCookie::active_key( 7, 'k-here' ), 'no signature' );
			$this->assertSame( 'k-here', AudiencePresenceDeviceCookie::active_key( 7, AudiencePresenceDeviceCookie::value( 7, 'k-here' ) ) );
			$this->assertNull( AudiencePresenceDeviceCookie::active_key( 0, AudiencePresenceDeviceCookie::value( 0, 'k-here' ) ), 'signed out' );
		} finally {
			unset( $_COOKIE[ AudiencePresenceDeviceCookie::NAME ] );
			if ( $had ) {
				$GLOBALS['wpdb'] = $backup;
			} else {
				unset( $GLOBALS['wpdb'] );
			}
		}
	}

	public function test_the_app_lock_is_mandatory_for_operators_only(): void {
		$operator = new \WP_User( 7 );
		$user_can = array();
		Functions\when( 'user_can' )->alias(
			static function ( $user, $cap ) use ( &$user_can ) {
				return in_array( $cap, $user_can[ $user->ID ] ?? array(), true );
			}
		);

		$this->assertFalse( AudienceAppScreens::lock_required( false, $operator ), 'the audience module is off' );
		$this->assertTrue( AudienceAppScreens::lock_required( true, $operator ), 'another plugin already required it' );

		$this->settings['module_audiences_enabled'] = true;
		$this->assertFalse( AudienceAppScreens::lock_required( false, $operator ), 'a participant is only invited' );

		$user_can[7] = array( 'ffc_checkin_audiences' );
		$this->assertTrue( AudienceAppScreens::lock_required( false, $operator ), 'a check-in operator' );

		$user_can[7] = array( 'ffc_manage_audiences_terminals' );
		$this->assertTrue( AudienceAppScreens::lock_required( false, $operator ), 'a terminal operator' );

		$this->assertFalse( AudienceAppScreens::lock_required( false, new \WP_User( 0 ) ), 'signed out' );
		$this->assertFalse( AudienceAppScreens::lock_required( false, 'not a user' ) );
	}

	public function test_my_terminals_counts_the_operators_active_terminals_and_those_not_heard_from(): void {
		$tables = new FakeTerminalTables();
		$row    = static fn( int $id, int $by, ?int $seen, ?int $revoked = null, int $expires = 2000 ): array => array(
			'id'             => $id,
			'token_hash'     => 't' . $id,
			'device_hash'    => 'd' . $id,
			'label'          => 'T' . $id,
			'bookings'       => '[]',
			'removed'        => '{}',
			'paired_by'      => $by,
			'paired_at'      => $id,
			'expires_at'     => $expires,
			'last_seen_at'   => $seen,
			'queued'         => 0,
			'readings'       => 0,
			'auto_end_hours' => null,
			'revoked_at'     => $revoked,
			'revoked_by'     => null,
		);
		$had    = array_key_exists( 'wpdb', $GLOBALS );
		$backup = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = $tables;
		try {
			$this->assertSame( '', AudienceAppScreens::terminals_badge( 1000, 7 ), 'no active terminal, no badge' );

			$tables->terminals = array(
				1 => $row( 1, 7, 990 ),          // heard from 10 s ago: online.
				2 => $row( 2, 7, 500 ),          // silent for 500 s: offline.
				3 => $row( 3, 7, null ),         // never heard from: offline.
				4 => $row( 4, 7, 999, 900 ),     // ended by hand: not counted.
				5 => $row( 5, 7, 999, null, 900 ), // expired: not counted.
				6 => $row( 6, 8, 999 ),          // another operator's.
			);
			$this->assertSame( '3 active · 2 offline', AudienceAppScreens::terminals_badge( 1000, 7 ) );
			$this->assertSame( '1 active · 0 offline', AudienceAppScreens::terminals_badge( 1000, 8 ) );
			$this->assertSame( '', AudienceAppScreens::terminals_badge( 1000, 0 ), 'signed out' );
		} finally {
			if ( $had ) {
				$GLOBALS['wpdb'] = $backup;
			} else {
				unset( $GLOBALS['wpdb'] );
			}
		}
	}

	public function test_the_profile_line_shows_the_masked_rf_and_the_department(): void {
		$this->assertSame( 'RF ***.**1-0 · Teaching', DashboardAppScreens::line( ' ***.**1-0 ', 'Teaching' ) );
		$this->assertSame( 'RF ***.**1-0', DashboardAppScreens::line( '***.**1-0', '' ) );
		$this->assertSame( 'Teaching', DashboardAppScreens::line( null, 'Teaching' ) );
		$this->assertSame( '', DashboardAppScreens::line( null, array() ) );

		$this->assertSame( 'set by another plugin', DashboardAppScreens::profile_line( 'set by another plugin', new \WP_User( 7 ) ), 'a line already set is kept' );
		$this->assertSame( '', DashboardAppScreens::profile_line( '', null ) );
		$this->assertSame( 42, DashboardAppScreens::profile_line( 42, new \WP_User( 7 ) ) );
	}

	public function test_my_details_names_the_profile_screen_unless_another_plugin_named_one(): void {
		$this->assertSame( 'profile', DashboardAppScreens::details_screen( '' ) );
		$this->assertArrayHasKey( DashboardAppScreens::PROFILE_SCREEN, DashboardAppScreens::definitions(), 'the screen it names is one this class registers' );
		$this->assertSame( 'other', DashboardAppScreens::details_screen( 'other' ), 'a screen another plugin named is kept' );
		$this->assertNull( DashboardAppScreens::details_screen( null ) );
	}

	public function test_reregistration_shows_no_badge_while_the_module_is_off_or_nobody_is_signed_in(): void {
		$this->assertSame( '', DashboardAppScreens::reregistration_badge( 7 ) );
		$this->settings['module_reregistration_enabled'] = true;
		$this->assertSame( '', DashboardAppScreens::reregistration_badge( 0 ) );
		$this->assertSame( array( DashboardAppScreens::class, 'reregistration_badge' ), DashboardAppScreens::definitions()['reregistration']['badge'] );
		$this->assertNotSame( '', DashboardAppScreens::definitions()['reregistration']['subtitle'] );
	}

	public function test_the_presence_screen_draws_its_markup_and_hands_the_script_what_it_needs(): void {
		$styles    = array();
		$scripts   = array();
		$localized = array();
		Functions\when( 'wp_enqueue_style' )->alias( static function ( $handle, $src = '' ) use ( &$styles ) {
			$styles[ $handle ] = $src;
		} );
		Functions\when( 'wp_enqueue_script' )->alias( static function ( $handle, $src = '', $deps = array() ) use ( &$scripts ) {
			$scripts[ $handle ] = array( $src, $deps );
		} );
		Functions\when( 'wp_localize_script' )->alias( static function ( $handle, $name, $data ) use ( &$localized ) {
			$localized[ $handle ] = array( $name, $data );
			return true;
		} );
		Functions\when( 'wp_style_is' )->justReturn( false );
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_html_e' )->alias( static function ( $text ) {
			echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- test stub.
		} );
		Functions\when( 'esc_attr_e' )->alias( static function ( $text ) {
			echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- test stub.
		} );
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'rest_url' )->alias( static fn( $path ) => 'https://example.com/wp-json/' . $path );
		Functions\when( 'wp_create_nonce' )->justReturn( 'nonce' );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );

		Functions\when( 'home_url' )->justReturn( 'https://example.com/' );
		Functions\when( 'esc_url' )->returnArg();

		$html = AudienceAppScreens::render_presence();

		foreach ( array( 'unsupported', 'activate', 'code' ) as $view ) {
			$this->assertStringContainsString( 'data-ffc-presence-view="' . $view . '"', $html, $view );
		}
		$this->assertStringContainsString( 'data-ffc-presence-part="activate"', $html );
		foreach ( array( 'current', 'facts', 'changes', 'offline', 'later' ) as $part ) {
			$this->assertStringContainsString( 'data-ffc-presence-part="' . $part . '"', $html, $part );
		}
		$this->assertStringContainsString( 'id="ffc-presence-event"', $html );
		$this->assertArrayHasKey( 'ffc-presence-app', $styles );
		$this->assertStringContainsString( 'libs/js/qrcodegen-' . FFC_QRCODEGEN_VERSION . '.min.js', $scripts['ffc-qrcodegen'][0] );
		$this->assertSame( array( 'ffc-qrcodegen' ), $scripts['ffc-presence-app'][1] );
		$this->assertSame( 'ffcPresence', $localized['ffc-presence-app'][0] );
		$config = $localized['ffc-presence-app'][1];
		$this->assertSame( 'https://example.com/wp-json/ffc/v1/presence/', $config['rest'] );
		$this->assertSame( 7, $config['userId'] );
		$this->assertSame( array( 'storage', 'activating', 'activated', 'failed', 'next', 'expired', 'qrLabel', 'goIssued', 'goComplete', 'dismiss', 'fillForm', 'recorded', 'alsoRecorded', 'upcoming', 'current', 'otherPhone', 'titleFirst', 'titleElsewhere', 'activateHere', 'moveHere', 'changes', 'dayOne', 'days' ), array_keys( $config['strings'] ) );
		$this->assertStringContainsString( '%d', $config['strings']['next'] );
	}

	/**
	 * Stub what an operator screen enqueues and render it.
	 *
	 * @param string $method Renderer.
	 * @return array{0: string, 1: array<string, array{0: string, 1: array<int, string>}>, 2: array<string, array{0: string, 1: array<string, mixed>}>, 3: array<string, string>}
	 */
	private function render_operator( string $method ): array {
		$styles    = array();
		$scripts   = array();
		$localized = array();
		Functions\when( 'wp_enqueue_style' )->alias( static function ( $handle, $src = '' ) use ( &$styles ) {
			$styles[ $handle ] = $src;
		} );
		Functions\when( 'wp_enqueue_script' )->alias( static function ( $handle, $src = '', $deps = array() ) use ( &$scripts ) {
			$scripts[ $handle ] = array( $src, $deps );
		} );
		Functions\when( 'wp_localize_script' )->alias( static function ( $handle, $name, $data ) use ( &$localized ) {
			$localized[ $handle ] = array( $name, $data );
			return true;
		} );
		Functions\when( 'wp_style_is' )->justReturn( false );
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_html_e' )->alias( static function ( $text ) {
			echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- test stub.
		} );
		Functions\when( 'esc_attr_e' )->alias( static function ( $text ) {
			echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- test stub.
		} );
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'rest_url' )->alias( static fn( $path ) => 'https://example.com/wp-json/' . $path );
		Functions\when( 'wp_create_nonce' )->justReturn( 'nonce' );

		$html = AudienceAppScreens::$method();
		return array( $html, $scripts, $localized, $styles );
	}

	public function test_the_terminal_list_ends_a_terminal_behind_an_inline_confirmation(): void {
		list( $html, $scripts, $localized, $styles ) = $this->render_operator( 'render_operator_terminals' );

		$this->assertArrayHasKey( 'ffc-terminal-operator', $styles );
		$this->assertSame( array( 'ffc-presence-app' ), $scripts['ffc-terminal-operator'][1] );
		$this->assertSame( array( 'ffc-qrcodegen' ), $scripts['ffc-presence-app'][1] );
		$this->assertSame( 'ffcTerminalOperator', $localized['ffc-terminal-operator'][0] );
		$config = $localized['ffc-terminal-operator'][1];
		$this->assertSame( 'https://example.com/wp-json/ffc/v1/terminal/', $config['rest'] );
		$this->assertSame( 'nonce', $config['nonce'] );
		$this->assertSame( 10, $config['maxBookings'] );
		$this->assertArrayNotHasKey( 'autoEnd', $config, 'no pairing code is made in the app any more (#2900)' );
		$this->assertStringNotContainsString( 'data-ffc-op-part="generate"', $html );

		$this->assertStringContainsString( 'data-ffc-terminal-operator="terminals"', $html );
		$this->assertStringContainsString( '<template data-ffc-op-part="row">', $html );
		foreach ( array( 'end', 'keep', 'confirm-end' ) as $item ) {
			$this->assertStringContainsString( 'data-ffc-op-item="' . $item . '"', $html, $item );
		}
		$this->assertMatchesRegularExpression( '/data-ffc-op-item="confirm" hidden/', $html );
		$this->assertStringNotContainsString( 'confirm(', $html );
	}

	public function test_the_operator_qr_screen_draws_only_the_code(): void {
		list( $html ) = $this->render_operator( 'render_operator_qr' );

		$this->assertStringContainsString( 'data-ffc-terminal-operator="qr"', $html );
		$this->assertStringContainsString( 'data-ffc-op-part="qr"', $html );
		$this->assertStringNotContainsString( 'data-ffc-op-part="form"', $html );
	}

	/**
	 * A WP_User double with an id.
	 */
	private function user( int $id ): \WP_User {
		$user     = \Mockery::mock( \WP_User::class );
		$user->ID = $id;
		return $user;
	}

	public function test_preference_sections_leave_what_they_cannot_read(): void {
		$this->assertSame( 'x', DashboardAppScreens::preference_sections( 'x', $this->user( 7 ) ) );
		$this->assertSame( array(), DashboardAppScreens::preference_sections( array(), null ) );
		$this->assertSame( array(), DashboardAppScreens::preference_sections( array(), $this->user( 0 ) ) );
	}

	public function test_preference_sections_add_the_email_block_after_what_was_there(): void {
		$sections = DashboardAppScreens::preference_sections( array( 'other' => array( 'label' => 'Other' ) ), $this->user( 7 ) );

		$this->assertSame( array( 'other', 'ffc-email', 'device-check' ), array_keys( $sections ) );
		$this->assertSame( 'By e-mail', $sections['ffc-email']['label'] );
		$this->assertSame( 'notifications', $sections['ffc-email']['parent'], 'a block of the app\'s one Notifications section (site-pwa#131)' );
		$this->assertSame( 20, $sections['ffc-email']['position'], 'after the app\'s own On this device' );
		$this->assertIsCallable( $sections['ffc-email']['render'] );
		$this->assertSame( 'Device test', $sections['device-check']['label'] );
		$this->assertIsCallable( $sections['device-check']['render'] );
	}

	public function test_preference_sections_keep_the_sections_another_plugin_set(): void {
		$theirs = array(
			'ffc-email'    => array( 'label' => 'Theirs' ),
			'device-check' => array( 'label' => 'Their test' ),
		);

		$this->assertSame( $theirs, DashboardAppScreens::preference_sections( $theirs, $this->user( 7 ) ) );
	}

	// The device test opens inside the app where Site PWA draws the
	// verification page, with the query argument that switches it on (#2956).
	public function test_the_device_test_section_opens_the_test_inside_the_app(): void {
		Functions\when( 'get_option' )->justReturn( 0 );
		Functions\when( 'home_url' )->alias( static fn( $path = '' ) => 'https://example.com' . $path );
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'wp_style_is' )->justReturn( true );
		Functions\when( 'wp_enqueue_style' )->justReturn( true );
		Functions\when( 'remove_query_arg' )->alias( static fn( $key, $url ) => $url );
		Functions\when( 'add_query_arg' )->alias( static fn( $key, $value, $url ) => $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . $key . '=' . $value );
		Filters\expectApplied( 'site_pwa_app_url' )->with( 'https://example.com/valid/' )->andReturn( 'https://example.com/app/?p=9' );

		$html = DashboardAppScreens::device_check_section();

		$this->assertStringContainsString( 'href="https://example.com/app/?p=9&ffc_device_check=1"', $html );
		$this->assertStringContainsString( 'Test this device', $html );
		$this->assertStringContainsString( 'ffc-icon-phone', $html );
	}

	public function test_the_notification_toggles_read_the_stored_choice_and_save_through_the_profile_route(): void {
		$this->settings['module_date_messages_enabled'] = true;
		$styles    = array();
		$scripts   = array();
		$localized = array();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'checked' )->alias( static fn ( $a, $b = true, $echo = true ) => $a === $b ? ' checked=\'checked\'' : '' );
		Functions\when( 'rest_url' )->alias( static fn ( $path = '' ) => 'https://example.com/wp-json/' . $path );
		Functions\when( 'wp_create_nonce' )->justReturn( 'nonce' );
		Functions\when( 'wp_enqueue_style' )->alias(
			static function ( $handle, $src = '', $deps = array() ) use ( &$styles ) {
				$styles[ $handle ] = array( $src, $deps );
			}
		);
		Functions\when( 'wp_enqueue_script' )->alias(
			static function ( $handle, $src = '', $deps = array() ) use ( &$scripts ) {
				$scripts[ $handle ] = array( $src, $deps );
			}
		);
		Functions\when( 'wp_register_script' )->justReturn( true );
		Functions\when( 'wp_register_style' )->justReturn( true );
		Functions\when( 'wp_localize_script' )->alias(
			static function ( $handle, $name, $data ) use ( &$localized ) {
				$localized[ $handle ] = array( $name, $data );
				return true;
			}
		);
		Functions\when( 'wp_add_inline_script' )->justReturn( true );
		Functions\when( 'wp_script_is' )->justReturn( false );
		Functions\when( 'wp_style_is' )->justReturn( false );
		Functions\when( 'is_admin' )->justReturn( false );

		$wpdb         = \Mockery::mock( 'wpdb' );
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( static fn ( $query ) => $query );
		$wpdb->shouldReceive( 'esc_like' )->andReturnUsing( static fn ( $value ) => $value );
		$wpdb->shouldReceive( 'get_var' )->andReturnUsing(
			static fn ( $query ) => 'SHOW TABLES LIKE %s' === $query ? 'wp_ffc_user_profiles' : '3'
		);
		$wpdb->shouldReceive( 'get_row' )->andReturn(
			array(
				'id'           => '3',
				'user_id'      => '7',
				'display_name' => 'X',
				'phone'        => null,
				'department'   => null,
				'organization' => null,
				'notes'        => null,
				'preferences'  => '{"notify_date_announcements":false}',
				'cpf_hash'     => null,
				'rf_hash'      => null,
				'created_at'   => null,
				'updated_at'   => null,
			)
		);
		$had             = array_key_exists( 'wpdb', $GLOBALS );
		$backup          = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = $wpdb;
		try {
			$html = DashboardAppScreens::notification_preferences( 7 );
			$this->settings['module_date_messages_enabled'] = false;
			$alone = DashboardAppScreens::notification_preferences( 7 );
		} finally {
			if ( $had ) {
				$GLOBALS['wpdb'] = $backup;
			} else {
				unset( $GLOBALS['wpdb'] );
			}
		}

		$this->assertMatchesRegularExpression( '/data-key="notify_date_messages" checked/', $html, 'never turned off: on' );
		$this->assertMatchesRegularExpression( '/data-key="notify_date_announcements" \/>/', $html, 'stored false: off' );
		$this->assertMatchesRegularExpression( '/data-key="notify_appointment_reminder" checked/', $html, 'the reminder is everyone\'s' );
		$this->assertStringContainsString( 'ffc-app-notification-hint', $html );
		$this->assertStringContainsString( 'ffc-app-notification-status ffc-status', $html );
		$this->assertStringContainsString( 'data-key="notify_appointment_reminder"', $alone );
		$this->assertStringNotContainsString( 'notify_date_messages', $alone, 'no Messages tab: no date-message toggles' );
		$this->assertStringNotContainsString( 'ffc-app-notification-hint', $alone );
		$this->assertSame( array( 'ffc-core' ), $scripts['ffc-app-notification-preferences'][1] );
		$this->assertArrayHasKey( 'ffc-app-notification-preferences-css', $styles );
		$this->assertSame( 'ffcAppNotificationPreferences', $localized['ffc-app-notification-preferences'][0] );
		$this->assertSame( 'https://example.com/wp-json/ffc/v1/user/profile', $localized['ffc-app-notification-preferences'][1]['rest'] );
	}

	public function test_the_apps_messages_and_profile_keep_the_toggles_without_preference_sections(): void {
		$inline = array();
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'wp_add_inline_script' )->alias(
			static function ( $handle, $data, $position = 'after' ) use ( &$inline ) {
				$inline[] = array( $handle, $data, $position );
				return true;
			}
		);
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'esc_html_e' )->alias( static function ( $text ) { echo $text; } );
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'wp_login_url' )->justReturn( 'https://example.com/login' );
		Functions\when( 'wp_lostpassword_url' )->justReturn( 'https://example.com/lost' );
		Functions\when( 'get_permalink' )->justReturn( 'https://example.com/dashboard' );
		Functions\when( 'home_url' )->justReturn( 'https://example.com/' );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		foreach ( array( 'wp_enqueue_style', 'wp_enqueue_script', 'wp_register_style', 'wp_register_script', 'wp_localize_script' ) as $fn ) {
			Functions\when( $fn )->justReturn( true );
		}
		Functions\when( 'wp_style_is' )->justReturn( false );
		Functions\when( 'wp_script_is' )->justReturn( false );
		Functions\when( 'wp_kses_post' )->returnArg();

		DashboardAppScreens::render_without_preferences( array( 'messages' ) );

		$this->assertSame( array(), $inline, 'an app without Preferences sections keeps the toggles where they were' );
	}

	public function test_messages_and_profile_leave_their_toggles_to_preferences(): void {
		$definitions = DashboardAppScreens::definitions();

		foreach ( array( 'messages', DashboardAppScreens::PROFILE_SCREEN ) as $id ) {
			$this->assertSame( array( DashboardAppScreens::class, 'render_without_preferences' ), $definitions[ $id ]['render'] ?? null, $id );
		}
	}

	// The app's Reregistration lists a person's own few campaigns, so it
	// draws no date or search filter (#2966).
	public function test_reregistration_draws_no_filter_bar_in_the_app(): void {
		$this->assertSame( array( DashboardAppScreens::class, 'render_without_filters' ), DashboardAppScreens::definitions()['reregistration']['render'] ?? null );

		$inline = array();
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'wp_add_inline_script' )->alias(
			static function ( $handle, $data, $position = 'after' ) use ( &$inline ) {
				$inline[] = array( $handle, $data, $position );
				return true;
			}
		);
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'esc_html_e' )->alias( static function ( $text ) { echo $text; } );
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'wp_login_url' )->justReturn( 'https://example.com/login' );
		Functions\when( 'wp_lostpassword_url' )->justReturn( 'https://example.com/lost' );
		Functions\when( 'get_permalink' )->justReturn( 'https://example.com/dashboard' );
		Functions\when( 'home_url' )->justReturn( 'https://example.com/' );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		foreach ( array( 'wp_enqueue_style', 'wp_enqueue_script', 'wp_register_style', 'wp_register_script', 'wp_localize_script' ) as $fn ) {
			Functions\when( $fn )->justReturn( true );
		}
		Functions\when( 'wp_style_is' )->justReturn( false );
		Functions\when( 'wp_script_is' )->justReturn( false );
		Functions\when( 'wp_kses_post' )->returnArg();

		DashboardAppScreens::render_without_filters( array( 'reregistrations' ) );

		$this->assertSame( array( array( 'ffc-dashboard', 'window.ffcDashboard && (window.ffcDashboard.listFilters = false);', 'after' ) ), $inline );
	}

	public function test_the_app_has_preference_sections_only_where_its_frame_draws_them(): void {
		$with    = new class() {
			public static function preferenceSections(): array {
				return array();
			}
		};
		$without = new class() {
		};

		$this->assertTrue( DashboardAppScreens::app_has_preference_sections( get_class( $with ) ) );
		$this->assertFalse( DashboardAppScreens::app_has_preference_sections( get_class( $without ) ) );
		$this->assertFalse( DashboardAppScreens::app_has_preference_sections(), 'no Site PWA loaded in the unit suite' );
	}
}
