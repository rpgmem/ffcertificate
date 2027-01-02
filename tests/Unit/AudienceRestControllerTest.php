<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use FreeFormCertificate\Audience\AudienceRestController;
use FreeFormCertificate\Audience\AudienceBookingRules;
use FreeFormCertificate\Tests\Support\CallLog;
use FreeFormCertificate\Tests\Support\ActivityLogBuffer;

/**
 * Tests for AudienceRestController: route registration, permission checks,
 * get_bookings, create_booking, cancel_booking, and check_conflicts.
 *
 * The collaborators run for real: AudienceScheduleRepository,
 * AudienceEnvironmentRepository, AudienceBookingReader, AudienceBookingWriter,
 * AudienceBookingRules, AudienceReader, DateBlockingService,
 * WorkingHoursService, DateFormatter, SettingsReader and ActivityLog (read
 * through its write buffer). The `$wpdb` double below keeps the schedules,
 * permissions, environments, holidays and bookings a test stores, answers
 * each query by its SQL text and the values bound to it, and records every
 * query and every write. A query it does not know is recorded and fails the
 * test in assertPostConditions(), because check_conflicts() catches every
 * exception and would otherwise turn it into a 500.
 *
 * @covers \FreeFormCertificate\Audience\AudienceRestController
 * @covers \FreeFormCertificate\Audience\AudienceBookingService
 * @covers \FreeFormCertificate\Audience\AudienceConflictService
 * @covers \FreeFormCertificate\Audience\AudienceBookingOutcome
 * @covers \FreeFormCertificate\Audience\AudienceBookingSeries::create
 */
class AudienceRestControllerTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/** @var array Captured route registrations */
	private array $registered_routes = [];

	/** @var array<int, object> Schedule rows by id. */
	private array $schedules = array();

	/** @var list<object> Schedule permission rows. */
	private array $permissions = array();

	/** @var array<int, object> Environment rows by id. */
	private array $environments = array();

	/** @var list<object> Schedule holiday rows. */
	private array $holidays = array();

	/** @var array<int, object> Booking rows by id. */
	private array $bookings = array();

	/** @var array<int, list<int>> Bookings the member-conflict query returns, by id, with the users each names directly. */
	private array $member_clashes = array();

	/**
	 * The members AudienceReader::get_members() returns, whatever the audience.
	 *
	 * @var list<int>
	 */
	private array $audience_members = array();

	/** @var array<int, object> Audience rows by id. */
	private array $audiences = array();

	/** @var array<int, list<int>> The audiences each booking is for, by booking id. */
	private array $booking_audience_ids = array();

	/** @var array<int, list<int>> The audiences each user belongs to, by user id. */
	private array $members = array();

	/** @var array<int, array{date: string, description?: string}> The `ffc_global_holidays` option. */
	private array $global_holidays = array();

	/** @var list<string> Capabilities the current user holds. */
	private array $caps = array();

	/** @var array<int, list<string>> Capabilities by user id, for user_can(). */
	private array $user_caps = array();

	/** @var int The id the next booking insert receives. */
	private int $next_booking_id = 1;

	/** @var list<array<int, mixed>> Every prepare() call, as its argument list. */
	private array $prepared = array();

	/** @var list<string> The SQL of every read and query() call, in order. */
	private array $ran = array();

	/** @var list<array{0: string, 1: string, 2: mixed}> Every write, in order: kind, table, data. */
	private array $writes = array();

	/** @var bool Whether the database refuses the write to the bookings table. */
	private bool $refuse_booking_update = false;

	/** @var bool Whether the database refuses to insert into the bookings table (#3042). */
	private bool $refuse_booking_insert = false;

	/**
	 * How many booking inserts succeed before the rest fail; null for no limit (#3348).
	 *
	 * @var int|null
	 */
	private ?int $refuse_booking_insert_after = null;

	/** @var bool Whether another request cancels the booking just before this one's write. */
	private bool $cancelled_by_another_request = false;

	/** @var list<string> Queries the double did not recognise. */
	private array $unexpected = array();

	/** @var Mockery\MockInterface */
	private $wpdb;

	/** @var mixed The `$wpdb` global an earlier test left, restored afterwards. */
	private $wpdb_backup;

	/** @var bool Whether `$wpdb` was set before this test. */
	private bool $had_wpdb = false;

	/** @var bool Whether the month read's rate limit is on. */
	private bool $read_limit_on = false;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		ActivityLogBuffer::reset();
		ActivityLogBuffer::stub_functions();

		$this->registered_routes = [];

		Functions\when( 'register_rest_route' )->alias( function( $namespace, $route, $args ) {
			$this->registered_routes[] = array(
				'namespace' => $namespace,
				'route'     => $route,
				'args'      => $args,
			);
		});

		Functions\when( '__' )->returnArg();
		Functions\when( '_n' )->alias( static fn( $single, $plural, $number ) => 1 === (int) $number ? $single : $plural );
		Functions\when( 'absint' )->alias( function( $val ) { return abs( intval( $val ) ); } );
		Functions\when( 'sanitize_text_field' )->alias( function( $str ) { return trim( strip_tags( (string) $str ) ); } );
		Functions\when( 'sanitize_textarea_field' )->alias( function( $str ) { return trim( strip_tags( (string) $str ) ); } );
		Functions\when( 'is_wp_error' )->alias( function( $thing ) { return $thing instanceof \WP_Error; } );
		Functions\when( 'do_action' )->justReturn( null );
		Functions\when( 'wp_parse_args' )->alias( static fn( $args, $defaults ) => array_merge( $defaults, (array) $args ) );
		Functions\when( 'sanitize_sql_orderby' )->returnArg();
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		// The month read takes the read rate limit (#2243): counters start empty.
		$this->read_limit_on = false;
		$memo                = new \ReflectionProperty( \FreeFormCertificate\Security\RateLimitChecker::class, 'settings_cache' );
		$memo->setAccessible( true );
		$memo->setValue( null, null );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'current_user_can' )->alias( fn( $cap ) => in_array( $cap, $this->caps, true ) );
		Functions\when( 'user_can' )->alias( fn( $user, $cap ) => in_array( $cap, $this->user_caps[ (int) $user ] ?? array(), true ) );
		Functions\when( 'get_option' )->alias(
			function ( $key, $default = false ) {
				if ( 'ffc_settings' === $key ) {
					// The activity log is on; DateFormatter reads its default formats.
					return ActivityLogBuffer::ENABLED_SETTINGS;
				}
				if ( 'ffc_global_holidays' === $key ) {
					return $this->global_holidays;
				}
				if ( 'ffc_rate_limit_settings' === $key ) {
					// The month read's rate limit is off unless a test turns it on (#2243).
					return array(
						'logging' => array( 'enabled' => false, 'log_allowed' => false ),
						'read'    => array( 'endpoints' => array( 'audience_bookings' => array( 'enabled' => $this->read_limit_on, 'max_per_minute' => 30, 'max_per_hour' => 500 ) ) ),
					);
				}
				return $default;
			}
		);

		Functions\when( 'current_time' )->justReturn( '2026-03-01' );
		Functions\when( 'get_userdata' )->alias( static fn( $id ) => (int) $id > 0 ? (object) array( 'ID' => (int) $id ) : false );

		// A booking's dates are rendered for the response (date_label): the
		// formatter reads the site settings and wp_date(), which these tests stub here.
		Functions\when( 'wp_date' )->alias( static fn( string $format, int $ts ): string => gmdate( $format, $ts ) );

		$this->caps            = array();
		$this->user_caps       = array();
		$this->environments    = array();
		$this->holidays        = array();
		$this->bookings        = array();
		$this->member_clashes  = array();
		$this->audience_members = array();
		$this->global_holidays = array();
		// Audience 1 exists and user 5, the usual booker, belongs to it.
		$this->audiences       = array( 1 => (object) array( 'id' => 1, 'name' => 'Teachers', 'color' => '#3788d8', 'parent_id' => null, 'status' => 'active' ) );
		$this->members         = array( 5 => array( 1 ) );
		$this->next_booking_id = 1;
		$this->prepared        = array();
		$this->ran             = array();
		$this->writes          = array();
		$this->unexpected      = array();

		// An active calendar with no advance limit, unless a test says otherwise,
		// on which user 5 may book.
		$this->schedules   = array(
			20 => (object) array(
				'id'                => 20,
				'name'              => 'Main',
				'status'            => 'active',
				'visibility'        => 'private',
				'future_days_limit' => null,
				'admin_bypass'      => 1,
				'is_isolated'       => 0,
			),
		);
		$this->permissions = array();
		$this->permit( 20, 5 );

		$this->install_wpdb();
	}

	protected function tearDown(): void {
		ActivityLogBuffer::reset();
		if ( $this->had_wpdb ) {
			$GLOBALS['wpdb'] = $this->wpdb_backup;
		} else {
			unset( $GLOBALS['wpdb'] );
		}
		Monkey\tearDown();
		parent::tearDown();
	}

	protected function assertPostConditions(): void {
		$this->assertSame( array(), $this->unexpected, 'The $wpdb double received a query it does not know.' );
	}

	/**
	 * The `$wpdb` double over the arrays above.
	 */
	private function install_wpdb(): void {
		$this->wpdb            = Mockery::mock( 'wpdb' );
		$this->wpdb->prefix    = 'wp_';
		$this->wpdb->insert_id = 0;

		$this->wpdb->shouldReceive( 'esc_like' )->andReturnUsing( static fn( string $text ): string => addcslashes( $text, '_%\\' ) );
		$this->wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			function ( ...$args ) {
				$flat             = 2 === count( $args ) && is_array( $args[1] ) ? array_merge( array( $args[0] ), $args[1] ) : $args;
				$this->prepared[] = $flat;
				return 'Q' . ( count( $this->prepared ) - 1 ) . ':' . $flat[0];
			}
		);
		$this->wpdb->shouldReceive( 'get_row' )->andReturnUsing( fn( $sql ) => $this->read_row( (string) $sql ) );
		$this->wpdb->shouldReceive( 'get_var' )->andReturnUsing( fn( $sql ) => $this->read_var( (string) $sql ) );
		$this->wpdb->shouldReceive( 'get_results' )->andReturnUsing( fn( $sql ) => $this->read_results( (string) $sql ) );
		$this->wpdb->shouldReceive( 'get_col' )->andReturnUsing( fn( $sql ) => $this->read_col( (string) $sql ) );
		$this->wpdb->shouldReceive( 'query' )->andReturnUsing(
			function ( $sql ) {
				$this->ran[] = (string) $sql;
				if ( in_array( $sql, array( 'START TRANSACTION', 'COMMIT', 'ROLLBACK' ), true ) ) {
					$this->writes[] = array( 'query', '', $sql );
					return true;
				}
				if ( false !== strpos( (string) $sql, "SET status = 'cancelled'" ) ) {
					// AudienceBookingWriter::cancel(): only an active row changes.
					list( , $table, $by, $at, $reason, $id ) = $this->bound( (string) $sql );
					$data           = array(
						'status'              => 'cancelled',
						'cancelled_by'        => $by,
						'cancelled_at'        => $at,
						'cancellation_reason' => $reason,
					);
					$this->writes[] = array( 'update', $table, array( 'where' => array( 'id' => $id ), 'data' => $data ) );
					if ( $this->refuse_booking_update ) {
						return false;
					}
					$booking = $this->bookings[ (int) $id ] ?? null;
					if ( null !== $booking && $this->cancelled_by_another_request ) {
						$booking->status = 'cancelled';
					}
					if ( null === $booking || 'active' !== $booking->status ) {
						return 0;
					}
					foreach ( $data as $key => $value ) {
						$booking->{$key} = $value;
					}
					return 1;
				}
				if ( false !== strpos( (string) $sql, 'SET group_id = %d' ) ) {
					// AudienceBookingWriter::assign_group() (#3348).
					$bound          = $this->bound( (string) $sql );
					$group_id       = (int) $bound[2];
					$ids            = array_map( 'intval', array_slice( $bound, 4 ) );
					$write          = array( 'group_id' => $group_id, 'ids' => $ids );
					if ( 'space' !== $bound[3] ) {
						// The attendance scope (#3348), named when it is not the default.
						$write['scope'] = $bound[3];
					}
					$this->writes[] = array( 'group', 'wp_ffc_audience_bookings', $write );
					foreach ( $ids as $id ) {
						$this->bookings[ $id ]->group_id         = $group_id;
						$this->bookings[ $id ]->attendance_scope = $bound[3];
					}
					return count( $ids );
				}
				if ( false !== strpos( (string) $sql, 'SET series_id = %d' ) ) {
					// AudienceBookingWriter::assign_series() (#2243).
					$bound          = $this->bound( (string) $sql );
					$series_id      = (int) $bound[2];
					$ids            = array_map( 'intval', array_slice( $bound, 3 ) );
					$this->writes[] = array( 'series', 'wp_ffc_audience_bookings', array( 'series_id' => $series_id, 'ids' => $ids ) );
					foreach ( $ids as $id ) {
						$this->bookings[ $id ]->series_id = $series_id;
					}
					return count( $ids );
				}
				return $this->unknown( 'query', (string) $sql );
			}
		);
		$this->wpdb->shouldReceive( 'insert' )->andReturnUsing(
			function ( $table, $data ) {
				$this->writes[] = array( 'insert', $table, $data );
				if ( 'wp_ffc_audience_bookings' === $table && ( $this->refuse_booking_insert || ( null !== $this->refuse_booking_insert_after && $this->refuse_booking_insert_after-- <= 0 ) ) ) {
					return false;
				}
				if ( 'wp_ffc_audience_bookings' === $table ) {
					$id                    = $this->next_booking_id++;
					$this->bookings[ $id ] = (object) ( array( 'id' => $id ) + $data );
					$this->wpdb->insert_id = $id;
					return 1;
				}
				if ( in_array( $table, array( 'wp_ffc_audience_booking_audiences', 'wp_ffc_audience_booking_users', 'wp_ffc_rate_limits' ), true ) ) {
					return 1;
				}
				return $this->unknown( 'insert', (string) $table );
			}
		);
		$this->wpdb->shouldReceive( 'update' )->andReturnUsing(
			function ( $table, $data, $where ) {
				$this->writes[] = array( 'update', $table, array( 'where' => $where, 'data' => $data ) );
				$id             = (int) ( $where['id'] ?? 0 );
				if ( 'wp_ffc_audience_bookings' === $table && $this->refuse_booking_update ) {
					return false;
				}
				if ( 'wp_ffc_audience_bookings' === $table && isset( $this->bookings[ $id ] ) ) {
					foreach ( $data as $key => $value ) {
						$this->bookings[ $id ]->{$key} = $value;
					}
					return 1;
				}
				return $this->unknown( 'update', (string) $table );
			}
		);

		$this->had_wpdb    = array_key_exists( 'wpdb', $GLOBALS );
		$this->wpdb_backup = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']   = $this->wpdb;
	}

	/**
	 * Record a query the double does not know and stop the code that ran it.
	 *
	 * @return never
	 */
	private function unknown( string $method, string $sql ) {
		$this->unexpected[] = $method . '(): ' . $sql;
		throw new \LogicException( 'Unexpected ' . $method . '(): ' . $sql );
	}

	/**
	 * The prepare() argument list behind a prepared query string.
	 *
	 * @return array<int, mixed>
	 */
	private function bound( string $sql ): array {
		if ( preg_match( '/^Q(\d+):/', $sql, $match ) ) {
			return $this->prepared[ (int) $match[1] ] ?? array();
		}
		return array( $sql );
	}

	/**
	 * How many reads ran a query containing $needle.
	 */
	private function ranWith( string $needle ): int {
		return count( array_filter( $this->ran, static fn( string $sql ): bool => false !== strpos( $sql, $needle ) ) );
	}

	/**
	 * Every prepare() call whose SQL contains $needle.
	 *
	 * @return list<array<int, mixed>>
	 */
	private function preparedWith( string $needle ): array {
		return array_values( array_filter( $this->prepared, static fn( array $call ): bool => false !== strpos( (string) $call[0], $needle ) ) );
	}

	/**
	 * The `WHERE column op %x` conditions of a query, paired with their bound values.
	 *
	 * @param array<int, mixed> $bound The prepare() argument list.
	 * @return list<array{0: string, 1: string, 2: mixed}>
	 */
	private function conditions( array $bound ): array {
		$sql = (string) $bound[0];
		preg_match_all( '/(COALESCE\(b\.end_date, b\.booking_date\)|[a-z_.]+) (=|>=|<=|IN) (%[sd]|\((?:%d(?:, )?)+\))/', $sql, $found, PREG_SET_ORDER );
		$index = 1 + substr_count( $sql, '%i' );
		$out   = array();
		foreach ( $found as $condition ) {
			if ( 'IN' === $condition[2] ) {
				$count  = substr_count( $condition[3], '%d' );
				$out[]  = array( $condition[1], 'IN', array_slice( $bound, $index, $count ) );
				$index += $count;
				continue;
			}
			$out[] = array( $condition[1], $condition[2], $bound[ $index++ ] ?? null );
		}
		return $out;
	}

	/**
	 * Whether a row satisfies the conditions of a query.
	 *
	 * @param list<array{0: string, 1: string, 2: mixed}> $conditions From conditions().
	 */
	private function row_matches( object $row, array $conditions ): bool {
		foreach ( $conditions as list( $field, $op, $value ) ) {
			if ( 0 === strpos( $field, 'COALESCE' ) ) {
				$actual = (string) ( ( $row->end_date ?? '' ) ?: $row->booking_date );
			} else {
				$column = substr( (string) strrchr( '.' . $field, '.' ), 1 );
				$actual = (string) ( $row->{$column} ?? '' );
			}
			if ( 'IN' === $op ) {
				if ( ! in_array( (int) $actual, array_map( 'intval', (array) $value ), true ) ) {
					return false;
				}
				continue;
			}
			$ok = '=' === $op ? $actual === (string) $value : ( '>=' === $op ? $actual >= (string) $value : $actual <= (string) $value );
			if ( ! $ok ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * A booking row as the readers' INNER JOIN on the environment returns it.
	 */
	private function joined( object $booking ): ?object {
		$environment = $this->environments[ (int) $booking->environment_id ] ?? null;
		if ( null === $environment ) {
			return null;
		}
		$row                   = clone $booking;
		$row->environment_name = $environment->name;
		$row->schedule_id      = $environment->schedule_id;
		return $row;
	}

	/**
	 * The active bookings of an environment that occupy a day.
	 *
	 * @return list<object>
	 */
	private function occupying( int $environment_id, string $date ): array {
		$rows = array();
		foreach ( $this->bookings as $booking ) {
			$last    = (string) ( ( $booking->end_date ?? '' ) ?: $booking->booking_date );
			$skipped = json_decode( (string) ( $booking->skipped_dates ?? '' ), true );
			if ( (int) $booking->environment_id === $environment_id
				&& 'active' === $booking->status
				&& $booking->booking_date <= $date && $last >= $date
				&& ! in_array( $date, is_array( $skipped ) ? $skipped : array(), true ) ) {
				$rows[] = clone $booking;
			}
		}
		return $rows;
	}

	private function read_row( string $sql ) {
		$this->ran[] = $sql;
		$bound       = $this->bound( $sql );
		if ( false !== strpos( $sql, 'SELECT * FROM %i WHERE id = %d' ) ) {
			$by_table = array(
				'wp_ffc_audience_schedules'    => $this->schedules,
				'wp_ffc_audience_environments' => $this->environments,
				'wp_ffc_audiences'             => $this->audiences,
			);
			if ( isset( $by_table[ $bound[1] ] ) ) {
				$row = $by_table[ $bound[1] ][ (int) $bound[2] ] ?? null;
				return null === $row ? null : clone $row;
			}
		}
		if ( false !== strpos( $sql, 'WHERE schedule_id = %d AND user_id = %d' ) ) {
			foreach ( $this->permissions as $permission ) {
				if ( (int) $permission->schedule_id === (int) $bound[2] && (int) $permission->user_id === (int) $bound[3] ) {
					return clone $permission;
				}
			}
			return null;
		}
		if ( false !== strpos( $sql, 'SELECT id,count FROM %i WHERE type=%s' ) ) {
			// The month read's day counter (#2243): no row yet.
			return null;
		}
		if ( false !== strpos( $sql, 'WHERE b.id = %d' ) ) {
			$booking = $this->bookings[ (int) $bound[3] ] ?? null;
			return null === $booking ? null : $this->joined( $booking );
		}
		return $this->unknown( 'get_row', $sql );
	}

	private function read_var( string $sql ) {
		$this->ran[] = $sql;
		$bound       = $this->bound( $sql );
		if ( false !== strpos( $sql, "WHERE id = %d AND status = 'active' FOR UPDATE" ) ) {
			// AudienceBookingWriter::move() locks the row it moves (#2243).
			$booking = $this->bookings[ (int) $bound[2] ] ?? null;
			if ( null !== $booking && $this->cancelled_by_another_request ) {
				$booking->status = 'cancelled';
			}
			return null !== $booking && 'active' === $booking->status ? (string) $booking->id : null;
		}
		if ( false !== strpos( $sql, 'WHERE schedule_id = %d AND holiday_date = %s' ) ) {
			$count = 0;
			foreach ( $this->holidays as $holiday ) {
				if ( (int) $holiday->schedule_id === (int) $bound[2] && $holiday->holiday_date === $bound[3] ) {
					++$count;
				}
			}
			return (string) $count;
		}
		return $this->unknown( 'get_var', $sql );
	}

	private function read_results( string $sql ) {
		$this->ran[] = $sql;
		$bound       = $this->bound( $sql );
		if ( false !== strpos( $sql, 'SELECT DISTINCT s.*' ) ) {
			// AudienceScheduleRepository::get_by_user_access().
			$rows = array();
			foreach ( $this->schedules as $schedule ) {
				$permitted = false;
				foreach ( $this->permissions as $permission ) {
					$permitted = $permitted || ( (int) $permission->schedule_id === (int) $schedule->id && (int) $permission->user_id === (int) $bound[3] );
				}
				if ( 'active' === $schedule->status && ( 'public' === $schedule->visibility || $permitted ) ) {
					$rows[] = clone $schedule;
				}
			}
			usort( $rows, static fn( $a, $b ) => strcmp( $a->name, $b->name ) );
			return $rows;
		}
		if ( false !== strpos( $sql, "WHERE b.group_id = %d AND b.status = 'active'" ) || false !== strpos( $sql, 'WHERE b.group_id IN (' ) ) {
			// AudienceBookingReader::get_group() and get_groups() (#3348): the
			// active spaces of an event, first booking first.
			$groups = array_map( 'intval', array_slice( $bound, 3 ) );
			$rows   = array();
			foreach ( $this->bookings as $booking ) {
				if ( 'active' === $booking->status && in_array( (int) ( $booking->group_id ?? 0 ), $groups, true ) ) {
					$rows[] = (object) array(
						'id'               => (string) $booking->id,
						'group_id'         => (string) $booking->group_id,
						'environment_id'   => (string) $booking->environment_id,
						'booking_date'     => $booking->booking_date,
						'environment_name' => $this->environments[ (int) $booking->environment_id ]->name ?? '',
					);
				}
			}
			usort( $rows, static fn( $a, $b ) => (int) $a->id <=> (int) $b->id );
			return $rows;
		}
		if ( false !== strpos( $sql, "WHERE series_id = %d AND status = 'active'" ) ) {
			// AudienceBookingReader::get_series() (#2243): first date first.
			$rows = array_values( array_filter( $this->bookings, static fn( $b ) => (int) ( $b->series_id ?? 0 ) === (int) $bound[2] && 'active' === $b->status ) );
			usort( $rows, static fn( $a, $b ) => strcmp( $a->booking_date, $b->booking_date ) ?: (int) $a->id <=> (int) $b->id );
			return array_map( static fn( $b ) => clone $b, $rows );
		}
		if ( false !== strpos( $sql, 'SELECT b.*, e.name as environment_name' ) ) {
			// AudienceBookingReader::get_all(). The audience filter (#3350)
			// binds its table, then its ids, where it stands in the query.
			$for = null;
			if ( preg_match( '/ AND EXISTS \(SELECT 1 FROM %i ba WHERE ba\.booking_id = b\.id AND ba\.audience_id IN \(((?:%d(?:, )?)+)\)\)/', (string) $bound[0], $match, PREG_OFFSET_CAPTURE ) ) {
				$count    = substr_count( $match[1][0], '%d' );
				$at       = 1 + preg_match_all( '/%[sdi]/', substr( (string) $bound[0], 0, $match[0][1] ) );
				$for      = array_map( 'intval', array_slice( $bound, $at + 1, $count ) );
				$bound[0] = str_replace( $match[0][0], '', (string) $bound[0] );
				array_splice( $bound, $at, $count + 1 );
			}
			$rows = array();
			foreach ( $this->bookings as $booking ) {
				$row = $this->joined( $booking );
				if ( null !== $row && $this->row_matches( $row, $this->conditions( $bound ) )
					&& ( null === $for || array() !== array_intersect( $this->booking_audience_ids[ (int) $booking->id ] ?? array(), $for ) ) ) {
					$rows[] = $row;
				}
			}
			return $rows;
		}
		if ( false !== strpos( $sql, 'SELECT * FROM %i WHERE parent_id = %d' ) ) {
			// AudienceReader::get_children().
			return array_values( array_filter( $this->audiences, static fn( $a ) => (int) ( $a->parent_id ?? 0 ) === (int) $bound[2] ) );
		}
		if ( false !== strpos( $sql, 'WHERE m.user_id = %d' ) ) {
			// AudienceReader::get_user_audiences(): the user's own audiences.
			$rows = array();
			foreach ( $this->members[ (int) $bound[3] ] ?? array() as $audience_id ) {
				if ( isset( $this->audiences[ $audience_id ] ) ) {
					$rows[] = clone $this->audiences[ $audience_id ];
				}
			}
			return $rows;
		}
		if ( false !== strpos( $sql, 'WHERE ba.booking_id IN (' ) ) {
			// AudienceBookingReader::get_audiences_for_bookings(): none stored.
			return array();
		}
		if ( false !== strpos( $sql, 'WHERE ba.booking_id = %d' ) ) {
			// No booking here names an audience row of its own.
			return array();
		}
		if ( false !== strpos( $sql, 'FOR UPDATE' ) || false !== strpos( $sql, 'WHERE environment_id = %d' ) ) {
			// The writer's locking read and AudienceBookingReader::get_conflicts():
			// every active row of the environment that occupies the day, less
			// the booking being moved when the read names it (#2243).
			$rows = $this->occupying( (int) $bound[2], (string) $bound[3] );
			if ( preg_match( '/(Q\d+):AND id != %d/', $sql, $excluded ) ) {
				$skip = (int) ( $this->bound( $excluded[1] . ':' )[1] ?? 0 );
				$rows = array_values( array_filter( $rows, static fn( $row ) => (int) $row->id !== $skip ) );
			}
			return $rows;
		}
		if ( false !== strpos( $sql, 'SELECT DISTINCT b.*' ) ) {
			// Member conflicts: the stored bookings the test says clash.
			return array_values( array_map( fn( int $id ) => clone $this->bookings[ $id ], array_keys( $this->member_clashes ) ) );
		}
		if ( false !== strpos( $sql, 'a.name AS audience_name' ) ) {
			// Same-day audience bookings: none stored.
			return array();
		}
		if ( 0 === strpos( preg_replace( '/^Q\d+:/', '', $sql ), 'SELECT * FROM %i' ) ) {
			$by_table = array(
				'wp_ffc_audience_schedules'    => $this->schedules,
				'wp_ffc_audience_environments' => $this->environments,
				'wp_ffc_audience_holidays'     => $this->holidays,
				// AudienceReader::get_children(): no audience here has children.
				'wp_ffc_audiences'             => array(),
			);
			if ( isset( $by_table[ $bound[1] ] ) ) {
				$conditions = $this->conditions( $bound );
				$rows       = array();
				foreach ( $by_table[ $bound[1] ] as $row ) {
					if ( $this->row_matches( $row, $conditions ) ) {
						$rows[] = clone $row;
					}
				}
				return $rows;
			}
		}
		return $this->unknown( 'get_results', $sql );
	}

	private function read_col( string $sql ) {
		$this->ran[] = $sql;
		if ( false !== strpos( $sql, 'SELECT user_id FROM %i WHERE booking_id = %d' ) ) {
			$bound = $this->bound( $sql );
			return array_map( 'strval', $this->member_clashes[ (int) $bound[2] ] ?? array() );
		}
		if ( false !== strpos( $sql, 'SELECT DISTINCT user_id FROM %i WHERE audience_id IN' ) ) {
			// AudienceReader::get_members(): the members a test names, or none.
			return array_map( 'strval', $this->audience_members );
		}
		return $this->unknown( 'get_col', $sql );
	}

	/**
	 * Give a user a permission row on a schedule.
	 *
	 * @param array<string, int> $flags can_book, can_cancel_others, can_override_conflicts.
	 */
	private function permit( int $schedule_id, int $user_id, array $flags = array() ): void {
		$this->permissions[] = (object) array_merge(
			array(
				'schedule_id'            => $schedule_id,
				'user_id'                => $user_id,
				'can_book'               => 1,
				'can_cancel_others'      => 0,
				'can_override_conflicts' => 0,
			),
			$flags
		);
	}

	/**
	 * Store an environment.
	 *
	 * @param array<string, mixed>|null $hours Working hours, or null for none.
	 */
	private function environment( int $id, int $schedule_id, ?array $hours = null, string $name = 'Room' ): void {
		$this->environments[ $id ] = (object) array(
			'id'            => $id,
			'schedule_id'   => $schedule_id,
			'name'          => $name,
			'status'        => 'active',
			'working_hours' => null === $hours ? null : json_encode( $hours ),
		);
	}

	/**
	 * Store a booking.
	 *
	 * @param array<string, mixed> $extra Other columns.
	 */
	private function booking( int $id, int $environment_id, string $date, string $start, string $end, array $extra = array() ): void {
		$this->bookings[ $id ] = (object) array_merge(
			array(
				'id'             => $id,
				'environment_id' => $environment_id,
				'booking_date'   => $date,
				'end_date'       => null,
				'time_mode'      => null,
				'skipped_dates'  => null,
				'start_time'     => $start,
				'end_time'       => $end,
				'is_all_day'     => 0,
				'booking_type'   => 'audience',
				'description'    => 'A stored booking',
				'status'         => 'active',
				'created_by'     => 7,
			),
			$extra
		);
	}

	/**
	 * The writes of one kind to one table, as their data.
	 *
	 * @return list<mixed>
	 */
	private function written( string $kind, string $table ): array {
		$out = array();
		foreach ( $this->writes as list( $k, $t, $data ) ) {
			if ( $k === $kind && $t === $table ) {
				$out[] = $data;
			}
		}
		return $out;
	}

	/**
	 * Helper: create a mock WP_REST_Request with given params.
	 */
	private function make_request( array $params = [] ): object {
		$request = Mockery::mock( 'WP_REST_Request' );
		$request->shouldReceive( 'get_param' )->andReturnUsing( function( $key ) use ( $params ) {
			return $params[ $key ] ?? null;
		});
		return $request;
	}

	// ------------------------------------------------------------------
	// Route registration
	// ------------------------------------------------------------------

	public function test_register_routes_creates_five_endpoints(): void {
		$ctrl = new AudienceRestController();
		$ctrl->register_routes();

		$this->assertCount( 5, $this->registered_routes );
	}

	public function test_bookings_get_route_registered(): void {
		$ctrl = new AudienceRestController();
		$ctrl->register_routes();

		$route = $this->registered_routes[0];
		$this->assertSame( '/audience/bookings', $route['route'] );
		$this->assertSame( array( $ctrl, 'check_read_permission' ), $route['args']['permission_callback'] );
	}

	public function test_bookings_post_route_registered(): void {
		$ctrl = new AudienceRestController();
		$ctrl->register_routes();

		$route = $this->registered_routes[1];
		$this->assertSame( '/audience/bookings', $route['route'] );
		$this->assertSame( array( $ctrl, 'check_write_permission' ), $route['args']['permission_callback'] );
	}

	public function test_bookings_delete_route_registered(): void {
		$ctrl = new AudienceRestController();
		$ctrl->register_routes();

		$route = $this->registered_routes[2];
		$this->assertStringContainsString( 'bookings', $route['route'] );
		$this->assertSame( array( $ctrl, 'check_cancel_permission' ), $route['args']['permission_callback'] );
	}

	public function test_bookings_edit_route_takes_the_cancel_permission(): void {
		$ctrl = new AudienceRestController();
		$ctrl->register_routes();

		$route = $this->registered_routes[3];
		$this->assertSame( '/audience/bookings/(?P<id>\d+)', $route['route'] );
		$this->assertSame( array( $ctrl, 'update_booking' ), $route['args']['callback'] );
		$this->assertSame( array( $ctrl, 'check_cancel_permission' ), $route['args']['permission_callback'], 'Who may edit is who may cancel.' );
	}

	public function test_conflicts_route_registered(): void {
		$ctrl = new AudienceRestController();
		$ctrl->register_routes();

		$route = $this->registered_routes[4];
		$this->assertSame( '/audience/conflicts', $route['route'] );
		$this->assertSame( array( $ctrl, 'check_conflicts_permission' ), $route['args']['permission_callback'] );
	}

	public function test_conflicts_permission_refuses_an_anonymous_caller(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		$this->assertFalse( ( new AudienceRestController() )->check_conflicts_permission() );
	}

	/**
	 * The probe asks what booking asks (#2691): a logged-in account that may
	 * not book cannot learn who is booked on a day.
	 */
	public function test_conflicts_permission_asks_what_booking_asks(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		$this->assertFalse( ( new AudienceRestController() )->check_conflicts_permission(), 'A logged-in account that may not book is refused.' );

		$this->caps[] = 'ffc_view_own_audience_bookings';
		$this->assertTrue( ( new AudienceRestController() )->check_conflicts_permission() );
	}

	// ------------------------------------------------------------------
	// check_read_permission
	// ------------------------------------------------------------------

	public function test_check_read_permission_always_returns_true(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( false );

		$ctrl = new AudienceRestController();
		$this->assertTrue( $ctrl->check_read_permission() );
	}

	public function test_check_read_permission_returns_true_when_logged_in(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );

		$ctrl = new AudienceRestController();
		$this->assertTrue( $ctrl->check_read_permission() );
	}

	// ------------------------------------------------------------------
	// check_write_permission
	// ------------------------------------------------------------------

	public function test_check_write_permission_returns_false_when_not_logged_in(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( false );

		$ctrl = new AudienceRestController();
		$this->assertFalse( $ctrl->check_write_permission() );
	}

	public function test_check_write_permission_returns_true_when_bypass(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		$this->caps = array( 'ffc_bypass_audiences' );

		$ctrl = new AudienceRestController();
		$this->assertTrue( $ctrl->check_write_permission() );
	}

	public function test_check_write_permission_returns_true_when_has_capability(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		// The booking capability, without the audience bypass.
		$this->caps = array( 'ffc_view_own_audience_bookings' );

		$ctrl = new AudienceRestController();
		$this->assertTrue( $ctrl->check_write_permission() );
	}

	// ------------------------------------------------------------------
	// check_cancel_permission
	// ------------------------------------------------------------------

	public function test_check_cancel_permission_returns_false_when_not_logged_in(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( false );

		$ctrl    = new AudienceRestController();
		$request = $this->make_request( array( 'id' => 1 ) );
		$this->assertFalse( $ctrl->check_cancel_permission( $request ) );
	}

	public function test_check_cancel_permission_returns_true_when_bypass_on_the_calendar(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 99 );
		$this->caps = array( 'ffc_bypass_audiences' );
		$this->environment( 10, 20 );
		$this->booking( 1, 10, '2026-04-01', '09:00', '10:00', array( 'created_by' => 5 ) );

		$ctrl    = new AudienceRestController();
		$request = $this->make_request( array( 'id' => 1 ) );
		$this->assertTrue( $ctrl->check_cancel_permission( $request ) );
	}

	public function test_check_cancel_permission_ignores_the_bypass_where_the_calendar_turns_it_off(): void {
		// As creating does (#2243): with the switch off, a bypass holder needs
		// the cancel-others permission like anyone else.
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 99 );
		$this->caps                         = array( 'ffc_bypass_audiences' );
		$this->schedules[20]->admin_bypass = '0';
		$this->environment( 10, 20 );
		$this->booking( 1, 10, '2026-04-01', '09:00', '10:00', array( 'created_by' => 5 ) );

		$ctrl    = new AudienceRestController();
		$request = $this->make_request( array( 'id' => 1 ) );
		$this->assertFalse( $ctrl->check_cancel_permission( $request ) );

		$this->permit( 20, 99, array( 'can_cancel_others' => 1 ) );
		$this->assertTrue( $ctrl->check_cancel_permission( $request ), 'The permission row still lets them.' );
	}

	public function test_check_cancel_permission_returns_true_when_creator(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 5 );

		$this->environment( 10, 20 );
		$this->booking( 1, 10, '2026-04-01', '09:00', '10:00', array( 'created_by' => 5 ) );

		$ctrl    = new AudienceRestController();
		$request = $this->make_request( array( 'id' => 1 ) );
		$this->assertTrue( $ctrl->check_cancel_permission( $request ) );
	}

	public function test_check_cancel_permission_returns_false_for_other_user(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 99 );

		$this->environment( 10, 20 );
		$this->booking( 1, 10, '2026-04-01', '09:00', '10:00', array( 'created_by' => 5 ) );

		$ctrl    = new AudienceRestController();
		$request = $this->make_request( array( 'id' => 1 ) );
		$this->assertFalse( $ctrl->check_cancel_permission( $request ) );

		// The cancel-others permission was asked of the booking's schedule, for this user.
		$asked = $this->preparedWith( 'WHERE schedule_id = %d AND user_id = %d' );
		$this->assertCount( 1, $asked );
		$this->assertSame( array( 'wp_ffc_audience_schedule_permissions', 20, 99 ), array_slice( $asked[0], 1 ) );
	}

	// ------------------------------------------------------------------
	// get_bookings()
	// ------------------------------------------------------------------

	public function test_get_bookings_returns_formatted_bookings_with_holidays(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		// User 5 holds a permission on schedule 20 (the booking's owning schedule).

		$this->environment( 10, 20, null, 'Room A' );
		$this->booking(
			1,
			10,
			'2026-04-01',
			'09:00',
			'10:00',
			array(
				'description' => 'Team meeting',
				'created_by'  => 5,
			)
		);

		$ctrl    = new AudienceRestController();
		$request = $this->make_request( array(
			'start_date'     => '2026-04-01',
			'end_date'       => '2026-04-30',
			'schedule_id'    => null,
			'environment_id' => null,
		));

		$result = $ctrl->get_bookings( $request );

		$this->assertInstanceOf( \WP_REST_Response::class, $result );
		$this->assertSame( 200, $result->get_status() );

		$data = $result->get_data();
		$this->assertTrue( $data['success'] );
		$this->assertCount( 1, $data['bookings'] );
		$this->assertSame( 1, $data['bookings'][0]['id'] );
		$this->assertSame( 'Room A', $data['bookings'][0]['environment_name'] );
		$this->assertSame( 1, $this->ranWith( 'SELECT b.*, e.name as environment_name' ), 'The bookings are read once.' );
		$this->assertSame( 0, $this->ranWith( 'WHERE b.group_id IN (' ), 'no event, no read of its spaces' );
	}

	public function test_the_public_day_also_names_the_spaces_of_an_event(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		$this->schedules[20]->visibility = 'public';
		$this->event_bookings();
		$request = $this->make_request(
			array(
				'start_date'     => '2026-04-01',
				'end_date'       => '2026-04-30',
				'schedule_id'    => null,
				'environment_id' => null,
			)
		);

		$bookings = ( new AudienceRestController() )->get_bookings( $request )->get_data()['bookings'];

		$this->assertSame( array( 'Room A', 'Room B', 'Room C' ), array_column( $bookings[0]['group_spaces'], 'environment_name' ) );
	}

	// The audience filter (#3350): an audience and every one under it; a
	// booking for named people is for no audience.
	public function test_get_bookings_keeps_an_audience_and_its_sub_audiences(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		$this->schedules[20]->visibility = 'public';
		$this->environment( 10, 20 );
		foreach ( array( 1 => null, 2 => 1, 3 => 2, 4 => null ) as $id => $parent ) {
			$this->audiences[ $id ] = (object) array( 'id' => (string) $id, 'name' => 'A' . $id, 'color' => '#000000', 'parent_id' => $parent, 'status' => 'active' );
		}
		foreach ( array( 11 => array( 1 ), 12 => array( 3 ), 13 => array( 4 ), 14 => array() ) as $booking_id => $audience_ids ) {
			$this->booking( $booking_id, 10, '2026-04-01', '09:00', '10:00', array( 'booking_type' => array() === $audience_ids ? 'individual' : 'audience' ) );
			$this->booking_audience_ids[ $booking_id ] = $audience_ids;
		}
		$read = function ( array $params ): array {
			$request = $this->make_request(
				$params + array(
					'start_date'     => '2026-04-01',
					'end_date'       => '2026-04-30',
					'schedule_id'    => null,
					'environment_id' => null,
				)
			);
			return array_column( ( new AudienceRestController() )->get_bookings( $request )->get_data()['bookings'], 'id' );
		};

		$this->assertSame( array( 11, 12 ), $read( array( 'audience_id' => 1 ) ), 'the audience and its grandchild, not another audience nor named people' );
		$this->assertSame( array( 12 ), $read( array( 'audience_id' => 2 ) ), 'a sub-audience keeps its own sub-audiences, not its parent' );
		$this->assertSame( array( 11, 12, 13, 14 ), $read( array( 'audience_id' => 0 ) ), 'no audience, every booking' );
		$this->assertSame( array( 11, 12, 13, 14 ), $read( array() ) );
	}

	public function test_get_bookings_offers_cancel_through_the_bypass_only_where_the_calendar_allows_it(): void {
		// The list's Cancel follows the same rule as the cancel route (#2243).
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 99 );
		$this->caps = array( 'ffc_bypass_audiences' );
		$this->environment( 10, 20 );
		$this->booking( 1, 10, '2026-04-01', '09:00', '10:00', array( 'created_by' => 5 ) );
		$request = $this->make_request(
			array(
				'start_date'     => '2026-04-01',
				'end_date'       => '2026-04-30',
				'schedule_id'    => null,
				'environment_id' => null,
			)
		);

		$this->assertTrue( ( new AudienceRestController() )->get_bookings( $request )->get_data()['bookings'][0]['can_cancel'] );

		$this->schedules[20]->admin_bypass = '0';
		$this->assertFalse( ( new AudienceRestController() )->get_bookings( $request )->get_data()['bookings'][0]['can_cancel'] );
	}

	public function test_get_bookings_offers_cancel_to_a_holder_of_the_cancel_others_permission(): void {
		// The list follows the cancel route, which accepts that permission (#2691).
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 99 );
		$this->schedules[20]->visibility = 'public';
		$this->environment( 10, 20 );
		$this->booking( 1, 10, '2026-04-01', '09:00', '10:00', array( 'created_by' => 5 ) );
		$request = $this->make_request(
			array(
				'start_date'     => '2026-04-01',
				'end_date'       => '2026-04-30',
				'schedule_id'    => null,
				'environment_id' => null,
			)
		);

		$this->assertFalse( ( new AudienceRestController() )->get_bookings( $request )->get_data()['bookings'][0]['can_cancel'], 'Someone else\'s booking, no permission.' );

		$this->permit( 20, 99, array( 'can_cancel_others' => 1 ) );
		$this->assertTrue( ( new AudienceRestController() )->get_bookings( $request )->get_data()['bookings'][0]['can_cancel'] );
	}

	public function test_get_bookings_filters_out_bookings_from_unreadable_schedules(): void {
		// Anonymous caller: only active public schedules are readable.
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		// Public schedule set = {20}; schedule 99 is private and must not leak.
		$this->schedules[20]->visibility = 'public';
		$this->schedules[99]             = (object) array(
			'id'         => 99,
			'name'       => 'Private',
			'status'     => 'active',
			'visibility' => 'private',
		);

		$this->environment( 10, 20, null, 'Public Room' );
		$this->environment( 11, 99, null, 'Private Room' );
		$this->booking( 1, 10, '2026-04-01', '09:00', '10:00', array( 'description' => 'Public' ) );
		$this->booking( 2, 11, '2026-04-02', '11:00', '12:00', array( 'description' => 'Secret', 'created_by' => 8 ) );

		$ctrl    = new AudienceRestController();
		$request = $this->make_request( array(
			'start_date'     => '2026-04-01',
			'end_date'       => '2026-04-30',
			'schedule_id'    => null,
			'environment_id' => null,
		));

		$data = $ctrl->get_bookings( $request )->get_data();

		$this->assertCount( 1, $data['bookings'], 'Private-schedule booking must be filtered out' );
		$this->assertSame( 1, $data['bookings'][0]['id'] );
		$this->assertSame( 1, $this->ranWith( 'SELECT b.*, e.name as environment_name' ), 'The bookings are read once.' );
	}

	public function test_get_bookings_unrestricted_for_bypass_user(): void {
		// Bypass users read everything: readable_schedule_ids() returns null,
		// so no visibility filtering is applied (private schedule included).
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		$this->caps          = array( 'ffc_bypass_audiences' );
		$this->schedules[99] = (object) array(
			'id'         => 99,
			'name'       => 'Private',
			'status'     => 'active',
			'visibility' => 'private',
		);

		$this->environment( 11, 99, null, 'Private Room' );
		$this->booking( 2, 11, '2026-04-02', '11:00', '12:00', array( 'description' => 'Secret', 'created_by' => 8 ) );

		$ctrl    = new AudienceRestController();
		$request = $this->make_request( array(
			'start_date'     => '2026-04-01',
			'end_date'       => '2026-04-30',
			'schedule_id'    => null,
			'environment_id' => null,
		));

		$data = $ctrl->get_bookings( $request )->get_data();

		$this->assertCount( 1, $data['bookings'] );
		$this->assertSame( 2, $data['bookings'][0]['id'] );
		$this->assertTrue( $data['bookings'][0]['can_cancel'], 'A bypass holder may cancel any booking.' );
	}

	public function test_get_bookings_reads_only_the_calendars_a_page_lists(): void {
		// A page listing calendars 20 and 30 (#3388) reads only those, and
		// still only those the caller may read.
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		$this->schedules[20]->visibility = 'public';
		foreach ( array( 30 => 'public', 40 => 'public', 99 => 'private' ) as $id => $visibility ) {
			$this->schedules[ $id ] = (object) array(
				'id'         => $id,
				'name'       => 'Calendar ' . $id,
				'status'     => 'active',
				'visibility' => $visibility,
			);
		}
		foreach ( array( 10 => 20, 11 => 30, 12 => 40, 13 => 99 ) as $environment => $schedule ) {
			$this->environment( $environment, $schedule, null, 'Room ' . $environment );
			$this->booking( $environment, $environment, '2026-04-01', '09:00', '10:00' );
		}

		$ctrl  = new AudienceRestController();
		$read  = function ( $list ) use ( $ctrl ): array {
			$request = $this->make_request( array(
				'start_date'     => '2026-04-01',
				'end_date'       => '2026-04-30',
				'schedule_id'    => null,
				'schedule_ids'   => $list,
				'environment_id' => null,
			));
			$ids = array_column( $ctrl->get_bookings( $request )->get_data()['bookings'], 'id' );
			sort( $ids );
			return $ids;
		};

		$this->assertSame( array( 10, 11 ), $read( '20,30' ) );
		$this->assertSame( array( 10 ), $read( '20,99' ), 'a listed calendar the caller may not read stays out' );
		$this->assertSame( array( 10, 11, 12 ), $read( null ), 'no list reads every readable calendar' );
	}

	public function test_check_conflicts_refuses_an_environment_on_an_unreadable_schedule(): void {
		// A caller probing an environment whose schedule (99) they may not
		// read is refused, exactly as for an environment that does not exist
		// (#1861) — no leak of times/descriptions.
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		$this->schedules[20]->visibility = 'public';
		$this->schedules[99]             = (object) array(
			'id'         => 99,
			'name'       => 'Private',
			'status'     => 'active',
			'visibility' => 'private',
		);

		$this->environment( 11, 99 );
		// A real environment conflict exists on the private schedule.
		$this->booking( 5, 11, '2026-04-01', '09:00', '10:00' );

		$ctrl    = new AudienceRestController();
		$request = $this->make_request( array(
			'environment_id' => 11,
			'booking_date'   => '2026-04-01',
			'start_time'     => '09:00',
			'end_time'       => '10:00',
			'audience_ids'   => array(),
			'user_ids'       => array(),
		));

		$result = $ctrl->check_conflicts( $request );

		$this->assertSame( 404, $result->get_status() );
		$this->assertFalse( $result->get_data()['success'] );
		$this->assertArrayNotHasKey( 'conflicts', $result->get_data() );
		$this->assertSame( 0, $this->ranWith( 'WHERE environment_id = %d' ), 'The conflict query never runs.' );
	}

	public function test_check_conflicts_refuses_a_missing_environment(): void {
		// Naming people takes the right to book them by name (#2691).
		$this->caps[] = 'ffc_manage_audiences';
		// The caller belongs to the audience it names (#2691).
		$this->members[3] = array( 1 );
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 3 );

		$result = ( new AudienceRestController() )->check_conflicts(
			$this->make_request(
				array(
					'environment_id' => 404,
					'booking_date'   => '2026-04-01',
					'start_time'     => '09:00',
					'end_time'       => '10:00',
					'audience_ids'   => array( 1 ),
					'user_ids'       => array( 2 ),
				)
			)
		);

		$this->assertSame( 404, $result->get_status() );
		$this->assertSame( 0, $this->ranWith( 'WHERE environment_id = %d' ), 'No environment conflict query runs.' );
		$this->assertSame( 0, $this->ranWith( 'SELECT DISTINCT b.*' ), 'No member conflict query runs.' );
	}

	public function test_check_conflicts_scopes_the_cross_schedule_queries_to_readable_schedules(): void {
		// Naming people takes the right to book them by name (#2691).
		$this->caps[] = 'ffc_manage_audiences';
		// The caller belongs to the audience it names (#2691).
		$this->members[3] = array( 1 );
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 3 );
		// User 3 reads schedule 20 through a permission and schedule 21 because it is public.
		$this->permit( 20, 3 );
		$this->schedules[21] = (object) array(
			'id'         => 21,
			'name'       => 'Other',
			'status'     => 'active',
			'visibility' => 'public',
		);
		$this->environment( 11, 20 );

		$result = ( new AudienceRestController() )->check_conflicts(
			$this->make_request(
				array(
					'environment_id' => 11,
					'booking_date'   => '2026-04-01',
					'start_time'     => '09:00',
					'end_time'       => '10:00',
					'audience_ids'   => array( 1 ),
					'user_ids'       => array( 2 ),
				)
			)
		);

		$this->assertSame( 200, $result->get_status() );

		$same_day = $this->preparedWith( 'a.name AS audience_name' );
		$this->assertCount( 1, $same_day, 'The same-day audience query runs once.' );
		$this->assertStringContainsString( 'AND env.schedule_id IN (%d,%d)', $same_day[0][0] );
		$this->assertStringNotContainsString( 'AND env.schedule_id = %d', $same_day[0][0], 'The schedule is not isolated.' );
		$this->assertStringNotContainsString( 'b.id != %d', $same_day[0][0], 'No booking is excluded.' );
		$this->assertSame( '2026-04-01', $same_day[0][5] );
		$this->assertSame( array( 1, 20, 21 ), array_slice( $same_day[0], -3 ), 'The audience, then the readable schedules.' );

		$members = $this->preparedWith( 'SELECT DISTINCT b.*' );
		$this->assertCount( 1, $members, 'The member conflict query runs once.' );
		$this->assertStringContainsString( 'AND env.schedule_id IN (%d,%d)', $members[0][0] );
		$this->assertStringNotContainsString( 'b.id != %d', $members[0][0], 'No booking is excluded.' );
		$this->assertSame( array( 2, 2, 20, 21 ), array_slice( $members[0], -4 ), 'The user fills both IN() clauses, then the readable schedules.' );
	}

	// ------------------------------------------------------------------
	// create_booking()
	// ------------------------------------------------------------------

	public function test_create_booking_returns_400_when_environment_not_found(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );

		$ctrl    = new AudienceRestController();
		$request = $this->make_request( array(
			'environment_id' => 999,
			'booking_date'   => '2026-04-01',
			'start_time'     => '09:00',
			'end_time'       => '10:00',
			'booking_type'   => 'audience',
			'description'    => 'A test booking description',
			'is_all_day'     => false,
			'audience_ids'   => array( 1 ),
			'user_ids'       => array(),
		));

		$result = $ctrl->create_booking( $request );

		$this->assertInstanceOf( \WP_REST_Response::class, $result );
		$this->assertSame( 400, $result->get_status() );
		$this->assertFalse( $result->get_data()['success'] );
	}

	public function test_create_booking_returns_403_when_no_permission(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		$this->permissions = array();

		$this->environment( 10, 20 );

		$ctrl    = new AudienceRestController();
		$request = $this->make_request( array(
			'environment_id' => 10,
			'booking_date'   => '2026-04-01',
			'start_time'     => '09:00',
			'end_time'       => '10:00',
			'booking_type'   => 'audience',
			'description'    => 'A test booking description',
			'is_all_day'     => false,
			'audience_ids'   => array( 1 ),
			'user_ids'       => array(),
		));

		$result = $ctrl->create_booking( $request );

		$this->assertInstanceOf( \WP_REST_Response::class, $result );
		$this->assertSame( 403, $result->get_status() );
		$asked = $this->preparedWith( 'WHERE schedule_id = %d AND user_id = %d' );
		$this->assertSame( array( 'wp_ffc_audience_schedule_permissions', 20, 5 ), array_slice( $asked[0], 1 ), 'The booking permission is asked of schedule 20 for user 5.' );
	}

	public function test_create_booking_returns_400_when_past_date(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'current_time' )->justReturn( '2026-04-01' );

		$this->environment( 10, 20 );

		$ctrl    = new AudienceRestController();
		$request = $this->make_request( array(
			'environment_id' => 10,
			'booking_date'   => '2025-01-01',
			'start_time'     => '09:00',
			'end_time'       => '10:00',
			'booking_type'   => 'audience',
			'description'    => 'A test booking description',
			'is_all_day'     => false,
			'audience_ids'   => array( 1 ),
			'user_ids'       => array(),
		));

		$result = $ctrl->create_booking( $request );

		$this->assertInstanceOf( \WP_REST_Response::class, $result );
		$this->assertSame( 400, $result->get_status() );
		$this->assertStringContainsString( 'past', $result->get_data()['message'] );
	}

	public function test_create_booking_returns_400_when_invalid_time(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'current_time' )->justReturn( '2026-03-01' );

		$this->environment( 10, 20 );

		$ctrl    = new AudienceRestController();
		$request = $this->make_request( array(
			'environment_id' => 10,
			'booking_date'   => '2026-04-01',
			'start_time'     => '14:00',
			'end_time'       => '10:00',
			'booking_type'   => 'audience',
			'description'    => 'A test booking description',
			'is_all_day'     => false,
			'audience_ids'   => array( 1 ),
			'user_ids'       => array(),
		));

		$result = $ctrl->create_booking( $request );

		$this->assertInstanceOf( \WP_REST_Response::class, $result );
		$this->assertSame( 400, $result->get_status() );
		$this->assertStringContainsString( 'End time', $result->get_data()['message'] );
	}

	/**
	 * A time that is not HH:MM never reaches the text comparison (#2691).
	 *
	 * @dataProvider malformed_times
	 */
	public function test_create_booking_refuses_a_time_that_is_not_hh_mm( string $start, string $end ): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'current_time' )->justReturn( '2026-03-01' );
		$this->environment( 10, 20 );

		$result = ( new AudienceRestController() )->create_booking(
			$this->make_request(
				array(
					'environment_id' => 10,
					'booking_date'   => '2026-04-01',
					'start_time'     => $start,
					'end_time'       => $end,
					'booking_type'   => 'audience',
					'description'    => 'A test booking description',
					'is_all_day'     => false,
					'audience_ids'   => array( 1 ),
					'user_ids'       => array(),
				)
			)
		);

		$this->assertSame( 400, $result->get_status() );
		$this->assertSame( 'Invalid time format.', $result->get_data()['message'] );
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function malformed_times(): array {
		return array(
			// "9" < "10:00" as text, so it passed the order check.
			'hour only'      => array( '9', '10:00' ),
			'hour past 23'   => array( '09:00', '25:00' ),
			'empty end'      => array( '09:00', '' ),
			'text'           => array( 'morning', 'noon' ),
		);
	}

	public function test_create_booking_returns_400_when_description_too_short(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'current_time' )->justReturn( '2026-03-01' );

		$this->environment( 10, 20 );

		$ctrl    = new AudienceRestController();
		$request = $this->make_request( array(
			'environment_id' => 10,
			'booking_date'   => '2026-04-01',
			'start_time'     => '09:00',
			'end_time'       => '10:00',
			'booking_type'   => 'audience',
			'description'    => 'Short',
			'is_all_day'     => false,
			'audience_ids'   => array( 1 ),
			'user_ids'       => array(),
		));

		$result = $ctrl->create_booking( $request );

		$this->assertInstanceOf( \WP_REST_Response::class, $result );
		$this->assertSame( 400, $result->get_status() );
		$this->assertStringContainsString( 'Description', $result->get_data()['message'] );
	}

	public function test_create_booking_returns_400_when_audience_required(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'current_time' )->justReturn( '2026-03-01' );

		$this->environment( 10, 20 );

		$ctrl    = new AudienceRestController();
		$request = $this->make_request( array(
			'environment_id' => 10,
			'booking_date'   => '2026-04-01',
			'start_time'     => '09:00',
			'end_time'       => '10:00',
			'booking_type'   => 'audience',
			'description'    => 'A sufficiently long description for booking',
			'is_all_day'     => false,
			'audience_ids'   => array(),
			'user_ids'       => array(),
		));

		$result = $ctrl->create_booking( $request );

		$this->assertInstanceOf( \WP_REST_Response::class, $result );
		$this->assertSame( 400, $result->get_status() );
		$this->assertStringContainsString( 'audience', $result->get_data()['message'] );
	}

	public function test_create_booking_returns_400_when_conflicts_exist(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'current_time' )->justReturn( '2026-03-01' );

		$this->environment( 10, 20 );
		$this->booking( 99, 10, '2026-04-01', '09:00', '10:00' );

		$ctrl    = new AudienceRestController();
		$request = $this->make_request( array(
			'environment_id' => 10,
			'booking_date'   => '2026-04-01',
			'start_time'     => '09:00',
			'end_time'       => '10:00',
			'booking_type'   => 'audience',
			'description'    => 'A sufficiently long description for booking',
			'is_all_day'     => false,
			'audience_ids'   => array( 1 ),
			'user_ids'       => array(),
		));

		$result = $ctrl->create_booking( $request );

		$this->assertInstanceOf( \WP_REST_Response::class, $result );
		$this->assertSame( 400, $result->get_status() );
		$this->assertStringContainsString( 'already booked', $result->get_data()['message'] );
		$conflict_query = $this->preparedWith( 'WHERE environment_id = %d' );
		$this->assertSame( array( 'wp_ffc_audience_bookings', 10, '2026-04-01', '2026-04-01' ), array_slice( $conflict_query[0], 1, 4 ) );
		$this->assertSame( array(), $this->writes, 'Nothing is written.' );
	}

	public function test_create_booking_returns_201_on_success(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'current_time' )->justReturn( '2026-03-01' );

		$this->environment( 10, 20 );
		$this->next_booking_id = 42;

		$ctrl    = new AudienceRestController();
		$request = $this->make_request( array(
			'environment_id' => 10,
			'booking_date'   => '2026-04-01',
			'start_time'     => '09:00',
			'end_time'       => '10:00',
			'booking_type'   => 'audience',
			'description'    => 'A sufficiently long description for booking',
			'is_all_day'     => false,
			'audience_ids'   => array( 1 ),
			'user_ids'       => array(),
		));

		$result = $ctrl->create_booking( $request );

		$this->assertInstanceOf( \WP_REST_Response::class, $result );
		$this->assertSame( 201, $result->get_status() );
		$this->assertTrue( $result->get_data()['success'] );
		$this->assertSame( 42, $result->get_data()['booking_id'] );
		$this->assertSame( '2026-04-01', $this->bookings[42]->booking_date );
		$this->assertSame(
			array( array( 'booking_id' => 42, 'audience_id' => 1 ) ),
			$this->written( 'insert', 'wp_ffc_audience_booking_audiences' )
		);
	}

	/**
	 * Calendar 20 issues certificates from form 40 (#3357).
	 */
	private function certificate_calendar(): void {
		$this->schedules[20]->post_event_form_id     = 40;
		$this->schedules[20]->post_event_auto_issue  = 1;
		$this->schedules[20]->post_event_window_days = 7;
		Functions\when( 'get_post' )->alias(
			static function ( $id ) {
				$post              = new \WP_Post();
				$post->ID          = (int) $id;
				$types             = array(
					40 => 'ffc_form',
					60 => 'ffc_cert_template',
				);
				$post->post_type   = $types[ (int) $id ] ?? 'page';
				$post->post_status = 'publish';
				return $post;
			}
		);
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'get_option' )->alias(
			static function ( $key, $default = false ) {
				return 'ffc_certificate_signers' === $key ? array( array( 'id' => 4, 'user_id' => 9, 'active' => true ) ) : $default;
			}
		);
	}

	/**
	 * What the booking dialog sends when the certificate was changed (#3357).
	 *
	 * @return array<string, mixed>
	 */
	private static function changed_certificate(): array {
		return array(
			'certificate_signers'  => array( 1 => 4 ),
			'certificate_template' => 60,
			'require_evaluation'   => 1,
			'evaluation_days'     => 10,
		);
	}

	public function test_a_new_booking_stores_the_certificate_the_dialog_changed(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'current_time' )->justReturn( '2026-03-01' );
		$this->certificate_calendar();
		$this->environment( 10, 20 );
		$this->next_booking_id = 42;

		$result = ( new AudienceRestController() )->create_booking( $this->series_request( self::changed_certificate() + array( 'repeat_until' => '' ) ) );

		$this->assertSame( 201, $result->get_status() );
		$this->assertSame( '4,0,0', $this->bookings[42]->certificate_signers );
		$this->assertSame( 60, $this->bookings[42]->certificate_template_id );
		$this->assertSame( 1, $this->bookings[42]->post_event_custom );
		$this->assertSame( 0, $this->bookings[42]->post_event_auto_issue, 'an evaluation is no auto-issue' );
		$this->assertSame( 10, $this->bookings[42]->post_event_window_days );
	}

	public function test_every_booking_of_a_series_and_of_an_event_in_two_spaces_stores_it(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		$this->certificate_calendar();
		$this->environment( 10, 20, null, 'Room A' );
		$this->environment( 11, 20, null, 'Room B' );
		$this->next_booking_id = 100;

		( new AudienceRestController() )->create_booking( $this->series_request( self::changed_certificate() ) );
		$this->next_booking_id = 200;
		( new AudienceRestController() )->create_booking( $this->spaces_request( self::changed_certificate() + array( 'booking_date' => '2026-05-06' ) ) );

		foreach ( array( 100, 101, 102, 103, 200, 201 ) as $id ) {
			$this->assertSame( '4,0,0', $this->bookings[ $id ]->certificate_signers ?? null, "booking {$id}" );
			$this->assertSame( 10, $this->bookings[ $id ]->post_event_window_days ?? null, "booking {$id}" );
			$this->assertSame( 60, $this->bookings[ $id ]->certificate_template_id ?? null, "booking {$id}" );
		}
	}

	public function test_a_calendar_that_issues_no_certificate_stores_none(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'current_time' )->justReturn( '2026-03-01' );
		Functions\when( 'get_post' )->justReturn( null );
		$this->environment( 10, 20 );
		$this->next_booking_id = 42;

		( new AudienceRestController() )->create_booking( $this->series_request( self::changed_certificate() + array( 'repeat_until' => '' ) ) );

		$this->assertObjectNotHasProperty( 'certificate_signers', $this->bookings[42] );
		$this->assertObjectNotHasProperty( 'certificate_template_id', $this->bookings[42] );
		$this->assertObjectNotHasProperty( 'post_event_custom', $this->bookings[42] );
	}

	// ------------------------------------------------------------------
	// update_booking() — it had no test before the booking logic moved
	// to AudienceBookingService (#3031)
	// ------------------------------------------------------------------

	public function test_update_booking_reports_a_booking_that_does_not_exist(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );

		$result = ( new AudienceRestController() )->update_booking( $this->make_request( array( 'id' => 404 ) ) );

		$this->assertSame( 404, $result->get_status() );
		$this->assertFalse( $result->get_data()['success'] );
		$this->assertSame( array(), $this->writes, 'Nothing is written.' );
	}

	public function test_update_booking_with_the_same_description_changes_nothing(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		$this->environment( 10, 20 );
		$this->booking( 7, 10, '2026-04-01', '09:00', '10:00', array( 'description' => 'A description long enough to keep' ) );

		$result = ( new AudienceRestController() )->update_booking(
			$this->make_request(
				array(
					'id'          => 7,
					'description' => 'A description long enough to keep',
				)
			)
		);

		$this->assertSame( 200, $result->get_status() );
		$this->assertFalse( $result->get_data()['changed'] );
		$this->assertSame( array(), $this->writes, 'An unchanged description is not written again.' );
	}

	public function test_update_booking_changes_the_description_and_tells_the_listeners(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		$actions = CallLog::record( 'do_action' );
		$this->environment( 10, 20 );
		$this->booking( 7, 10, '2026-04-01', '09:00', '10:00' );

		$result = ( new AudienceRestController() )->update_booking(
			$this->make_request(
				array(
					'id'          => 7,
					'description' => 'A new description that is long enough',
				)
			)
		);

		$this->assertSame( 200, $result->get_status() );
		$this->assertTrue( $result->get_data()['changed'] );
		$updates = $this->written( 'update', 'wp_ffc_audience_bookings' );
		$this->assertSame( 'A new description that is long enough', $updates[0]['data']['description'] ?? null );
		$this->assertContains( 'ffc_audience_booking_changed', array_column( $actions->calls(), 0 ), 'The participants are told through the changed hook.' );
	}

	public function test_update_booking_refuses_a_short_description(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		$this->environment( 10, 20 );
		$this->booking( 7, 10, '2026-04-01', '09:00', '10:00' );

		$result = ( new AudienceRestController() )->update_booking(
			$this->make_request(
				array(
					'id'          => 7,
					'description' => 'Too short',
				)
			)
		);

		$this->assertSame( 400, $result->get_status() );
		$this->assertSame( array(), $this->writes, 'Nothing is written.' );
	}

	public function test_update_booking_keeps_the_date_of_a_booking_that_has_started(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'current_time' )->justReturn( '2026-04-02' );
		$this->environment( 10, 20 );
		$this->booking( 7, 10, '2026-04-01', '09:00', '10:00' );

		$result = ( new AudienceRestController() )->update_booking(
			$this->make_request(
				array(
					'id'             => 7,
					'environment_id' => 10,
					'booking_date'   => '2026-04-10',
					'start_time'     => '09:00',
					'end_time'       => '10:00',
					'description'    => 'A sufficiently long description for booking',
				)
			)
		);

		$this->assertSame( 400, $result->get_status() );
		$this->assertSame( 'booking_started', $result->get_data()['code'] ?? null );
		$this->assertSame( array(), $this->writes, 'Nothing is written.' );
	}

	// ------------------------------------------------------------------
	// Write failures (#3042): a write the database refuses answers 500,
	// leaves the transaction rolled back and tells no listener.
	// ------------------------------------------------------------------

	/**
	 * The hooks a request fired, by name.
	 *
	 * @param CallLog $actions The recorded do_action() calls.
	 * @return list<string>
	 */
	private function fired( CallLog $actions ): array {
		return array_values( array_map( 'strval', array_column( $actions->calls(), 0 ) ) );
	}

	public function test_create_booking_returns_500_when_the_database_refuses_the_insert(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'current_time' )->justReturn( '2026-03-01' );
		$this->environment( 10, 20 );
		$this->refuse_booking_insert = true;
		$actions                     = CallLog::record( 'do_action' );

		$result = ( new AudienceRestController() )->create_booking(
			$this->make_request(
				array(
					'environment_id' => 10,
					'booking_date'   => '2026-04-01',
					'start_time'     => '09:00',
					'end_time'       => '10:00',
					'booking_type'   => 'audience',
					'description'    => 'A sufficiently long description for booking',
					'is_all_day'     => false,
					'audience_ids'   => array( 1 ),
					'user_ids'       => array(),
				)
			)
		);

		$this->assertSame( 500, $result->get_status() );
		$this->assertFalse( $result->get_data()['success'] );
		$this->assertSame( 'Failed to create booking.', $result->get_data()['message'] );
		$this->assertCount( 1, $this->written( 'insert', 'wp_ffc_audience_bookings' ), 'The insert was tried once.' );
		$this->assertSame( array(), $this->written( 'insert', 'wp_ffc_audience_booking_audiences' ), 'No audience is tied to a booking that does not exist.' );
		$this->assertContains( 'ROLLBACK', $this->ran );
		$this->assertNotContains( 'ffc_audience_booking_created', $this->fired( $actions ) );
	}

	public function test_update_booking_returns_500_when_the_database_refuses_the_description(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		$this->environment( 10, 20 );
		$this->booking( 7, 10, '2026-04-01', '09:00', '10:00', array( 'description' => 'The description as it was saved' ) );
		$this->refuse_booking_update = true;
		$fired                       = $this->change_hooks();

		$result = ( new AudienceRestController() )->update_booking(
			$this->make_request(
				array(
					'id'          => 7,
					'description' => 'A new description that is long enough',
				)
			)
		);

		$this->assertSame( 500, $result->get_status() );
		$this->assertSame( 'Failed to change booking.', $result->get_data()['message'] );
		$this->assertSame( 'The description as it was saved', $this->bookings[7]->description );
		$this->assertCount( 0, $fired, 'A change that was not saved is not announced.' );
	}

	public function test_moving_a_booking_returns_500_when_the_database_refuses_the_write(): void {
		$this->given_a_booking_to_edit();
		$this->refuse_booking_update = true;
		$fired                       = $this->change_hooks();

		$result = ( new AudienceRestController() )->update_booking( $this->move_request() );

		$this->assertSame( 500, $result->get_status(), 'An active booking whose write failed is a failure, not a refusal.' );
		$this->assertSame( 'Failed to change booking.', $result->get_data()['message'] );
		$this->assertSame( '2026-04-01', $this->bookings[1]->booking_date );
		$this->assertSame( 10, (int) $this->bookings[1]->environment_id );
		$this->assertContains( 'ROLLBACK', $this->ran );
		$this->assertCount( 0, $fired );
	}

	public function test_a_series_returns_500_when_every_date_fails_to_write(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		$this->environment( 10, 20 );
		$this->refuse_booking_insert = true;
		$actions                     = CallLog::record( 'do_action' );

		$result = ( new AudienceRestController() )->create_booking( $this->series_request() );

		$this->assertSame( 500, $result->get_status() );
		$this->assertSame( 'Failed to create booking.', $result->get_data()['message'] );
		$this->assertCount( 4, $this->written( 'insert', 'wp_ffc_audience_bookings' ), 'Each of the four dates was tried.' );
		$this->assertSame( array(), $this->written( 'series', 'wp_ffc_audience_bookings' ), 'No series is tied together.' );
		$this->assertNotContains( 'ffc_audience_booking_created', $this->fired( $actions ) );
	}

	// ------------------------------------------------------------------
	// Weekly series (#2243)
	// ------------------------------------------------------------------

	/**
	 * A weekly series request: Wednesday 2026-04-01 at 09:00, repeating.
	 *
	 * @param array<string, mixed> $extra Parameters to add or change.
	 */
	private function series_request( array $extra = array() ): object {
		return $this->make_request(
			$extra + array(
				'environment_id' => 10,
				'booking_date'   => '2026-04-01',
				'start_time'     => '09:00',
				'end_time'       => '10:00',
				'booking_type'   => 'audience',
				'description'    => 'A sufficiently long description for booking',
				'is_all_day'     => false,
				'audience_ids'   => array( 1 ),
				'user_ids'       => array(),
				'repeat_until'   => '2026-04-22',
			)
		);
	}

	public function test_a_series_preview_lists_each_date_and_writes_nothing(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		$this->environment( 10, 20 );
		$this->booking( 99, 10, '2026-04-15', '09:30', '11:00' );

		$result = ( new AudienceRestController() )->create_booking( $this->series_request( array( 'preview' => true ) ) );

		$this->assertSame( 200, $result->get_status() );
		$data = $result->get_data();
		$this->assertTrue( $data['preview'] );
		$this->assertSame( array( '2026-04-01', '2026-04-08', '2026-04-15', '2026-04-22' ), array_column( $data['occurrences'], 'date' ) );
		$this->assertSame( 3, $data['bookable'] );
		$this->assertSame( array( 'conflict' ), array_column( $data['occurrences'][2]['problems'], 'code' ), 'The clashing date says why.' );
		$this->assertSame( array(), $data['occurrences'][0]['problems'] );
		$this->assertSame( array(), $this->writes, 'A preview books nothing.' );
	}

	public function test_a_series_books_the_free_dates_ties_them_and_announces_each(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		$actions = array();
		Functions\when( 'do_action' )->alias(
			static function ( $hook, ...$args ) use ( &$actions ) {
				$actions[] = array( $hook, $args );
			}
		);
		$this->environment( 10, 20 );
		$this->booking( 99, 10, '2026-04-15', '09:30', '11:00' );
		$this->next_booking_id = 100;

		$result = ( new AudienceRestController() )->create_booking( $this->series_request( array( 'skip_dates' => array( '2026-04-15' ) ) ) );

		$this->assertSame( 201, $result->get_status() );
		$data = $result->get_data();
		$this->assertSame( array( 100, 101, 102 ), $data['booking_ids'] );
		$this->assertSame( array( '2026-04-01', '2026-04-08', '2026-04-22' ), array( $this->bookings[100]->booking_date, $this->bookings[101]->booking_date, $this->bookings[102]->booking_date ) );
		$this->assertSame( array( array( 'series_id' => 100, 'ids' => array( 100, 101, 102 ) ) ), $this->written( 'series', 'wp_ffc_audience_bookings' ) );
		$created = array_values( array_filter( $actions, static fn( $a ) => 'ffc_audience_booking_created' === $a[0] ) );
		$this->assertSame( array( array( 100 ), array( 101 ), array( 102 ) ), array_column( $created, 1 ), 'Each occurrence is announced to listeners; the e-mail goes once.' );
		$this->assertStringContainsString( '3 weekly bookings created', $data['message'] );
	}

	public function test_a_date_that_went_wrong_since_the_preview_books_nothing(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		$this->environment( 10, 20 );
		$this->booking( 99, 10, '2026-04-15', '09:30', '11:00' );

		// The booker was shown a free series and did not skip the 15th.
		$result = ( new AudienceRestController() )->create_booking( $this->series_request() );

		$this->assertSame( 409, $result->get_status() );
		$this->assertSame( 'series_changed', $result->get_data()['code'] );
		$this->assertSame( 3, $result->get_data()['bookable'] );
		$this->assertSame( array(), $this->writes );
	}

	// ------------------------------------------------------------------
	// An event in several spaces (#3348)
	// ------------------------------------------------------------------

	/**
	 * A booking request in rooms 10 and 11 of calendar 20.
	 *
	 * @param array<string, mixed> $extra Parameters to add or change.
	 */
	private function spaces_request( array $extra = array() ): object {
		return $this->make_request(
			$extra + array(
				'environment_id'  => 10,
				'environment_ids' => array( 11, 10 ),
				'booking_date'    => '2026-04-01',
				'start_time'      => '09:00',
				'end_time'        => '10:00',
				'booking_type'    => 'audience',
				'description'     => 'A sufficiently long description for booking',
				'is_all_day'      => false,
				'audience_ids'    => array( 1 ),
				'user_ids'        => array(),
			)
		);
	}

	public function test_an_event_in_two_spaces_books_each_once_and_ties_them(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		$actions = CallLog::record( 'do_action' );
		$this->environment( 10, 20, null, 'Room A' );
		$this->environment( 11, 20, null, 'Room B' );
		$this->next_booking_id = 50;

		$result = ( new AudienceRestController() )->create_booking( $this->spaces_request() );

		$this->assertSame( 201, $result->get_status() );
		$this->assertSame( array( 50, 51 ), $result->get_data()['booking_ids'] );
		$this->assertSame( array( 10, 11 ), array( (int) $this->bookings[50]->environment_id, (int) $this->bookings[51]->environment_id ), 'The first space first, the repeated one once.' );
		$this->assertSame( array( array( 'group_id' => 50, 'ids' => array( 50, 51 ) ) ), $this->written( 'group', 'wp_ffc_audience_bookings' ) );
		$this->assertSame( array( 'START TRANSACTION', 'COMMIT' ), array_values( array_intersect( $this->ran, array( 'START TRANSACTION', 'COMMIT', 'ROLLBACK' ) ) ), 'One transaction holds both spaces: the writer\'s own nests inside it.' );
		$this->assertSame( 2, count( array_keys( $this->fired( $actions ), 'ffc_audience_booking_created', true ) ) );
	}

	// One attendance list for the event (#3348) is written with the group,
	// on every space of every date, a weekly event's included.
	public function test_an_event_wide_attendance_is_written_on_every_space(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		$this->environment( 10, 20, null, 'Room A' );
		$this->environment( 11, 20, null, 'Room B' );
		$this->next_booking_id = 50;

		$result = ( new AudienceRestController() )->create_booking( $this->spaces_request( array( 'attendance_scope' => 'event' ) ) );

		$this->assertSame( 201, $result->get_status() );
		$this->assertSame( array( array( 'group_id' => 50, 'ids' => array( 50, 51 ), 'scope' => 'event' ) ), $this->written( 'group', 'wp_ffc_audience_bookings' ) );
		$this->assertSame( 'event', $this->bookings[51]->attendance_scope );

		$this->writes          = array();
		$this->next_booking_id = 100;
		$weekly                = ( new AudienceRestController() )->create_booking( $this->spaces_request( array( 'attendance_scope' => 'event', 'repeat_until' => '2026-05-13', 'booking_date' => '2026-05-06' ) ) );
		$this->assertSame( 201, $weekly->get_status() );
		$this->assertSame( array( 'event', 'event' ), array_column( $this->written( 'group', 'wp_ffc_audience_bookings' ), 'scope' ) );
	}

	public function test_an_unknown_attendance_scope_counts_per_space(): void {
		$this->assertSame( 'space', \FreeFormCertificate\Audience\AudienceBookingService::attendance_scope( array( 'attendance_scope' => 'everything' ) ) );
		$this->assertSame( 'space', \FreeFormCertificate\Audience\AudienceBookingService::attendance_scope( array() ) );
		$this->assertSame( 'event', \FreeFormCertificate\Audience\AudienceBookingService::attendance_scope( array( 'attendance_scope' => 'event' ) ) );
	}

	public function test_a_conflict_in_one_space_books_no_space_and_names_it(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		$this->environment( 10, 20, null, 'Room A' );
		$this->environment( 11, 20, null, 'Room B' );
		$this->booking( 99, 11, '2026-04-01', '09:30', '11:00' );

		$result = ( new AudienceRestController() )->create_booking( $this->spaces_request() );

		$this->assertSame( 400, $result->get_status() );
		$this->assertSame( 'conflict', $result->get_data()['code'] );
		$this->assertStringStartsWith( 'Room B: ', $result->get_data()['message'] );
		$this->assertSame( array(), $this->written( 'insert', 'wp_ffc_audience_bookings' ), 'Room A is not booked alone.' );
	}

	public function test_a_space_that_fails_to_write_rolls_the_event_back(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		$this->environment( 10, 20, null, 'Room A' );
		$this->environment( 11, 20, null, 'Room B' );
		$this->next_booking_id = 50;
		$this->refuse_booking_insert_after = 1;
		$actions = CallLog::record( 'do_action' );

		$result = ( new AudienceRestController() )->create_booking( $this->spaces_request() );

		$this->assertSame( 500, $result->get_status() );
		$this->assertStringStartsWith( 'Room B: ', $result->get_data()['message'] );
		$this->assertSame( 'ROLLBACK', end( $this->ran ), 'The first space\'s row goes back with the second.' );
		$this->assertNotContains( 'COMMIT', $this->ran );
		$this->assertSame( array(), $this->written( 'group', 'wp_ffc_audience_bookings' ) );
		$this->assertNotContains( 'ffc_audience_booking_created', $this->fired( $actions ) );
	}

	public function test_a_space_of_another_calendar_is_refused(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		$this->environment( 10, 20 );
		$this->environment( 11, 21 );

		$result = ( new AudienceRestController() )->create_booking( $this->spaces_request() );

		$this->assertSame( 400, $result->get_status() );
		$this->assertSame( 'spaces_other_calendar', $result->get_data()['code'] );
		$this->assertSame( array(), $this->writes );
	}

	public function test_an_event_takes_at_most_twenty_spaces(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		$this->environment( 10, 20 );

		$result = ( new AudienceRestController() )->create_booking( $this->spaces_request( array( 'environment_ids' => range( 11, 30 ) ) ) );

		$this->assertSame( 400, $result->get_status() );
		$this->assertSame( 'too_many_spaces', $result->get_data()['code'] );
	}

	public function test_a_bypass_holder_confirms_every_space_at_once(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		$this->given_the_bypass_capability_for_user_5();
		$this->environment( 10, 20, null, 'Room A' );
		$this->environment( 11, 20, null, 'Room B' );
		$this->booking( 98, 10, '2026-04-01', '09:30', '11:00' );
		$this->booking( 99, 11, '2026-04-01', '09:30', '11:00' );

		$result = ( new AudienceRestController() )->create_booking( $this->spaces_request() );

		$this->assertSame( 409, $result->get_status() );
		$data = $result->get_data();
		$this->assertSame( 'override_confirmation_required', $data['code'] );
		$messages = array_column( $data['reasons'], 'message' );
		$this->assertCount( 2, $messages, 'One reason per space.' );
		$this->assertStringStartsWith( 'Room A: ', $messages[0] );
		$this->assertStringStartsWith( 'Room B: ', $messages[1] );
		$this->assertSame( array( 98, 99 ), array_map( static fn( $c ) => (int) ( is_array( $c ) ? $c['id'] : $c->id ), $data['conflicts'] ) );
		$this->assertSame( array(), $this->written( 'insert', 'wp_ffc_audience_bookings' ) );
	}

	public function test_a_weekly_event_in_two_spaces_ties_each_space_as_a_series_and_each_date_as_an_event(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		$this->environment( 10, 20, null, 'Room A' );
		$this->environment( 11, 20, null, 'Room B' );
		// Room B is taken on the 15th, so the whole event skips that date.
		$this->booking( 99, 11, '2026-04-15', '09:30', '11:00' );
		$this->next_booking_id = 100;

		$preview = ( new AudienceRestController() )->create_booking( $this->spaces_request( array( 'repeat_until' => '2026-04-22', 'preview' => true ) ) );
		$this->assertSame( 3, $preview->get_data()['bookable'] );
		$this->assertStringStartsWith( 'Room B: ', $preview->get_data()['occurrences'][2]['problems'][0]['message'] );
		$this->assertSame( array(), $this->writes );

		$result = ( new AudienceRestController() )->create_booking( $this->spaces_request( array( 'repeat_until' => '2026-04-22', 'skip_dates' => array( '2026-04-15' ) ) ) );

		$this->assertSame( 201, $result->get_status() );
		$this->assertSame( array( 100, 101, 102, 103, 104, 105 ), $result->get_data()['booking_ids'] );
		$this->assertSame(
			array(
				array( 'series_id' => 100, 'ids' => array( 100, 101, 102 ) ),
				array( 'series_id' => 103, 'ids' => array( 103, 104, 105 ) ),
			),
			$this->written( 'series', 'wp_ffc_audience_bookings' )
		);
		$this->assertSame(
			array(
				array( 'group_id' => 100, 'ids' => array( 100, 103 ) ),
				array( 'group_id' => 101, 'ids' => array( 101, 104 ) ),
				array( 'group_id' => 102, 'ids' => array( 102, 105 ) ),
			),
			$this->written( 'group', 'wp_ffc_audience_bookings' )
		);
		$this->assertSame( '2026-04-22', $this->bookings[105]->booking_date );
		$this->assertSame( 1, count( array_keys( $this->ran, 'START TRANSACTION', true ) ), 'Every date of every space is one transaction.' );
	}

	public function test_a_series_never_takes_a_closed_date_even_for_a_bypass_holder(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		$this->caps = array( 'manage_options', 'ffc_bypass_audiences' );
		$this->environment( 10, 20 );
		$this->global_holidays = array( array( 'date' => '2026-04-08', 'description' => 'Holiday' ) );

		$result = ( new AudienceRestController() )->create_booking( $this->series_request( array( 'preview' => true ) ) );

		$this->assertSame( array( 'holiday' ), array_column( $result->get_data()['occurrences'][1]['problems'], 'code' ) );
		$this->assertSame( 3, $result->get_data()['bookable'] );
	}

	public function test_a_series_longer_than_the_cap_is_refused_before_anything_is_built(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		$this->environment( 10, 20 );

		$result = ( new AudienceRestController() )->create_booking( $this->series_request( array( 'repeat_until' => '2031-01-01' ) ) );

		$this->assertSame( 400, $result->get_status() );
		$this->assertSame( 'series_too_long', $result->get_data()['code'] );
		$this->assertStringContainsString( '52', $result->get_data()['message'] );
		$this->assertSame( array(), $this->preparedWith( 'WHERE environment_id = %d' ), 'No date was checked.' );
	}

	public function test_a_series_needs_a_last_day_after_the_first_and_one_day_not_a_range(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		$this->environment( 10, 20 );

		$before = ( new AudienceRestController() )->create_booking( $this->series_request( array( 'repeat_until' => '2026-04-01' ) ) );
		$range  = ( new AudienceRestController() )->create_booking( $this->series_request( array( 'end_date' => '2026-04-03' ) ) );

		$this->assertSame( 400, $before->get_status() );
		$this->assertStringContainsString( 'Repeat until', $before->get_data()['message'] );
		$this->assertSame( 400, $range->get_status() );
		$this->assertStringContainsString( 'repeats one day', $range->get_data()['message'] );
	}

	public function test_a_series_with_every_date_skipped_is_refused(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		$this->environment( 10, 20 );

		$result = ( new AudienceRestController() )->create_booking(
			$this->series_request( array( 'repeat_until' => '2026-04-08', 'skip_dates' => array( '2026-04-01', '2026-04-08' ) ) )
		);

		$this->assertSame( 400, $result->get_status() );
		$this->assertSame( 'series_empty', $result->get_data()['code'] );
		$this->assertSame( array(), $this->written( 'insert', 'wp_ffc_audience_bookings' ) );
	}

	// ------------------------------------------------------------------
	// cancel_booking()
	// ------------------------------------------------------------------

	public function test_cancel_booking_returns_400_when_reason_too_short(): void {
		$ctrl    = new AudienceRestController();
		$request = $this->make_request( array(
			'id'     => 1,
			'reason' => 'Hi',
		));

		$result = $ctrl->cancel_booking( $request );

		$this->assertInstanceOf( \WP_REST_Response::class, $result );
		$this->assertSame( 400, $result->get_status() );
		$this->assertStringContainsString( 'at least 5 characters', $result->get_data()['message'], 'The refusal names the minimum the dialog asks for (#2691).' );

		// Spaces do not count towards it.
		$padded = $ctrl->cancel_booking( $this->make_request( array( 'id' => 1, 'reason' => '  ab   ' ) ) );
		$this->assertSame( 400, $padded->get_status() );
	}

	public function test_cancel_booking_returns_404_when_not_found(): void {
		$ctrl    = new AudienceRestController();
		$request = $this->make_request( array(
			'id'     => 999,
			'reason' => 'Cannot attend the meeting anymore',
		));

		$result = $ctrl->cancel_booking( $request );

		$this->assertInstanceOf( \WP_REST_Response::class, $result );
		$this->assertSame( 404, $result->get_status() );
		$this->assertSame( 999, $this->preparedWith( 'WHERE b.id = %d' )[0][3] );
	}

	public function test_cancel_booking_returns_400_when_already_cancelled(): void {
		$this->environment( 10, 20 );
		$this->booking( 1, 10, '2026-04-01', '09:00', '10:00', array( 'status' => 'cancelled' ) );

		$ctrl    = new AudienceRestController();
		$request = $this->make_request( array(
			'id'     => 1,
			'reason' => 'Cannot attend the meeting anymore',
		));

		$result = $ctrl->cancel_booking( $request );

		$this->assertInstanceOf( \WP_REST_Response::class, $result );
		$this->assertSame( 400, $result->get_status() );
		$this->assertStringContainsString( 'already cancelled', $result->get_data()['message'] );
		$this->assertSame( array(), $this->writes, 'Nothing is written.' );
	}

	public function test_cancel_booking_returns_200_on_success(): void {
		$this->environment( 10, 20 );
		$this->booking( 1, 10, '2026-04-01', '09:00', '10:00' );

		$ctrl    = new AudienceRestController();
		$request = $this->make_request( array(
			'id'     => 1,
			'reason' => 'Cannot attend the meeting anymore',
		));

		$result = $ctrl->cancel_booking( $request );

		$this->assertInstanceOf( \WP_REST_Response::class, $result );
		$this->assertSame( 200, $result->get_status() );
		$this->assertTrue( $result->get_data()['success'] );

		$updates = $this->written( 'update', 'wp_ffc_audience_bookings' );
		$this->assertCount( 1, $updates );
		$this->assertSame( array( 'id' => 1 ), $updates[0]['where'] );
		$this->assertSame( 'cancelled', $updates[0]['data']['status'] );
		$this->assertSame( 'Cannot attend the meeting anymore', $updates[0]['data']['cancellation_reason'] );
	}

	/**
	 * Booking 1 starts a four-week series; 2, 3 and 4 follow it (#2243).
	 */
	private function series_bookings(): void {
		$this->environment( 10, 20 );
		foreach ( array( 1 => '2026-04-01', 2 => '2026-04-08', 3 => '2026-04-15', 4 => '2026-04-22' ) as $id => $date ) {
			$this->booking( $id, 10, $date, '09:00', '10:00', array( 'series_id' => 1 ) );
		}
	}

	/**
	 * The cancellation hooks a request fired, as `[booking_id, reason, context]`.
	 *
	 * @return \ArrayObject<int, array<int, mixed>>
	 */
	private function cancel_hooks(): \ArrayObject {
		$fired = new \ArrayObject();
		Functions\when( 'do_action' )->alias(
			static function ( ...$args ) use ( $fired ) {
				if ( 'ffc_audience_booking_cancelled' === $args[0] ) {
					$fired[] = array_slice( $args, 1 );
				}
			}
		);
		return $fired;
	}

	public function test_cancelling_a_series_date_and_the_following_ones_keeps_the_earlier_dates(): void {
		$this->series_bookings();
		$fired = $this->cancel_hooks();

		$result = ( new AudienceRestController() )->cancel_booking(
			$this->make_request( array( 'id' => 2, 'reason' => 'The course ended early', 'scope' => 'following' ) )
		);

		$this->assertSame( 200, $result->get_status() );
		$this->assertSame( array( 2, 3, 4 ), $result->get_data()['cancelled'] );
		$this->assertSame( 'active', $this->bookings[1]->status );
		foreach ( array( 2, 3, 4 ) as $id ) {
			$this->assertSame( 'cancelled', $this->bookings[ $id ]->status );
		}

		// Every date announces itself to other listeners; the context names
		// the first, which is the one that sends the series e-mail.
		$context = array(
			'series_lead'  => 2,
			'series_ids'   => array( 2, 3, 4 ),
			'series_dates' => array( '2026-04-08', '2026-04-15', '2026-04-22' ),
		);
		$this->assertSame(
			array(
				array( 2, 'The course ended early', $context ),
				array( 3, 'The course ended early', $context ),
				array( 4, 'The course ended early', $context ),
			),
			$fired->getArrayCopy()
		);
	}

	public function test_a_series_date_already_cancelled_is_left_out_of_the_following(): void {
		$this->series_bookings();
		$this->bookings[3]->status = 'cancelled';
		$fired                     = $this->cancel_hooks();

		$result = ( new AudienceRestController() )->cancel_booking(
			$this->make_request( array( 'id' => 2, 'reason' => 'The course ended early', 'scope' => 'following' ) )
		);

		$this->assertSame( array( 2, 4 ), $result->get_data()['cancelled'] );
		$this->assertCount( 2, $fired );
		$this->assertSame( array( '2026-04-08', '2026-04-22' ), $fired[0][2]['series_dates'] );
	}

	/**
	 * Bookings 30, 31 and 32 are one event in rooms A, B and C (#3348).
	 *
	 * @param array<string, mixed> $extra Columns every space shares.
	 */
	private function event_bookings( array $extra = array() ): void {
		foreach ( array( 30 => 10, 31 => 11, 32 => 12 ) as $id => $environment_id ) {
			$this->environment( $environment_id, 20, null, 'Room ' . chr( 55 + $environment_id ) );
			$this->booking( $id, $environment_id, '2026-04-01', '09:00', '10:00', $extra + array( 'group_id' => 30 ) );
		}
	}

	public function test_every_space_of_an_event_is_cancelled_in_one_step_and_announced_once(): void {
		$this->event_bookings();
		$fired = $this->cancel_hooks();

		$result = ( new AudienceRestController() )->cancel_booking(
			$this->make_request( array( 'id' => 31, 'reason' => 'The event moved online', 'spaces' => 'all' ) )
		);

		$this->assertSame( 200, $result->get_status() );
		$this->assertSame( array( 30, 31, 32 ), $result->get_data()['cancelled'] );
		$this->assertSame( '3 bookings of the event cancelled.', $result->get_data()['message'] );
		foreach ( array( 30, 31, 32 ) as $id ) {
			$this->assertSame( 'cancelled', $this->bookings[ $id ]->status );
		}
		// The first space announces the event, naming every space.
		$context = array(
			'group_lead'   => 30,
			'group_spaces' => array( 'Room A', 'Room B', 'Room C' ),
			'series_ids'   => array( 30 ),
		);
		$this->assertSame(
			array(
				array( 30, 'The event moved online', $context ),
				array( 31, 'The event moved online', $context ),
				array( 32, 'The event moved online', $context ),
			),
			$fired->getArrayCopy()
		);
	}

	public function test_only_this_space_leaves_the_others_and_announces_itself(): void {
		$this->event_bookings();
		$fired = $this->cancel_hooks();

		$result = ( new AudienceRestController() )->cancel_booking(
			$this->make_request( array( 'id' => 31, 'reason' => 'Room B is flooded' ) )
		);

		$this->assertSame( 200, $result->get_status() );
		$this->assertSame( 'cancelled', $this->bookings[31]->status );
		$this->assertSame( 'active', $this->bookings[30]->status );
		$this->assertSame( 'active', $this->bookings[32]->status );
		$this->assertSame( array( array( 31, 'Room B is flooded', array() ) ), $fired->getArrayCopy() );
	}

	public function test_with_the_first_space_gone_the_next_one_announces_the_event(): void {
		$this->event_bookings();
		$this->bookings[30]->status = 'cancelled';
		$fired                      = $this->cancel_hooks();

		$result = ( new AudienceRestController() )->cancel_booking(
			$this->make_request( array( 'id' => 32, 'reason' => 'The event moved online', 'spaces' => 'all' ) )
		);

		$this->assertSame( array( 31, 32 ), $result->get_data()['cancelled'] );
		$this->assertSame( 31, $fired[0][2]['group_lead'] );
		$this->assertSame( array( 'Room B', 'Room C' ), $fired[0][2]['group_spaces'] );
	}

	/**
	 * Rooms A and B, two weeks: each room is a series, each date a group.
	 */
	private function weekly_event(): void {
		$this->environment( 10, 20, null, 'Room A' );
		$this->environment( 11, 20, null, 'Room B' );
		$this->booking( 40, 10, '2026-04-01', '09:00', '10:00', array( 'group_id' => 40, 'series_id' => 40 ) );
		$this->booking( 41, 11, '2026-04-01', '09:00', '10:00', array( 'group_id' => 40, 'series_id' => 41 ) );
		$this->booking( 42, 10, '2026-04-08', '09:00', '10:00', array( 'group_id' => 42, 'series_id' => 40 ) );
		$this->booking( 43, 11, '2026-04-08', '09:00', '10:00', array( 'group_id' => 42, 'series_id' => 41 ) );
	}

	public function test_every_space_and_the_following_dates_take_each_space_s_series(): void {
		$this->weekly_event();
		$fired = $this->cancel_hooks();

		$result = ( new AudienceRestController() )->cancel_booking(
			$this->make_request( array( 'id' => 41, 'reason' => 'The course ended early', 'scope' => 'following', 'spaces' => 'all' ) )
		);

		$this->assertSame( array( 40, 42, 41, 43 ), $result->get_data()['cancelled'] );
		$this->assertCount( 4, $fired );
		$this->assertSame( array( 'group_lead' => 40, 'group_spaces' => array( 'Room A', 'Room B' ), 'series_ids' => array( 40, 42 ) ), $fired[0][2] );
	}

	public function test_every_space_on_this_date_leaves_each_space_s_later_dates(): void {
		$this->weekly_event();

		$result = ( new AudienceRestController() )->cancel_booking(
			$this->make_request( array( 'id' => 41, 'reason' => 'Holiday that week', 'spaces' => 'all' ) )
		);

		$this->assertSame( array( 40, 41 ), $result->get_data()['cancelled'] );
		$this->assertSame( 'active', $this->bookings[42]->status );
		$this->assertSame( 'active', $this->bookings[43]->status );
	}

	public function test_every_space_and_the_following_dates_cancel_a_space_booked_outside_the_series(): void {
		// Room C joined the event on its first date alone.
		$this->weekly_event();
		$this->environment( 12, 20, null, 'Room C' );
		$this->booking( 44, 12, '2026-04-01', '09:00', '10:00', array( 'group_id' => 40 ) );

		$result = ( new AudienceRestController() )->cancel_booking(
			$this->make_request( array( 'id' => 41, 'reason' => 'The course ended early', 'scope' => 'following', 'spaces' => 'all' ) )
		);

		$this->assertSame( array( 40, 42, 41, 43, 44 ), $result->get_data()['cancelled'] );
	}

	public function test_every_space_refused_by_the_database_is_reported_and_announced_nowhere(): void {
		$this->event_bookings();
		$this->refuse_booking_update = true;
		$fired                       = $this->cancel_hooks();

		$result = ( new AudienceRestController() )->cancel_booking(
			$this->make_request( array( 'id' => 31, 'reason' => 'The event moved online', 'spaces' => 'all' ) )
		);

		$this->assertSame( 400, $result->get_status() );
		$this->assertSame( 'Booking is already cancelled.', $result->get_data()['message'] );
		$this->assertCount( 0, $fired );
	}

	public function test_one_space_of_an_event_cancelled_reads_in_the_singular(): void {
		$this->event_bookings();
		$this->bookings[30]->status = 'cancelled';
		$this->bookings[31]->status = 'cancelled';

		$result = ( new AudienceRestController() )->cancel_booking(
			$this->make_request( array( 'id' => 32, 'reason' => 'The event moved online', 'spaces' => 'all' ) )
		);

		$this->assertSame( array( 32 ), $result->get_data()['cancelled'] );
		$this->assertSame( '1 booking of the event cancelled.', $result->get_data()['message'] );
	}

	public function test_every_space_of_a_booking_outside_an_event_cancels_it_alone(): void {
		$this->environment( 10, 20 );
		$this->booking( 1, 10, '2026-04-01', '09:00', '10:00' );
		$fired = $this->cancel_hooks();

		$result = ( new AudienceRestController() )->cancel_booking(
			$this->make_request( array( 'id' => 1, 'reason' => 'Cannot attend that day', 'spaces' => 'all' ) )
		);

		$this->assertSame( 200, $result->get_status() );
		$this->assertSame( array( array( 1, 'Cannot attend that day', array() ) ), $fired->getArrayCopy() );
	}

	public function test_the_space_that_keeps_the_event_s_list_is_not_cancelled_alone(): void {
		$this->event_bookings( array( 'attendance_scope' => 'event' ) );
		$fired = $this->cancel_hooks();

		$result = ( new AudienceRestController() )->cancel_booking(
			$this->make_request( array( 'id' => 30, 'reason' => 'Room A is flooded' ) )
		);

		$this->assertSame( 400, $result->get_status() );
		$this->assertStringContainsString( 'keeps the attendance list of the whole event', $result->get_data()['message'] );
		$this->assertSame( 'active', $this->bookings[30]->status );
		$this->assertCount( 0, $fired );

		// Another space may go alone, and the first may once it is the last.
		$this->assertSame( 200, ( new AudienceRestController() )->cancel_booking( $this->make_request( array( 'id' => 31, 'reason' => 'Room B is flooded' ) ) )->get_status() );
		$this->assertSame( 200, ( new AudienceRestController() )->cancel_booking( $this->make_request( array( 'id' => 32, 'reason' => 'Room C is flooded' ) ) )->get_status() );
		$this->assertSame( 200, ( new AudienceRestController() )->cancel_booking( $this->make_request( array( 'id' => 30, 'reason' => 'Room A is flooded' ) ) )->get_status() );
	}

	public function test_a_space_kept_per_space_may_be_cancelled_alone_even_first(): void {
		$this->event_bookings();

		$result = ( new AudienceRestController() )->cancel_booking(
			$this->make_request( array( 'id' => 30, 'reason' => 'Room A is flooded' ) )
		);

		$this->assertSame( 200, $result->get_status() );
	}

	public function test_the_day_s_bookings_name_the_spaces_of_their_event(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		$this->event_bookings();
		$this->bookings[32]->status = 'cancelled';
		$this->booking( 1, 10, '2026-04-01', '11:00', '12:00' );
		$this->booking( 2, 11, '2026-04-01', '11:00', '12:00' );
		$request = $this->make_request(
			array(
				'start_date'     => '2026-04-01',
				'end_date'       => '2026-04-30',
				'schedule_id'    => null,
				'environment_id' => null,
			)
		);

		$bookings = array_column( ( new AudienceRestController() )->get_bookings( $request )->get_data()['bookings'], null, 'id' );

		$this->assertSame(
			array(
				array(
					'id'               => 30,
					'environment_name' => 'Room A',
				),
				array(
					'id'               => 31,
					'environment_name' => 'Room B',
				),
			),
			$bookings[31]['group_spaces'],
			'the active spaces of the event'
		);
		$this->assertSame( array(), $bookings[1]['group_spaces'], 'a booking in one space names none' );
		$this->assertSame( array(), $bookings[2]['group_spaces'], 'bookings outside any event are no event together' );
		$this->assertSame( 1, $this->ranWith( 'WHERE b.group_id IN (' ), 'one read for every event' );

		// One space left is no longer an event in several spaces.
		$this->bookings[31]->status = 'cancelled';
		$bookings                   = array_column( ( new AudienceRestController() )->get_bookings( $request )->get_data()['bookings'], null, 'id' );
		$this->assertSame( array(), $bookings[30]['group_spaces'] );
	}

	public function test_the_default_scope_cancels_only_the_series_date_named(): void {
		$this->series_bookings();
		$fired = $this->cancel_hooks();

		$result = ( new AudienceRestController() )->cancel_booking(
			$this->make_request( array( 'id' => 2, 'reason' => 'Cannot attend that week' ) )
		);

		$this->assertSame( 200, $result->get_status() );
		$this->assertSame( 'cancelled', $this->bookings[2]->status );
		$this->assertSame( 'active', $this->bookings[3]->status );
		$this->assertSame( array( array( 2, 'Cannot attend that week', array() ) ), $fired->getArrayCopy() );
	}

	public function test_following_on_a_booking_outside_a_series_cancels_that_booking_alone(): void {
		$this->environment( 10, 20 );
		$this->booking( 1, 10, '2026-04-01', '09:00', '10:00' );
		$fired = $this->cancel_hooks();

		$result = ( new AudienceRestController() )->cancel_booking(
			$this->make_request( array( 'id' => 1, 'reason' => 'Cannot attend the meeting anymore', 'scope' => 'following' ) )
		);

		$this->assertSame( 200, $result->get_status() );
		$this->assertArrayNotHasKey( 'cancelled', $result->get_data() );
		$this->assertCount( 1, $fired );
	}

	// ------------------------------------------------------------------
	// update_booking() (#2243)
	// ------------------------------------------------------------------

	/**
	 * Booking 1, owned by user 5, on 2026-04-01 09:00-10:00 in room 10;
	 * room 11 is the same calendar's other space.
	 */
	private function given_a_booking_to_edit(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		$this->environment( 10, 20 );
		$this->environment( 11, 20, null, 'Room B' );
		$this->booking( 1, 10, '2026-04-01', '09:00', '10:00', array( 'created_by' => 5, 'description' => 'The weekly planning meeting' ) );
	}

	/**
	 * The `changed` hooks a request fired, as `[booking_id, before]`.
	 *
	 * @return \ArrayObject<int, array<int, mixed>>
	 */
	private function change_hooks(): \ArrayObject {
		$fired = new \ArrayObject();
		Functions\when( 'do_action' )->alias(
			static function ( ...$args ) use ( $fired ) {
				if ( 'ffc_audience_booking_changed' === $args[0] ) {
					$fired[] = array_slice( $args, 1 );
				}
			}
		);
		return $fired;
	}

	private function move_request( array $overrides = array() ): object {
		return $this->make_request(
			array_merge(
				array(
					'id'             => 1,
					'environment_id' => 11,
					'booking_date'   => '2026-04-08',
					'start_time'     => '14:00',
					'end_time'       => '15:00',
					'description'    => 'The weekly planning meeting',
				),
				$overrides
			)
		);
	}

	public function test_moving_a_booking_keeps_its_id_and_tells_its_participants_once(): void {
		$this->given_a_booking_to_edit();
		$fired = $this->change_hooks();

		$result = ( new AudienceRestController() )->update_booking( $this->move_request() );

		$this->assertSame( 200, $result->get_status() );
		$this->assertTrue( $result->get_data()['changed'] );
		$moved = $this->bookings[1];
		$this->assertSame( array( 11, '2026-04-08', '14:00', '15:00', 'active' ), array( $moved->environment_id, $moved->booking_date, $moved->start_time, $moved->end_time, $moved->status ) );
		$this->assertSame( array(), $this->written( 'insert', 'wp_ffc_audience_bookings' ), 'Moved in place: no new booking, so attendance and invitations stay with it.' );
		$this->assertSame(
			array(
				array(
					1,
					array(
						'environment_id' => 10,
						'booking_date'   => '2026-04-01',
						'end_date'       => null,
						'time_mode'      => null,
						'start_time'     => '09:00',
						'end_time'       => '10:00',
						'description'    => 'The weekly planning meeting',
					),
				),
			),
			$fired->getArrayCopy()
		);
		$order = array_map( static fn( array $w ): string => 'query' === $w[0] ? (string) $w[2] : $w[0] . ' ' . $w[1], $this->writes );
		$this->assertSame( array( 'START TRANSACTION', 'update wp_ffc_audience_bookings', 'COMMIT' ), $order );
	}

	public function test_a_booking_never_clashes_with_itself_when_its_hours_shift(): void {
		$this->given_a_booking_to_edit();
		$this->change_hooks();

		$result = ( new AudienceRestController() )->update_booking( $this->move_request( array( 'environment_id' => 10, 'booking_date' => '2026-04-01', 'start_time' => '09:30', 'end_time' => '10:30' ) ) );

		$this->assertSame( 200, $result->get_status() );
		$this->assertSame( '09:30', $this->bookings[1]->start_time );
	}

	public function test_moving_onto_another_booking_is_refused_without_the_override(): void {
		$this->given_a_booking_to_edit();
		$this->booking( 2, 11, '2026-04-08', '14:00', '15:00', array( 'created_by' => 9 ) );
		$fired = $this->change_hooks();

		$result = ( new AudienceRestController() )->update_booking( $this->move_request() );

		$this->assertSame( 400, $result->get_status() );
		$this->assertSame( AudienceBookingRules::CONFLICT, $result->get_data()['code'] );
		$this->assertSame( '2026-04-01', $this->bookings[1]->booking_date, 'Nothing moved.' );
		$this->assertCount( 0, $fired );
	}

	public function test_a_text_only_edit_changes_the_description_and_nothing_else(): void {
		$this->given_a_booking_to_edit();
		$fired = $this->change_hooks();

		$result = ( new AudienceRestController() )->update_booking(
			$this->make_request( array( 'id' => 1, 'booking_date' => '', 'description' => 'The weekly planning meeting, room 2' ) )
		);

		$this->assertSame( 200, $result->get_status() );
		$this->assertSame( 'The weekly planning meeting, room 2', $this->bookings[1]->description );
		$this->assertSame( '2026-04-01', $this->bookings[1]->booking_date );
		$this->assertCount( 1, $fired );
	}

	public function test_an_unchanged_description_sends_nothing(): void {
		$this->given_a_booking_to_edit();
		$fired = $this->change_hooks();

		$result = ( new AudienceRestController() )->update_booking(
			$this->make_request( array( 'id' => 1, 'booking_date' => '', 'description' => 'The weekly planning meeting' ) )
		);

		$this->assertSame( 200, $result->get_status() );
		$this->assertFalse( $result->get_data()['changed'] );
		$this->assertSame( array(), $this->writes );
		$this->assertCount( 0, $fired );
	}

	public function test_a_started_booking_keeps_its_date_hours_and_space(): void {
		$this->given_a_booking_to_edit();
		Functions\when( 'current_time' )->justReturn( '2026-04-01' );
		$fired = $this->change_hooks();

		$moved = ( new AudienceRestController() )->update_booking( $this->move_request() );
		$text  = ( new AudienceRestController() )->update_booking(
			$this->make_request( array( 'id' => 1, 'booking_date' => '', 'description' => 'The weekly planning meeting, moved online' ) )
		);

		$this->assertSame( 400, $moved->get_status() );
		$this->assertSame( 'booking_started', $moved->get_data()['code'] );
		$this->assertSame( 200, $text->get_status(), 'Its description still changes.' );
		$this->assertSame( array( '2026-04-01', 10 ), array( $this->bookings[1]->booking_date, $this->bookings[1]->environment_id ) );
		$this->assertCount( 1, $fired );
	}

	public function test_a_booking_moves_only_within_its_own_calendar(): void {
		$this->given_a_booking_to_edit();
		$this->environment( 30, 40, null, 'Other calendar' );
		$this->schedules[40] = (object) ( array( 'id' => 40, 'name' => 'Other' ) + (array) $this->schedules[20] );
		$this->permit( 40, 5 );

		$result = ( new AudienceRestController() )->update_booking( $this->move_request( array( 'environment_id' => 30 ) ) );

		$this->assertSame( 400, $result->get_status() );
		$this->assertStringContainsString( 'its own calendar', $result->get_data()['message'] );
		$this->assertSame( array(), $this->writes );
	}

	public function test_a_cancelled_booking_cannot_be_changed(): void {
		$this->given_a_booking_to_edit();
		$this->bookings[1]->status = 'cancelled';

		$result = ( new AudienceRestController() )->update_booking( $this->move_request() );

		$this->assertSame( 400, $result->get_status() );
		$this->assertSame( array(), $this->writes );
	}

	public function test_a_booking_cancelled_while_it_was_being_moved_is_not_moved(): void {
		$this->given_a_booking_to_edit();
		// The other request lands between the read and the writer's lock.
		$this->cancelled_by_another_request = true;
		$fired                              = $this->change_hooks();

		$result = ( new AudienceRestController() )->update_booking( $this->move_request() );

		$this->assertSame( 400, $result->get_status() );
		$this->assertSame( '2026-04-01', $this->bookings[1]->booking_date );
		$this->assertCount( 0, $fired );
	}

	/**
	 * A cancel the database refused answers 500 and does not fire the
	 * cancellation hook (#2183).
	 */
	public function test_cancel_booking_returns_500_when_the_database_refuses_the_write(): void {
		$this->environment( 10, 20 );
		$this->booking( 1, 10, '2026-04-01', '09:00', '10:00' );
		$this->refuse_booking_update = true;
		$actions                     = CallLog::record( 'do_action' );

		$result = ( new AudienceRestController() )->cancel_booking(
			$this->make_request(
				array(
					'id'     => 1,
					'reason' => 'Cannot attend the meeting anymore',
				)
			)
		);

		$this->assertSame( 500, $result->get_status() );
		$this->assertFalse( $result->get_data()['success'] );
		$this->assertCount( 1, $this->written( 'update', 'wp_ffc_audience_bookings' ) );
		$this->assertSame( 0, $actions->count() );
	}

	// ------------------------------------------------------------------
	// check_conflicts()
	// ------------------------------------------------------------------

	public function test_check_conflicts_returns_400_when_missing_params(): void {
		$ctrl    = new AudienceRestController();
		$request = $this->make_request( array(
			'environment_id' => 0,
			'booking_date'   => '',
			'start_time'     => '',
			'end_time'       => '',
		));

		$result = $ctrl->check_conflicts( $request );

		$this->assertInstanceOf( \WP_REST_Response::class, $result );
		$this->assertSame( 400, $result->get_status() );
		$this->assertFalse( $result->get_data()['success'] );
	}

	public function test_check_conflicts_returns_success_with_no_conflicts(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 3 );
		$this->permit( 20, 3 );
		$this->environment( 10, 20 );

		$ctrl    = new AudienceRestController();
		$request = $this->make_request( array(
			'environment_id' => 10,
			'booking_date'   => '2026-04-01',
			'start_time'     => '09:00',
			'end_time'       => '10:00',
			'audience_ids'   => array(),
			'user_ids'       => array(),
		));

		$result = $ctrl->check_conflicts( $request );

		$this->assertInstanceOf( \WP_REST_Response::class, $result );
		$this->assertSame( 200, $result->get_status() );
		$this->assertTrue( $result->get_data()['success'] );
		$this->assertSame( 'none', $result->get_data()['conflicts']['type'] );
	}

	public function test_check_conflicts_checks_every_day_of_a_range_with_each_days_hours(): void {
		// The form's "Check" button used to send the first day only, so a range
		// that clashed on a later day was offered and then refused on submit.
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 3 );
		$this->permit( 20, 3 );
		// No working hours: a span day between its ends takes 00:00-23:59.
		$this->environment( 10, 20 );

		// A span from 14:00 on day one to 10:00 on day two takes 14:00-23:59,
		// then 00:00-10:00. Only booking 7 falls inside those hours; 5 would
		// clash with 09:00-23:59 on day one and 8 with 00:00-23:59 on day two.
		$this->booking( 5, 10, '2026-04-01', '10:00', '13:00' );
		$this->booking( 7, 10, '2026-04-02', '08:00', '09:00' );
		$this->booking( 8, 10, '2026-04-02', '11:00', '12:00' );

		$result = ( new AudienceRestController() )->check_conflicts(
			$this->make_request(
				array(
					'environment_id' => 10,
					'booking_date'   => '2026-04-01',
					'end_date'       => '2026-04-02',
					'time_mode'      => 'span',
					'start_time'     => '14:00',
					'end_time'       => '10:00',
					'audience_ids'   => array(),
					'user_ids'       => array(),
				)
			)
		);

		$this->assertSame(
			array( '2026-04-01', '2026-04-02' ),
			array_map( static fn( array $call ) => $call[3], $this->preparedWith( 'WHERE environment_id = %d' ) ),
			'Every day of the range is checked.'
		);
		$this->assertSame( 'environment', $result->get_data()['conflicts']['type'] );
		$this->assertSame(
			array( 7 ),
			array_column( $result->get_data()['conflicts']['bookings'], 'id' ),
			'A span is checked from its start on the first day to its end on the last.'
		);
	}

	public function test_check_conflicts_reports_the_people_with_a_room_clash_in_one_round(): void {
		// Naming people takes the right to book them by name (#2691).
		$this->caps[] = 'ffc_manage_audiences';
		// The people check used to run only without a room clash, so a booker
		// who overrode the room met the people's clash on a second check (#2243).
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 3 );
		$this->permit( 20, 3, array( 'can_override_conflicts' => 1 ) );
		$this->environment( 10, 20 );
		$this->environment( 11, 20, null, 'Hall' );
		$this->booking( 5, 10, '2026-04-01', '09:00', '10:00' );
		$this->booking( 6, 11, '2026-04-01', '09:30', '10:30', array( 'description' => 'Elsewhere' ) );
		// Booking 5 is the room's clash and also names user 2; booking 6 is
		// in another room and names users 2 and 4.
		$this->member_clashes = array(
			5 => array( 2 ),
			6 => array( 2, 4 ),
		);
		$asked = null;
		Functions\when( 'get_users' )->alias(
			static function ( array $args ) use ( &$asked ) {
				$asked = $args;
				return array( (object) array( 'display_name' => 'Ana' ), (object) array( 'display_name' => 'Caio' ) );
			}
		);

		$result = ( new AudienceRestController() )->check_conflicts(
			$this->make_request(
				array(
					'environment_id' => 10,
					'booking_date'   => '2026-04-01',
					'start_time'     => '09:00',
					'end_time'       => '10:00',
					'audience_ids'   => array(),
					'user_ids'       => array( 2, 4 ),
				)
			)
		);

		$conflicts = $result->get_data()['conflicts'];
		$this->assertSame( 'environment', $conflicts['type'], 'The room clash still decides the type.' );
		$this->assertSame( array( 5 ), array_column( $conflicts['bookings'], 'id' ) );
		$this->assertSame( array( 6 ), array_column( $conflicts['user_bookings'], 'id' ), 'The room\'s own clash is not reported twice.' );
		$this->assertSame( array( 'Ana', 'Caio' ), $conflicts['affected_names'] );
		$this->assertSame( 0, $conflicts['affected_more'] );
		$this->assertSame( array( 2, 4 ), $asked['include'] );
		$this->assertSame( 10, $asked['number'], 'At most ten names.' );
	}

	public function test_check_conflicts_counts_the_people_beyond_the_names_it_shows(): void {
		// Naming people takes the right to book them by name (#2691).
		$this->caps[] = 'ffc_manage_audiences';
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 3 );
		$this->permit( 20, 3 );
		$this->environment( 10, 20 );
		$this->environment( 11, 20, null, 'Hall' );
		$this->booking( 6, 11, '2026-04-01', '09:30', '10:30' );
		$people               = range( 100, 111 );
		$this->member_clashes = array( 6 => $people );
		Functions\when( 'get_users' )->alias(
			static fn( array $args ) => array_map( static fn( int $id ) => (object) array( 'display_name' => 'User ' . $id ), array_slice( $args['include'], 0, $args['number'] ) )
		);

		$conflicts = ( new AudienceRestController() )->check_conflicts(
			$this->make_request(
				array(
					'environment_id' => 10,
					'booking_date'   => '2026-04-01',
					'start_time'     => '09:00',
					'end_time'       => '10:00',
					'audience_ids'   => array(),
					'user_ids'       => $people,
				)
			)
		)->get_data()['conflicts'];

		$this->assertSame( 'user', $conflicts['type'] );
		$this->assertSame( array( 6 ), array_column( $conflicts['bookings'], 'id' ) );
		$this->assertCount( 10, $conflicts['affected_names'] );
		$this->assertSame( 2, $conflicts['affected_more'] );
	}

	/**
	 * A booker who may not book people by name learns how many clash, never
	 * who (#2691).
	 */
	public function test_check_conflicts_tells_an_audience_booker_how_many_not_who(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 3 );
		$this->members[3] = array( 1 );
		$this->permit( 20, 3 );
		$this->environment( 10, 20 );
		$this->environment( 11, 20, null, 'Hall' );
		$this->booking( 6, 11, '2026-04-01', '09:30', '10:30' );
		$this->member_clashes   = array( 6 => array( 2, 4 ) );
		$this->audience_members = array( 2, 4 );
		$names                  = \FreeFormCertificate\Tests\Support\CallLog::record( 'get_users', array() );

		$conflicts = ( new AudienceRestController() )->check_conflicts(
			$this->make_request(
				array(
					'environment_id' => 10,
					'booking_date'   => '2026-04-01',
					'start_time'     => '09:00',
					'end_time'       => '10:00',
					'audience_ids'   => array( 1 ),
					'user_ids'       => array(),
				)
			)
		)->get_data()['conflicts'];

		$this->assertSame( 2, $conflicts['affected_count'] );
		$this->assertArrayNotHasKey( 'affected_names', $conflicts );
		$this->assertSame( array(), $conflicts['affected_users'] ?? array(), 'No account id leaves either.' );
		$this->assertSame( 0, $names->count(), 'No name is looked up.' );
	}

	/**
	 * Naming people takes the right to book them by name, and the probe
	 * refuses before it reads a single booking (#2691).
	 */
	public function test_check_conflicts_refuses_people_named_by_a_booker_who_may_not(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 3 );
		$this->permit( 20, 3 );
		$this->environment( 10, 20 );

		$result = ( new AudienceRestController() )->check_conflicts(
			$this->make_request(
				array(
					'environment_id' => 10,
					'booking_date'   => '2026-04-01',
					'start_time'     => '09:00',
					'end_time'       => '10:00',
					'audience_ids'   => array(),
					'user_ids'       => array( 2, 4 ),
				)
			)
		);

		$this->assertSame( 403, $result->get_status() );
		$this->assertSame( 0, $this->ranWith( 'WHERE environment_id = %d' ), 'No environment conflict query runs.' );
		$this->assertSame( 0, $this->ranWith( 'SELECT DISTINCT b.*' ), 'No member conflict query runs.' );
	}

	public function test_check_conflicts_refuses_more_people_than_the_cap(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 3 );
		$this->caps[] = 'ffc_manage_audiences';
		$userdata     = \FreeFormCertificate\Tests\Support\CallLog::record( 'get_userdata', false );

		$result = ( new AudienceRestController() )->check_conflicts(
			$this->make_request(
				array(
					'environment_id' => 10,
					'booking_date'   => '2026-04-01',
					'start_time'     => '09:00',
					'end_time'       => '10:00',
					'audience_ids'   => array(),
					'user_ids'       => range( 1, AudienceRestController::MAX_PARTICIPANT_IDS + 1 ),
				)
			)
		);

		$this->assertSame( 400, $result->get_status() );
		$this->assertSame( 'too_many_participants', $result->get_data()['code'] );
		$this->assertSame( 0, $userdata->count(), 'The cap is checked before any account is read.' );
	}

	public function test_check_conflicts_refuses_an_invalid_date(): void {
		$result = ( new AudienceRestController() )->check_conflicts(
			$this->make_request(
				array(
					'environment_id' => 10,
					'booking_date'   => '2026-02-30',
					'start_time'     => '09:00',
					'end_time'       => '10:00',
				)
			)
		);

		$this->assertSame( 400, $result->get_status() );
	}

	public function test_check_conflicts_refuses_a_range_over_the_cap_as_the_create_step_does(): void {
		$result = ( new AudienceRestController() )->check_conflicts(
			$this->make_request(
				array(
					'environment_id' => 10,
					'booking_date'   => '2026-07-01',
					'end_date'       => '2026-07-31',
					'start_time'     => '09:00',
					'end_time'       => '10:00',
				)
			)
		);

		$this->assertSame( 400, $result->get_status() );
		$data = $result->get_data();
		$this->assertSame( 'range_too_long', $data['code'] );
		$this->assertStringContainsString( (string) \FreeFormCertificate\Audience\AudienceBookingRules::DEFAULT_MAX_RANGE_DAYS, $data['message'], 'The refusal names the limit, as the create step does (#2243).' );
	}

	public function test_the_range_cap_is_the_configured_setting(): void {
		Functions\when( 'get_option' )->alias(
			function ( $key, $default = false ) {
				if ( \FreeFormCertificate\Audience\AudienceBookingRules::MAX_RANGE_OPTION === $key ) {
					return '60';
				}
				return 'ffc_settings' === $key ? ActivityLogBuffer::ENABLED_SETTINGS : $default;
			}
		);
		$check = fn( string $end ) => ( new AudienceRestController() )->check_conflicts(
			$this->make_request(
				array(
					'environment_id' => 10,
					'booking_date'   => '2026-07-01',
					'end_date'       => $end,
					'start_time'     => '09:00',
					'end_time'       => '10:00',
				)
			)
		);

		// 60 days pass the cap and reach the environment lookup (absent here).
		$this->assertSame( 404, $check( '2026-08-29' )->get_status() );

		$refused = $check( '2026-08-30' );
		$this->assertSame( 400, $refused->get_status() );
		$this->assertSame( 'range_too_long', $refused->get_data()['code'] );
		$this->assertStringContainsString( '60', $refused->get_data()['message'] );
	}

	public function test_the_range_cap_defaults_to_30_and_stays_between_1_and_365(): void {
		$rules = \FreeFormCertificate\Audience\AudienceBookingRules::class;

		$this->assertSame( 30, $rules::max_range_days(), 'No setting saved: 30.' );
		$this->assertSame( 1, $rules::clamp_max_range( '0' ) );
		$this->assertSame( 365, $rules::clamp_max_range( 1000 ) );
		$this->assertSame( 30, $rules::clamp_max_range( 'abc' ), 'Not a number is not a limit.' );
		$this->assertSame( 120, $rules::clamp_max_range( '120' ) );
	}

	// ------------------------------------------------------------------
	// Booking rules for every caller (#1859)
	// ------------------------------------------------------------------

	/**
	 * A booking request for environment 10 on schedule 20, overridable.
	 *
	 * @param array<string, mixed> $overrides Params to change.
	 */
	private function booking_request( array $overrides = array() ): object {
		return $this->make_request(
			array_merge(
				array(
					'environment_id'   => 10,
					'booking_date'     => '2026-04-01',
					'start_time'       => '09:00',
					'end_time'         => '10:00',
					'booking_type'     => 'audience',
					'description'      => 'A sufficiently long description for booking',
					'is_all_day'       => false,
					'audience_ids'     => array( 1 ),
					'user_ids'         => array(),
					'confirm_override' => false,
				),
				$overrides
			)
		);
	}

	/**
	 * A caller on environment 10 (schedule 20) whose space opens 08:00-18:00
	 * every weekday and is closed at weekends.
	 */
	private function given_an_open_space(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		$open = array( 'start' => '08:00', 'end' => '18:00', 'closed' => false );
		$this->environment(
			10,
			20,
			array(
				'sun' => array( 'start' => '08:00', 'end' => '18:00', 'closed' => true ),
				'mon' => $open,
				'tue' => $open,
				'wed' => $open,
				'thu' => $open,
				'fri' => $open,
				'sat' => array( 'start' => '08:00', 'end' => '18:00', 'closed' => true ),
			)
		);
	}

	/**
	 * User 5 holds the audience bypass capability, read through user_can().
	 */
	private function given_the_bypass_capability_for_user_5(): void {
		$this->user_caps[5] = array( 'ffc_bypass_audiences' );
	}

	/**
	 * @return array<string, array{0: array<string, mixed>, 1: string, 2: string}>
	 */
	public function rule_cases(): array {
		return array(
			'closed weekday (a Saturday)' => array( array( 'booking_date' => '2026-04-04' ), 'closed_day', 'closed' ),
			'start before opening'        => array( array( 'start_time' => '07:00', 'end_time' => '09:00' ), 'outside_hours', 'opening hours' ),
			'end after closing'           => array( array( 'start_time' => '17:00', 'end_time' => '19:00' ), 'outside_hours', 'opening hours' ),
			'past date'                   => array( array( 'booking_date' => '2026-02-27' ), 'past_date', 'past' ),
		);
	}

	/**
	 * @dataProvider rule_cases
	 * @param array<string, mixed> $params  Request changes.
	 * @param string               $code    Expected reason code.
	 * @param string               $snippet Part of the message.
	 */
	public function test_a_caller_without_the_bypass_is_refused_on_each_rule( array $params, string $code, string $snippet ): void {
		$this->given_an_open_space();

		$result = ( new AudienceRestController() )->create_booking( $this->booking_request( $params ) );

		$this->assertSame( 400, $result->get_status() );
		$this->assertSame( $code, $result->get_data()['code'] );
		$this->assertStringContainsString( $snippet, $result->get_data()['message'] );
		$this->assertSame( array(), $this->writes, 'Nothing is written.' );
	}

	public function test_a_holiday_refuses_a_caller_without_the_bypass(): void {
		$this->given_an_open_space();
		$this->holidays[] = (object) array( 'schedule_id' => 20, 'holiday_date' => '2026-04-01', 'description' => 'Local' );

		$result = ( new AudienceRestController() )->create_booking( $this->booking_request() );

		$this->assertSame( 400, $result->get_status() );
		$this->assertSame( 'holiday', $result->get_data()['code'] );
		$this->assertSame( array(), $this->writes, 'Nothing is written.' );
	}

	public function test_a_global_holiday_refuses_a_caller_without_the_bypass(): void {
		$this->given_an_open_space();
		$this->global_holidays = array( array( 'date' => '2026-04-01', 'description' => 'National' ) );

		$result = ( new AudienceRestController() )->create_booking( $this->booking_request() );

		$this->assertSame( 400, $result->get_status() );
		$this->assertSame( 'holiday', $result->get_data()['code'] );
	}

	public function test_the_advance_window_is_counted_from_the_site_date(): void {
		$this->given_an_open_space();
		// The site's date, whatever UTC says: a limit of 1 day from 2026-03-31
		// allows 2026-04-01 and refuses 2026-04-02.
		Functions\when( 'current_time' )->justReturn( '2026-03-31' );
		$this->schedules[20]->future_days_limit = '1';
		$this->schedules[20]->admin_bypass      = '1';

		$ctrl = new AudienceRestController();

		$inside = $ctrl->create_booking( $this->booking_request( array( 'booking_date' => '2026-04-01' ) ) );
		$this->assertSame( 201, $inside->get_status() );

		$beyond = $ctrl->create_booking( $this->booking_request( array( 'booking_date' => '2026-04-02' ) ) );
		$this->assertSame( 400, $beyond->get_status() );
		$this->assertSame( 'beyond_window', $beyond->get_data()['code'] );
		$this->assertCount( 1, $this->written( 'insert', 'wp_ffc_audience_bookings' ), 'Only the booking inside the window is written.' );
	}

	public function test_an_inactive_calendar_refuses_every_caller(): void {
		$this->given_an_open_space();
		$this->caps = array( 'ffc_bypass_audiences' );
		$this->given_the_bypass_capability_for_user_5();
		$this->schedules[20]->status = 'inactive';

		$result = ( new AudienceRestController() )->create_booking( $this->booking_request( array( 'confirm_override' => true ) ) );

		$this->assertSame( 400, $result->get_status() );
		$this->assertSame( 'inactive', $result->get_data()['code'] );
		$this->assertSame( array(), $this->writes, 'Nothing is written.' );
	}

	public function test_an_all_day_booking_on_an_open_day_takes_the_opening_window(): void {
		$this->given_an_open_space();
		$this->next_booking_id = 77;

		$result = ( new AudienceRestController() )->create_booking(
			$this->booking_request( array( 'is_all_day' => true, 'start_time' => '00:00', 'end_time' => '23:59' ) )
		);

		$this->assertSame( 201, $result->get_status() );
		$created = $this->written( 'insert', 'wp_ffc_audience_bookings' );
		$this->assertCount( 1, $created );
		$this->assertSame( '08:00', $created[0]['start_time'] );
		$this->assertSame( '18:00', $created[0]['end_time'] );
		$this->assertSame( 1, $created[0]['is_all_day'] );
	}

	public function test_a_bypass_holder_without_the_confirmation_gets_every_reason_and_nothing_is_saved(): void {
		$this->given_an_open_space();
		// The bypass on schedule 20 also lets user 5 override a conflict.
		$this->given_the_bypass_capability_for_user_5();
		$this->holidays[] = (object) array( 'schedule_id' => 20, 'holiday_date' => '2026-04-01', 'description' => 'Local' );
		$this->booking( 99, 10, '2026-04-01', '17:00', '18:00', array( 'description' => 'Earlier' ) );

		$result = ( new AudienceRestController() )->create_booking(
			$this->booking_request( array( 'start_time' => '17:00', 'end_time' => '19:00' ) )
		);

		$this->assertSame( 409, $result->get_status() );
		$data = $result->get_data();
		$this->assertSame( 'override_confirmation_required', $data['code'] );
		$this->assertSame( array( 'holiday', 'outside_hours', 'conflict' ), array_column( $data['reasons'], 'code' ) );
		$this->assertSame( 99, $data['conflicts'][0]['id'] );
		$this->assertSame( array(), $this->writes, 'Nothing is written, not even a transaction.' );
		$this->assertSame( 'active', $this->bookings[99]->status );
	}

	public function test_a_confirmed_override_is_saved_and_logged(): void {
		$this->given_an_open_space();
		$this->given_the_bypass_capability_for_user_5();
		$this->next_booking_id = 55;

		$result = ( new AudienceRestController() )->create_booking(
			$this->booking_request( array( 'booking_date' => '2026-04-04', 'confirm_override' => true ) )
		);

		$this->assertSame( 201, $result->get_status() );
		$this->assertSame( 55, $result->get_data()['booking_id'] );
		$this->assertCount( 1, $this->written( 'insert', 'wp_ffc_audience_bookings' ) );

		$entries = ActivityLogBuffer::entries();
		$this->assertCount( 1, $entries, 'One activity-log line is written.' );
		$this->assertSame( 5, $entries[0]['user_id'] );
		$logged = ActivityLogBuffer::contexts()[0];
		$this->assertSame( 'audience_booking_override', $logged['action'] );
		$this->assertSame( 'warning', $logged['level'] );
		$this->assertSame( 55, $logged['context']['booking_id'] );
		$this->assertSame( array( 'closed_day' ), $logged['context']['reasons'] );
		$this->assertIsInt( $logged['context']['confirmed_at'] );
	}

	public function test_a_bypass_capability_with_the_calendar_toggle_off_gets_every_rule(): void {
		$this->given_an_open_space();
		// The capability is held, but the calendar's Admin bypass is off, so
		// the per-calendar answer is no.
		$this->caps = array( 'ffc_bypass_audiences' );
		$this->given_the_bypass_capability_for_user_5();
		$this->schedules[20]->admin_bypass = '0';

		$result = ( new AudienceRestController() )->create_booking(
			$this->booking_request( array( 'booking_date' => '2026-04-04', 'confirm_override' => true ) )
		);

		$this->assertSame( 400, $result->get_status() );
		$this->assertSame( 'closed_day', $result->get_data()['code'] );
		$this->assertSame( array(), $this->writes, 'Nothing is written.' );
	}

	public function test_the_appointments_bypass_alone_does_not_bypass_audience_rules(): void {
		// `ffc_bypass_appointments` is not read by the audience controller at
		// all (#1859): the only bypass it asks about is the audience one, so a
		// holder of the personal-calendar bypass alone gets every rule.
		$this->caps         = array( 'ffc_bypass_appointments' );
		$this->user_caps[5] = array( 'ffc_bypass_appointments' );

		$this->given_an_open_space();
		$result = ( new AudienceRestController() )->create_booking(
			$this->booking_request( array( 'booking_date' => '2026-04-04', 'confirm_override' => true ) )
		);

		$this->assertSame( 400, $result->get_status() );
		$this->assertSame( 'closed_day', $result->get_data()['code'] );
		$this->assertSame( array(), $this->writes, 'Nothing is written.' );
	}

	public function test_a_confirmed_conflict_override_cancels_the_earlier_booking(): void {
		$this->given_an_open_space();
		$this->permissions = array();
		$this->permit( 20, 5, array( 'can_override_conflicts' => 1 ) );
		$this->booking( 99, 10, '2026-04-01', '09:00', '10:00', array( 'description' => 'Earlier' ) );
		$this->next_booking_id = 56;

		$actions = array();
		Functions\when( 'do_action' )->alias(
			static function ( ...$args ) use ( &$actions ) {
				$actions[] = $args;
			}
		);

		$result = ( new AudienceRestController() )->create_booking(
			$this->booking_request(
				array(
					'confirm_override' => true,
					'override_reason'  => 'The visiting committee needs the room.',
				)
			)
		);

		$this->assertSame( 201, $result->get_status() );
		$this->assertSame( 'The visiting committee needs the room.', $this->bookings[99]->cancellation_reason, 'The operator\'s reason is what the owner reads.' );

		// The writer cancels the overridden booking inside the transaction that
		// inserts this one. Cancelling it after create() never happened,
		// because create() refused on it first.
		$this->assertSame( 'cancelled', $this->bookings[99]->status );
		$this->assertNotSame( '', $this->bookings[99]->cancellation_reason );
		$order = array_map(
			static function ( array $write ): string {
				if ( 'query' === $write[0] ) {
					return (string) $write[2];
				}
				return $write[0] . ' ' . $write[1] . ( 'update' === $write[0] ? ' #' . $write[2]['where']['id'] : '' );
			},
			$this->writes
		);
		$this->assertSame(
			array(
				'START TRANSACTION',
				'update wp_ffc_audience_bookings #99',
				'insert wp_ffc_audience_bookings',
				// The participants are written before the commit (#2243).
				'insert wp_ffc_audience_booking_audiences',
				'COMMIT',
			),
			$order
		);

		$overridden = array_values(
			array_filter(
				$actions,
				static fn( array $a ): bool => 'ffc_audience_booking_overridden' === $a[0]
			)
		);
		$this->assertCount( 1, $overridden );
		$this->assertSame( 99, $overridden[0][1] );
		$this->assertSame( 56, $overridden[0][2] );
		$this->assertSame( array(), $overridden[0][4], 'A one-day booking that clashes is cancelled whole.' );

		$this->assertCount( 1, ActivityLogBuffer::entries(), 'The confirmed override is logged once.' );
	}

	public function test_an_override_asks_for_a_reason_and_refuses_one_too_short(): void {
		// The people who lose days are told why, in the operator's words (#2243).
		$this->given_an_open_space();
		$this->permissions = array();
		$this->permit( 20, 5, array( 'can_override_conflicts' => 1 ) );
		$this->booking( 99, 10, '2026-04-01', '09:00', '10:00' );

		$asked = ( new AudienceRestController() )->create_booking( $this->booking_request() );
		$this->assertSame( 409, $asked->get_status() );
		$this->assertSame(
			array(
				'min' => AudienceBookingRules::OVERRIDE_REASON_MIN,
				'max' => AudienceBookingRules::OVERRIDE_REASON_MAX,
			),
			$asked->get_data()['reason_required']
		);

		$refused = ( new AudienceRestController() )->create_booking(
			$this->booking_request(
				array(
					'confirm_override' => true,
					'override_reason'  => 'Because',
				)
			)
		);
		$this->assertSame( 400, $refused->get_status() );
		$this->assertSame( 'override_reason_required', $refused->get_data()['code'] );
		$this->assertSame( array(), $this->writes, 'Nothing is written or cancelled.' );
		$this->assertSame( 'active', $this->bookings[99]->status );
	}

	public function test_an_override_takes_only_the_clashing_day_of_a_range(): void {
		// A five-day course overridden on its third day keeps the other four,
		// with their attendance and invitations (#2243).
		$this->given_an_open_space();
		$this->permissions = array();
		$this->permit( 20, 5, array( 'can_override_conflicts' => 1 ) );
		$this->booking(
			99,
			10,
			'2026-03-30',
			'09:00',
			'10:00',
			array(
				'end_date'  => '2026-04-03',
				'time_mode' => 'daily',
			)
		);
		$this->next_booking_id = 56;

		$actions = array();
		Functions\when( 'do_action' )->alias(
			static function ( ...$args ) use ( &$actions ) {
				$actions[] = $args;
			}
		);

		$result = ( new AudienceRestController() )->create_booking(
			$this->booking_request(
				array(
					'confirm_override' => true,
					'override_reason'  => 'The visiting committee needs the room.',
				)
			)
		);

		$this->assertSame( 201, $result->get_status() );
		$this->assertSame( 'active', $this->bookings[99]->status, 'The earlier booking stands.' );
		$this->assertSame( '["2026-04-01"]', $this->bookings[99]->skipped_dates );
		$this->assertSame(
			array( '2026-03-30', '2026-03-31', '2026-04-02', '2026-04-03' ),
			AudienceBookingRules::booked_days( '2026-03-30', '2026-04-03', $this->bookings[99]->skipped_dates )
		);

		$overridden = array_values(
			array_filter(
				$actions,
				static fn( array $a ): bool => 'ffc_audience_booking_overridden' === $a[0]
			)
		);
		$this->assertCount( 1, $overridden );
		$this->assertSame( 'The visiting committee needs the room.', $overridden[0][3] );
		$this->assertSame( array( '2026-04-01' ), $overridden[0][4] );

		$logged = ActivityLogBuffer::contexts()[0]['context'];
		$this->assertSame( array(), $logged['cancelled_bookings'] );
		$this->assertSame( array( 99 => array( '2026-04-01' ) ), $logged['trimmed_bookings'] );
	}

	public function test_a_conflict_without_override_permission_is_refused(): void {
		$this->given_an_open_space();
		$this->booking( 99, 10, '2026-04-01', '09:00', '10:00' );

		$result = ( new AudienceRestController() )->create_booking( $this->booking_request( array( 'confirm_override' => true ) ) );

		$this->assertSame( 400, $result->get_status() );
		$this->assertSame( 'conflict', $result->get_data()['code'] );
		$this->assertSame( array(), $this->writes, 'Nothing is written or cancelled.' );
		$this->assertSame( 'active', $this->bookings[99]->status );
	}

	public function test_get_bookings_for_a_whole_calendar_reports_each_space_and_the_shared_closures(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 5 );

		$open   = array( 'start' => '08:00', 'end' => '18:00', 'closed' => false );
		$closed = array( 'start' => '08:00', 'end' => '18:00', 'closed' => true );
		// Space 10 is closed at weekends; space 11 opens on Saturday.
		$this->environment( 10, 20, array( 'sun' => $closed, 'mon' => $open, 'tue' => $open, 'wed' => $open, 'thu' => $open, 'fri' => $open, 'sat' => $closed ) );
		$this->environment( 11, 20, array( 'sun' => $closed, 'mon' => $open, 'tue' => $open, 'wed' => $open, 'thu' => $open, 'fri' => $open, 'sat' => $open ) );
		$this->holidays[] = (object) array( 'schedule_id' => 20, 'holiday_date' => '2026-04-21', 'description' => 'Local' );
		// Outside the month: not reported.
		$this->holidays[] = (object) array( 'schedule_id' => 20, 'holiday_date' => '2026-05-01', 'description' => 'Later' );

		$data = ( new AudienceRestController() )->get_bookings(
			$this->make_request(
				array(
					'start_date'     => '2026-04-01',
					'end_date'       => '2026-04-30',
					'schedule_id'    => 20,
					'environment_id' => null,
				)
			)
		)->get_data();

		$this->assertSame( array( 0 ), $data['closed_weekdays'], 'Saturday stays open: one space opens on it.' );
		$this->assertSame( array( 10, 11 ), array_column( $data['environments'], 'id' ) );
		$this->assertSame( array( 0, 6 ), $data['environments'][0]['closed_weekdays'] );
		$this->assertSame( array( 0 ), $data['environments'][1]['closed_weekdays'] );
		$this->assertSame( array( 'start' => '08:00', 'end' => '18:00' ), $data['environments'][1]['hours'][6] );
		$this->assertSame( array( '2026-04-21' ), $data['schedule_holidays']['20'] );
		$this->assertContains( '2026-04-21', array_column( $data['holidays'], 'holiday_date' ) );
		$this->assertNotContains( '2026-05-01', array_column( $data['holidays'], 'holiday_date' ) );
	}

	// ------------------------------------------------------------------
	// Booking shape per calendar (#2404)
	// ------------------------------------------------------------------

	/**
	 * Space 10 opens at different hours on Wednesday, Thursday and Friday, so
	 * a whole day is visibly each day's own window.
	 */
	private function given_a_space_with_hours_by_day(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		$closed = array( 'start' => '08:00', 'end' => '18:00', 'closed' => true );
		$open   = array( 'start' => '08:00', 'end' => '18:00', 'closed' => false );
		$this->environment(
			10,
			20,
			array(
				'sun' => $closed,
				'mon' => $open,
				'tue' => $open,
				'wed' => array( 'start' => '07:00', 'end' => '19:00', 'closed' => false ),
				'thu' => $open,
				'fri' => array( 'start' => '09:00', 'end' => '17:00', 'closed' => false ),
				'sat' => $closed,
			)
		);
	}

	/**
	 * A conflict check on space 10 as user 5, who may book there.
	 *
	 * @param array<string, mixed> $params Request parameters over the defaults.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private function check_shape( array $params ) {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		$this->permit( 20, 5 );

		return ( new AudienceRestController() )->check_conflicts(
			$this->make_request(
				array_merge(
					array(
						'environment_id' => 10,
						'booking_date'   => '2026-04-01',
						'start_time'     => '09:00',
						'end_time'       => '10:00',
						'audience_ids'   => array(),
						'user_ids'       => array(),
					),
					$params
				)
			)
		);
	}

	public function test_the_check_refuses_a_range_on_a_calendar_without_multi_day(): void {
		$this->given_an_open_space();
		$this->schedules[20]->allow_multi_day = '0';

		$result = $this->check_shape( array( 'end_date' => '2026-04-03' ) );

		$this->assertSame( 400, $result->get_status() );
		$this->assertSame( 'single_day_only', $result->get_data()['code'] ?? null );
	}

	public function test_the_check_reads_a_calendar_without_time_selection_as_the_whole_day(): void {
		// The form sends 09:00-10:00; the booking will take Wednesday's
		// 07:00-19:00, so a booking at 07:00 clashes.
		$this->given_a_space_with_hours_by_day();
		$this->schedules[20]->allow_time_selection = '0';
		$this->booking( 7, 10, '2026-04-01', '07:00', '08:00' );

		$result = $this->check_shape( array() );

		$this->assertSame( 'environment', $result->get_data()['conflicts']['type'] );
		$this->assertSame( array( 7 ), array_column( $result->get_data()['conflicts']['bookings'], 'id' ) );
	}

	public function test_the_check_gives_an_all_day_booking_the_space_window_not_the_whole_clock(): void {
		// The form sends 00:00-23:59 for all day; the booking stores the
		// opening window, so a booking before the space opens does not clash.
		$this->given_a_space_with_hours_by_day();
		$this->booking( 7, 10, '2026-04-01', '06:00', '06:30' );

		$result = $this->check_shape(
			array(
				'is_all_day' => true,
				'start_time' => '00:00',
				'end_time'   => '23:59',
			)
		);

		$this->assertSame( 'none', $result->get_data()['conflicts']['type'] );
	}

	public function test_the_check_reads_a_whole_day_range_with_each_days_window(): void {
		// Thursday opens 08:00-18:00: a booking at 18:30 on Thursday is clear,
		// one at 18:30 on Wednesday (open until 19:00) clashes.
		$this->given_a_space_with_hours_by_day();
		$this->booking( 7, 10, '2026-04-01', '18:30', '18:45' );
		$this->booking( 8, 10, '2026-04-02', '18:30', '18:45' );

		$result = $this->check_shape(
			array(
				'is_all_day' => true,
				'end_date'   => '2026-04-03',
				'start_time' => '00:00',
				'end_time'   => '23:59',
			)
		);

		$this->assertSame( array( 7 ), array_column( $result->get_data()['conflicts']['bookings'], 'id' ) );
	}

	public function test_a_calendar_without_multi_day_refuses_a_range_and_writes_nothing(): void {
		$this->given_an_open_space();
		$this->schedules[20]->allow_multi_day = '0';

		$result = ( new AudienceRestController() )->create_booking(
			$this->booking_request( array( 'end_date' => '2026-04-03' ) )
		);

		$this->assertSame( 400, $result->get_status() );
		$this->assertSame( 'single_day_only', $result->get_data()['code'] ?? null );
		$this->assertSame( array(), $this->bookings, 'nothing is written' );
	}

	public function test_a_calendar_without_multi_day_still_takes_a_single_day(): void {
		$this->given_an_open_space();
		$this->schedules[20]->allow_multi_day = '0';

		$result = ( new AudienceRestController() )->create_booking( $this->booking_request() );

		$this->assertSame( 201, $result->get_status() );
	}

	public function test_a_calendar_without_time_selection_books_the_whole_day_whatever_hours_are_sent(): void {
		$this->given_a_space_with_hours_by_day();
		$this->schedules[20]->allow_time_selection = '0';

		$result = ( new AudienceRestController() )->create_booking(
			$this->booking_request( array( 'start_time' => '09:00', 'end_time' => '10:00' ) )
		);

		$this->assertSame( 201, $result->get_status() );
		$row = end( $this->bookings );
		$this->assertSame( 1, (int) $row->is_all_day );
		$this->assertSame( array( '07:00', '19:00' ), array( substr( $row->start_time, 0, 5 ), substr( $row->end_time, 0, 5 ) ), 'Wednesday\'s opening window' );
	}

	public function test_a_whole_day_range_is_a_span_giving_each_day_its_own_window(): void {
		$this->given_a_space_with_hours_by_day();

		$result = ( new AudienceRestController() )->create_booking(
			$this->booking_request( array( 'is_all_day' => true, 'end_date' => '2026-04-03' ) )
		);

		$this->assertSame( 201, $result->get_status(), 'an all-day booking may cover several days now' );
		$row = end( $this->bookings );
		$this->assertSame( 'span', $row->time_mode );
		$this->assertSame( '2026-04-03', $row->end_date );
		$this->assertSame( 1, (int) $row->is_all_day );
		$this->assertSame(
			array(
				'2026-04-01' => array( 'start_time' => '07:00', 'end_time' => '19:00' ),
				'2026-04-02' => array( 'start_time' => '08:00', 'end_time' => '18:00' ),
				'2026-04-03' => array( 'start_time' => '09:00', 'end_time' => '17:00' ),
			),
			\FreeFormCertificate\Audience\AudienceBookingRules::day_times_map( $row )
		);
	}

	public function test_a_whole_day_range_ending_on_a_skipped_day_ends_with_the_last_day_it_books(): void {
		$this->given_a_space_with_hours_by_day();

		// Wed 1 to Sat 4 April, skipping Saturday, which the space closes.
		$result = ( new AudienceRestController() )->create_booking(
			$this->booking_request( array( 'is_all_day' => true, 'end_date' => '2026-04-04', 'skip_blocked' => true ) )
		);

		$this->assertSame( 201, $result->get_status() );
		$row = end( $this->bookings );
		$this->assertSame( '17:00', substr( $row->end_time, 0, 5 ), 'Friday\'s closing, not the closed Saturday\'s 23:59' );
		$this->assertSame( array( 'start_time' => '09:00', 'end_time' => '17:00' ), \FreeFormCertificate\Audience\AudienceBookingRules::day_times_map( $row )['2026-04-03'] );
	}

	public function test_without_time_selection_a_range_is_whole_days_too(): void {
		$this->given_a_space_with_hours_by_day();
		$this->schedules[20]->allow_time_selection = '0';

		$result = ( new AudienceRestController() )->create_booking(
			$this->booking_request( array( 'end_date' => '2026-04-02', 'time_mode' => 'daily' ) )
		);

		$this->assertSame( 201, $result->get_status() );
		$row = end( $this->bookings );
		$this->assertSame( 'span', $row->time_mode );
		$this->assertSame( array( 'start_time' => '08:00', 'end_time' => '18:00' ), \FreeFormCertificate\Audience\AudienceBookingRules::day_times_map( $row )['2026-04-02'] );
	}

	// ------------------------------------------------------------------
	// Ranges (#1946 AC5): a clash on any day, and the end date's order
	// ------------------------------------------------------------------

	public function test_a_range_clashing_on_its_last_day_is_refused_and_names_that_day(): void {
		$this->given_an_open_space();
		// Wed 1 to Fri 3 April: the first two days are free, the last is taken.
		$this->booking( 99, 10, '2026-04-03', '09:00', '10:00', array( 'description' => 'Earlier' ) );

		$result = ( new AudienceRestController() )->create_booking(
			$this->booking_request( array( 'end_date' => '2026-04-03' ) )
		);

		$this->assertSame( 400, $result->get_status() );
		$this->assertSame( 'conflict', $result->get_data()['code'] );
		$this->assertSame( array( '2026-04-03' ), $result->get_data()['colliding_dates'] );
		$this->assertSame( array(), $this->writes, 'Nothing is written.' );
	}

	public function test_a_range_clashing_on_one_day_with_override_permission_asks_to_confirm_and_names_the_day(): void {
		$this->given_an_open_space();
		$this->permissions = array();
		$this->permit( 20, 5, array( 'can_override_conflicts' => 1 ) );
		$this->booking( 99, 10, '2026-04-02', '09:00', '10:00', array( 'description' => 'Earlier' ) );

		$result = ( new AudienceRestController() )->create_booking(
			$this->booking_request( array( 'end_date' => '2026-04-03' ) )
		);

		$this->assertSame( 409, $result->get_status() );
		$this->assertSame( 'override_confirmation_required', $result->get_data()['code'] );
		$this->assertSame( array( '2026-04-02' ), $result->get_data()['colliding_dates'] );
		$this->assertSame( array(), $this->writes, 'Nothing is written.' );
	}

	public function test_a_range_that_ends_before_it_starts_is_refused_before_anything_is_checked(): void {
		$this->given_an_open_space();

		$result = ( new AudienceRestController() )->create_booking(
			$this->booking_request(
				array(
					'booking_date' => '2026-04-03',
					'end_date'     => '2026-04-01',
				)
			)
		);

		$this->assertSame( 400, $result->get_status() );
		$this->assertStringContainsString( 'on or after the start date', $result->get_data()['message'] );
		$this->assertSame( 0, $this->ranWith( 'WHERE environment_id = %d' ), 'No conflict query runs.' );
		$this->assertSame( array(), $this->writes, 'Nothing is written.' );
	}

	public function test_a_range_with_an_unreadable_end_date_is_refused(): void {
		$this->given_an_open_space();

		$result = ( new AudienceRestController() )->create_booking(
			$this->booking_request( array( 'end_date' => '2026-02-31' ) )
		);

		$this->assertSame( 400, $result->get_status() );
		$this->assertStringContainsString( 'on or after the start date', $result->get_data()['message'] );
		$this->assertSame( array(), $this->writes, 'Nothing is written.' );
	}

	// ------------------------------------------------------------------
	// Authorization and integrity (#2243)
	// ------------------------------------------------------------------

	public function test_a_member_cannot_book_for_an_audience_they_do_not_belong_to(): void {
		$this->given_an_open_space();
		$this->audiences[2] = (object) array( 'id' => 2, 'name' => 'Other', 'color' => '#000000', 'parent_id' => null, 'status' => 'active' );

		$result = ( new AudienceRestController() )->create_booking( $this->booking_request( array( 'audience_ids' => array( 2 ) ) ) );

		$this->assertSame( 403, $result->get_status() );
		$this->assertStringContainsString( 'audiences you belong to', $result->get_data()['message'] );
		$this->assertSame( array(), $this->written( 'insert', 'wp_ffc_audience_bookings' ) );
	}

	public function test_an_audience_that_does_not_exist_is_refused(): void {
		$this->given_an_open_space();

		$result = ( new AudienceRestController() )->create_booking( $this->booking_request( array( 'audience_ids' => array( 77 ) ) ) );

		$this->assertSame( 400, $result->get_status() );
		$this->assertStringContainsString( 'does not exist', $result->get_data()['message'] );
	}

	public function test_an_individual_booking_needs_the_right_to_manage_audiences(): void {
		$this->given_an_open_space();
		$request = $this->booking_request( array( 'booking_type' => 'individual', 'audience_ids' => array(), 'user_ids' => array( 8 ) ) );

		$result = ( new AudienceRestController() )->create_booking( $request );

		$this->assertSame( 403, $result->get_status() );
		$this->assertStringContainsString( 'individual users', $result->get_data()['message'] );

		$this->caps = array( 'ffc_manage_audiences' );
		$result     = ( new AudienceRestController() )->create_booking( $request );

		$this->assertSame( 201, $result->get_status() );
	}

	public function test_a_bypass_holder_may_book_any_existing_audience(): void {
		$this->given_an_open_space();
		$this->caps         = array( 'ffc_bypass_audiences' );
		$this->audiences[2] = (object) array( 'id' => 2, 'name' => 'Other', 'color' => '#000000', 'parent_id' => null, 'status' => 'active' );

		$result = ( new AudienceRestController() )->create_booking( $this->booking_request( array( 'audience_ids' => array( 2 ) ) ) );

		$this->assertSame( 201, $result->get_status() );
	}

	public function test_a_manager_may_book_any_existing_audience(): void {
		$this->given_an_open_space();
		// The Audience Calendars Manager: no bypass, the right to manage audiences (#3199).
		$this->caps         = array( 'ffc_manage_audiences' );
		$this->audiences[2] = (object) array( 'id' => 2, 'name' => 'Other', 'color' => '#000000', 'parent_id' => null, 'status' => 'active' );

		$result = ( new AudienceRestController() )->create_booking( $this->booking_request( array( 'audience_ids' => array( 2 ) ) ) );

		$this->assertSame( 201, $result->get_status() );
		$this->assertCount( 1, $this->written( 'insert', 'wp_ffc_audience_bookings' ) );
	}

	public function test_a_range_longer_than_thirty_days_is_refused_with_the_limit(): void {
		$this->given_an_open_space();

		$result = ( new AudienceRestController() )->create_booking( $this->booking_request( array( 'end_date' => '2026-05-01' ) ) );

		$this->assertSame( 400, $result->get_status() );
		$this->assertStringContainsString( 'at most 30 consecutive days', $result->get_data()['message'] );
	}

	public function test_an_absurd_end_date_is_refused_without_walking_the_days(): void {
		$this->given_an_open_space();

		$result = ( new AudienceRestController() )->create_booking( $this->booking_request( array( 'end_date' => '9999-12-31' ) ) );

		$this->assertSame( 400, $result->get_status() );
		$this->assertSame( array(), $this->preparedWith( 'FOR UPDATE' ) );
	}

	public function test_a_second_cancel_is_refused_and_fires_nothing(): void {
		$this->environment( 10, 20 );
		$this->booking( 1, 10, '2026-04-01', '09:00', '10:00' );
		$this->cancelled_by_another_request = true;
		$actions                            = CallLog::record( 'do_action' );

		$result = ( new AudienceRestController() )->cancel_booking( $this->make_request( array( 'id' => 1, 'reason' => 'Cannot attend anymore' ) ) );

		$this->assertSame( 400, $result->get_status() );
		$this->assertStringContainsString( 'already cancelled', $result->get_data()['message'] );
		$this->assertSame( 0, $actions->count() );
	}

	public function test_the_month_read_is_rate_limited_for_a_logged_in_member_too(): void {
		$this->read_limit_on = true;
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 3 );
		// The account's minute counter already holds the default cap.
		Functions\when( 'get_transient' )->alias( static fn( $key ) => 1 === preg_match( '/_minute_\d+$/', (string) $key ) ? 30 : false );
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'wp_unslash' )->returnArg();
		$_SERVER['REMOTE_ADDR'] = '203.0.113.5';

		$result = ( new AudienceRestController() )->get_bookings(
			$this->make_request(
				array(
					'start_date' => '2026-07-01',
					'end_date'   => '2026-07-31',
				)
			)
		);
		unset( $_SERVER['REMOTE_ADDR'] );

		$this->assertSame( 429, $result->get_status() );
		$this->assertSame( 'rate_limit_exceeded', $result->get_data()['code'] );
		// What is left of the minute (#2339).
		$retry = (int) $result->get_headers()['Retry-After'];
		$this->assertGreaterThanOrEqual( 1, $retry );
		$this->assertLessThanOrEqual( 60, $retry );
		$this->assertSame( array(), $this->preparedWith( 'ffc_audience_bookings' ), 'A refused read reaches no booking.' );
	}

	public function test_the_month_read_refuses_a_span_above_sixty_two_days(): void {
		$result = ( new AudienceRestController() )->get_bookings(
			$this->make_request( array( 'start_date' => '2026-01-01', 'end_date' => '2026-03-04' ) )
		);

		$this->assertSame( 400, $result->get_status() );
		$this->assertSame( 0, $this->ranWith( 'SELECT b.*' ) );
	}

	public function test_the_month_read_refuses_an_invalid_date(): void {
		$result = ( new AudienceRestController() )->get_bookings(
			$this->make_request( array( 'start_date' => '2026-02-30', 'end_date' => '2026-03-04' ) )
		);

		$this->assertSame( 400, $result->get_status() );
	}

	public function test_the_month_read_loads_every_booking_audience_in_one_query(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		$this->environment( 10, 20 );
		$this->booking( 1, 10, '2026-04-01', '09:00', '10:00' );
		$this->booking( 2, 10, '2026-04-02', '09:00', '10:00' );
		$this->booking( 3, 10, '2026-04-03', '09:00', '10:00' );

		$result = ( new AudienceRestController() )->get_bookings(
			$this->make_request( array( 'start_date' => '2026-04-01', 'end_date' => '2026-04-30' ) )
		);

		$this->assertCount( 3, $result->get_data()['bookings'] );
		$this->assertSame( 1, $this->ranWith( 'ba.booking_id IN (' ) );
		$this->assertSame( 0, $this->ranWith( 'WHERE ba.booking_id = %d' ) );
		// The readable calendars are filtered in the query.
		$this->assertCount( 1, $this->preparedWith( 'e.schedule_id IN (' ) );
	}
}
