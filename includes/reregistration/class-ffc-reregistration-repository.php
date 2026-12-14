<?php
/**
 * Reregistration Repository
 *
 * Handles database operations for reregistration campaigns.
 * Audiences are stored in a junction table (wp_ffc_reregistration_audiences).
 *
 * @package FreeFormCertificate\Reregistration
 * @since 4.11.0
 * @since 5.0.0 Multi-audience support via junction table.
 */

declare(strict_types=1);

namespace FreeFormCertificate\Reregistration;

use FreeFormCertificate\Audience\AudienceReader;
use FreeFormCertificate\Core\ArrayValue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- {$joins}/{$where_clause}/{$limit_clause}/{$placeholders} are fragments assembled here from literals, {$orderby}/{$order} come from an in_array() allowlist and {$id} from an int cast. Table names go through %i and every value through a placeholder.
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Every statement in this class runs against one of the plugin's own ffc_* tables, which WordPress exposes no API for. Caching is decided per read at the repository layer, not per statement (#1042).
/**
 * Database repository for reregistration records.
 *
 * @phpstan-type ReregistrationRow \stdClass&object{id: string, title: string, audience_id: string, start_date: string, end_date: string, auto_approve: string, email_invitation_enabled: string, email_reminder_enabled: string, email_confirmation_enabled: string, reminder_days: string, status: string, deadline_extended_at: ?string, created_by: string, created_at: string, updated_at: string, audience_ids?: list<int>}
 */
class ReregistrationRepository {
	use \FreeFormCertificate\Core\StaticRepositoryTrait;

	/**
	 * Cache group for reregistration queries.
	 *
	 * @return string
	 */
	protected static function cache_group(): string {
		return 'ffc_reregistrations';
	}

	/**
	 * Valid statuses for a reregistration campaign.
	 */
	public const STATUSES = array( 'draft', 'active', 'expired', 'closed' );

	/**
	 * Get human-readable status labels.
	 *
	 * @return array<string, string> Status key => translated label.
	 */
	public static function get_status_labels(): array {
		return array(
			'draft'   => __( 'Draft', 'ffcertificate' ),
			'active'  => __( 'Active', 'ffcertificate' ),
			'expired' => __( 'Expired', 'ffcertificate' ),
			'closed'  => __( 'Closed', 'ffcertificate' ),
		);
	}

	/**
	 * Get a single status label.
	 *
	 * @param string $status Status key.
	 * @return string Translated label (falls back to the key).
	 */
	public static function get_status_label( string $status ): string {
		$labels = self::get_status_labels();
		return $labels[ $status ] ?? $status;
	}

	/**
	 * Get table name.
	 *
	 * @return string
	 */
	public static function get_table_name(): string {
		return self::db()->prefix . 'ffc_reregistrations';
	}

	/**
	 * Get junction table name.
	 *
	 * @return string
	 */
	public static function get_audiences_table_name(): string {
		return self::db()->prefix . 'ffc_reregistration_audiences';
	}

	// ─────────────────────────────────────────────.
	// AUDIENCE JUNCTION TABLE.
	// ─────────────────────────────────────────────.

