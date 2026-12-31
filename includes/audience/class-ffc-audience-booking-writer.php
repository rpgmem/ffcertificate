<?php
/**
 * Audience Booking Writer
 *
 * Write-side of the audience-booking repository split (#563 backlog, A6). Holds
 * every INSERT / UPDATE / DELETE, the N:N junction mutators, and the
 * transactional `FOR UPDATE` conflict check that guards {@see self::create()}.
 * Reads live in {@see AudienceBookingReader}. Callers depend on the reader
 * (reads) and this writer (writes) directly; the delegating façade was retired
 * in #563 B3-A.
 *
 * @package FreeFormCertificate\Audience
 * @since 6.12.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

use FreeFormCertificate\Core\ArrayValue;

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$day_sql} is the fixed predicate from AudienceBookingRules::occupies_day_clause(), with its values bound through the spread arguments.
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The argument list is built by array_merge() and spread into prepare(), so the sniff cannot count its placeholders.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Every statement in this class runs against one of the plugin's own ffc_* tables, which WordPress exposes no API for. Caching is decided per read at the repository layer, not per statement (#1042).
/**
 * Write operations for audience booking records.
 *
 * @since 6.12.0
 */
class AudienceBookingWriter {
	use \FreeFormCertificate\Core\StaticRepositoryTrait;

	/**
	 * Certificate columns a new booking may carry, with their formats:
	 * what {@see AudienceBookingCertificate::columns()} returns (#3357).
	 */
	private const CERTIFICATE_COLUMNS = array(
		AudienceEventSigners::COLUMN                => '%s',
		AudienceBookingCertificate::TEMPLATE_COLUMN => '%d',
		'post_event_custom'                         => '%d',
		'post_event_form_id'                        => '%d',
		'post_event_window_days'                    => '%d',
		'post_event_attendees_only'                 => '%d',
		'post_event_auto_issue'                     => '%d',
	);

	/**
	 * Cache group for this repository.
	 *
	 * Must match {@see AudienceBookingReader::cache_group()} so writes invalidate
	 * the entries reads populate.
	 *
	 * @return string
	 */
	protected static function cache_group(): string {
		return 'ffc_audience_bookings';
	}

	/**
	 * Get bookings table name
	 *
	 * @return string
	 */
	public static function get_table_name(): string {
		return self::db()->prefix . 'ffc_audience_bookings';
	}

	/**
	 * Get booking audiences table name
	 *
	 * @return string
	 */
	public static function get_booking_audiences_table_name(): string {
		return self::db()->prefix . 'ffc_audience_booking_audiences';
	}

	/**
	 * Get booking users table name
	 *
	 * @return string
	 */
	public static function get_booking_users_table_name(): string {
		return self::db()->prefix . 'ffc_audience_booking_users';
	}

