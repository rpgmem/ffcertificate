<?php
/**
 * Audience Schedule Repository
 *
 * Handles database operations for audience schedules (calendars).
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
 * Database repository for audience schedule records.
 *
 * @phpstan-type ScheduleRow \stdClass&object{id: numeric-string, name: string, description: string|null, environment_label: string|null, visibility: string, future_days_limit: numeric-string|null, notify_on_booking: numeric-string, notify_on_cancellation: numeric-string, notify_admin_on_booking: numeric-string, notify_admin_on_cancellation: numeric-string, admin_notification_emails: string|null, email_template_booking: string|null, email_template_cancellation: string|null, include_ics: numeric-string, is_isolated?: numeric-string, admin_bypass?: numeric-string|null, post_event_form_id?: numeric-string|null, post_event_window_days?: numeric-string|null, post_event_attendees_only?: numeric-string|null, post_event_auto_issue?: numeric-string|null, appearance_names?: string|null, allow_multi_day?: numeric-string|null, allow_time_selection?: numeric-string|null, certificate_signers?: string|null, checkin_auto?: numeric-string, checkin_opens_before?: numeric-string|null, checkin_closes_after?: numeric-string|null, status: string, created_by: numeric-string, created_at: string, updated_at: string}
 * @phpstan-type SchedulePermissionRow \stdClass&object{id: numeric-string, schedule_id: numeric-string, user_id: numeric-string, can_book: numeric-string, can_cancel_others: numeric-string, can_override_conflicts: numeric-string, created_at: string}
 */
class AudienceScheduleRepository {
	use \FreeFormCertificate\Core\StaticRepositoryTrait;

	/**
	 * Cache group for this repository.
	 *
	 * @return string
	 */
	protected static function cache_group(): string {
		return 'ffc_audience_schedules';
	}

	/**
	 * Get table name
	 *
	 * @return string
	 */
	public static function get_table_name(): string {
		return self::db()->prefix . 'ffc_audience_schedules';
	}

	/**
	 * Get permissions table name
	 *
	 * @return string
	 */
	public static function get_permissions_table_name(): string {
		return self::db()->prefix . 'ffc_audience_schedule_permissions';
	}

