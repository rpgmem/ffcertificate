<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Audience\AudienceContract;
use Mockery;
use PHPUnit\Framework\TestCase;

/**
 * What another plugin may read of the audience calendars (#3276).
 *
 * The readers are the real classes over a `$wpdb` double that answers from
 * the arrays below, so the contract is checked against the queries it really
 * sends: which calendars, which status, which range.
 *
 * @covers \FreeFormCertificate\Audience\AudienceContract
 */
final class AudienceContractTest extends TestCase {

	use \Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;

	/**
	 * Calendars: id => [ name, visibility, status ].
	 *
	 * @var array<int, array{0: string, 1: string, 2: string}>
	 */
	private array $schedules = array();

	/**
	 * Spaces: id => [ schedule id, name, colour, status ].
	 *
	 * @var array<int, array{0: int, 1: string, 2: string, 3: string}>
	 */
	private array $spaces = array();

	/**
	 * Audiences: id => [ name, colour, parent id or 0, status ].
	 *
	 * @var array<int, array{0: string, 1: string, 2: int, 3: string}>
	 */
	private array $audiences = array();

	/**
	 * Bookings: id => row fields.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $bookings = array();

	/**
	 * Booking id => audience ids.
	 *
	 * @var array<int, list<int>>
	 */
	private array $links = array();

	/**
	 * The booking reads sent, as the arguments they bound.
	 *
	 * @var list<list<mixed>>
	 */
	private array $booking_reads = array();

	/** @var mixed The `$wpdb` global an earlier test left, restored afterwards. */
	private $wpdb_backup;