	/**
	 * Create a booking
	 *
	 * A booking the caller confirmed it overrides (`override_ids`) gives way
	 * only on the days that clash (#2243): those days leave it, its other
	 * days stay booked with their attendance and invitations, and only a
	 * booking left with no day is cancelled whole. `$overrides` reports
	 * which, so the caller can tell the people concerned.
	 *
	 * @param array<string, mixed>          $data      Booking data.
	 * @param array<int, list<string>>|null $overrides Filled with each overridden booking and the days it lost; an empty list means it was cancelled whole.
	 * @param-out array<int, list<string>> $overrides
	 * @return int|false Booking ID or false on failure
	 */
	public static function create( array $data, ?array &$overrides = null ) {
		$overrides = array();
		$wpdb      = self::db();
		$table     = self::get_table_name();

		$defaults = array(
			'environment_id' => 0,
			'booking_date'   => '',
			'start_time'     => '',
			'end_time'       => '',
			'is_all_day'     => 0,
			'booking_type'   => 'audience',
			'description'    => '',
			'status'         => 'active',
			'created_by'     => get_current_user_id(),
			'end_date'       => '',
			'time_mode'      => 'daily',
			'skip_blocked'   => false,
			'override_ids'   => array(),
			'override_note'  => '',
		);
		$data     = wp_parse_args( $data, $defaults );

		// Validate required fields.
		if ( ! $data['environment_id'] || ! $data['booking_date'] || ! $data['start_time'] || ! $data['end_time'] || ! $data['description'] ) {
			return false;
		}

		// A range is a booking whose end date differs from its start. Its days
		// are planned once here; a single day is one occurrence and never skips.
		$end_date     = '' !== ArrayValue::string( $data, 'end_date' ) ? ArrayValue::string( $data, 'end_date' ) : ArrayValue::string( $data, 'booking_date' );
		$is_range     = ArrayValue::string( $data, 'booking_date' ) !== $end_date;
		$time_mode    = $is_range ? ArrayValue::string( $data, 'time_mode' ) : 'daily';
		$skip_blocked = $is_range && ! empty( $data['skip_blocked'] );
		$plan         = AudienceBookingRules::occurrences(
			ArrayValue::int( $data, 'environment_id' ),
			ArrayValue::string( $data, 'booking_date' ),
			$end_date,
			ArrayValue::string( $data, 'start_time' ),
			ArrayValue::string( $data, 'end_time' ),
			$time_mode,
			$skip_blocked
		);

		// Race protection: conflict-check + insert run inside a single
		// transaction so two concurrent requests for the same slot can't
		// both pass the check and both insert. Mirrors the pattern at
		// `SelfSchedulingAppointmentHandler::create_or_update():140`.
		// `idx_env_date_status (environment_id, booking_date, status)`
		// (declared on the table) lets InnoDB take row + gap locks on the
		// matched range so the second transaction blocks until the first
		// commits. The REST layer still calls `get_conflicts()` first for
		// a friendly error, but this is the authoritative check.
		\FreeFormCertificate\Core\DatabaseTransaction::begin( $wpdb );

		$override_ids = is_array( $data['override_ids'] ) ? self::numeric_ids( $data['override_ids'] ) : array();
		$claimed      = self::claim_days( ArrayValue::int( $data, 'environment_id' ), $plan['days'], $override_ids, ArrayValue::string( $data, 'override_note' ), 0 );
		if ( null === $claimed ) {
			\FreeFormCertificate\Core\DatabaseTransaction::rollback( $wpdb );
			return false;
		}
		$overrides = $claimed;

		$row     = array(
			'environment_id'   => $data['environment_id'],
			'booking_date'     => $data['booking_date'],
			'start_time'       => $data['start_time'],
			'end_time'         => $data['end_time'],
			'is_all_day'       => $data['is_all_day'] ? 1 : 0,
			'booking_type'     => $data['booking_type'],
			'description'      => $data['description'],
			'status'           => $data['status'],
			'created_by'       => $data['created_by'],
			// An instant, stored as UTC seconds (#2243).
			'created_at'       => time(),
			'end_date'         => $is_range ? $end_date : null,
			'time_mode'        => $is_range ? $time_mode : null,
			'skipped_dates'    => ! empty( $plan['skipped'] ) ? wp_json_encode( $plan['skipped'] ) : null,
			// A span's hours are frozen per day (#2243): editing the space's
			// working hours later must not move a booking already made.
			'day_times'        => $is_range ? AudienceBookingRules::encode_day_times( $plan['days'], $time_mode ) : null,
			// The check-in paths a new event starts with (#2748).
			'checkin_qr'       => AudienceCheckinSettings::default_path_qr() ? 1 : 0,
			'checkin_terminal' => AudienceCheckinSettings::default_path_terminal() ? 1 : 0,
			// A new event's projected code stays the same (#3372), so it can go
			// on a slide and in the owner's e-mail; the secret signs it.
			'checkin_qr_fixed' => 1,
			'checkin_qr_key'   => bin2hex( random_bytes( 16 ) ),
		);
		$formats = array( '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s' );
		// What the booking dialog changed about the certificate (#3357).
		foreach ( self::CERTIFICATE_COLUMNS as $column => $format ) {
			if ( isset( $data[ $column ] ) ) {
				$row[ $column ] = $data[ $column ];
				$formats[]      = $format;
			}
		}

		$result = $wpdb->insert( $table, $row, $formats );

		if ( ! $result ) {
			\FreeFormCertificate\Core\DatabaseTransaction::rollback( $wpdb );
			return false;
		}

		$booking_id = (int) $wpdb->insert_id;

		// The participants are written in the same transaction (#2243): a
		// booking whose links failed held the slot with nobody on it, and
		// nothing reported it. `$data` is caller-supplied, so the ids are only
		// known to be mixed; a non-numeric entry is dropped, never cast to 0.
		$audience_ids = isset( $data['audience_ids'] ) && is_array( $data['audience_ids'] ) ? self::numeric_ids( $data['audience_ids'] ) : array();
		$user_ids     = isset( $data['user_ids'] ) && is_array( $data['user_ids'] ) ? self::numeric_ids( $data['user_ids'] ) : array();
		foreach ( $audience_ids as $audience_id ) {
			if ( ! self::add_booking_audience( $booking_id, $audience_id ) ) {
				\FreeFormCertificate\Core\DatabaseTransaction::rollback( $wpdb );
				return false;
			}
		}
		foreach ( $user_ids as $user_id ) {
			if ( ! self::add_booking_user( $booking_id, $user_id ) ) {
				\FreeFormCertificate\Core\DatabaseTransaction::rollback( $wpdb );
				return false;
			}
		}

		if ( ! \FreeFormCertificate\Core\DatabaseTransaction::commit( $wpdb ) ) {
			return false;
		}

		return $booking_id;
	}

