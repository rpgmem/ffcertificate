<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Tests\Support\SignedTerminalRequest;
use FreeFormCertificate\Audience\AudienceAdminTerminals;
use FreeFormCertificate\Audience\AudienceOperatorCode;
use FreeFormCertificate\Audience\AudiencePresenceAttestation;
use FreeFormCertificate\Audience\AudienceTerminalLockout;
use FreeFormCertificate\Audience\AudienceTerminalLocation;
use FreeFormCertificate\Audience\AudienceTerminalNetwork;
use FreeFormCertificate\Audience\AudienceCheckinSettings;
use FreeFormCertificate\Audience\AudienceTerminalPairing;
use FreeFormCertificate\Audience\AudienceTerminalReader;
use FreeFormCertificate\Audience\AudienceTerminalSchedule;
use FreeFormCertificate\Audience\AudienceTerminalTokenRotation;
use FreeFormCertificate\Audience\AudienceTerminalRestController;
use FreeFormCertificate\Audience\AudienceTerminalWriter;
use FreeFormCertificate\Core\Base45;
use FreeFormCertificate\Core\DateFormatter;
use FreeFormCertificate\Tests\Support\ActivityLogBuffer;
use FreeFormCertificate\Tests\Support\FakeCredentials;
use FreeFormCertificate\Tests\Support\FakeTerminalTables;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * Terminal pairing (#2744): the one-time `P-` codes, the lockout counted on
 * the server, the token a terminal keeps, ending a terminal, the operator's
 * unlock code and who may call each route; and the event queue (#2746):
 * check-in windows that may not cross, changing the events of a terminal
 * that is already paired, and what the terminal shows.
 *
 * @covers \FreeFormCertificate\Audience\AudienceTerminalPairing
 * @covers \FreeFormCertificate\Audience\AudienceTerminalLockout
 * @covers \FreeFormCertificate\Audience\AudienceTerminalReader
 * @covers \FreeFormCertificate\Audience\AudienceTerminalWriter
 * @covers \FreeFormCertificate\Audience\AudienceOperatorCode
 * @covers \FreeFormCertificate\Audience\AudienceTerminalRestController
 * @covers \FreeFormCertificate\Audience\AudienceTerminalSchedule
 * @covers \FreeFormCertificate\Audience\AudienceAdminTerminals
 * @covers \FreeFormCertificate\Audience\AudienceTerminalTokenRotation
 * @covers \FreeFormCertificate\Audience\AudienceTerminalNetwork
 * @covers \FreeFormCertificate\Audience\AudienceTerminalLocation::expiry
 * @covers \FreeFormCertificate\Audience\AudienceCheckinSettings::location_max_days
 */
class AudienceTerminalPairingTest extends TestCase {

	use MockeryPHPUnitIntegration;

	private const NOW = 1800000000;


	private const OPERATOR = 5;

	private const DEVICE = 'terminal-device-0001';

	private const ADDRESS = 'address-fingerprint-0001';

	private FakeTerminalTables $tables;

	/** @var array<string, mixed> */
	private array $options = array();

	/** @var array<string, mixed> */
	private array $transients = array();

	/** @var array<int, object> */
	private array $bookings = array();

	/** @var mixed */
	private $wpdb_backup;

	private bool $had_wpdb = false;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		// The offered forms prime their meta in one read (#2985).
		Functions\when( 'update_meta_cache' )->justReturn( true );
		// The terminal reads a booking through its attendance target (#2890).
		\FreeFormCertificate\Core\AttendanceTargetRegistry::register( \FreeFormCertificate\Audience\AudienceAttendanceTarget::TYPE, static fn() => new \FreeFormCertificate\Audience\AudienceAttendanceTarget() );

		$this->tables  = new FakeTerminalTables();
		$this->options = array( 'ffc_settings' => ActivityLogBuffer::ENABLED_SETTINGS );
		ActivityLogBuffer::stub_functions();
		ActivityLogBuffer::reset();

		Functions\when( '__' )->returnArg();
		Functions\when( '_n' )->alias( static fn( $single, $plural, $n ) => 1 === (int) $n ? $single : $plural );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $s ) => trim( strip_tags( (string) $s ) ) );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v ) => json_encode( $v ) );
		Functions\when( 'wp_salt' )->justReturn( FakeCredentials::WP_SALT );
		// No certificate form takes the terminal unless a test adds one (#2900).
		Functions\when( 'get_posts' )->justReturn( array() );
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'UTC' ) );
		Functions\when( 'wp_rand' )->alias( static fn( $min = 0, $max = 0 ) => random_int( (int) $min, (int) $max ) );
		Functions\when( 'wp_date' )->alias( static fn( $format, $ts = null ) => gmdate( $format, $ts ?? time() ) );
		Functions\when( 'date_i18n' )->alias( static fn( $format, $ts = null ) => gmdate( $format, $ts ?? time() ) );
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => $value );
		Functions\when( 'get_option' )->alias(
			fn( $key, $default = false ) => array_key_exists( $key, $this->options ) ? $this->options[ $key ] : $default
		);
		Functions\when( 'update_option' )->alias(
			function ( $key, $value ) {
				$this->options[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'get_transient' )->alias( fn( $key ) => $this->transients[ $key ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( $key, $value ) {
				$this->transients[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			function ( $key ) {
				unset( $this->transients[ $key ] );
				return true;
			}
		);
		// Nonces are spent in the object cache here (#3272); where they are
		// kept is AudienceTerminalNoncesTest's.
		$nonces = array();
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( true );
		Functions\when( 'wp_cache_add' )->alias(
			static function ( $key ) use ( &$nonces ) {
				if ( isset( $nonces[ $key ] ) ) {
					return false;
				}
				$nonces[ $key ] = true;
				return true;
			}
		);
		// The booking reader looks in the object cache first; serving the
		// bookings from there keeps its own queries out of this test.
		Functions\when( 'wp_cache_get' )->alias(
			fn( $key ) => 1 === preg_match( '/^id_(\d+)$/', (string) $key, $m ) && isset( $this->bookings[ (int) $m[1] ] ) ? $this->bookings[ (int) $m[1] ] : false
		);

		$this->had_wpdb = array_key_exists( 'wpdb', $GLOBALS );
		if ( $this->had_wpdb ) {
			$this->wpdb_backup = $GLOBALS['wpdb'];
		}
		$GLOBALS['wpdb'] = $this->tables;

		$this->booking( 11, '2027-01-15' );
		$this->booking( 12, '2027-01-16' );
	}

	protected function tearDown(): void {
		if ( $this->had_wpdb ) {
			$GLOBALS['wpdb'] = $this->wpdb_backup;
		} else {
			unset( $GLOBALS['wpdb'] );
		}
		\FreeFormCertificate\Core\AttendanceTargetRegistry::reset();
		Monkey\tearDown();
		parent::tearDown();
	}

	// ---- Codes ------------------------------------------------------------

	public function test_a_code_is_a_p_code_stored_only_as_a_keyed_hash_for_five_minutes(): void {
		$result = AudienceTerminalPairing::create_code( self::OPERATOR, array( 11, '12', 11, -3 ), ' Entrance <b>A</b> ', self::NOW );

		$this->assertIsArray( $result );
		$this->assertMatchesRegularExpression( '/^P-[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}$/', $result['code'] );
		$this->assertSame( self::NOW + AudienceTerminalPairing::CODE_TTL, $result['expires_at'] );
		$this->assertSame( array( 11, 12 ), $result['bookings'] );

		$row = array_values( $this->tables->pairings )[0];
		$this->assertSame( AudienceTerminalPairing::code_hash( $result['code'] ), $row['code_hash'] );
		$this->assertStringNotContainsString( substr( $result['code'], 2, 4 ), json_encode( $row ), 'the code itself is never stored' );
		$this->assertSame( 'Entrance A', $row['label'] );

		$log = ActivityLogBuffer::contexts();
		$this->assertSame( 'terminal_pairing_created', $log[0]['action'] );
		$this->assertStringNotContainsString( substr( $result['code'], 2, 4 ), json_encode( $log ), 'nor logged' );
	}

	public function test_a_code_reads_the_same_in_any_case_with_or_without_its_prefix_and_hyphens(): void {
		$hash = AudienceTerminalPairing::code_hash( 'P-AB12-CD34-EF56' );
		$this->assertSame( $hash, AudienceTerminalPairing::code_hash( 'ab12cd34ef56' ) );
		$this->assertSame( $hash, AudienceTerminalPairing::code_hash( 'p ab12 cd34 ef56' ) );
		$this->assertNotSame( $hash, AudienceTerminalPairing::code_hash( 'P-AB12-CD34-EF57' ) );
	}

	public function test_a_code_needs_active_bookings_that_end_within_seven_days(): void {
		$this->assertSame( 'ffc_terminal_no_bookings', AudienceTerminalPairing::create_code( self::OPERATOR, array(), '', self::NOW )->get_error_code() );
		$this->assertSame( 'ffc_terminal_too_many', AudienceTerminalPairing::create_code( self::OPERATOR, range( 1, 11 ), '', self::NOW )->get_error_code() );
		$this->assertSame( 'ffc_terminal_booking', AudienceTerminalPairing::create_code( self::OPERATOR, array( 99 ), '', self::NOW )->get_error_code(), 'no such booking' );

		$this->booking( 13, '2027-01-15', 'cancelled' );
		$this->assertSame( 'ffc_terminal_booking', AudienceTerminalPairing::create_code( self::OPERATOR, array( 13 ), '', self::NOW )->get_error_code(), 'cancelled' );
		$this->booking( 14, '2026-12-01' );
		$this->assertSame( 'ffc_terminal_booking', AudienceTerminalPairing::create_code( self::OPERATOR, array( 14 ), '', self::NOW )->get_error_code(), 'already over' );
		$this->booking( 15, '2027-03-01' );
		$this->assertSame( 'ffc_terminal_booking', AudienceTerminalPairing::create_code( self::OPERATOR, array( 15 ), '', self::NOW )->get_error_code(), 'too far ahead' );
		$this->assertSame( array(), $this->tables->pairings );
	}

	public function test_an_event_with_the_terminal_path_off_cannot_be_held(): void {
		$this->booking( 16, '2027-01-15' );
		$this->bookings[16]->checkin_terminal = '0';

		$this->assertSame( 'ffc_terminal_path_off', AudienceTerminalPairing::create_code( self::OPERATOR, array( 16 ), '', self::NOW )->get_error_code() );
		$this->assertSame( array(), $this->tables->pairings );
	}

	// ---- Pairing ----------------------------------------------------------

	public function test_a_code_pairs_once_and_the_terminal_keeps_a_token_the_site_only_hashes(): void {
		$code   = AudienceTerminalPairing::create_code( self::OPERATOR, array( 11, 12 ), 'Entrance', self::NOW )['code'];
		$result = AudienceTerminalPairing::pair( strtolower( $code ), self::DEVICE, self::ADDRESS, self::NOW + 60, SignedTerminalRequest::public_key() );

		$this->assertIsArray( $result );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $result['token'] );
		$this->assertSame( array( 11, 12 ), $result['bookings'] );
		$this->assertSame( 'Entrance', $result['label'] );
		$this->assertSame( AudienceTerminalPairing::booking_end( 12 ) + \FreeFormCertificate\Audience\AudienceCheckinSettings::auto_end_seconds(), $result['expires_at'], 'two hours after the last booking ends' );

		$terminal = AudienceTerminalReader::terminal( $result['terminal_id'] );
		$this->assertSame( hash( 'sha256', $result['token'] ), $terminal['token_hash'] );
		$this->assertSame( self::OPERATOR, $terminal['paired_by'], 'attributed to the operator who generated the code' );
		$this->assertStringNotContainsString( $result['token'], json_encode( $this->tables->terminals ) );
		$this->assertSame( $result['terminal_id'], array_values( $this->tables->pairings )[0]['terminal_id'] );

		$this->assertSame( 'terminal_paired', ActivityLogBuffer::contexts()[1]['action'] );
		$this->assertStringNotContainsString( $result['token'], json_encode( ActivityLogBuffer::contexts() ) );

		$again = AudienceTerminalPairing::pair( $code, 'another-terminal-0002', self::ADDRESS, self::NOW + 61, SignedTerminalRequest::public_key() );
		$this->assertSame( 'ffc_terminal_code_wrong', $again->get_error_code(), 'single use' );
	}

	public function test_an_operator_chooses_how_long_after_the_last_event_the_terminal_ends(): void {
		$code   = AudienceTerminalPairing::create_code( self::OPERATOR, array( 11, 12 ), '', self::NOW, 4 )['code'];
		$result = AudienceTerminalPairing::pair( $code, self::DEVICE, self::ADDRESS, self::NOW + 60, SignedTerminalRequest::public_key() );

		$this->assertSame( AudienceTerminalPairing::booking_end( 12 ) + 4 * HOUR_IN_SECONDS, $result['expires_at'] );
		$this->assertSame( 4, array_values( $this->tables->pairings )[0]['auto_end_hours'] );
		$this->assertSame( 4, AudienceTerminalReader::terminal( $result['terminal_id'] )['auto_end_hours'], 'kept for a later change of events' );

		$this->assertNull( AudienceTerminalPairing::clean_auto_end( null ) );
		$this->assertNull( AudienceTerminalPairing::clean_auto_end( 0 ), 'no choice follows the Check-in settings' );
		$this->assertSame( \FreeFormCertificate\Audience\AudienceCheckinSettings::AUTO_END_HOURS_MAX, AudienceTerminalPairing::clean_auto_end( 99 ) );
		$this->assertSame(
			AudienceTerminalPairing::booking_end( 11 ) + \FreeFormCertificate\Audience\AudienceCheckinSettings::auto_end_seconds(),
			AudienceTerminalPairing::expiry( array( 11 ), self::NOW, null )
		);
	}

	public function test_a_booking_ends_for_a_terminal_when_its_check_in_closes(): void {
		$utc = new \DateTimeZone( 'UTC' );
		$this->booking( 41, '2027-01-15', 'active', '09:00:00', '11:00:00' );
		$this->assertSame(
			( new \DateTimeImmutable( '2027-01-15 11:30', $utc ) )->getTimestamp(),
			AudienceTerminalPairing::booking_end( 41 ),
			'check-in closes thirty minutes after the end, and the terminal holds the event until then (#3380)'
		);

		$this->bookings[41]->checkin_closes_after = '-15';
		$this->assertSame(
			( new \DateTimeImmutable( '2027-01-15 11:00', $utc ) )->getTimestamp(),
			AudienceTerminalPairing::booking_end( 41 ),
			'a check-in that closes before the end keeps the booked end'
		);

		// A range reads the check-in of its last day.
		$this->bookings[41]->checkin_closes_after = null;
		$this->bookings[41]->end_date             = '2027-01-17';
		$this->bookings[41]->booking_type         = 'daily';
		$this->assertSame(
			( new \DateTimeImmutable( '2027-01-17 11:30', $utc ) )->getTimestamp(),
			AudienceTerminalPairing::booking_end( 41 ),
			'the last day\'s check-in closes after the range ends'
		);
		$this->bookings[41]->skipped_dates = '["2027-01-15","2027-01-16","2027-01-17"]';
		$this->assertSame(
			( new \DateTimeImmutable( '2027-01-17 11:00', $utc ) )->getTimestamp(),
			AudienceTerminalPairing::booking_end( 41 ),
			'a range with no day left keeps its booked end'
		);
	}

	public function test_an_expired_code_does_not_pair(): void {
		$code = AudienceTerminalPairing::create_code( self::OPERATOR, array( 11 ), '', self::NOW )['code'];
		$late = AudienceTerminalPairing::pair( $code, self::DEVICE, self::ADDRESS, self::NOW + AudienceTerminalPairing::CODE_TTL + 1, SignedTerminalRequest::public_key() );
		$this->assertSame( 'ffc_terminal_code_wrong', $late->get_error_code() );
		$this->assertSame( 403, $late->get_error_data()['status'] );
	}

	public function test_a_terminal_without_a_device_id_is_refused_before_anything_counts(): void {
		$this->assertSame( 'ffc_terminal_device', AudienceTerminalPairing::pair( 'P-AAAA-BBBB-CCCC', 'short', self::ADDRESS, self::NOW, SignedTerminalRequest::public_key() )->get_error_code() );
		$this->assertSame( array(), $this->transients );
	}

	// ---- Lockout ----------------------------------------------------------

	public function test_three_wrong_codes_lock_the_device_for_fifteen_minutes_then_each_one_for_thirty(): void {
		for ( $i = 1; $i <= 2; $i++ ) {
			$this->assertSame( 'ffc_terminal_code_wrong', $this->wrong( self::NOW + $i )->get_error_code() );
		}
		$third = $this->wrong( self::NOW + 3 );
		$this->assertSame( 'ffc_terminal_locked', $third->get_error_code() );
		$this->assertSame( 429, $third->get_error_data()['status'] );
		$this->assertSame( AudienceTerminalLockout::FIRST_LOCK, $third->get_error_data()['retry_after'] );
		$this->assertStringContainsString( '15 minutes', $third->get_error_message() );
		$this->assertStringNotContainsString( 'WRONG', $third->get_error_message(), 'never echoes the code typed' );

		// A correct code is refused while the lock holds.
		$code = AudienceTerminalPairing::create_code( self::OPERATOR, array( 11 ), '', self::NOW )['code'];
		$this->assertSame( 'ffc_terminal_locked', AudienceTerminalPairing::pair( $code, self::DEVICE, self::ADDRESS, self::NOW + 600, SignedTerminalRequest::public_key() )->get_error_code() );

		$fourth = $this->wrong( self::NOW + 3 + AudienceTerminalLockout::FIRST_LOCK );
		$this->assertSame( AudienceTerminalLockout::NEXT_LOCK, $fourth->get_error_data()['retry_after'], 'each further error: 30 minutes' );
		$fifth = $this->wrong( self::NOW + 3 + AudienceTerminalLockout::FIRST_LOCK + AudienceTerminalLockout::NEXT_LOCK );
		$this->assertSame( AudienceTerminalLockout::NEXT_LOCK, $fifth->get_error_data()['retry_after'], 'capped at 30' );

		$actions = array_column( ActivityLogBuffer::contexts(), 'action' );
		$this->assertContains( 'terminal_pairing_locked', $actions );
		$this->assertContains( 'terminal_pairing_refused', $actions );
	}

	public function test_a_correct_pairing_or_an_hour_of_quiet_resets_the_count(): void {
		$this->wrong( self::NOW );
		$this->wrong( self::NOW + 1 );
		$code = AudienceTerminalPairing::create_code( self::OPERATOR, array( 11 ), '', self::NOW )['code'];
		$this->assertIsArray( AudienceTerminalPairing::pair( $code, self::DEVICE, self::ADDRESS, self::NOW + 2, SignedTerminalRequest::public_key() ) );
		$this->assertSame( 'ffc_terminal_code_wrong', $this->wrong( self::NOW + 3 )->get_error_code(), 'counting starts over after a pairing' );
		$this->assertSame( 'ffc_terminal_code_wrong', $this->wrong( self::NOW + 4 )->get_error_code() );

		$later = self::NOW + 4 + AudienceTerminalLockout::RESET_AFTER;
		$this->assertSame( 'ffc_terminal_code_wrong', $this->wrong( $later )->get_error_code(), 'an hour of quiet forgets the two' );
		$this->assertSame( 'ffc_terminal_code_wrong', $this->wrong( $later + 1 )->get_error_code() );
		$this->assertSame( 'ffc_terminal_locked', $this->wrong( $later + 2 )->get_error_code() );
	}

	public function test_one_address_may_send_twenty_wrong_codes_an_hour_across_every_device(): void {
		$start = intdiv( self::NOW, AudienceTerminalLockout::ADDRESS_WINDOW ) * AudienceTerminalLockout::ADDRESS_WINDOW;
		for ( $i = 1; $i < AudienceTerminalLockout::ADDRESS_MAX; $i++ ) {
			$result = AudienceTerminalPairing::pair( 'P-WRON-GCOD-E000', 'device-number-' . str_pad( (string) $i, 4, '0', STR_PAD_LEFT ), self::ADDRESS, $start + $i, SignedTerminalRequest::public_key() );
			$this->assertSame( 'ffc_terminal_code_wrong', $result->get_error_code(), "device $i" );
		}
		$last = AudienceTerminalPairing::pair( 'P-WRON-GCOD-E000', 'device-number-0020', self::ADDRESS, $start + 20, SignedTerminalRequest::public_key() );
		$this->assertSame( 'ffc_terminal_locked', $last->get_error_code() );
		$this->assertSame( AudienceTerminalLockout::ADDRESS_WINDOW - 20, $last->get_error_data()['retry_after'], 'until the hour turns' );

		$fresh = AudienceTerminalPairing::pair( 'P-WRON-GCOD-E000', 'brand-new-device-0021', self::ADDRESS, $start + 30, SignedTerminalRequest::public_key() );
		$this->assertSame( 'ffc_terminal_locked', $fresh->get_error_code(), 'a new device id still meets the wall' );
		$other = AudienceTerminalPairing::pair( 'P-WRON-GCOD-E000', 'brand-new-device-0021', 'another-address', $start + 30, SignedTerminalRequest::public_key() );
		$this->assertSame( 'ffc_terminal_code_wrong', $other->get_error_code(), 'other addresses are not affected' );
	}

	// ---- Limits -----------------------------------------------------------

	public function test_three_terminals_per_event_and_ten_per_site(): void {
		for ( $i = 0; $i < 3; $i++ ) {
			$this->paired( array( 11 ), 'device-for-eleven-' . $i );
		}
		$this->assertSame( 'ffc_terminal_booking_limit', AudienceTerminalPairing::create_code( self::OPERATOR, array( 11 ), '', self::NOW )->get_error_code() );

		// A code made before the limit was reached refuses at pairing, unspent.
		$code = AudienceTerminalPairing::create_code( self::OPERATOR, array( 12 ), '', self::NOW )['code'];
		Functions\when( 'apply_filters' )->alias(
			static fn( $hook, $value ) => 'ffc_terminal_limits' === $hook ? array(
				'site'    => 3,
				'booking' => 3,
			) : $value
		);
		$this->assertSame( 'ffc_terminal_site_limit', AudienceTerminalPairing::pair( $code, self::DEVICE, self::ADDRESS, self::NOW + 5, SignedTerminalRequest::public_key() )->get_error_code() );
		$this->assertNull( array_values( $this->tables->pairings )[3]['used_at'], 'still usable once a terminal ends' );

		$this->assertSame(
			array(
				'site'    => 3,
				'booking' => 3,
			),
			AudienceTerminalPairing::limits()
		);
	}

	// ---- Tokens and ending ------------------------------------------------

	public function test_a_token_authenticates_until_its_terminal_ends_or_expires(): void {
		$paired = $this->paired( array( 11 ), self::DEVICE );
		$this->assertSame( $paired['terminal_id'], AudienceTerminalPairing::authenticate( $paired['token'], self::NOW + 100 )['id'] );
		$this->assertSame( self::NOW + 100, $this->tables->terminals[ $paired['terminal_id'] ]['last_seen_at'] );
		$this->assertNull( AudienceTerminalPairing::authenticate( 'not-a-token', self::NOW ) );
		$this->assertNull( AudienceTerminalPairing::authenticate( str_repeat( 'a', 64 ), self::NOW ) );
		$this->assertNull( AudienceTerminalPairing::authenticate( $paired['token'], $paired['expires_at'] ), 'expired' );

		$this->assertSame( 'ffc_terminal_missing', AudienceTerminalPairing::revoke( $paired['terminal_id'], 99, false, self::NOW )->get_error_code(), 'an operator ends only their own' );
		$this->assertTrue( AudienceTerminalPairing::revoke( $paired['terminal_id'], self::OPERATOR, false, self::NOW + 200 ) );
		$this->assertNull( AudienceTerminalPairing::authenticate( $paired['token'], self::NOW + 201 ) );
		$this->assertSame( $paired['terminal_id'], AudienceTerminalPairing::authenticate( $paired['token'], self::NOW + 201, 3, true )['id'], 'a revoked terminal may still send its queue (#2802)' );
		$this->assertSame( 3, $this->tables->terminals[ $paired['terminal_id'] ]['queued'] );
		$this->assertNull( AudienceTerminalPairing::authenticate( $paired['token'], self::NOW + 200 + AudiencePresenceAttestation::TTL + 1, null, true ), 'not once nothing it read could be recorded' );
		$this->assertSame( 'ffc_terminal_ended', AudienceTerminalPairing::revoke( $paired['terminal_id'], 1, true, self::NOW + 300 )->get_error_code() );
		$this->assertSame( 'terminal_revoked', ActivityLogBuffer::contexts()[ count( ActivityLogBuffer::contexts() ) - 1 ]['action'] );
	}

	public function test_an_administrator_ends_any_terminal_and_lists_are_per_operator(): void {
		$mine   = $this->paired( array( 11 ), self::DEVICE );
		$theirs = AudienceTerminalPairing::pair( AudienceTerminalPairing::create_code( 8, array( 12 ), '', self::NOW )['code'], 'second-device-0002', self::ADDRESS, self::NOW + 2, SignedTerminalRequest::public_key() );

		$this->assertSame( array( $mine['terminal_id'] ), array_column( AudienceTerminalReader::active_terminals( self::NOW + 3, self::OPERATOR ), 'id' ) );
		$this->assertCount( 2, AudienceTerminalReader::active_terminals( self::NOW + 3 ) );
		$this->assertTrue( AudienceTerminalPairing::revoke( $theirs['terminal_id'], 1, true, self::NOW + 4 ) );
		$this->assertSame( 2, AudienceTerminalWriter::purge_pairings( self::NOW + AudienceTerminalPairing::CODE_TTL + 1 ), 'spent or expired codes go' );
		$this->assertSame( array(), $this->tables->pairings );
	}

	// The daily cleanup purges what has expired by now, and only that (#2985).
	public function test_the_daily_cleanup_purges_the_expired_pairing_codes(): void {
		$now                    = time();
		$this->tables->pairings = array(
			1 => array(
				'id'         => 1,
				'code_hash'  => 'expired',
				'expires_at' => $now - 60,
			),
			2 => array(
				'id'         => 2,
				'code_hash'  => 'valid',
				'expires_at' => $now + AudienceTerminalPairing::CODE_TTL,
			),
		);

		AudienceTerminalWriter::purge_expired_pairings();

		$this->assertSame( array( 2 ), array_keys( $this->tables->pairings ), 'a code still valid stays' );
	}

	// ---- Operator code ----------------------------------------------------

	public function test_an_operator_code_is_signed_by_the_site_and_expires(): void {
		$issued = AudienceOperatorCode::issue( self::OPERATOR, self::NOW );
		$this->assertIsArray( $issued );
		$this->assertStringStartsWith( 'FFO1', $issued['code'] );
		$this->assertSame( 1, preg_match( '/^[0-9A-Z $%*+\-.\/:]+$/', $issued['code'] ), 'QR alphanumeric set' );

		$read = AudienceOperatorCode::verify( $issued['code'], self::NOW + 30 );
		$this->assertSame( self::OPERATOR, $read['user_id'] );
		$this->assertSame( 'ffc_operator_code_expired', AudienceOperatorCode::verify( $issued['code'], $issued['expires_at'] + AudienceOperatorCode::SKEW + 1 )->get_error_code() );
		$this->assertIsArray( AudienceOperatorCode::verify( $issued['code'], $issued['expires_at'] + AudienceOperatorCode::SKEW ), 'clock tolerance' );

		$raw    = Base45::decode( substr( $issued['code'], 4 ) );
		$forged = substr( $raw, 0, -70 ) . pack( 'N', 1 ) . substr( $raw, -66 );
		$this->assertSame( 'ffc_operator_code_signature', AudienceOperatorCode::verify( 'FFO1' . Base45::encode( $forged ), self::NOW )->get_error_code(), 'another user id under the same signature' );
		$this->assertSame( 'ffc_operator_code_malformed', AudienceOperatorCode::verify( 'FFP1ABC', self::NOW )->get_error_code() );
		$this->assertNull( AudienceOperatorCode::issue( 0, self::NOW ) );
	}

	public function test_an_operator_code_expires_on_the_windows_of_the_site_clock(): void {
		// 1800000000 is a 2-minute boundary; 30 s into the window, 90 s are left.
		$this->assertSame( 0, self::NOW % AudienceOperatorCode::TTL );
		$this->assertSame( self::NOW + 120, AudienceOperatorCode::expiry( self::NOW + 30 ), 'opened at :30 it counts down from 1:30, not 2:00' );
		$this->assertSame( AudienceOperatorCode::expiry( self::NOW + 30 ), AudienceOperatorCode::expiry( self::NOW + 60 ), 'reopened in the same window, the same end' );
		$this->assertSame( self::NOW + 120, AudienceOperatorCode::expiry( self::NOW + 90 ), 'exactly the margin left is still this window' );
		$this->assertSame( self::NOW + 240, AudienceOperatorCode::expiry( self::NOW + 91 ), 'under the margin, the next window' );
		$this->assertSame( self::NOW + 120, AudienceOperatorCode::expiry( self::NOW ), 'at the boundary, a full window' );
		$this->assertSame( self::NOW + 120, AudienceOperatorCode::issue( self::OPERATOR, self::NOW + 45 )['expires_at'] );
	}

	// ---- Routes -----------------------------------------------------------

	public function test_pairing_routes_need_the_terminals_capability_and_the_rest_nonce(): void {
		$controller = new AudienceTerminalRestController();
		$headers    = array( 'X-WP-Nonce' => 'good' );
		$request    = \Mockery::mock( 'WP_REST_Request' );
		$request->shouldReceive( 'get_header' )->andReturnUsing(
			static function ( $name ) use ( &$headers ) {
				return $headers[ $name ] ?? null;
			}
		);
		$caps = array( AudienceTerminalPairing::CAP );
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'current_user_can' )->alias(
			static function ( $cap ) use ( &$caps ) {
				return in_array( $cap, $caps, true );
			}
		);
		Functions\when( 'wp_verify_nonce' )->alias( static fn( $nonce ) => 'good' === $nonce ? 1 : false );

		$this->assertTrue( $controller->check_manage_permission( $request ) );
		$this->assertFalse( $controller->check_operator_permission( $request ), 'the unlock code is for whoever runs check-ins' );
		$caps = array( 'ffc_checkin_audiences' );
		$this->assertFalse( $controller->check_manage_permission( $request ), 'running check-ins is not enough to pair' );
		$this->assertTrue( $controller->check_operator_permission( $request ) );
		$headers = array();
		$this->assertFalse( $controller->check_operator_permission( $request ), 'no nonce' );
		$this->assertTrue( $controller->check_pair_permission(), 'a terminal has no account' );
	}

	public function test_a_terminal_token_opens_the_revocation_list(): void {
		$paired  = $this->paired( array( 11 ), self::DEVICE );
		$token   = $paired['token'];
		$request = \Mockery::mock( 'WP_REST_Request' );
		SignedTerminalRequest::sign( $request );
		$request->shouldReceive( 'get_header' )->with( 'X-FFC-Terminal-Queue' )->andReturn( '' );
		$request->shouldReceive( 'get_header' )->with( 'X-FFC-Terminal' )->andReturnUsing( static function () use ( &$token ) {
			return $token;
		} );
		Functions\when( 'is_user_logged_in' )->justReturn( false );

		$presence = new \FreeFormCertificate\Audience\AudiencePresenceRestController();
		$this->assertTrue( $presence->check_terminal_permission( $request ) );
		$token = str_repeat( 'b', 64 );
		$this->assertFalse( $presence->check_terminal_permission( $request ) );
	}

	// The permission callback and the handler ask about the same request: the
	// handler is answered from the permission's ask, once, and any later ask
	// reads the terminal again (#3268).
	public function test_a_request_is_authorized_once_for_its_handler(): void {
		$paired  = $this->paired( array( 11 ), self::DEVICE );
		$request = \Mockery::mock( 'WP_REST_Request' );
		SignedTerminalRequest::sign( $request );
		$request->shouldReceive( 'get_header' )->with( 'X-FFC-Terminal-Queue' )->andReturn( '' );
		$request->shouldReceive( 'get_header' )->with( 'X-FFC-Terminal' )->andReturn( $paired['token'] );
		Functions\when( 'is_user_logged_in' )->justReturn( false );

		$controller = new AudienceTerminalRestController();
		$this->assertTrue( $controller->check_terminal_permission( $request ) );
		$this->tables->terminals[ $paired['terminal_id'] ]['label'] = 'Renamed meanwhile';

		$this->assertNotSame( 'Renamed meanwhile', AudienceTerminalRestController::terminal_of( $request )['label'], 'the handler takes what the permission read' );
		$this->assertSame( 'Renamed meanwhile', AudienceTerminalRestController::terminal_of( $request )['label'], 'a later ask reads again' );
	}

	// A token copied from the tablet works nowhere without the key that
	// cannot leave its browser (#3000): every terminal route asks for the
	// proof, and a terminal with no key is told to pair again.
	public function test_a_copied_token_without_the_key_is_refused_on_every_terminal_route(): void {
		$paired = $this->paired( array( 11 ), self::DEVICE );
		$copied = \Mockery::mock( 'WP_REST_Request' );
		$copied->shouldReceive( 'get_header' )->andReturnUsing( static fn( $name ) => 'X-FFC-Terminal' === $name ? $paired['token'] : '' );
		$copied->shouldReceive( 'get_method' )->andReturn( 'POST' );
		$copied->shouldReceive( 'get_route' )->andReturn( '/ffc/v1/terminal/readings' );
		$copied->shouldReceive( 'get_body' )->andReturn( '{}' );
		Functions\when( 'is_user_logged_in' )->justReturn( false );

		$routes = array();
		Functions\when( 'register_rest_route' )->alias(
			static function ( $ns, $route, $args ) use ( &$routes ) {
				$routes[ $route ] = $args;
				return true;
			}
		);
		$controller = new AudienceTerminalRestController();
		$controller->register_routes();
		$guarded = array();
		foreach ( $routes as $route => $args ) {
			foreach ( isset( $args['permission_callback'] ) ? array( $args ) : $args as $endpoint ) {
				$check = $endpoint['permission_callback'][1] ?? '';
				if ( in_array( $check, array( 'check_terminal_permission', 'check_queue_permission' ), true ) ) {
					$guarded[] = $route;
					$refused   = $controller->{$check}( $copied );
					$this->assertInstanceOf( \WP_Error::class, $refused, $route );
					$this->assertSame( 'ffc_terminal_proof', $refused->get_error_code(), $route );
					$this->assertSame( 401, $refused->get_error_data()['status'] );
				}
			}
		}
		$this->assertSame( array( '/terminal/readings', '/terminal/sync', '/terminal/unlock', '/terminal/self', '/terminal/self/checkouts', '/terminal/self/events' ), array_values( array_unique( $guarded ) ), 'every route a terminal calls with its token' );
		$this->assertArrayNotHasKey( '/terminal/self/join-key', $routes, 'the key is set once, at pairing' );

		$presence = new \FreeFormCertificate\Audience\AudiencePresenceRestController();
		$this->assertFalse( $presence->check_terminal_permission( $copied ), 'the revocation list as well' );

		$signed = \Mockery::mock( 'WP_REST_Request' );
		$signed->shouldReceive( 'get_header' )->with( 'X-FFC-Terminal' )->andReturn( $paired['token'] );
		$signed->shouldReceive( 'get_header' )->with( 'X-FFC-Terminal-Queue' )->andReturn( '' );
		SignedTerminalRequest::sign( $signed, 'POST', '/ffc/v1/terminal/readings', '{}' );
		$this->assertTrue( $controller->check_terminal_permission( $signed ), 'the tablet that holds the key' );

		$this->tables->terminals[ $paired['terminal_id'] ]['join_public_key'] = '';
		$again = \Mockery::mock( 'WP_REST_Request' );
		$again->shouldReceive( 'get_header' )->with( 'X-FFC-Terminal' )->andReturn( $paired['token'] );
		$again->shouldReceive( 'get_header' )->with( 'X-FFC-Terminal-Queue' )->andReturn( '' );
		SignedTerminalRequest::sign( $again, 'POST', '/ffc/v1/terminal/readings', '{}' );
		$this->assertSame( 'ffc_terminal_pair_again', $controller->check_terminal_permission( $again )->get_error_code(), 'a terminal paired with no key' );
	}

	/**
	 * A request from the paired tablet, signed by its key, carrying a token.
	 *
	 * @param string $token Token.
	 * @return \Mockery\MockInterface
	 */
	private function signed_with( string $token ) {
		$request = \Mockery::mock( 'WP_REST_Request' );
		$request->shouldReceive( 'get_header' )->with( 'X-FFC-Terminal' )->andReturn( $token );
		$request->shouldReceive( 'get_header' )->with( 'X-FFC-Terminal-Queue' )->andReturn( '' );
		return SignedTerminalRequest::sign( $request, 'POST', '/ffc/v1/terminal/readings', '{}' );
	}

	/**
	 * The next token an answer to a request offers, or null.
	 *
	 * @param \Mockery\MockInterface $request Request.
	 * @return string|null
	 */
	private function offered( $request ): ?string {
		$response = new class() {
			/** @var array<string, string> */
			public array $headers = array();
			public function header( string $name, string $value ): void {
				$this->headers[ $name ] = $value;
			}
		};
		AudienceTerminalTokenRotation::add_header( $response, null, $request );
		return $response->headers[ AudienceTerminalTokenRotation::HEADER ] ?? null;
	}

	// Every six hours the token is replaced in two steps (#3000): the answer
	// offers the next token, the old one works until the next is used, and a
	// copy of the old one that calls later ends the terminal.
	public function test_an_old_token_is_replaced_and_a_copy_of_it_ends_the_terminal(): void {
		$paired     = $this->paired( array( 11 ), self::DEVICE );
		$id         = $paired['terminal_id'];
		$controller = new AudienceTerminalRestController();

		$young = $this->signed_with( $paired['token'] );
		$this->tables->terminals[ $id ]['paired_at'] = time() - 60;
		$this->assertTrue( $controller->check_terminal_permission( $young ) );
		$this->assertNull( $this->offered( $young ), 'a young token is offered nothing' );

		$this->tables->terminals[ $id ]['paired_at'] = time() - AudienceTerminalTokenRotation::INTERVAL - 10;
		$first = $this->signed_with( $paired['token'] );
		$this->assertTrue( $controller->check_terminal_permission( $first ) );
		$next = $this->offered( $first );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', (string) $next );
		$this->assertNotSame( $paired['token'], $next );
		$this->assertSame( hash( 'sha256', (string) $next ), $this->tables->terminals[ $id ]['next_token_hash'] );

		$again = $this->signed_with( $paired['token'] );
		$this->assertTrue( $controller->check_terminal_permission( $again ), 'the old token works until the next is used' );
		$this->assertSame( $next, $this->offered( $again ), 'every answer offers the same token' );

		$this->assertTrue( $controller->check_terminal_permission( $this->signed_with( (string) $next ) ) );
		$row = $this->tables->terminals[ $id ];
		$this->assertSame( hash( 'sha256', (string) $next ), $row['token_hash'] );
		$this->assertSame( hash( 'sha256', $paired['token'] ), $row['previous_token_hash'] );
		$this->assertNull( $row['next_token_hash'] );

		$this->assertTrue( $controller->check_terminal_permission( $this->signed_with( $paired['token'] ) ), 'what the tablet sent before it switched still passes' );

		$this->tables->terminals[ $id ]['token_rotated_at'] = time() - AudienceTerminalTokenRotation::GRACE - 1;
		$unsigned = \Mockery::mock( 'WP_REST_Request' );
		$unsigned->shouldReceive( 'get_header' )->andReturnUsing( static fn( $name ) => 'X-FFC-Terminal' === $name ? $paired['token'] : '' );
		$unsigned->shouldReceive( 'get_method' )->andReturn( 'POST' );
		$unsigned->shouldReceive( 'get_route' )->andReturn( '/ffc/v1/terminal/readings' );
		$unsigned->shouldReceive( 'get_body' )->andReturn( '{}' );
		$this->assertSame( 'ffc_terminal_proof', $controller->check_terminal_permission( $unsigned )->get_error_code() );
		$this->assertNull( $this->tables->terminals[ $id ]['revoked_at'], 'an old token alone cannot end the terminal' );

		$reused = $controller->check_terminal_permission( $this->signed_with( $paired['token'] ) );
		$this->assertInstanceOf( \WP_Error::class, $reused );
		$this->assertSame( 'ffc_terminal_reused', $reused->get_error_code() );
		$this->assertSame( 401, $reused->get_error_data()['status'] );
		$this->assertNotNull( $this->tables->terminals[ $id ]['revoked_at'] );
		$this->assertSame( AudienceTerminalTokenRotation::REASON_REUSE, $this->tables->terminals[ $id ]['ended_reason'] );
		$last = ActivityLogBuffer::contexts()[ count( ActivityLogBuffer::contexts() ) - 1 ];
		$this->assertSame( 'terminal_token_reused', $last['action'] );
		$this->assertSame( 'ffc_terminal_unknown', $controller->check_terminal_permission( $this->signed_with( (string) $next ) )->get_error_code(), 'the tablet is ended too' );
	}

	// The Terminals screen says which terminal the site ended for a reused
	// token, and why.
	public function test_the_terminals_screen_names_a_terminal_ended_for_a_reused_token(): void {
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'wp_kses_post' )->returnArg();
		$paired = $this->paired( array( 11 ), self::DEVICE );
		$row    = $this->tables->terminals[ $paired['terminal_id'] ];
		$this->assertSame( '', AudienceAdminTerminals::reuse_notices( array( AudienceTerminalReader::terminal( $paired['terminal_id'] ) ) ) );

		$this->tables->terminals[ $paired['terminal_id'] ]['revoked_at']   = self::NOW + 50;
		$this->tables->terminals[ $paired['terminal_id'] ]['ended_reason'] = AudienceTerminalTokenRotation::REASON_REUSE;
		$terminal = AudienceTerminalReader::terminal( $paired['terminal_id'] );
		$this->assertNotNull( $terminal );
		$this->assertSame( 'Ended: token used twice', AudienceAdminTerminals::state_text( $terminal, AudienceAdminTerminals::STATE_REVOKED ) );
		$notice = AudienceAdminTerminals::reuse_notices( array( $terminal ) );
		$this->assertStringContainsString( 'a copy of that tablet exists', $notice );
		$this->assertStringContainsString( '' !== $row['label'] ? $row['label'] : 'Terminal ' . $paired['terminal_id'], $notice );
	}

	// A terminal that follows a place moves its end forward, but never past
	// the lifetime the Check-in settings give it from its pairing (#3000).
	public function test_a_location_terminal_ends_at_its_ceiling(): void {
		$paired = self::NOW;
		$this->assertSame( self::NOW + ( AudienceTerminalPairing::DAYS_AHEAD + 1 ) * DAY_IN_SECONDS, AudienceTerminalLocation::expiry( self::NOW, $paired ), 'a young terminal: the rolling end' );
		$late = $paired + 25 * DAY_IN_SECONDS;
		$this->assertSame( $paired + 28 * DAY_IN_SECONDS, AudienceTerminalLocation::expiry( $late, $paired ), 'the default ceiling, 28 days' );

		$this->options['ffc_settings']['terminal_location_max_days'] = 7;
		$this->assertSame( 7, AudienceCheckinSettings::location_max_days() );
		$this->assertSame( $paired + 7 * DAY_IN_SECONDS, AudienceTerminalLocation::expiry( $paired + DAY_IN_SECONDS, $paired ) );
		$this->options['ffc_settings']['terminal_location_max_days'] = 10;
		$this->assertSame( AudienceCheckinSettings::LOCATION_MAX_DAYS, AudienceCheckinSettings::location_max_days(), 'a value that is not a choice reads as the default' );
	}

	// One change of network is ordinary; three in a row, each within the
	// window of the one before, is what two copies look like (#3000).
	public function test_a_terminal_that_keeps_switching_networks_raises_an_alert(): void {
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'wp_kses_post' )->returnArg();
		$paired = $this->paired( array( 11 ), self::DEVICE );
		$id     = $paired['terminal_id'];
		$row    = fn() => AudienceTerminalReader::terminal( $id );

		$t = AudienceTerminalNetwork::note( $row(), 'aaaaaaaaaaaaaaaa', self::NOW );
		$this->assertSame( 0, $t['network_switches'], 'the first network is no change' );
		AudienceTerminalNetwork::note( $row(), 'aaaaaaaaaaaaaaaa', self::NOW + 30 );
		AudienceTerminalNetwork::note( $row(), 'bbbbbbbbbbbbbbbb', self::NOW + 60 );
		$this->assertSame( 1, $row()['network_switches'] );
		$this->assertFalse( AudienceTerminalNetwork::alerting( $row(), self::NOW + 60 ), 'one change is ordinary' );

		AudienceTerminalNetwork::note( $row(), 'aaaaaaaaaaaaaaaa', self::NOW + 60 + AudienceTerminalNetwork::WINDOW + 1 );
		$this->assertSame( 1, $row()['network_switches'], 'a change long after the one before starts again' );

		$start = self::NOW + 60 + AudienceTerminalNetwork::WINDOW + 1;
		AudienceTerminalNetwork::note( $row(), 'bbbbbbbbbbbbbbbb', $start + 60 );
		AudienceTerminalNetwork::note( $row(), 'aaaaaaaaaaaaaaaa', $start + 120 );
		$this->assertSame( 3, $row()['network_switches'] );
		$this->assertTrue( AudienceTerminalNetwork::alerting( $row(), $start + 120 ) );
		$last = ActivityLogBuffer::contexts()[ count( ActivityLogBuffer::contexts() ) - 1 ];
		$this->assertSame( 'terminal_networks_alternating', $last['action'] );
		$this->assertSame( 'warning', $last['level'] );

		$logged = count( ActivityLogBuffer::contexts() );
		AudienceTerminalNetwork::note( $row(), 'bbbbbbbbbbbbbbbb', $start + 180 );
		$this->assertCount( $logged, ActivityLogBuffer::contexts(), 'logged once a window' );

		$this->assertStringContainsString( 'kept switching between networks', AudienceAdminTerminals::network_notices( array( $row() ), $start + 200 ) );
		$this->assertSame( '', AudienceAdminTerminals::network_notices( array( $row() ), $start + AudienceTerminalNetwork::SHOWN + 200 ), 'shown for a day' );
		$this->assertSame( $row(), AudienceTerminalNetwork::note( $row(), '', $start + 300 ), 'an unresolved address changes nothing' );
	}

	public function test_pairing_needs_a_key_the_site_can_use(): void {
		$code   = AudienceTerminalPairing::create_code( self::OPERATOR, array( 11 ), '', self::NOW )['code'];
		$result = AudienceTerminalPairing::pair( $code, self::DEVICE, self::ADDRESS, self::NOW + 1, '' );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'ffc_terminal_join_key', $result->get_error_code() );
		$this->assertIsArray( AudienceTerminalPairing::pair( $code, self::DEVICE, self::ADDRESS, self::NOW + 2, SignedTerminalRequest::public_key() ), 'the code was not spent' );
	}

	public function test_the_list_never_shows_a_token_or_device_hash(): void {
		$paired   = $this->paired( array( 11 ), self::DEVICE );
		$terminal = AudienceTerminalReader::terminal( $paired['terminal_id'] );
		$shown    = AudienceTerminalRestController::present( $terminal );
		$this->assertArrayNotHasKey( 'token_hash', $shown );
		$this->assertArrayNotHasKey( 'device_hash', $shown );
		$this->assertSame( array( 3, 7, 'certificate_form:5' ), AudienceTerminalRestController::sanitize_targets( array( '3', 7, 'x', -1, 3, 'certificate_form:5', 'certificate_form:0', 'Bad:1' ) ) );
		$this->assertSame( 'TK-48', AudienceTerminalRestController::sanitize_ticket_code( ' tk-48<> ' ), 'a typed ticket code keeps what a ticket is made of' );
		$this->assertSame( '', AudienceTerminalRestController::sanitize_ticket_code( array( 'x' ) ) );
		$this->assertSame( '', $shown['location'], 'a terminal paired by event follows no place' );
	}

	public function test_the_event_list_offers_bookings_still_running_with_their_terminal_count(): void {
		$now = time();
		Functions\when( 'wp_parse_args' )->alias( static fn( $args, $defaults ) => array_merge( $defaults, $args ) );
		$soon = gmdate( 'Y-m-d', $now + DAY_IN_SECONDS );
		$past = gmdate( 'Y-m-d', $now - 3 * DAY_IN_SECONDS );
		$this->booking( 21, $soon );
		$this->booking( 22, $past );
		$this->bookings[21]->start_time = '09:00:00';
		$this->tables->booking_list     = array(
			(object) array( 'id' => 21, 'description' => 'Workshop', 'environment_name' => 'Room 1', 'booking_date' => $soon, 'end_date' => null, 'start_time' => '09:00:00', 'end_time' => '17:00:00' ),
			(object) array( 'id' => 22, 'description' => 'Gone', 'environment_name' => 'Room 2', 'booking_date' => $past, 'end_date' => null, 'start_time' => '09:00:00', 'end_time' => '17:00:00' ),
			(object) array( 'id' => 23, 'description' => 'No terminals', 'environment_name' => 'Room 3', 'booking_date' => $soon, 'end_date' => null, 'start_time' => '09:00:00', 'end_time' => '17:00:00', 'checkin_terminal' => '0' ),
		);

		$data = ( new AudienceTerminalRestController() )->list_bookings()->get_data();

		$this->assertSame( AudienceTerminalPairing::MAX_BOOKINGS, $data['max'] );
		$this->assertSame( array( 21 ), array_column( $data['bookings'], 'id' ), 'a booking that already ended, or takes no terminal, is not offered' );
		$this->assertSame( 'Workshop', $data['bookings'][0]['description'] );
		$this->assertSame( 'Room 1', $data['bookings'][0]['place'] );
		$this->assertSame( 0, $data['bookings'][0]['terminals'] );
		$this->assertFalse( $data['bookings'][0]['full'] );
		$this->assertNotSame( '', $data['bookings'][0]['when'] );
	}

	/**
	 * The plan explains a booking without sign-up through its target (#2981):
	 * no linked form is said, a linked form or a missing booking says nothing,
	 * and a form target never needs the note.
	 */
	public function test_the_join_note_is_the_targets_to_say(): void {
		$day = gmdate( 'Y-m-d', time() + DAY_IN_SECONDS );
		$this->booking( 21, $day );
		$this->booking( 22, $day );
		$this->bookings[22]->post_event_custom  = 1;
		$this->bookings[22]->post_event_form_id = 900;
		$target                                 = new \FreeFormCertificate\Audience\AudienceAttendanceTarget();

		$this->assertStringContainsString( 'No certificate form is linked', $target->terminal_join_note( 21 ) );
		$this->assertSame( '', $target->terminal_join_note( 22 ) );
		$this->assertSame( '', $target->terminal_join_note( 999 ) );
		$this->assertSame( '', ( new \FreeFormCertificate\Frontend\CertificateFormTarget() )->terminal_join_note( 900 ) );
		$this->assertSame( array(), $target->terminal_offered( time(), 7 ), 'bookings are listed with their place by the terminal module' );
	}

	public function test_the_list_offers_certificate_forms_beside_events_in_time_order(): void {
		$now = time();
		Functions\when( 'wp_parse_args' )->alias( static fn( $args, $defaults ) => array_merge( $defaults, $args ) );
		$day = gmdate( 'Y-m-d', $now + 2 * DAY_IN_SECONDS );
		$this->booking( 21, $day );
		$this->tables->booking_list = array(
			(object) array( 'id' => 21, 'description' => 'Workshop', 'environment_name' => 'Room 1', 'booking_date' => $day, 'end_date' => null, 'start_time' => '14:00:00', 'end_time' => '17:00:00' ),
		);
		Functions\when( 'get_posts' )->justReturn( array( 900 ) );
		Functions\when( 'get_the_title' )->justReturn( 'Inclusive Education Seminar' );
		Functions\when( 'get_post' )->alias(
			static function ( $id ) {
				$post              = new \WP_Post();
				$post->ID          = (int) $id;
				$post->post_type   = 'ffc_form';
				$post->post_status = 'publish';
				return $post;
			}
		);
		Functions\when( 'get_post_meta' )->alias(
			static fn( $id, $key = '' ) => '_ffc_geofence_config' === $key
				? array(
					'datetime_enabled'      => '1',
					'date_start'            => $day,
					'date_end'              => $day,
					'time_start'            => '09:00',
					'time_end'              => '12:00',
					'geo_area_source'       => 'locations',
					'geo_area_location_ids' => array( 'loc_a' ),
				)
				: ''
		);

		// The forms reach the list through their registered target (#2981).
		\FreeFormCertificate\Core\AttendanceTargetRegistry::register( \FreeFormCertificate\Frontend\CertificateFormTarget::TYPE, static fn() => new \FreeFormCertificate\Frontend\CertificateFormTarget() );

		$data = ( new AudienceTerminalRestController() )->list_bookings()->get_data();

		$this->assertSame( array( 'certificate_form:900', 21 ), array_column( $data['bookings'], 'id' ), 'the form opens first, so it is listed first' );
		$this->assertSame( array( 'form', 'event' ), array_column( $data['bookings'], 'kind' ) );
		$this->assertSame( 'Inclusive Education Seminar', $data['bookings'][0]['description'] );
	}

	public function test_a_terminal_paired_to_a_location_takes_what_it_holds_and_follows_it(): void {
		$this->locate();
		$this->listed( 41, 5 );
		$this->listed( 42, 6 );

		$code = AudienceTerminalPairing::create_code( self::OPERATOR, array(), '', self::NOW, null, 'loc_a' );
		$this->assertIsArray( $code );
		$this->assertSame( array( 41 ), $code['bookings'], 'only the event of an environment linked to the location' );
		$result = AudienceTerminalPairing::pair( $code['code'], self::DEVICE, self::ADDRESS, self::NOW + 1, SignedTerminalRequest::public_key() );
		$this->assertIsArray( $result );
		$this->assertSame( AudienceTerminalLocation::expiry( self::NOW + 1, self::NOW + 1 ), $result['expires_at'], 'it does not end after the event' );
		$terminal = AudienceTerminalReader::terminal( $result['terminal_id'] );
		$this->assertSame( 'loc_a', $terminal['location_id'] );

		// An event created later for the location joins on the next request.
		$this->listed( 43, 5 );
		$followed = AudienceTerminalLocation::follow( $terminal, self::NOW + 100 );
		$this->assertSame( array( 41, 43 ), $followed['targets'] );
		$this->assertSame( array( 41, 43 ), AudienceTerminalReader::terminal( $result['terminal_id'] )['targets'] );

		// Within the minute it is not rebuilt again.
		$this->listed( 44, 5 );
		$this->assertSame( array( 41, 43 ), AudienceTerminalLocation::follow( $followed, self::NOW + 110 )['targets'] );

		$refused = AudienceTerminalPairing::update_bookings( $result['terminal_id'], array( 41 ), self::OPERATOR, true, self::NOW + 120 );
		$this->assertInstanceOf( \WP_Error::class, $refused );
		$this->assertSame( 'ffc_terminal_follows_location', $refused->get_error_code(), 'its queue is the location\'s' );
	}

	public function test_a_terminal_paired_by_event_turns_to_follow_a_location_without_ending(): void {
		$this->locate();
		$this->listed( 41, 5 );
		$this->listed( 42, 6 );
		$paired = $this->paired( array( 42 ), self::DEVICE );
		$id     = $paired['terminal_id'];

		$this->assertSame( 'ffc_terminal_location', AudienceTerminalPairing::follow_location( $id, 'loc_gone', self::OPERATOR, self::NOW + 10 )->get_error_code() );
		$this->assertSame( 'ffc_terminal_missing', AudienceTerminalPairing::follow_location( 404, 'loc_a', self::OPERATOR, self::NOW + 10 )->get_error_code() );

		$followed = AudienceTerminalPairing::follow_location( $id, 'loc_a', self::OPERATOR, self::NOW + 10 );
		$this->assertIsArray( $followed );
		$this->assertSame( 'loc_a', $followed['location_id'] );
		$this->assertSame( array( 41 ), $followed['targets'], 'what the location holds' );
		$this->assertSame( self::NOW + 10, $followed['removed'][42], 'the event it left keeps the moment it left' );
		$this->assertSame( AudienceTerminalLocation::expiry( self::NOW + 10, $this->tables->terminals[ $id ]['paired_at'] ), $followed['expires_at'], 'it no longer ends after its events' );

		$stored = AudienceTerminalReader::terminal( $id );
		$this->assertSame( 'loc_a', $stored['location_id'] );
		$this->assertSame( array( 41 ), $stored['targets'] );
		$this->assertTrue( AudienceTerminalPairing::held_at( $stored, 42, self::NOW + 5 ), 'a reading taken before the change still records' );
		$this->assertSame( $followed, AudienceTerminalPairing::follow_location( $id, 'loc_a', self::OPERATOR, self::NOW + 20 ), 'the same place again changes nothing' );

		// From now on it follows the place.
		$this->listed( 43, 5 );
		$this->assertSame( array( 41, 43 ), AudienceTerminalLocation::follow( $stored, self::NOW + 30 )['targets'], 'it follows at once, with no wait for the minute' );
	}

	public function test_a_location_that_does_not_exist_is_refused(): void {
		$this->locate();
		$code = AudienceTerminalPairing::create_code( self::OPERATOR, array(), '', self::NOW, null, 'loc_gone' );
		$this->assertInstanceOf( \WP_Error::class, $code );
		$this->assertSame( 'ffc_terminal_location', $code->get_error_code() );
	}

	public function test_overlapping_items_are_shown_one_at_a_time(): void {
		$entry = static fn( string $key, int $opens, int $closes ): array => array(
			'target'       => $key,
			'booking_id'   => $key,
			'title'        => $key,
			'place'        => '',
			'date'         => '2027-01-15',
			'opens'        => $opens,
			'closes'       => $closes,
			'opens_label'  => '',
			'opens_time'   => '',
			'closes_label' => '',
			'hours'        => '',
			'open'         => true,
			'present'      => 0,
			'enrolled'     => 0,
		);
		$method = new \ReflectionMethod( AudienceTerminalSchedule::class, 'one_at_a_time' );
		$method->setAccessible( true );

		$plan = $method->invoke( null, array( $entry( 'a', 100, 200 ), $entry( 'b', 150, 300 ), $entry( 'c', 160, 190 ) ), 170 );

		$this->assertSame( array( 'a', 'b' ), array_column( $plan, 'target' ), 'one the earlier item covers is not shown' );
		$this->assertSame( 200, $plan[1]['opens'], 'the later item waits for the earlier to close' );
		$this->assertFalse( $plan[1]['open'], 'and is not open before then' );
	}

	/**
	 * One GPS location, loc_a, with environment 5 linked to it and 6 not.
	 */
	private function locate(): void {
		$this->options['ffc_geofence_locations'] = array(
			array(
				'id'   => 'loc_a',
				'name' => 'EMEF Paulo Freire',
			),
		);
		Functions\when( 'wp_parse_args' )->alias( static fn( $args, $defaults ) => array_merge( $defaults, $args ) );
		Functions\when( 'wp_cache_get' )->alias(
			function ( $key, $group = '' ) {
				if ( 1 !== preg_match( '/^id_(\d+)$/', (string) $key, $m ) ) {
					return false;
				}
				if ( 'ffc_audience_environments' === $group ) {
					return (object) array(
						'id'          => (int) $m[1],
						'name'        => 'Room ' . $m[1],
						'location_id' => 5 === (int) $m[1] ? 'loc_a' : '',
					);
				}
				return $this->bookings[ (int) $m[1] ] ?? false;
			}
		);
	}

	/**
	 * A booking tomorrow in an environment, in the list the terminal offers.
	 *
	 * @param int $id          Booking id.
	 * @param int $environment Environment id.
	 */
	private function listed( int $id, int $environment ): void {
		$day = gmdate( 'Y-m-d', self::NOW + DAY_IN_SECONDS );
		$this->booking( $id, $day, 'active', '09:00:00', '12:00:00' );
		$this->tables->booking_list[] = (object) array(
			'id'               => $id,
			'description'      => 'Event ' . $id,
			'environment_id'   => $environment,
			'environment_name' => 'Room ' . $environment,
			'booking_date'     => $day,
			'end_date'         => null,
			'start_time'       => '09:00:00',
			'end_time'         => '12:00:00',
		);
	}

	public function test_the_event_list_shows_the_stored_day_and_hours_on_a_site_west_of_utc(): void {
		// #2836: on UTC-3 a wall-clock day read through the site's timezone
		// came out one day early, and 09:00 as 06:00.
		$west = new \DateTimeZone( '-03:00' );
		Functions\when( 'wp_timezone' )->justReturn( $west );
		Functions\when( 'wp_date' )->alias(
			static function ( $format, $ts = null, $tz = null ) use ( $west ) {
				$date = new \DateTimeImmutable( '@' . ( $ts ?? time() ) );
				return $date->setTimezone( $tz instanceof \DateTimeZone ? $tz : $west )->format( $format );
			}
		);
		Functions\when( 'wp_parse_args' )->alias( static fn( $args, $defaults ) => array_merge( $defaults, $args ) );
		$day = ( new \DateTimeImmutable( 'now', $west ) )->modify( '+1 day' )->format( 'Y-m-d' );
		$this->booking( 31, $day );
		$this->tables->booking_list = array(
			(object) array( 'id' => 31, 'description' => 'Workshop', 'environment_name' => 'Room 1', 'booking_date' => $day, 'end_date' => null, 'start_time' => '09:00:00', 'end_time' => '17:00:00' ),
		);

		$when = ( new AudienceTerminalRestController() )->list_bookings()->get_data()['bookings'][0]['when'];

		$before = ( new \DateTimeImmutable( $day ) )->modify( '-1 day' )->format( 'Y-m-d' );
		$this->assertStringContainsString( DateFormatter::format_wallclock_date( $day ), $when, 'the stored day' );
		$this->assertStringNotContainsString( DateFormatter::format_wallclock_date( $before ), $when, 'not the day before' );
		$this->assertStringContainsString( DateFormatter::format_wallclock_time( '09:00:00' ), $when, 'the stored start' );
		$this->assertStringNotContainsString( DateFormatter::format_wallclock_time( '06:00:00' ), $when, 'not three hours earlier' );
	}

	public function test_the_list_carries_its_dates_formatted_by_the_site(): void {
		$paired   = $this->paired( array( 11 ), self::DEVICE );
		$terminal = AudienceTerminalReader::terminal( $paired['terminal_id'] );
		$shown    = AudienceTerminalRestController::present( $terminal );

		$this->assertNotSame( '', $shown['paired_label'] );
		$this->assertNotSame( '', $shown['expires_label'] );
		$this->assertSame( '', $shown['last_seen_label'], 'a terminal not used yet has no last read' );
	}

	public function test_an_operator_code_unlocks_the_menu_and_ends_the_terminal_in_that_operators_name(): void {
		$paired  = $this->paired( array( 11 ), self::DEVICE );
		$token   = $paired['token'];
		$params  = array();
		$request = \Mockery::mock( 'WP_REST_Request' );
		SignedTerminalRequest::sign( $request );
		$request->shouldReceive( 'get_header' )->with( 'X-FFC-Terminal-Queue' )->andReturn( '' );
		$request->shouldReceive( 'get_header' )->with( 'X-FFC-Terminal' )->andReturnUsing( static function () use ( &$token ) {
			return $token;
		} );
		$request->shouldReceive( 'get_param' )->andReturnUsing( static function ( $name ) use ( &$params ) {
			return $params[ $name ] ?? null;
		} );
		$may = true;
		Functions\when( 'user_can' )->alias( static function ( $user, $cap ) use ( &$may ) {
			return $may && 'ffc_checkin_audiences' === $cap;
		} );
		Functions\when( 'get_userdata' )->justReturn( (object) array( 'display_name' => 'Ana Lima' ) );
		$controller = new AudienceTerminalRestController();
		$this->assertTrue( $controller->check_terminal_permission( $request ) );

		$params['code'] = AudienceOperatorCode::issue( 9, time() )['code'];
		$this->assertSame( 200, $controller->unlock( $request )->get_status() );
		$unlocked = ActivityLogBuffer::entries()[ count( ActivityLogBuffer::entries() ) - 1 ];
		$this->assertSame( 'terminal_menu_unlocked', $unlocked['action'], 'opening the menu is logged (#3000)' );
		$this->assertSame( 9, (int) $unlocked['user_id'], 'in the operator\'s name' );

		$may = false;
		$refused = $controller->unlock( $request );
		$this->assertInstanceOf( \WP_Error::class, $refused );
		$this->assertSame( 'ffc_operator_not_allowed', $refused->get_error_code() );
		$this->assertInstanceOf( \WP_Error::class, $controller->end_self( $request ), 'an operator who lost the capability cannot end it' );

		$params['code'] = 'FFO1NOTACODE';
		$may            = true;
		$this->assertSame( 403, $controller->unlock( $request )->get_error_data()['status'] );

		$params['code'] = AudienceOperatorCode::issue( 9, time() )['code'];
		$this->assertSame( 200, $controller->end_self( $request )->get_status() );
		$this->assertSame( 9, $this->tables->terminals[ $paired['terminal_id'] ]['revoked_by'] );
		$this->assertInstanceOf( \WP_Error::class, $controller->check_terminal_permission( $request ), 'an ended terminal is no longer paired' );
	}

	// ---- Event queue (#2746) ---------------------------------------------

	public function test_check_in_windows_may_touch_but_not_cross(): void {
		// Windows run from the start to the end plus the 30-minute grace.
		$this->booking( 31, '2027-01-15', 'active', '09:00:00', '11:00:00' );
		$this->booking( 32, '2027-01-15', 'active', '11:30:00', '13:00:00' );
		$this->booking( 33, '2027-01-15', 'active', '11:00:00', '12:00:00' );

		$this->assertIsArray( AudienceTerminalPairing::create_code( self::OPERATOR, array( 31, 32 ), '', self::NOW ), 'one closes at 11:30, the next opens at 11:30' );

		$crossing = AudienceTerminalPairing::create_code( self::OPERATOR, array( 31, 33 ), '', self::NOW );
		$this->assertInstanceOf( \WP_Error::class, $crossing );
		$this->assertSame( 'ffc_terminal_overlap', $crossing->get_error_code(), 'the event ends at 11:00 but its check-in runs to 11:30' );
		$this->assertStringContainsString( 'Event 33', $crossing->get_error_message() );
		$this->assertStringContainsString( 'Event 31', $crossing->get_error_message(), 'names the event it collides with' );
		$this->assertSame( 409, $crossing->get_error_data()['status'] );
		$this->assertCount( 1, $this->tables->pairings );
	}

	public function test_a_window_that_already_closed_collides_with_nothing(): void {
		$this->booking( 34, '2027-01-15', 'active', '08:00:00', '09:00:00' );
		$this->booking( 35, '2027-01-15', 'active', '08:00:00', '09:00:00' );

		$this->assertNotNull( \FreeFormCertificate\Audience\AudienceTerminalSchedule::collision( array( 34, 35 ), self::NOW ), 'both run 08:00 today' );
		$this->assertNull( \FreeFormCertificate\Audience\AudienceTerminalSchedule::collision( array( 34, 35 ), self::NOW + 2 * HOUR_IN_SECONDS ), 'both windows closed at 09:30' );
		$this->assertNull( \FreeFormCertificate\Audience\AudienceTerminalSchedule::collision( array( 34, 99 ), self::NOW ), 'a booking that does not exist has no window' );
	}

	public function test_an_all_day_event_takes_the_whole_day(): void {
		$this->booking( 37, '2027-01-16', 'active', '10:00:00', '11:00:00' );
		$this->bookings[37]->is_all_day = 1;
		$this->booking( 38, '2027-01-16', 'active', '15:00:00', '16:00:00' );

		$windows = \FreeFormCertificate\Audience\AudienceTerminalSchedule::windows( 37 );
		$this->assertSame( gmmktime( 0, 0, 0, 1, 16, 2027 ), $windows[0]['opens'] );
		$this->assertSame( gmmktime( 0, 29, 0, 1, 17, 2027 ), $windows[0]['closes'], '23:59 plus the grace' );
		$this->assertSame( 'ffc_terminal_overlap', AudienceTerminalPairing::create_code( self::OPERATOR, array( 37, 38 ), '', self::NOW )->get_error_code() );
	}

	public function test_the_planned_window_follows_the_times_the_event_sets(): void {
		$this->booking( 39, '2027-01-16', 'active', '10:00:00', '11:00:00' );
		$this->bookings[39]->checkin_opens_before = 30;
		$this->bookings[39]->checkin_closes_after = 0;

		$windows = \FreeFormCertificate\Audience\AudienceTerminalSchedule::windows( 39 );
		$this->assertSame( gmmktime( 9, 30, 0, 1, 16, 2027 ), $windows[0]['opens'] );
		$this->assertSame( gmmktime( 11, 0, 0, 1, 16, 2027 ), $windows[0]['closes'] );
	}

	public function test_an_operator_changes_the_events_of_their_terminal(): void {
		$paired = $this->paired( array( 11 ), self::DEVICE );
		$id     = $paired['terminal_id'];

		$changed = AudienceTerminalPairing::update_bookings( $id, array( 12 ), self::OPERATOR, false, self::NOW + 100 );
		$this->assertIsArray( $changed );
		$this->assertSame( array( 12 ), $changed['targets'] );
		$this->assertSame( array( 11 => self::NOW + 100 ), $changed['removed'], 'when the event left the queue' );
		$this->assertSame( AudienceTerminalPairing::booking_end( 12 ) + \FreeFormCertificate\Audience\AudienceCheckinSettings::auto_end_seconds(), $changed['expires_at'], 'the end follows the new last event' );
		$stored = AudienceTerminalReader::terminal( $id );
		$this->assertSame( array( 12 ), $stored['targets'] );
		$this->assertSame( array( 11 => self::NOW + 100 ), $stored['removed'] );

		$last = ActivityLogBuffer::contexts()[ count( ActivityLogBuffer::contexts() ) - 1 ];
		$this->assertSame( 'terminal_events_changed', $last['action'] );

		$back = AudienceTerminalPairing::update_bookings( $id, array( 11, 12 ), self::OPERATOR, false, self::NOW + 200 );
		$this->assertSame( array(), $back['removed'], 'an event put back is held again' );

		$writes = count( ActivityLogBuffer::contexts() );
		$this->assertSame( array( 11, 12 ), AudienceTerminalPairing::update_bookings( $id, array( 12, 11 ), self::OPERATOR, false, self::NOW + 300 )['targets'], 'the same events in another order change nothing' );
		$this->assertCount( $writes, ActivityLogBuffer::contexts() );
	}

	public function test_a_changed_queue_is_held_to_the_rules_of_a_pairing(): void {
		$paired = $this->paired( array( 11 ), self::DEVICE );
		$id     = $paired['terminal_id'];
		$this->booking( 31, '2027-01-15', 'active', '09:00:00', '11:00:00' );
		$this->booking( 33, '2027-01-15', 'active', '11:00:00', '12:00:00' );

		$this->assertSame( 'ffc_terminal_no_bookings', AudienceTerminalPairing::update_bookings( $id, array(), self::OPERATOR, false, self::NOW )->get_error_code() );
		$this->assertSame( 'ffc_terminal_too_many', AudienceTerminalPairing::update_bookings( $id, range( 1, 11 ), self::OPERATOR, false, self::NOW )->get_error_code() );
		$this->assertSame( 'ffc_terminal_booking', AudienceTerminalPairing::update_bookings( $id, array( 99 ), self::OPERATOR, false, self::NOW )->get_error_code() );
		$this->assertSame( 'ffc_terminal_overlap', AudienceTerminalPairing::update_bookings( $id, array( 31, 33 ), self::OPERATOR, false, self::NOW )->get_error_code() );
		$this->assertSame( 'ffc_terminal_missing', AudienceTerminalPairing::update_bookings( $id, array( 12 ), 99, false, self::NOW )->get_error_code(), 'another operator\'s terminal' );
		$this->assertIsArray( AudienceTerminalPairing::update_bookings( $id, array( 12 ), 99, true, self::NOW ), 'an administrator changes any' );
		$this->assertSame( 'ffc_terminal_missing', AudienceTerminalPairing::update_bookings( 404, array( 12 ), self::OPERATOR, true, self::NOW )->get_error_code() );

		AudienceTerminalPairing::revoke( $id, self::OPERATOR, false, self::NOW + 10 );
		$this->assertSame( 'ffc_terminal_missing', AudienceTerminalPairing::update_bookings( $id, array( 11 ), self::OPERATOR, false, self::NOW + 20 )->get_error_code(), 'an ended terminal' );
	}

	public function test_an_added_event_must_have_room_and_a_held_one_keeps_its_place(): void {
		$first = $this->paired( array( 11 ), 'device-for-eleven-0' );
		$this->paired( array( 11 ), 'device-for-eleven-1' );
		$this->paired( array( 11 ), 'device-for-eleven-2' );
		$other = $this->paired( array( 12 ), 'device-for-twelve-0' );

		$this->assertSame( 'ffc_terminal_booking_limit', AudienceTerminalPairing::update_bookings( $other['terminal_id'], array( 11, 12 ), self::OPERATOR, false, self::NOW + 5 )->get_error_code(), 'three terminals already hold 11' );
		$this->assertIsArray( AudienceTerminalPairing::update_bookings( $first['terminal_id'], array( 11, 12 ), self::OPERATOR, false, self::NOW + 5 ), 'a terminal that holds 11 keeps it while adding another' );
	}

	public function test_a_terminal_held_an_event_until_the_moment_it_left(): void {
		$paired = $this->paired( array( 11, 12 ), self::DEVICE );
		AudienceTerminalPairing::update_bookings( $paired['terminal_id'], array( 12 ), self::OPERATOR, false, self::NOW + 600 );
		$terminal = AudienceTerminalReader::terminal( $paired['terminal_id'] );

		$this->assertTrue( AudienceTerminalPairing::held_at( $terminal, 11, self::NOW + 599 ), 'read offline before the change: still recorded' );
		$this->assertFalse( AudienceTerminalPairing::held_at( $terminal, 11, self::NOW + 600 ) );
		$this->assertTrue( AudienceTerminalPairing::held_at( $terminal, 12, self::NOW + 600 ) );
		$this->assertFalse( AudienceTerminalPairing::held_at( $terminal, 13, self::NOW ) );
		$this->assertSame( array( 11 => 5 ), AudienceTerminalReader::removals( '{"11":5,"x":3,"12":0,"-1":4}' ) );
		$this->assertSame( array(), AudienceTerminalReader::removals( 'not json' ) );
	}

	public function test_the_schedule_lists_open_windows_soonest_first_and_says_which_are_open(): void {
		$this->booking( 31, '2027-01-15', 'active', '09:00:00', '11:00:00' );
		$this->booking( 32, '2027-01-15', 'active', '07:00:00', '08:00:00' );
		$this->booking( 39, '2027-01-15', 'cancelled', '13:00:00', '14:00:00' );
		$this->bookings[32]->environment_name = 'Hall';
		$terminal = AudienceTerminalReader::terminal( $this->paired( array( 31, 32, 12 ), self::DEVICE )['terminal_id'] );
		$terminal['targets'][] = 39;
		$this->tables->windows[] = array(
			'id'                 => 1,
			'booking_id'         => 32,
			'window_date'        => '2027-01-15',
			'rotation_seconds'   => 30,
			'opened_at'          => self::NOW - 1800,
			'opened_by'          => 5,
			'closes_at'          => self::NOW + 1800,
			'closed_at'          => self::NOW + 900,
			'closed_by'          => null,
			'geofence_locations' => '',
		);

		foreach ( array( 'terminal', 'app' ) as $method ) {
			$this->tables->attendance[] = array(
				'booking_id'      => 32,
				'user_id'         => 7,
				'attendance_date' => '2027-01-15',
				'method'          => $method,
			);
		}

		$plan = \FreeFormCertificate\Audience\AudienceTerminalSchedule::plan( $terminal, self::NOW + 60 );

		$this->assertSame( array( 32, 31, 12 ), array_column( $plan, 'booking_id' ), 'soonest first; a cancelled event is left out' );
		$this->assertTrue( $plan[0]['open'] );
		$this->assertSame( self::NOW + 900, $plan[0]['closes'], 'an open window closes when the operator said, not at its plan' );
		$this->assertSame( 'Hall', $plan[0]['place'] );
		$this->assertSame( 'Event 32', $plan[0]['title'] );
		$this->assertFalse( $plan[1]['open'] );
		$this->assertSame( gmmktime( 9, 0, 0, 1, 15, 2027 ), $plan[1]['opens'] );
		$this->assertNotSame( '', $plan[1]['opens_label'] );
		$this->assertNotSame( '', $plan[1]['closes_label'] );
		$this->assertNotSame( '', $plan[1]['opens_time'], 'the screen between events names the opening time' );
		$this->assertStringContainsString( '07', $plan[0]['hours'], 'the event\'s own hours, not its check-in window' );
		$this->assertSame( 1, $plan[0]['present'], 'the open event counts who is already in, once per person' );
		$this->assertSame( 0, $plan[2]['present'], 'an event on another day counts nobody' );
		$this->assertSame( 0, $plan[2]['enrolled'] );
		$this->assertFalse( $plan[0]['ticket'], 'an event never asks for a ticket' );

		$later = \FreeFormCertificate\Audience\AudienceTerminalSchedule::plan( $terminal, gmmktime( 12, 0, 0, 1, 15, 2027 ) );
		$this->assertSame( array( 12 ), array_column( $later, 'booking_id' ), 'a window past its close leaves the schedule' );
	}

	public function test_a_target_of_another_type_shares_the_queue_the_schedule_and_the_overlap_rule(): void {
		// A second target type, as a certificate form will be (#2890): the
		// terminal code reads it only through the interface.
		$demo = new class() implements \FreeFormCertificate\Core\TerminalTargetInterface {
			/** @var array<int, array{opens: int, closes: int}> */
			public array $windows = array();
			public function type(): string {
				return 'demo_form';
			}
			public function record( int $target_id, int $user_id, int $checked_at, string $method, ?int $marked_by ): string {
				return 'recorded';
			}
			public function terminal_windows( int $target_id ): array {
				return isset( $this->windows[ $target_id ] ) ? array( array( 'date' => '2027-01-15' ) + $this->windows[ $target_id ] ) : array();
			}
			public function terminal_ends_at( int $target_id ): ?int {
				return isset( $this->windows[ $target_id ] ) ? $this->windows[ $target_id ]['closes'] : null;
			}
			public function terminal_queue_error( int $target_id ): ?\WP_Error {
				return 9 === $target_id ? new \WP_Error( 'demo_refused', 'no' ) : null;
			}
			public function terminal_title( int $target_id ): string {
				return 'Form ' . $target_id;
			}
			public function terminal_join_note( int $target_id ): string {
				return '';
			}
			public function terminal_offered( int $now, int $days ): array {
				return array();
			}
			public function terminal_join_form( int $target_id ): int {
				return 0;
			}
			public function terminal_requires_checkout( int $target_id ): bool {
				return false;
			}
			public function terminal_join_completes_attendance( int $target_id, int $user_id, int $now ): bool {
				return true;
			}
			public function terminal_join_areas( int $target_id, int $terminal_id, int $now ): array {
				return array();
			}
			public function terminal_checkouts( int $target_id, array $window ): array {
				return array( 'required' => false, 'pending' => array(), 'done' => array() );
			}
			public function terminal_entry( int $target_id, array $window, int $now ): array {
				return array(
					'title'    => 'Form ' . $target_id,
					'place'    => '',
					'hours'    => '',
					'open'     => true,
					'closes'   => $window['closes'],
					'present'  => 0,
					'enrolled' => 0,
				);
			}
			public function terminal_read( int $target_id, array $reading ): array {
				return \FreeFormCertificate\Core\TerminalVerdict::refused( 'demo', 'demo' );
			}
		};
		$demo->windows[5] = array(
			'opens'  => gmmktime( 13, 0, 0, 1, 15, 2027 ),
			'closes' => gmmktime( 14, 0, 0, 1, 15, 2027 ),
		);
		$demo->windows[6] = array(
			'opens'  => gmmktime( 9, 30, 0, 1, 15, 2027 ),
			'closes' => gmmktime( 10, 30, 0, 1, 15, 2027 ),
		);
		$demo->windows[9] = $demo->windows[5];
		\FreeFormCertificate\Core\AttendanceTargetRegistry::register( 'demo_form', static fn() => $demo );
		$this->booking( 31, '2027-01-15', 'active', '09:00:00', '11:00:00' );

		$paired = $this->paired( array( 31, 'demo_form:5' ), self::DEVICE );
		$this->assertSame( array( 31, 'demo_form:5' ), $paired['bookings'], 'a booking stays a bare id; another target is type:id' );
		$terminal = AudienceTerminalReader::terminal( $paired['terminal_id'] );
		$this->assertSame( array( 31, 'demo_form:5' ), $terminal['targets'], 'the stored queue reads back in the same spelling' );
		$this->assertSame( gmmktime( 14, 0, 0, 1, 15, 2027 ) + \FreeFormCertificate\Audience\AudienceCheckinSettings::auto_end_seconds(), $terminal['expires_at'], 'the terminal ends after the last target of any type' );
		$this->assertTrue( AudienceTerminalPairing::held_at( $terminal, 'demo_form:5', self::NOW ) );
		$this->assertFalse( AudienceTerminalPairing::held_at( $terminal, 5, self::NOW ), 'a booking with the same id is another target' );

		$plan = \FreeFormCertificate\Audience\AudienceTerminalSchedule::plan( $terminal, self::NOW );
		$this->assertSame( array( 31, 'demo_form:5' ), array_column( $plan, 'target' ) );
		$this->assertSame( 'Form 5', $plan[1]['title'] );

		$overlap = AudienceTerminalPairing::create_code( self::OPERATOR, array( 31, 'demo_form:6' ), '', self::NOW );
		$this->assertInstanceOf( \WP_Error::class, $overlap );
		$this->assertSame( 'ffc_terminal_overlap', $overlap->get_error_code() );
		$this->assertStringContainsString( 'Form 6', $overlap->get_error_message(), 'the refusal names the target by its own title' );

		$this->assertSame( 'demo_refused', AudienceTerminalPairing::create_code( self::OPERATOR, array( 'demo_form:9' ), '', self::NOW )->get_error_code(), 'the target says why it may not be queued' );
		$this->assertSame( 'ffc_terminal_booking', AudienceTerminalPairing::create_code( self::OPERATOR, array( 'demo_form:7' ), '', self::NOW )->get_error_code(), 'a target with no window is not active' );
		$this->assertSame( 'ffc_terminal_booking', AudienceTerminalPairing::create_code( self::OPERATOR, array( 'unknown_type:1' ), '', self::NOW )->get_error_code(), 'a type no module registered cannot be queued' );
	}

	public function test_the_routes_change_a_terminal_and_hand_it_its_schedule(): void {
		// The routes read the real clock, so the events are near it.
		$this->booking( 41, gmdate( 'Y-m-d', time() + DAY_IN_SECONDS ) );
		$this->booking( 42, gmdate( 'Y-m-d', time() + 2 * DAY_IN_SECONDS ) );
		$paired  = $this->paired( array( 11 ), self::DEVICE );
		$token   = $paired['token'];
		$params  = array(
			'id'       => $paired['terminal_id'],
			'bookings' => array( '42', 41 ),
		);
		$request = \Mockery::mock( 'WP_REST_Request' );
		SignedTerminalRequest::sign( $request );
		$request->shouldReceive( 'get_header' )->with( 'X-FFC-Terminal-Queue' )->andReturn( '' );
		$request->shouldReceive( 'get_header' )->with( 'X-FFC-Terminal' )->andReturnUsing( static function () use ( &$token ) {
			return $token;
		} );
		$request->shouldReceive( 'get_param' )->andReturnUsing( static function ( $name ) use ( &$params ) {
			return $params[ $name ] ?? null;
		} );
		Functions\when( 'get_current_user_id' )->justReturn( self::OPERATOR );
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
		$controller = new AudienceTerminalRestController();

		$response = $controller->update_terminal( $request );
		$this->assertInstanceOf( \WP_REST_Response::class, $response, is_wp_error( $response ) ? $response->get_error_code() : '' );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 42, 41 ), $response->get_data()['bookings'] );
		$this->assertArrayNotHasKey( 'token_hash', $response->get_data() );

		$schedule = $controller->schedule( $request )->get_data();
		$this->assertSame( array( 42, 41 ), $schedule['bookings'], 'the terminal reads the change on its next request' );
		$this->assertSame( array( 41, 42 ), array_column( $schedule['schedule'], 'booking_id' ) );
		$this->assertNotSame( '', $schedule['expires_label'] );

		$params['bookings'] = array();
		$this->assertSame( 'ffc_terminal_no_bookings', $controller->update_terminal( $request )->get_error_code() );

		$token = str_repeat( 'c', 64 );
		$this->assertSame( 'ffc_terminal_unpaired', $controller->schedule( $request )->get_error_code() );
	}

	public function test_an_operator_who_may_pair_changes_the_queue_from_the_terminal(): void {
		$this->booking( 41, gmdate( 'Y-m-d', time() + DAY_IN_SECONDS ) );
		$this->booking( 42, gmdate( 'Y-m-d', time() + 2 * DAY_IN_SECONDS ) );
		// Paired on the fixture's clock; the routes then read the real one.
		$paired  = $this->paired( array( 11 ), self::DEVICE );
		$token   = $paired['token'];
		$params  = array();
		$request = \Mockery::mock( 'WP_REST_Request' );
		SignedTerminalRequest::sign( $request );
		$request->shouldReceive( 'get_header' )->with( 'X-FFC-Terminal-Queue' )->andReturn( '' );
		$request->shouldReceive( 'get_header' )->with( 'X-FFC-Terminal' )->andReturnUsing( static function () use ( &$token ) {
			return $token;
		} );
		$request->shouldReceive( 'get_param' )->andReturnUsing( static function ( $name ) use ( &$params ) {
			return $params[ $name ] ?? null;
		} );
		$caps = array( 'ffc_checkin_audiences' );
		Functions\when( 'user_can' )->alias( static function ( $user, $cap ) use ( &$caps ) {
			return in_array( $cap, $caps, true );
		} );
		Functions\when( 'get_userdata' )->justReturn( (object) array( 'display_name' => 'Ana Lima' ) );
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
		Functions\when( 'wp_parse_args' )->alias( static fn( $args, $defaults ) => array_merge( $defaults, $args ) );
		$this->tables->booking_list = array(
			(object) array( 'id' => 42, 'description' => 'Workshop', 'environment_name' => 'Room 1', 'booking_date' => gmdate( 'Y-m-d', time() + 2 * DAY_IN_SECONDS ), 'end_date' => null, 'start_time' => '09:00:00', 'end_time' => '17:00:00' ),
		);
		$controller = new AudienceTerminalRestController();

		$params['code'] = AudienceOperatorCode::issue( 9, time() )['code'];
		$this->assertFalse( $controller->unlock( $request )->get_data()['may_edit'], 'checking people in is not enough to change the queue' );
		$this->assertSame( 'ffc_operator_queue_not_allowed', $controller->self_events( $request )->get_error_code() );
		$params['bookings'] = array( 41, 42 );
		$refused            = $controller->update_self( $request );
		$this->assertSame( 403, $refused->get_error_data()['status'] );
		$this->assertSame( array( 11 ), AudienceTerminalReader::terminal( $paired['terminal_id'] )['targets'] );

		$caps[] = AudienceTerminalPairing::CAP;
		$this->assertTrue( $controller->unlock( $request )->get_data()['may_edit'] );
		$offered = $controller->self_events( $request )->get_data();
		$this->assertSame( AudienceTerminalPairing::MAX_BOOKINGS, $offered['max'] );
		$this->assertContains( 42, array_column( $offered['bookings'], 'id' ) );

		$response = $controller->update_self( $request );
		$this->assertInstanceOf( \WP_REST_Response::class, $response, is_wp_error( $response ) ? $response->get_error_code() : '' );
		$this->assertSame( array( 41, 42 ), $response->get_data()['bookings'] );
		$this->assertSame( array( 41, 42 ), array_column( $response->get_data()['schedule'], 'booking_id' ), 'the menu redraws from the new plan' );
		$this->assertSame( array( 41, 42 ), AudienceTerminalReader::terminal( $paired['terminal_id'] )['targets'], 'an operator who did not pair it may change it at the terminal' );

		$params['bookings'] = array();
		$this->assertSame( 'ffc_terminal_no_bookings', $controller->update_self( $request )->get_error_code(), 'the rules of a pairing still hold' );

		$params['location'] = 'loc_gone';
		$this->assertSame( 'ffc_terminal_location', $controller->update_self( $request )->get_error_code(), 'a place instead of events goes to follow_location' );
		$this->assertSame( array( 41, 42 ), AudienceTerminalReader::terminal( $paired['terminal_id'] )['targets'] );
		$this->assertArrayHasKey( 'locations', $controller->self_events( $request )->get_data(), 'Add event offers the places too' );
		$params['location'] = '';

		$params['code'] = 'FFO1NOTACODE';
		$this->assertSame( 403, $controller->self_events( $request )->get_error_data()['status'] );

		$token = str_repeat( 'c', 64 );
		$this->assertSame( 'ffc_terminal_unpaired', $controller->update_self( $request )->get_error_code() );
	}

	public function test_an_operator_sets_a_terminal_up_on_the_terminal_without_a_pairing_code_shown(): void {
		$this->booking( 41, gmdate( 'Y-m-d', time() + DAY_IN_SECONDS ) );
		$params  = array();
		$request = \Mockery::mock( 'WP_REST_Request' );
		$request->shouldReceive( 'get_header' )->andReturn( '' );
		$request->shouldReceive( 'get_param' )->andReturnUsing( static function ( $name ) use ( &$params ) {
			return $params[ $name ] ?? null;
		} );
		$caps = array( 'ffc_checkin_audiences' );
		Functions\when( 'user_can' )->alias( static function ( $user, $cap ) use ( &$caps ) {
			return in_array( $cap, $caps, true );
		} );
		Functions\when( 'get_userdata' )->justReturn( (object) array( 'display_name' => 'Ana Lima' ) );
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
		Functions\when( 'wp_parse_args' )->alias( static fn( $args, $defaults ) => array_merge( $defaults, $args ) );
		$this->tables->booking_list = array(
			(object) array( 'id' => 41, 'description' => 'Workshop', 'environment_name' => 'Hall', 'booking_date' => gmdate( 'Y-m-d', time() + DAY_IN_SECONDS ), 'end_date' => null, 'start_time' => '09:00:00', 'end_time' => '17:00:00' ),
		);
		$controller = new AudienceTerminalRestController();

		$params = array(
			'code'     => AudienceOperatorCode::issue( 9, time() )['code'],
			'device'   => self::DEVICE,
			'bookings' => array( 41 ),
			'label'    => 'Entrance',
			'join_key' => SignedTerminalRequest::public_key(),
		);
		$this->assertSame( 'ffc_operator_queue_not_allowed', $controller->setup_events( $request )->get_error_code(), 'checking people in is not enough to set a terminal up' );
		$this->assertSame( 403, $controller->setup( $request )->get_error_data()['status'] );
		$this->assertSame( array(), $this->tables->terminals );

		$caps[] = AudienceTerminalPairing::CAP;
		$offered = $controller->setup_events( $request )->get_data();
		$this->assertSame( array( 41 ), array_column( $offered['bookings'], 'id' ) );
		$this->assertArrayHasKey( 'name', $offered, 'the screen says who is setting it up' );

		$response = $controller->setup( $request );
		$this->assertInstanceOf( \WP_REST_Response::class, $response, is_wp_error( $response ) ? $response->get_error_code() : '' );
		$this->assertSame( 201, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 64, strlen( $data['token'] ) );
		$this->assertSame( array( 41 ), $data['bookings'] );
		$this->assertSame( 'Entrance', $data['label'] );
		$this->assertArrayHasKey( 'keys', $data );
		$this->assertArrayNotHasKey( 'code', $data, 'the pairing code never leaves the server' );
		$this->assertSame( 9, $this->tables->terminals[ $data['terminal_id'] ]['paired_by'], 'the terminal is attributed to the operator who set it up' );

		$params['bookings'] = array();
		$this->assertSame( 'ffc_terminal_no_bookings', $controller->setup( $request )->get_error_code() );

		$params['code'] = 'FFO1NOTACODE';
		$this->assertSame( 403, $controller->setup_events( $request )->get_error_data()['status'] );
	}

	// ---- Terminals screen (#2748) --------------------------------------

	public function test_a_terminal_reports_its_queue_and_counts_what_it_recorded(): void {
		$paired = $this->paired( array( 11 ), self::DEVICE );
		$id     = $paired['terminal_id'];

		AudienceTerminalPairing::authenticate( $paired['token'], self::NOW + 100, 4 );
		$this->assertSame( 4, $this->tables->terminals[ $id ]['queued'] );
		$this->assertSame( self::NOW + 100, $this->tables->terminals[ $id ]['last_seen_at'] );

		AudienceTerminalPairing::authenticate( $paired['token'], self::NOW + 110, 4 );
		$this->assertSame( self::NOW + 100, $this->tables->terminals[ $id ]['last_seen_at'], 'nothing changed within the minute: no write' );
		AudienceTerminalPairing::authenticate( $paired['token'], self::NOW + 120, 0 );
		$this->assertSame( 0, $this->tables->terminals[ $id ]['queued'], 'a changed count is written at once' );
		AudienceTerminalPairing::authenticate( $paired['token'], self::NOW + 200 );
		$this->assertSame( 0, $this->tables->terminals[ $id ]['queued'], 'a request that does not say keeps the count' );

		$this->assertTrue( AudienceTerminalWriter::count_reading( $id ) );
		$this->assertSame( 1, AudienceTerminalReader::terminal( $id )['readings'] );
	}

	public function test_the_screen_names_each_state_and_shows_an_operator_their_own(): void {
		$mine   = $this->paired( array( 11 ), self::DEVICE );
		$theirs = AudienceTerminalPairing::pair( AudienceTerminalPairing::create_code( 8, array( 12 ), '', self::NOW )['code'], 'second-device-0002', self::ADDRESS, self::NOW + 2, SignedTerminalRequest::public_key() );
		$ended  = $this->paired( array( 11 ), 'third-device-0003' );
		AudienceTerminalPairing::revoke( $ended['terminal_id'], self::OPERATOR, false, self::NOW + 3 );

		$terminal = AudienceTerminalReader::terminal( $mine['terminal_id'] );
		$this->assertSame( AudienceAdminTerminals::STATE_OFFLINE, AudienceAdminTerminals::state( $terminal, self::NOW ), 'never heard from' );
		$terminal['last_seen_at'] = self::NOW - 60;
		$this->assertSame( AudienceAdminTerminals::STATE_ONLINE, AudienceAdminTerminals::state( $terminal, self::NOW ) );
		$this->assertSame( AudienceAdminTerminals::STATE_OFFLINE, AudienceAdminTerminals::state( $terminal, self::NOW + AudienceAdminTerminals::ONLINE_SECONDS ) );
		$this->assertSame( AudienceAdminTerminals::STATE_EXPIRED, AudienceAdminTerminals::state( $terminal, $terminal['expires_at'] ) );
		$this->assertSame( AudienceAdminTerminals::STATE_REVOKED, AudienceAdminTerminals::state( AudienceTerminalReader::terminal( $ended['terminal_id'] ), self::NOW ) );
		foreach ( array( 'online', 'offline', 'expired', 'revoked' ) as $state ) {
			$this->assertNotSame( $state, AudienceAdminTerminals::state_label( $state ) );
		}

		$recent = AudienceTerminalReader::recent_terminals( self::NOW - DAY_IN_SECONDS );
		$this->assertCount( 3, $recent, 'the ended one stays on the list' );
		$this->assertSame( array( $ended['terminal_id'], $mine['terminal_id'] ), array_column( AudienceAdminTerminals::visible( $recent, self::OPERATOR ), 'id' ) );
		$this->assertCount( 3, AudienceAdminTerminals::visible( $recent, null ), 'an administrator sees all' );
		$this->assertCount( 2, AudienceTerminalReader::recent_terminals( self::NOW + 10 ), 'one that ended before the moment is gone' );
		unset( $theirs );
	}

	public function test_the_screen_changes_the_events_of_a_terminal_and_ends_one(): void {
		$paired = $this->paired( array( 11 ), self::DEVICE );
		$screen = new AudienceAdminTerminals( 'ffc-scheduling' );

		$this->assertSame(
			array(
				'code'  => 'events_saved',
				'error' => '',
			),
			$screen->run( 'events', $paired['terminal_id'], array( 12 ), self::OPERATOR, false, self::NOW + 10 )
		);
		$this->assertSame( array( 12 ), AudienceTerminalReader::terminal( $paired['terminal_id'] )['targets'] );
		$this->assertSame(
			array(
				'code'  => 'events_failed',
				'error' => 'ffc_terminal_no_bookings',
			),
			$screen->run( 'events', $paired['terminal_id'], array(), self::OPERATOR, false, self::NOW + 20 )
		);
		$this->assertSame( 'events_failed', $screen->run( 'events', $paired['terminal_id'], array( 11 ), 99, false, self::NOW + 20 )['code'], 'another operator\'s terminal' );

		$this->assertSame( 'ended', $screen->run( 'end', $paired['terminal_id'], array(), self::OPERATOR, false, self::NOW + 30 )['code'] );
		$this->assertSame( 'stale', $screen->run( 'end', $paired['terminal_id'], array(), self::OPERATOR, false, self::NOW + 40 )['code'] );
		$this->assertSame( 'unknown', $screen->run( 'nope', $paired['terminal_id'], array(), self::OPERATOR, false, self::NOW )['code'] );
	}

	public function test_the_screen_words_the_queue_the_moment_and_the_state_as_the_mockup_does(): void {
		$this->assertSame( 'One event', AudienceAdminTerminals::queue_label( array( 11 ) ) );
		$this->assertSame( '2 events', AudienceAdminTerminals::queue_label( array( 11, 12 ) ) );
		$this->bookings[11]->environment_name = 'Room 3';
		$this->bookings[12]->environment_name = 'Room 3';
		$this->assertSame( '2 events · Room 3', AudienceAdminTerminals::queue_label( array( 11, 12 ) ), 'one place for every event' );

		Functions\when( 'human_time_diff' )->alias( static fn( $from, $to ) => intdiv( $to - $from, 60 ) . ' mins' );
		$this->assertSame( 'Not used yet', AudienceAdminTerminals::seen( null, self::NOW ) );
		$this->assertSame( 'now', AudienceAdminTerminals::seen( self::NOW - 30, self::NOW ) );
		$this->assertSame( '14 mins ago', AudienceAdminTerminals::seen( self::NOW - 14 * 60, self::NOW ) );
		$this->assertStringNotContainsString( 'ago', AudienceAdminTerminals::seen( self::NOW - 2 * DAY_IN_SECONDS, self::NOW ) );

		$ended = $this->paired( array( 11 ), self::DEVICE );
		AudienceTerminalPairing::revoke( $ended['terminal_id'], self::OPERATOR, false, self::NOW + 3 );
		Functions\when( 'get_userdata' )->justReturn( false );
		$terminal = AudienceTerminalReader::terminal( $ended['terminal_id'] );
		$this->assertSame( 'Revoked by Account #' . self::OPERATOR, AudienceAdminTerminals::state_text( $terminal, AudienceAdminTerminals::STATE_REVOKED ) );
	}

	public function test_the_admin_list_names_the_place_a_terminal_follows_and_offers_no_queue_edit(): void {
		$this->locate();
		$this->listed( 41, 5 );
		$paired = $this->paired( array( 11 ), self::DEVICE );
		$this->tables->terminals[ $paired['terminal_id'] ]['location_id'] = 'loc_a';
		$this->tables->terminals[ $paired['terminal_id'] ]['expires_at']  = time() + HOUR_IN_SECONDS;
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( self::OPERATOR );
		Functions\when( 'admin_url' )->alias( static fn( $path = '' ) => 'https://example.com/wp-admin/' . $path );
		Functions\when( 'add_query_arg' )->alias( static fn( $args, $url, $more = null ) => is_array( $args ) ? $url . '?' . http_build_query( $args ) : $more . '?' . $args . '=' . $url );
		foreach ( array( 'esc_url', 'esc_attr', 'esc_html', 'esc_html__', 'esc_attr__' ) as $fn ) {
			Functions\when( $fn )->returnArg();
		}
		Functions\when( 'get_settings_errors' )->justReturn( array() );
		Functions\when( 'number_format_i18n' )->alias( static fn( $n ) => (string) $n );
		Functions\when( 'get_userdata' )->justReturn( false );
		Functions\when( 'wp_nonce_field' )->justReturn( '' );
		Functions\when( 'home_url' )->alias( static fn( $path = '' ) => 'https://example.com' . $path );
		$screen = new AudienceAdminTerminals( 'ffc-scheduling' );

		ob_start();
		$screen->render_page();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Follows EMEF Paulo Freire · One event', $html, 'with what the place holds now, not the event it was paired with' );
		$this->assertStringNotContainsString( 'Edit queue', $html, 'its queue is the place\'s' );
		$this->assertSame( 'EMEF Paulo Freire', AudienceTerminalRestController::present( AudienceTerminalReader::terminal( $paired['terminal_id'] ) )['location'] );
	}

	public function test_the_screen_draws_the_cards_the_list_and_the_editor(): void {
		$paired = $this->paired( array( 11 ), self::DEVICE );
		$this->tables->terminals[ $paired['terminal_id'] ]['label']        = 'Entrance A';
		$this->tables->terminals[ $paired['terminal_id'] ]['last_seen_at'] = time() - 30;
		$this->tables->terminals[ $paired['terminal_id'] ]['queued']       = 3;
		$this->tables->terminals[ $paired['terminal_id'] ]['readings']     = 12;
		$this->tables->terminals[ $paired['terminal_id'] ]['refused_after_revocation'] = 2;
		$this->tables->terminals[ $paired['terminal_id'] ]['expires_at']   = time() + HOUR_IN_SECONDS;
		$this->tables->attendance = array(
			array( 'attendance_date' => gmdate( 'Y-m-d' ), 'method' => 'terminal' ),
			array( 'attendance_date' => gmdate( 'Y-m-d' ), 'method' => 'qr' ),
		);
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( self::OPERATOR );
		Functions\when( 'admin_url' )->alias( static fn( $path = '' ) => 'https://example.com/wp-admin/' . $path );
		// Both shapes: an array of arguments, or a key, a value and the URL.
		Functions\when( 'add_query_arg' )->alias( static fn( $args, $url, $more = null ) => is_array( $args ) ? $url . '?' . http_build_query( $args ) : $more . '?' . $args . '=' . $url );
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'get_settings_errors' )->justReturn( array() );
		Functions\when( 'number_format_i18n' )->alias( static fn( $n ) => (string) $n );
		Functions\when( 'get_userdata' )->justReturn( (object) array( 'display_name' => 'Ana Lima' ) );
		Functions\when( 'wp_nonce_field' )->justReturn( '' );
		Functions\when( 'checked' )->alias( static fn( $a, $b = true, $echo = true ) => $a === $b ? ' checked="checked"' : '' );
		Functions\when( 'disabled' )->alias( static fn( $a, $b = true, $echo = true ) => $a === $b ? ' disabled="disabled"' : '' );
		Functions\when( 'home_url' )->alias( static fn( $path = '' ) => 'https://example.com' . $path );
		Functions\when( 'esc_attr__' )->returnArg();
		$screen = new AudienceAdminTerminals( 'ffc-scheduling' );

		ob_start();
		$screen->render_page();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'ffc-page-scheduling-terminals', $html );
		$this->assertStringContainsString( '<h2 class="ffc-icon-download">Install on a tablet</h2>', $html, 'the install card (#2813)' );
		$this->assertMatchesRegularExpression( '/ffc-terminals-install-qr[^>]*><svg/', $html, 'the install page as a QR code' );
		$this->assertStringContainsString( 'data-ffc-copy-target="#ffc-terminals-install-url"', $html );
		$this->assertStringContainsString( 'Entrance A', $html );
		$this->assertStringContainsString( 'Account #' . self::OPERATOR, $html, 'who paired it' );
		$this->assertStringContainsString( 'ffc-terminal-state-online', $html );
		$this->assertStringContainsString( '3 in the queue', $html );
		$this->assertStringContainsString( '2 refused after revocation', $html, 'readings a revoked terminal took too late (#2802)' );
		$this->assertStringContainsString( 'later ones are refused, counted here and written to the activity log', $html );
		$this->assertStringContainsString( 'Presence terminals', $html );
		$this->assertStringNotContainsString( 'pair=1', $html, 'a terminal is paired on the terminal itself, never from here (#2900)' );
		$this->assertStringNotContainsString( 'Generate pairing code', $html );
		$this->assertStringContainsString( 'Edit queue', $html );
		$this->assertStringContainsString( 'Revoke', $html );
		$this->assertStringContainsString( '>12 · ', $html );
		$this->assertStringContainsString( 'data-confirm=', $html, 'Revoke asks first' );
		$this->assertStringContainsString( 'edit=' . $paired['terminal_id'], $html );

		$_GET['edit'] = (string) $paired['terminal_id'];
		Functions\when( 'wp_parse_args' )->alias( static fn( $args, $defaults ) => array_merge( $defaults, $args ) );
		ob_start();
		$screen->render_page();
		$editor = (string) ob_get_clean();
		unset( $_GET['edit'] );
		$this->assertStringContainsString( 'name="op" value="events"', $editor );
		$this->assertStringContainsString( 'Save events', $editor );
		$this->assertStringNotContainsString( 'ffc-terminals-table', $editor, 'the editor replaces the list' );
	}

	// ---- Helpers ----------------------------------------------------------

	/**
	 * A booking the reader finds in the object cache.
	 *
	 * @param int    $id     Booking id.
	 * @param string $day    Day.
	 * @param string $status Status.
	 */
	public function test_the_operator_menu_lists_who_still_owes_a_check_out_by_short_name(): void {
		// The route reads the real clock: one window open now and still
		// open at the pairing moment, one that opens later (#2974).
		$demo = new class() implements \FreeFormCertificate\Core\TerminalTargetInterface {
			/** @var array<int, array{opens: int, closes: int}> */
			public array $windows = array();
			/** @var list<array{int, array<string, mixed>}> */
			public array $asked = array();
			public function type(): string {
				return 'demo_form';
			}
			public function record( int $target_id, int $user_id, int $checked_at, string $method, ?int $marked_by ): string {
				return 'recorded';
			}
			public function terminal_windows( int $target_id ): array {
				return isset( $this->windows[ $target_id ] ) ? array( array( 'date' => '2027-01-15' ) + $this->windows[ $target_id ] ) : array();
			}
			public function terminal_ends_at( int $target_id ): ?int {
				return isset( $this->windows[ $target_id ] ) ? $this->windows[ $target_id ]['closes'] : null;
			}
			public function terminal_queue_error( int $target_id ): ?\WP_Error {
				return null;
			}
			public function terminal_title( int $target_id ): string {
				return 'Form ' . $target_id;
			}
			public function terminal_join_note( int $target_id ): string {
				return '';
			}
			public function terminal_offered( int $now, int $days ): array {
				return array();
			}
			public function terminal_join_form( int $target_id ): int {
				return 0;
			}
			public function terminal_requires_checkout( int $target_id ): bool {
				return false;
			}
			public function terminal_join_completes_attendance( int $target_id, int $user_id, int $now ): bool {
				return true;
			}
			public function terminal_join_areas( int $target_id, int $terminal_id, int $now ): array {
				return array();
			}
			public function terminal_checkouts( int $target_id, array $window ): array {
				$this->asked[] = array( $target_id, $window );
				if ( 6 === $target_id ) {
					return array( 'required' => false, 'pending' => array(), 'done' => array() );
				}
				return array(
					'required' => true,
					'pending'  => array( array( 'user_id' => 21, 'since' => 1700000000 ), array( 'user_id' => 99, 'since' => 1700000000 ) ),
					'done'     => array( array( 'user_id' => 22, 'since' => 1700000000, 'at' => 1700003600 ) ),
				);
			}
			public function terminal_entry( int $target_id, array $window, int $now ): array {
				return array(
					'title'    => 'Form ' . $target_id,
					'place'    => '',
					'hours'    => '',
					'open'     => true,
					'closes'   => $window['closes'],
					'present'  => 0,
					'enrolled' => 0,
				);
			}
			public function terminal_read( int $target_id, array $reading ): array {
				return \FreeFormCertificate\Core\TerminalVerdict::refused( 'demo', 'demo' );
			}
		};
		$demo->windows[5] = array(
			'opens'  => time() - HOUR_IN_SECONDS,
			'closes' => self::NOW + 3 * HOUR_IN_SECONDS,
		);
		$demo->windows[7] = array(
			'opens'  => self::NOW + 4 * HOUR_IN_SECONDS,
			'closes' => self::NOW + 5 * HOUR_IN_SECONDS,
		);
		\FreeFormCertificate\Core\AttendanceTargetRegistry::register( 'demo_form', static fn() => $demo );

		$paired  = $this->paired( array( 'demo_form:5', 'demo_form:7' ), self::DEVICE );
		$token   = $paired['token'];
		$params  = array( 'code' => AudienceOperatorCode::issue( 9, time() )['code'] );
		$request = \Mockery::mock( 'WP_REST_Request' );
		SignedTerminalRequest::sign( $request );
		$request->shouldReceive( 'get_header' )->with( 'X-FFC-Terminal-Queue' )->andReturn( '' );
		$request->shouldReceive( 'get_header' )->with( 'X-FFC-Terminal' )->andReturnUsing( static function () use ( &$token ) {
			return $token;
		} );
		$request->shouldReceive( 'get_param' )->andReturnUsing( static function ( $name ) use ( &$params ) {
			return $params[ $name ] ?? null;
		} );
		$may = true;
		Functions\when( 'user_can' )->alias( static function ( $user, $cap ) use ( &$may ) {
			return $may && 'ffc_checkin_audiences' === $cap;
		} );
		$names = array(
			21 => 'Maria da Silva',
			22 => 'João Souza',
		);
		$primed = \FreeFormCertificate\Tests\Support\CallLog::record( 'cache_users', null );
		Functions\when( 'get_userdata' )->alias(
			static function ( $id ) use ( $names ) {
				if ( ! isset( $names[ $id ] ) ) {
					return false;
				}
				$user               = new \WP_User();
				$user->display_name = $names[ $id ];
				return $user;
			}
		);
		$controller = new AudienceTerminalRestController();

		$response = $controller->self_checkouts( $request );
		$this->assertInstanceOf( \WP_REST_Response::class, $response, is_wp_error( $response ) ? $response->get_error_code() : '' );
		$events = $response->get_data()['events'];
		$this->assertCount( 1, $events, 'an event not yet open is not asked' );
		$this->assertSame( 'demo_form:5', $events[0]['target'] );
		$this->assertSame( 'Form 5', $events[0]['title'] );
		$this->assertSame( array( 'Maria S.' ), array_column( $events[0]['pending'], 'name' ), 'a short name, and an account that is gone is left out' );
		$this->assertSame( '', $events[0]['pending'][0]['at'] );
		$this->assertSame( array( 'João S.' ), array_column( $events[0]['done'], 'name' ) );
		$this->assertNotSame( '', $events[0]['done'][0]['at'] );
		$this->assertSame( array( 5 ), array_column( $demo->asked, 0 ) );
		$this->assertSame( $demo->windows[5]['opens'], $demo->asked[0][1]['opens'], 'the target is asked about the window that is open' );
		$this->assertSame( 'no-store', $response->get_headers()['Cache-Control'] );
		$this->assertSame( array( array( array( 21, 99 ) ), array( array( 22 ) ) ), $primed->calls(), 'the accounts of each list in one query' );

		$may     = false;
		$refused = $controller->self_checkouts( $request );
		$this->assertInstanceOf( \WP_Error::class, $refused, 'only an operator who may run check-ins sees the names' );
		$this->assertSame( 403, $refused->get_error_data()['status'] );

		$token = 'not-a-token';
		$this->assertSame( 'ffc_terminal_unpaired', $controller->self_checkouts( $request )->get_error_code() );
	}

	private function booking( int $id, string $day, string $status = 'active', string $start = '', string $end = '17:00:00' ): void {
		$this->bookings[ $id ] = (object) array(
			'id'           => $id,
			'description'  => 'Event ' . $id,
			'booking_date' => $day,
			'end_date'     => null,
			'start_time'   => $start,
			'end_time'     => $end,
			'status'       => $status,
		);
	}

	/**
	 * Send a wrong code from the test device.
	 *
	 * @param int $now Unix time.
	 * @return \WP_Error
	 */
	private function wrong( int $now ): \WP_Error {
		$result = AudienceTerminalPairing::pair( 'P-WRON-GCOD-E000', self::DEVICE, self::ADDRESS, $now, SignedTerminalRequest::public_key() );
		$this->assertInstanceOf( \WP_Error::class, $result );
		return $result;
	}

	/**
	 * Generate a code and pair a terminal with it.
	 *
	 * @param list<int> $bookings Bookings.
	 * @param string    $device   Device id.
	 * @return array{token: string, terminal_id: int, label: string, bookings: list<int>, expires_at: int}
	 */
	private function paired( array $bookings, string $device ): array {
		$code   = AudienceTerminalPairing::create_code( self::OPERATOR, $bookings, '', self::NOW )['code'];
		$result = AudienceTerminalPairing::pair( $code, $device, self::ADDRESS, self::NOW + 1, SignedTerminalRequest::public_key() );
		$this->assertIsArray( $result );
		return $result;
	}
}
