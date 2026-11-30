<?php
/**
 * Appointment Reader
 *
 * Read-side of the appointment repository split (#563 backlog, A6). Holds every
 * domain SELECT / lookup / aggregate query. Writes live in {@see AppointmentWriter};
 * {@see AppointmentRepository} remains the public façade that delegates to both and
 * still exposes the generic CRUD inherited from {@see AbstractRepository}.
 *
 * Extends AbstractRepository so it reuses the same wpdb binding, table name, cache
 * group and helpers (findAll, get_cache, …) as before — the global $wpdb shared
 * across the façade/reader/writer keeps transactions and FOR UPDATE locks coherent.
 *
 * @package FreeFormCertificate\Repositories
 * @since   6.12.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Repositories;

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- {$status_placeholders}/{$placeholders} are %d repeated to match the bound array — prepare() takes them as one array argument, which is what ReplacementsWrongNumber trips on. {$lock_clause} is a literal FOR UPDATE, {$hash_column} a ternary over two literal column names, {$where_clause} is assembled here and {$hours_before} is an int.
/**
 * Read queries for appointment records.
 */
class AppointmentReader extends AbstractRepository {

	/**
	 * ORDER BY columns this table adds to the generic set. The reader's own
	 * listings sort by `appointment_date`, and the façade's Appointments list
	 * sorts by both (#1770), so the one list serves both (#2137).
	 *
	 * @var array<int, string>
	 */
	public const ORDER_COLUMNS = array( 'calendar_id', 'appointment_date' );

	/**
	 * Get table name
	 *
	 * @return string
	 */
	protected function get_table_name(): string {
		return $this->wpdb->prefix . 'ffc_self_scheduling_appointments';
	}

	/**
	 * Get cache group
	 *
	 * @return string
	 */
	protected function get_cache_group(): string {
		return 'ffc_self_scheduling_appointments';
	}

	/**
	 * Allowed ORDER BY columns. Without them `sanitize_order_column()` turns
	 * the `appointment_date` sort of findByCalendar() and findByUserId() into
	 * an `id` sort, which is creation order, not date order (#2137).
	 *
	 * @return array<int, string>
	 */
	protected function get_allowed_order_columns(): array {
		return array_merge( parent::get_allowed_order_columns(), self::ORDER_COLUMNS );
	}

	/**
	 * A date sort breaks ties on the start time, then the id, in the same
	 * direction, so appointments on one day keep their time order (#2288).
	 *
	 * @param string $column    Allowlisted column.
	 * @param string $direction `ASC` or `DESC`.
	 * @return string
	 */
	protected function order_clause( string $column, string $direction ): string {
		return self::date_order_clause( $column, $direction );
	}

	/**
	 * The ORDER BY clause shared by the reader and the façade, so the two
	 * cannot sort one date differently.
	 *
	 * @param string $column    Allowlisted column.
	 * @param string $direction `ASC` or `DESC`.
	 * @return string
	 */
	public static function date_order_clause( string $column, string $direction ): string {
		if ( 'appointment_date' === $column ) {
			return "appointment_date {$direction}, start_time {$direction}, id {$direction}";
		}
		return "{$column} {$direction}";
	}

	/**
	 * Find appointments by calendar ID
	 *
	 * @param int      $calendar_id Calendar ID.
	 * @param int|null $limit Limit.
	 * @param int      $offset Offset.
	 * @return array<int, array<string, mixed>>
	 */
	public function findByCalendar( int $calendar_id, ?int $limit = null, int $offset = 0 ): array {
		return $this->findAll(
			array( 'calendar_id' => $calendar_id ),
			'appointment_date',
			'DESC',
			$limit,
			$offset
		);
	}

	/**
	 * Find appointments by user ID
	 *
	 * @param int                $user_id User ID.
	 * @param array<int, string> $statuses Optional status filter.
	 * @param int|null           $limit Limit.
	 * @param int                $offset Offset.
	 * @return array<int, array<string, mixed>>
	 */
	public function findByUserId( int $user_id, array $statuses = array(), ?int $limit = null, int $offset = 0 ): array {
		$conditions = array( 'user_id' => $user_id );

		if ( ! empty( $statuses ) ) {
			$status_placeholders = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );

			if ( $limit ) {
				// Single prepare call — avoids double-prepare issues.
				$sql = $this->wpdb->prepare(
					"SELECT * FROM %i WHERE user_id = %d AND status IN ({$status_placeholders}) ORDER BY appointment_date DESC, start_time DESC, id DESC LIMIT %d OFFSET %d",
					array_merge( array( $this->table, $user_id ), $statuses, array( $limit, $offset ) )
				);
			} else {
				$sql = $this->wpdb->prepare(
					"SELECT * FROM %i WHERE user_id = %d AND status IN ({$status_placeholders}) ORDER BY appointment_date DESC, start_time DESC, id DESC",
					array_merge( array( $this->table, $user_id ), $statuses )
				);
			}

			$results = $this->wpdb->get_results( $sql, ARRAY_A );
			/**
			 * Cast wpdb result to expected shape.
			 *
			 * @var array<int, array<string, mixed>>
			 */
			return is_array( $results ) ? $results : array();
		}