	/**
	 * Take a booking's days inside the open transaction (#2243).
	 *
	 * Every day is checked with the `FOR UPDATE` lock, and one clash refuses
	 * the whole booking, except a clash with a booking the caller confirmed it
	 * overrides: that one gives way on the days that clash, in this same
	 * transaction, so the slot is never held by two active bookings.
	 *
	 * @param int                                                                   $environment_id The space.
	 * @param array<int, array{date: string, start_time: string, end_time: string}> $days The days and hours taken.
	 * @param array<int>                                                            $override_ids   The bookings the caller confirmed it overrides.
	 * @param string                                                                $note           Why they give way.
	 * @param int                                                                   $self_id        The booking being moved, which never clashes with itself; 0 on create.
	 * @return array<int, list<string>>|null Each overridden booking and the days it lost (empty when cancelled whole), or NULL when a clash refuses the booking.
	 */
	private static function claim_days( int $environment_id, array $days, array $override_ids, string $note, int $self_id ): ?array {
		$rows    = array();
		$clashes = array();
		foreach ( $days as $day ) {
			foreach ( self::get_conflicts_for_update( $environment_id, $day['date'], $day['start_time'], $day['end_time'] ) as $conflict ) {
				$conflict_id = (int) ( $conflict->id ?? 0 );
				if ( $conflict_id === $self_id ) {
					continue;
				}
				if ( ! in_array( $conflict_id, $override_ids, true ) ) {
					return null;
				}
				$rows[ $conflict_id ]      = $conflict;
				$clashes[ $conflict_id ][] = $day['date'];
			}
		}

		$overrides = array();
		foreach ( $override_ids as $override_id ) {
			if ( ! isset( $rows[ $override_id ] ) ) {
				// It no longer clashes (cancelled meanwhile, or never did): nothing to take from it.
				continue;
			}
			$lost = self::give_way( $rows[ $override_id ], array_values( array_unique( $clashes[ $override_id ] ) ), $note );
			if ( null === $lost ) {
				return null;
			}
			$overrides[ $override_id ] = $lost;
		}

		return $overrides;
	}

	/**
	 * Move a booking to a new date, hours or space, and set its description
	 * (#2243).
	 *
	 * The row keeps its id, so its participants, attendance and invitations
	 * stay where they are. The days are taken the way {@see self::create()}
	 * takes them, in one transaction that first locks the row itself: a
	 * booking cancelled meanwhile is not moved.
	 *
	 * @param int                           $id        The booking.
	 * @param array<string, mixed>          $data      `environment_id`, `booking_date`, `end_date`, `start_time`, `end_time`, `is_all_day`, `time_mode`, `skip_blocked`, `description`, `override_ids`, `override_note`.
	 * @param array<int, list<string>>|null $overrides Filled as in {@see self::create()}.
	 * @phpstan-param array{environment_id: int, booking_date: string, end_date: string, start_time: string, end_time: string, is_all_day: int, time_mode: string, skip_blocked: bool, description: string, override_ids?: list<int>, override_note?: string} $data
	 * @param-out array<int, list<string>> $overrides
	 * @return bool Whether the booking was moved.
	 */
	public static function move( int $id, array $data, ?array &$overrides = null ): bool {
		$overrides = array();
		$wpdb      = self::db();
		$table     = self::get_table_name();

		$environment_id = $data['environment_id'];
		$booking_date   = $data['booking_date'];
		$start_time     = $data['start_time'];
		$end_time       = $data['end_time'];
		$description    = $data['description'];
		if ( $id <= 0 || $environment_id <= 0 || '' === $booking_date || '' === $start_time || '' === $end_time || '' === $description ) {
			return false;
		}

		$end_date     = '' !== $data['end_date'] ? $data['end_date'] : $booking_date;
		$is_range     = $end_date !== $booking_date;
		$time_mode    = $is_range ? $data['time_mode'] : 'daily';
		$skip_blocked = $is_range && $data['skip_blocked'];
		$plan         = AudienceBookingRules::occurrences( $environment_id, $booking_date, $end_date, $start_time, $end_time, $time_mode, $skip_blocked );

		$wpdb->query( 'START TRANSACTION' );

		$locked = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE id = %d AND status = 'active' FOR UPDATE", $table, $id ) );
		if ( null === $locked ) {
			$wpdb->query( 'ROLLBACK' );
			return false;
		}

		$claimed = self::claim_days( $environment_id, $plan['days'], $data['override_ids'] ?? array(), $data['override_note'] ?? '', $id );
		if ( null === $claimed ) {
			$wpdb->query( 'ROLLBACK' );
			return false;
		}

		$updated = $wpdb->update(
			$table,
			array(
				'environment_id' => $environment_id,
				'booking_date'   => $booking_date,
				'start_time'     => $start_time,
				'end_time'       => $end_time,
				'is_all_day'     => $data['is_all_day'] ? 1 : 0,
				'description'    => $description,
				'end_date'       => $is_range ? $end_date : null,
				'time_mode'      => $is_range ? $time_mode : null,
				'skipped_dates'  => ! empty( $plan['skipped'] ) ? wp_json_encode( $plan['skipped'] ) : null,
				'day_times'      => $is_range ? AudienceBookingRules::encode_day_times( $plan['days'], $time_mode ) : null,
			),
			array( 'id' => $id ),
			array( '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s' ),
			array( '%d' )
		);
		if ( false === $updated ) {
			$wpdb->query( 'ROLLBACK' );
			return false;
		}

		$wpdb->query( 'COMMIT' );
		static::cache_delete( "id_{$id}" );
		$overrides = $claimed;

		return true;
	}

