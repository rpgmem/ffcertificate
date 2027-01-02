<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Audience\AudienceAttendanceReader;
use FreeFormCertificate\Audience\AudienceAttendanceWriter;
use FreeFormCertificate\Audience\AudienceBookingWriter;
use FreeFormCertificate\Audience\AudienceCheckinWindowReader;
use FreeFormCertificate\Audience\AudienceCheckinWindowWriter;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * Attendance rows and check-in windows (#1947).
 *
 * @covers \FreeFormCertificate\Audience\AudienceAttendanceReader
 * @covers \FreeFormCertificate\Audience\AudienceAttendanceWriter
 * @covers \FreeFormCertificate\Audience\AudienceCheckinWindowReader
 * @covers \FreeFormCertificate\Audience\AudienceCheckinWindowWriter
 * @covers \FreeFormCertificate\Audience\AudienceBookingWriter::set_attendance_rule
 */
class AudienceAttendanceRepositoryTest extends TestCase {

	use MockeryPHPUnitIntegration;

	private const NOW = 1800000000;

	/** @var Mockery\MockInterface */
	private $wpdb;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		// The writers record to the activity log; that is covered elsewhere.
		\FreeFormCertificate\Core\ActivityLog::disable_logging();
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		// Several methods this class reaches are deprecated (#2089) and emit
		// the notice; stub it so each test chooses the branch rather than
		// inheriting it from an earlier class.
		\Brain\Monkey\Functions\when( '_deprecated_function' )->justReturn( null );
		global $wpdb;
		$wpdb         = Mockery::mock( 'wpdb' );
		$wpdb->prefix = 'wp_';
		$this->wpdb   = $wpdb;
		// A window read first asks whether the booking opens one on its own
		// (#3358); these bookings do not, so the reads below are the window's.
		Functions\when( 'wp_cache_get' )->alias(
			static fn( $key, $group = '' ) => 'ffc_audience_bookings' === $group && str_starts_with( (string) $key, 'id_' )
				? (object) array( 'id' => substr( (string) $key, 3 ), 'checkin_auto' => '0' )
				: false
		);
	}

	protected function tearDown(): void {
		\FreeFormCertificate\Core\ActivityLog::enable_logging();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * A raw window row as the database returns it.
	 *
	 * @param array<string, mixed> $override Fields to change.
	 * @return array<string, string|null>
	 */
	private function window_row( array $override = array() ): array {
		return array_merge(
			array(
				'id'               => '7',
				'booking_id'       => '123',
				'window_date'      => '2027-01-15',
				'rotation_seconds' => '120',
				'opened_at'        => (string) ( self::NOW - 60 ),
				'opened_by'        => '1',
				'closes_at'        => (string) ( self::NOW + 3600 ),
				'closed_at'          => null,
				'closed_by'          => null,
				'geofence_locations' => 'loc_a, loc_b,,loc_a',
			),
			$override
		);
	}

	/**
	 * @dataProvider insert_outcomes
	 *
	 * @param int|false $affected What the INSERT IGNORE reported.
	 * @param string    $expected Result.
	 */
	public function test_record_reads_the_unique_key_as_once_per_day( $affected, string $expected ): void {
		$this->wpdb->shouldReceive( 'prepare' )->once()->andReturnUsing(
			static function ( $sql, ...$args ) {
				return str_starts_with( $sql, 'INSERT IGNORE INTO %i' ) && 'wp_ffc_audience_attendance' === $args[0] && 'qr' === $args[5] ? 'SQL' : 'WRONG';
			}
		);
		$this->wpdb->shouldReceive( 'query' )->once()->with( 'SQL' )->andReturn( $affected );

		$this->assertSame( $expected, AudienceAttendanceWriter::record( 123, 42, '2027-01-15', 'qr', null, self::NOW ) );
	}

	/**
	 * @return array<string, array{0: int|false, 1: string}>
	 */
	public function insert_outcomes(): array {
		return array(
			'first scan of the day'  => array( 1, AudienceAttendanceWriter::RECORDED ),
			'second scan of the day' => array( 0, AudienceAttendanceWriter::ALREADY ),
			'write failed'           => array( false, AudienceAttendanceWriter::FAILED ),
		);
	}

	public function test_a_manual_mark_records_the_operator_and_a_terminal_reading_its_method(): void {
		$seen = array();
		$this->wpdb->shouldReceive( 'prepare' )->twice()->andReturnUsing(
			static function ( $sql, ...$args ) use ( &$seen ) {
				$seen[] = array( $sql, $args );
				return 'SQL';
			}
		);
		$this->wpdb->shouldReceive( 'query' )->twice()->andReturn( 1 );

		AudienceAttendanceWriter::record( 123, 42, '2027-01-15', 'manual', 9, self::NOW );
		AudienceAttendanceWriter::record( 123, 42, '2027-01-16', 'terminal', null, self::NOW );

		$this->assertStringContainsString( 'marked_by', $seen[0][0] );
		$this->assertSame( array( 'wp_ffc_audience_attendance', 123, 42, '2027-01-15', self::NOW, 'manual', 9 ), $seen[0][1] );
		$this->assertSame( 'terminal', $seen[1][1][5] );
	}

	// A presence marked after check-in closed keeps its reason (#3240).
	public function test_a_correction_writes_its_reason_beside_the_line(): void {
		$seen = array();
		$this->wpdb->shouldReceive( 'prepare' )->once()->andReturnUsing(
			static function ( $sql, ...$args ) use ( &$seen ) {
				$seen = array( $sql, $args );
				return 'SQL';
			}
		);
		$this->wpdb->shouldReceive( 'query' )->once()->andReturn( 1 );

		AudienceAttendanceWriter::record( 123, 42, '2027-01-15', 'manual', 9, self::NOW, false, 'Signed the paper list' );

		$this->assertStringContainsString( ', mark_reason)', $seen[0] );
		$this->assertSame( 'Signed the paper list', end( $seen[1] ) );
	}

	// On an event that keeps one list, the line names the space the person
	// came through; a list of one space writes the statement it always did (#3348).
	public function test_an_event_wide_line_names_the_space_it_was_entered_through(): void {
		$seen = array();
		$this->wpdb->shouldReceive( 'prepare' )->twice()->andReturnUsing(
			static function ( $sql, ...$args ) use ( &$seen ) {
				$seen[] = array( $sql, $args );
				return 'SQL';
			}
		);
		$this->wpdb->shouldReceive( 'query' )->twice()->andReturn( 1 );

		AudienceAttendanceWriter::record( 123, 42, '2027-01-15', 'terminal', null, self::NOW, false, '', 8 );
		AudienceAttendanceWriter::record( 123, 42, '2027-01-16', 'terminal', null, self::NOW );

		$this->assertStringContainsString( ', entry_environment_id)', $seen[0][0] );
		$this->assertSame( 8, end( $seen[0][1] ) );
		$this->assertStringNotContainsString( 'entry_environment_id', $seen[1][0] );
	}

	public function test_the_entries_read_back_per_person_and_day(): void {
		$this->wpdb->shouldReceive( 'prepare' )->once()->andReturnUsing(
			function ( $sql, ...$args ) {
				$this->assertStringContainsString( 'entry_environment_id IS NOT NULL', $sql );
				$this->assertSame( 5, $args[1] );
				return 'SQL';
			}
		);
		$this->wpdb->shouldReceive( 'get_results' )->once()->andReturn(
			array(
				array( 'user_id' => '42', 'attendance_date' => '2027-01-15', 'entry_environment_id' => '8' ),
				array( 'user_id' => '42', 'attendance_date' => '2027-01-16', 'entry_environment_id' => '7' ),
				array( 'user_id' => '43', 'attendance_date' => '2027-01-15', 'entry_environment_id' => '7' ),
			)
		);

		$this->assertSame(
			array(
				42 => array( '2027-01-15' => 8, '2027-01-16' => 7 ),
				43 => array( '2027-01-15' => 7 ),
			),
			AudienceAttendanceReader::entries_by_user( 5 )
		);
	}

	// A day that waits on its check-out says so; any other row writes the
	// statement it always did (#2974).
	public function test_a_day_that_waits_on_its_check_out_is_written_as_due(): void {
		$seen = array();
		$this->wpdb->shouldReceive( 'prepare' )->once()->andReturnUsing(
			static function ( $sql, ...$args ) use ( &$seen ) {
				$seen = array( $sql, $args );
				return 'SQL';
			}
		);
		$this->wpdb->shouldReceive( 'query' )->once()->andReturn( 1 );

		AudienceAttendanceWriter::record( 123, 42, '2027-01-15', 'terminal', null, self::NOW, true );

		$this->assertSame( 'INSERT IGNORE INTO %i (booking_id, user_id, attendance_date, checked_at, method, checkout_due) VALUES (%d, %d, %s, %d, %s, %d)', $seen[0] );
		$this->assertSame( 1, $seen[1][6] );
	}

	public function test_a_check_out_updates_only_a_row_that_waits_on_one(): void {
		$seen = array();
		$this->wpdb->shouldReceive( 'prepare' )->twice()->andReturnUsing(
			static function ( $sql, ...$args ) use ( &$seen ) {
				$seen[] = array( $sql, $args );
				return 'SQL';
			}
		);
		$this->wpdb->shouldReceive( 'query' )->twice()->andReturn( 1, 0 );

		$this->assertSame( AudienceAttendanceWriter::RECORDED, AudienceAttendanceWriter::check_out( 123, 42, '2027-01-15', 'terminal', null, self::NOW ) );
		$this->assertSame( AudienceAttendanceWriter::ALREADY, AudienceAttendanceWriter::check_out( 123, 42, '2027-01-15', 'manual', 9, self::NOW ), 'Already out, or no check-out due.' );

		$this->assertStringContainsString( 'checkout_due = 1 AND checked_out_at IS NULL', $seen[0][0] );
		$this->assertSame( array( 'wp_ffc_audience_attendance', self::NOW, 'terminal', 0, 123, 42, '2027-01-15' ), $seen[0][1], 'No operator for a check-out the person made.' );
		$this->assertSame( 9, $seen[1][1][3] );
	}

	public function test_a_check_out_refuses_bad_input_and_reports_a_failed_write(): void {
		$this->assertSame( AudienceAttendanceWriter::FAILED, AudienceAttendanceWriter::check_out( 123, 42, '2027-01-15', 'whatever', null, self::NOW ) );
		$this->assertSame( AudienceAttendanceWriter::FAILED, AudienceAttendanceWriter::check_out( 123, 0, '2027-01-15', 'qr', null, self::NOW ) );

		$this->wpdb->shouldReceive( 'prepare' )->once()->andReturn( 'SQL' );
		$this->wpdb->shouldReceive( 'query' )->once()->andReturn( false );
		$this->assertSame( AudienceAttendanceWriter::FAILED, AudienceAttendanceWriter::check_out( 123, 42, '2027-01-15', 'qr', null, self::NOW ) );
	}

	/**
	 * Before a third method existed an unknown one was stored as a QR
	 * check-in; now it writes nothing (#2740).
	 */
	public function test_an_unknown_method_is_refused_without_touching_the_database(): void {
		$this->wpdb->shouldReceive( 'prepare' )->never();
		$this->wpdb->shouldReceive( 'query' )->never();

		$this->assertSame( AudienceAttendanceWriter::FAILED, AudienceAttendanceWriter::record( 123, 42, '2027-01-16', 'whatever', null, self::NOW ) );
	}

	public function test_record_refuses_bad_input_without_touching_the_database(): void {
		$this->wpdb->shouldReceive( 'prepare' )->never();
		$this->wpdb->shouldReceive( 'query' )->never();

		$this->assertSame( AudienceAttendanceWriter::FAILED, AudienceAttendanceWriter::record( 0, 42, '2027-01-15', 'qr', null, self::NOW ) );
		$this->assertSame( AudienceAttendanceWriter::FAILED, AudienceAttendanceWriter::record( 123, 0, '2027-01-15', 'qr', null, self::NOW ) );
		$this->assertSame( AudienceAttendanceWriter::FAILED, AudienceAttendanceWriter::record( 123, 42, '15/01/2027', 'qr', null, self::NOW ) );
	}

	public function test_remove_deletes_one_day_of_one_person(): void {
		$this->wpdb->shouldReceive( 'delete' )->once()->with(
			'wp_ffc_audience_attendance',
			array(
				'booking_id'      => 123,
				'user_id'         => 42,
				'attendance_date' => '2027-01-15',
			),
			array( '%d', '%d', '%s' )
		)->andReturn( 1 );

		$this->assertTrue( AudienceAttendanceWriter::remove( 123, 42, '2027-01-15' ) );
	}

	public function test_present_counts_reads_every_booking_in_one_query(): void {
		// The bookings list shows who checked in beside who it reaches (#2243).
		$this->wpdb->shouldReceive( 'prepare' )->once()->andReturnUsing(
			function ( string $sql, array $args ): string {
				$this->assertStringContainsString( 'COUNT(DISTINCT user_id)', $sql );
				$this->assertStringContainsString( 'booking_id IN (%d, %d)', $sql );
				$this->assertSame( array( 'wp_ffc_audience_attendance', 5, 6 ), $args );
				return 'SQL';
			}
		);
		$this->wpdb->shouldReceive( 'get_results' )->once()->andReturn(
			array( array( 'booking_id' => '5', 'present' => '3' ) )
		);

		$this->assertSame( array( 5 => 3 ), AudienceAttendanceReader::present_counts( array( 5, '6', 5, 0 ) ) );
		$this->assertSame( array(), AudienceAttendanceReader::present_counts( array() ), 'No query without a booking.' );
	}

	public function test_a_window_is_open_until_closed_or_past_its_close(): void {
		$this->wpdb->shouldReceive( 'prepare' )->andReturn( 'SQL' );
		$this->wpdb->shouldReceive( 'get_row' )->andReturn(
			$this->window_row(),
			$this->window_row( array( 'closed_at' => (string) ( self::NOW - 5 ) ) ),
			null
		);

		$open = AudienceCheckinWindowReader::open_for( 123, '2027-01-15', self::NOW );
		$this->assertNotNull( $open );
		$this->assertSame( 120, $open['rotation_seconds'] );
		$this->assertSame( array( 'loc_a', 'loc_b' ), $open['geofence_locations'], 'Trimmed, without empty or repeated ids.' );
		$this->assertNull( $open['closed_at'] );
		$this->assertFalse( AudienceCheckinWindowReader::is_open( $open, self::NOW + 3600 ), 'Closed by itself at closes_at.' );

		$this->assertNull( AudienceCheckinWindowReader::open_for( 123, '2027-01-15', self::NOW ), 'Closed by hand.' );
		$this->assertNull( AudienceCheckinWindowReader::open_for( 123, '2027-01-15', self::NOW ), 'Never opened.' );
	}

	public function test_opening_closes_the_window_still_open_and_normalises_the_rotation(): void {
		$this->wpdb->shouldReceive( 'prepare' )->andReturn( 'SQL' );
		$this->wpdb->shouldReceive( 'get_row' )->once()->andReturn( $this->window_row() );
		$this->wpdb->shouldReceive( 'query' )->once()->with( 'SQL' )->andReturn( 1 );
		$this->wpdb->shouldReceive( 'insert' )->once()->with(
			'wp_ffc_audience_checkin_windows',
			array(
				'booking_id'       => 123,
				'window_date'      => '2027-01-15',
				'rotation_seconds' => 60,
				'opened_at'        => self::NOW,
				'closes_at'        => self::NOW + 1800,
				'opened_by'        => 1,
			),
			array( '%d', '%s', '%d', '%d', '%d', '%d' )
		)->andReturn( 1 );
		$this->wpdb->insert_id = 8;

		$this->assertSame( 8, AudienceCheckinWindowWriter::open( 123, '2027-01-15', 45, self::NOW + 1800, 1, self::NOW ) );
	}

	public function test_a_window_can_require_saved_geofence_locations(): void {
		$this->wpdb->shouldReceive( 'prepare' )->andReturn( 'SQL' );
		$this->wpdb->shouldReceive( 'get_row' )->once()->andReturn( null );
		$this->wpdb->shouldReceive( 'insert' )->once()->with(
			'wp_ffc_audience_checkin_windows',
			Mockery::on( static fn( $data ) => 'loc_1,loc_2' === ( $data['geofence_locations'] ?? null ) ),
			array( '%d', '%s', '%d', '%d', '%d', '%s' )
		)->andReturn( 1 );
		$this->wpdb->insert_id = 9;

		$this->assertSame( 9, AudienceCheckinWindowWriter::open( 123, '2027-01-15', 60, self::NOW + 60, null, self::NOW, array( 'loc_1', ' loc_2 ', 'bad id!', 'loc_1' ) ) );
	}

	public function test_a_window_that_would_close_before_it_opens_is_refused(): void {
		$this->wpdb->shouldReceive( 'insert' )->never();

		$this->assertSame( 0, AudienceCheckinWindowWriter::open( 123, '2027-01-15', 60, self::NOW, 1, self::NOW ) );
		$this->assertSame( 0, AudienceCheckinWindowWriter::open( 123, 'tomorrow', 60, self::NOW + 60, 1, self::NOW ) );
	}

	public function test_closing_twice_closes_once(): void {
		$this->wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			static fn( $sql ) => str_contains( $sql, 'closed_at IS NULL' ) ? 'SQL' : 'WRONG'
		);
		$this->wpdb->shouldReceive( 'query' )->with( 'SQL' )->andReturn( 1, 0 );

		$this->assertTrue( AudienceCheckinWindowWriter::close( 7, 1, self::NOW ) );
		$this->assertFalse( AudienceCheckinWindowWriter::close( 7, 1, self::NOW ) );
	}

	public function test_the_automatic_close_is_thirty_minutes_after_that_days_end_in_the_site_timezone(): void {
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'America/Sao_Paulo' ) );

		$day = (object) array(
			'booking_date' => '2027-01-15',
			'start_time'   => '08:00:00',
			'end_time'     => '12:00:00',
			'is_all_day'   => '0',
		);
		$expected = ( new \DateTimeImmutable( '2027-01-15 12:30', new \DateTimeZone( 'America/Sao_Paulo' ) ) )->getTimestamp();
		$this->assertSame( $expected, AudienceCheckinWindowWriter::auto_close_at( $day, '2027-01-15' ) );

		$all_day  = (object) array(
			'booking_date' => '2027-01-15',
			'start_time'   => '00:00:00',
			'end_time'     => '23:59:00',
			'is_all_day'   => '1',
		);
		$expected = ( new \DateTimeImmutable( '2027-01-16 00:29', new \DateTimeZone( 'America/Sao_Paulo' ) ) )->getTimestamp();
		$this->assertSame( $expected, AudienceCheckinWindowWriter::auto_close_at( $all_day, '2027-01-15' ) );
	}

	public function test_an_all_day_window_follows_the_spaces_hours_that_day(): void {
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'America/Sao_Paulo' ) );
		$zone = new \DateTimeZone( 'America/Sao_Paulo' );
		// 2027-01-15 is a Friday; the space opens 08:00–17:00 then and is closed on Saturday.
		$hours = '{"fri":{"start":"08:00","end":"17:00","closed":false},"sat":{"closed":true}}';
		Functions\when( 'wp_cache_get' )->alias(
			static fn( $key, $group = '' ) => 'ffc_audience_environments' === $group && 'id_4' === $key
				? (object) array( 'id' => '4', 'working_hours' => $hours )
				: false
		);

		$all_day = (object) array(
			'booking_date'         => '2027-01-15',
			'environment_id'       => '4',
			'start_time'           => '00:00:00',
			'end_time'             => '23:59:00',
			'is_all_day'           => '1',
			'checkin_opens_before' => '0',
			'checkin_closes_after' => '30',
		);
		$this->assertSame( ( new \DateTimeImmutable( '2027-01-15 08:00', $zone ) )->getTimestamp(), AudienceCheckinWindowWriter::planned_open_at( $all_day, '2027-01-15' ) );
		$this->assertSame( ( new \DateTimeImmutable( '2027-01-15 17:30', $zone ) )->getTimestamp(), AudienceCheckinWindowWriter::auto_close_at( $all_day, '2027-01-15' ) );

		// A day the space is closed keeps the whole day.
		$this->assertSame( ( new \DateTimeImmutable( '2027-01-16 00:00', $zone ) )->getTimestamp(), AudienceCheckinWindowWriter::planned_open_at( $all_day, '2027-01-16' ) );
		$this->assertSame( ( new \DateTimeImmutable( '2027-01-17 00:29', $zone ) )->getTimestamp(), AudienceCheckinWindowWriter::auto_close_at( $all_day, '2027-01-16' ) );
	}

	public function test_an_event_moves_both_ends_of_its_window_by_its_own_distances(): void {
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'America/Sao_Paulo' ) );
		$zone = new \DateTimeZone( 'America/Sao_Paulo' );

		$day = (object) array(
			'booking_date'         => '2027-01-15',
			'start_time'           => '08:00:00',
			'end_time'             => '12:00:00',
			'is_all_day'           => '0',
			'checkin_opens_before' => '45',
			'checkin_closes_after' => '-15',
		);
		$this->assertSame( ( new \DateTimeImmutable( '2027-01-15 07:15', $zone ) )->getTimestamp(), AudienceCheckinWindowWriter::planned_open_at( $day, '2027-01-15' ) );
		$this->assertSame( ( new \DateTimeImmutable( '2027-01-15 11:45', $zone ) )->getTimestamp(), AudienceCheckinWindowWriter::auto_close_at( $day, '2027-01-15' ) );

		$day->checkin_opens_before = null;
		$day->checkin_closes_after = '9999';
		$this->assertSame( ( new \DateTimeImmutable( '2027-01-15 08:00', $zone ) )->getTimestamp(), AudienceCheckinWindowWriter::planned_open_at( $day, '2027-01-15' ), 'No distance opens at the start.' );
		$this->assertSame( ( new \DateTimeImmutable( '2027-01-16 00:00', $zone ) )->getTimestamp(), AudienceCheckinWindowWriter::auto_close_at( $day, '2027-01-15' ), 'A stored distance is held to 12 hours.' );
	}

	public function test_the_rule_is_stored_normalised_and_single_stores_nothing(): void {
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		$written = array();
		$this->wpdb->shouldReceive( 'update' )->twice()->andReturnUsing(
			static function ( $table, $data ) use ( &$written ) {
				$written[] = $data;
				return 1;
			}
		);

		$this->assertTrue( AudienceBookingWriter::set_attendance_rule( 5, 'total', 140 ) );
		$this->assertTrue( AudienceBookingWriter::set_attendance_rule( 5, 'single', 80 ) );

		$this->assertSame(
			array(
				array(
					'attendance_mode'        => 'total',
					'attendance_min_percent' => 100,
				),
				array(
					'attendance_mode'        => null,
					'attendance_min_percent' => null,
				),
			),
			$written
		);
	}
}
