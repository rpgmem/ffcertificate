<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Audience\AudienceBookingWriter;
use FreeFormCertificate\Audience\AudienceCheckinPolicy;
use FreeFormCertificate\Audience\AudienceCheckinWindowReader;
use FreeFormCertificate\Audience\AudienceCheckinWindowWriter;
use Mockery;
use PHPUnit\Framework\TestCase;

/**
 * The check-in window that opens on its own (#3358): where its switch and
 * its distances come from, and the window the first read of the day opens.
 *
 * @covers \FreeFormCertificate\Audience\AudienceCheckinPolicy
 * @covers \FreeFormCertificate\Audience\AudienceCheckinWindowWriter
 * @covers \FreeFormCertificate\Audience\AudienceCheckinWindowReader
 * @covers \FreeFormCertificate\Audience\AudienceBookingWriter
 */
final class AudienceCheckinAutoWindowTest extends TestCase {

	private const DAY = '2027-01-15';

	/** @var Mockery\MockInterface */
	private $wpdb;

	/** @var mixed The global $wpdb before the test. */
	private $wpdb_backup;

	private bool $had_wpdb = false;

	/** @var array<string, array<string, mixed>> Cache group → key → value. */
	private array $cache = array();

	/** @var list<array<string, mixed>> Windows the table holds. */
	private array $windows = array();

	/** @var list<array{string, array<string, mixed>}> Inserts, by table. */
	private array $inserts = array();

	/** @var list<int> Window ids deleted. */
	private array $deleted = array();

	/** @var int|null A window another request inserted first, by id. */
	private ?int $rival = null;