	/**
	 * Conflict-check used by {@see self::create()} inside a transaction.
	 * Same rows as {@see AudienceBookingReader::get_conflicts()}, read with
	 * the `FOR UPDATE` row + gap lock that keeps a concurrent insert in the
	 * same `(environment_id, booking_date)` range waiting until the holding
	 * transaction commits. Must run inside a `START TRANSACTION ... COMMIT`
	 * block.
	 *
	 * The query locks every active row that occupies the day; the hours are
	 * compared afterwards by {@see AudienceBookingRules::overlapping_on_day()},
	 * because a span row's stored times are not the hours it takes on a
	 * middle day.
	 *
	 * @since 6.5.0
	 * @param int    $environment_id Environment ID.
	 * @param string $date           Booking date (Y-m-d).
	 * @param string $start_time     Start time (H:i).
	 * @param string $end_time       End time (H:i).
	 * @return list<object>
	 */
	private static function get_conflicts_for_update( int $environment_id, string $date, string $start_time, string $end_time ): array {
		$wpdb  = self::db();
		$table = self::get_table_name();

		list( $day_sql, $day_args ) = AudienceBookingRules::occupies_day_clause( $date );
		$args                       = array_merge( array( $table, $environment_id ), $day_args );

		$results = $wpdb->get_results(
			$wpdb->prepare(
				/**
				 * The SQL is a literal except for `{$day_sql}`, a fixed predicate from
				 * `AudienceBookingRules::occupies_day_clause()`. Its placeholders are bound
				 * through the spread arguments below.
				 *
				 * @phpstan-ignore argument.type
				 */
				"SELECT id, environment_id, booking_date, end_date, time_mode, skipped_dates, day_times, start_time, end_time FROM %i
                WHERE environment_id = %d
                AND {$day_sql}
                AND status = 'active'
                FOR UPDATE",
				...$args
			)
		);
		if ( ! is_array( $results ) ) {
			return array();
		}

		return AudienceBookingRules::overlapping_on_day( array_values( array_filter( $results, 'is_object' ) ), $date, $start_time, $end_time );
	}

	/**
	 * Update a booking
	 *
	 * @param int                  $id Booking ID.
	 * @param array<string, mixed> $data Update data.
	 * @return bool False when the database refused the booking row's write.
	 */
	public static function update( int $id, array $data ): bool {
		$wpdb  = self::db();
		$table = self::get_table_name();

		// Remove fields that shouldn't be updated.
		unset( $data['id'], $data['created_by'], $data['created_at'] );

		// Handle audience_ids separately.
		$audience_ids = null;
		if ( isset( $data['audience_ids'] ) ) {
			$audience_ids = $data['audience_ids'];
			unset( $data['audience_ids'] );
		}

		// Handle user_ids separately.
		$user_ids = null;
		if ( isset( $data['user_ids'] ) ) {
			$user_ids = $data['user_ids'];
			unset( $data['user_ids'] );
		}

		// Update main booking record.
		if ( ! empty( $data ) ) {
			$update_data = array();
			$format      = array();

			$field_formats = array(
				'environment_id'      => '%d',
				'booking_date'        => '%s',
				'start_time'          => '%s',
				'end_time'            => '%s',
				'booking_type'        => '%s',
				'description'         => '%s',
				'status'              => '%s',
				'cancelled_by'        => '%d',
				'cancelled_at'        => '%d',
				'cancellation_reason' => '%s',
				// The event's operator access (#3361); null revokes it.
				'operator_key'        => '%s',
				// The secret of a space's fixed check-in code (#3372); a new one voids the old code.
				'checkin_qr_key'      => '%s',
			);

			foreach ( $data as $key => $value ) {
				if ( isset( $field_formats[ $key ] ) ) {
					$update_data[ $key ] = $value;
					$format[]            = $field_formats[ $key ];
				}
			}

			// A failed write stops here, so a caller never reports a change
			// the database refused (#2183). Zero rows changed is not a failure.
			if ( ! empty( $update_data ) ) {
				$updated = $wpdb->update(
					$table,
					$update_data,
					array( 'id' => $id ),
					$format,
					array( '%d' )
				);
				if ( false === $updated ) {
					return false;
				}
			}
		}

		// Update audience associations.
		if ( is_array( $audience_ids ) ) {
			self::set_booking_audiences( $id, self::numeric_ids( $audience_ids ) );
		}

		// Update user associations.
		if ( is_array( $user_ids ) ) {
			self::set_booking_users( $id, self::numeric_ids( $user_ids ) );
		}

		static::cache_delete( "id_{$id}" );

		return true;
	}