	/**
	 * Get all schedules
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return list<ScheduleRow>
	 */
	public static function get_all( array $args = array() ): array {
		$wpdb  = self::db();
		$table = self::get_table_name();

		$defaults = array(
			'status'     => null,
			'visibility' => null,
			'orderby'    => 'name',
			'order'      => 'ASC',
			'limit'      => 0,
			'offset'     => 0,
		);
		$args     = wp_parse_args( $args, $defaults );

		$where  = array();
		$values = array();

		if ( $args['status'] ) {
			$where[]  = 'status = %s';
			$values[] = $args['status'];
		}

		if ( $args['visibility'] ) {
			$where[]  = 'visibility = %s';
			$values[] = $args['visibility'];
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
		 * @var list<ScheduleRow>
		 */
		return is_array( $results ) ? $results : array();
	}

	/**
	 * Get schedule by ID
	 *
	 * @param int $id Schedule ID.
	 * @return ScheduleRow|null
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
		 * @var ScheduleRow|false $cached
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
		 * @var ScheduleRow|null $result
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
	 * Get schedules accessible by user
	 *
	 * Returns schedules where user has permission or schedule is public.
	 *
	 * @param int $user_id User ID.
	 * @return list<ScheduleRow>
	 */
	public static function get_by_user_access( int $user_id ): array {
		$wpdb        = self::db();
		$table       = self::get_table_name();
		$perms_table = self::get_permissions_table_name();

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT s.* FROM %i s
                LEFT JOIN %i p ON s.id = p.schedule_id AND p.user_id = %d
                WHERE s.status = 'active'
                AND (s.visibility = 'public' OR p.user_id IS NOT NULL)
                ORDER BY s.name ASC",
				$table,
				$perms_table,
				$user_id
			)
		);
		/**
		 * Cast wpdb result to typed shape.
		 *
		 * @var list<ScheduleRow>
		 */
		return is_array( $results ) ? $results : array();
	}

	/**
	 * Create a schedule
	 *
	 * @param array<string, mixed> $data Schedule data.
	 * @return int|false Schedule ID or false on failure
	 */
	public static function create( array $data ) {
		$wpdb  = self::db();
		$table = self::get_table_name();

		$defaults = array(
			'name'                         => '',
			'description'                  => null,
			'environment_label'            => null,
			'visibility'                   => 'private',
			'future_days_limit'            => null,
			'notify_on_booking'            => 1,
			'notify_on_cancellation'       => 1,
			'notify_admin_on_booking'      => 0,
			'notify_admin_on_cancellation' => 0,
			'admin_notification_emails'    => null,
			'email_template_booking'       => null,
			'email_template_cancellation'  => null,
			'include_ics'                  => 0,
			'is_isolated'                  => 0,
			'admin_bypass'                 => 1,
			'show_event_list'              => 0,
			'event_list_position'          => 'side',
			'audience_badge_format'        => 'name',
			'booking_label_singular'       => null,
			'booking_label_plural'         => null,
			'post_event_form_id'           => null,
			'post_event_window_days'       => null,
			'post_event_attendees_only'    => 0,
			'post_event_auto_issue'        => 0,
			'appearance_names'             => null,
			'allow_multi_day'              => 1,
			'allow_time_selection'         => 1,
			'certificate_signers'          => null,
			// A new calendar opens its check-in windows on its own (#3358).
			'checkin_auto'                 => 1,
			'checkin_opens_before'         => AudienceCheckinPolicy::NEW_CALENDAR_OPENS_BEFORE,
			'checkin_closes_after'         => AudienceCheckinPolicy::CLOSES_AFTER,
			'status'                       => 'active',
			'created_by'                   => get_current_user_id(),
		);
		$data     = wp_parse_args( $data, $defaults );

		$result = $wpdb->insert(
			$table,
			array(
				'name'                         => $data['name'],
				'description'                  => $data['description'],
				'environment_label'            => $data['environment_label'],
				'visibility'                   => $data['visibility'],
				'future_days_limit'            => $data['future_days_limit'],
				'notify_on_booking'            => $data['notify_on_booking'],
				'notify_on_cancellation'       => $data['notify_on_cancellation'],
				'notify_admin_on_booking'      => $data['notify_admin_on_booking'],
				'notify_admin_on_cancellation' => $data['notify_admin_on_cancellation'],
				'admin_notification_emails'    => $data['admin_notification_emails'],
				'email_template_booking'       => $data['email_template_booking'],
				'email_template_cancellation'  => $data['email_template_cancellation'],
				'include_ics'                  => $data['include_ics'],
				'is_isolated'                  => $data['is_isolated'],
				'admin_bypass'                 => $data['admin_bypass'],
				'show_event_list'              => $data['show_event_list'],
				'event_list_position'          => $data['event_list_position'],
				'audience_badge_format'        => $data['audience_badge_format'],
				'booking_label_singular'       => $data['booking_label_singular'],
				'booking_label_plural'         => $data['booking_label_plural'],
				'post_event_form_id'           => $data['post_event_form_id'],
				'post_event_window_days'       => $data['post_event_window_days'],
				'post_event_attendees_only'    => $data['post_event_attendees_only'],
				'post_event_auto_issue'        => $data['post_event_auto_issue'],
				'appearance_names'             => $data['appearance_names'],
				'allow_multi_day'              => $data['allow_multi_day'],
				'allow_time_selection'         => $data['allow_time_selection'],
				'certificate_signers'          => $data['certificate_signers'],
				'checkin_auto'                 => $data['checkin_auto'],
				'checkin_opens_before'         => $data['checkin_opens_before'],
				'checkin_closes_after'         => $data['checkin_closes_after'],
				'status'                       => $data['status'],
				'created_by'                   => $data['created_by'],
			),
			array( '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%s', '%d', '%d', '%s', '%d', '%d', '%d', '%s', '%d' )
		);

		return $result ? $wpdb->insert_id : false;
	}

	/**
	 * Update a schedule
	 *
	 * @param int                  $id Schedule ID.
	 * @param array<string, mixed> $data Update data.
	 * @return bool
	 */
	public static function update( int $id, array $data ): bool {
		$wpdb  = self::db();
		$table = self::get_table_name();

		// Remove fields that shouldn't be updated.
		unset( $data['id'], $data['created_by'], $data['created_at'] );

		if ( empty( $data ) ) {
			return false;
		}

		// Build update data and format arrays.
		$update_data = array();
		$format      = array();

		$field_formats = array(
			'name'                         => '%s',
			'description'                  => '%s',
			'environment_label'            => '%s',
			'visibility'                   => '%s',
			'future_days_limit'            => '%d',
			'notify_on_booking'            => '%d',
			'notify_on_cancellation'       => '%d',
			'notify_admin_on_booking'      => '%d',
			'notify_admin_on_cancellation' => '%d',
			'admin_notification_emails'    => '%s',
			'email_template_booking'       => '%s',
			'email_template_cancellation'  => '%s',
			'include_ics'                  => '%d',
			'is_isolated'                  => '%d',
			'admin_bypass'                 => '%d',
			'show_event_list'              => '%d',
			'event_list_position'          => '%s',
			'audience_badge_format'        => '%s',
			'booking_label_singular'       => '%s',
			'booking_label_plural'         => '%s',
			'post_event_form_id'           => '%d',
			'post_event_window_days'       => '%d',
			'post_event_attendees_only'    => '%d',
			'post_event_auto_issue'        => '%d',
			'appearance_names'             => '%s',
			'allow_multi_day'              => '%d',
			'allow_time_selection'         => '%d',
			'certificate_signers'          => '%s',
			'checkin_auto'                 => '%d',
			'checkin_opens_before'         => '%d',
			'checkin_closes_after'         => '%d',
			'status'                       => '%s',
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

		return false !== $result;
	}

	/**
	 * Delete a schedule
	 *
	 * @param int $id Schedule ID.
	 * @return bool
	 */
	public static function delete( int $id ): bool {
		$wpdb  = self::db();
		$table = self::get_table_name();

		$result = $wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) );

		static::cache_delete( "id_{$id}" );

		return false !== $result;
	}

	/**
	 * Get user permissions for a schedule
	 *
	 * @param int $schedule_id Schedule ID.
	 * @param int $user_id User ID.
	 * @return SchedulePermissionRow|null
	 */
	public static function get_user_permissions( int $schedule_id, int $user_id ): ?object {
		$wpdb  = self::db();
		$table = self::get_permissions_table_name();

		/**
		 * Cast wpdb result to typed shape.
		 *
		 * @var SchedulePermissionRow|null $row
		 */
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE schedule_id = %d AND user_id = %d',
				$table,
				$schedule_id,
				$user_id
			)
		);
		return $row;
	}

	/**
	 * Check if a user holds a permission row on any schedule (#1824).
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function has_any_permission( int $user_id ): bool {
		$wpdb  = self::db();
		$table = self::get_permissions_table_name();

		$count = $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d', $table, $user_id )
		);

		return (int) $count > 0;
	}

	/**
	 * The active schedules a user's own permission row lets them book
	 * (#3217), by name.
	 *
	 * Only the row counts: `manage_options` and the bypass capability are
	 * not a reason to list a calendar the person was never added to, which
	 * is why this does not go through `user_can_book()`.
	 *
	 * @param int $user_id User ID.
	 * @param int $limit   Most schedules returned.
	 * @return list<array{id: int, name: string}>
	 */
	public static function get_bookable_by_user( int $user_id, int $limit ): array {
		if ( $user_id <= 0 || $limit <= 0 ) {
			return array();
		}
		$wpdb = self::db();

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.id, s.name FROM %i s
                INNER JOIN %i p ON s.id = p.schedule_id
                WHERE p.user_id = %d AND p.can_book = 1 AND s.status = 'active'
                ORDER BY s.name ASC
                LIMIT %d",
				self::get_table_name(),
				self::get_permissions_table_name(),
				$user_id,
				$limit
			)
		);

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'id'   => (int) $row->id,
				'name' => (string) $row->name,
			);
		}
		return $out;
	}

	/**
	 * Get all permissions for a schedule
	 *
	 * @param int $schedule_id Schedule ID.
	 * @return list<SchedulePermissionRow>
	 */
	public static function get_all_permissions( int $schedule_id ): array {
		$wpdb  = self::db();
		$table = self::get_permissions_table_name();

		$results = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE schedule_id = %d', $table, $schedule_id )
		);
		/**
		 * Cast wpdb result to typed shape.
		 *
		 * @var list<SchedulePermissionRow>
		 */
		return is_array( $results ) ? $results : array();
	}

	/**
	 * Set user permissions for a schedule
	 *
	 * @param int                  $schedule_id Schedule ID.
	 * @param int                  $user_id User ID.
	 * @param array<string, mixed> $permissions Permission flags.
	 * @return bool
	 */
	public static function set_user_permissions( int $schedule_id, int $user_id, array $permissions ): bool {
		$wpdb  = self::db();
		$table = self::get_permissions_table_name();

		$defaults    = array(
			'can_book'               => 1,
			'can_cancel_others'      => 0,
			'can_override_conflicts' => 0,
		);
		$permissions = wp_parse_args( $permissions, $defaults );

		// Check if permission exists.
		$existing = self::get_user_permissions( $schedule_id, $user_id );

		if ( $existing ) {
			$result = $wpdb->update(
				$table,
				array(
					'can_book'               => $permissions['can_book'],
					'can_cancel_others'      => $permissions['can_cancel_others'],
					'can_override_conflicts' => $permissions['can_override_conflicts'],
				),
				array( 'id' => $existing->id ),
				array( '%d', '%d', '%d' ),
				array( '%d' )
			);
		} else {
			$result = $wpdb->insert(
				$table,
				array(
					'schedule_id'            => $schedule_id,
					'user_id'                => $user_id,
					'can_book'               => $permissions['can_book'],
					'can_cancel_others'      => $permissions['can_cancel_others'],
					'can_override_conflicts' => $permissions['can_override_conflicts'],
				),
				array( '%d', '%d', '%d', '%d', '%d' )
			);
		}

		return false !== $result;
	}

	/**
	 * Remove user permissions from a schedule
	 *
	 * @param int $schedule_id Schedule ID.
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function remove_user_permissions( int $schedule_id, int $user_id ): bool {
		$wpdb  = self::db();
		$table = self::get_permissions_table_name();

		$result = $wpdb->delete(
			$table,
			array(
				'schedule_id' => $schedule_id,
				'user_id'     => $user_id,
			),
			array( '%d', '%d' )
		);

		return false !== $result;
	}

	/**
	 * Check if user can book on a schedule
	 *
	 * @param int $schedule_id Schedule ID.
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function user_can_book( int $schedule_id, int $user_id ): bool {
		// Admins can always book.
		if ( user_can( $user_id, 'manage_options' ) ) {
			return true;
		}

		$schedule = self::get_by_id( $schedule_id );
		if ( ! $schedule || 'active' !== $schedule->status ) {
			return false;
		}

		// Check user permissions.
		$permissions = self::get_user_permissions( $schedule_id, $user_id );

		return $permissions && (bool) $permissions->can_book;
	}

	/**
	 * Check if user can cancel others' bookings
	 *
	 * @param int $schedule_id Schedule ID.
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function user_can_cancel_others( int $schedule_id, int $user_id ): bool {
		// Admins can always cancel.
		if ( user_can( $user_id, 'manage_options' ) ) {
			return true;
		}

		$permissions = self::get_user_permissions( $schedule_id, $user_id );

		return $permissions && (bool) $permissions->can_cancel_others;
	}

	/**
	 * Check if user can override conflicts (#1859).
	 *
	 * A user may book over an occupied slot when their permission row on the
	 * schedule carries `can_override_conflicts`, or when they hold the
	 * audience bypass on it. There is no administrator shortcut of its own:
	 * an administrator overrides through the bypass, so the schedule's
	 * "Admin bypass" toggle turned off removes the override from them too.
	 *
	 * @param int $schedule_id Schedule ID.
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function user_can_override_conflicts( int $schedule_id, int $user_id ): bool {
		if ( self::user_has_bypass( $schedule_id, $user_id ) ) {
			return true;
		}

		$permissions = self::get_user_permissions( $schedule_id, $user_id );

		return $permissions && (bool) $permissions->can_override_conflicts;
	}

	/**
	 * Whether a user holds the audience bypass capability (#1859).
	 *
	 * `manage_options` or `ffc_bypass_audiences`. This is the capability half
	 * only: it answers who may see every calendar and cancel any booking.
	 * Whether the booking rules are bypassed on a given calendar also depends
	 * on that calendar's "Admin bypass" toggle — see {@see self::user_has_bypass()}.
	 *
	 * The personal-calendar capability `ffc_bypass_appointments` is
	 * deliberately not accepted here: an operator of personal calendars does
	 * not, by that alone, bypass the rules of the shared spaces.
	 *
	 * @param int|null $user_id User ID (null for the current user).
	 * @return bool
	 */
	public static function user_has_bypass_capability( ?int $user_id = null ): bool {
		if ( null === $user_id ) {
			return current_user_can( 'manage_options' ) || current_user_can( 'ffc_bypass_audiences' );
		}

		return user_can( $user_id, 'manage_options' ) || user_can( $user_id, 'ffc_bypass_audiences' );
	}

	/**
	 * Whether a user bypasses the booking rules of one schedule (#1859).
	 *
	 * Both must hold: the capability ({@see self::user_has_bypass_capability()})
	 * and the schedule's `admin_bypass` toggle. A row written before the
	 * column existed carries no value, which reads as on — the behaviour
	 * administrators had before the toggle.
	 *
	 * @param int      $schedule_id Schedule ID.
	 * @param int|null $user_id     User ID (null for the current user).
	 * @return bool
	 */
	public static function user_has_bypass( int $schedule_id, ?int $user_id = null ): bool {
		if ( ! self::user_has_bypass_capability( $user_id ) ) {
			return false;
		}

		$schedule = self::get_by_id( $schedule_id );
		if ( ! $schedule ) {
			return false;
		}

		return self::admin_bypass_enabled( $schedule );
	}

	/**
	 * Whether a schedule row has its "Admin bypass" toggle on (#1859).
	 *
	 * @param object $schedule Schedule row.
	 * @return bool
	 */
	public static function admin_bypass_enabled( object $schedule ): bool {
		// `isset()` is also false for the NULL a row written before the column reads as.
		if ( ! isset( $schedule->admin_bypass ) || '' === $schedule->admin_bypass ) {
			return true;
		}

		return (bool) (int) $schedule->admin_bypass;
	}

	/**
	 * Get the environment label for a schedule
	 *
	 * Returns the custom label if set, otherwise the default translatable "Environments".
	 *
	 * @since 4.7.0
	 * @param object|int|null $schedule Schedule object, ID, or null for default.
	 * @param bool            $singular Whether to return singular form.
	 * @return string
	 */
	public static function get_environment_label( $schedule = null, bool $singular = false ): string {
		if ( is_int( $schedule ) ) {
			$schedule = self::get_by_id( $schedule );
		}

		$custom_label = $schedule->environment_label ?? null;

		if ( ! empty( $custom_label ) ) {
			return $custom_label;
		}

		return $singular
			? __( 'Environment', 'ffcertificate' )
			: __( 'Environments', 'ffcertificate' );
	}

	/**
	 * Count schedules
	 *
	 * @param array<string, mixed> $args Query arguments (status, visibility).
	 * @return int
	 */
	public static function count( array $args = array() ): int {
		$wpdb  = self::db();
		$table = self::get_table_name();

		$where  = array();
		$values = array();

		if ( isset( $args['status'] ) ) {
			$where[]  = 'status = %s';
			$values[] = $args['status'];
		}

		if ( isset( $args['visibility'] ) ) {
			$where[]  = 'visibility = %s';
			$values[] = $args['visibility'];
		}

		$where_clause = ! empty( $where ) ? 'WHERE ' . implode( ' AND ', $where ) : '';

		$sql = "SELECT COUNT(*) FROM %i {$where_clause}";

		$prepare_args = array_merge( array( $table ), $values );
		$sql          = $wpdb->prepare( $sql, $prepare_args );

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The argument is the string $wpdb->prepare() returned above; the sniff cannot follow a prepared string across an assignment.
		return (int) $wpdb->get_var( $sql );
	}

	/**
	 * Whether any calendar names a form as its post-event form (#3241).
	 *
	 * @since 7.5.0
	 * @param int $form_id Form post ID.
	 * @return bool
	 */
	public static function uses_post_event_form( int $form_id ): bool {
		if ( $form_id <= 0 ) {
			return false;
		}
		$wpdb = self::db();

		return null !== $wpdb->get_var(
			$wpdb->prepare( 'SELECT id FROM %i WHERE post_event_form_id = %d LIMIT 1', self::get_table_name(), $form_id )
		);
	}
}
