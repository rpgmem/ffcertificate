<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use FreeFormCertificate\Audience\AudienceActivator;

/**
 * Tests for AudienceActivator: table creation, capabilities registration,
 * migration, table status reporting, and drop operations.
 *
 * @covers \FreeFormCertificate\Audience\AudienceActivator
 */
class AudienceActivatorTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/** @var Mockery\MockInterface */
	private $wpdb;

	/**
	 * The UPDATE statements the check-in default sent, in order.
	 *
	 * @var list<string>
	 */
	private array $checkin_updates = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		// Several methods this class reaches are deprecated (#2089) and emit
		// the notice; stub it so each test chooses the branch rather than
		// inheriting it from an earlier class.
		\Brain\Monkey\Functions\when( '_deprecated_function' )->justReturn( null );

		global $wpdb;
		$wpdb = Mockery::mock( 'wpdb' )->makePartial();
		$wpdb->prefix = 'wp_';
		$wpdb->last_error = '';
		$this->wpdb = $wpdb;

		// Default wpdb stubs
		$this->wpdb->shouldReceive( 'get_charset_collate' )
			->andReturn( 'DEFAULT CHARSET utf8mb4' )
			->byDefault();
		$this->wpdb->shouldReceive( 'prepare' )
			->andReturnUsing( function () {
				$args = func_get_args();
				$sql  = $args[0];
				for ( $i = 1; $i < count( $args ); $i++ ) {
					$val = is_string( $args[ $i ] ) ? "'{$args[$i]}'" : (string) $args[ $i ];
					$sql = preg_replace( '/%[sidf]/', $val, $sql, 1 );
				}
				return $sql;
			} )
			->byDefault();
		// Default: all tables exist — return the queried table name
		$this->wpdb->shouldReceive( 'get_var' )
			->andReturnUsing( function ( $query ) {
				if ( preg_match( "/SHOW TABLES LIKE\s+'([^']+)'/", $query, $m ) ) {
					return $m[1];
				}
				return null;
			} )
			->byDefault();
		$this->wpdb->shouldReceive( 'get_results' )
			->andReturn( [] )
			->byDefault();
		$this->wpdb->shouldReceive( 'query' )
			->andReturn( 1 )
			->byDefault();

		// Default WP function stubs
		Functions\when( 'dbDelta' )->justReturn( [] );
		Functions\when( 'get_role' )->justReturn( null );

		// This activator's chain became guarded by `FFC_VERSION` (#1231), so it
		// reads and writes a version option. The value returned here is
		// DIFFERENT from `FFC_VERSION` on purpose: these tests exercise the
		// chain's body, which only runs when the guard does not match.
		Functions\when( 'get_option' )->justReturn( '' );
		Functions\when( 'update_option' )->justReturn( true );

		// `get_role()` resolved here only because some OTHER test in the process
		// had stubbed it first — the order-dependence CLAUDE.md warns about, and
		// it bit as soon as `maybe_migrate()` grew a `get_role( 'subscriber' )`
		// call (#1302). Pinned, so the branch taken is the one this file
		// decides; individual tests override it with their own alias.
		Functions\when( 'get_role' )->justReturn( null );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	// ==================================================================
	// create_tables() — schedules table
	// ==================================================================

	public function test_create_tables_creates_schedules_table(): void {
		$this->wpdb->shouldReceive( 'get_var' )
			->andReturnUsing( function ( $query ) {
				if ( stripos( $query, 'SHOW TABLES LIKE' ) !== false
					&& stripos( $query, 'ffc_audience_schedules' ) !== false
				) {
					return null;
				}
				if ( stripos( $query, 'SHOW TABLES LIKE' ) !== false ) {
					return preg_match( "/SHOW TABLES LIKE\s+'([^']+)'/", $query, $tm ) ? $tm[1] : 'existing_table';
				}
				return null;
			} );

		$delta_sqls = [];
		Functions\when( 'dbDelta' )->alias( function ( $sql ) use ( &$delta_sqls ) {
			$delta_sqls[] = $sql;
		} );

		AudienceActivator::create_tables();

		$schedules_delta = array_filter( $delta_sqls, function ( $sql ) {
			return stripos( $sql, 'ffc_audience_schedules' ) !== false;
		} );

		$this->assertNotEmpty( $schedules_delta, 'dbDelta should be called with schedules table SQL' );
		$found_sql = reset( $schedules_delta );
		$this->assertStringContainsString( 'CREATE TABLE', $found_sql );
		$this->assertStringContainsString( 'visibility', $found_sql );
	}

	// ==================================================================
	// create_tables() — all 9 tables
	// ==================================================================

	public function test_create_tables_creates_all_tables_when_none_exist(): void {
		// No tables exist
		$this->wpdb->shouldReceive( 'get_var' )
			->andReturnUsing( function ( $query ) {
				if ( stripos( $query, 'SHOW TABLES LIKE' ) !== false ) {
					return null;
				}
				return null;
			} );

		$delta_count = 0;
		Functions\when( 'dbDelta' )->alias( function () use ( &$delta_count ) {
			$delta_count++;
		} );

		AudienceActivator::create_tables();

		$this->assertSame( 16, $delta_count, 'dbDelta should be called 16 times for 16 audience tables' );
	}

	// ==================================================================
	// create_tables() — skips existing tables
	// ==================================================================

	public function test_create_tables_skips_existing_tables(): void {
		// Default setup: all tables exist

		$delta_called = false;
		Functions\when( 'dbDelta' )->alias( function () use ( &$delta_called ) {
			$delta_called = true;
		} );

		AudienceActivator::create_tables();

		$this->assertFalse( $delta_called, 'dbDelta should not be called when all tables already exist' );
	}

	// ==================================================================
	// register_capabilities() — ffc_end_user role
	// ==================================================================

	public function test_register_capabilities_adds_to_ffc_user_role(): void {
		$ffc_user_role = new \WP_Role();

		Functions\when( 'get_role' )->alias( function ( $role ) use ( $ffc_user_role ) {
			if ( $role === 'ffc_end_user' ) {
				return $ffc_user_role;
			}
			return null;
		} );

		AudienceActivator::register_capabilities();

		$this->assertArrayHasKey( 'ffc_view_own_audience_bookings', $ffc_user_role->capabilities );
		$this->assertTrue( $ffc_user_role->capabilities['ffc_view_own_audience_bookings'] );
	}

	// ==================================================================
	// register_capabilities() — never WordPress's own roles
	// ==================================================================

	/**
	 * The inversion of the test this replaces (#1302).
	 *
	 * It used to assert that `subscriber` RECEIVES `ffc_view_own_audience_bookings`
	 * — which was true, and was the defect: an FFC capability on a role
	 * WordPress owns, on every install from activation, reaching every
	 * subscriber whether or not they belong to any audience.
	 *
	 * What it was covering is that only the self-join route granted the
	 * capability; the admin-side paths did not.
	 * `AudienceWriter::add_member()` now grants it at the single point all of
	 * them pass through, so membership carries it.
	 */
	public function test_register_capabilities_never_touches_a_wordpress_role(): void {
		$roles = array(
			'subscriber'    => new \WP_Role(),
			'editor'        => new \WP_Role(),
			'administrator' => new \WP_Role(),
			'ffc_end_user'  => new \WP_Role(),
		);

		Functions\when( 'get_role' )->alias(
			function ( $role ) use ( $roles ) {
				return $roles[ $role ] ?? null;
			}
		);

		AudienceActivator::register_capabilities();

		foreach ( array( 'subscriber', 'editor', 'administrator' ) as $core_role ) {
			$this->assertSame(
				array(),
				$roles[ $core_role ]->capabilities,
				sprintf( '%s belongs to WordPress; an ffc_ capability there outlives any reason for it.', $core_role )
			);
		}

		// The FFC role still gets it — that is what the role is for, and it is
		// what makes `grant_audience_capabilities()` a no-op for FFC users
		// rather than a redundant per-user grant.
		$this->assertTrue( $roles['ffc_end_user']->capabilities['ffc_view_own_audience_bookings'] );
	}

	// ==================================================================
	// register_capabilities() — handles missing roles
	// ==================================================================

	public function test_register_capabilities_handles_missing_roles(): void {
		// Every managed role is absent on this site. The guard must hold, and
		// the routine must still have consulted each role it manages — an empty
		// consult list would mean the grant silently stopped happening.
		$consulted = array();
		Functions\when( 'get_role' )->alias(
			static function ( $slug ) use ( &$consulted ) {
				$consulted[] = (string) $slug;
				return null;
			}
		);

		AudienceActivator::register_capabilities();

		$this->assertSame(
			array( 'ffc_end_user' ),
			$consulted,
			'The booking cap is granted to exactly one role, and it is ours (#1302).'
		);
	}

	// ==================================================================
	// drop_tables()
	// ==================================================================

	// ==================================================================
	// get_tables_status() — all exist
	// ==================================================================

	// ==================================================================
	// get_tables_status() — none exist
	// ==================================================================

	// ==================================================================
	// maybe_migrate() — runs when tables exist
	// ==================================================================

	public function test_maybe_migrate_runs_migrations_when_table_exists(): void {
		// Schedules table exists, audiences table exists
		$this->wpdb->shouldReceive( 'get_var' )
			->andReturnUsing( function ( $query ) {
				if ( stripos( $query, 'SHOW TABLES LIKE' ) !== false ) {
					return preg_match( "/SHOW TABLES LIKE\s+'([^']+)'/", $query, $tm ) ? $tm[1] : 'existing_table';
				}
				return null;
			} );

		// column_exists returns empty (columns missing) to trigger migration
		$this->wpdb->shouldReceive( 'get_results' )
			->andReturn( [] );

		$query_calls = [];
		$this->wpdb->shouldReceive( 'query' )
			->andReturnUsing( function ( $query ) use ( &$query_calls ) {
				$query_calls[] = $query;
				return 1;
			} );

		// The email-token migration (#653) runs from maybe_migrate(); mark it
		// already done so it short-circuits and this test stays focused on the
		// schema ALTERs.
		Functions\when( 'get_option' )->justReturn( 1 );

		AudienceActivator::maybe_migrate();

		// Should have issued ALTER TABLE queries for column additions
		$alter_queries = array_filter( $query_calls, function ( $q ) {
			return stripos( $q, 'ALTER TABLE' ) !== false;
		} );

		$this->assertNotEmpty( $alter_queries, 'Migration should execute ALTER TABLE queries when tables exist' );
	}

	// ==================================================================
	// maybe_migrate() — columns heal on their own revision (#1918)
	// ==================================================================

	/**
	 * An established install whose `FFC_VERSION` gate is current (the testes
	 * site between releases) and whose `ffc_audiences` lacks the two
	 * tree-access columns: the next request adds them and records the
	 * revision, and the request after that sends nothing at all.
	 */
	public function test_tree_access_columns_heal_on_the_same_version_then_stop(): void {
		$options = array(
			'ffc_audience_schema_version' => FFC_VERSION,
		);
		Functions\when( 'get_option' )->alias(
			static function ( string $key, $default_value = false ) use ( &$options ) {
				return $options[ $key ] ?? $default_value;
			}
		);
		Functions\when( 'update_option' )->alias(
			static function ( string $key, $value ) use ( &$options ): bool {
				$options[ $key ] = $value;
				return true;
			}
		);

		$queries = array();
		$this->wpdb->shouldReceive( 'get_var' )->andReturnUsing(
			static function ( $query ) use ( &$queries ) {
				$queries[] = $query;
				return preg_match( "/SHOW TABLES LIKE\s+'([^']+)'/", $query, $m ) ? $m[1] : null;
			}
		);
		// SHOW COLUMNS finds a column only once an ALTER added it: both start missing.
		// The bookings indexes start as they were before #2243.
		$added   = array();
		$indexes = array( 'idx_environment', 'idx_env_date_status' );
		$this->wpdb->shouldReceive( 'get_results' )->andReturnUsing(
			static function ( $query ) use ( &$queries, &$added, &$indexes ) {
				$queries[] = $query;
				if ( preg_match( "/SHOW INDEX FROM .* Key_name = '([^']+)'/", (string) $query, $m ) ) {
					return in_array( $m[1], $indexes, true ) ? array( (object) array( 'Key_name' => $m[1] ) ) : array();
				}
				// The attendance method starts with the two values it had
				// before #2740, and gains `terminal` once the MODIFY ran.
				if ( preg_match( "/SHOW COLUMNS FROM .* LIKE 'method'/", (string) $query ) ) {
					$values = in_array( 'method', $added, true ) ? "'qr','manual','terminal'" : "'qr','manual'";
					return array( (object) array( 'Field' => 'method', 'Type' => 'enum(' . $values . ')' ) );
				}
				return preg_match( "/SHOW COLUMNS FROM .* LIKE '([^']+)'/", (string) $query, $m ) && in_array( stripslashes( $m[1] ), $added, true ) ? array( (object) array( 'Field' => $m[1] ) ) : array();
			}
		);
		$this->wpdb->shouldReceive( 'query' )->andReturnUsing(
			static function ( $query ) use ( &$queries, &$added, &$indexes ) {
				$queries[] = $query;
				if ( false !== strpos( (string) $query, 'MODIFY method' ) ) {
					$added[] = 'method';
				}
				if ( preg_match( "/ADD COLUMN '([^']+)'/", (string) $query, $m ) ) {
					$added[] = $m[1];
				}
				if ( preg_match( "/ADD INDEX '([^']+)'/", (string) $query, $m ) ) {
					$indexes[] = $m[1];
				}
				if ( preg_match( "/DROP INDEX '([^']+)'/", (string) $query, $m ) ) {
					$indexes = array_values( array_diff( $indexes, array( $m[1] ) ) );
				}
				return 1;
			}
		);

		AudienceActivator::maybe_migrate();

		$alters = implode( "\n", array_filter( $queries, static fn( $q ) => false !== stripos( (string) $q, 'ALTER TABLE' ) ) );
		$this->assertStringContainsString( 'members_only', $alters );
		$this->assertStringContainsString( 'require_membership', $alters );
		// The calendar's booking-shape switches, on by default (#2404).
		$this->assertMatchesRegularExpression( "/ADD COLUMN 'allow_multi_day' tinyint\\(1\\) DEFAULT 1/", $alters );
		$this->assertMatchesRegularExpression( "/ADD COLUMN 'allow_time_selection' tinyint\\(1\\) DEFAULT 1/", $alters );
		$this->assertSame( AudienceActivator::SCHEMA_REVISION, $options[ AudienceActivator::SCHEMA_REVISION_OPTION ] );
		// The attendance method learns the terminal reading (#2740).
		$this->assertStringContainsString( "MODIFY method enum('qr','manual','terminal')", $alters );
		$this->assertStringNotContainsString( 'allow_self_join', $alters, 'the FFC_VERSION chain stayed gated' );
		// The bookings lock and invitation scan read their new indexes (#2243),
		// added before the ones they replace are dropped.
		// A weekly series is found by its first booking (#2243).
		// The attendance report reads its day-and-method index (#2981).
		// A terminal is found by the token it was offered or replaced (#3000).
		// An event's spaces are found by its first booking (#3348).
		$this->assertSame( array( 'idx_env_status_date', 'idx_end_booking_date', 'idx_series', 'idx_group', 'idx_date_method', 'idx_next_token', 'idx_previous_token' ), $indexes );
		$this->assertStringContainsString( "ADD COLUMN 'group_id' bigint(20) unsigned DEFAULT NULL AFTER 'checkout_closes_after'", $alters );
		$this->assertStringContainsString( "ADD COLUMN 'attendance_scope' varchar(10) NOT NULL DEFAULT 'space' AFTER 'group_id'", $alters );
		$this->assertStringContainsString( "ADD COLUMN 'entry_environment_id' bigint(20) unsigned DEFAULT NULL AFTER 'mark_reason'", $alters );
		$this->assertStringContainsString( "ADD COLUMN 'series_id'", $alters );
		$this->assertStringContainsString( "ADD INDEX 'idx_series' (series_id)", $alters, 'the series index carries its parentheses' );
		$this->assertLessThan(
			strpos( $alters, "DROP INDEX 'idx_environment'" ),
			strpos( $alters, "ADD INDEX 'idx_env_status_date'" ),
			'the space keeps an index on environment_id throughout'
		);
		$this->assertStringContainsString( "ADD INDEX 'idx_end_booking_date' (end_date, booking_date)", $alters );

		$queries = array();
		AudienceActivator::maybe_migrate();

		$this->assertSame( array(), $queries, 'a second request is a no-op' );
	}

	/**
	 * Run the column heal with every table and column present, recording the
	 * queries sent and answering the check-in default update with `$result`.
	 *
	 * @param array<string,mixed> $options The stored options, updated in place.
	 * @param int|false           $result  What the UPDATE of the calendars returns.
	 * @return void The UPDATE statements sent to the calendars collect in `$this->checkin_updates`.
	 */
	private function heal_with_checkin_default( array &$options, $result ): void {
		Functions\when( 'get_option' )->alias(
			static function ( string $key, $default_value = false ) use ( &$options ) {
				return $options[ $key ] ?? $default_value;
			}
		);
		Functions\when( 'update_option' )->alias(
			static function ( string $key, $value ) use ( &$options ): bool {
				$options[ $key ] = $value;
				return true;
			}
		);
		$this->wpdb->shouldReceive( 'get_var' )->andReturnUsing(
			static function ( $query ) {
				return preg_match( "/SHOW TABLES LIKE\s+'([^']+)'/", (string) $query, $m ) ? $m[1] : null;
			}
		);
		$this->wpdb->shouldReceive( 'get_results' )->andReturnUsing(
			static function ( $query ) {
				if ( preg_match( "/SHOW COLUMNS FROM .* LIKE 'method'/", (string) $query ) ) {
					return array( (object) array( 'Field' => 'method', 'Type' => "enum('qr','manual','terminal')" ) );
				}
				// Every index is there, and the two #2243 replaced are gone.
				if ( preg_match( "/SHOW INDEX FROM .* Key_name = '([^']+)'/", (string) $query, $m ) ) {
					return in_array( $m[1], array( 'idx_env_date_status', 'idx_environment' ), true ) ? array() : array( (object) array( 'Key_name' => $m[1] ) );
				}
				// Every column is there, the timestamps already instants, and
				// no migration's staging column is left behind.
				if ( ! preg_match( "/SHOW COLUMNS FROM .* LIKE '([^']+)'/", (string) $query, $m ) || '_ts' === substr( stripslashes( $m[1] ), -3 ) ) {
					return array();
				}
				return array( (object) array( 'Field' => stripslashes( $m[1] ), 'Type' => 'bigint(20) unsigned' ) );
			}
		);
		$this->checkin_updates = array();
		$this->wpdb->shouldReceive( 'query' )->andReturnUsing(
			function ( $query ) use ( $result ) {
				if ( false !== strpos( (string) $query, 'SET checkin_auto = 1' ) ) {
					$this->checkin_updates[] = (string) $query;
					return $result;
				}
				return 1;
			}
		);

		AudienceActivator::maybe_migrate();
	}

	/**
	 * Calendars made before the automatic check-in window start with it on,
	 * once (#3392): the flag stops a later revision from turning a calendar an
	 * operator switched off back on.
	 */
	public function test_existing_calendars_open_check_in_on_their_own_once(): void {
		$options = array( 'ffc_audience_schema_version' => FFC_VERSION );

		$this->heal_with_checkin_default( $options, 3 );

		$this->assertCount( 1, $this->checkin_updates );
		$this->assertStringContainsString( "UPDATE 'wp_ffc_audience_schedules' SET checkin_auto = 1 WHERE checkin_auto = 0", $this->checkin_updates[0] );
		$this->assertSame( '1', $options[ AudienceActivator::CHECKIN_AUTO_DEFAULT_FLAG ] );
		$this->assertSame( AudienceActivator::SCHEMA_REVISION, $options[ AudienceActivator::SCHEMA_REVISION_OPTION ] );

		unset( $options[ AudienceActivator::SCHEMA_REVISION_OPTION ] );
		AudienceActivator::maybe_migrate();
		$this->assertCount( 1, $this->checkin_updates, 'the next revision leaves the calendars alone' );
	}

	/**
	 * A failed update writes neither the flag nor the revision, so the next
	 * request tries again.
	 */
	public function test_a_failed_check_in_default_is_tried_again(): void {
		$options = array( 'ffc_audience_schema_version' => FFC_VERSION );

		$this->heal_with_checkin_default( $options, false );

		$this->assertCount( 1, $this->checkin_updates );
		$this->assertArrayNotHasKey( AudienceActivator::CHECKIN_AUTO_DEFAULT_FLAG, $options );
		$this->assertArrayNotHasKey( AudienceActivator::SCHEMA_REVISION_OPTION, $options );
	}

	/**
	 * An ALTER that fails leaves the revision unwritten, so the next request
	 * tries again; writing it anyway left the install without the column for
	 * good, and every write naming the column failed.
	 */
	public function test_a_failed_alter_leaves_the_revision_unwritten(): void {
		$options = array(
			'ffc_audience_schema_version' => FFC_VERSION,
		);
		Functions\when( 'get_option' )->alias(
			static function ( string $key, $default_value = false ) use ( &$options ) {
				return $options[ $key ] ?? $default_value;
			}
		);
		Functions\when( 'update_option' )->alias(
			static function ( string $key, $value ) use ( &$options ): bool {
				$options[ $key ] = $value;
				return true;
			}
		);
		$this->wpdb->shouldReceive( 'get_results' )->andReturn( array() );
		$this->wpdb->shouldReceive( 'suppress_errors' )->andReturn( false );
		$this->wpdb->shouldReceive( 'print_error' )->andReturn( null );
		$this->wpdb->shouldReceive( 'query' )->andReturnUsing(
			function ( $query ) {
				if ( false !== stripos( (string) $query, 'ALTER TABLE' ) ) {
					$this->wpdb->last_error = 'ALTER command denied';
					return false;
				}
				return 1;
			}
		);

		AudienceActivator::maybe_migrate();

		$this->assertArrayNotHasKey( AudienceActivator::SCHEMA_REVISION_OPTION, $options );
	}

	/**
	 * The bookings' two instants move to UTC seconds (#2243), each by the
	 * zone that wrote it: `created_at` through `UNIX_TIMESTAMP()` in the
	 * session that stamped it, `cancelled_at` through `wp_timezone()`.
	 * The next request finds both BIGINT and touches neither.
	 */
	public function test_booking_timestamps_move_to_utc_seconds_then_stop(): void {
		$options = array( 'ffc_audience_schema_version' => FFC_VERSION );
		Functions\when( 'get_option' )->alias(
			static function ( string $key, $default_value = false ) use ( &$options ) {
				return $options[ $key ] ?? $default_value;
			}
		);
		Functions\when( 'update_option' )->alias(
			static function ( string $key, $value ) use ( &$options ): bool {
				$options[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'America/Sao_Paulo' ) );

		// Only the bookings table carries columns here; the rest stay as they are.
		$columns = array(
			'created_at'   => 'datetime',
			'cancelled_at' => 'datetime',
		);
		$added   = array();
		$indexes = array( 'idx_env_status_date', 'idx_end_booking_date' );
		$queries = array();
		$this->wpdb->shouldReceive( 'get_results' )->andReturnUsing(
			static function ( $query ) use ( &$queries, &$columns, &$added, &$indexes ) {
				$queries[] = $query;
				if ( preg_match( "/SHOW INDEX FROM .* Key_name = '([^']+)'/", (string) $query, $m ) ) {
					return in_array( $m[1], $indexes, true ) ? array( (object) array( 'Key_name' => $m[1] ) ) : array();
				}
				if ( preg_match( "/SHOW COLUMNS FROM '([^']+)' LIKE '([^']+)'/", (string) $query, $m ) ) {
					$name = stripslashes( $m[2] );
					if ( 'wp_ffc_audience_attendance' === $m[1] && 'method' === $name ) {
						return array( (object) array( 'Field' => 'method', 'Type' => "enum('qr','manual','terminal')" ) );
					}
					if ( 'wp_ffc_audience_bookings' !== $m[1] ) {
						return in_array( $m[1] . '.' . $name, $added, true ) ? array( (object) array( 'Field' => $name ) ) : array();
					}
					return isset( $columns[ $name ] ) ? array( (object) array( 'Field' => $name, 'Type' => $columns[ $name ] ) ) : array();
				}
				if ( false !== strpos( (string) $query, 'cancelled_at AS legacy_value' ) && isset( $columns['cancelled_at_ts'] ) && 'datetime' === $columns['cancelled_at'] ) {
					return array( (object) array( 'id' => 7, 'legacy_value' => '2026-01-10 12:00:00' ) );
				}
				return array();
			}
		);
		$this->wpdb->shouldReceive( 'query' )->andReturnUsing(
			static function ( $query ) use ( &$queries, &$columns, &$added, &$indexes ) {
				$queries[] = $query;
				if ( preg_match( "/ALTER TABLE '([^']+)' ADD COLUMN '([^']+)'/", (string) $query, $m ) ) {
					if ( 'wp_ffc_audience_bookings' === $m[1] ) {
						$columns[ $m[2] ] = 'bigint(20) unsigned';
					} else {
						$added[] = $m[1] . '.' . $m[2];
					}
				}
				if ( preg_match( "/ADD INDEX '([^']+)'/", (string) $query, $m ) ) {
					$indexes[] = $m[1];
				}
				if ( preg_match( "/DROP INDEX '([^']+)'/", (string) $query, $m ) ) {
					$indexes = array_values( array_diff( $indexes, array( $m[1] ) ) );
				}
				if ( preg_match( "/'wp_ffc_audience_bookings' DROP COLUMN '([^']+)'/", (string) $query, $m ) ) {
					unset( $columns[ $m[1] ] );
				}
				if ( preg_match( "/'wp_ffc_audience_bookings' CHANGE '([^']+)' '([^']+)'/", (string) $query, $m ) ) {
					unset( $columns[ $m[1] ] );
					$columns[ $m[2] ] = 'bigint(20) unsigned';
				}
				return 1;
			}
		);
		$updates = array();
		$this->wpdb->shouldReceive( 'update' )->andReturnUsing(
			static function ( $table, $data, $where ) use ( &$updates ) {
				$updates[] = array( $table, $data, $where );
				return 1;
			}
		);

		AudienceActivator::maybe_migrate();

		$sql = implode( "\n", array_map( 'strval', $queries ) );
		$this->assertStringContainsString( 'SET created_at_ts = UNIX_TIMESTAMP(created_at)', $sql );
		$this->assertSame(
			array( array( 'wp_ffc_audience_bookings', array( 'cancelled_at_ts' => 1768057200 ), array( 'id' => 7 ) ) ),
			$updates,
			'cancelled_at was written in the site zone: 12:00 in São Paulo is 15:00 UTC'
		);
		$this->assertSame( 'bigint(20) unsigned', $columns['created_at'] );
		$this->assertSame( 'bigint(20) unsigned', $columns['cancelled_at'] );
		$this->assertArrayNotHasKey( 'created_at_ts', $columns );
		$this->assertSame( AudienceActivator::SCHEMA_REVISION, $options[ AudienceActivator::SCHEMA_REVISION_OPTION ] );

		$queries = array();
		AudienceActivator::maybe_migrate();
		$this->assertSame( array(), $queries, 'a second request is a no-op' );
	}

	// ==================================================================
	// maybe_migrate() — skips when table missing
	// ==================================================================

	public function test_maybe_migrate_creates_every_missing_table(): void {
		// An install updated in place, never activated: no table exists, and
		// maybe_migrate() is the only runtime path that can create them (#2343).
		$this->wpdb->shouldReceive( 'get_var' )->andReturn( null );
		$this->wpdb->shouldReceive( 'query' )->andReturn( 1 );

		$created = array();
		Functions\when( 'dbDelta' )->alias(
			function ( $sql ) use ( &$created ) {
				if ( preg_match( '/CREATE TABLE\s+(\S+)/', (string) $sql, $m ) ) {
					$created[] = $m[1];
				}
				return array();
			}
		);

		AudienceActivator::maybe_migrate();

		$this->assertCount( 16, array_unique( $created ), 'Every table the module declares is created when it is missing.' );
	}

	// ==================================================================
	// create_tables() — calls register_capabilities
	// ==================================================================

	public function test_create_tables_calls_register_capabilities(): void {
		// All tables exist (skip creation), but register_capabilities should still be called
		$ffc_user_role = new \WP_Role();
		$subscriber_role = new \WP_Role();

		Functions\when( 'get_role' )->alias( function ( $role ) use ( $ffc_user_role, $subscriber_role ) {
			if ( $role === 'ffc_end_user' ) {
				return $ffc_user_role;
			}
			if ( $role === 'subscriber' ) {
				return $subscriber_role;
			}
			return null;
		} );

		AudienceActivator::create_tables();

		// Verify capabilities were added by register_capabilities (called from create_tables)
		$this->assertArrayHasKey(
			'ffc_view_own_audience_bookings',
			$ffc_user_role->capabilities,
			'create_tables() should call register_capabilities() which adds cap to ffc_end_user'
		);
		$this->assertSame(
			array(),
			$subscriber_role->capabilities,
			'create_tables() must not put an FFC capability on a WordPress role (#1302).'
		);
	}

	// ==================================================================
	// maybe_migrate() — moving the capability off `subscriber` (#1302)
	// ==================================================================

	/**
	 * **The order is forced, and it is the opposite of the intuitive one.**
	 *
	 * `CapabilityManager::grant_audience_capabilities()` skips a user who
	 * already `has_cap()`, and a capability inherited from a role answers that
	 * question yes. So seeding the members while `subscriber` still carries
	 * `ffc_view_own_audience_bookings` grants NOTHING to the very users the
	 * migration exists for — they would lose the capability with the role and
	 * never receive it personally.
	 *
	 * The observable is cheap: `grant_audience_capabilities()` opens with
	 * `get_userdata()`, so the first of those calls marks the start of the
	 * back-fill. The strip must come before it.
	 */
	public function test_the_subscriber_grant_is_stripped_before_members_are_seeded(): void {
		$sequence = array();

		$subscriber_role = \Mockery::mock( '\WP_Role' );
		$subscriber_role->shouldReceive( 'remove_cap' )
			->with( 'ffc_view_own_audience_bookings' )
			->once()
			->andReturnUsing(
				static function () use ( &$sequence ) {
					$sequence[] = 'strip';
				}
			);

		Functions\when( 'get_role' )->alias(
			static function ( $slug ) use ( $subscriber_role ) {
				return 'subscriber' === $slug ? $subscriber_role : null;
			}
		);
		Functions\when( 'get_userdata' )->alias(
			static function ( $user_id ) use ( &$sequence ) {
				$sequence[] = 'grant:' . (int) $user_id;
				return false;
			}
		);
		// The email-token migration (#653) also runs from `maybe_migrate()`;
		// mark it done so this test stays on the capability move. The schema
		// gate must still read empty, or nothing runs at all.
		Functions\when( 'get_option' )->alias(
			static function ( $name ) {
				return 'ffc_audience_email_tokens_migrated_v1' === $name ? '1' : '';
			}
		);

		$this->wpdb->shouldReceive( 'get_var' )->andReturnUsing(
			static function ( $query ) {
				return preg_match( "/SHOW TABLES LIKE\s+'([^']+)'/", (string) $query, $m ) ? $m[1] : null;
			}
		);
		$this->wpdb->shouldReceive( 'get_results' )->andReturn( array() );
		$this->wpdb->shouldReceive( 'query' )->andReturn( 1 );
		$this->wpdb->shouldReceive( 'get_col' )->andReturn( array( 11, 22 ) );

		AudienceActivator::maybe_migrate();

		$this->assertSame(
			array( 'strip', 'grant:11', 'grant:22' ),
			$sequence,
			'Seeding before the strip grants nothing: has_cap() still answers yes through the role.'
		);
	}

	/**
	 * One-shot: the second run must not re-strip or re-walk.
	 *
	 * Without the flag this walks every audience member on every upgrade, and
	 * worse, re-strips a capability an operator may have deliberately restored.
	 */
	public function test_the_capability_move_runs_only_once(): void {
		$subscriber_role = \Mockery::mock( '\WP_Role' );
		$subscriber_role->shouldNotReceive( 'remove_cap' );

		Functions\when( 'get_role' )->alias(
			static function ( $slug ) use ( $subscriber_role ) {
				return 'subscriber' === $slug ? $subscriber_role : null;
			}
		);
		Functions\when( 'get_option' )->alias(
			static function ( $name ) {
				// The move's own flag reads as done; the schema gate must still
				// let `maybe_migrate()` through, or this proves nothing.
				return in_array(
					$name,
					array( 'ffc_audience_cap_off_subscriber_v1', 'ffc_audience_email_tokens_migrated_v1' ),
					true
				) ? '1' : '';
			}
		);
		Functions\expect( 'get_userdata' )->never();

		$this->wpdb->shouldReceive( 'get_var' )->andReturn( null );
		$this->wpdb->shouldReceive( 'get_results' )->andReturn( array() );
		$this->wpdb->shouldReceive( 'query' )->andReturn( 1 );
		$this->wpdb->shouldReceive( 'get_col' )->andReturn( array( 11 ) );

		AudienceActivator::maybe_migrate();
	}
}