	/**
	 * Store a booking's attendance rule (#1947).
	 *
	 * The rule is normalised by {@see AudienceAttendanceRule::normalize()}: a
	 * *single* rule stores NULL in both columns, which is also what a booking
	 * that never had a rule reads as.
	 *
	 * @param int    $id      Booking ID.
	 * @param string $mode    `single` or `total`.
	 * @param int    $percent Minimum share of the booking's days, for `total`.
	 * @return bool Whether the row was written.
	 */
	public static function set_attendance_rule( int $id, string $mode, int $percent ): bool {
		$rule = AudienceAttendanceRule::normalize( $mode, $percent );

		$written = self::db()->update(
			self::get_table_name(),
			array(
				'attendance_mode'        => AudienceAttendanceRule::TOTAL === $rule['mode'] ? AudienceAttendanceRule::TOTAL : null,
				'attendance_min_percent' => AudienceAttendanceRule::TOTAL === $rule['mode'] ? $rule['percent'] : null,
			),
			array( 'id' => $id ),
			array( '%s', '%d' ),
			array( '%d' )
		);

		static::cache_delete( "id_{$id}" );

		return false !== $written;
	}

	/**
	 * Store everything the Check-in tab saves at once (#2782): who may check
	 * in, the two paths and the window's distance from each day's hours.
	 *
	 * An offset, or whether the window opens on its own, equal to the
	 * calendar's is stored as NULL, so an event left as its calendar sets it
	 * follows later changes to the calendar (#3358).
	 *
	 * @param int                $id           Booking ID.
	 * @param array<string,bool> $flags        Each of {@see AudienceCheckinPolicy::FIELDS}, and `checkin_auto` and `checkin_qr_fixed` when the form sends them.
	 * @param int                $opens_before Minutes the window opens before each day starts.
	 * @param int                $closes_after Minutes the window closes after each day ends.
	 * @return bool Whether the row was written.
	 */
	public static function set_checkin_settings( int $id, array $flags, int $opens_before, int $closes_after ): bool {
		$row     = array();
		$formats = array();
		foreach ( AudienceCheckinPolicy::FIELDS as $field ) {
			$row[ $field ] = ! empty( $flags[ $field ] ) ? 1 : 0;
			$formats[]     = '%d';
		}
		$opens_before = AudienceCheckinPolicy::clamp_offset( $opens_before );
		$closes_after = AudienceCheckinPolicy::clamp_offset( $closes_after );
		$booking      = AudienceBookingReader::get_by_id( $id );
		$calendar     = null === $booking ? null : AudienceCheckinPolicy::calendar_of( $booking );

		$row['checkin_opens_before'] = AudienceCheckinPolicy::calendar_opens_before( $calendar ) === $opens_before ? null : $opens_before;
		$row['checkin_closes_after'] = AudienceCheckinPolicy::calendar_closes_after( $calendar ) === $closes_after ? null : $closes_after;
		$formats[]                   = '%d';
		$formats[]                   = '%d';
		if ( array_key_exists( 'checkin_qr_fixed', $flags ) ) {
			$row['checkin_qr_fixed'] = $flags['checkin_qr_fixed'] ? 1 : 0;
			$formats[]               = '%d';
		}
		if ( array_key_exists( 'checkin_auto', $flags ) ) {
			$row['checkin_auto'] = AudienceCheckinPolicy::calendar_opens_itself( $calendar ) === (bool) $flags['checkin_auto'] ? null : (int) (bool) $flags['checkin_auto'];
			$formats[]           = '%d';
		}

		$written = self::db()->update( self::get_table_name(), $row, array( 'id' => $id ), $formats, array( '%d' ) );

		static::cache_delete( "id_{$id}" );

		return false !== $written;
	}

