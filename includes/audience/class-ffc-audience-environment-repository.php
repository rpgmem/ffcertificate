<?php
/**
 * Audience Environment Repository
 *
 * Handles database operations for audience environments (rooms/locations).
 *
 * @package FreeFormCertificate\Audience
 * @since 4.5.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

use FreeFormCertificate\Core\ArrayValue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- {$where_clause}/{$limit_clause} are fragments assembled here, {$orderby} comes from sanitize_sql_orderby() and {$id} from an int cast. Table names go through %i and every value through a placeholder.
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Every statement in this class runs against one of the plugin's own ffc_* tables, which WordPress exposes no API for. Caching is decided per read at the repository layer, not per statement (#1042).
/**
 * Database repository for audience environment records.
 *
 * @phpstan-type EnvironmentRow \stdClass&object{id: numeric-string, schedule_id: numeric-string, name: string, color?: string, description: string|null, working_hours: string|null, status: string, location_id?: string, created_at: string, updated_at: string}
 * @phpstan-type HolidayRow \stdClass&object{id: numeric-string, schedule_id: numeric-string, holiday_date: string, description: string|null, kind?: string, created_by: numeric-string, created_at: string}
 */
class AudienceEnvironmentRepository {
	use \FreeFormCertificate\Core\StaticRepositoryTrait;

	/**
	 * Cache group for this repository.
	 *
	 * @return string
	 */
	protected static function cache_group(): string {
		return 'ffc_audience_environments';
	}

	/**
	 * Object-cache group for versioned query/aggregate results (holiday
	 * lookups, counts). Separate from the by-id {@see self::cache_group()}
	 * group so the whole set can be retired with a single version bump — the
	 * keys can't be enumerated at write time (#644).
	 *
	 * @var string
	 */
	private const QUERY_CACHE_GROUP = 'ffc_audience_queries';

	/**
	 * Cache-version domain shared by every audience query/aggregate cache
	 * (audience + environment). One {@see \FreeFormCertificate\Core\CacheVersion::bump()}
	 * retires them all.
	 *
	 * @var string
	 */
	private const CACHE_DOMAIN = 'audience';

	/**
	 * Get table name
	 *
	 * @return string
	 */
	public static function get_table_name(): string {
		return self::db()->prefix . 'ffc_audience_environments';
	}

	/**
	 * Get holidays table name
	 *
	 * @return string
	 */
	public static function get_holidays_table_name(): string {
		return self::db()->prefix . 'ffc_audience_holidays';
	}

	/**
	 * Get all environments
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return list<EnvironmentRow>
	 */
	public static function get_all( array $args = array() ): array {
		$wpdb  = self::db();
		$table = self::get_table_name();

		$defaults = array(
			'schedule_id' => null,
			'status'      => null,
			'location_id' => null,
			'orderby'     => 'name',
			'order'       => 'ASC',
			'limit'       => 0,
			'offset'      => 0,
		);
		$args     = wp_parse_args( $args, $defaults );

		$where  = array();
		$values = array();

		if ( $args['schedule_id'] ) {
			$where[]  = 'schedule_id = %d';
			$values[] = $args['schedule_id'];
		}

		if ( $args['status'] ) {
			$where[]  = 'status = %s';
			$values[] = $args['status'];
		}

		if ( is_string( $args['location_id'] ) && '' !== $args['location_id'] ) {
			$where[]  = 'location_id = %s';
			$values[] = $args['location_id'];
		}

		$where_clause = ! empty( $where ) ? 'WHERE ' . implode( ' AND ', $where ) : '';

		$orderby_sanitized = sanitize_sql_orderby( ArrayValue::string( $args, 'orderby' ) . ' ' . ArrayValue::string( $args, 'order' ) );
		$orderby           = $orderby_sanitized ? $orderby_sanitized : 'name ASC';
		$limit_clause      = ArrayValue::int( $args, 'limit' ) > 0 ? sprintf( 'LIMIT %d OFFSET %d', ArrayValue::int( $args, 'limit' ), ArrayValue::int( $args, 'offset' ) ) : '';

		$sql = "SELECT * FROM %i {$where_clause} ORDER BY {$orderby} {$limit_clause}";

		$prepare_args = array_merge( array( $table ), $values );
		/**
		 * `$sql` interpolates `{$where_clause}`, `{$orderby}` and `{$limit_clause}`,
		 * all assembled at runtime, so it is a plain string rather than the
		 * `literal-string` the stub declares. It cannot become one: `$orderby` comes
		 * from `sanitize_sql_orderby()`, whose return is a runtime value by
		 * construction. That call is also what makes it safe — it rejects anything
		 * that is not a column list with an optional ASC/DESC. The WHERE fragments are
		 * literals carrying placeholders (values travel in `$prepare_args`), the LIMIT
		 * clause is built from integers, and the table name is bound with `%i`.
		 *
		 * @phpstan-ignore argument.type
		 */
		$sql = $wpdb->prepare( $sql, $prepare_args );

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The argument is the string $wpdb->prepare() returned above; the sniff cannot follow a prepared string across an assignment.
		$results = $wpdb->get_results( $sql );
		/**
		 * Cast wpdb result to typed shape.
		 *
		 * @var list<EnvironmentRow>
		 */
		return is_array( $results ) ? $results : array();
	}