	/** @var bool Whether `$wpdb` was set before this test. */
	private bool $had_wpdb = false;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'wp_parse_args' )->alias( static fn( $args, $defaults ) => array_merge( $defaults, $args ) );
		Functions\when( 'sanitize_sql_orderby' )->returnArg();
		Functions\when( 'wp_strip_all_tags' )->alias( static fn( $text ) => strip_tags( (string) $text ) );
		Functions\when( 'sanitize_hex_color' )->alias( static fn( $color ) => 1 === preg_match( '/^#[0-9a-f]{6}$/i', (string) $color ) ? $color : null );
		Functions\when( 'wp_cache_get' )->justReturn( false );
		Functions\when( 'wp_cache_set' )->justReturn( true );

		$wpdb         = Mockery::mock( 'wpdb' );
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			static function ( $sql, ...$args ) {
				$args = is_array( $args[0] ?? null ) ? array_values( $args[0] ) : $args;
				return serialize( array( $sql, $args ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- A test double carrying the query and its arguments to get_results().
			}
		);
		$wpdb->shouldReceive( 'get_results' )->andReturnUsing( fn( $query ) => $this->answer( (string) $query ) );

		$this->had_wpdb    = array_key_exists( 'wpdb', $GLOBALS );
		$this->wpdb_backup = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']   = $wpdb;

		$this->schedules = array(
			1 => array( 'School calendar', 'public', 'active' ),
			2 => array( 'Staff calendar', 'private', 'active' ),
			3 => array( 'Old calendar', 'public', 'inactive' ),
		);
		$this->spaces    = array(
			10 => array( 1, 'Auditorium', '#3366cc', 'active' ),
			11 => array( 1, 'Court', '#cc6633', 'active' ),
			12 => array( 1, 'Closed room', '#999999', 'inactive' ),
			20 => array( 2, 'Staff room', '#111111', 'active' ),
			30 => array( 3, 'Old hall', '#222222', 'active' ),
		);
		$this->audiences = array(
			100 => array( 'Primary', '#4f9cf9', 0, 'active' ),
			101 => array( '3rd year', '#e0699a', 100, 'active' ),
			102 => array( 'Teachers', '#47b881', 0, 'active' ),
			103 => array( 'Retired', '#000000', 0, 'inactive' ),
		);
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
	 * A booking on space 10 unless said otherwise.
	 *
	 * @param int                  $id        Booking id.
	 * @param string               $date      First day.
	 * @param array<string, mixed> $fields    Fields to change.
	 * @param list<int>            $audiences Audience ids.
	 */
	private function booking( int $id, string $date, array $fields = array(), array $audiences = array() ): void {
		$this->bookings[ $id ] = array_merge(
			array(
				'id'             => $id,
				'environment_id' => 10,
				'booking_date'   => $date,
				'end_date'       => null,
				'time_mode'      => null,
				'skipped_dates'  => null,
				'day_times'      => null,
				'start_time'     => '10:00:00',
				'end_time'       => '11:30:00',
				'is_all_day'     => 0,
				'booking_type'   => 'event',
				'description'    => 'Parents meeting',
				'status'         => 'active',
				'created_by'     => 7,
				'cancelled_by'   => null,
				'series_id'      => 0,
			),
			$fields
		);
		$this->links[ $id ]    = $audiences;
	}

	/**
	 * Answers a query by the table its first argument names.
	 *
	 * @param string $query The serialized query and arguments.
	 * @return list<object>
	 */
	private function answer( string $query ): array {
		list( $sql, $args ) = unserialize( $query ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Reads back what the prepare() double wrote.
		$table              = (string) array_shift( $args );

		if ( 'wp_ffc_audience_schedules' === $table ) {
			$status     = str_contains( $sql, 'status = %s' ) ? array_shift( $args ) : null;
			$visibility = str_contains( $sql, 'visibility = %s' ) ? array_shift( $args ) : null;
			$rows       = array();
			foreach ( $this->schedules as $id => list( $name, $vis, $st ) ) {
				if ( ( null === $status || $status === $st ) && ( null === $visibility || $visibility === $vis ) ) {
					$rows[] = (object) array( 'id' => $id, 'name' => $name, 'visibility' => $vis, 'status' => $st );
				}
			}
			return $rows;
		}

		if ( 'wp_ffc_audience_environments' === $table ) {
			$schedule = str_contains( $sql, 'schedule_id = %d' ) ? (int) array_shift( $args ) : null;
			$status   = str_contains( $sql, 'status = %s' ) ? array_shift( $args ) : null;
			$rows     = array();
			foreach ( $this->spaces as $id => list( $sid, $name, $color, $st ) ) {
				if ( ( null === $schedule || $schedule === $sid ) && ( null === $status || $status === $st ) ) {
					$rows[] = (object) array( 'id' => $id, 'schedule_id' => $sid, 'name' => $name, 'color' => $color, 'status' => $st );
				}
			}
			return $rows;
		}

		if ( 'wp_ffc_audiences' === $table && str_contains( $sql, 'ba.booking_id IN' ) ) {
			array_shift( $args );
			$rows = array();
			foreach ( $args as $booking_id ) {
				foreach ( $this->links[ (int) $booking_id ] ?? array() as $audience_id ) {
					list( $name, $color, $parent, $st ) = $this->audiences[ $audience_id ];
					$rows[]                             = (object) array( 'id' => $audience_id, 'name' => $name, 'color' => $color, 'parent_id' => $parent ? $parent : null, 'status' => $st, 'ffc_booking_id' => (int) $booking_id );
				}
			}
			return $rows;
		}

		if ( 'wp_ffc_audiences' === $table ) {
			$status = str_contains( $sql, 'status = %s' ) ? array_shift( $args ) : null;
			$rows   = array();
			foreach ( $this->audiences as $id => list( $name, $color, $parent, $st ) ) {
				if ( null === $status || $status === $st ) {
					$rows[] = (object) array( 'id' => $id, 'name' => $name, 'color' => $color, 'parent_id' => $parent ? $parent : null, 'status' => $st );
				}
			}
			return $rows;
		}

		if ( 'wp_ffc_audience_bookings' === $table ) {
			array_shift( $args );
			$this->booking_reads[] = $args;
			$status                = str_contains( $sql, 'b.status = %s' ) ? array_shift( $args ) : null;
			$start                 = str_contains( $sql, 'COALESCE(b.end_date, b.booking_date) >= %s' ) ? array_shift( $args ) : null;
			$end                   = str_contains( $sql, 'b.booking_date <= %s' ) ? array_shift( $args ) : null;
			$schedules             = array_map( 'intval', $args );
			$rows                  = array();
			foreach ( $this->bookings as $row ) {
				$space = $this->spaces[ $row['environment_id'] ];
				if ( null !== $status && $status !== $row['status'] ) {
					continue;
				}
				if ( null !== $start && ( $row['end_date'] ?? $row['booking_date'] ) < $start ) {
					continue;
				}
				if ( null !== $end && $row['booking_date'] > $end ) {
					continue;
				}
				if ( ! in_array( $space[0], $schedules, true ) ) {
					continue;
				}
				$rows[] = (object) array_merge(
					$row,
					array(
						'environment_name' => $space[1],
						'schedule_id'      => $space[0],
					)
				);
			}
			return $rows;
		}

		return array();
	}

	public function test_init_registers_the_three_filters(): void {
		AudienceContract::init();

		$this->assertNotFalse( has_filter( 'ffc_audience_api', array( AudienceContract::class, 'api' ) ) );
		$this->assertNotFalse( has_filter( 'ffc_audience_catalogue', array( AudienceContract::class, 'catalogue' ) ) );
		$this->assertNotFalse( has_filter( 'ffc_audience_events', array( AudienceContract::class, 'events' ) ) );
	}

	public function test_the_version_is_this_one_unless_a_higher_one_answered(): void {
		$this->assertSame( 1, AudienceContract::API );
		$this->assertSame( 1, AudienceContract::api( 0 ) );
		$this->assertSame( 1, AudienceContract::api( 'x' ) );
		$this->assertSame( 4, AudienceContract::api( 4 ) );
	}

	public function test_the_catalogue_names_only_the_public_active_calendars_and_their_active_spaces(): void {
		$catalogue = AudienceContract::catalogue( null );

		$this->assertSame(
			array(
				array(
					'id'     => 1,
					'name'   => 'School calendar',
					'spaces' => array(
						array( 'id' => 10, 'name' => 'Auditorium', 'color' => '#3366cc' ),
						array( 'id' => 11, 'name' => 'Court', 'color' => '#cc6633' ),
					),
				),
			),
			$catalogue['schedules']
		);
	}

	public function test_the_catalogue_lists_the_active_audiences_flat_with_their_parent(): void {
		$this->audiences[104] = array( '<b>Bold</b> group', 'red', 0, 'active' );

		$this->assertSame(
			array(
				array( 'id' => 100, 'name' => 'Primary', 'color' => '#4f9cf9', 'parent_id' => 0 ),
				array( 'id' => 101, 'name' => '3rd year', 'color' => '#e0699a', 'parent_id' => 100 ),
				array( 'id' => 102, 'name' => 'Teachers', 'color' => '#47b881', 'parent_id' => 0 ),
				array( 'id' => 104, 'name' => 'Bold group', 'color' => '', 'parent_id' => 0 ),
			),
			AudienceContract::catalogue( null )['audiences']
		);
	}

	public function test_an_event_carries_its_space_hours_and_audiences_and_no_person(): void {
		$this->booking( 1, '2026-12-14', array(), array( 101, 102 ) );

		$events = AudienceContract::events( array(), array( 'start_date' => '2026-12-14' ) );

		$this->assertSame(
			array(
				array(
					'id'            => 1,
					'schedule_id'   => 1,
					'schedule_name' => 'School calendar',
					'space'         => array( 'id' => 10, 'name' => 'Auditorium', 'color' => '#3366cc' ),
					'title'         => 'Parents meeting',
					'all_day'       => false,
					'days'          => array( '2026-12-14' ),
					'times'         => array( '2026-12-14' => array( 'start' => '10:00', 'end' => '11:30' ) ),
					'audiences'     => array(
						array( 'id' => 101, 'name' => '3rd year', 'color' => '#e0699a' ),
						array( 'id' => 102, 'name' => 'Teachers', 'color' => '#47b881' ),
					),
				),
			),
			$events
		);
		$this->assertStringNotContainsString( 'created_by', (string) json_encode( $events ) );
	}

	public function test_only_active_bookings_of_public_active_calendars_are_read(): void {
		AudienceContract::events( array(), array( 'start_date' => '2026-12-14', 'end_date' => '2026-12-20', 'schedule_ids' => array( 1, 2, 3 ) ) );

		$this->assertSame( array( array( 'active', '2026-12-14', '2026-12-20', 1 ) ), $this->booking_reads );
	}

	public function test_asking_for_some_calendars_reads_only_those_that_are_public(): void {
		$this->schedules[4] = array( 'Sports calendar', 'public', 'active' );

		AudienceContract::events( array(), array( 'start_date' => '2026-12-14', 'schedule_ids' => array( 4, 2 ) ) );
		AudienceContract::events( array(), array( 'start_date' => '2026-12-14', 'schedule_ids' => array( 2 ) ) );

		$this->assertSame( array( array( 'active', '2026-12-14', '2026-12-14', 4 ) ), $this->booking_reads );
	}

	public function test_a_cancelled_booking_or_one_on_a_private_calendar_is_never_answered(): void {
		$this->booking( 1, '2026-12-14', array( 'status' => 'cancelled' ) );
		$this->booking( 2, '2026-12-14', array( 'environment_id' => 20 ) );
		$this->booking( 3, '2026-12-14', array( 'environment_id' => 30 ) );

		$this->assertSame( array(), AudienceContract::events( array(), array( 'start_date' => '2026-12-14', 'schedule_ids' => array( 2, 3 ) ) ) );
		$this->assertSame( array(), AudienceContract::events( array(), array( 'start_date' => '2026-12-14' ) ) );
	}

	public function test_spaces_and_audiences_narrow_the_answer_and_an_audience_takes_its_children(): void {
		$this->booking( 1, '2026-12-14', array(), array( 101 ) );
		$this->booking( 2, '2026-12-14', array( 'environment_id' => 11 ), array( 102 ) );
		$this->booking( 3, '2026-12-14', array(), array() );

		$ids = static fn( array $events ): array => array_column( $events, 'id' );

		$this->assertSame( array( 2 ), $ids( AudienceContract::events( array(), array( 'start_date' => '2026-12-14', 'space_ids' => array( 11 ) ) ) ) );
		$this->assertSame( array( 1 ), $ids( AudienceContract::events( array(), array( 'start_date' => '2026-12-14', 'audience_ids' => array( 100 ) ) ) ) );
		$this->assertSame( array( 1, 2, 3 ), $ids( AudienceContract::events( array(), array( 'start_date' => '2026-12-14', 'audience_ids' => array( 'x' ) ) ) ) );
	}

	public function test_a_range_booking_is_one_event_with_every_day_it_books(): void {
		$this->booking(
			1,
			'2026-12-12',
			array(
				'end_date'      => '2026-12-17',
				'time_mode'     => 'daily',
				'skipped_dates' => '["2026-12-13"]',
				'is_all_day'    => 1,
				'start_time'    => '07:00:00',
				'end_time'      => '18:00:00',
			)
		);

		$events = AudienceContract::events( array(), array( 'start_date' => '2026-12-14', 'end_date' => '2026-12-15' ) );

		$this->assertCount( 1, $events );
		$this->assertTrue( $events[0]['all_day'] );
		$this->assertSame( array( '2026-12-12', '2026-12-14', '2026-12-15', '2026-12-16', '2026-12-17' ), $events[0]['days'] );
		$this->assertSame( array( 'start' => '07:00', 'end' => '18:00' ), $events[0]['times']['2026-12-16'] );
	}

	public function test_a_range_whose_days_in_the_window_are_all_skipped_is_left_out(): void {
		$this->booking( 1, '2026-12-13', array( 'end_date' => '2026-12-15', 'time_mode' => 'daily', 'skipped_dates' => '["2026-12-14"]' ) );

		$this->assertSame( array(), AudienceContract::events( array(), array( 'start_date' => '2026-12-14' ) ) );
	}

	public function test_events_come_by_their_first_day_in_the_range_then_their_start_and_the_limit_cuts(): void {
		$this->booking( 1, '2026-12-15', array( 'start_time' => '08:00:00' ) );
		$this->booking( 2, '2026-12-14', array( 'start_time' => '14:00:00' ) );
		$this->booking( 3, '2026-12-14', array( 'start_time' => '09:00:00' ) );
		$this->booking( 4, '2026-12-10', array( 'end_date' => '2026-12-20', 'time_mode' => 'daily', 'start_time' => '12:00:00' ) );

		$query = array( 'start_date' => '2026-12-14', 'end_date' => '2026-12-15' );
		$this->assertSame( array( 3, 4, 2, 1 ), array_column( AudienceContract::events( array(), $query ), 'id' ) );
		$this->assertSame( array( 3, 4 ), array_column( AudienceContract::events( array(), $query + array( 'limit' => 2 ) ), 'id' ) );
	}

	public function test_a_long_range_is_cut_to_the_maximum_and_a_bad_one_answers_nothing(): void {
		AudienceContract::events( array(), array( 'start_date' => '2026-12-01', 'end_date' => '2027-06-01' ) );
		$this->assertSame( '2026-12-31', $this->booking_reads[0][2] );

		$this->booking( 1, '2026-12-14' );
		$this->booking_reads = array();
		$this->assertSame( array(), AudienceContract::events( array(), array() ) );
		$this->assertSame( array(), AudienceContract::events( array(), array( 'start_date' => '2026-02-30' ) ) );
		$this->assertSame( array(), AudienceContract::events( array(), array( 'start_date' => '2026-12-14', 'end_date' => '2026-12-13' ) ) );
		$this->assertSame( array(), AudienceContract::events( array(), 'nonsense' ) );
		$this->assertSame( array(), $this->booking_reads, 'A malformed query sends no booking read.' );
	}
}

