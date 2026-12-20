<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use FreeFormCertificate\Tests\Support\FakeCredentials;
use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use FreeFormCertificate\SelfScheduling\AppointmentAjaxHandler;
use FreeFormCertificate\SelfScheduling\AppointmentHandler;
use FreeFormCertificate\Tests\Support\Identifiers;

/**
 * Tests for AppointmentAjaxHandler: AJAX endpoints for booking,
 * available slots, cancellation, and monthly booking counts.
 *
 * @covers \FreeFormCertificate\SelfScheduling\AppointmentAjaxHandler
 */
class AppointmentAjaxHandlerTest extends TestCase {

	use MockeryPHPUnitIntegration;

	private AppointmentAjaxHandler $ajax_handler;

	/** @var \Mockery\MockInterface&AppointmentHandler */
	private $handler;

	/** @var array<int, array{type: string, data: mixed}> Captured JSON responses in order */
	private array $json_responses = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		\FreeFormCertificate\Tests\Support\CaptchaScheme::insecure();

		// Translation stubs
		Functions\when( '__' )->returnArg();
		Functions\when( '_n' )->alias( static fn ( $single, $plural, $n ) => 1 === (int) $n ? $single : $plural );
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();

		// WordPress stubs
		Functions\when( 'add_action' )->justReturn( true );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_email' )->returnArg();
		Functions\when( 'sanitize_textarea_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'absint' )->alias( function ( $val ) {
			return abs( (int) $val );
		} );
		Functions\when( 'is_wp_error' )->alias( function ( $thing ) {
			return $thing instanceof \WP_Error;
		} );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'check_ajax_referer' )->justReturn( true );

		// wp_hash / wp_rand stubs (used by SecurityService captcha)
		Functions\when( 'wp_hash' )->alias( function ( $data ) {
			return md5( $data . FakeCredentials::WP_SALT );
		} );

		// Challenge signing key + single-redemption ledger (6.23.0).
		Functions\when( 'wp_salt' )->alias( function ( string $scheme = 'auth' ): string {
			return FakeCredentials::WP_SALT . '-' . $scheme;
		} );
		$this->transients = array();
		Functions\when( 'get_transient' )->alias( function ( string $key ) {
			return $this->transients[ $key ] ?? false;
		} );
		Functions\when( 'set_transient' )->alias( function ( string $key, $value ): bool {
			$this->transients[ $key ] = $value;
			return true;
		} );
		Functions\when( 'wp_rand' )->alias( function ( $min = 0, $max = 0 ) {
			return rand( $min, $max );
		} );
		Functions\when( 'wp_rand' )->alias( function ( $min = 0, $max = 0 ) {
			return rand( $min, $max );
		} );

		// Capture JSON responses and throw to halt execution (simulates wp_die)
		$this->json_responses = array();

		$responses = &$this->json_responses;
		Functions\when( 'wp_send_json_success' )->alias( function ( $data = null ) use ( &$responses ) {
			$responses[] = array( 'type' => 'success', 'data' => $data );
			throw new \RuntimeException( 'wp_send_json_success' );
		} );

		Functions\when( 'wp_send_json_error' )->alias( function ( $data = null ) use ( &$responses ) {
			$responses[] = array( 'type' => 'error', 'data' => $data );
			throw new \RuntimeException( 'wp_send_json_error' );
		} );

		// Mock $wpdb for repo constructors
		global $wpdb;
		$wpdb = Mockery::mock( 'wpdb' )->makePartial();
		$wpdb->prefix = 'wp_';
		// The real rate limiter (#2244) reads and records through its
		// repository: a quiet table answers nothing and accepts every write.
		$wpdb->shouldReceive( 'prepare' )->andReturn( 'Q' )->byDefault();
		$wpdb->shouldReceive( 'get_row' )->andReturn( null )->byDefault();
		$wpdb->shouldReceive( 'get_var' )->andReturn( 0 )->byDefault();
		$wpdb->shouldReceive( 'get_results' )->andReturn( array() )->byDefault();
		$wpdb->shouldReceive( 'insert' )->andReturn( 1 )->byDefault();
		$wpdb->shouldReceive( 'update' )->andReturn( 1 )->byDefault();
		$wpdb->shouldReceive( 'query' )->andReturn( 1 )->byDefault();
		Functions\when( 'wp_parse_args' )->alias(
			static fn ( $args, $defaults ) => array_merge( $defaults, is_array( $args ) ? $args : array() )
		);
		Functions\when( 'current_time' )->justReturn( '2026-04-01 12:00:00' );
		Functions\when( 'wp_cache_get' )->justReturn( false );
		Functions\when( 'wp_cache_set' )->justReturn( true );
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		$cache = new \ReflectionProperty( \FreeFormCertificate\Security\RateLimitChecker::class, 'settings_cache' );
		$cache->setAccessible( true );
		$cache->setValue( null, null );

		// Create a mock AppointmentHandler
		$this->handler = Mockery::mock( AppointmentHandler::class );
		// A calendar without sessions answers its slots directly (#2405).
		$this->handler->shouldReceive( 'day_sessions' )->andReturn( array() )->byDefault();
		$this->handler->shouldReceive( 'get_appointment_repository' )->andReturn(
			Mockery::mock( 'FreeFormCertificate\Repositories\AppointmentRepository' )
		)->byDefault();
		$this->handler->shouldReceive( 'get_calendar_repository' )->andReturn(
			Mockery::mock( 'FreeFormCertificate\Repositories\CalendarRepository' )
		)->byDefault();
		$this->handler->shouldReceive( 'get_blocked_date_repository' )->andReturn(
			Mockery::mock( 'FreeFormCertificate\Repositories\BlockedDateRepository' )
		)->byDefault();

		$this->ajax_handler = new AppointmentAjaxHandler( $this->handler );
	}

	protected function tearDown(): void {
		unset(
			$_POST['nonce'],
			$_POST['calendar_id'],
			$_POST['date'],
			$_POST['time'],
			$_POST['name'],
			$_POST['email'],
			$_POST['cpf_rf'],
			$_POST['notes'],
			$_POST['consent'],
			$_POST['consent_text'],
			$_POST['custom_data'],
			$_POST['appointment_id'],
			$_POST['token'],
			$_POST['reason'],
			$_POST['year'],
			$_POST['month'],
			$_POST['ffc_honeypot_trap'],
			$_POST['ffc_captcha_ans'],
			$_POST['ffc_captcha_hash'],
			$_SERVER['HTTP_USER_AGENT'],
			$_SERVER['REMOTE_ADDR']
		);
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Get the first JSON response of a given type.
	 */
	private function firstResponse( string $type = 'error' ): ?array {
		foreach ( $this->json_responses as $resp ) {
			if ( $resp['type'] === $type ) {
				return $resp['data'];
			}
		}
		return null;
	}

	/**
	 * In-memory stand-in for the transient store.
	 *
	 * @var array<string, mixed>
	 */
	private array $transients = array();

	/**
	 * Issue a real challenge token for a given answer.
	 *
	 * Since 6.23.0 the token is a signed, expiring value the test cannot
	 * hand-roll, so it is minted through the service and the answer read
	 * back from it.
	 *
	 * @param int $answer Answer the caller intends to post.
	 * @return string Token for the `ffc_captcha_hash` field.
	 */
	private function makeCaptchaHash( int $answer ): string {
		$reflection = new \ReflectionMethod( \FreeFormCertificate\Core\SecurityService::class, 'issue_token' );
		$reflection->setAccessible( true );

		return (string) $reflection->invoke( null, (string) $answer, time() + 600, \FreeFormCertificate\Core\Captcha\CaptchaContext::BOOKING );
	}

	/**
	 * Call an AJAX method, catching the RuntimeException thrown by JSON response mocks.
	 */
	private function callAjax( string $method ): void {
		try {
			$this->ajax_handler->$method();
		} catch ( \RuntimeException $e ) {
			// Expected: wp_send_json_success/error halts execution
		}
	}

	// ==================================================================
	// ajax_get_available_slots()
	// ==================================================================

	public function test_get_available_slots_missing_params_sends_error(): void {
		$_POST['nonce'] = 'valid';
		// calendar_id and date are missing

		$this->callAjax( 'ajax_get_available_slots' );

		$error = $this->firstResponse( 'error' );
		$this->assertNotNull( $error );
		$this->assertStringContainsString( 'Invalid parameters', $error['message'] );
	}

	public function test_get_available_slots_lists_the_sessions_first_on_a_calendar_with_them(): void {
		$_POST['nonce']       = 'valid';
		$_POST['calendar_id'] = '1';
		$_POST['date']        = '2026-03-15';

		$sessions = array( array( 'id' => 1, 'name' => 'Room A', 'free' => 3, 'slots' => 2 ) );
		$this->handler->shouldReceive( 'day_sessions' )->once()->with( 1, '2026-03-15' )->andReturn( $sessions );
		$this->handler->shouldReceive( 'get_available_slots' )->never();

		$this->callAjax( 'ajax_get_available_slots' );

		$this->assertSame( $sessions, $this->firstResponse( 'success' )['sessions'] );
	}

	public function test_get_available_slots_reads_the_chosen_session(): void {
		$_POST['nonce']       = 'valid';
		$_POST['calendar_id'] = '1';
		$_POST['date']        = '2026-03-15';
		$_POST['session_id']  = '2';

		$this->handler->shouldReceive( 'day_sessions' )->never();
		$this->handler->shouldReceive( 'get_available_slots' )->once()->with( 1, '2026-03-15', 2 )->andReturn( array() );

		$this->callAjax( 'ajax_get_available_slots' );

		$this->assertSame( array(), $this->firstResponse( 'success' )['slots'] );
		unset( $_POST['session_id'] );
	}

	public function test_get_available_slots_wp_error_sends_error(): void {
		$_POST['nonce'] = 'valid';
		$_POST['calendar_id'] = '1';
		$_POST['date'] = '2026-03-15';

		$this->handler->shouldReceive( 'get_available_slots' )
			->with( 1, '2026-03-15', 0 )
			->andReturn( new \WP_Error( 'calendar_inactive', 'Calendar is inactive' ) );

		$this->callAjax( 'ajax_get_available_slots' );

		$error = $this->firstResponse( 'error' );
		$this->assertNotNull( $error );
		$this->assertSame( 'Calendar is inactive', $error['message'] );
	}

	public function test_get_available_slots_success(): void {
		$_POST['nonce'] = 'valid';
		$_POST['calendar_id'] = '1';
		$_POST['date'] = '2026-03-15';

		$slots = array(
			array( 'time' => '09:00:00', 'available' => 2 ),
			array( 'time' => '09:30:00', 'available' => 1 ),
		);

		$this->handler->shouldReceive( 'get_available_slots' )
			->with( 1, '2026-03-15', 0 )
			->andReturn( $slots );

		$this->callAjax( 'ajax_get_available_slots' );

		$success = $this->firstResponse( 'success' );
		$this->assertNotNull( $success );
		$this->assertSame( $slots, $success['slots'] );
		$this->assertSame( '2026-03-15', $success['date'] );
	}

	public function test_get_available_slots_over_the_read_limit_answers_429(): void {
		$_POST['nonce']        = 'valid';
		$_POST['calendar_id']  = '1';
		$_POST['date']         = '2026-03-15';
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
		$this->handler->shouldReceive( 'get_available_slots' )->once()->andReturn( array() );

		$this->callAjax( 'ajax_get_available_slots' );
		$minute = array_values( array_filter( array_keys( $this->transients ), static fn( $k ) => 0 === strpos( $k, 'ffc_rate_read_' ) && 1 === preg_match( '/_minute_\d+$/', $k ) ) );
		$this->assertCount( 1, $minute, 'The read was counted against the public read pool (#2244).' );

		$this->transients[ $minute[0] ] = 60; // The default per-minute cap.
		$this->json_responses           = array();
		$this->callAjax( 'ajax_get_available_slots' );

		$this->assertNotNull( $this->firstResponse( 'error' ), 'Over the cap the handler is never asked.' );
	}

	// ==================================================================
	// ajax_cancel_appointment()
	// ==================================================================

	public function test_cancel_appointment_missing_id_sends_error(): void {
		$_POST['nonce'] = 'valid';
		// appointment_id missing

		$this->callAjax( 'ajax_cancel_appointment' );

		$error = $this->firstResponse( 'error' );
		$this->assertNotNull( $error );
	}

	public function test_cancel_appointment_wp_error_sends_error(): void {
		$_POST['nonce'] = 'valid';
		$_POST['appointment_id'] = '42';
		$_POST['token'] = 'tok123';
		$_POST['reason'] = 'Changed plans';

		$this->handler->shouldReceive( 'cancel_appointment' )
			->with( 42, 'tok123', 'Changed plans' )
			->andReturn( new \WP_Error( 'not_found', 'Appointment not found' ) );

		$this->callAjax( 'ajax_cancel_appointment' );

		$error = $this->firstResponse( 'error' );
		$this->assertNotNull( $error );
		$this->assertSame( 'not_found', $error['code'] );
	}

	public function test_cancel_appointment_success(): void {
		$_POST['nonce'] = 'valid';
		$_POST['appointment_id'] = '42';
		$_POST['token'] = 'tok123';

		$this->handler->shouldReceive( 'cancel_appointment' )
			->with( 42, 'tok123', '' )
			->andReturn( true );

		$this->callAjax( 'ajax_cancel_appointment' );

		$success = $this->firstResponse( 'success' );
		$this->assertNotNull( $success );
		$this->assertStringContainsString( 'cancelled successfully', $success['message'] );
	}

	// ==================================================================
	// ajax_book_appointment()
	// ==================================================================

	public function test_book_appointment_missing_fields_sends_error(): void {
		$_POST['nonce'] = 'valid';
		// Provide valid captcha so security check passes
		$_POST['ffc_captcha_ans'] = '7';
		$_POST['ffc_captcha_hash'] = $this->makeCaptchaHash( 7 );
		$_POST['ffc_hp_ts'] = \FreeFormCertificate\Tests\Support\HoneypotStamp::value();
		// calendar_id, date, time missing

		$this->callAjax( 'ajax_book_appointment' );

		$error = $this->firstResponse( 'error' );
		$this->assertNotNull( $error );
		$this->assertStringContainsString( 'Missing required fields', $error['message'] );
	}

	public function test_book_appointment_over_the_ip_limit_is_refused_before_the_handler(): void {
		$_POST['nonce']            = 'valid';
		$_POST['ffc_captcha_ans']  = '7';
		$_POST['ffc_captcha_hash'] = $this->makeCaptchaHash( 7 );
		$_POST['ffc_hp_ts'] = \FreeFormCertificate\Tests\Support\HoneypotStamp::value();
		$_POST['calendar_id']      = '1';
		$_POST['date']             = '2026-03-15';
		$_POST['time']             = '09:00';
		$_SERVER['REMOTE_ADDR']    = '203.0.113.9';
		\FreeFormCertificate\Tests\Support\WindowedCounter::seed( $this->transients, 'ffc_rate_ip_' . md5( \FreeFormCertificate\Core\IpAddress::fingerprint( '203.0.113.9' ) ) . '_hour', HOUR_IN_SECONDS, 5 );
		$this->handler->shouldNotReceive( 'process_appointment' );

		$this->callAjax( 'ajax_book_appointment' );

		$error = $this->firstResponse( 'error' );
		$this->assertNotNull( $error, 'The booking IP limit applies on the form, as on the REST route (#2244).' );
		$this->assertStringNotContainsString( 'Missing required fields', (string) $error['message'] );
	}

	public function test_book_appointment_security_failure_sends_error(): void {
		$_POST['nonce'] = 'valid';
		// Trigger honeypot
		$_POST['ffc_honeypot_trap'] = 'bot-value';
		$_POST['ffc_captcha_ans'] = '7';
		$_POST['ffc_captcha_hash'] = $this->makeCaptchaHash( 7 );
		$_POST['ffc_hp_ts'] = \FreeFormCertificate\Tests\Support\HoneypotStamp::value();
		$_POST['calendar_id'] = '1';
		$_POST['date'] = '2026-03-15';
		$_POST['time'] = '09:00';

		$this->callAjax( 'ajax_book_appointment' );

		$error = $this->firstResponse( 'error' );
		$this->assertNotNull( $error );
		$this->assertSame( \FreeFormCertificate\Core\Honeypot::refusal(), $error['message'] );
	}

	public function test_book_appointment_wp_error_from_handler(): void {
		$_POST['nonce'] = 'valid';
		$_POST['calendar_id'] = '1';
		$_POST['date'] = '2026-03-15';
		$_POST['time'] = '09:00';
		$_POST['name'] = 'John';
		$_POST['email'] = 'john@example.com';
		$_POST['cpf_rf'] = Identifiers::CPF_A;
		$_POST['consent'] = '1';
		$_POST['ffc_captcha_ans'] = '7';
		$_POST['ffc_captcha_hash'] = $this->makeCaptchaHash( 7 );
		$_POST['ffc_hp_ts'] = \FreeFormCertificate\Tests\Support\HoneypotStamp::value();
		$_SERVER['HTTP_USER_AGENT'] = 'TestAgent';

		$_POST['session_id'] = '2';
		$this->handler->shouldReceive( 'process_appointment' )
			->once()
			// The chosen session reaches the booking (#2405).
			->with( Mockery::on( static fn( array $data ): bool => 2 === $data['session_id'] ) )
			->andReturn( new \WP_Error( 'slot_full', 'Slot is full' ) );

		$this->callAjax( 'ajax_book_appointment' );
		unset( $_POST['session_id'] );

		$error = $this->firstResponse( 'error' );
		$this->assertNotNull( $error );
		$this->assertSame( 'slot_full', $error['code'] );
		$this->assertSame( 'Slot is full', $error['message'] );
	}

	public function test_book_appointment_success_sends_json_with_email_flag(): void {
		$_POST['nonce']            = 'valid';
		$_POST['calendar_id']      = '1';
		$_POST['date']             = '2026-03-15';
		$_POST['time']             = '09:00';
		$_POST['name']             = 'John';
		$_POST['email']            = 'john@example.com';
		$_POST['cpf_rf']           = Identifiers::CPF_A;
		$_POST['consent']          = '1';
		$_POST['ffc_captcha_ans']  = '7';
		$_POST['ffc_captcha_hash'] = $this->makeCaptchaHash( 7 );
		$_POST['ffc_hp_ts'] = \FreeFormCertificate\Tests\Support\HoneypotStamp::value();
		$_SERVER['REMOTE_ADDR']    = '127.0.0.1';
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 5 );

		// findById(appointment) → null keeps the PDF-generation branch out of the
		// path (no newed PdfGenerator), while the calendar drives the email flag.
		$apptRepo = Mockery::mock( 'FreeFormCertificate\Repositories\AppointmentRepository' );
		$apptRepo->shouldReceive( 'findById' )->andReturn( null );
		$calRepo = Mockery::mock( 'FreeFormCertificate\Repositories\CalendarRepository' );
		$calRepo->shouldReceive( 'findById' )->andReturn( array( 'email_config' => '{"send_user_confirmation":1}' ) );
		$this->handler->shouldReceive( 'get_appointment_repository' )->andReturn( $apptRepo );
		$this->handler->shouldReceive( 'get_calendar_repository' )->andReturn( $calRepo );
		$this->handler->shouldReceive( 'process_appointment' )->andReturn(
			array(
				'appointment_id'     => 9,
				'requires_approval'  => false,
				'confirmation_token' => 'tok',
				'receipt_url'        => 'https://example.com/r',
			)
		);

		$this->callAjax( 'ajax_book_appointment' );

		$success = $this->firstResponse( 'success' );
		$this->assertNotNull( $success );
		$this->assertSame( 9, $success['appointment_id'] );
		$this->assertFalse( $success['requires_approval'] );
		$this->assertTrue( $success['email_sent'] );
		$this->assertSame( 'https://example.com/r', $success['receipt_url'] );
	}

	public function test_book_appointment_success_requires_approval(): void {
		$_POST['nonce']            = 'valid';
		$_POST['calendar_id']      = '1';
		$_POST['date']             = '2026-03-15';
		$_POST['time']             = '09:00';
		$_POST['name']             = 'John';
		$_POST['email']            = 'john@example.com';
		$_POST['cpf_rf']           = Identifiers::CPF_A;
		$_POST['consent']          = '1';
		$_POST['ffc_captcha_ans']  = '7';
		$_POST['ffc_captcha_hash'] = $this->makeCaptchaHash( 7 );
		$_POST['ffc_hp_ts'] = \FreeFormCertificate\Tests\Support\HoneypotStamp::value();
		$_SERVER['REMOTE_ADDR']    = '127.0.0.1';

		$apptRepo = Mockery::mock( 'FreeFormCertificate\Repositories\AppointmentRepository' );
		$apptRepo->shouldReceive( 'findById' )->andReturn( array( 'validation_code' => 'ABC123DEF456' ) );
		$calRepo = Mockery::mock( 'FreeFormCertificate\Repositories\CalendarRepository' );
		$calRepo->shouldReceive( 'findById' )->andReturn( null );
		$this->handler->shouldReceive( 'get_appointment_repository' )->andReturn( $apptRepo );
		$this->handler->shouldReceive( 'get_calendar_repository' )->andReturn( $calRepo );
		$this->handler->shouldReceive( 'process_appointment' )->andReturn(
			array( 'appointment_id' => 9, 'requires_approval' => true )
		);

		$this->callAjax( 'ajax_book_appointment' );

		$success = $this->firstResponse( 'success' );
		$this->assertNotNull( $success );
		$this->assertTrue( $success['requires_approval'] );
		$this->assertStringContainsString( 'approval', $success['message'] );
		$this->assertNotNull( $success['validation_code'] );
	}

	// ==================================================================
	// ajax_get_month_bookings()
	// ==================================================================

	public function test_get_month_bookings_with_holidays_and_full_day_blocks(): void {
		$_POST['nonce']       = 'valid';
		$_POST['calendar_id'] = '1';
		$_POST['year']        = '2026';
		$_POST['month']       = '3';
		// Global holiday resolved from options.
		Functions\when( 'get_option' )->justReturn(
			array( array( 'date' => '2026-03-10', 'description' => 'Carnaval' ) )
		);

		$apptRepo = Mockery::mock( 'FreeFormCertificate\Repositories\AppointmentRepository' );
		$apptRepo->shouldReceive( 'getBookingCountsByDateRange' )->andReturn( array() );
		$blockedRepo = Mockery::mock( 'FreeFormCertificate\Repositories\BlockedDateRepository' );
		$blockedRepo->shouldReceive( 'getBlockedDatesInRange' )->andReturn(
			array(
				array(
					'block_type' => 'full_day',
					'start_date' => '2026-03-20',
					'end_date'   => '2026-03-21',
					'reason'     => 'Maintenance',
				),
			)
		);
		$this->visibleCalendar();
		$this->handler->shouldReceive( 'get_appointment_repository' )->andReturn( $apptRepo );
		$this->handler->shouldReceive( 'get_blocked_date_repository' )->andReturn( $blockedRepo );

		$this->callAjax( 'ajax_get_month_bookings' );

		$success = $this->firstResponse( 'success' );
		$this->assertNotNull( $success );
		$this->assertArrayHasKey( '2026-03-10', $success['holidays'] );
		$this->assertArrayHasKey( '2026-03-20', $success['holidays'] );
		$this->assertArrayHasKey( '2026-03-21', $success['holidays'] );
	}

	public function test_get_month_bookings_missing_calendar_sends_error(): void {
		$_POST['nonce'] = 'valid';
		// calendar_id missing

		$this->callAjax( 'ajax_get_month_bookings' );

		$error = $this->firstResponse( 'error' );
		$this->assertNotNull( $error );
	}

	public function test_get_month_bookings_success(): void {
		$_POST['nonce'] = 'valid';
		$_POST['calendar_id'] = '1';
		$_POST['year'] = '2026';
		$_POST['month'] = '3';

		$appointmentRepo = Mockery::mock( 'FreeFormCertificate\Repositories\AppointmentRepository' );
		$appointmentRepo->shouldReceive( 'getBookingCountsByDateRange' )
			->with( 1, '2026-03-01', Mockery::any() )
			->andReturn( array( '2026-03-15' => 3 ) );

		$blockedRepo = Mockery::mock( 'FreeFormCertificate\Repositories\BlockedDateRepository' );
		$blockedRepo->shouldReceive( 'getBlockedDatesInRange' )
			->andReturn( array() );

		$this->visibleCalendar();
		$this->handler->shouldReceive( 'get_appointment_repository' )->andReturn( $appointmentRepo );
		$this->handler->shouldReceive( 'get_blocked_date_repository' )->andReturn( $blockedRepo );

		// DateBlockingService::get_global_holidays calls get_option('ffc_global_holidays')
		// which is already stubbed to return array()

		$this->callAjax( 'ajax_get_month_bookings' );

		$success = $this->firstResponse( 'success' );
		$this->assertNotNull( $success );
		$this->assertArrayHasKey( 'counts', $success );
		$this->assertArrayHasKey( 'holidays', $success );
		$this->assertArrayNotHasKey( 'panel', $success, 'A calendar without the panel computes none.' );
	}

	public function test_get_month_bookings_adds_the_free_slots_panel_when_the_calendar_shows_it(): void {
		$_POST['nonce']       = 'valid';
		$_POST['calendar_id'] = '1';
		$_POST['year']        = '2026';
		$_POST['month']       = '3';

		$calendar = array( 'id' => 1, 'visibility' => 'public', 'show_event_list' => '1' );
		$calRepo  = Mockery::mock( 'FreeFormCertificate\\Repositories\\CalendarRepository' );
		$calRepo->shouldReceive( 'findById' )->andReturn( $calendar );
		$this->handler->shouldReceive( 'get_calendar_repository' )->andReturn( $calRepo );
		$this->handler->shouldReceive( 'is_hidden_from_visitor' )->andReturn( false );

		$appointmentRepo = Mockery::mock( 'FreeFormCertificate\Repositories\AppointmentRepository' );
		$appointmentRepo->shouldReceive( 'getBookingCountsByDateRange' )->andReturn( array() );
		$blockedRepo = Mockery::mock( 'FreeFormCertificate\Repositories\BlockedDateRepository' );
		$blockedRepo->shouldReceive( 'getBlockedDatesInRange' )->andReturn( array() );
		$this->handler->shouldReceive( 'get_appointment_repository' )->andReturn( $appointmentRepo );
		$this->handler->shouldReceive( 'get_blocked_date_repository' )->andReturn( $blockedRepo );

		$this->handler->shouldReceive( 'month_panel' )->once()->with( $calendar, 1, '2026-03-01', '2026-03-31' )->andReturn(
			array(
				'days' => array( '2026-03-16' => array( 'free' => 3, 'slots' => 2 ) ),
				'mine' => array(),
			)
		);

		$this->callAjax( 'ajax_get_month_bookings' );

		$success = $this->firstResponse( 'success' );
		$this->assertSame( array( 'free' => 3, 'slots' => 2 ), (array) $success['panel']['days']->{'2026-03-16'} );
		$this->assertSame( array(), $success['panel']['mine'] );
	}

	/** The calendar the month read loads, visible to this visitor. */
	private function visibleCalendar(): void {
		$calRepo = Mockery::mock( 'FreeFormCertificate\\Repositories\\CalendarRepository' );
		$calRepo->shouldReceive( 'findById' )->andReturn( array( 'id' => 1, 'visibility' => 'public' ) );
		$this->handler->shouldReceive( 'get_calendar_repository' )->andReturn( $calRepo );
		$this->handler->shouldReceive( 'is_hidden_from_visitor' )->andReturn( false );
	}

	public function test_get_month_bookings_refuses_a_private_calendar_to_an_anonymous_visitor(): void {
		$_POST['nonce']       = 'valid';
		$_POST['calendar_id'] = '1';

		$calendar = array( 'id' => 1, 'visibility' => 'private' );
		$calRepo  = Mockery::mock( 'FreeFormCertificate\\Repositories\\CalendarRepository' );
		$calRepo->shouldReceive( 'findById' )->with( 1 )->andReturn( $calendar );
		$this->handler->shouldReceive( 'get_calendar_repository' )->andReturn( $calRepo );
		$this->handler->shouldReceive( 'is_hidden_from_visitor' )->once()->with( $calendar )->andReturn( true );
		$this->handler->shouldReceive( 'get_appointment_repository' )->never();

		$this->callAjax( 'ajax_get_month_bookings' );

		$error = $this->firstResponse( 'error' );
		$this->assertNotNull( $error );
		$this->assertSame( 'This calendar requires authentication.', $error['message'] );
	}
}