		return $this->findAll( $conditions, 'appointment_date', 'DESC', $limit, $offset );
	}

	/**
	 * Find appointments by email
	 *
	 * @param string   $email Email address.
	 * @param int|null $limit Limit.
	 * @param int      $offset Offset.
	 * @return array<int, array<string, mixed>>
	 */
	public function findByEmail( string $email, ?int $limit = null, int $offset = 0 ): array {
		// The same normalised, salted hash every writer stores, so a lookup by e-mail
		// matches however the address was typed.
		$email_hash = \FreeFormCertificate\Core\SensitiveFieldRegistry::hash_identifier( 'email', $email );
		if ( null === $email_hash ) {
			return array();
		}

		if ( $limit ) {
			$sql = $this->wpdb->prepare(
				'SELECT * FROM %i WHERE email_hash = %s ORDER BY appointment_date DESC LIMIT %d OFFSET %d',
				$this->table,
				$email_hash,
				$limit,
				$offset
			);
		} else {
			$sql = $this->wpdb->prepare(
				'SELECT * FROM %i WHERE email_hash = %s ORDER BY appointment_date DESC',
				$this->table,
				$email_hash
			);
		}

		$results = $this->wpdb->get_results( $sql, ARRAY_A );
		/**
		 * Cast wpdb result to expected shape.
		 *
		 * @var array<int, array<string, mixed>>
		 */
		return is_array( $results ) ? $results : array();
	}

	/**
	 * Find appointments by CPF/RF
	 *
	 * @param string   $cpf_rf Cpf rf.
	 * @param int|null $limit Limit.
	 * @param int      $offset Offset.
	 * @return array<int, array<string, mixed>>
	 */
	public function findByCpfRf( string $cpf_rf, ?int $limit = null, int $offset = 0 ): array {
		$cpf_rf_clean = \FreeFormCertificate\Core\DataSanitizer::normalize_cpf_rf( $cpf_rf );
		$cpf_rf_hash  = \FreeFormCertificate\Core\SensitiveFieldRegistry::hash_identifier( 'cpf', $cpf_rf_clean );
		if ( null === $cpf_rf_hash ) {
			return array();
		}

		$hash_column = 'rf' === \FreeFormCertificate\Core\DataSanitizer::classify_cpf_rf( $cpf_rf_clean ) ? 'rf_hash' : 'cpf_hash';

		// Search targeted split column first.
		if ( $limit ) {
			$sql = $this->wpdb->prepare(
				"SELECT * FROM %i WHERE {$hash_column} = %s ORDER BY appointment_date DESC LIMIT %d OFFSET %d",
				$this->table,
				$cpf_rf_hash,
				$limit,
				$offset
			);
		} else {
			$sql = $this->wpdb->prepare(
				"SELECT * FROM %i WHERE {$hash_column} = %s ORDER BY appointment_date DESC",
				$this->table,
				$cpf_rf_hash
			);
		}

		$results = $this->wpdb->get_results( $sql, ARRAY_A );

		/**
		 * Cast wpdb result to expected shape.
		 *
		 * @var array<int, array<string, mixed>>
		 */
		return is_array( $results ) ? $results : array();
	}

	/**
	 * Find appointment by confirmation token
	 *
	 * @param string $token Token.
	 * @return array<string, mixed>|null
	 */
	public function findByConfirmationToken( string $token ): ?array {
		$result = $this->wpdb->get_row(
			$this->wpdb->prepare(
				'SELECT * FROM %i WHERE confirmation_token = %s',
				$this->table,
				$token
			),
			ARRAY_A
		);

		return $result ? $result : null;
	}

	/**
	 * Find appointment by validation code
	 *
	 * @param string $validation_code Validation code.
	 * @return array<string, mixed>|null
	 */
	public function findByValidationCode( string $validation_code ): ?array {
		$result = $this->wpdb->get_row(
			$this->wpdb->prepare(
				'SELECT * FROM %i WHERE validation_code = %s',
				$this->table,
				strtoupper( $validation_code )
			),
			ARRAY_A
		);

		return $result ? $result : null;
	}

	/**
	 * Get appointments for a specific date and calendar
	 *
	 * @param int                $calendar_id Calendar ID.
	 * @param string             $date Date in Y-m-d format.
	 * @param array<int, string> $statuses Optional status filter (default: confirmed appointments).
	 * @param bool               $use_lock Use FOR UPDATE lock (requires active transaction).
	 * @return array<int, array<string, mixed>>
	 */
	public function getAppointmentsByDate( int $calendar_id, string $date, array $statuses = array( 'confirmed', 'pending' ), bool $use_lock = false ): array {
		$status_placeholders = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		$lock_clause         = $use_lock ? ' FOR UPDATE' : '';

		$sql = $this->wpdb->prepare(
			"SELECT * FROM %i
             WHERE calendar_id = %d
             AND appointment_date = %s
             AND status IN ({$status_placeholders})
             ORDER BY start_time ASC{$lock_clause}",
			array_merge( array( $this->table, $calendar_id, $date ), $statuses )
		);

		$results = $this->wpdb->get_results( $sql, ARRAY_A );
		/**
		 * Cast wpdb result to expected shape.
		 *
		 * @var array<int, array<string, mixed>>
		 */
		return is_array( $results ) ? $results : array();
	}

	/**
	 * Get appointments for a date range
	 *
	 * @param int                $calendar_id Calendar ID.
	 * @param string             $start_date Start date.
	 * @param string             $end_date End date.
	 * @param array<int, string> $statuses Statuses.
	 * @return array<int, array<string, mixed>>
	 */
	public function getAppointmentsByDateRange( int $calendar_id, string $start_date, string $end_date, array $statuses = array( 'confirmed', 'pending' ) ): array {
		$status_placeholders = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );

		$sql = $this->wpdb->prepare(
			"SELECT * FROM %i
             WHERE calendar_id = %d
             AND appointment_date BETWEEN %s AND %s
             AND status IN ({$status_placeholders})
             ORDER BY appointment_date ASC, start_time ASC",
			array_merge( array( $this->table, $calendar_id, $start_date, $end_date ), $statuses )
		);

		$results = $this->wpdb->get_results( $sql, ARRAY_A );
		/**
		 * Cast wpdb result to expected shape.
		 *
		 * @var array<int, array<string, mixed>>
		 */
		return is_array( $results ) ? $results : array();
	}

	/**
	 * Check if slot is available
	 *
	 * @param int      $calendar_id Calendar ID.
	 * @param string   $date Date.
	 * @param string   $start_time Start time.
	 * @param int      $max_per_slot Max per slot.
	 * @param bool     $use_lock Use FOR UPDATE lock (requires active transaction).
	 * @param int|null $session_id The session counted alone (#2405); null or 0 counts the whole calendar.
	 * @return bool
	 */
	public function isSlotAvailable( int $calendar_id, string $date, string $start_time, int $max_per_slot = 1, bool $use_lock = false, ?int $session_id = null ): bool {
		$lock_clause = $use_lock ? ' FOR UPDATE' : '';

		$count = $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT COUNT(*) FROM %i
                 WHERE calendar_id = %d
                 AND appointment_date = %s
                 AND start_time = %s
                 AND status IN ('confirmed', 'pending')
                 AND ( %d = 0 OR session_id = %d ){$lock_clause}",
				$this->table,
				$calendar_id,
				$date,
				$start_time,
				(int) $session_id,
				(int) $session_id
			)
		);

		return (int) $count < $max_per_slot;
	}

	/**
	 * Count waitlisted entries for a slot (#941 phase 2).
	 *
	 * Waitlist rows carry status `waitlist` and are excluded from every capacity
	 * query, so they never occupy a spot. This counts them to enforce
	 * `waitlist_capacity` (queue length) and to tell the front-end whether the
	 * queue has room.
	 *
	 * @param int      $calendar_id Calendar ID.
	 * @param string   $date Date in Y-m-d.
	 * @param string   $start_time Slot start time.
	 * @param bool     $use_lock Use FOR UPDATE lock (requires active transaction).
	 * @param int|null $session_id The session counted alone (#2405); null or 0 counts the whole calendar.
	 * @return int
	 */
	public function countWaitlisted( int $calendar_id, string $date, string $start_time, bool $use_lock = false, ?int $session_id = null ): int {
		$lock_clause = $use_lock ? ' FOR UPDATE' : '';

		$count = $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT COUNT(*) FROM %i
                 WHERE calendar_id = %d
                 AND appointment_date = %s
                 AND start_time = %s
                 AND status = 'waitlist'
                 AND ( %d = 0 OR session_id = %d ){$lock_clause}",
				$this->table,
				$calendar_id,
				$date,
				$start_time,
				(int) $session_id,
				(int) $session_id
			)
		);

		return (int) $count;
	}

	/**
	 * Count the appointments the close-out would change: confirmed ones, and
	 * pending or waitlisted ones (counted together as `pending`), dated on or
	 * before $cutoff.
	 *
	 * @param string $cutoff Last appointment date, `Y-m-d` (wall-clock).
	 * @return array{confirmed: int, pending: int}
	 */
	public function countDueForCloseout( string $cutoff ): array {
		$counts = array(
			'confirmed' => 0,
			'pending'   => 0,
		);
		$rows   = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT status, COUNT(*) AS total FROM %i
                 WHERE status IN ('confirmed', 'pending', 'waitlist') AND appointment_date <= %s
                 GROUP BY status",
				$this->table,
				$cutoff
			),
			ARRAY_A
		);
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$status = isset( $row['status'] ) && is_string( $row['status'] ) ? $row['status'] : '';
			$status = 'waitlist' === $status ? 'pending' : $status;
			if ( isset( $counts[ $status ] ) ) {
				$counts[ $status ] += is_numeric( $row['total'] ?? null ) ? (int) $row['total'] : 0;
			}
		}
		return $counts;
	}

	/**
	 * Find the oldest waitlisted entry for a slot (#941 phase 2).
	 *
	 * FIFO by insertion order (`id ASC`, monotonic). Used by promotion when a
	 * spot frees up. Pass `$use_lock` from inside a transaction so the promoted
	 * row is locked against a concurrent booking/promotion.
	 *
	 * @param int      $calendar_id Calendar ID.
	 * @param string   $date Date in Y-m-d.
	 * @param string   $start_time Slot start time.
	 * @param bool     $use_lock Use FOR UPDATE lock (requires active transaction).
	 * @param int|null $session_id The session read alone (#2405); null or 0 reads the whole calendar.
	 * @return array<string, mixed>|null
	 */
	public function findOldestWaitlisted( int $calendar_id, string $date, string $start_time, bool $use_lock = false, ?int $session_id = null ): ?array {
		$lock_clause = $use_lock ? ' FOR UPDATE' : '';

		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT * FROM %i
                 WHERE calendar_id = %d
                 AND appointment_date = %s
                 AND start_time = %s
                 AND status = 'waitlist'
                 AND ( %d = 0 OR session_id = %d )
                 ORDER BY id ASC
                 LIMIT 1{$lock_clause}",
				$this->table,
				$calendar_id,
				$date,
				$start_time,
				(int) $session_id,
				(int) $session_id
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Per-slot occupancy counts for a calendar (#941 phase 3).
	 *
	 * Returns one row per booked `(date, start_time)` with the active count
	 * (`confirmed` + `pending`) and the waitlisted count, for the custom-mode
	 * occupancy report. Slots with no bookings simply don't appear (the caller
	 * pairs these against the configured blocks).
	 *
	 * @param int $calendar_id Calendar ID.
	 * @return array<int, array<string, mixed>> Rows: date, start, booked, waitlisted.
	 */
	public function getOccupancyCounts( int $calendar_id ): array {
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT appointment_date AS date, start_time AS start,
                        SUM( CASE WHEN status IN ('confirmed','pending') THEN 1 ELSE 0 END ) AS booked,
                        SUM( CASE WHEN status = 'waitlist' THEN 1 ELSE 0 END ) AS waitlisted
                 FROM %i
                 WHERE calendar_id = %d
                 GROUP BY appointment_date, start_time",
				$this->table,
				$calendar_id
			),
			ARRAY_A
		);

		/**
		 * Cast wpdb result to expected shape.
		 *
		 * @var array<int, array<string, mixed>>
		 */
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Confirmed, not-yet-reminded appointments that start within the next
	 * `$hours_before` hours, in the site's time (#2244).
	 *
	 * The appointment date and time are wall-clock values (Category B), so
	 * the window is built from the site's clock, never UTC. It runs from now
	 * to now + H rather than over one hour at H, so a run WP-Cron skipped is
	 * caught up by the next one and a window across midnight needs nothing
	 * special; `reminder_sent_at IS NULL` keeps it to one reminder each.
	 * `TIMESTAMP(date, time)` is used because `DATE_SUB('HH:MM:SS', …)`
	 * returns NULL on MariaDB, which is how the old query matched nothing.
	 *
	 * @param int $hours_before Hours ahead the reminder goes out.
	 * @return array<int, array<string, mixed>>
	 */
	public function getUpcomingForReminders( int $hours_before = 24 ): array {
		$now   = new \DateTimeImmutable( 'now', wp_timezone() );
		$until = $now->modify( '+' . max( 1, $hours_before ) . ' hours' );

		$calendars_table = $this->wpdb->prefix . 'ffc_self_scheduling_calendars';
		$sql             = $this->wpdb->prepare(
			'SELECT a.*, c.title as calendar_title, c.email_config
             FROM %i a
             LEFT JOIN %i c ON a.calendar_id = c.id
             WHERE a.status = \'confirmed\'
             AND a.reminder_sent_at IS NULL
             AND a.appointment_date BETWEEN %s AND %s
             AND TIMESTAMP(a.appointment_date, a.start_time) > %s
             AND TIMESTAMP(a.appointment_date, a.start_time) <= %s
             ORDER BY a.appointment_date ASC, a.start_time ASC, a.id ASC',
			$this->table,
			$calendars_table,
			$now->format( 'Y-m-d' ),
			$until->format( 'Y-m-d' ),
			$now->format( 'Y-m-d H:i:s' ),
			$until->format( 'Y-m-d H:i:s' )
		);

		$results = $this->wpdb->get_results( $sql, ARRAY_A );
		/**
		 * Cast wpdb result to expected shape.
		 *
		 * @var array<int, array<string, mixed>>
		 */
		return is_array( $results ) ? $results : array();
	}

	/**
	 * The appointments on one date across every calendar (#2244), with the
	 * calendar's title: what a global holiday takes away.
	 *
	 * @param string             $date     Date (Y-m-d).
	 * @param array<int, string> $statuses Statuses.
	 * @return array<int, array<string, mixed>>
	 */
	public function getAllOnDate( string $date, array $statuses ): array {
		if ( array() === $statuses ) {
			return array();
		}
		$status_placeholders = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		$calendars_table     = $this->wpdb->prefix . 'ffc_self_scheduling_calendars';

		$sql = $this->wpdb->prepare(
			"SELECT a.*, c.title as calendar_title
             FROM %i a
             LEFT JOIN %i c ON a.calendar_id = c.id
             WHERE a.appointment_date = %s
             AND a.status IN ({$status_placeholders})
             ORDER BY a.start_time ASC, a.id ASC",
			array_merge( array( $this->table, $calendars_table, $date ), $statuses )
		);

		$results = $this->wpdb->get_results( $sql, ARRAY_A );
		/**
		 * Cast wpdb result to expected shape.
		 *
		 * @var array<int, array<string, mixed>>
		 */
		return is_array( $results ) ? $results : array();
	}

	/**
	 * Get booking counts by date range
	 *
	 * @param int    $calendar_id Calendar ID.
	 * @param string $start_date YYYY-MM-DD.
	 * @param string $end_date YYYY-MM-DD.
	 * @return array<string, int> Array with date => count
	 */
	public function getBookingCountsByDateRange( int $calendar_id, string $start_date, string $end_date ): array {
		$table = $this->get_table_name();

		/**
		 * An aggregate projection, not a row: two columns, and `COUNT(*)`
		 * comes back as a numeric string like every other column.
		 *
		 * @var list<array{appointment_date: string, count: numeric-string}>|null $results
		 */
		$results = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT appointment_date, COUNT(*) as count
                FROM %i
                WHERE calendar_id = %d
                AND appointment_date >= %s
                AND appointment_date <= %s
                AND status IN ('confirmed', 'pending')
                GROUP BY appointment_date",
				$table,
				$calendar_id,
				$start_date,
				$end_date
			),
			ARRAY_A
		);

		$counts = array();
		if ( $results ) {
			foreach ( $results as $row ) {
				$counts[ $row['appointment_date'] ] = (int) $row['count'];
			}
		}

		return $counts;
	}

	/**
	 * Aggregate appointment counts grouped by `user_id`, optionally
	 * excluding rows matching one status. Backs the admin Users list
	 * "appointments" column where every row needs its own count.
	 *
	 * Issue #340 centralization.
	 *
	 * @since 6.6.2
	 * @param string|null $exclude_status When non-null, rows with this
	 *                                    status are filtered out (e.g.
	 *                                    `'cancelled'`).
	 * @return array<int, int> Map of `user_id => count`. user_id 0 / NULL
	 *                         rows are skipped.
	 */
	public function countAllByUserGrouped( ?string $exclude_status = null ): array {
		$where = 'user_id IS NOT NULL AND user_id > 0';
		$args  = array( $this->table );
		if ( null !== $exclude_status && '' !== $exclude_status ) {
			$where .= ' AND status != %s';
			$args[] = $exclude_status;
		}

		$sql = "SELECT user_id, COUNT(*) AS c FROM %i WHERE {$where} GROUP BY user_id";

		/**
		 * Same aggregate projection as getBookingCountsByDateRange(). The
		 * WHERE excludes NULL and 0, so `user_id` is a numeric string here.
		 *
		 * @var list<array{user_id: numeric-string, c: numeric-string}>|null $rows
		 */
		$rows = $this->wpdb->get_results( $this->wpdb->prepare( $sql, $args ), ARRAY_A );

		$out = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$out[ (int) $row['user_id'] ] = (int) $row['c'];
			}
		}
		return $out;
	}

	/**
	 * Count appointments for a calendar dated before `$date`. Issue #340.
	 *
	 * @since 6.6.2
	 * @param int    $calendar_id Calendar ID.
	 * @param string $date        Cutoff date (`Y-m-d`).
	 * @return int
	 */
	public function countByCalendarBefore( int $calendar_id, string $date ): int {
		if ( $calendar_id <= 0 || '' === $date ) {
			return 0;
		}
		$count = $this->wpdb->get_var(
			$this->wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE calendar_id = %d AND appointment_date < %s',
				$this->table,
				$calendar_id,
				$date
			)
		);
		return null === $count ? 0 : (int) $count;
	}

	/**
	 * Count appointments for a calendar dated on or after `$date`. Issue #340.
	 *
	 * @since 6.6.2
	 * @param int    $calendar_id Calendar ID.
	 * @param string $date        Cutoff date (`Y-m-d`).
	 * @return int
	 */
	public function countByCalendarAfter( int $calendar_id, string $date ): int {
		if ( $calendar_id <= 0 || '' === $date ) {
			return 0;
		}
		$count = $this->wpdb->get_var(
			$this->wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE calendar_id = %d AND appointment_date >= %s',
				$this->table,
				$calendar_id,
				$date
			)
		);
		return null === $count ? 0 : (int) $count;
	}

	/**
	 * Find appointments for a calendar dated on or after `$date` whose
	 * status is in the allow-list (defaults to active states). Used by
	 * the calendar-delete flow to know whom to notify. Issue #340.
	 *
	 * @since 6.6.2
	 * @param int           $calendar_id Calendar ID.
	 * @param string        $date        Cutoff date (`Y-m-d`).
	 * @param array<string> $statuses    Status allow-list.
	 * @return array<int, array<string, mixed>>
	 */
	public function findByCalendarAfterWithStatus( int $calendar_id, string $date, array $statuses = array( 'pending', 'confirmed' ) ): array {
		if ( $calendar_id <= 0 || '' === $date || empty( $statuses ) ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		$args         = array_merge( array( $this->table, $calendar_id, $date ), array_values( $statuses ) );
		$sql          = "SELECT * FROM %i WHERE calendar_id = %d AND appointment_date >= %s AND status IN ({$placeholders}) ORDER BY appointment_date ASC, start_time ASC";
		$rows         = $this->wpdb->get_results( $this->wpdb->prepare( $sql, $args ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Ids of a calendar's appointments that one cleanup criterion reaches (#1872).
	 *
	 * The calendar's Clean Up box reads the ids first and then acts on exactly
	 * those, so the activity-log row names the records that went and the
	 * count a person typed to confirm can be checked against what is there.
	 *
	 * - `all`       every appointment of the calendar;
	 * - `old`       dated strictly before `$date`;
	 * - `cancelled` status `cancelled`, whatever the date;
	 * - `future`    dated on or after `$date` and still holding a place
	 *               (`pending`, `confirmed` or `waitlist`) -- the ones a bulk
	 *               cancel can still cancel.
	 *
	 * @since 6.41.0
	 * @param int    $calendar_id Calendar ID.
	 * @param string $criterion   all | old | cancelled | future.
	 * @param string $date        Cutoff date (`Y-m-d`), the site's today.
	 * @return array<int, int> Ids in ascending order; empty for an unknown criterion.
	 */
	public function findIdsForCleanup( int $calendar_id, string $criterion, string $date ): array {
		if ( $calendar_id <= 0 ) {
			return array();
		}

		switch ( $criterion ) {
			case 'all':
				$sql = $this->wpdb->prepare( 'SELECT id FROM %i WHERE calendar_id = %d ORDER BY id ASC', $this->table, $calendar_id );
				break;
			case 'old':
				if ( '' === $date ) {
					return array();
				}
				$sql = $this->wpdb->prepare( 'SELECT id FROM %i WHERE calendar_id = %d AND appointment_date < %s ORDER BY id ASC', $this->table, $calendar_id, $date );
				break;
			case 'cancelled':
				$sql = $this->wpdb->prepare( 'SELECT id FROM %i WHERE calendar_id = %d AND status = %s ORDER BY id ASC', $this->table, $calendar_id, 'cancelled' );
				break;
			case 'future':
				if ( '' === $date ) {
					return array();
				}
				$sql = $this->wpdb->prepare(
					'SELECT id FROM %i WHERE calendar_id = %d AND appointment_date >= %s AND status IN (%s, %s, %s) ORDER BY id ASC',
					$this->table,
					$calendar_id,
					$date,
					'pending',
					'confirmed',
					'waitlist'
				);
				break;
			default:
				return array();
		}

		if ( ! is_string( $sql ) ) {
			return array();
		}
		return array_map( 'intval', $this->wpdb->get_col( $sql ) );
	}

	/**
	 * Find the next upcoming appointment for a user — date >= today
	 * AND status ∈ allow-list, ordered by date+time ASC, single row.
	 * Used by the user-summary REST endpoint to surface "your next
	 * appointment" on the dashboard. Issue #340.
	 *
	 * Returns just the appointment row (no calendar JOIN) — the
	 * caller can fetch the calendar title via `CalendarRepository`
	 * if it needs to display it, keeping this repository's queries
	 * single-table.
	 *
	 * @since 6.6.2
	 * @param int           $user_id  WP user id.
	 * @param array<string> $statuses Status allow-list.
	 * @return array<string, mixed>|null
	 */
	public function findNextUpcomingForUser( int $user_id, array $statuses = array( 'pending', 'confirmed' ) ): ?array {
		if ( $user_id <= 0 || empty( $statuses ) ) {
			return null;
		}
		// The site's today, not the server's CURDATE(): a wall-clock date is
		// compared with the date the site's people are living (#2246).
		$placeholders = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		$args         = array_merge( array( $this->table, $user_id ), array_values( $statuses ), array( current_time( 'Y-m-d' ) ) );
		$sql          = "SELECT * FROM %i WHERE user_id = %d AND status IN ({$placeholders}) AND appointment_date >= %s ORDER BY appointment_date ASC, start_time ASC, id ASC LIMIT 1";
		$row          = $this->wpdb->get_row( $this->wpdb->prepare( $sql, $args ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Build the shared WHERE clause + bind values for the batched CSV export.
	 * Mirrors the filters the export UI offers: calendar id(s), status(es), and a
	 * date window. `$args` is seeded with the table identifier so the caller can
	 * hand it straight to `$wpdb->prepare( $sql, $args )` (single-array form — no
	 * spread — so no `argument.type` widening). Returns an untyped tuple
	 * deliberately (no `@phpstan-return array{0: string}`) so `$where_clause`
	 * stays a plain `string` and the interpolated prepare keeps passing.
	 *
	 * @param array<int, int>|null $calendar_ids Calendar id(s), or null for all.
	 * @param array<int, string>   $statuses     Status filter (empty = all).
	 * @param string|null          $start_date   Start date (`Y-m-d`).
	 * @param string|null          $end_date     End date (`Y-m-d`).
	 * @param string               $search       Name, e-mail, CPF/RF or id (#2244); '' for none.
	 * @return array{0: string, 1: array<int, mixed>}
	 */
	private function build_export_where( ?array $calendar_ids, array $statuses, ?string $start_date, ?string $end_date, string $search = '' ): array {
		$where = array();
		$args  = array( $this->table );

		if ( ! empty( $calendar_ids ) ) {
			$calendar_ids_int = array_map( 'absint', $calendar_ids );
			$placeholders     = implode( ',', array_fill( 0, count( $calendar_ids_int ), '%d' ) );
			$where[]          = "calendar_id IN ({$placeholders})";
			$args             = array_merge( $args, $calendar_ids_int );
		}

		if ( ! empty( $statuses ) ) {
			$placeholders = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
			$where[]      = "status IN ({$placeholders})";
			$args         = array_merge( $args, array_values( $statuses ) );
		}

		if ( $start_date && $end_date ) {
			$where[] = 'appointment_date BETWEEN %s AND %s';
			$args[]  = $start_date;
			$args[]  = $end_date;
		} elseif ( $start_date ) {
			$where[] = 'appointment_date >= %s';
			$args[]  = $start_date;
		} elseif ( $end_date ) {
			$where[] = 'appointment_date <= %s';
			$args[]  = $end_date;
		}

		$search_clause = $this->search_clause( $search );
		if ( null !== $search_clause ) {
			$where[] = $search_clause[0];
			$args    = array_merge( $args, $search_clause[1] );
		}

		$where_clause = ! empty( $where ) ? 'WHERE ' . implode( ' AND ', $where ) : '';

		return array( $where_clause, $args );
	}

	/**
	 * The search box of the Appointments list (#2244), as one WHERE fragment.
	 *
	 * CPF, RF and e-mail are stored encrypted, so they match through their
	 * hash columns and only whole: an e-mail is looked up as typed, digits as
	 * a CPF or RF (punctuation dropped) and also as an appointment id. Anything
	 * else matches the name, which is stored in clear.
	 *
	 * @param string $search Raw search text.
	 * @return array{0: string, 1: array<int, mixed>}|null Null when there is nothing to match.
	 */
	private function search_clause( string $search ): ?array {
		$search = trim( $search );
		if ( '' === $search ) {
			return null;
		}

		if ( false !== strpos( $search, '@' ) ) {
			$hash = \FreeFormCertificate\Core\SensitiveFieldRegistry::hash_identifier( 'email', $search );
			return array( 'email_hash = %s', array( (string) $hash ) );
		}

		$digits = preg_replace( '/[\s.\-\/]/', '', $search );
		if ( is_string( $digits ) && '' !== $digits && ctype_digit( $digits ) ) {
			$hash = \FreeFormCertificate\Core\SensitiveFieldRegistry::hash_identifier( 'cpf', $digits );
			return array( '(cpf_hash = %s OR rf_hash = %s OR id = %d)', array( (string) $hash, (string) $hash, (int) $digits ) );
		}

		return array( 'name LIKE %s', array( '%' . $this->wpdb->esc_like( $search ) . '%' ) );
	}

	/**
	 * One page of the Appointments list under its filters (#2244).
	 *
	 * The export reads the same WHERE through build_export_where(), so the
	 * file holds exactly what the list shows.
	 *
	 * @param array<string, mixed> $filters  calendar_id / status / start_date / end_date / search.
	 * @param string               $order_by Allowlisted column.
	 * @param string               $order    `ASC` or `DESC`.
	 * @param int                  $limit    Page size.
	 * @param int                  $offset   Offset.
	 * @return array<int, array<string, mixed>>
	 */
	public function findForList( array $filters, string $order_by, string $order, int $limit, int $offset ): array {
		list( $where_clause, $args ) = $this->list_where( $filters );

		$order    = 'ASC' === strtoupper( $order ) ? 'ASC' : 'DESC';
		$order_by = $this->order_clause( $this->sanitize_order_column( $order_by ), $order );
		$args[]   = $limit;
		$args[]   = $offset;

		$sql = "SELECT * FROM %i {$where_clause} ORDER BY {$order_by} LIMIT %d OFFSET %d";
		/**
		 * $args is a merged identifier + value list bound by wpdb->prepare;
		 * `{$order_by}` is an allowlisted column and a collapsed direction.
		 *
		 * @phpstan-ignore argument.type
		 */
		$sql  = $this->wpdb->prepare( $sql, ...$args );
		$rows = $this->wpdb->get_results( $sql, ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * How many appointments the Appointments list's filters match.
	 *
	 * @param array<string, mixed> $filters calendar_id / status / start_date / end_date / search.
	 * @return int
	 */
	public function countForList( array $filters ): int {
		list( $where_clause, $args ) = $this->list_where( $filters );

		$sql = "SELECT COUNT(*) FROM %i {$where_clause}";
		/**
		 * $args is a merged identifier + value list bound by wpdb->prepare.
		 *
		 * @phpstan-ignore argument.type
		 */
		$sql = $this->wpdb->prepare( $sql, ...$args );
		return (int) $this->wpdb->get_var( $sql );
	}

	/**
	 * The list's filter array, through the export's WHERE builder.
	 *
	 * @param array<string, mixed> $filters calendar_id / status / start_date / end_date / search.
	 * @return array{0: string, 1: array<int, mixed>}
	 */
	private function list_where( array $filters ): array {
		$calendar_id = \FreeFormCertificate\Core\ArrayValue::int( $filters, 'calendar_id' );
		$status      = \FreeFormCertificate\Core\ArrayValue::string( $filters, 'status' );
		$start_date  = \FreeFormCertificate\Core\ArrayValue::string( $filters, 'start_date' );
		$end_date    = \FreeFormCertificate\Core\ArrayValue::string( $filters, 'end_date' );

		return $this->build_export_where(
			$calendar_id > 0 ? array( $calendar_id ) : null,
			'' !== $status ? array( $status ) : array(),
			'' !== $start_date ? $start_date : null,
			'' !== $end_date ? $end_date : null,
			\FreeFormCertificate\Core\ArrayValue::string( $filters, 'search' )
		);
	}

	/**
	 * Count matching appointments for the batched CSV export's progress total.
	 *
	 * @since 6.17.0
	 * @param array<int, int>|null $calendar_ids Calendar id(s), or null for all.
	 * @param array<int, string>   $statuses     Status filter (empty = all).
	 * @param string|null          $start_date   Start date (`Y-m-d`).
	 * @param string|null          $end_date     End date (`Y-m-d`).
	 * @param string               $search       List search text (#2244).
	 * @return int
	 */
	public function countForExport( ?array $calendar_ids, array $statuses, ?string $start_date, ?string $end_date, string $search = '' ): int {
		list( $where_clause, $args ) = $this->build_export_where( $calendar_ids, $statuses, $start_date, $end_date, $search );

		$sql = "SELECT COUNT(*) FROM %i {$where_clause}";
		/**
		 * $args is a merged identifier + value list bound by wpdb->prepare.
		 *
		 * @phpstan-ignore argument.type
		 */
		$sql = $this->wpdb->prepare( $sql, ...$args );

		return (int) $this->wpdb->get_var( $sql );
	}

	/**
	 * Keyset page for the batched CSV export: rows with `id < $cursor_id`, newest
	 * first (`id DESC`), limited to `$limit`. Keyset (not LIMIT/OFFSET) so paging
	 * stays stable across concurrent inserts during a long export.
	 *
	 * @since 6.17.0
	 * @param array<int, int>|null $calendar_ids Calendar id(s), or null for all.
	 * @param array<int, string>   $statuses     Status filter (empty = all).
	 * @param string|null          $start_date   Start date (`Y-m-d`).
	 * @param string|null          $end_date     End date (`Y-m-d`).
	 * @param int                  $cursor_id    Exclusive upper-bound id (PHP_INT_MAX on the first page).
	 * @param int                  $limit        Page size.
	 * @param string               $search       List search text (#2244).
	 * @return array<int, array<string, mixed>>
	 */
	public function getExportBatch( ?array $calendar_ids, array $statuses, ?string $start_date, ?string $end_date, int $cursor_id, int $limit, string $search = '' ): array {
		list( $where_clause, $args ) = $this->build_export_where( $calendar_ids, $statuses, $start_date, $end_date, $search );

		$where_clause = '' === $where_clause ? 'WHERE id < %d' : $where_clause . ' AND id < %d';
		$args[]       = $cursor_id;
		$args[]       = $limit;

		$sql = "SELECT * FROM %i {$where_clause} ORDER BY id DESC LIMIT %d";
		/**
		 * $args is a merged identifier + value list bound by wpdb->prepare.
		 *
		 * @phpstan-ignore argument.type
		 */
		$sql = $this->wpdb->prepare( $sql, ...$args );

		$rows = $this->wpdb->get_results( $sql, ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Lightweight keyset page selecting only the JSON columns, for dynamic-key
	 * discovery (the header needs the union of every row's `custom_data` keys).
	 * Skips the encrypted/heavy columns.
	 *
	 * @since 6.17.0
	 * @param array<int, int>|null $calendar_ids Calendar id(s), or null for all.
	 * @param array<int, string>   $statuses     Status filter (empty = all).
	 * @param string|null          $start_date   Start date (`Y-m-d`).
	 * @param string|null          $end_date     End date (`Y-m-d`).
	 * @param int                  $cursor_id    Exclusive upper-bound id (PHP_INT_MAX on the first page).
	 * @param int                  $limit        Page size.
	 * @param string               $search       List search text (#2244).
	 * @return array<int, array<string, mixed>>
	 */
	public function getExportKeysBatch( ?array $calendar_ids, array $statuses, ?string $start_date, ?string $end_date, int $cursor_id, int $limit, string $search = '' ): array {
		list( $where_clause, $args ) = $this->build_export_where( $calendar_ids, $statuses, $start_date, $end_date, $search );

		$where_clause = '' === $where_clause ? 'WHERE id < %d' : $where_clause . ' AND id < %d';
		$args[]       = $cursor_id;
		$args[]       = $limit;

		$sql = "SELECT id, custom_data, custom_data_encrypted FROM %i {$where_clause} ORDER BY id DESC LIMIT %d";
		/**
		 * $args is a merged identifier + value list bound by wpdb->prepare.
		 *
		 * @phpstan-ignore argument.type
		 */
		$sql = $this->wpdb->prepare( $sql, ...$args );

		$rows = $this->wpdb->get_results( $sql, ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * SQL fragment for the WP_User_Query orderby rewrite that sorts
	 * users by "non-cancelled appointments they own". Returns a
	 * self-contained SELECT subquery — the caller wraps it as
	 * `LEFT JOIN (subquery) AS {alias} ON {alias}.user_id = {wp_users}.ID`.
	 *
	 * Table name is baked in here so the admin layer doesn't have to
	 * `$wpdb->prefix . 'ffc_…'`. The output is intentionally a raw SQL
	 * string because WP_User_Query's `query_from` extension hook only
	 * accepts that — issue #343 group C.
	 *
	 * @since 6.6.2
	 * @return string SQL subquery fragment (already including the
	 *                surrounding parentheses).
	 */
	public function sql_user_appointment_count_subquery(): string {
		return "(SELECT user_id, COUNT(*) AS cnt FROM {$this->table} WHERE user_id IS NOT NULL AND status != 'cancelled' GROUP BY user_id)";
	}

	/**
	 * The calendars table, joined by the calendar-post reads below.
	 *
	 * @return string
	 */
	private function calendars_table(): string {
		return $this->wpdb->prefix . 'ffc_self_scheduling_calendars';
	}

	/**
	 * How many appointments the calendar of a post holds, any status: what
	 * locks its scheduling mode and blocks once bookings exist (#941). Moved
	 * from the calendar editor and its save handler, which each ran it
	 * (#3048).
	 *
	 * @param int $post_id Calendar post id.
	 * @return int
	 */
	public function count_for_calendar_post( int $post_id ): int {
		$count = $this->wpdb->get_var(
			$this->wpdb->prepare(
				'SELECT COUNT(a.id) FROM %i a INNER JOIN %i c ON c.id = a.calendar_id WHERE c.post_id = %d',
				$this->table,
				$this->calendars_table(),
				$post_id
			)
		);
		return (int) $count;
	}

	/**
	 * The sessions of a calendar post that hold an open appointment on or
	 * after a day (moved from the save handler, #3048).
	 *
	 * @param int    $post_id Calendar post id.
	 * @param string $from    First day, Y-m-d.
	 * @return list<int>
	 */
	public function open_session_ids_for_calendar_post( int $post_id, string $from ): array {
		$ids = $this->wpdb->get_col(
			$this->wpdb->prepare(
				"SELECT DISTINCT a.session_id FROM %i a INNER JOIN %i c ON c.id = a.calendar_id WHERE c.post_id = %d AND a.session_id IS NOT NULL AND a.appointment_date >= %s AND a.status IN ('pending','confirmed','waitlist')",
				$this->table,
				$this->calendars_table(),
				$post_id,
				$from
			)
		);
		return array_map( static fn( $id ): int => is_numeric( $id ) ? (int) $id : 0, $ids );
	}

	/**
	 * A calendar post's pending, confirmed and waitlisted appointments on or
	 * after a day, in date and time order (moved from the save handler,
	 * #3048).
	 *
	 * @param int    $post_id Calendar post id.
	 * @param string $from    First day, Y-m-d.
	 * @return array<int, array<string, mixed>>
	 */
	public function open_from_for_calendar_post( int $post_id, string $from ): array {
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT a.id, a.appointment_date, a.start_time, a.end_time FROM %i a INNER JOIN %i c ON c.id = a.calendar_id WHERE c.post_id = %d AND a.status IN ('pending','confirmed','waitlist') AND a.appointment_date >= %s ORDER BY a.appointment_date ASC, a.start_time ASC",
				$this->table,
				$this->calendars_table(),
				$post_id,
				$from
			),
			ARRAY_A
		);
		/**
		 * Rows of the four selected columns.
		 *
		 * @var array<int, array<string, mixed>>
		 */
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * The distinct (date, start) slots of a calendar post that hold a
	 * confirmed or pending appointment, aliased `d` and `s` (moved from the
	 * save handler, #3048).
	 *
	 * @param int $post_id Calendar post id.
	 * @return array<int, array{d: string, s: string}>
	 */
	public function booked_slots_for_calendar_post( int $post_id ): array {
		/**
		 * Both columns are aliased in the SELECT and `$wpdb` returns each as
		 * a string; `start_time` is `TIME NOT NULL` (#1060).
		 *
		 * @var array<int, array{d: string, s: string}>|null $rows
		 */
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT DISTINCT a.appointment_date AS d, a.start_time AS s FROM %i a INNER JOIN %i c ON c.id = a.calendar_id WHERE c.post_id = %d AND a.status IN ('confirmed','pending')",
				$this->table,
				$this->calendars_table(),
				$post_id
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}
}