	/** @var int|null A rival that lands between this request's check and its insert. */
	private ?int $rival_on_insert = null;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		\FreeFormCertificate\Core\ActivityLog::disable_logging();
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'America/Sao_Paulo' ) );
		Functions\when( 'wp_cache_get' )->alias( fn( $key, $group = '' ) => $this->cache[ $group ][ $key ] ?? false );
		Functions\when( 'wp_cache_set' )->justReturn( true );
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'get_option' )->alias(
			static fn( $key, $default = false ) => 'ffc_geofence_locations' === $key
				? array( array( 'id' => 'hall' ) )
				: $default
		);

		$wpdb         = Mockery::mock( 'wpdb' );
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( static fn( $sql, ...$args ) => array( $sql, $args ) );
		$wpdb->shouldReceive( 'get_row' )->andReturn( null );
		$wpdb->shouldReceive( 'get_results' )->andReturn( array() );
		$wpdb->shouldReceive( 'get_var' )->andReturnUsing(
			function ( $query ) {
				$ids = array_column( $this->windows, 'id' );
				if ( null !== $this->rival ) {
					$ids[] = $this->rival;
				}
				return array() === $ids ? null : (string) min( $ids );
			}
		);
		$wpdb->shouldReceive( 'insert' )->andReturnUsing(
			function ( $table, $data ) {
				$this->inserts[] = array( $table, $data );
				$this->rival     = $this->rival ?? $this->rival_on_insert;
				$this->wpdb->insert_id = 40 + count( $this->inserts );
				if ( 'wp_ffc_audience_checkin_windows' === $table ) {
					$this->windows[] = array( 'id' => $this->wpdb->insert_id ) + $data;
				}
				return 1;
			}
		);
		$wpdb->shouldReceive( 'delete' )->andReturnUsing(
			function ( $table, $where ) {
				$this->deleted[] = (int) $where['id'];
				return 1;
			}
		);
		$this->wpdb        = $wpdb;
		$this->had_wpdb    = array_key_exists( 'wpdb', $GLOBALS );
		$this->wpdb_backup = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']   = $wpdb;
	}

	protected function tearDown(): void {
		if ( $this->had_wpdb ) {
			$GLOBALS['wpdb'] = $this->wpdb_backup;
		} else {
			unset( $GLOBALS['wpdb'] );
		}
		\FreeFormCertificate\Core\ActivityLog::enable_logging();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * A booking on calendar 9, 09:00 to 12:00, in the readers' cache.
	 *
	 * @param array<string, mixed> $fields   Booking columns.
	 * @param array<string, mixed> $calendar Calendar columns.
	 */
	private function booking( array $fields = array(), array $calendar = array() ): object {
		$booking = (object) ( $fields + array(
			'id'             => '5',
			'schedule_id'    => '9',
			'environment_id' => '3',
			'status'         => 'active',
			'booking_date'   => self::DAY,
			'start_time'     => '09:00:00',
			'end_time'       => '12:00:00',
			'is_all_day'     => '0',
		) );
		$this->cache['ffc_audience_bookings']['id_5']     = $booking;
		$this->cache['ffc_audience_schedules']['id_9']    = (object) ( $calendar + array(
			'id'                   => '9',
			'checkin_auto'         => '1',
			'checkin_opens_before' => '30',
			'checkin_closes_after' => '30',
		) );
		$this->cache['ffc_audience_environments']['id_3'] = (object) array(
			'id'            => '3',
			'location_id'   => 'hall',
			// No hours: an all-day event keeps the whole day (#3378).
			'working_hours' => null,
		);
		return $booking;
	}

	/**
	 * A moment of the booking's day in the site's timezone.
	 *
	 * @param string $time H:i.
	 */
	private static function moment( string $time ): int {
		return ( new \DateTimeImmutable( self::DAY . ' ' . $time, new \DateTimeZone( 'America/Sao_Paulo' ) ) )->getTimestamp();
	}

	public function test_the_booking_s_distances_come_first_then_the_calendar_s_then_the_default(): void {
		$booking = $this->booking( array(), array( 'checkin_opens_before' => '45', 'checkin_closes_after' => '-10' ) );
		$this->assertSame( 45, AudienceCheckinPolicy::opens_before( $booking ) );
		$this->assertSame( -10, AudienceCheckinPolicy::closes_after( $booking ) );

		$booking->checkin_opens_before = '';
		$booking->checkin_closes_after = 'abc';
		$this->assertSame( 45, AudienceCheckinPolicy::opens_before( $booking ), 'an empty value is no value' );
		$this->assertSame( -10, AudienceCheckinPolicy::closes_after( $booking ) );

		$booking->checkin_opens_before = '5';
		$booking->checkin_closes_after = '0';
		$this->assertSame( 5, AudienceCheckinPolicy::opens_before( $booking ) );
		$this->assertSame( 0, AudienceCheckinPolicy::closes_after( $booking ) );

		$this->cache['ffc_audience_schedules']['id_9'] = (object) array( 'id' => '9', 'checkin_opens_before' => null, 'checkin_closes_after' => null );
		$booking->checkin_opens_before                 = null;
		$booking->checkin_closes_after                 = null;
		$this->assertSame( AudienceCheckinPolicy::OPENS_BEFORE, AudienceCheckinPolicy::opens_before( $booking ), 'an existing calendar keeps the old default' );
		$this->assertSame( AudienceCheckinPolicy::CLOSES_AFTER, AudienceCheckinPolicy::closes_after( $booking ) );

		unset( $booking->schedule_id );
		$this->assertSame( AudienceCheckinPolicy::OPENS_BEFORE, AudienceCheckinPolicy::opens_before( $booking ), 'a row naming no calendar' );
	}

	public function test_the_booking_s_switch_comes_first_then_the_calendar_s(): void {
		$booking = $this->booking();
		$this->assertTrue( AudienceCheckinPolicy::opens_itself( $booking ), 'the calendar opens on its own' );

		$booking->checkin_auto = '0';
		$this->assertFalse( AudienceCheckinPolicy::opens_itself( $booking ), 'the booking turned it off' );

		$this->cache['ffc_audience_schedules']['id_9']->checkin_auto = '0';
		$booking->checkin_auto = '1';
		$this->assertTrue( AudienceCheckinPolicy::opens_itself( $booking ), 'the booking turned it on' );

		$booking->checkin_auto = null;
		$this->assertFalse( AudienceCheckinPolicy::opens_itself( $booking ), 'an existing calendar does not' );

		$booking->checkin_auto     = '1';
		$booking->checkin_qr       = '0';
		$booking->checkin_terminal = '0';
		$this->assertFalse( AudienceCheckinPolicy::opens_itself( $booking ), 'an event with no path opens nothing' );
		$booking->checkin_terminal = '1';
		$this->assertTrue( AudienceCheckinPolicy::opens_itself( $booking ) );
	}

	public function test_the_first_read_after_the_opening_time_opens_the_window_from_that_time(): void {
		$this->booking();

		$this->assertSame( 0, AudienceCheckinWindowReader::first_id( 5, self::DAY ), 'the day starts empty' );
		$this->assertSame( 0, AudienceCheckinWindowWriter::open_planned( $this->booking(), self::DAY, self::moment( '08:29' ) ), 'not before 08:30' );
		$this->assertSame( array(), $this->inserts );

		$id = AudienceCheckinWindowWriter::open_planned( $this->booking(), self::DAY, self::moment( '08:45' ) );
		$this->assertSame( 41, $id );
		$this->assertSame(
			array(
				'booking_id'         => 5,
				'window_date'        => self::DAY,
				'rotation_seconds'   => 60,
				'opened_at'          => self::moment( '08:30' ),
				'closes_at'          => self::moment( '12:30' ),
				'geofence_locations' => 'hall',
			),
			$this->inserts[0][1],
			'opened at the planned time, so an offline reading since then counts, inside the space\'s location'
		);

		$this->assertSame( 0, AudienceCheckinWindowWriter::open_planned( $this->booking(), self::DAY, self::moment( '09:00' ) ), 'a day that holds a window opens no other' );
		$this->assertCount( 1, $this->inserts );
	}

	public function test_a_space_without_a_known_location_checks_no_position(): void {
		$booking = $this->booking();
		$this->cache['ffc_audience_environments']['id_3']->location_id = '';
		AudienceCheckinWindowWriter::open_planned( $booking, self::DAY, self::moment( '09:00' ) );
		$this->assertArrayNotHasKey( 'geofence_locations', $this->inserts[0][1] );

		$this->windows = array();
		$this->cache['ffc_audience_environments']['id_3']->location_id = 'gone';
		AudienceCheckinWindowWriter::open_planned( $booking, self::DAY, self::moment( '09:00' ) );
		$this->assertArrayNotHasKey( 'geofence_locations', $this->inserts[1][1], 'a location the registry no longer has' );
	}

	/**
	 * @dataProvider days_that_open_nothing
	 *
	 * @param array<string, mixed> $fields   Booking columns.
	 * @param array<string, mixed> $calendar Calendar columns.
	 */
	public function test_a_day_that_should_not_open_opens_nothing( array $fields, array $calendar, string $time, string $day ): void {
		$booking = $this->booking( $fields, $calendar );
		$now     = 'tomorrow' === $time ? self::moment( '12:30' ) + DAY_IN_SECONDS : self::moment( $time );
		$this->assertSame( 0, AudienceCheckinWindowWriter::open_planned( $booking, $day, $now ) );
		$this->assertSame( array(), $this->inserts );
	}

	/**
	 * @return array<string, array{array<string, mixed>, array<string, mixed>, string, string}>
	 */
	public function days_that_open_nothing(): array {
		return array(
			'switched off'               => array( array( 'checkin_auto' => '0' ), array(), '09:00', self::DAY ),
			'calendar off'               => array( array(), array( 'checkin_auto' => '0' ), '09:00', self::DAY ),
			'cancelled'                  => array( array( 'status' => 'cancelled' ), array(), '09:00', self::DAY ),
			'the day before the event'   => array( array(), array(), '09:00', '2027-01-14' ),
			'a day after it closed'      => array( array(), array(), 'tomorrow', self::DAY ),
			'no booking id'              => array( array( 'id' => '0' ), array(), '09:00', self::DAY ),
		);
	}

	public function test_a_day_read_after_its_close_still_gets_its_window_for_late_readings(): void {
		$this->booking();
		$id = AudienceCheckinWindowWriter::open_planned( $this->booking(), self::DAY, self::moment( '18:00' ) );
		$this->assertSame( 41, $id );
		$this->assertSame( self::moment( '12:30' ), $this->inserts[0][1]['closes_at'] );
	}

	public function test_two_requests_end_on_the_window_inserted_first(): void {
		$this->rival_on_insert = 30;

		$this->assertSame( 30, AudienceCheckinWindowWriter::open_planned( $this->booking(), self::DAY, self::moment( '09:00' ) ) );
		$this->assertSame( array( 41 ), $this->deleted, 'the later insert removes its own' );
	}

	public function test_reading_a_day_opens_its_window_first(): void {
		// The reader asks the real clock, so the event is today, all day.
		$today = ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'America/Sao_Paulo' ) ) )->format( 'Y-m-d' );
		$this->booking( array( 'booking_date' => $today, 'is_all_day' => '1', 'start_time' => '00:00:00', 'end_time' => '23:59:00' ) );

		AudienceCheckinWindowReader::latest_for( 5, $today );
		$this->assertCount( 1, $this->inserts, 'the projected code, the terminal and the screen all read through here' );

		$this->windows = array();
		$this->inserts = array();
		$this->cache['ffc_audience_bookings']['id_5']->checkin_auto = '0';
		AudienceCheckinWindowReader::covering( 5, $today, time() );
		AudienceCheckinWindowReader::opened_by( 5, $today, time() );
		$this->assertSame( array(), $this->inserts, 'an event that opens by hand is only read' );
	}

	public function test_the_check_in_tab_stores_only_what_differs_from_the_calendar(): void {
		$this->booking( array(), array( 'checkin_auto' => '1', 'checkin_opens_before' => '30', 'checkin_closes_after' => '30' ) );
		$rows = array();
		$this->wpdb->shouldReceive( 'update' )->andReturnUsing(
			static function ( $table, $data ) use ( &$rows ) {
				$rows[] = $data;
				return 1;
			}
		);

		AudienceBookingWriter::set_checkin_settings( 5, array( 'checkin_auto' => true ), 30, 30 );
		AudienceBookingWriter::set_checkin_settings( 5, array( 'checkin_auto' => false ), 0, 45 );
		AudienceBookingWriter::set_checkin_settings( 5, array(), 30, 30 );

		$this->assertSame( array( null, null, null ), array( $rows[0]['checkin_opens_before'], $rows[0]['checkin_closes_after'], $rows[0]['checkin_auto'] ), 'as the calendar sets it: follows the calendar' );
		$this->assertSame( array( 0, 45, 0 ), array( $rows[1]['checkin_opens_before'], $rows[1]['checkin_closes_after'], $rows[1]['checkin_auto'] ) );
		$this->assertArrayNotHasKey( 'checkin_auto', $rows[2], 'a form without the switch leaves it' );
	}
}
