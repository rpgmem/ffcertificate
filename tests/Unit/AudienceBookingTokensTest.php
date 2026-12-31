<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Audience\AudienceBookingTokens;
use Mockery;
use PHPUnit\Framework\TestCase;

/**
 * The booking tokens of a certificate (#3240): {{event_environment}},
 * {{event_calendar}} and {{event_audiences}}, read from the submission's
 * stored booking through the `ffc_certificate_data` filter; and the time,
 * dates and workload the booking gives the certificate (#3241).
 *
 * @covers \FreeFormCertificate\Audience\AudienceBookingTokens
 */
final class AudienceBookingTokensTest extends TestCase {

	use \Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;

	/**
	 * What the object cache holds, by key: the booking and calendar rows the
	 * readers return without a query.
	 *
	 * @var array<string, object>
	 */
	private array $cache = array();

	/**
	 * Attendance lines of the booking, as `days_by_user()` reads them.
	 *
	 * @var list<array{user_id: string, attendance_date: string}>
	 */
	private array $attendance = array();

	/**
	 * The days the submission's person was present, as `days_present()` reads them.
	 *
	 * @var list<string>
	 */
	private array $present = array();

	/**
	 * Another date's attendance lines and days present, by booking (#3359).
	 *
	 * @var array<int, array{lines: list<array{user_id: string, attendance_date: string}>, present: list<string>}>
	 */
	private array $by_booking = array();

	/**
	 * The active dates of series 5, as `get_series()` reads them.
	 *
	 * @var list<object>
	 */
	private array $series = array();

	/** @var mixed The `$wpdb` global an earlier test left, restored afterwards. */
	private $wpdb_backup;