	/**
	 * Get audience IDs for a reregistration.
	 *
	 * @param int $reregistration_id Reregistration ID.
	 * @return array<int>
	 */
	public static function get_audience_ids( int $reregistration_id ): array {
		$wpdb  = self::db();
		$table = self::get_audiences_table_name();

		$rows = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT audience_id FROM %i WHERE reregistration_id = %d',
				$table,
				$reregistration_id
			)
		);

		return array_map( 'intval', $rows );
	}

	/**
	 * IDs of the active campaigns, oldest first.
	 *
	 * Read uncached: the daily run that uses it must see a campaign activated
	 * since the last request.
	 *
	 * @return list<int>
	 */
	public static function get_active_ids(): array {
		$wpdb = self::db();
		$ids  = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE status = 'active' ORDER BY id ASC", self::get_table_name() ) );

		return array_map( 'intval', $ids );
	}

	/**
	 * IDs of the active campaigns that send invitations, oldest first (moved
	 * from the e-mail handler's invitation sweep, #3049). Read uncached, as
	 * {@see self::get_active_ids()}.
	 *
	 * @return list<int>
	 */
	public static function get_invitation_enabled_ids(): array {
		$wpdb = self::db();
		$ids  = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE status = 'active' AND email_invitation_enabled = 1 ORDER BY id ASC",
				self::get_table_name()
			)
		);

		return array_map( 'intval', $ids );
	}

	/**
	 * The active campaigns whose reminder is due on a day: open by then and
	 * ending within their `reminder_days`, not yet ended (moved from the
	 * e-mail handler's reminder sweep, #3049). "Today" is the site's date,
	 * never the database's `CURDATE()`: the campaign dates are wall-clock
	 * values in the site's calendar (#2242). Read uncached, as a due-date
	 * sweep must be.
	 *
	 * @param string $today The site's date, Y-m-d.
	 * @return list<\stdClass> Whole campaign rows.
	 */
	public static function get_reminders_due( string $today ): array {
		$wpdb = self::db();

		/**
		 * Whole rows of the campaigns table, as objects.
		 *
		 * @var list<\stdClass>|null $rows
		 */
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i
                 WHERE status = 'active'
                   AND email_reminder_enabled = 1
                   AND DATE(start_date) <= %s
                   AND DATEDIFF(end_date, %s) <= reminder_days
                   AND DATEDIFF(end_date, %s) >= 0",
				self::get_table_name(),
				$today,
				$today,
				$today
			)
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Set audience IDs for a reregistration (replaces all existing).
	 *
	 * @param int        $reregistration_id Reregistration ID.
	 * @param array<int> $audience_ids      Audience IDs.
	 * @return void
	 */
	public static function set_audience_ids( int $reregistration_id, array $audience_ids ): void {
		$wpdb  = self::db();
		$table = self::get_audiences_table_name();

		$wpdb->delete( $table, array( 'reregistration_id' => $reregistration_id ), array( '%d' ) );

		foreach ( array_unique( array_filter( array_map( 'intval', $audience_ids ) ) ) as $aud_id ) {
			$wpdb->insert(
				$table,
				array(
					'reregistration_id' => $reregistration_id,
					'audience_id'       => $aud_id,
				),
				array( '%d', '%d' )
			);
		}
	}

	/**
	 * Which of the given users are still members of the campaign (#2688).
	 *
	 * Membership is the campaign's audiences with their descendants, the set
	 * the seeding and {@see self::get_active_for_user()} read. A submission
	 * row outlives a membership, so whoever reads rows to act on them asks
	 * here first.
	 *
	 * @param int        $reregistration_id Campaign ID.
	 * @param array<int> $user_ids          Candidates.
	 * @return array<int, true> User ID => true for every member.
	 */
	public static function members_among( int $reregistration_id, array $user_ids ): array {
		if ( array() === $user_ids ) {
			return array();
		}
		$audiences = AudienceReader::with_descendants( self::get_audience_ids( $reregistration_id ) );
		return AudienceReader::members_among( $audiences, $user_ids );
	}

	/**
	 * Get audience objects for a reregistration (with name and color).
	 *
	 * @param int $reregistration_id Reregistration ID.
	 * @return list<\stdClass&object{id: numeric-string, name: string, color: string}>
	 */
	public static function get_audiences( int $reregistration_id ): array {
		$wpdb      = self::db();
		$junction  = self::get_audiences_table_name();
		$audiences = AudienceReader::get_table_name();

		$results = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT a.id, a.name, a.color
                 FROM %i ra
                 JOIN %i a ON ra.audience_id = a.id
                 WHERE ra.reregistration_id = %d
                 ORDER BY a.name ASC',
				$junction,
				$audiences,
				$reregistration_id
			)
		);
		/**
		 * Cast wpdb result to typed shape.
		 *
		 * @var list<\stdClass&object{id: numeric-string, name: string, color: string}>
		 */
		return is_array( $results ) ? $results : array();
	}

	// ─────────────────────────────────────────────.
	// CRUD.
	// ─────────────────────────────────────────────.

	/**
	 * Get a reregistration by ID.
	 *
	 * @param int $id Reregistration ID.
	 * @return ReregistrationRow|null
	 */
	public static function get_by_id( int $id ): ?object {
		/**
		 * The object cache is untyped — `wp_cache_get()` returns mixed — and
		 * this key is the one written a few lines below, so the assertion is
		 * checkable against the `cache_set()` in the same method. It is stated
		 * per key rather than on the trait's `cache_get()` because the cache
		 * is heterogeneous: this class also stores other shapes under other
		 * keys, and one type on the accessor would be a lie for those.
		 *
		 * @var ReregistrationRow|false $cached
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
		 * @var ReregistrationRow|null $result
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
	 * Get all reregistrations with optional filters.
	 *
	 * @param array<string, mixed> $filters {
	 *     Optional. Query filters.
	 *     @type int    $audience_id Filter by audience (campaigns that include this audience).
	 *     @type string $status      Filter by status.
	 *     @type string $search      Search in title.
	 *     @type string $orderby     Column to order by. Default 'created_at'.
	 *     @type string $order       ASC or DESC. Default 'DESC'.
	 *     @type int    $limit       Max results. Default 0 (no limit).
	 *     @type int    $offset      Offset. Default 0.
	 * }
	 * @return list<ReregistrationRow>
	 */
	public static function get_all( array $filters = array() ): array {
		$wpdb     = self::db();
		$table    = self::get_table_name();
		$junction = self::get_audiences_table_name();

		$defaults = array(
			'audience_id' => null,
			'status'      => null,
			'search'      => null,
			'orderby'     => 'created_at',
			'order'       => 'DESC',
			'limit'       => 0,
			'offset'      => 0,
		);
		$filters  = wp_parse_args( $filters, $defaults );

		$joins  = '';
		$where  = array();
		$values = array( $table );

		if ( null !== $filters['audience_id'] ) {
			$joins    = 'JOIN %i ra_filter ON r.id = ra_filter.reregistration_id AND ra_filter.audience_id = %d';
			$values[] = $junction;
			$values[] = ArrayValue::int( $filters, 'audience_id' );
		}

		if ( null !== $filters['status'] ) {
			$where[]  = 'r.status = %s';
			$values[] = $filters['status'];
		}

		if ( ! empty( $filters['search'] ) ) {
			$where[]  = 'r.title LIKE %s';
			$values[] = '%' . $wpdb->esc_like( ArrayValue::string( $filters, 'search' ) ) . '%';
		}

		$where_clause = ! empty( $where ) ? 'WHERE ' . implode( ' AND ', $where ) : '';

		$allowed_orderby = array( 'title', 'start_date', 'end_date', 'status', 'created_at' );
		$orderby         = in_array( $filters['orderby'], $allowed_orderby, true ) ? $filters['orderby'] : 'created_at';
		$order           = strtoupper( ArrayValue::string( $filters, 'order' ) ) === 'ASC' ? 'ASC' : 'DESC';
		$limit_clause    = ArrayValue::int( $filters, 'limit' ) > 0 ? sprintf( 'LIMIT %d OFFSET %d', ArrayValue::int( $filters, 'limit' ), ArrayValue::int( $filters, 'offset' ) ) : '';

		$sql = "SELECT DISTINCT r.*
                FROM %i r
                {$joins}
                {$where_clause}
                ORDER BY r.{$orderby} {$order}
                {$limit_clause}";

		/**
		 * `$sql` interpolates `{$joins}`, `{$where_clause}`, `{$orderby}`, `{$order}`
		 * and `{$limit_clause}`, so it is a runtime string, not `literal-string`.
		 * Nothing request-derived reaches the SQL text: the joins and WHERE fragments
		 * are literals carrying placeholders (values travel in `$values`), `$orderby`
		 * is allowlisted, `$order` collapses to ASC/DESC, and the table is bound
		 * with `%i`.
		 *
		 * @phpstan-ignore argument.type
		 */
		$sql = $wpdb->prepare( $sql, $values );

		$results = $wpdb->get_results( $sql );
		/**
		 * Cast wpdb result to typed shape.
		 *
		 * @var list<ReregistrationRow>
		 */
		return is_array( $results ) ? $results : array();
	}

	/**
	 * Count reregistrations with filters.
	 *
	 * @param array<string, mixed> $filters Same filters as get_all.
	 * @return int
	 */
	public static function count( array $filters = array() ): int {
		$wpdb     = self::db();
		$table    = self::get_table_name();
		$junction = self::get_audiences_table_name();

		$joins  = '';
		$where  = array();
		$values = array( $table );

		// The filters arrive untyped from the caller and are bound
		// straight into the statement, so they are read through
		// `ArrayValue` rather than passed on: a non-scalar binds as the
		// literal `Array`, which matches nothing and says nothing (#1060).
		if ( ! empty( $filters['audience_id'] ) ) {
			$joins    = 'JOIN %i ra_filter ON r.id = ra_filter.reregistration_id AND ra_filter.audience_id = %d';
			$values[] = $junction;
			$values[] = ArrayValue::int( $filters, 'audience_id' );
		}

		if ( ! empty( $filters['status'] ) ) {
			$where[]  = 'r.status = %s';
			$values[] = ArrayValue::string( $filters, 'status' );
		}

		$where_clause = ! empty( $where ) ? 'WHERE ' . implode( ' AND ', $where ) : '';

		$sql = "SELECT COUNT(DISTINCT r.id) FROM %i r {$joins} {$where_clause}";

		$sql = $wpdb->prepare( $sql, $values );

		return (int) $wpdb->get_var( $sql );
	}

	/**
	 * Create a reregistration campaign.
	 *
	 * @param array<string, mixed> $data Campaign data (audience_ids handled separately).
	 * @return int|false Reregistration ID or false on failure.
	 */
	public static function create( array $data ) {
		$wpdb  = self::db();
		$table = self::get_table_name();

		$defaults = array(
			'title'                      => '',
			'start_date'                 => '',
			'end_date'                   => '',
			'auto_approve'               => 0,
			'email_invitation_enabled'   => 0,
			'email_reminder_enabled'     => 0,
			'email_confirmation_enabled' => 0,
			'reminder_days'              => 7,
			'status'                     => 'draft',
			'created_by'                 => get_current_user_id(),
		);
		$data     = wp_parse_args( $data, $defaults );

		$result = $wpdb->insert(
			$table,
			array(
				'title'                      => sanitize_text_field( ArrayValue::string( $data, 'title' ) ),
				'start_date'                 => $data['start_date'],
				'end_date'                   => $data['end_date'],
				'auto_approve'               => ( ArrayValue::bool( $data, 'auto_approve' ) ? 1 : 0 ),
				'email_invitation_enabled'   => ( ArrayValue::bool( $data, 'email_invitation_enabled' ) ? 1 : 0 ),
				'email_reminder_enabled'     => ( ArrayValue::bool( $data, 'email_reminder_enabled' ) ? 1 : 0 ),
				'email_confirmation_enabled' => ( ArrayValue::bool( $data, 'email_confirmation_enabled' ) ? 1 : 0 ),
				'reminder_days'              => ArrayValue::int( $data, 'reminder_days' ),
				'status'                     => $data['status'],
				'created_by'                 => ArrayValue::int( $data, 'created_by' ),
			),
			array( '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%s', '%d' )
		);

		return $result ? $wpdb->insert_id : false;
	}

	/**
	 * Update a reregistration campaign.
	 *
	 * @param int                  $id   Reregistration ID.
	 * @param array<string, mixed> $data Update data.
	 * @return bool
	 */
	public static function update( int $id, array $data ): bool {
		$wpdb  = self::db();
		$table = self::get_table_name();

		unset( $data['id'], $data['created_by'], $data['created_at'] );

		if ( empty( $data ) ) {
			return false;
		}

		$update_data = array();
		$format      = array();

		$field_formats = array(
			'title'                      => '%s',
			'start_date'                 => '%s',
			'end_date'                   => '%s',
			'auto_approve'               => '%d',
			'email_invitation_enabled'   => '%d',
			'email_reminder_enabled'     => '%d',
			'email_confirmation_enabled' => '%d',
			'reminder_days'              => '%d',
			'status'                     => '%s',
		);

		foreach ( $data as $key => $value ) {
			if ( ! isset( $field_formats[ $key ] ) ) {
				continue;
			}
			if ( 'title' === $key ) {
				$value = sanitize_text_field( ArrayValue::string( $data, $key ) );
			}
			$update_data[ $key ] = $value;
			$format[]            = $field_formats[ $key ];
		}

		if ( empty( $update_data ) ) {
			return false;
		}

		// `ArrayValue::string()` rather than a cast: at level 9 the value is
		// `mixed`, and converting `mixed` to string is exactly what the row-shape
		// guard refuses. It is the same helper the loop above uses for `title`.
		if ( isset( $update_data['end_date'] ) && self::is_deadline_extension( $id, ArrayValue::string( $update_data, 'end_date' ) ) ) {
			$update_data['deadline_extended_at'] = time();
			$format[]                            = '%d';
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
	 * Whether a new `end_date` pushes the campaign's deadline FORWARD.
	 *
	 * Only an extension is an event worth recording (#1190): the invitation
	 * button re-invites whoever has not finished, and shortening a deadline —
	 * or correcting a typo backwards — must not trigger that. A deadline that
	 * does not move is not an extension either.
	 *
	 * `end_date` is wall-clock (Category B, `DATETIME` with no timezone
	 * semantics), so the two are compared as stored rather than converted.
	 *
	 * @param int    $id       Campaign ID.
	 * @param string $end_date The incoming `end_date`.
	 * @return bool
	 */
	private static function is_deadline_extension( int $id, string $end_date ): bool {
		$current = self::get_by_id( $id );
		if ( ! $current || empty( $current->end_date ) ) {
			return false;
		}

		return strtotime( $end_date ) > strtotime( (string) $current->end_date );
	}

	/**
	 * Delete a reregistration campaign, its audience links, and submissions.
	 *
	 * @param int $id Reregistration ID.
	 * @return bool
	 */
	public static function delete( int $id ): bool {
		$wpdb       = self::db();
		$table      = self::get_table_name();
		$subs_table = ReregistrationSubmissionReader::get_table_name();
		$junction   = self::get_audiences_table_name();

		// Delete submissions first.
		$wpdb->delete( $subs_table, array( 'reregistration_id' => $id ), array( '%d' ) );

		// Delete audience links.
		$wpdb->delete( $junction, array( 'reregistration_id' => $id ), array( '%d' ) );

		// Delete the campaign.
		$result = $wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) );

		static::cache_delete( "id_{$id}" );

		return false !== $result;
	}

	// ─────────────────────────────────────────────.
	// ACTIVE LOOKUPS (frontend)
	// ─────────────────────────────────────────────.

	/**
	 * Get active reregistrations for a specific audience.
	 *
	 * Finds campaigns whose audience set includes the given audience
	 * or any of its parent audiences.
	 *
	 * @param int $audience_id Audience ID.
	 * @return list<ReregistrationRow>
	 */
	public static function get_active_for_audience( int $audience_id ): array {
		$audience = AudienceReader::get_by_id( $audience_id );
		if ( ! $audience ) {
			return array();
		}

		// Collect this audience + parents.
		$audience_ids = array( $audience_id );
		$current      = $audience;
		while ( ! empty( $current->parent_id ) ) {
			$audience_ids[] = (int) $current->parent_id;
			$current        = AudienceReader::get_by_id( (int) $current->parent_id );
			if ( ! $current ) {
				break;
			}
		}

		$wpdb     = self::db();
		$table    = self::get_table_name();
		$junction = self::get_audiences_table_name();

		$placeholders = implode( ',', array_fill( 0, count( $audience_ids ), '%d' ) );

        // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders is %d repeated to match count($audience_ids); $wpdb->prepare accepts a single array of args. Interpolated* and UnfinishedPrepare are file-disabled above.
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT r.* FROM %i r
                 JOIN %i ra ON r.id = ra.reregistration_id
                 WHERE ra.audience_id IN ({$placeholders})
                 AND r.status = 'active'
                 ORDER BY r.start_date ASC",
				array_merge( array( $table, $junction ), $audience_ids )
			)
		);
        // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		/**
		 * Cast wpdb result to typed shape.
		 *
		 * @var list<ReregistrationRow>
		 */
		return is_array( $results ) ? $results : array();
	}

	/**
	 * Expired campaigns in which the user holds an APPROVED submission (#1887).
	 *
	 * The source of the dashboard's approved banner after a campaign has
	 * ended: the daily run moves the campaign to `expired`, which takes it out
	 * of {@see self::get_active_for_user()}, while the banner is meant to stay
	 * for a window after the later of the end and the approval. Bounded three
	 * ways: this user's approved submissions only, `expired` campaigns only,
	 * and at most `$limit` rows, newest end first. When a window is given, a
	 * campaign must also have ended on or after `$end_on_or_after` (wall-clock
	 * DATETIME, site time) OR been approved at or after `$reviewed_at_or_after`
	 * (unix UTC) -- either can be the later anchor, so either keeps the row.
	 * The exact cut-off is `ReregistrationBannerWindow`'s; this only keeps the
	 * read small.
	 *
	 * @param int         $user_id              User ID.
	 * @param string|null $end_on_or_after      Lower bound on `end_date`, or null for no date bound.
	 * @param int         $reviewed_at_or_after Lower bound on `reviewed_at`; ignored without the first bound.
	 * @param int         $limit                Maximum rows.
	 * @return list<ReregistrationRow>
	 */
	public static function get_expired_with_approved_submission( int $user_id, ?string $end_on_or_after, int $reviewed_at_or_after, int $limit ): array {
		$wpdb       = self::db();
		$table      = self::get_table_name();
		$subs_table = ReregistrationSubmissionReader::get_table_name();

		if ( null === $end_on_or_after ) {
			$sql = $wpdb->prepare(
				"SELECT r.* FROM %i r
                 JOIN %i s ON s.reregistration_id = r.id
                 WHERE s.user_id = %d AND s.status = 'approved' AND r.status = 'expired'
                 ORDER BY r.end_date DESC
                 LIMIT %d",
				$table,
				$subs_table,
				$user_id,
				max( 1, $limit )
			);
		} else {
			$sql = $wpdb->prepare(
				"SELECT r.* FROM %i r
                 JOIN %i s ON s.reregistration_id = r.id
                 WHERE s.user_id = %d AND s.status = 'approved' AND r.status = 'expired'
                 AND ( r.end_date >= %s OR s.reviewed_at >= %d )
                 ORDER BY r.end_date DESC
                 LIMIT %d",
				$table,
				$subs_table,
				$user_id,
				$end_on_or_after,
				$reviewed_at_or_after,
				max( 1, $limit )
			);
		}

		if ( ! is_string( $sql ) ) {
			return array();
		}

		/**
		 * Cast wpdb result to typed shape.
		 *
		 * @var list<ReregistrationRow>|null $results
		 */
		$results = $wpdb->get_results( $sql );

		return is_array( $results ) ? $results : array();
	}

	/**
	 * Get active reregistrations for a user based on their audience memberships.
	 *
	 * @param int $user_id User ID.
	 * @return list<ReregistrationRow>
	 */
	public static function get_active_for_user( int $user_id ): array {
		$audiences = AudienceReader::get_user_audiences( $user_id );
		if ( empty( $audiences ) ) {
			return array();
		}

		// Every membership's chain from the cache, then one query for all of
		// them instead of one per membership (#3129). The result keeps
		// get_active_for_audience()'s order per membership, in membership order.
		$ids = array_map( static fn( object $audience ): int => (int) $audience->id, $audiences );
		AudienceReader::prime_ancestry( $ids );
		$chains = array();
		foreach ( $ids as $id ) {
			$chains[ $id ] = array_flip( AudienceReader::get_ancestor_ids( $id ) );
		}
		$all_ids = array_keys( array_replace( ...array_values( $chains ) ) );

		$wpdb         = self::db();
		$placeholders = implode( ',', array_fill( 0, count( $all_ids ), '%d' ) );
        // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders is %d repeated to match count($all_ids); $wpdb->prepare accepts a single array of args. Interpolated* and UnfinishedPrepare are file-disabled above.
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT r.*, ra.audience_id AS ffc_via_audience FROM %i r
                 JOIN %i ra ON r.id = ra.reregistration_id
                 WHERE ra.audience_id IN ({$placeholders})
                 AND r.status = 'active'
                 ORDER BY r.start_date ASC, r.id ASC",
				array_merge( array( self::get_table_name(), self::get_audiences_table_name() ), $all_ids )
			)
		);
        // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$results = is_array( $results ) ? $results : array();

		$rows = array();
		$via  = array();
		foreach ( $results as $row ) {
			$reg_id = (int) $row->id;
			$via[ $reg_id ][ (int) $row->ffc_via_audience ] = true;
			if ( ! isset( $rows[ $reg_id ] ) ) {
				unset( $row->ffc_via_audience );
				$rows[ $reg_id ] = $row;
			}
		}

		$all_regs = array();
		$seen_ids = array();
		foreach ( $chains as $chain ) {
			foreach ( $rows as $reg_id => $reg ) {
				if ( ! isset( $seen_ids[ $reg_id ] ) && array() !== array_intersect_key( $via[ $reg_id ], $chain ) ) {
					$seen_ids[ $reg_id ] = true;
					$all_regs[]          = $reg;
				}
			}
		}

		/**
		 * Cast wpdb result to typed shape.
		 *
		 * @var list<ReregistrationRow> $all_regs
		 */
		return $all_regs;
	}

	// ─────────────────────────────────────────────.
	// EXPIRATION.
	// ─────────────────────────────────────────────.

	/**
	 * Reopen the submissions a previous expiry closed (#1125).
	 *
	 * The exact inverse of the `expired` write in {@see self::expire_overdue()},
	 * and deliberately no wider. When a campaign expires, every submission
	 * still at `pending` / `in_progress` is moved to `expired`; reactivating
	 * the campaign has to undo that, or the users from the previous cycle sit
	 * at a status that neither lets them submit nor renders a banner — the
	 * defect the 6.24.0 smoke found, where reactivation was silent on both
	 * ends.
	 *
	 * **Only `expired` is touched.** `approved` and `submitted` are records of
	 * something the user actually delivered; reopening those would discard a
	 * delivery, and an administrator who wants that deletes the submission
	 * instead — which lands the user on `no_submission`, submittable since
	 * this same issue.
	 *
	 * They return to `pending`, not `in_progress`: `pending` is the state the
	 * seeding creates, and it is what `ReregistrationEmailHandler::send_invitations()`
	 * queries — so the invitation email, which the reactivation also failed to
	 * send, starts working again as a consequence rather than as a second fix.
	 *
	 * @param int $reregistration_id Reregistration ID.
	 * @return int Number of submissions reopened.
	 */
	public static function reopen_expired_submissions( int $reregistration_id ): int {
		$wpdb       = self::db();
		$subs_table = ReregistrationSubmissionReader::get_table_name();

		$sql = $wpdb->prepare(
			"UPDATE %i SET status = 'pending', updated_at = %s
			WHERE reregistration_id = %d AND status = 'expired'",
			$subs_table,
			current_time( 'mysql' ),
			$reregistration_id
		);

		if ( ! is_string( $sql ) ) {
			return 0;
		}

		$reopened = $wpdb->query( $sql );

		return is_int( $reopened ) ? $reopened : 0;
	}

	/**
	 * Expire overdue reregistrations.
	 *
	 * Changes status from 'active' to 'expired' for campaigns past end_date.
	 * Also updates pending/in_progress submissions to 'expired'.
	 *
	 * @return void
	 */
	public static function expire_overdue(): void {
		$wpdb       = self::db();
		$table      = self::get_table_name();
		$subs_table = ReregistrationSubmissionReader::get_table_name();

		// Find active reregistrations past end date.
		$overdue = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id FROM %i WHERE status = 'active' AND end_date < %s",
				$table,
				current_time( 'mysql' )
			)
		);

		if ( ! is_array( $overdue ) || empty( $overdue ) ) {
			return;
		}

		foreach ( $overdue as $row ) {
			// Expire the campaign.
			$wpdb->update(
				$table,
				array( 'status' => 'expired' ),
				array( 'id' => (int) $row->id ),
				array( '%s' ),
				array( '%d' )
			);

			// The status changed under the object cache's feet: without this a
			// persistent cache kept answering `active` for the campaign (#2242).
			static::cache_delete( 'id_' . (int) $row->id );

			// The submissions it expires are cached too, in the submissions'
			// group; their ids are read before the write so each is dropped.
			$expired_ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT id FROM %i WHERE reregistration_id = %d AND status IN ('pending', 'in_progress')",
					$subs_table,
					(int) $row->id
				)
			);

			// Expire pending/in_progress submissions.
			$update_sql = $wpdb->prepare(
				"UPDATE %i SET status = 'expired', updated_at = %s
                WHERE reregistration_id = %d AND status IN ('pending', 'in_progress')",
				$subs_table,
				current_time( 'mysql' ),
				(int) $row->id
			);
			if ( is_string( $update_sql ) ) {
				$wpdb->query( $update_sql );
			}

			foreach ( (array) $expired_ids as $submission_id ) {
				wp_cache_delete( 'id_' . (int) $submission_id, 'ffc_rereg_submissions' );
			}
		}
	}

	// ─────────────────────────────────────────────.
	// AFFECTED MEMBERS.
	// ─────────────────────────────────────────────.

	/**
	 * Get all user IDs affected by a reregistration's audience set.
	 *
	 * @param int $reregistration_id Reregistration ID.
	 * @return array<int> User IDs.
	 */
	public static function get_affected_user_ids_for_reregistration( int $reregistration_id ): array {
		$audience_ids = self::get_audience_ids( $reregistration_id );
		return self::get_user_ids_for_audiences( $audience_ids );
	}

	/**
	 * Get all user IDs a reregistration's audience set reaches — descendants
	 * included.
	 *
	 * **The `true` is the whole point** (#1190). It used to be absent, and that
	 * made this query disagree with {@see self::get_active_for_audience()},
	 * which decides who *sees* the campaign: that one walks UP from the user's
	 * own audiences to their parents, so a campaign pinned to a parent P shows
	 * to a member of a child C. This one did not walk DOWN, so that same person
	 * was not in the affected set — they saw the banner, had no submission row
	 * and got no invitation.
	 *
	 * The two are not competing directions, which is how the issue framed it
	 * and why it is worth writing down: *"the campaign reaches the descendants
	 * of its audience"* seen from the user's side **is** *"walk up from my
	 * audiences until I find a campaign"*. Walking up was already right; what
	 * was missing was this side mirroring it. Siblings are reached by neither,
	 * and a campaign on a child never reaches its parent — both correct.
	 *
	 * The rest of the codebase already read "members" as including descendants:
	 * the audience-scheduling module passes `true` at four sites. This was the
	 * one that did not.
	 *
	 * Three consumers share this, so they cannot disagree: the seeding
	 * ({@see ReregistrationSubmissionWriter::create_for_audience_members()}),
	 * the count the operator is shown while building the campaign
	 * ({@see ReregistrationAjaxHandler}) — which used to *confirm* the wrong
	 * seeding rather than contradict it — and
	 * {@see self::get_affected_user_ids_for_reregistration()}.
	 *
	 * @param array<int> $audience_ids Audience IDs; each one cascades to its descendants.
	 * @return array<int> User IDs.
	 */
	public static function get_user_ids_for_audiences( array $audience_ids ): array {
		$user_ids = array();

		foreach ( $audience_ids as $aud_id ) {
			$members  = AudienceReader::get_members( (int) $aud_id, true );
			$user_ids = array_merge( $user_ids, $members );
		}

		return array_unique( $user_ids );
	}
}