	/**
	 * Store a booking's check-out rule (#2974), bounded as it is read.
	 *
	 * @param int                  $id       Booking ID.
	 * @param array<string, mixed> $settings `required`, `rule`, `min_stay`, `opens_before`, `closes_after`.
	 * @return bool Whether the row was written.
	 */
	public static function set_checkout_settings( int $id, array $settings ): bool {
		$rule    = \FreeFormCertificate\Core\CheckoutRule::normalize(
			$settings['required'] ?? 0,
			$settings['rule'] ?? null,
			$settings['min_stay'] ?? null,
			$settings['opens_before'] ?? null,
			$settings['closes_after'] ?? null
		);
		$written = self::db()->update(
			self::get_table_name(),
			array(
				'checkout_required'     => $rule['required'] ? 1 : 0,
				'checkout_rule'         => $rule['rule'],
				'checkout_min_stay'     => $rule['min_stay'],
				'checkout_opens_before' => $rule['opens_before'],
				'checkout_closes_after' => $rule['closes_after'],
			),
			array( 'id' => $id ),
			array( '%d', '%s', '%d', '%d', '%d' ),
			array( '%d' )
		);

		static::cache_delete( "id_{$id}" );

		return false !== $written;
	}

	/**
	 * Store a booking's own post-event form settings (#1948).
	 *
	 * With `$custom` off the booking follows its calendar again, and its four
	 * columns are cleared so a stale choice cannot come back by surprise when
	 * the switch is turned on later. With it on, a form ID of 0 means the
	 * booking has no form even when its calendar does.
	 *
	 * @param int  $id             Booking ID.
	 * @param bool $custom         Whether the booking reads its own settings.
	 * @param int  $form_id        Form post ID, 0 for none.
	 * @param int  $window_days    Days the form stays open after the event.
	 * @param bool $attendees_only Whether only those present may answer.
	 * @param bool $auto_issue     Whether those who met the rule are issued from their profile (#3242).
	 * @return bool Whether the row was written.
	 */
	public static function set_post_event_form( int $id, bool $custom, int $form_id, int $window_days, bool $attendees_only, bool $auto_issue = false ): bool {
		$written = self::db()->update(
			self::get_table_name(),
			array(
				'post_event_custom'         => $custom ? 1 : 0,
				'post_event_form_id'        => $custom ? max( 0, $form_id ) : null,
				'post_event_window_days'    => $custom ? AudiencePostEventForm::normalize_window( $window_days ) : null,
				'post_event_attendees_only' => $custom ? ( $attendees_only ? 1 : 0 ) : null,
				'post_event_auto_issue'     => $custom ? ( $auto_issue ? 1 : 0 ) : null,
			),
			array( 'id' => $id ),
			array( '%d', '%d', '%d', '%d', '%d' ),
			array( '%d' )
		);

		static::cache_delete( "id_{$id}" );

		return false !== $written;
	}

	/**
	 * Set a booking's own certificate signers (#3357), NULL to follow its
	 * calendar.
	 *
	 * @param int         $id    Booking ID.
	 * @param string|null $value Signer ids by position, comma-separated, as {@see AudienceEventSigners::encode()} writes them.
	 * @return bool Whether the row was written.
	 */
	public static function set_certificate_signers( int $id, ?string $value ): bool {
		$written = self::db()->update(
			self::get_table_name(),
			array( AudienceEventSigners::COLUMN => $value ),
			array( 'id' => $id ),
			array( '%s' ),
			array( '%d' )
		);

		static::cache_delete( "id_{$id}" );

		return false !== $written;
	}