	/** @var bool Whether `$wpdb` was set before this test. */
	private bool $had_wpdb = false;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->cache      = array();
		$this->attendance = array();
		$this->present    = array();
		$this->by_booking = array();
		$this->series     = array();
		Functions\when( '__' )->returnArg();
		// What DateFormatter reads for the dates of {{schedule:list}}.
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) => 'ffc_settings' === $key ? array( 'date_format_pdf' => 'd/m/Y' ) : $default );
		Functions\when( 'wp_timezone' )->alias( static fn() => new \DateTimeZone( 'UTC' ) );
		Functions\when( 'wp_date' )->alias( static fn( $format, $ts = null, $tz = null ) => ( new \DateTimeImmutable( '@' . (int) $ts ) )->setTimezone( $tz ?? new \DateTimeZone( 'UTC' ) )->format( $format ) );
		Functions\when( 'wp_sprintf' )->alias(
			static function ( $pattern, $items ) {
				$last = array_pop( $items );
				return array() === $items ? (string) $last : implode( ', ', $items ) . ' and ' . $last;
			}
		);
		Functions\when( '_n' )->alias( static fn( $single, $plural, $n ) => 1 === $n ? $single : $plural );
		Functions\when( 'wp_cache_get' )->alias( fn( $key ) => $this->cache[ $key ] ?? false );
		Functions\when( 'wp_cache_set' )->justReturn( true );

		// A booking not in the cache is gone: the reader's query finds nothing.
		$wpdb         = Mockery::mock( 'wpdb' );
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			static fn( $sql, ...$args ) => array(
				'sql'  => $sql,
				'args' => $args,
			)
		);
		$wpdb->shouldReceive( 'get_row' )->andReturn( null );
		$wpdb->shouldReceive( 'get_results' )->andReturnUsing(
			function ( $q ) {
				if ( false !== strpos( $q['sql'], 'series_id = %d' ) ) {
					return $this->series;
				}
				return $this->by_booking[ (int) $q['args'][1] ]['lines'] ?? $this->attendance;
			}
		);
		$wpdb->shouldReceive( 'get_col' )->andReturnUsing( fn( $q ) => $this->by_booking[ (int) $q['args'][1] ]['present'] ?? $this->present );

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
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * A booking in environment "Auditório" of calendar 9, for two audiences.
	 */
	private function seed_booking(): void {
		$this->cache['id_5'] = (object) array(
			'id'               => '5',
			'environment_id'   => '2',
			'booking_date'     => '2027-03-01',
			'start_time'       => '08:00:00',
			'end_time'         => '12:00:00',
			'environment_name' => 'Auditório',
			'description'      => 'Reading workshop',
			'schedule_id'      => '9',
			'audiences'        => array(
				(object) array( 'name' => 'Grade 5' ),
				(object) array( 'name' => 'Grade 6' ),
			),
			'users'            => array(),
		);
		$this->cache['id_9'] = (object) array(
			'id'   => '9',
			'name' => 'Training',
		);
	}

	public function test_init_hooks_the_certificate_data_with_three_arguments(): void {
		Functions\expect( 'add_filter' )
			->once()
			->with( 'ffc_certificate_data', array( AudienceBookingTokens::class, 'filter' ), 10, 3 );
		AudienceBookingTokens::init();
	}

	public function test_a_submission_from_a_booking_prints_its_environment_calendar_and_audiences(): void {
		$this->seed_booking();

		$data = AudienceBookingTokens::filter( array( 'name' => 'Ana' ), 12, array( 'audience_booking_id' => '5' ) );

		$this->assertSame( 'Ana', $data['name'], 'The rest of the data is kept.' );
		$this->assertSame( 'Reading workshop', $data['event_title'], 'The event title is the booking description (#3357).' );
		$this->assertSame( 'Auditório', $data['event_environment'] );
		$this->assertSame( 'Training', $data['event_calendar'] );
		$this->assertSame( 'Grade 5, Grade 6', $data['event_audiences'] );
	}

	public function test_a_submission_with_no_booking_prints_the_event_tokens_empty(): void {
		foreach ( array( array(), array( 'audience_booking_id' => null ), array( 'audience_booking_id' => '0' ) ) as $row ) {
			$data = AudienceBookingTokens::filter( array(), 12, $row );
			$this->assertSame(
				array(
					'event_title'       => '',
					'event_environment' => '',
					'event_calendar'    => '',
					'event_audiences'   => '',
				),
				$data,
				'No booking leaves no literal tag on the certificate.'
			);
		}
	}

	public function test_a_booking_gone_prints_the_event_tokens_empty(): void {
		$data = AudienceBookingTokens::filter( array(), 12, array( 'audience_booking_id' => '7' ) );
		$this->assertSame( '', $data['event_title'] );
		$this->assertSame( '', $data['event_environment'] );
		$this->assertSame( '', $data['event_calendar'] );
		$this->assertSame( '', $data['event_audiences'] );
	}

	public function test_stored_values_under_the_same_keys_are_replaced_by_the_booking(): void {
		$this->seed_booking();
		$data = AudienceBookingTokens::filter( array( 'event_environment' => 'typed' ), 12, array( 'audience_booking_id' => 5 ) );
		$this->assertSame( 'Auditório', $data['event_environment'] );
	}

	public function test_data_that_is_not_an_array_passes_through(): void {
		$this->assertSame( 'x', AudienceBookingTokens::filter( 'x', 12, array( 'audience_booking_id' => 5 ) ) );
	}

	public function test_a_booking_without_audiences_or_calendar_prints_the_environment_alone(): void {
		$values = AudienceBookingTokens::values(
			(object) array(
				'environment_name' => 'Room 2',
				'audiences'        => array( (object) array( 'name' => '' ), 'not an object' ),
			),
			null
		);
		$this->assertSame( 'Room 2', $values['event_environment'] );
		$this->assertSame( '', $values['event_calendar'] );
		$this->assertSame( '', $values['event_audiences'] );
	}

	/**
	 * Seed booking 5 with the given shape over the one {@see seed_booking()} writes.
	 *
	 * @param array<string, mixed> $fields Columns to set.
	 */
	private function booking( array $fields ): void {
		$this->seed_booking();
		foreach ( $fields as $key => $value ) {
			$this->cache['id_5']->$key = $value;
		}
	}

	/**
	 * Record user 3 present on the given days, and one other person on the first.
	 *
	 * @param list<string> $days Y-m-d.
	 */
	private function present( array $days ): void {
		$this->present    = $days;
		$this->attendance = array(
			array(
				'user_id'         => '8',
				'attendance_date' => '2027-03-01',
			),
		);
		foreach ( $days as $day ) {
			$this->attendance[] = array(
				'user_id'         => '3',
				'attendance_date' => $day,
			);
		}
	}

	/**
	 * The certificate data of user 3's submission from booking 5.
	 *
	 * @return array<string, mixed>
	 */
	private function certificate(): array {
		$data = AudienceBookingTokens::filter(
			array(
				'schedule'          => 'form hours',
				'schedule_total'    => 'form total',
				'_event_date_start' => '2020-01-01',
				'_event_date_end'   => '',
			),
			12,
			array(
				'audience_booking_id' => '5',
				'user_id'             => '3',
			)
		);
		$this->assertIsArray( $data );
		return $data;
	}

	public function test_a_one_day_booking_prints_its_hours_date_and_workload(): void {
		$this->booking( array() );
		$this->present( array( '2027-03-01' ) );

		$data = $this->certificate();

		$this->assertSame( '8h to 12h', $data['schedule'] );
		$this->assertSame( '4 hours', $data['schedule_total'] );
		$this->assertSame( '2027-03-01', $data['_event_date_start'] );
		$this->assertSame( '', $data['_event_date_end'], 'One day has no end date.' );
	}

	public function test_several_days_attended_add_up(): void {
		$this->booking(
			array(
				'end_date'  => '2027-03-03',
				'time_mode' => 'daily',
			)
		);
		$this->present( array( '2027-03-01', '2027-03-02', '2027-03-03' ) );

		$data = $this->certificate();

		$this->assertSame( '12 hours', $data['schedule_total'] );
		$this->assertSame( '2027-03-01', $data['_event_date_start'] );
		$this->assertSame( '2027-03-03', $data['_event_date_end'] );
	}

	public function test_a_partial_attendance_counts_only_the_days_present(): void {
		$this->booking(
			array(
				'end_date'   => '2027-03-03',
				'time_mode'  => 'daily',
				'start_time' => '08:00:00',
				'end_time'   => '10:30:00',
			)
		);
		$this->present( array( '2027-03-01', '2027-03-03' ) );

		$data = $this->certificate();

		$this->assertSame( '5 hours', $data['schedule_total'] );
		$this->assertSame( '2027-03-03', $data['_event_date_end'], 'The dates are the booking\'s, not the days attended.' );
	}

	public function test_a_skipped_day_adds_nothing_even_with_a_stray_line(): void {
		$this->booking(
			array(
				'end_date'      => '2027-03-03',
				'time_mode'     => 'daily',
				'skipped_dates' => '["2027-03-02"]',
			)
		);
		$this->present( array( '2027-03-01', '2027-03-02', '2027-03-03' ) );

		$data = $this->certificate();

		$this->assertSame( '8 hours', $data['schedule_total'] );
	}

	public function test_a_person_with_no_day_present_prints_no_workload(): void {
		$this->booking( array() );
		$this->present( array() );

		$this->assertSame( '', $this->certificate()['schedule_total'] );
	}

	public function test_a_booking_nobody_was_recorded_at_counts_every_booked_day(): void {
		$this->booking(
			array(
				'end_date'  => '2027-03-02',
				'time_mode' => 'daily',
			)
		);

		$this->assertSame( '8 hours', $this->certificate()['schedule_total'] );
	}

	public function test_a_span_counts_each_day_by_its_own_frozen_hours(): void {
		$this->booking(
			array(
				'end_date'   => '2027-03-02',
				'time_mode'  => 'span',
				'start_time' => '14:00:00',
				'end_time'   => '11:00:00',
				'day_times'  => '{"2027-03-01":["14:00","18:00"],"2027-03-02":["08:00","11:00"]}',
			)
		);
		$this->present( array( '2027-03-01', '2027-03-02' ) );

		$this->assertSame( '7 hours', $this->certificate()['schedule_total'] );
	}

	public function test_the_day_list_groups_the_attended_days_by_their_hours(): void {
		$this->booking(
			array(
				'end_date'  => '2027-03-04',
				'time_mode' => 'span',
				'day_times' => '{"2027-03-01":["08:00","12:00"],"2027-03-02":["14:00","16:00"],"2027-03-03":["08:00","12:00"],"2027-03-04":["08:00","12:00"]}',
			)
		);
		$this->present( array( '2027-03-01', '2027-03-02', '2027-03-04' ) );

		$this->assertSame( '01/03/2027 and 04/03/2027, 8h to 12h; 02/03/2027, 14h to 16h', $this->certificate()['schedule:list'] );
	}

	public function test_an_all_day_booking_lists_its_days_alone(): void {
		$this->booking(
			array(
				'end_date'   => '2027-03-02',
				'time_mode'  => 'daily',
				'is_all_day' => '1',
			)
		);
		$this->present( array( '2027-03-02' ) );

		$this->assertSame( '02/03/2027', $this->certificate()['schedule:list'] );
	}

	/**
	 * Booking 5 as the first date of a weekly series, with dates 6 and 7 a
	 * week apart; a cancelled date is not among those `get_series()` reads.
	 */
	private function series(): void {
		$this->booking( array( 'series_id' => '5' ) );
		foreach ( array( 6 => '2027-03-08', 7 => '2027-03-15' ) as $id => $day ) {
			$this->cache[ 'id_' . $id ] = (object) array(
				'id'           => (string) $id,
				'series_id'    => '5',
				'booking_date' => $day,
				'start_time'   => '14:00:00',
				'end_time'     => '16:00:00',
			);
		}
		$this->series = array( (object) array( 'id' => '5' ), (object) array( 'id' => '6' ), (object) array( 'id' => '7' ) );
	}

	public function test_a_series_certificate_counts_every_date_that_stands(): void {
		$this->series();
		$this->present( array( '2027-03-01' ) );
		$this->by_booking[7] = array(
			'lines'   => array(
				array(
					'user_id'         => '3',
					'attendance_date' => '2027-03-15',
				),
			),
			'present' => array( '2027-03-15' ),
		);
		$this->by_booking[6] = array(
			'lines'   => array(),
			'present' => array(),
		);

		$data = $this->certificate();

		$this->assertSame( '01/03/2027, 8h to 12h; 15/03/2027, 14h to 16h', $data['schedule:list'], '#3359' );
		$this->assertSame( '6 hours', $data['schedule_total'] );
		$this->assertSame( '2027-03-01', $data['_event_date_start'] );
		$this->assertSame( '2027-03-15', $data['_event_date_end'], 'the series runs to its last date' );

		// The last date cancelled: the series ends a week earlier.
		array_pop( $this->series );
		$data = $this->certificate();
		$this->assertSame( '2027-03-08', $data['_event_date_end'] );
		$this->assertSame( '01/03/2027, 8h to 12h', $data['schedule:list'] );
	}

	public function test_a_series_nobody_was_recorded_at_counts_every_date(): void {
		$this->series();
		$this->by_booking[6] = array(
			'lines'   => array(),
			'present' => array(),
		);
		$this->by_booking[7] = $this->by_booking[6];

		$this->assertSame( '8 hours', $this->certificate()['schedule_total'] );
	}

	public function test_a_submission_with_no_booking_keeps_the_form_schedule(): void {
		$data = AudienceBookingTokens::filter(
			array(
				'schedule'          => 'form hours',
				'schedule_total'    => 'form total',
				'_event_date_start' => '2020-01-01',
			),
			12,
			array( 'user_id' => '3' )
		);

		$this->assertSame( 'form hours', $data['schedule'] );
		$this->assertSame( 'form total', $data['schedule_total'] );
		$this->assertSame( '2020-01-01', $data['_event_date_start'] );
	}
}