	/**
	 * Get environment by ID
	 *
	 * @param int $id Environment ID.
	 * @return EnvironmentRow|null
	 */
	public static function get_by_id( int $id ): ?object {
		/**
		 * The object cache is untyped — `wp_cache_get()` returns mixed — and
		 * this key is the one written a few lines below, so the assertion is
		 * checkable against the `cache_set()` in the same method. It is stated
		 * per key rather than on the trait's `cache_get()` because the cache
		 * is heterogeneous: this class also stores counts and lists under
		 * other keys, and one type on the accessor would be a lie for those.
		 *
		 * @var EnvironmentRow|false $cached
		 */
		$cached = static::cache_get( "id_{$id}" );
		if ( false !== $cached ) {
			return $cached;
		}

		$wpdb  = self::db();
		$table = self::get_table_name();

		/**
		 * Cast wpdb result to typed shape.
		 *
		 * @var EnvironmentRow|null $result
		 */
		$result = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, $id )
		);

		if ( $result ) {
			static::cache_set( "id_{$id}", $result );
		}

		return $result;
	}

	/**
	 * Get environments by schedule ID
	 *
	 * @param int         $schedule_id Schedule ID.
	 * @param string|null $status Optional status filter.
	 * @return list<EnvironmentRow>
	 */
	public static function get_by_schedule( int $schedule_id, ?string $status = null ): array {
		return self::get_all(
			array(
				'schedule_id' => $schedule_id,
				'status'      => $status,
			)
		);
	}

	/**
	 * The environments linked to a GPS location (#2900), any status.
	 *
	 * @param string $location_id GPS location id.
	 * @return list<EnvironmentRow>
	 */
	public static function get_by_location( string $location_id ): array {
		if ( '' === $location_id ) {
			return array();
		}
		return self::get_all( array( 'location_id' => $location_id ) );
	}

	/**
	 * The environments that name a GPS location, for the registry's in-use
	 * check (filter `ffc_geofence_location_users`).
	 *
	 * @param mixed $names       Names already collected.
	 * @param mixed $location_id GPS location id.
	 * @return array<int, string>
	 */
	public static function location_users( $names, $location_id ): array {
		$names = is_array( $names ) ? array_values( array_map( static fn( $name ): string => is_scalar( $name ) ? (string) $name : '', $names ) ) : array();
		foreach ( self::get_by_location( is_string( $location_id ) ? $location_id : '' ) as $environment ) {
			$names[] = (string) $environment->name;
		}
		return $names;
	}

	/**
	 * Create an environment
	 *
	 * @param array<string, mixed> $data Environment data.
	 * @return int|false Environment ID or false on failure
	 */
	public static function create( array $data ) {
		$wpdb  = self::db();
		$table = self::get_table_name();

		$defaults = array(
			'schedule_id'   => 0,
			'name'          => '',
			'color'         => '#3788d8',
			'description'   => null,
			'working_hours' => null,
			'status'        => 'active',
			'location_id'   => '',
		);
		$data     = wp_parse_args( $data, $defaults );

		// Encode working hours if it's an array.
		$working_hours = $data['working_hours'];
		if ( is_array( $working_hours ) ) {
			$working_hours = wp_json_encode( $working_hours );
		}

		$result = $wpdb->insert(
			$table,
			array(
				'schedule_id'   => $data['schedule_id'],
				'name'          => $data['name'],
				'color'         => $data['color'],
				'description'   => $data['description'],
				'working_hours' => $working_hours,
				'status'        => $data['status'],
				'location_id'   => $data['location_id'],
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		// Read the id before the bump: the cache version is an option, and
		// the first bump on a site adds it, which moves insert_id (#3293).
		$id = $result ? (int) $wpdb->insert_id : false;

		\FreeFormCertificate\Core\CacheVersion::bump( self::CACHE_DOMAIN );

		return $id;
	}

	/**
	 * Update an environment
	 *
	 * @param int                  $id Environment ID.
	 * @param array<string, mixed> $data Update data.
	 * @return bool
	 */
	public static function update( int $id, array $data ): bool {
		$wpdb  = self::db();
		$table = self::get_table_name();

		// Remove fields that shouldn't be updated.
		unset( $data['id'], $data['created_at'] );

		if ( empty( $data ) ) {
			return false;
		}

		// Encode working hours if it's an array.
		if ( isset( $data['working_hours'] ) && is_array( $data['working_hours'] ) ) {
			$data['working_hours'] = wp_json_encode( $data['working_hours'] );
		}

		// Build update data and format arrays.
		$update_data = array();
		$format      = array();

		$field_formats = array(
			'schedule_id'   => '%d',
			'name'          => '%s',
			'color'         => '%s',
			'description'   => '%s',
			'working_hours' => '%s',
			'status'        => '%s',
			'location_id'   => '%s',
		);

		foreach ( $data as $key => $value ) {
			if ( isset( $field_formats[ $key ] ) ) {
				$update_data[ $key ] = $value;
				$format[]            = $field_formats[ $key ];
			}
		}

		$result = $wpdb->update(
			$table,
			$update_data,
			array( 'id' => $id ),
			$format,
			array( '%d' )
		);

		static::cache_delete( "id_{$id}" );
		\FreeFormCertificate\Core\CacheVersion::bump( self::CACHE_DOMAIN );

		return false !== $result;
	}

	/**
	 * Delete an environment
	 *
	 * @param int $id Environment ID.
	 * @return bool
	 */
	public static function delete( int $id ): bool {
		$wpdb  = self::db();
		$table = self::get_table_name();

		$result = $wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) );

		static::cache_delete( "id_{$id}" );
		\FreeFormCertificate\Core\CacheVersion::bump( self::CACHE_DOMAIN );

		return false !== $result;
	}

	/**
	 * Get working hours for an environment
	 *
	 * @param int $id Environment ID.
	 * @return array<string, array<string, mixed>>|null Decoded working hours or null
	 */
	public static function get_working_hours( int $id ): ?array {
		$env = self::get_by_id( $id );
		if ( ! $env || ! $env->working_hours ) {
			return null;
		}

		$hours = json_decode( $env->working_hours, true );

		if ( ! is_array( $hours ) ) {
			return null;
		}

		/**
		 * The column holds JSON this plugin writes — `save_working_hours()`
		 * is the only writer — so the shape is a claim about our own encoder,
		 * not about arbitrary input. `json_decode()` can return anything, and
		 * the `is_array()` above is what makes the claim survive a column
		 * someone edited by hand.
		 *
		 * @var array<string, array<string, mixed>> $hours
		 */
		return $hours;
	}

	/**
	 * Check if environment is open on a specific day/time
	 *
	 * @param int         $id Environment ID.
	 * @param string      $date Date (Y-m-d).
	 * @param string|null $time Optional time (H:i).
	 * @return bool
	 */
	public static function is_open( int $id, string $date, ?string $time = null ): bool {
		// Check global holidays first.
		if ( \FreeFormCertificate\Scheduling\DateBlockingService::is_global_holiday( $date ) ) {
			return false;
		}

		// Check schedule-specific holiday.
		if ( self::is_holiday( $id, $date ) ) {
			return false;
		}

		$env = self::get_by_id( $id );
		if ( ! $env || 'active' !== $env->status ) {
			return false;
		}

		$working_hours = self::get_working_hours( $id );
		if ( ! $working_hours ) {
			return true; // No working hours defined = always open.
		}

		// Delegate to shared service.
		if ( $time ) {
			return \FreeFormCertificate\Scheduling\WorkingHoursService::is_within_working_hours( $date, $time, $working_hours );
		}

		return \FreeFormCertificate\Scheduling\WorkingHoursService::is_working_day( $date, $working_hours );
	}

	/**
	 * Add a holiday to an environment's schedule
	 *
	 * @param int         $schedule_id Schedule ID.
	 * @param string      $date Date (Y-m-d).
	 * @param string|null $description Optional description.
	 * @param string      $kind        A `ClosedDateKind` value (#2202); unknown reads as a holiday.
	 * @return int|false Holiday ID or false on failure
	 */
	public static function add_holiday( int $schedule_id, string $date, ?string $description = null, string $kind = \FreeFormCertificate\Scheduling\ClosedDateKind::HOLIDAY ) {
		$wpdb  = self::db();
		$table = self::get_holidays_table_name();

		$result = $wpdb->insert(
			$table,
			array(
				'schedule_id'  => $schedule_id,
				'holiday_date' => $date,
				'description'  => $description,
				'kind'         => \FreeFormCertificate\Scheduling\ClosedDateKind::normalize( $kind ),
				'created_by'   => get_current_user_id(),
			),
			array( '%d', '%s', '%s', '%s', '%d' )
		);

		// Read the id before the bump: the cache version is an option, and
		// the first bump on a site adds it, which moves insert_id (#3293).
		$id = $result ? (int) $wpdb->insert_id : false;

		\FreeFormCertificate\Core\CacheVersion::bump( self::CACHE_DOMAIN );

		return $id;
	}

	/**
	 * Change a holiday's date, kind and description (#2212).
	 *
	 * The row is named by its id AND its calendar, so an id copied from
	 * another calendar's screen changes nothing. A date another holiday of
	 * the same calendar already holds is refused, as the add form keeps one
	 * closed date per day.
	 *
	 * @param int         $holiday_id  Holiday ID.
	 * @param int         $schedule_id Calendar the holiday belongs to.
	 * @param string      $date        Date (Y-m-d).
	 * @param string|null $description Optional description.
	 * @param string      $kind        A `ClosedDateKind` value; unknown reads as a holiday.
	 * @return bool True when the row was found and written.
	 */
	public static function update_holiday( int $holiday_id, int $schedule_id, string $date, ?string $description, string $kind ): bool {
		if ( $holiday_id <= 0 || $schedule_id <= 0 || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			return false;
		}

		$owned    = false;
		$taken_by = 0;
		foreach ( self::get_holidays( $schedule_id ) as $holiday ) {
			if ( (int) $holiday->id === $holiday_id ) {
				$owned = true;
			} elseif ( (string) $holiday->holiday_date === $date ) {
				$taken_by = (int) $holiday->id;
			}
		}
		if ( ! $owned || $taken_by > 0 ) {
			return false;
		}

		$wpdb   = self::db();
		$result = $wpdb->update(
			self::get_holidays_table_name(),
			array(
				'holiday_date' => $date,
				'description'  => $description,
				'kind'         => \FreeFormCertificate\Scheduling\ClosedDateKind::normalize( $kind ),
			),
			array(
				'id'          => $holiday_id,
				'schedule_id' => $schedule_id,
			),
			array( '%s', '%s', '%s' ),
			array( '%d', '%d' )
		);

		\FreeFormCertificate\Core\CacheVersion::bump( self::CACHE_DOMAIN );

		return false !== $result;
	}

	/**
	 * Remove a holiday
	 *
	 * @param int $holiday_id Holiday ID.
	 * @return bool
	 */
	public static function remove_holiday( int $holiday_id ): bool {
		$wpdb  = self::db();
		$table = self::get_holidays_table_name();

		$result = $wpdb->delete( $table, array( 'id' => $holiday_id ), array( '%d' ) );

		\FreeFormCertificate\Core\CacheVersion::bump( self::CACHE_DOMAIN );

		return false !== $result;
	}

	/**
	 * Get holidays for a schedule
	 *
	 * @param int         $schedule_id Schedule ID.
	 * @param string|null $start_date Optional start date filter.
	 * @param string|null $end_date Optional end date filter.
	 * @return list<HolidayRow>
	 */
	public static function get_holidays( int $schedule_id, ?string $start_date = null, ?string $end_date = null ): array {
		$wpdb  = self::db();
		$table = self::get_holidays_table_name();

		$where  = array( 'schedule_id = %d' );
		$values = array( $schedule_id );

		if ( $start_date ) {
			$where[]  = 'holiday_date >= %s';
			$values[] = $start_date;
		}

		if ( $end_date ) {
			$where[]  = 'holiday_date <= %s';
			$values[] = $end_date;
		}

		$where_clause = 'WHERE ' . implode( ' AND ', $where );

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dynamic WHERE clause built from trusted conditions above.
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i {$where_clause} ORDER BY holiday_date ASC",
				array_merge( array( $table ), $values )
			)
		);
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		/**
		 * Cast wpdb result to typed shape.
		 *
		 * @var list<HolidayRow>
		 */
		return is_array( $results ) ? $results : array();
	}

	/**
	 * Check if a date is a holiday for the environment's schedule
	 *
	 * @param int    $environment_id Environment ID.
	 * @param string $date Date (Y-m-d).
	 * @return bool
	 */
	public static function is_holiday( int $environment_id, string $date ): bool {
		$env = self::get_by_id( $environment_id );
		if ( ! $env ) {
			return false;
		}

		$cache_key = 'holiday_' . $environment_id . '_' . $date . '_' . \FreeFormCertificate\Core\CacheVersion::suffix( self::CACHE_DOMAIN );
		$cached    = wp_cache_get( $cache_key, self::QUERY_CACHE_GROUP );
		if ( false !== $cached ) {
			return (bool) $cached;
		}

		$wpdb  = self::db();
		$table = self::get_holidays_table_name();

		$count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE schedule_id = %d AND holiday_date = %s', $table, $env->schedule_id, $date ) );

		$result = (int) $count > 0;
		wp_cache_set( $cache_key, $result, self::QUERY_CACHE_GROUP );

		return $result;
	}

	/**
	 * Count environments
	 *
	 * @param array<string, mixed> $args Query arguments (schedule_id, status).
	 * @return int
	 */
	public static function count( array $args = array() ): int {
		$args_json = wp_json_encode( $args );
		$cache_key = 'env_count_' . md5( $args_json ? $args_json : '' ) . '_' . \FreeFormCertificate\Core\CacheVersion::suffix( self::CACHE_DOMAIN );
		/**
		 * The same method writes the COUNT into this key a few lines below.
		 *
		 * @var int|false $cached
		 */
		$cached = wp_cache_get( $cache_key, self::QUERY_CACHE_GROUP );
		if ( false !== $cached ) {
			return $cached;
		}

		$wpdb  = self::db();
		$table = self::get_table_name();

		$where  = array();
		$values = array();

		if ( isset( $args['schedule_id'] ) ) {
			$where[]  = 'schedule_id = %d';
			$values[] = $args['schedule_id'];
		}

		if ( isset( $args['status'] ) ) {
			$where[]  = 'status = %s';
			$values[] = $args['status'];
		}

		$where_clause = ! empty( $where ) ? 'WHERE ' . implode( ' AND ', $where ) : '';

		// Build prepared query with %i for table name.
		$prepare_args = array_merge( array( $table ), $values );

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dynamic WHERE clause built from safe %s/%d placeholders; cached above.
		$result = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM %i {$where_clause}", $prepare_args )
		);
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		wp_cache_set( $cache_key, $result, self::QUERY_CACHE_GROUP );

		return $result;
	}
}