	/**
	 * Take the clashing days from a booking an override wins over (#2243).
	 *
	 * The days are added to the row's skipped days, so every reader that
	 * walks the booked days (conflicts, attendance, invitations, the .ics)
	 * stops counting them, and the days it keeps carry the hours they had:
	 * a span's are frozen before its first or last day can move. A booking
	 * left with no day is cancelled whole, with the operator's reason.
	 *
	 * Runs inside {@see self::create()}'s transaction, on a row it locked.
	 *
	 * @param object   $row    The locked row ({@see self::get_conflicts_for_update()}).
	 * @param string[] $dates  The days that clash (Y-m-d).
	 * @param string   $reason The operator's reason, for a whole cancellation.
	 * @return list<string>|null The days taken, an empty list when it was cancelled whole, NULL when the write failed.
	 */
	private static function give_way( object $row, array $dates, string $reason ): ?array {
		$id      = (int) ( $row->id ?? 0 );
		$booked  = AudienceBookingRules::booked_days( (string) ( $row->booking_date ?? '' ), isset( $row->end_date ) ? (string) $row->end_date : null, isset( $row->skipped_dates ) ? (string) $row->skipped_dates : null );
		$keeps   = array_values( array_diff( $booked, $dates ) );
		$is_span = 'span' === ( $row->time_mode ?? '' );

		if ( empty( $keeps ) ) {
			return self::cancel( $id, $reason ) ? array() : null;
		}

		// Freeze every day's hours from the row as it stands, before a day leaves it.
		$hours = array();
		foreach ( $booked as $day ) {
			$hours[ $day ] = AudienceBookingRules::stored_day_times( $row, $day );
		}

		$skipped = isset( $row->skipped_dates ) && '' !== (string) $row->skipped_dates ? json_decode( (string) $row->skipped_dates, true ) : array();
		$skipped = is_array( $skipped ) ? array_values( array_filter( $skipped, 'is_string' ) ) : array();
		$skipped = array_values( array_unique( array_merge( $skipped, array_values( array_intersect( $dates, $booked ) ) ) ) );
		sort( $skipped );

		$update = array( 'skipped_dates' => wp_json_encode( $skipped ) );
		$format = array( '%s' );
		if ( $is_span ) {
			$kept_days = array();
			foreach ( $keeps as $day ) {
				$kept_days[] = array( 'date' => $day ) + $hours[ $day ];
			}
			$update['day_times'] = AudienceBookingRules::encode_day_times( $kept_days, 'span' );
			$format[]            = '%s';
			if ( 1 === count( $keeps ) ) {
				// One day left: its hours become the row's, as a single day's are.
				$update['start_time'] = $hours[ $keeps[0] ]['start_time'];
				$update['end_time']   = $hours[ $keeps[0] ]['end_time'];
				$format[]             = '%s';
				$format[]             = '%s';
			}
		}

		$changed = self::db()->update( self::get_table_name(), $update, array( 'id' => $id ), $format, array( '%d' ) );
		static::cache_delete( "id_{$id}" );

		return false === $changed ? null : array_values( array_intersect( $dates, $booked ) );
	}

	/**
	 * Cancel a booking
	 *
	 * @param int    $id Booking ID.
	 * @param string $reason Cancellation reason (required).
	 * @return bool True when this call cancelled it; false when the reason is
	 *              empty, the write failed or the booking was not active.
	 */
	public static function cancel( int $id, string $reason ): bool {
		if ( empty( $reason ) ) {
			return false;
		}

		// Only an active booking is cancelled (#2243): two requests racing
		// on one booking used to both pass, both overwrite who cancelled it
		// and both send the e-mails. The second now changes no row.
		$wpdb = self::db();
		$sql  = $wpdb->prepare(
			"UPDATE %i SET status = 'cancelled', cancelled_by = %d, cancelled_at = %d, cancellation_reason = %s WHERE id = %d AND status = 'active'",
			self::get_table_name(),
			get_current_user_id(),
			time(),
			$reason,
			$id
		);
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The argument is the string $wpdb->prepare() returned above; the sniff cannot follow a prepared string across an assignment.
		$changed = null === $sql ? false : $wpdb->query( $sql );

		static::cache_delete( "id_{$id}" );

		return 1 === $changed;
	}

	/**
	 * Tie the occurrences of a weekly series to its first booking (#2243).
	 *
	 * Run once every occurrence is in, so a series is never left half tied:
	 * the first id is the series id, written on all of them, itself included.
	 *
	 * @param array<int> $booking_ids The occurrences, first date first.
	 * @return bool Whether every occurrence now carries the series id.
	 */
	public static function assign_series( array $booking_ids ): bool {
		return self::tie( 'series_id', $booking_ids );
	}

	/**
	 * Tie the bookings of one event across spaces to its first one (#3348),
	 * the same way {@see self::assign_series()} ties a series' dates.
	 *
	 * @param array<int> $booking_ids The event's bookings on one date, first space first.
	 * @param string     $scope       How the event counts attendance (#3348): {@see AudienceEventAttendance::SCOPE_SPACE} or {@see AudienceEventAttendance::SCOPE_EVENT}.
	 * @return bool Whether every booking now carries the event's id.
	 */
	public static function assign_group( array $booking_ids, string $scope = AudienceEventAttendance::SCOPE_SPACE ): bool {
		return self::tie( 'group_id', $booking_ids, AudienceEventAttendance::SCOPE_EVENT === $scope ? $scope : AudienceEventAttendance::SCOPE_SPACE );
	}

