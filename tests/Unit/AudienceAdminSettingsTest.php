<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use FreeFormCertificate\Audience\AudienceAdminSettings;
use FreeFormCertificate\Tests\Support\CallLog;

/**
 * @covers \FreeFormCertificate\Audience\AudienceAdminSettings
 */
class AudienceAdminSettingsTest extends TestCase {

	use MockeryPHPUnitIntegration;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		// The certificate templates the Audience tab lists (#3357); a test lists some.
		Functions\when( 'get_posts' )->justReturn( array() );

		// The holiday and visibility handlers branch on $_POST / $_GET, so
		// each test starts from empty superglobals rather than whatever an
		// earlier test left there (random-order seed 13256766).
		$_POST = array();
		$_GET  = array();

		// `LabelSorter::locale()` is guarded by `function_exists( 'get_locale' )`,
		// so this used to take the no-WordPress branch only because nothing in
		// the process had defined that function yet — an accident of file
		// ordering, not a property this test asserts. Pin it to the same locale
		// the fallback produced, so the behaviour under test is chosen.
		Functions\when( 'get_locale' )->justReturn( 'en_US' );

		Functions\when( '__' )->returnArg();
		Functions\when( '_n' )->alias( static fn( $single, $plural, $n ) => 1 === (int) $n ? $single : $plural );
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'esc_textarea' )->returnArg();
		Functions\when( 'esc_html_e' )->alias( function ( $text ) { echo $text; } );
		Functions\when( 'esc_attr_e' )->alias( function ( $text ) { echo $text; } );
		Functions\when( 'admin_url' )->alias( static fn( $path = '' ) => 'https://example.com/wp-admin/' . $path );
		Functions\when( 'add_query_arg' )->alias( static fn( $args, $url ) => $url . '?' . http_build_query( $args ) );
		Functions\when( 'number_format_i18n' )->alias( static fn( $n, $d = 0 ) => number_format( (float) $n, (int) $d ) );
		Functions\when( '_x' )->returnArg();
		Functions\when( 'absint' )->alias( function ( $v ) { return abs( (int) $v ); } );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'admin_url' )->justReturn( 'https://example.com/wp-admin/' );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_settings_errors' )->justReturn( array() );
		Functions\when( 'wp_nonce_field' )->justReturn( '' );
		Functions\when( 'wp_verify_nonce' )->justReturn( true );
		Functions\when( 'get_option' )->alias( function ( $key, $default = false ) {
			if ( $key === 'ffc_global_holidays' ) return array();
			return $default !== false ? $default : '';
		} );
		Functions\when( 'update_option' )->justReturn( true );
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( 'checked' )->justReturn( '' );
		Functions\when( 'selected' )->justReturn( '' );
		Functions\when( 'submit_button' )->justReturn( '' );
		Functions\when( 'wp_cache_get' )->justReturn( false );
		Functions\when( 'wp_cache_set' )->justReturn( true );
		Functions\when( 'wp_parse_args' )->alias( function ( $args, $defaults = array() ) {
			return array_merge( $defaults, (array) $args );
		} );
		Functions\when( 'sanitize_sql_orderby' )->returnArg();
		Functions\when( 'sanitize_key' )->returnArg();

		// wp_count_posts returns an object
		$counts = (object) array( 'publish' => 2, 'draft' => 0, 'trash' => 0 );
		Functions\when( 'wp_count_posts' )->justReturn( $counts );

		global $wpdb;
		$wpdb = Mockery::mock( 'wpdb' )->makePartial();
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( function () { return func_get_arg(0); } )->byDefault();
		$wpdb->shouldReceive( 'get_results' )->andReturn( array() )->byDefault();
		$wpdb->shouldReceive( 'get_var' )->andReturn( '0' )->byDefault();
		$wpdb->shouldReceive( 'get_row' )->andReturn( null )->byDefault();
	}

	protected function tearDown(): void {
		$_POST = array();
		$_GET  = array();
		Monkey\tearDown();
		parent::tearDown();
	}

	// ==================================================================
	// Constructor
	// ==================================================================

	public function test_constructor_creates_instance(): void {
		$page = new AudienceAdminSettings( 'ffc-scheduling', \Mockery::mock( \FreeFormCertificate\Audience\AudienceAdminImport::class )->shouldIgnoreMissing() );
		$this->assertInstanceOf( AudienceAdminSettings::class, $page );
	}

	// ==================================================================
	// handle_visibility_settings() — no action
	// ==================================================================

	/**
	 * The six message options are read as strings by every consumer, so a
	 * non-scalar must never reach `update_option()`. What the *old* code stored
	 * for an array is deliberately NOT asserted here — that depends on what
	 * WordPress's real `wp_kses_post()` does with an array, which a stubbed
	 * suite cannot answer and #1087 records as unverified. What is asserted is
	 * the contract this guard establishes: a non-string reads as ''.
	 */
	public function test_visibility_message_stores_an_empty_string_for_a_non_scalar(): void {
		Functions\when( 'add_settings_error' )->justReturn( null );

		$written = array();
		Functions\when( 'update_option' )->alias(
			function ( $key, $value ) use ( &$written ) {
				$written[ $key ] = $value;
				return true;
			}
		);

		$_POST['ffc_action']                   = 'save_ss_visibility_settings';
		$_POST['ffc_ss_visibility_nonce']      = 'nonce';
		$_POST['ffc_ss_private_display_mode']  = 'hide';
		$_POST['ffc_ss_visibility_message']    = array( '<b>injected</b>' );
		$_POST['ffc_ss_scheduling_message']    = 'plain text';

		$page = new AudienceAdminSettings( 'ffc-audience', \Mockery::mock( \FreeFormCertificate\Audience\AudienceAdminImport::class )->shouldIgnoreMissing() );
		try {
			$page->handle_visibility_settings();
		} finally {
			// A leaked ffc_action makes the *next* test enter the save branch —
			// clear it even when the call above throws.
			unset(
				$_POST['ffc_action'],
				$_POST['ffc_ss_visibility_nonce'],
				$_POST['ffc_ss_private_display_mode'],
				$_POST['ffc_ss_visibility_message'],
				$_POST['ffc_ss_scheduling_message']
			);
		}

		$this->assertSame( '', $written['ffc_ss_visibility_message'], 'A non-scalar must not reach a string option' );
		$this->assertSame( 'plain text', $written['ffc_ss_scheduling_message'], 'A string value is unchanged' );
	}

	public function test_handle_visibility_settings_does_nothing_without_post(): void {
		unset( $_POST['ffc_visibility_action'] );

		// Past the capability check the method saves through update_option(),
		// so no option write is the proof nothing was persisted.
		$update_option = CallLog::record( 'update_option', true ); // expect()->never() cannot see past setUp's stub (#1699).

		$page = new AudienceAdminSettings( 'ffc-scheduling', \Mockery::mock( \FreeFormCertificate\Audience\AudienceAdminImport::class )->shouldIgnoreMissing() );
		$page->handle_visibility_settings();

		$this->assertSame( 0, $update_option->count() );
	}

	// ==================================================================
	// handle_global_holiday_actions() — no permission
	// ==================================================================

	public function test_handle_global_holiday_actions_returns_early_without_permission(): void {
		// #1030 — this test did not exercise what its name says. The capability
		// check in handle_global_holiday_actions() sits INSIDE the
		// add_global_holiday branch, after the nonce, so with no ffc_action in
		// $_POST the method returned for a completely different reason and the
		// permission guard was never reached. Queue the action and a valid
		// nonce so the capability really is the only thing left to stop it.
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'wp_verify_nonce' )->justReturn( 1 );
		$_POST = array(
			'ffc_action'                => 'add_global_holiday',
			'ffc_global_holiday_nonce'  => 'n',
			'global_holiday_date'       => '2026-12-25',
		);

		// The branch persists through update_option( 'ffc_global_holidays' ).
		$update_option = CallLog::record( 'update_option', true ); // expect()->never() cannot see past setUp's stub (#1699).

		$page = new AudienceAdminSettings( 'ffc-scheduling', \Mockery::mock( \FreeFormCertificate\Audience\AudienceAdminImport::class )->shouldIgnoreMissing() );
		$page->handle_global_holiday_actions();

		$this->assertSame( 0, $update_option->count() );
	}

	// ==================================================================
	// handle_global_holiday_actions() — closing a day (#2243)
	// ==================================================================

	/**
	 * Post a global holiday and run the handler until it redirects.
	 *
	 * @param array<string, string>                     $extra        More POST fields.
	 * @param \FreeFormCertificate\SelfScheduling\ClosedDayAppointments|null $appointments The personal appointments of the day; none when null.
	 * @return string The redirect target, or '' when the handler returned.
	 */
	private function add_global_holiday( array $extra = array(), $appointments = null ): string {
		$_POST = array_merge(
			array(
				'ffc_action'                 => 'add_global_holiday',
				'ffc_global_holiday_nonce'   => 'n',
				'global_holiday_date'        => '2026-12-25',
				'global_holiday_description' => 'Xmas',
			),
			$extra
		);
		Functions\when( 'wp_create_nonce' )->justReturn( 'nonce' );
		Functions\when( 'admin_url' )->returnArg();
		Functions\when( 'wp_safe_redirect' )->alias( static function ( $url ) { throw new \RuntimeException( 'redirect:' . $url ); } );

		if ( null === $appointments ) {
			$appointments = Mockery::mock( \FreeFormCertificate\SelfScheduling\ClosedDayAppointments::class );
			$appointments->shouldReceive( 'on' )->andReturn( array() );
			$appointments->shouldReceive( 'cancel' )->andReturn( 0 );
		}

		$page = new AudienceAdminSettings( 'ffc-scheduling', \Mockery::mock( \FreeFormCertificate\Audience\AudienceAdminImport::class )->shouldIgnoreMissing(), $appointments );
		try {
			$page->handle_global_holiday_actions();
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		}
		return '';
	}

	/**
	 * A personal-calendar collaborator that reports these appointments on the day.
	 *
	 * @param array<int, array<string, mixed>> $rows Appointments.
	 * @return \FreeFormCertificate\SelfScheduling\ClosedDayAppointments&\Mockery\MockInterface
	 */
	private function appointments_on_day( array $rows ) {
		$appointments = Mockery::mock( \FreeFormCertificate\SelfScheduling\ClosedDayAppointments::class );
		$appointments->shouldReceive( 'on' )->with( '2026-12-25' )->andReturn( $rows );
		return $appointments;
	}

	public function test_a_global_holiday_on_a_day_with_personal_appointments_waits_for_confirmation(): void {
		\FreeFormCertificate\Audience\AudienceClosedDay::reset();
		$appointments = $this->appointments_on_day( array( array( 'id' => 8, 'start_time' => '09:00:00', 'end_time' => '09:30:00', 'calendar_title' => 'Clinic' ) ) );
		$appointments->shouldNotReceive( 'cancel' );
		$update_option = CallLog::record( 'update_option', true );

		$this->assertSame( '', $this->add_global_holiday( array(), $appointments ), 'The handler returns to the tab instead of redirecting.' );
		$this->assertSame( 0, $update_option->count() );
		$pending = \FreeFormCertificate\Audience\AudienceClosedDay::pending();
		$this->assertSame( array(), $pending['bookings'] );
		$this->assertSame( 8, $pending['appointments'][0]['id'] );
		\FreeFormCertificate\Audience\AudienceClosedDay::reset();
	}

	public function test_a_confirmed_global_holiday_cancels_the_personal_appointments_with_the_closure_as_reason(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		$rows         = array( array( 'id' => 8 ), array( 'id' => 9 ) );
		$appointments = $this->appointments_on_day( $rows );
		$appointments->shouldReceive( 'cancel' )->once()->with( $rows, 'Closed day: Xmas' )->andReturn( 2 );
		$update_option = CallLog::record( 'update_option', true );

		$redirect = $this->add_global_holiday( array( \FreeFormCertificate\Audience\AudienceClosedDay::CONFIRM_FIELD => '1' ), $appointments );

		$this->assertStringContainsString( 'message=holiday_added_cancelled&cancelled=0&appointments=2', $redirect );
		$this->assertSame( 1, $update_option->count() );
	}

	public function test_a_personal_calendars_setup_holder_may_add_a_global_holiday(): void {
		Functions\when( 'current_user_can' )->alias( static fn( $cap ) => 'ffc_manage_calendars' === $cap );
		$update_option = CallLog::record( 'update_option', true );

		$this->assertStringContainsString( 'message=holiday_added', $this->add_global_holiday() );
		$this->assertSame( 1, $update_option->count() );
	}

	public function test_a_view_only_calendar_holder_may_not_add_a_global_holiday(): void {
		Functions\when( 'current_user_can' )->alias( static fn( $cap ) => 'ffc_view_calendars' === $cap );
		$update_option = CallLog::record( 'update_option', true );

		$this->assertSame( '', $this->add_global_holiday() );
		$this->assertSame( 0, $update_option->count() );
	}

	/**
	 * @return array<string, array{0: array<int, string>, 1: string}>
	 */
	public static function menu_capabilities(): array {
		return array(
			'audience viewer'         => array( array( 'ffc_view_audiences' ), 'ffc_view_audiences' ),
			'calendar setup only'     => array( array( 'ffc_manage_calendars' ), 'ffc_manage_calendars' ),
			'both'                    => array( array( 'ffc_view_audiences', 'ffc_manage_calendars' ), 'ffc_view_audiences' ),
			'neither keeps the audience cap' => array( array(), 'ffc_view_audiences' ),
		);
	}

	/**
	 * @dataProvider menu_capabilities
	 * @param array<int, string> $held Capabilities the user holds.
	 */
	public function test_the_settings_menu_opens_to_a_personal_calendars_setup_holder( array $held, string $expected ): void {
		Functions\when( 'current_user_can' )->alias( static fn( $cap ) => in_array( $cap, $held, true ) );

		$this->assertSame( $expected, AudienceAdminSettings::menu_capability() );
	}

	public function test_a_personal_calendars_setup_holder_sees_the_holidays_only(): void {
		Functions\when( 'current_user_can' )->alias( static fn( $cap ) => 'ffc_manage_calendars' === $cap );
		Functions\when( 'wp_nonce_url' )->justReturn( '/' );
		$_GET = array( 'tab' => 'audience' );

		$html = $this->render( $this->page() );

		$this->assertStringContainsString( 'Global Holidays', $html );
		$this->assertStringNotContainsString( 'ffc-scheduling-tabnav-audience', $html );
		$this->assertStringNotContainsString( 'ffc-scheduling-tabnav-self-scheduling', $html );
		$this->assertStringNotContainsString( 'Calendar Colors and Labels', $html );
	}

	public function test_a_date_already_a_global_holiday_is_refused_with_a_message(): void {
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) => 'ffc_global_holidays' === $key ? array( array( 'date' => '2026-12-25' ) ) : $default );
		$update_option = CallLog::record( 'update_option', true );

		$this->assertStringContainsString( 'message=holiday_exists', $this->add_global_holiday() );
		$this->assertSame( 0, $update_option->count() );
	}

	public function test_a_global_holiday_on_a_booked_day_waits_for_confirmation(): void {
		\FreeFormCertificate\Audience\AudienceClosedDay::reset();
		global $wpdb;
		$wpdb->shouldReceive( 'esc_like' )->andReturnUsing( static fn( $text ) => $text );
		$wpdb->shouldReceive( 'get_results' )->andReturn( array( (object) array( 'id' => 41 ) ) );
		$update_option = CallLog::record( 'update_option', true );

		$this->assertSame( '', $this->add_global_holiday(), 'The handler returns to the tab instead of redirecting.' );
		$this->assertSame( 0, $update_option->count() );
		$pending = \FreeFormCertificate\Audience\AudienceClosedDay::pending();
		$this->assertNotNull( $pending );
		$this->assertSame( 'add_global_holiday', $pending['fields']['ffc_action'] );
		\FreeFormCertificate\Audience\AudienceClosedDay::reset();
	}

	public function test_a_confirmed_global_holiday_is_saved_and_cancels_the_day(): void {
		global $wpdb;
		$wpdb->shouldReceive( 'esc_like' )->andReturnUsing( static fn( $text ) => $text );
		$wpdb->shouldReceive( 'get_results' )->andReturn( array( (object) array( 'id' => 41 ) ) );
		$wpdb->shouldReceive( 'query' )->once()->andReturn( 1 );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'current_time' )->justReturn( '2026-12-20 10:00:00' );
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		$cancelled     = CallLog::record( 'do_action' );
		$update_option = CallLog::record( 'update_option', true );

		$redirect = $this->add_global_holiday( array( \FreeFormCertificate\Audience\AudienceClosedDay::CONFIRM_FIELD => '1' ) );

		$this->assertStringContainsString( 'message=holiday_added_cancelled&cancelled=1', $redirect );
		$this->assertSame( 1, $update_option->count() );
		$this->assertSame( 1, $cancelled->count() );
	}

	// ==================================================================
	// render_page() — default tab
	// ==================================================================

	public function test_render_page_renders_general_tab(): void {
		Functions\when( 'date_i18n' )->alias( function ( $f, $t = null ) { return date( $f, $t ?? time() ); } );
		Functions\when( 'wp_nonce_url' )->justReturn( '/' );

		$page = new AudienceAdminSettings( 'ffc-scheduling', \Mockery::mock( \FreeFormCertificate\Audience\AudienceAdminImport::class )->shouldIgnoreMissing() );
		ob_start();
		$page->render_page();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'wrap', $output );
	}

	/**
	 * Regression: a holiday saved as 05/06 must render as 05/06, not 04/06.
	 * Holiday dates are wall-clock DATE strings; rendering them through the
	 * instant API on a UTC-3 site rolled them back one day. Drives a UTC-3
	 * site with a timezone-honouring wp_date stub and asserts the list shows
	 * the literal date.
	 */
	public function test_general_tab_renders_holiday_date_without_timezone_shift(): void {
		$prev_tz = date_default_timezone_get(); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_get
		date_default_timezone_set( 'UTC' ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set

		Functions\when( 'date_i18n' )->alias( function ( $f, $t = null ) { return date( $f, $t ?? time() ); } );
		Functions\when( 'wp_nonce_url' )->justReturn( '/' );
		Functions\when( 'get_option' )->alias( function ( $key, $default = false ) {
			if ( 'ffc_global_holidays' === $key ) {
				return array( array( 'date' => '2026-06-05', 'description' => 'Test holiday' ) );
			}
			if ( 'ffc_settings' === $key ) {
				return array();
			}
			return false !== $default ? $default : '';
		} );
		Functions\when( 'wp_timezone' )->alias( static function () {
			return new \DateTimeZone( '-03:00' );
		} );
		Functions\when( 'wp_date' )->alias( static function ( $format, $ts = null, $tz = null ) {
			$ts = null === $ts ? time() : (int) $ts;
			$dt = ( new \DateTimeImmutable( '@' . $ts ) )->setTimezone(
				$tz instanceof \DateTimeZone ? $tz : new \DateTimeZone( 'UTC' )
			);
			return $dt->format( $format );
		} );

		$page = new AudienceAdminSettings( 'ffc-scheduling', \Mockery::mock( \FreeFormCertificate\Audience\AudienceAdminImport::class )->shouldIgnoreMissing() );
		ob_start();
		$page->render_page();
		$output = ob_get_clean();

		date_default_timezone_set( $prev_tz ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set

		$this->assertStringContainsString( '05/06/2026', $output );
		$this->assertStringNotContainsString( '04/06/2026', $output );
	}

	// ==================================================================
	// render_page() — every tab, the fallback and an extension tab
	// ==================================================================

	private function page( ?\FreeFormCertificate\Audience\AudienceAdminImport $import = null ): AudienceAdminSettings {
		return new AudienceAdminSettings(
			'ffc-scheduling',
			$import ?? \Mockery::mock( \FreeFormCertificate\Audience\AudienceAdminImport::class )->shouldIgnoreMissing()
		);
	}

	private function render( AudienceAdminSettings $page ): string {
		ob_start();
		try {
			$page->render_page();
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}

	public function test_render_page_self_scheduling_tab_shows_the_stored_messages(): void {
		$_GET['tab'] = 'self-scheduling';
		Functions\when( 'get_option' )->alias( function ( $key, $default = false ) {
			if ( 'ffc_ss_private_display_mode' === $key ) {
				return 'hide';
			}
			return 'ffc_ss_business_hours_booking_message' === $key ? 'Stored booking text' : $default;
		} );

		$html = $this->render( $this->page() );

		// #1745: the display mode is a steps control, most shown first.
		$this->assertStringContainsString( 'id="ffc_ss_private_display_mode-3" name="ffc_ss_private_display_mode" value="hide" checked', $html );
		$this->assertStringNotContainsString( '<select name="ffc_ss_private_display_mode"', $html );

		$this->assertStringContainsString( 'id="ffc-scheduling-tabpanel-self-scheduling"', $html );
		$this->assertStringContainsString( 'Stored booking text', $html );
		$this->assertStringContainsString( 'save_ss_visibility_settings', $html );
	}

	public function test_render_page_audience_tab_shows_its_form(): void {
		$_GET['tab'] = 'audience';

		$html = $this->render( $this->page() );

		$this->assertStringContainsString( 'id="ffc-scheduling-tabpanel-audience"', $html );
		$this->assertStringContainsString( 'save_aud_visibility_settings', $html );
		// The menu is a nav of page links: the shown page carries aria-current (#2344).
		$this->assertMatchesRegularExpression( '#<nav class="ffc-settings-tabs__nav" aria-label="Sections">#', $html );
		$this->assertMatchesRegularExpression( '#id="ffc-scheduling-tabnav-audience"[^>]*aria-current="page"#', $html );
		$this->assertStringNotContainsString( 'role="tab"', $html );
		$this->assertStringContainsString( 'id="ffc_aud_private_display_mode-2" name="ffc_aud_private_display_mode" value="show_message" checked', $html, 'The default is the middle position.' );
	}

	public function test_audience_tab_environments_button_opens_the_environments_view(): void {
		// #1761: Environments is a view of Audience Calendars.
		$_GET['tab'] = 'audience';
		Functions\when( 'admin_url' )->returnArg();

		$html = $this->render( $this->page() );

		$this->assertStringContainsString( '<a href="admin.php?page=ffc-scheduling-calendars&view=environments" class="ffc-btn ffc-btn-neutral ffc-icon-building">Environments</a>', $html );
		$this->assertStringNotContainsString( 'ffc-scheduling-environments', $html );
	}

	public function test_render_page_checkin_tab_is_one_form_with_a_save_button(): void {
		$_GET['tab'] = 'checkin';
		Functions\when( 'get_option' )->alias( static fn ( $key, $default = false ) => 'ffc_settings' === $key ? array( 'terminal_camera' => 1 ) : $default );
		Functions\when( 'selected' )->alias( static function ( $a, $b = true, $echo = true ) {
			$out = (string) $a === (string) $b ? ' selected="selected"' : '';
			if ( $echo ) {
				echo $out; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- test stub.
			}
			return $out;
		} );

		$html = $this->render( $this->page() );

		$this->assertStringContainsString( 'id="ffc-scheduling-tabpanel-checkin"', $html );
		$this->assertMatchesRegularExpression( '/name="terminal_camera"[^>]*checked/', $html );
		$this->assertStringNotContainsString( 'data-ffc-autosave-key', $html, 'the approved screen saves with one button (#2782)' );
		$this->assertStringContainsString( 'name="ffc_action" value="save_checkin_settings"', $html );
		$this->assertStringContainsString( 'Save changes', $html );
		foreach ( array( 'terminal_site_limit' => '10', 'terminal_event_limit' => '3' ) as $key => $value ) {
			$this->assertMatchesRegularExpression( '/name="' . $key . '"[^>]*required[^>]*value="' . $value . '"/s', $html, $key );
		}
		$this->assertMatchesRegularExpression( '/<select[^>]*name="terminal_auto_end_hours".*<option value="2" selected="selected">/s', $html, 'a 1 / 2 / 4 h select' );
		$this->assertStringContainsString( 'Today: 0 of 10.', $html );
		foreach ( array( 'Check-in paths for new events', 'QR reading', 'Pairing lock', 'Presence devices', 'See devices and releases' ) as $text ) {
			$this->assertStringContainsString( $text, $html );
		}
	}

	public function test_render_page_import_tab_delegates_to_the_import_page(): void {
		$_GET['tab'] = 'import';
		$import      = \Mockery::mock( \FreeFormCertificate\Audience\AudienceAdminImport::class );
		$import->shouldReceive( 'render_content' )->once()->andReturnUsing( function () { echo '<import-body>'; } );

		$html = $this->render( $this->page( $import ) );

		$this->assertStringContainsString( '<import-body>', $html );
	}

	public function test_render_page_falls_back_to_general_for_an_unknown_tab(): void {
		$_GET['tab'] = 'nope';
		Functions\when( 'wp_nonce_url' )->justReturn( '/' );

		$html = $this->render( $this->page() );

		$this->assertStringContainsString( 'id="ffc-scheduling-tabpanel-general"', $html );
		$this->assertStringNotContainsString( 'tabpanel-nope', $html );
	}

	public function test_render_page_renders_a_filter_contributed_tab_through_its_action(): void {
		$_GET['tab'] = 'receipt';
		\Brain\Monkey\Filters\expectApplied( 'ffc_scheduling_settings_tabs' )->once()->andReturnUsing(
			function ( $tabs ) {
				$tabs['receipt'] = array( 'label' => 'Receipt', 'icon' => 'ffc-icon-file' );
				return $tabs;
			}
		);
		\Brain\Monkey\Actions\expectDone( 'ffc_scheduling_settings_render_tab_receipt' )->once();

		$html = $this->render( $this->page() );

		$this->assertStringContainsString( 'id="ffc-scheduling-tabpanel-receipt"', $html );
		$this->assertStringContainsString( '<span class="ffc-settings-tabs__label">Receipt</span>', $html );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function every_tab(): array {
		return array(
			'general'         => array( 'general' ),
			'self-scheduling' => array( 'self-scheduling' ),
			'audience'        => array( 'audience' ),
			'import'          => array( 'import' ),
			'checkin'         => array( 'checkin' ),
			'extension tab'   => array( 'receipt' ),
		);
	}

	/**
	 * @dataProvider every_tab
	 */
	public function test_render_page_prints_the_notices_once_on_every_tab( string $tab ): void {
		// Only the Import & Export tab printed `ffc_audience` notices, so the
		// "… settings saved." and `?message=holiday_*` feedback of the other
		// tabs never showed (#1771).
		$_GET['tab'] = $tab;
		Functions\when( 'wp_nonce_url' )->justReturn( '/' );
		\Brain\Monkey\Filters\expectApplied( 'ffc_scheduling_settings_tabs' )->andReturnUsing(
			static function ( $tabs ) {
				$tabs['receipt'] = array( 'label' => 'Receipt', 'icon' => 'ffc-icon-file' );
				return $tabs;
			}
		);
		$calls = array();
		Functions\when( 'get_settings_errors' )->alias(
			static function ( ...$args ) use ( &$calls ) {
				$calls[] = $args;
				return array();
			}
		);

		$this->render( $this->page() );

		$this->assertSame( array( array( 'ffc_audience' ) ), $calls );
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function holiday_messages(): array {
		return array(
			'added'   => array( 'holiday_added', 'Holiday added successfully.' ),
			'deleted' => array( 'holiday_deleted', 'Holiday deleted successfully.' ),
		);
	}

	/**
	 * @dataProvider holiday_messages
	 */
	public function test_global_holiday_redirect_message_becomes_a_notice( string $message, string $text ): void {
		$_POST   = array();
		$_GET    = array( 'page' => 'ffc-scheduling-settings', 'tab' => 'general', 'message' => $message );
		$notices = array();
		Functions\when( 'add_settings_error' )->alias(
			static function ( $setting, $code, $msg, $type ) use ( &$notices ) {
				$notices[] = array( $setting, $msg, $type );
				return true;
			}
		);

		try {
			$this->page()->handle_global_holiday_actions();
		} finally {
			$_GET = array();
		}

		$this->assertSame( array( array( 'ffc_audience', $text, 'success' ) ), $notices );
	}

	/**
	 * @return array<string, array{0: int, 1: int, 2: string}>
	 */
	public static function cancelled_notices(): array {
		return array(
			'bookings only'     => array( 2, 0, 'Holiday added. %d bookings were cancelled and their participants were e-mailed.' ),
			'appointments only' => array( 0, 1, 'Holiday added. %d personal calendar appointment was cancelled.' ),
			'both'              => array( 1, 3, 'Holiday added. %d booking was cancelled and its participants were e-mailed. %d personal calendar appointments were cancelled.' ),
		);
	}

	/**
	 * The notice says what the holiday cancelled, bookings and appointments
	 * apart (#2244).
	 *
	 * @dataProvider cancelled_notices
	 */
	public function test_the_cancelled_notice_names_bookings_and_appointments( int $bookings, int $appointments, string $text ): void {
		Functions\when( '_n' )->alias( static fn( $single, $plural, $n ) => 1 === $n ? $single : $plural );
		$_GET    = array(
			'page'         => 'ffc-scheduling-settings',
			'message'      => 'holiday_added_cancelled',
			'cancelled'    => (string) $bookings,
			'appointments' => (string) $appointments,
		);
		$notices = $this->record_notices();

		try {
			$this->page()->handle_global_holiday_actions();
		} finally {
			$_GET = array();
		}

		$this->assertSame( array( str_replace( '%d', '%s', $text ) ), array_map( static fn( $n ) => preg_replace( '/\d+/', '%s', $n ), $notices->getArrayCopy() ) );
	}

	public function test_global_holiday_message_is_ignored_on_another_screen(): void {
		$_POST = array();
		$_GET  = array( 'page' => 'ffc-scheduling-calendars', 'message' => 'holiday_deleted' );
		$log   = CallLog::record( 'add_settings_error', true );

		try {
			$this->page()->handle_global_holiday_actions();
		} finally {
			$_GET = array();
		}

		$this->assertSame( 0, $log->count() );
	}

	// ==================================================================
	// handle_visibility_settings() — the three forms
	// ==================================================================

	/**
	 * @return \ArrayObject<string, mixed> option => value written.
	 */
	private function record_writes(): \ArrayObject {
		$written = new \ArrayObject();
		Functions\when( 'update_option' )->alias(
			static function ( $key, $value ) use ( $written ) {
				$written[ $key ] = $value;
				return true;
			}
		);
		return $written;
	}

	/**
	 * @return \ArrayObject<int, string>
	 */
	private function record_notices(): \ArrayObject {
		$notices = new \ArrayObject();
		Functions\when( 'add_settings_error' )->alias(
			static function ( $setting, $code, $message ) use ( $notices ) {
				$notices[] = $message;
			}
		);
		return $notices;
	}

	public function test_the_checkin_tab_saves_its_keys_and_keeps_the_others(): void {
		Functions\when( 'get_option' )->alias( static fn ( $key, $default = false ) => 'ffc_settings' === $key ? array( 'other' => 'kept', 'terminal_site_limit' => 7 ) : $default );
		$written = $this->record_writes();
		$notices = $this->record_notices();
		$_POST   = array(
			'ffc_action'                 => 'save_checkin_settings',
			'ffc_checkin_settings_nonce' => 'n',
			'checkin_path_qr'            => '1',
			'terminal_camera'            => '1',
			'terminal_site_limit'        => '',
			'terminal_event_limit'       => '99',
			'terminal_auto_end_hours'    => '4',
		);

		$this->page()->handle_visibility_settings();
		$_POST = array();

		$saved = $written['ffc_settings'];
		$this->assertSame( 'kept', $saved['other'] );
		$this->assertSame( 1, $saved['checkin_path_qr'] );
		$this->assertSame( 0, $saved['checkin_path_terminal'], 'an unticked switch posts nothing and saves off' );
		$this->assertSame( 1, $saved['terminal_camera'] );
		$this->assertSame( 7, $saved['terminal_site_limit'], 'an empty number keeps the stored value' );
		$this->assertSame( \FreeFormCertificate\Audience\AudienceCheckinSettings::EVENT_LIMIT_MAX, $saved['terminal_event_limit'], 'bounded' );
		$this->assertSame( 4, $saved['terminal_auto_end_hours'] );
		$this->assertSame( array( 'Check-in settings saved.' ), $notices->getArrayCopy() );
	}

	public function test_the_checkin_tab_with_a_bad_nonce_writes_nothing(): void {
		Functions\when( 'wp_verify_nonce' )->justReturn( false );
		$written = $this->record_writes();
		$_POST   = array(
			'ffc_action'                 => 'save_checkin_settings',
			'ffc_checkin_settings_nonce' => 'forged',
			'terminal_camera'            => '1',
		);

		$this->page()->handle_visibility_settings();
		$_POST = array();

		$this->assertCount( 0, $written );
	}

	public function test_visibility_settings_need_the_manage_capability(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		$written = $this->record_writes();
		$_POST   = array(
			'ffc_action'              => 'save_ss_visibility_settings',
			'ffc_ss_visibility_nonce' => 'n',
		);

		$this->page()->handle_visibility_settings();
		$_POST = array();

		$this->assertCount( 0, $written );
	}

	public function test_self_scheduling_visibility_with_a_bad_nonce_writes_nothing(): void {
		Functions\when( 'wp_verify_nonce' )->justReturn( false );
		$written = $this->record_writes();
		$_POST   = array(
			'ffc_action'              => 'save_ss_visibility_settings',
			'ffc_ss_visibility_nonce' => 'forged',
		);

		$this->page()->handle_visibility_settings();
		$_POST = array();

		$this->assertCount( 0, $written );
	}

	public function test_self_scheduling_visibility_coerces_an_unknown_display_mode(): void {
		$written = $this->record_writes();
		$notices = $this->record_notices();
		$_POST   = array(
			'ffc_action'                  => 'save_ss_visibility_settings',
			'ffc_ss_visibility_nonce'     => 'n',
			'ffc_ss_private_display_mode' => 'shout',
		);

		$this->page()->handle_visibility_settings();
		$_POST = array();

		$this->assertSame( 'show_message', $written['ffc_ss_private_display_mode'] );
		$this->assertSame( '', $written['ffc_ss_visibility_message'], 'An absent field stores an empty string.' );
		$this->assertSame( array( 'Personal Calendars visibility settings saved.' ), $notices->getArrayCopy() );
	}

	public function test_business_hours_messages_are_saved(): void {
		$written = $this->record_writes();
		$notices = $this->record_notices();
		$_POST   = array(
			'ffc_action'                            => 'save_ss_business_hours_settings',
			'ffc_ss_business_hours_nonce'           => 'n',
			'ffc_ss_business_hours_viewing_message' => 'View during %hours%',
			'ffc_ss_business_hours_booking_message' => 'Book during %hours%',
		);

		$this->page()->handle_visibility_settings();
		$_POST = array();

		$this->assertSame(
			array(
				'ffc_ss_business_hours_viewing_message' => 'View during %hours%',
				'ffc_ss_business_hours_booking_message' => 'Book during %hours%',
			),
			$written->getArrayCopy()
		);
		$this->assertSame( array( 'Business hours restriction messages saved.' ), $notices->getArrayCopy() );
	}

	/**
	 * @return array<string, array{0: string, 1: int|null}>
	 */
	public static function closeout_days(): array {
		return array(
			'a number'          => array( '14', 14 ),
			'zero turns it off' => array( '0', 0 ),
			'above the cap'     => array( '9999', 365 ),
			'below zero'        => array( '-4', 0 ),
			'empty keeps it'    => array( '', null ),
			'not a number'      => array( 'abc', null ),
		);
	}

	/**
	 * @dataProvider closeout_days
	 */
	public function test_closeout_days_are_clamped_and_an_empty_field_writes_nothing( string $posted, ?int $expected ): void {
		$written = $this->record_writes();
		$notices = $this->record_notices();
		$_POST   = array(
			'ffc_action'            => 'save_ss_closeout_settings',
			'ffc_ss_closeout_nonce' => 'n',
			'ffc_ss_closeout_days'  => $posted,
		);

		$this->page()->handle_visibility_settings();
		$_POST = array();

		if ( null === $expected ) {
			$this->assertCount( 0, $written );
			$this->assertSame( array( 'Not saved: enter a number of days from 0 to 365.' ), $notices->getArrayCopy() );
			return;
		}
		$this->assertSame( array( 'ffc_ss_closeout_days' => $expected ), $written->getArrayCopy() );
		$this->assertSame( array( 'Old appointment close-out saved.' ), $notices->getArrayCopy() );
	}

	public function test_closeout_days_without_a_nonce_are_ignored(): void {
		$written = $this->record_writes();
		$_POST   = array(
			'ffc_action'           => 'save_ss_closeout_settings',
			'ffc_ss_closeout_days' => '3',
		);

		$this->page()->handle_visibility_settings();
		$_POST = array();

		$this->assertCount( 0, $written );
	}

	public function test_business_hours_messages_without_a_nonce_are_ignored(): void {
		$written = $this->record_writes();
		$_POST   = array( 'ffc_action' => 'save_ss_business_hours_settings' );

		$this->page()->handle_visibility_settings();
		$_POST = array();

		$this->assertCount( 0, $written );
	}

	public function test_audience_visibility_normalises_the_mode_and_the_colour(): void {
		$written = $this->record_writes();
		$notices = $this->record_notices();
		$_POST   = array(
			'ffc_action'                       => 'save_aud_visibility_settings',
			'ffc_aud_visibility_nonce'         => 'n',
			'ffc_aud_private_display_mode'     => 'show_title_message',
			'ffc_aud_visibility_message'       => 'Log in',
			'ffc_aud_scheduling_message'       => 'Book',
			'ffc_aud_multiple_audiences_color' => ' #AABBCC ',
			'ffc_aud_self_join_note'           => '<p>Ask <strong>HR</strong>.</p>',
		);

		$this->page()->handle_visibility_settings();
		$_POST = array();

		$this->assertSame(
			array(
				'ffc_aud_private_display_mode'     => 'show_title_message',
				'ffc_aud_visibility_message'       => 'Log in',
				'ffc_aud_scheduling_message'       => 'Book',
				'ffc_aud_multiple_audiences_color' => '#aabbcc',
				'ffc_aud_self_join_note'           => '<p>Ask <strong>HR</strong>.</p>',
			),
			$written->getArrayCopy()
		);
		$this->assertSame( array( 'Audience visibility settings saved.' ), $notices->getArrayCopy() );
	}

	public function test_audience_visibility_drops_an_invalid_colour_and_mode(): void {
		$written = $this->record_writes();
		$this->record_notices();
		$_POST = array(
			'ffc_action'                       => 'save_aud_visibility_settings',
			'ffc_aud_visibility_nonce'         => 'n',
			'ffc_aud_private_display_mode'     => 'loud',
			'ffc_aud_multiple_audiences_color' => 'red; background:url(x)',
		);

		$this->page()->handle_visibility_settings();
		$_POST = array();

		$this->assertSame( 'show_message', $written['ffc_aud_private_display_mode'] );
		$this->assertSame( '', $written['ffc_aud_multiple_audiences_color'] );
	}

	/**
	 * @return iterable<string, array{0: string, 1: int|null}>
	 */
	public static function posted_self_join_limits(): iterable {
		yield 'in range' => array( '5', 5 );
		yield 'above the ceiling clamps' => array( '99', 20 );
		yield 'below the floor clamps' => array( '0', 1 );
		yield 'empty keeps the stored value' => array( '', null );
		yield 'not a number keeps the stored value' => array( 'many', null );
	}

	/**
	 * The self-join limit is clamped on save, and a cleared or non-numeric
	 * field writes nothing rather than a zero limit (#1916).
	 *
	 * @dataProvider posted_self_join_limits
	 *
	 * @param string   $posted   Posted value.
	 * @param int|null $expected Written value, null for no write.
	 */
	public function test_audience_visibility_saves_the_self_join_limit( string $posted, ?int $expected ): void {
		$written = $this->record_writes();
		$this->record_notices();
		$_POST = array(
			'ffc_action'                   => 'save_aud_visibility_settings',
			'ffc_aud_visibility_nonce'     => 'n',
			'ffc_aud_max_self_join_groups' => $posted,
		);

		$this->page()->handle_visibility_settings();
		$_POST = array();

		if ( null === $expected ) {
			$this->assertArrayNotHasKey( 'ffc_aud_max_self_join_groups', $written->getArrayCopy() );
			$this->assertArrayHasKey( 'ffc_aud_private_display_mode', $written->getArrayCopy(), 'the rest of the form still saves' );
		} else {
			$this->assertSame( $expected, $written['ffc_aud_max_self_join_groups'] );
		}
	}

	/**
	 * @return iterable<string, array{0: string, 1: int|null}>
	 */
	public static function posted_range_limits(): iterable {
		yield 'a value inside the range' => array( '90', 90 );
		yield 'above a year clamps' => array( '500', 365 );
		yield 'below one day clamps' => array( '0', 1 );
		yield 'empty keeps the stored value' => array( '', null );
	}

	/**
	 * The longest booking range is clamped to 1–365 on save, and a cleared
	 * field writes nothing (#2243).
	 *
	 * @dataProvider posted_range_limits
	 *
	 * @param string   $posted   Posted value.
	 * @param int|null $expected Written value, null for no write.
	 */
	public function test_audience_visibility_saves_the_range_limit( string $posted, ?int $expected ): void {
		$written = $this->record_writes();
		$this->record_notices();
		$_POST = array(
			'ffc_action'               => 'save_aud_visibility_settings',
			'ffc_aud_visibility_nonce' => 'n',
			'ffc_aud_max_range_days'   => $posted,
		);

		$this->page()->handle_visibility_settings();
		$_POST = array();

		if ( null === $expected ) {
			$this->assertArrayNotHasKey( 'ffc_aud_max_range_days', $written->getArrayCopy() );
		} else {
			$this->assertSame( $expected, $written['ffc_aud_max_range_days'] );
		}
	}

	public function test_audience_tab_draws_the_range_limit_field_with_its_default(): void {
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) => false !== $default ? $default : '' );
		$_GET['tab'] = 'audience';

		$html = $this->render( $this->page() );

		$this->assertMatchesRegularExpression(
			'/<input type="number" name="ffc_aud_max_range_days" id="ffc_aud_max_range_days" class="small-text" required\s+min="1"\s+max="365"\s+value="30">/',
			$html
		);
		$this->assertLessThan( (int) strpos( $html, '</form>' ), (int) strpos( $html, 'name="ffc_aud_max_range_days"' ), 'the Save button posts the limit too' );
	}

	public function test_audience_visibility_saves_the_template_for_new_calendars_only_when_it_is_a_certificate_template(): void {
		Functions\when( 'get_post' )->alias(
			static function ( $id ) {
				if ( 30 !== (int) $id ) {
					return null;
				}
				$post              = new \WP_Post();
				$post->post_type   = 'ffc_cert_template';
				$post->post_status = 'publish';
				return $post;
			}
		);
		Functions\when( 'get_post_meta' )->justReturn( '' );
		$written = $this->record_writes();
		$this->record_notices();
		$_POST = array(
			'ffc_action'                   => 'save_aud_visibility_settings',
			'ffc_aud_visibility_nonce'     => 'n',
			'ffc_aud_certificate_template' => '30',
		);
		$this->page()->handle_visibility_settings();
		$this->assertSame( 30, $written['ffc_aud_certificate_template'] );

		$_POST['ffc_aud_certificate_template'] = '12';
		$this->page()->handle_visibility_settings();
		$_POST = array();
		$this->assertSame( 0, $written['ffc_aud_certificate_template'], 'an id that is no certificate template clears it (#3357)' );
	}

	public function test_audience_tab_lists_the_certificate_templates_inside_the_form(): void {
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) => 'ffc_aud_certificate_template' === $key ? 30 : ( false !== $default ? $default : '' ) );
		Functions\when( 'get_post' )->alias(
			static function ( $id ) {
				$post              = new \WP_Post();
				$post->ID          = (int) $id;
				$post->post_type   = 'ffc_cert_template';
				$post->post_status = 'publish';
				$post->post_title  = 'Classic';
				return $post;
			}
		);
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'get_posts' )->alias( static fn( $args ) => 'ffc_cert_template' === ( $args['post_type'] ?? '' ) ? array( get_post( 30 ) ) : array() );
		Functions\when( 'selected' )->alias(
			static function ( $a, $b ) {
				echo (string) $a === (string) $b ? ' selected="selected"' : '';
			}
		);
		$_GET['tab'] = 'audience';

		$html = $this->render( $this->page() );

		$this->assertMatchesRegularExpression( '/<select name="ffc_aud_certificate_template" id="ffc_aud_certificate_template">\s*<option value="0">[^<]*<\/option>\s*<option value="30"\s*selected="selected">Classic<\/option>/', $html );
		$this->assertLessThan( (int) strpos( $html, '</form>' ), (int) strpos( $html, 'name="ffc_aud_certificate_template"' ), 'the Save button posts it' );
	}

	public function test_self_join_limit_without_the_capability_is_not_saved(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		$written = $this->record_writes();
		$_POST   = array(
			'ffc_action'                   => 'save_aud_visibility_settings',
			'ffc_aud_visibility_nonce'     => 'n',
			'ffc_aud_max_self_join_groups' => '5',
		);

		$this->page()->handle_visibility_settings();
		$_POST = array();

		$this->assertCount( 0, $written );
	}

	public function test_audience_tab_draws_the_self_join_limit_field(): void {
		Functions\when( 'get_option' )->alias(
			static function ( $key, $default = false ) {
				if ( 'ffc_aud_max_self_join_groups' === $key ) {
					return '6';
				}
				return false !== $default ? $default : '';
			}
		);
		$_GET['tab'] = 'audience';

		$html = $this->render( $this->page() );

		$this->assertMatchesRegularExpression(
			'/<input type="number" name="ffc_aud_max_self_join_groups" id="ffc_aud_max_self_join_groups" class="small-text" required\s+min="1"\s+max="20"\s+value="6">/',
			$html
		);
		$form_end = (int) strpos( $html, '</form>' );
		$this->assertLessThan( $form_end, (int) strpos( $html, 'name="ffc_aud_max_self_join_groups"' ), 'the Save button posts the limit too' );
	}

	public function test_audience_visibility_with_a_bad_nonce_writes_nothing(): void {
		Functions\when( 'wp_verify_nonce' )->justReturn( false );
		$written = $this->record_writes();
		$_POST   = array(
			'ffc_action'               => 'save_aud_visibility_settings',
			'ffc_aud_visibility_nonce' => 'forged',
		);

		$this->page()->handle_visibility_settings();
		$_POST = array();

		$this->assertCount( 0, $written );
	}

	// ==================================================================
	// handle_global_holiday_actions() — add and delete
	// ==================================================================

	/**
	 * @return \ArrayObject<int, string> Redirect targets; the redirect throws to stand in for exit.
	 */
	private function record_redirects(): \ArrayObject {
		$redirects = new \ArrayObject();
		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( $url ) use ( $redirects ) {
				$redirects[] = $url;
				throw new \RuntimeException( 'redirected' );
			}
		);
		return $redirects;
	}

	private function run_holiday_action(): void {
		try {
			$this->page()->handle_global_holiday_actions();
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirected', $e->getMessage() );
		} finally {
			$_POST = array();
			$_GET  = array();
		}
	}

	/**
	 * @param list<array{date: string, description: string}> $stored
	 */
	private function stored_holidays( array $stored ): void {
		Functions\when( 'get_option' )->alias( function ( $key, $default = false ) use ( $stored ) {
			return 'ffc_global_holidays' === $key ? $stored : $default;
		} );
	}

	public function test_saving_the_calendar_appearance_stores_colours_names_and_switch(): void {
		Functions\when( 'sanitize_hex_color' )->returnArg();
		$written   = $this->record_writes();
		$redirects = $this->record_redirects();
		$_POST     = array(
			'ffc_action'                    => 'save_calendar_appearance',
			'ffc_calendar_appearance_nonce' => 'n',
			'calendar_color'                => array( 'booked' => '#123456' ),
			'calendar_legend'               => array( 'closed' => 'Encerrado' ),
			'calendar_cell'                 => array( 'closed' => 'Fechado' ),
		);

		$this->run_holiday_action();

		$stored = $written['ffc_calendar_appearance'];
		$this->assertSame( '#123456', $stored['colors']['booked'] );
		$this->assertSame( 'Encerrado', $stored['legend']['closed'] );
		$this->assertSame( 'Fechado', $stored['cell']['closed'] );
		$this->assertFalse( $stored['show_closed_label'], 'An unticked switch posts nothing, which is off.' );
		$this->assertSame( array( 'https://example.com/wp-admin/' ), $redirects->getArrayCopy() );
	}

	public function test_restoring_the_calendar_appearance_deletes_the_option(): void {
		$deleted = array();
		Functions\when( 'delete_option' )->alias(
			static function ( $name ) use ( &$deleted ) {
				$deleted[] = $name;
				return true;
			}
		);
		$written   = $this->record_writes();
		$redirects = $this->record_redirects();
		$_POST     = array(
			'ffc_action'                    => 'save_calendar_appearance',
			'ffc_calendar_appearance_nonce' => 'n',
			'calendar_appearance_reset'     => '1',
			'calendar_color'                => array( 'booked' => '#123456' ),
		);

		$this->run_holiday_action();

		$this->assertSame( array( 'ffc_calendar_appearance' ), $deleted );
		$this->assertArrayNotHasKey( 'ffc_calendar_appearance', $written->getArrayCopy(), 'Restore ignores the posted values.' );
		$this->assertCount( 1, $redirects );
	}

	public function test_the_calendar_appearance_is_not_saved_on_a_bad_nonce(): void {
		Functions\when( 'wp_verify_nonce' )->justReturn( false );
		$written = $this->record_writes();
		$_POST   = array(
			'ffc_action'                    => 'save_calendar_appearance',
			'ffc_calendar_appearance_nonce' => 'bad',
			'calendar_color'                => array( 'booked' => '#123456' ),
		);

		$this->run_holiday_action();

		$this->assertArrayNotHasKey( 'ffc_calendar_appearance', $written->getArrayCopy() );
	}

	public function test_adding_a_new_holiday_appends_it_and_redirects(): void {
		$this->stored_holidays( array( array( 'date' => '2026-01-01', 'description' => 'New Year' ) ) );
		$written   = $this->record_writes();
		$redirects = $this->record_redirects();
		$_POST     = array(
			'ffc_action'                 => 'add_global_holiday',
			'ffc_global_holiday_nonce'   => 'n',
			'global_holiday_date'        => '2026-12-25',
			'global_holiday_description' => 'Christmas',
			'global_holiday_kind'        => 'optional',
		);

		$this->run_holiday_action();

		// The kind is stored with the new entry (#2202); the one stored
		// before carries none and keeps reading as a holiday.
		$this->assertSame(
			array(
				array( 'date' => '2026-01-01', 'description' => 'New Year' ),
				array( 'date' => '2026-12-25', 'description' => 'Christmas', 'kind' => 'optional' ),
			),
			$written['ffc_global_holidays']
		);
		$this->assertSame( array( 'https://example.com/wp-admin/' ), $redirects->getArrayCopy() );
	}

	public function test_adding_a_duplicate_or_empty_date_changes_nothing(): void {
		$this->stored_holidays( array( array( 'date' => '2026-12-25', 'description' => 'Christmas' ) ) );
		$written   = $this->record_writes();
		$redirects = $this->record_redirects();

		$_POST = array(
			'ffc_action'               => 'add_global_holiday',
			'ffc_global_holiday_nonce' => 'n',
			'global_holiday_date'      => '2026-12-25',
		);
		$this->run_holiday_action();
		$_POST = array(
			'ffc_action'               => 'add_global_holiday',
			'ffc_global_holiday_nonce' => 'n',
			'global_holiday_date'      => '',
		);
		$this->run_holiday_action();

		$this->assertCount( 0, $written );
		$this->assertCount( 2, $redirects, 'Both still return to the General tab.' );
	}

	public function test_adding_a_holiday_with_a_bad_nonce_is_ignored(): void {
		Functions\when( 'wp_verify_nonce' )->justReturn( false );
		$written   = $this->record_writes();
		$redirects = $this->record_redirects();
		$_POST     = array(
			'ffc_action'               => 'add_global_holiday',
			'ffc_global_holiday_nonce' => 'forged',
			'global_holiday_date'      => '2026-12-25',
		);

		$this->run_holiday_action();

		$this->assertCount( 0, $written );
		$this->assertCount( 0, $redirects );
	}

	public function test_deleting_a_holiday_removes_that_date(): void {
		$this->stored_holidays(
			array(
				array( 'date' => '2026-01-01', 'description' => 'A' ),
				array( 'date' => '2026-05-01', 'description' => 'B' ),
			)
		);
		$verified = array();
		Functions\when( 'wp_verify_nonce' )->alias(
			static function ( $nonce, $action ) use ( &$verified ) {
				$verified[] = $action;
				return true;
			}
		);
		$written   = $this->record_writes();
		$redirects = $this->record_redirects();
		$_GET      = array(
			'ffc_action'               => 'delete_global_holiday',
			'holiday_date'             => '2026-01-01',
			'ffc_global_holiday_nonce' => 'n',
		);

		$this->run_holiday_action();

		$this->assertSame( array( 'delete_global_holiday_2026-01-01' ), $verified, 'The nonce is bound to the date.' );
		$this->assertSame( array( array( 'date' => '2026-05-01', 'description' => 'B' ) ), $written['ffc_global_holidays'] );
		$this->assertCount( 1, $redirects );
	}

	/**
	 * The screen lists the holidays sorted by date while the option keeps
	 * them in the order they were added. Deleting by position removed the
	 * holiday stored at the shown row's position, a different day (#2010).
	 */
	public function test_deleting_a_holiday_stored_out_of_order_removes_the_one_shown(): void {
		$this->stored_holidays(
			array(
				array( 'date' => '2026-12-25', 'description' => 'Christmas' ),
				array( 'date' => '2026-01-01', 'description' => 'New Year' ),
				array( 'date' => '2026-05-01', 'description' => 'Labour Day' ),
			)
		);
		$written = $this->record_writes();
		$this->record_redirects();
		$_GET = array(
			'ffc_action'               => 'delete_global_holiday',
			'holiday_date'             => '2026-01-01',
			'ffc_global_holiday_nonce' => 'n',
		);

		$this->run_holiday_action();

		$this->assertSame(
			array(
				array( 'date' => '2026-12-25', 'description' => 'Christmas' ),
				array( 'date' => '2026-05-01', 'description' => 'Labour Day' ),
			),
			$written['ffc_global_holidays']
		);
	}

	public function test_deleting_an_unknown_date_writes_nothing(): void {
		$this->stored_holidays( array( array( 'date' => '2026-01-01', 'description' => 'A' ) ) );
		$written   = $this->record_writes();
		$redirects = $this->record_redirects();
		$_GET      = array(
			'ffc_action'               => 'delete_global_holiday',
			'holiday_date'             => '2026-07-04',
			'ffc_global_holiday_nonce' => 'n',
		);

		$this->run_holiday_action();

		$this->assertCount( 0, $written );
		$this->assertCount( 1, $redirects );
	}

	public function test_deleting_with_a_malformed_date_is_refused(): void {
		$this->stored_holidays( array( array( 'date' => '2026-01-01', 'description' => 'A' ) ) );
		$written   = $this->record_writes();
		$redirects = $this->record_redirects();
		$_GET      = array(
			'ffc_action'               => 'delete_global_holiday',
			'holiday_date'             => '0',
			'ffc_global_holiday_nonce' => 'n',
		);

		$this->run_holiday_action();

		$this->assertCount( 0, $written );
		$this->assertCount( 0, $redirects );
	}

	public function test_deleting_a_holiday_without_the_capability_is_refused(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		$written   = $this->record_writes();
		$redirects = $this->record_redirects();
		$_GET      = array(
			'ffc_action'               => 'delete_global_holiday',
			'holiday_date'             => '2026-01-01',
			'ffc_global_holiday_nonce' => 'n',
		);

		$this->run_holiday_action();

		$this->assertCount( 0, $written );
		$this->assertCount( 0, $redirects );
	}

	public function test_deleting_a_holiday_without_a_nonce_is_refused(): void {
		$written   = $this->record_writes();
		$redirects = $this->record_redirects();
		$_GET      = array(
			'ffc_action'   => 'delete_global_holiday',
			'holiday_date' => '2026-01-01',
		);

		$this->run_holiday_action();

		$this->assertCount( 0, $written );
		$this->assertCount( 0, $redirects );
	}

	// ==================================================================
	// Editing a global holiday (#2212)
	// ==================================================================

	/**
	 * @param array<string, string> $fields
	 */
	private function post_holiday_edit( array $fields ): void {
		$_POST = array_merge(
			array(
				'ffc_action'             => 'edit_global_holiday',
				'ffc_holiday_edit_nonce' => 'n',
				'holiday_original_date'  => '2026-12-25',
			),
			$fields
		);
		$this->run_holiday_action();
	}

	public function test_editing_a_holiday_replaces_the_entry_named_by_its_original_date(): void {
		$this->stored_holidays(
			array(
				array( 'date' => '2026-01-01', 'description' => 'New Year' ),
				array( 'date' => '2026-12-25', 'description' => 'Christmas' ),
			)
		);
		Functions\when( 'admin_url' )->alias( static fn( $path = '' ) => 'https://example.com/wp-admin/' . $path );
		$written   = $this->record_writes();
		$redirects = $this->record_redirects();

		$this->post_holiday_edit(
			array(
				'holiday_edit_date'        => '2026-12-24',
				'holiday_edit_description' => 'Christmas Eve',
				'holiday_edit_kind'        => 'optional',
			)
		);

		$this->assertSame(
			array(
				array( 'date' => '2026-01-01', 'description' => 'New Year' ),
				array( 'date' => '2026-12-24', 'description' => 'Christmas Eve', 'kind' => 'optional' ),
			),
			$written['ffc_global_holidays']
		);
		$this->assertCount( 1, $redirects );
		$this->assertStringContainsString( 'message=holiday_updated', $redirects[0] );
	}

	public function test_editing_a_holiday_onto_another_entrys_date_changes_nothing(): void {
		$this->stored_holidays(
			array(
				array( 'date' => '2026-01-01', 'description' => 'New Year' ),
				array( 'date' => '2026-12-25', 'description' => 'Christmas' ),
			)
		);
		Functions\when( 'admin_url' )->alias( static fn( $path = '' ) => 'https://example.com/wp-admin/' . $path );
		$written   = $this->record_writes();
		$redirects = $this->record_redirects();

		$this->post_holiday_edit( array( 'holiday_edit_date' => '2026-01-01' ) );

		$this->assertCount( 0, $written );
		$this->assertCount( 1, $redirects );
		$this->assertStringContainsString( 'message=holiday_not_updated', $redirects[0] );
	}

	public function test_editing_a_holiday_that_is_not_stored_or_to_an_invalid_date_changes_nothing(): void {
		$this->stored_holidays( array( array( 'date' => '2026-01-01', 'description' => 'New Year' ) ) );
		$written = $this->record_writes();
		$this->record_redirects();

		$this->post_holiday_edit( array( 'holiday_edit_date' => '2026-12-24' ) );
		$this->post_holiday_edit(
			array(
				'holiday_original_date' => '2026-01-01',
				'holiday_edit_date'     => '24/12/2026',
			)
		);

		$this->assertCount( 0, $written );
	}

	public function test_editing_a_holiday_without_a_nonce_or_the_capability_is_refused(): void {
		$this->stored_holidays( array( array( 'date' => '2026-12-25', 'description' => 'Christmas' ) ) );
		$written   = $this->record_writes();
		$redirects = $this->record_redirects();

		Functions\when( 'wp_verify_nonce' )->justReturn( false );
		$this->post_holiday_edit( array( 'holiday_edit_date' => '2026-12-24' ) );

		Functions\when( 'wp_verify_nonce' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->justReturn( false );
		$this->post_holiday_edit( array( 'holiday_edit_date' => '2026-12-24' ) );

		$this->assertCount( 0, $written );
		$this->assertCount( 0, $redirects );
	}
}