	/**
	 * Write the first booking's id into a column of every booking listed.
	 *
	 * @param string     $column      `series_id` or `group_id`.
	 * @param array<int> $booking_ids The bookings, the first one first.
	 * @param string     $scope       For `group_id`: the event's attendance scope, written with it.
	 * @return bool Whether every booking now carries the id.
	 */
	private static function tie( string $column, array $booking_ids, string $scope = AudienceEventAttendance::SCOPE_SPACE ): bool {
		$ids = array_values( array_filter( array_map( 'intval', $booking_ids ), static fn( int $id ): bool => $id > 0 ) );
		if ( count( $ids ) < 2 || ! in_array( $column, array( 'series_id', 'group_id' ), true ) ) {
			return false;
		}

		$wpdb         = self::db();
		$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		// The column is one of two literals, never a placeholder, so each
		// statement reads as what it writes.
		$sql = 'series_id' === $column
			? $wpdb->prepare( "UPDATE %i SET series_id = %d WHERE id IN ({$placeholders})", ...array_merge( array( self::get_table_name(), $ids[0] ), $ids ) )
			: $wpdb->prepare( "UPDATE %i SET group_id = %d, attendance_scope = %s WHERE id IN ({$placeholders})", ...array_merge( array( self::get_table_name(), $ids[0], $scope ), $ids ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The argument is the string $wpdb->prepare() returned above; the sniff cannot follow a prepared string across an assignment.
		$changed = null === $sql ? false : $wpdb->query( $sql );

		foreach ( $ids as $id ) {
			static::cache_delete( "id_{$id}" );
		}

		return count( $ids ) === $changed;
	}

	/**
	 * Delete a booking
	 *
	 * @param int $id Booking ID.
	 * @return bool
	 */
	public static function delete( int $id ): bool {
		$wpdb            = self::db();
		$table           = self::get_table_name();
		$audiences_table = self::get_booking_audiences_table_name();
		$users_table     = self::get_booking_users_table_name();

		// Delete associations first.
		$wpdb->delete( $audiences_table, array( 'booking_id' => $id ), array( '%d' ) );
		$wpdb->delete( $users_table, array( 'booking_id' => $id ), array( '%d' ) );

		// Delete the booking.
		$result = $wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) );

		static::cache_delete( "id_{$id}" );

		return false !== $result;
	}

	/**
	 * Add an audience to a booking
	 *
	 * @param int $booking_id Booking ID.
	 * @param int $audience_id Audience ID.
	 * @return bool
	 */
	public static function add_booking_audience( int $booking_id, int $audience_id ): bool {
		$wpdb  = self::db();
		$table = self::get_booking_audiences_table_name();

		$result = $wpdb->insert(
			$table,
			array(
				'booking_id'  => $booking_id,
				'audience_id' => $audience_id,
			),
			array( '%d', '%d' )
		);

		return false !== $result;
	}

	/**
	 * Keep only the entries that are actually ids.
	 *
	 * The id arrays reach this class inside a caller-supplied `$data`, so
	 * their elements are `mixed`. Casting each one straight to `int` turned
	 * anything non-numeric — a stray string, an array, null — into `0` and
	 * wrote a junction row pointing at nothing. Dropping those is the
	 * behaviour the callers already assumed.
	 *
	 * @param array<array-key, mixed> $ids Raw ids from caller-supplied data.
	 * @return list<int>
	 */
	private static function numeric_ids( array $ids ): array {
		$out = array();

		foreach ( $ids as $id ) {
			if ( is_numeric( $id ) ) {
				$out[] = (int) $id;
			}
		}

		return $out;
	}

	/**
	 * Set audiences for a booking (replace all)
	 *
	 * @param int        $booking_id Booking ID.
	 * @param array<int> $audience_ids Audience IDs.
	 * @return bool
	 */
	public static function set_booking_audiences( int $booking_id, array $audience_ids ): bool {
		$wpdb  = self::db();
		$table = self::get_booking_audiences_table_name();

		// Remove all existing.
		$wpdb->delete( $table, array( 'booking_id' => $booking_id ), array( '%d' ) );

		// Add new ones.
		foreach ( $audience_ids as $audience_id ) {
			self::add_booking_audience( $booking_id, (int) $audience_id );
		}

		return true;
	}

	/**
	 * Add a user to a booking
	 *
	 * @param int $booking_id Booking ID.
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function add_booking_user( int $booking_id, int $user_id ): bool {
		$wpdb  = self::db();
		$table = self::get_booking_users_table_name();

		$result = $wpdb->insert(
			$table,
			array(
				'booking_id' => $booking_id,
				'user_id'    => $user_id,
			),
			array( '%d', '%d' )
		);

		return false !== $result;
	}

	/**
	 * Set users for a booking (replace all)
	 *
	 * @param int        $booking_id Booking ID.
	 * @param array<int> $user_ids User IDs.
	 * @return bool
	 */
	public static function set_booking_users( int $booking_id, array $user_ids ): bool {
		$wpdb  = self::db();
		$table = self::get_booking_users_table_name();

		// Remove all existing.
		$wpdb->delete( $table, array( 'booking_id' => $booking_id ), array( '%d' ) );

		// Add new ones.
		foreach ( $user_ids as $user_id ) {
			self::add_booking_user( $booking_id, (int) $user_id );
		}

		return true;
	}
}
