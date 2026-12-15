<?php
/**
 * Audience Reader
 *
 * Read-side of the audience repository split (#563 backlog, A6). Holds every
 * SELECT / lookup / hierarchy-walk query and the derived read helpers. Writes
 * live in {@see AudienceWriter}. Callers depend on this reader (reads) and the
 * writer (writes) directly; the delegating façade was retired in #563 B3-A.
 *
 * @since   6.12.0
 * @package FreeFormCertificate\Audience
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

use FreeFormCertificate\Core\ArrayValue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- {$where_clause}/{$limit_clause}/{$placeholders} are fragments assembled here, {$orderby} comes from sanitize_sql_orderby() and {$id} from an int cast. Table names go through %i and every value through a placeholder.
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Every statement in this class runs against one of the plugin's own ffc_* tables, which WordPress exposes no API for. Caching is decided per read at the repository layer, not per statement (#1042).
/**
 * Read queries for audience records.
 *
 * @since 6.12.0
 *
 * @phpstan-type AudienceRow \stdClass&object{id: numeric-string, name: string, color: string, parent_id: numeric-string|null, status: string, created_by: numeric-string, created_at: string, updated_at: string, allow_self_join?: numeric-string, members_only?: numeric-string, require_membership?: numeric-string, children?: list<\stdClass>, depth?: int<0, 2>}
 */
class AudienceReader {
	use \FreeFormCertificate\Core\StaticRepositoryTrait;

	/**
	 * Cache group for this repository.
	 *
	 * Must match {@see AudienceWriter::cache_group()} so writes invalidate
	 * the entries reads populate.
	 *
	 * @return string
	 */
	protected static function cache_group(): string {
		return 'ffc_audiences';
	}

	/**
	 * Object-cache group for versioned query/aggregate results (counts,
	 * searches). Separate from the by-id {@see self::cache_group()} group so
	 * the whole set can be retired with a single version bump — the keys are
	 * `md5( args )` hashes that can't be enumerated at write time (#644).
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
	 * The self-join state of an audience's children and grandchildren when
	 * some allow it and others do not (#1896): no choice can be read back, so
	 * none is shown as selected (#1901).
	 *
	 * @var string
	 */
	public const DESCENDANTS_SELF_JOIN_MIXED = 'mixed';

	/**
	 * Levels the audience tree may have: a top-level audience, its groups
	 * and their sub-groups (#2243).
	 */
	public const MAX_LEVELS = 3;

	/**
	 * Get audiences table name
	 *
	 * @return string
	 */
	public static function get_table_name(): string {
		return self::db()->prefix . 'ffc_audiences';
	}

	/**
	 * Get members table name
	 *
	 * @return string
	 */
	public static function get_members_table_name(): string {
		return self::db()->prefix . 'ffc_audience_members';
	}

	/**
	 * List every audience id regardless of status — used by callers
	 * that need to iterate the full set without applying the public
	 * `status='active'` filter that `get_all()` defaults to.
	 *
	 * Issue #340 centralization (extracted from the standard-fields
	 * seeder's `seed_all_existing_audiences()` flow).
	 *
	 * @since 6.6.2
	 * @return list<int>
	 */
	public static function get_all_ids(): array {
		$wpdb  = self::db();
		$table = self::get_table_name();

		$ids = $wpdb->get_col(
			$wpdb->prepare( 'SELECT id FROM %i', $table )
		);

		return array_map( 'intval', $ids );
	}

	/**
	 * The user's membership rows among the given audiences, by name: each
	 * row's `id`, `name`, `allow_self_join` and `membership_id`, as `$wpdb`
	 * returns them (moved from `AudienceTreeRules::memberships()`, #3049).
	 *
	 * @param int        $user_id      User ID.
	 * @param array<int> $audience_ids Audiences to look in; not empty.
	 * @return array<int, array<string, mixed>>
	 */
	public static function membership_rows_in( int $user_id, array $audience_ids ): array {
		$wpdb         = self::db();
		$placeholders = implode( ',', array_fill( 0, count( $audience_ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The replacements are one array: two tables, the user and one id per %d in $placeholders.
		$sql = $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$placeholders} is %d repeated to match count( $audience_ids ); the tables go through %i and the ids are bound as a single array.
			"SELECT a.id, a.name, a.allow_self_join, m.id AS membership_id FROM %i m INNER JOIN %i a ON a.id = m.audience_id WHERE m.user_id = %d AND a.id IN ({$placeholders}) ORDER BY a.name ASC",
			array_merge( array( self::get_members_table_name(), self::get_table_name(), $user_id ), $audience_ids )
		);
		if ( ! is_string( $sql ) ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The argument is the string $wpdb->prepare() returned above; the sniff cannot follow a prepared string across an assignment.
		$rows = $wpdb->get_results( $sql, ARRAY_A );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * The groups the user holds that allow self-join, at any level (moved
	 * from `AudienceTreeRules::groups_kept_on_leave_all()`, #3049).
	 *
	 * @param int $user_id User ID.
	 * @return array<int, string> Audience ids, as `$wpdb` returns them.
	 */
	public static function self_join_group_ids_of( int $user_id ): array {
		$wpdb = self::db();

		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT m.audience_id FROM %i m INNER JOIN %i a ON a.id = m.audience_id WHERE m.user_id = %d AND a.allow_self_join = 1',
				self::get_members_table_name(),
				self::get_table_name(),
				$user_id
			)
		);

		return array_map( 'strval', $ids );
	}

	/**
	 * The audience of a name, any status, or 0 (moved from the audience CSV
	 * importer, #3049). Not cached: an import creates audiences as it goes,
	 * so a cached miss would duplicate one.
	 *
	 * @param string $name Audience name.
	 * @return int
	 */
	public static function find_id_by_name( string $name ): int {
		$wpdb = self::db();

		$id = $wpdb->get_var(
			$wpdb->prepare( 'SELECT id FROM %i WHERE name = %s LIMIT 1', self::get_table_name(), $name )
		);

		return $id ? (int) $id : 0;
	}

	/**
	 * A group a member may leave on their own: one that allows self-join,
	 * at any level of its tree (moved from the user audience REST
	 * controller, #3047).
	 *
	 * @param int $audience_id Audience ID.
	 * @return \stdClass|null The row's `id` and `name`, or null when there is no such group.
	 */
	public static function get_self_joinable( int $audience_id ): ?\stdClass {
		$wpdb = self::db();

		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, name FROM %i WHERE id = %d AND allow_self_join = 1',
				self::get_table_name(),
				$audience_id
			)
		);

		return $row instanceof \stdClass ? $row : null;
	}

	/**
	 * Audiences (active only) the user is a member of, including only
	 * the columns the public profile chips need: `name`, `color`. Used
	 * by the REST `/me/profile` endpoint — keeping the column list
	 * narrow avoids paying the SELECT * cost when only the badge
	 * surface is rendered.
	 *
	 * Issue #340 centralization.
	 *
	 * @since 6.6.2
	 * @param int $user_id WP user id.
	 * @return list<array{name: string, color: string}>
	 */
	public static function get_user_audience_badges( int $user_id ): array {
		if ( $user_id <= 0 ) {
			return array();
		}
		$wpdb          = self::db();
		$table         = self::get_table_name();
		$members_table = self::get_members_table_name();

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT a.name, a.color
				FROM %i m
				INNER JOIN %i a ON a.id = m.audience_id
				WHERE m.user_id = %d AND a.status = 'active'
				ORDER BY a.name ASC",
				$members_table,
				$table,
				$user_id
			),
			ARRAY_A
		);

		/**
		 * Rows as `$wpdb` hands them back, checked against the SELECT above.
		 *
		 * @var list<array{name: string, color: string|null}>|null $rows
		 */
		if ( ! is_array( $rows ) ) {
			return array();
		}

		$out = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'name'  => $row['name'],
				'color' => (string) ( $row['color'] ?? '' ),
			);
		}
		return $out;
	}

	/**
	 * Get all audiences
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return list<AudienceRow>
	 */
	public static function get_all( array $args = array() ): array {
		$wpdb  = self::db();
		$table = self::get_table_name();

		$defaults = array(
			'parent_id' => null, // null = all, 0 = only parents, >0 = children of specific parent.
			'status'    => null,
			'orderby'   => 'name',
			'order'     => 'ASC',
			'limit'     => 0,
			'offset'    => 0,
		);
		$args     = wp_parse_args( $args, $defaults );

		$where  = array();
		$values = array();

		if ( null !== $args['parent_id'] ) {
			if ( 0 === $args['parent_id'] ) {
				$where[] = 'parent_id IS NULL';
			} else {
				$where[]  = 'parent_id = %d';
				$values[] = $args['parent_id'];
			}
		}

		if ( $args['status'] ) {
			$where[]  = 'status = %s';
			$values[] = $args['status'];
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
		 * @var list<AudienceRow>
		 */
		return is_array( $results ) ? $results : array();
	}

	/**
	 * Get audience by ID
	 *
	 * @param int $id Audience ID.
	 * @return AudienceRow|null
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
		 * @var AudienceRow|false $cached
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
		 * @var AudienceRow|null $result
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
	 * Load several audiences into the cache {@see self::get_by_id()} reads, in
	 * one query for the ones not cached yet (#3129). A missing id stays
	 * uncached, as get_by_id() leaves it.
	 *
	 * @param array<int|string> $ids Audience ids.
	 * @return list<AudienceRow> The rows found, cached or loaded.
	 */
	public static function prime( array $ids ): array {
		$ids     = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );
		$rows    = array();
		$missing = array();
		foreach ( $ids as $id ) {
			/**
			 * The key {@see self::get_by_id()} writes.
			 *
			 * @var AudienceRow|false $cached
			 */
			$cached = static::cache_get( "id_{$id}" );
			if ( false === $cached ) {
				$missing[] = $id;
			} else {
				$rows[] = $cached;
			}
		}
		if ( array() === $missing ) {
			return $rows;
		}

		$wpdb         = self::db();
		$placeholders = implode( ',', array_fill( 0, count( $missing ), '%d' ) );
		$found        = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$placeholders} is %d repeated to match count( $missing ); the table goes through %i and the ids are bound as a single array.
			$wpdb->prepare( "SELECT * FROM %i WHERE id IN ({$placeholders})", array_merge( array( self::get_table_name() ), $missing ) )
		);
		/**
		 * Cast wpdb result to typed shape.
		 *
		 * @var list<AudienceRow> $found
		 */
		$found = is_array( $found ) ? $found : array();
		foreach ( $found as $row ) {
			static::cache_set( 'id_' . (int) $row->id, $row );
			$rows[] = $row;
		}
		return $rows;
	}

	/**
	 * Load the audiences and every ancestor of each into the cache, one query
	 * per level of the hierarchy instead of one per audience (#3129), so the
	 * walks up the chain that follow ({@see self::get_ancestor_ids()}, the
	 * custom-field levels, the reregistration lookups) read from the cache.
	 *
	 * @param array<int|string> $ids Audience ids.
	 * @return void
	 */
	public static function prime_ancestry( array $ids ): void {
		$visited = array();
		// The hierarchy is at most three levels deep; the bound also stops a
		// stored cycle (#2243).
		for ( $level = 0; $level < 8 && array() !== $ids; $level++ ) {
			$next = array();
			foreach ( self::prime( $ids ) as $row ) {
				$visited[ (int) $row->id ] = true;
				$parent                    = (int) ( $row->parent_id ?? 0 );
				if ( $parent > 0 && ! isset( $visited[ $parent ] ) ) {
					$next[] = $parent;
				}
			}
			$ids = array_values( array_unique( $next ) );
		}
	}

	/**
	 * Get parent audiences (top-level groups)
	 *
	 * @param string|null $status Optional status filter.
	 * @return list<AudienceRow>
	 */
	public static function get_parents( ?string $status = null ): array {
		return self::get_all(
			array(
				'parent_id' => 0,
				'status'    => $status,
			)
		);
	}

	/**
	 * Get children of a parent audience
	 *
	 * @param int         $parent_id Parent audience ID.
	 * @param string|null $status Optional status filter.
	 * @return list<AudienceRow>
	 */
	public static function get_children( int $parent_id, ?string $status = null ): array {
		return self::get_all(
			array(
				'parent_id' => $parent_id,
				'status'    => $status,
			)
		);
	}

	/**
	 * Get audiences with their children (hierarchical)
	 *
	 * Builds a tree up to 3 levels deep (parent / child / grandchild).
	 *
	 * @param string|null $status Optional status filter.
	 * @return list<AudienceRow> Parents with nested 'children' property
	 */
	public static function get_hierarchical( ?string $status = null ): array {
		$all = self::get_all( array( 'status' => $status ) );

		// Index by id.
		$by_id = array();
		foreach ( $all as $item ) {
			$item->children           = array();
			$by_id[ (int) $item->id ] = $item;
		}

		// Build tree.
		$roots = array();
		foreach ( $by_id as $item ) {
			if ( ! empty( $item->parent_id ) && isset( $by_id[ (int) $item->parent_id ] ) ) {
				$by_id[ (int) $item->parent_id ]->children[] = $item;
			} else {
				$roots[] = $item;
			}
		}

		return $roots;
	}

	/**
	 * Check if a user is a member of an audience
	 *
	 * @param int $audience_id Audience ID.
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function is_member( int $audience_id, int $user_id ): bool {
		$wpdb  = self::db();
		$table = self::get_members_table_name();

		$count = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE audience_id = %d AND user_id = %d',
				$table,
				$audience_id,
				$user_id
			)
		);

		return (int) $count > 0;
	}

	/**
	 * Check if a user is a member of any audience, whatever its status.
	 *
	 * The members screen lists inactive audiences' members too, so the
	 * account-email reveal binds to membership itself rather than to
	 * {@see self::get_user_audiences()}, which keeps active audiences only
	 * (#1824).
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function is_member_of_any( int $user_id ): bool {
		$wpdb  = self::db();
		$table = self::get_members_table_name();

		$count = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE user_id = %d',
				$table,
				$user_id
			)
		);

		return (int) $count > 0;
	}

	/**
	 * Get members of an audience
	 *
	 * @param int  $audience_id Audience ID.
	 * @param bool $include_children Whether to include members of child audiences.
	 * @return array<int> User IDs
	 */
	public static function get_members( int $audience_id, bool $include_children = false ): array {
		$wpdb  = self::db();
		$table = self::get_members_table_name();

		$audience_ids = array( $audience_id );

		// Include all descendants if requested.
		if ( $include_children ) {
			$descendant_ids = self::get_descendant_ids( $audience_id );
			$audience_ids   = array_merge( $audience_ids, $descendant_ids );
		}

		$placeholders = implode( ',', array_fill( 0, count( $audience_ids ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dynamic IN() placeholders built from array_fill above.
		$results = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT user_id FROM %i WHERE audience_id IN ({$placeholders})",
				array_merge( array( $table ), $audience_ids )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return array_map( 'intval', $results );
	}

	/**
	 * The audiences given plus every descendant of each, each once.
	 *
	 * @param array<int> $audience_ids Audiences.
	 * @return list<int>
	 */
	public static function with_descendants( array $audience_ids ): array {
		$ids = array();
		foreach ( $audience_ids as $audience_id ) {
			$audience_id = (int) $audience_id;
			if ( $audience_id <= 0 ) {
				continue;
			}
			$ids[ $audience_id ] = true;
			foreach ( self::get_descendant_ids( $audience_id ) as $descendant ) {
				$ids[ (int) $descendant ] = true;
			}
		}
		return array_keys( $ids );
	}

	/**
	 * One page of the members of any of the audiences, after a user id,
	 * ascending (#2336): a keyset cursor, so a run over a large audience reads
	 * one page per batch instead of the whole member list.
	 *
	 * @param array<int> $audience_ids Audiences, descendants already included ({@see self::with_descendants()}).
	 * @param int        $after        Keyset cursor (user id).
	 * @param int        $limit        Page size.
	 * @return list<int>
	 */
	public static function member_page( array $audience_ids, int $after, int $limit ): array {
		$audience_ids = array_values( array_filter( array_map( 'intval', $audience_ids ), static fn( int $id ): bool => $id > 0 ) );
		if ( array() === $audience_ids ) {
			return array();
		}
		$wpdb         = self::db();
		$placeholders = implode( ',', array_fill( 0, count( $audience_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic IN() placeholders built from array_fill above; the arguments arrive as one array.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT user_id FROM %i WHERE audience_id IN ({$placeholders}) AND user_id > %d ORDER BY user_id ASC LIMIT %d",
				array_merge( array( self::get_members_table_name() ), $audience_ids, array( max( 0, $after ), max( 1, $limit ) ) )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * The users, among those given, who belong to any of the audiences (#2336).
	 *
	 * @param array<int> $audience_ids Audiences, descendants already included.
	 * @param array<int> $user_ids     Candidates.
	 * @return array<int, true>
	 */
	public static function members_among( array $audience_ids, array $user_ids ): array {
		$audience_ids = array_values( array_filter( array_map( 'intval', $audience_ids ), static fn( int $id ): bool => $id > 0 ) );
		$user_ids     = array_values( array_filter( array_map( 'intval', $user_ids ), static fn( int $id ): bool => $id > 0 ) );
		if ( array() === $audience_ids || array() === $user_ids ) {
			return array();
		}
		$wpdb        = self::db();
		$audience_in = implode( ',', array_fill( 0, count( $audience_ids ), '%d' ) );
		$user_in     = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic IN() placeholders built from array_fill above; the arguments arrive as one array.
		$found = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT user_id FROM %i WHERE audience_id IN ({$audience_in}) AND user_id IN ({$user_in})",
				array_merge( array( self::get_members_table_name() ), $audience_ids, $user_ids )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$out = array();
		foreach ( (array) $found as $id ) {
			$out[ (int) $id ] = true;
		}
		return $out;
	}

	/**
	 * Which of the given audiences each of the given users belongs to
	 * directly, in one query, so a list of people can name their audiences
	 * without a query per row.
	 *
	 * @param array<int> $audience_ids Audiences to look in.
	 * @param array<int> $user_ids     Users to look up.
	 * @return array<int, list<int>> User ID => audience IDs.
	 */
	public static function memberships_among( array $audience_ids, array $user_ids ): array {
		$audience_ids = array_values( array_unique( array_filter( array_map( 'intval', $audience_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		$user_ids     = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $audience_ids || array() === $user_ids ) {
			return array();
		}
		$wpdb        = self::db();
		$audience_in = implode( ',', array_fill( 0, count( $audience_ids ), '%d' ) );
		$user_in     = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic IN() placeholders built from array_fill above; the arguments arrive as one array.
		/**
		 * Two integer columns, read as strings.
		 *
		 * @var array<int, array{user_id: string, audience_id: string}>|null $found
		 */
		$found = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id, audience_id FROM %i WHERE audience_id IN ({$audience_in}) AND user_id IN ({$user_in})",
				array_merge( array( self::get_members_table_name() ), $audience_ids, $user_ids )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$out = array();
		foreach ( (array) $found as $row ) {
			$out[ (int) $row['user_id'] ][] = (int) $row['audience_id'];
		}
		return $out;
	}

	/**
	 * Cache key for {@see self::get_user_audiences()}.
	 *
	 * Lives on the Reader because the Reader owns the shape of what is
	 * cached, and {@see AudienceWriter} has to delete the very keys this
	 * builds — two copies of a key format is how one side drifts.
	 *
	 * The key sits in {@see self::cache_group()} like every other entry this
	 * pair writes. It used to sit in a literal `'ffcertificate'` group of its
	 * own, outside the Reader/Writer pair entirely, which is what let five of
	 * the mutators forget it (#1127).
	 *
	 * @param int  $user_id         User ID.
	 * @param bool $include_parents Whether ancestors are folded in — a
	 *                              different result, so a different key.
	 * @return string
	 */
	public static function user_audiences_cache_key( int $user_id, bool $include_parents ): string {
		return 'user_aud_' . $user_id . '_' . ( $include_parents ? '1' : '0' );
	}

	/**
	 * Get audiences a user belongs to
	 *
	 * @param int  $user_id User ID.
	 * @param bool $include_parents Whether to include parent audiences (when user is in child).
	 * @return list<AudienceRow>
	 */
	public static function get_user_audiences( int $user_id, bool $include_parents = false ): array {
		$cache_key = self::user_audiences_cache_key( $user_id, $include_parents );
		$cached    = self::cache_get( $cache_key );
		if ( is_array( $cached ) ) {
			/**
		 * Cast wpdb result to typed shape.
		 *
		 * @var list<AudienceRow> $cached
		 */
			return $cached;
		}

		$wpdb          = self::db();
		$table         = self::get_table_name();
		$members_table = self::get_members_table_name();

		$audiences_raw = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT a.* FROM %i a
                INNER JOIN %i m ON a.id = m.audience_id
                WHERE m.user_id = %d AND a.status = \'active\'
                ORDER BY a.name ASC',
				$table,
				$members_table,
				$user_id
			)
		);
		/**
		 * Cast wpdb result to typed shape.
		 *
		 * @var list<AudienceRow> $audiences
		 */
		$audiences = is_array( $audiences_raw ) ? $audiences_raw : array();
		// Each row is the whole audience, as get_by_id() reads it, so the
		// ancestry walk the profile check runs next finds them cached (#3129).
		foreach ( $audiences as $audience ) {
			static::cache_set( 'id_' . (int) $audience->id, $audience );
		}

		// Include all ancestor audiences if requested (walks up the full chain).
		if ( $include_parents && ! empty( $audiences ) ) {
			$ancestor_ids = array();
			foreach ( $audiences as $audience ) {
				if ( $audience->parent_id ) {
					$ids          = self::get_ancestor_ids( (int) $audience->parent_id );
					$ancestor_ids = array_merge( $ancestor_ids, $ids );
				}
			}

			if ( ! empty( $ancestor_ids ) ) {
				$ancestor_ids = array_unique( array_map( 'absint', $ancestor_ids ) );
				$placeholders = implode( ',', array_fill( 0, count( $ancestor_ids ), '%d' ) );

				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dynamic IN() placeholders built from array_fill; cached below.
				$parents_raw = $wpdb->get_results(
					$wpdb->prepare( "SELECT * FROM %i WHERE id IN ({$placeholders}) AND status = 'active'", array_merge( array( $table ), $ancestor_ids ) )
				);
				// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				/**
		 * Cast wpdb result to typed shape.
		 *
		 * @var list<AudienceRow> $parents
		 */
				$parents = is_array( $parents_raw ) ? $parents_raw : array();

				// Merge and remove duplicates.
				$existing_ids = array_column( $audiences, 'id' );
				foreach ( $parents as $parent ) {
					if ( ! in_array( $parent->id, $existing_ids, true ) ) {
						$audiences[] = $parent;
					}
				}

				// Sort by name.
				usort(
					$audiences,
					function ( $a, $b ) {
						return strcmp( $a->name, $b->name );
					}
				);
			}
		}

		self::cache_set( $cache_key, $audiences );

		return $audiences;
	}

	/**
	 * Get member count for an audience
	 *
	 * Counts only member rows whose WordPress user still exists, because the
	 * members table skips a row whose user is gone and every count of members
	 * an operator sees has to agree with that table (#1795). `UserCleanup`
	 * deletes the rows with the user, so an orphan is rare, but it is not
	 * impossible (a deletion that bypassed the hook, an import of stale ids).
	 *
	 * The existence check goes through `get_users()` rather than a JOIN on
	 * `wp_users`, which keeps this class on the plugin's own tables. `blog_id`
	 * is 0 so a multisite member is counted the way `get_user_by()` finds
	 * them, network-wide.
	 *
	 * @param int  $audience_id Audience ID.
	 * @param bool $include_children Whether to include members of child audiences.
	 * @return int
	 */
	public static function get_member_count( int $audience_id, bool $include_children = false ): int {
		$member_ids = self::get_members( $audience_id, $include_children );
		if ( array() === $member_ids ) {
			// An empty `include` means "no filter" to get_users(), not "nobody".
			return 0;
		}

		$existing = get_users(
			array(
				'include'     => $member_ids,
				'fields'      => 'ID',
				'blog_id'     => 0,
				'count_total' => false,
			)
		);

		return count( $existing );
	}

	/**
	 * The existing members of every audience, in two queries whatever the
	 * number of audiences.
	 *
	 * A picker that shows a count beside each audience would otherwise call
	 * {@see self::get_member_count()} once per row. Members whose account no
	 * longer exists are left out, as that method leaves them out.
	 *
	 * @since 6.42.0
	 * @return array<int, list<int>> User ids keyed by audience id; an audience with no member is absent.
	 */
	public static function get_member_ids_by_audience(): array {
		$wpdb = self::db();
		/**
		 * Two integer columns of the members table, as MySQL returns them.
		 *
		 * @var list<array{audience_id: numeric-string, user_id: numeric-string}>|null $rows
		 */
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT audience_id, user_id FROM %i', self::get_members_table_name() ),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || array() === $rows ) {
			return array();
		}

		$user_ids = array_values( array_unique( array_map( static fn( array $row ): int => (int) $row['user_id'], $rows ) ) );
		$existing = array_flip(
			array_map(
				'intval',
				get_users(
					array(
						'include'     => $user_ids,
						'fields'      => 'ID',
						'blog_id'     => 0,
						'count_total' => false,
					)
				)
			)
		);

		$by_audience = array();
		foreach ( $rows as $row ) {
			$user_id = (int) $row['user_id'];
			if ( isset( $existing[ $user_id ] ) ) {
				$by_audience[ (int) $row['audience_id'] ][] = $user_id;
			}
		}
		return $by_audience;
	}

	/**
	 * Count audiences
	 *
	 * @param array<string, mixed> $args Query arguments (parent_id, status).
	 * @return int
	 */
	public static function count( array $args = array() ): int {
		$args_json = wp_json_encode( $args );
		$cache_key = 'aud_count_' . md5( $args_json ? $args_json : '' ) . '_' . \FreeFormCertificate\Core\CacheVersion::suffix( self::CACHE_DOMAIN );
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

		if ( isset( $args['parent_id'] ) ) {
			if ( 0 === $args['parent_id'] ) {
				$where[] = 'parent_id IS NULL';
			} else {
				$where[]  = 'parent_id = %d';
				$values[] = $args['parent_id'];
			}
		}

		if ( isset( $args['status'] ) ) {
			$where[]  = 'status = %s';
			$values[] = $args['status'];
		}

		$where_clause = ! empty( $where ) ? 'WHERE ' . implode( ' AND ', $where ) : '';

		// Build prepared query with %i for table name.
		$prepare_args = array_merge( array( $table ), $values );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dynamic WHERE clause built from safe %s/%d placeholders; cached below.
		$result = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM %i {$where_clause}", $prepare_args )
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		wp_cache_set( $cache_key, $result, self::QUERY_CACHE_GROUP );

		return $result;
	}

	/**
	 * Search audiences by name
	 *
	 * @param string $search Search term.
	 * @param int    $limit Max results.
	 * @return list<AudienceRow>
	 */
	public static function search( string $search, int $limit = 10 ): array {
		$cache_key = 'aud_search_' . md5( $search . '_' . $limit ) . '_' . \FreeFormCertificate\Core\CacheVersion::suffix( self::CACHE_DOMAIN );
		$cached    = wp_cache_get( $cache_key, self::QUERY_CACHE_GROUP );
		if ( is_array( $cached ) ) {
			/**
		 * Cast wpdb result to typed shape.
		 *
		 * @var list<AudienceRow> $cached
		 */
			return $cached;
		}

		$wpdb  = self::db();
		$table = self::get_table_name();

		$results_raw = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i
                WHERE name LIKE %s AND status = 'active'
                ORDER BY name ASC
                LIMIT %d",
				$table,
				'%' . $wpdb->esc_like( $search ) . '%',
				$limit
			)
		);
		/**
		 * Cast wpdb result to typed shape.
		 *
		 * @var list<AudienceRow> $results
		 */
		$results = is_array( $results_raw ) ? $results_raw : array();

		wp_cache_set( $cache_key, $results, self::QUERY_CACHE_GROUP );

		return $results;
	}

	/**
	 * Get all descendant IDs of an audience (children, grandchildren, etc.)
	 *
	 * Walked breadth-first with a visited set (#2243): a cycle stored before
	 * the writer refused one would otherwise recurse until the request died.
	 *
	 * @param int $audience_id Audience ID.
	 * @return array<int>
	 */
	public static function get_descendant_ids( int $audience_id ): array {
		return array_column( self::descendant_rows( $audience_id ), 'id' );
	}

	/**
	 * Every descendant row of an audience, breadth-first, each once.
	 *
	 * @param int $audience_id Audience ID.
	 * @return list<array{id: int, depth: int, allow_self_join: int}>
	 */
	private static function descendant_rows( int $audience_id ): array {
		$rows    = array();
		$visited = array( $audience_id => true );
		$queue   = array( array( $audience_id, 0 ) );
		while ( array() !== $queue ) {
			list( $current, $depth ) = array_shift( $queue );
			foreach ( self::get_children( (int) $current ) as $child ) {
				$child_id = (int) $child->id;
				if ( isset( $visited[ $child_id ] ) ) {
					continue;
				}
				$visited[ $child_id ] = true;
				$rows[]               = array(
					'id'              => $child_id,
					'depth'           => $depth + 1,
					'allow_self_join' => empty( $child->allow_self_join ) ? 0 : 1,
				);
				$queue[]              = array( $child_id, $depth + 1 );
			}
		}
		return $rows;
	}

	/**
	 * The descendant ids of several audiences, by audience, each list in
	 * {@see self::get_descendant_ids()}'s order (#3133).
	 *
	 * @param array<int> $audience_ids Audience ids.
	 * @phpstan-param list<int> $audience_ids
	 * @return array<int, list<int>> Audience id => its descendant ids.
	 */
	public static function get_descendant_ids_of( array $audience_ids ): array {
		return array_map(
			static fn( array $rows ): array => array_column( $rows, 'id' ),
			self::descendant_rows_of( $audience_ids )
		);
	}

	/**
	 * The descendant rows of several audiences, breadth-first, each once
	 * per audience, in one query per level whatever their number (#3133).
	 * A level's children are walked in the order a per-parent read gave
	 * them, each parent's children by name; a visited set per audience
	 * stops a stored cycle (#2243).
	 *
	 * @param array<int> $audience_ids Audience ids.
	 * @phpstan-param list<int> $audience_ids
	 * @return array<int, list<array{id: int, depth: int, allow_self_join: int}>> Audience id => its descendants.
	 */
	private static function descendant_rows_of( array $audience_ids ): array {
		$rows     = array();
		$visited  = array();
		$frontier = array();
		foreach ( $audience_ids as $root ) {
			$root                      = (int) $root;
			$rows[ $root ]             = array();
			$visited[ $root ][ $root ] = true;
			$frontier[]                = array( $root, $root );
		}
		$depth = 0;
		while ( array() !== $frontier ) {
			++$depth;
			$children = self::children_of( array_values( array_unique( array_column( $frontier, 1 ) ) ) );
			$next     = array();
			foreach ( $frontier as list( $root, $parent_id ) ) {
				foreach ( $children[ $parent_id ] ?? array() as $child ) {
					$child_id = (int) $child->id;
					if ( isset( $visited[ $root ][ $child_id ] ) ) {
						continue;
					}
					$visited[ $root ][ $child_id ] = true;
					$rows[ $root ][]               = array(
						'id'              => $child_id,
						'depth'           => $depth,
						'allow_self_join' => empty( $child->allow_self_join ) ? 0 : 1,
					);
					$next[]                        = array( $root, $child_id );
				}
			}
			$frontier = $next;
		}
		return $rows;
	}

	/**
	 * The children of several audiences in one query, by parent, each
	 * parent's in {@see self::get_children()}'s order (by name).
	 *
	 * @param array<int> $parent_ids Parent audience ids.
	 * @phpstan-param list<int> $parent_ids
	 * @return array<int, list<AudienceRow>> Parent id => its children.
	 */
	private static function children_of( array $parent_ids ): array {
		$wpdb         = self::db();
		$placeholders = implode( ',', array_fill( 0, count( $parent_ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- {$placeholders} is %d repeated to match count( $parent_ids ); the table goes through %i and the ids arrive as one array.
		$sql = $wpdb->prepare(
			"SELECT * FROM %i WHERE parent_id IN ({$placeholders}) ORDER BY name ASC",
			array_merge( array( self::get_table_name() ), $parent_ids )
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( ! is_string( $sql ) ) {
			return array();
		}
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- The argument is the string $wpdb->prepare() returned above; the sniff cannot follow a prepared string across an assignment.
		$rows = $wpdb->get_results( $sql );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
		/**
		 * Cast wpdb result to typed shape.
		 *
		 * @var list<AudienceRow> $rows
		 */
		$rows = is_array( $rows ) ? $rows : array();

		$by_parent = array();
		foreach ( $rows as $row ) {
			$by_parent[ (int) $row->parent_id ][] = $row;
		}
		return $by_parent;
	}

	/**
	 * How many levels sit above an audience: 0 for a top-level one.
	 *
	 * @param int $audience_id Audience ID.
	 * @return int
	 */
	public static function depth( int $audience_id ): int {
		return count( self::get_ancestor_ids( $audience_id ) ) - 1;
	}

	/**
	 * How many levels sit below an audience: 0 when it has no children.
	 *
	 * @param int $audience_id Audience ID.
	 * @return int
	 */
	public static function subtree_height( int $audience_id ): int {
		$depths = array_column( self::descendant_rows( $audience_id ), 'depth' );
		return array() === $depths ? 0 : max( $depths );
	}

	/**
	 * Why an audience may not sit under a parent, or null when it may (#2243).
	 *
	 * The tree is three levels deep at most and has no cycles: a parent may
	 * not be the audience itself or one of its descendants, and moving an
	 * audience moves its whole subtree, so the parent's level plus the
	 * subtree's height must stay within three levels. The writer asks this
	 * on every path, so no screen, import or autosave can store a cycle.
	 *
	 * @param int      $audience_id The audience being saved, 0 for a new one.
	 * @param int|null $parent_id   The parent asked for, null or 0 for none.
	 * @return string|null
	 */
	public static function parent_refusal( int $audience_id, ?int $parent_id ): ?string {
		if ( null === $parent_id || $parent_id <= 0 ) {
			return null;
		}
		if ( null === self::get_by_id( $parent_id ) ) {
			return __( 'The parent audience does not exist.', 'ffcertificate' );
		}
		if ( $audience_id > 0 && ( $parent_id === $audience_id || in_array( $parent_id, self::get_descendant_ids( $audience_id ), true ) ) ) {
			return __( 'An audience cannot be placed under itself or one of its own groups.', 'ffcertificate' );
		}
		$height = $audience_id > 0 ? self::subtree_height( $audience_id ) : 0;
		if ( self::depth( $parent_id ) + 1 + $height >= self::MAX_LEVELS ) {
			/* translators: %d: the most levels the audience tree may have. */
			return sprintf( __( 'Audiences can be nested at most %d levels deep.', 'ffcertificate' ), self::MAX_LEVELS );
		}
		return null;
	}

	/**
	 * The self-join state of an audience's children and grandchildren, read
	 * back from their rows (#1896). There is no column for it: the parent's
	 * "Children and grandchildren" choice is applied to every descendant, so
	 * the screen derives it again each time it renders.
	 *
	 * @param int $audience_id Audience ID.
	 * @return string|null `1` when every descendant allows self-join, `0` when
	 *                     none does, `mixed` otherwise, null without descendants.
	 */
	public static function descendants_self_join_state( int $audience_id ): ?string {
		$values = array_values( array_unique( self::descendant_self_join_values( $audience_id ) ) );
		if ( array() === $values ) {
			return null;
		}
		if ( 1 < count( $values ) ) {
			return self::DESCENDANTS_SELF_JOIN_MIXED;
		}
		return 1 === $values[0] ? '1' : '0';
	}

	/**
	 * How many of an audience's children and grandchildren allow self-join,
	 * and how many there are (#1901): what the screen states when they
	 * disagree and no choice can be read back.
	 *
	 * @param int $audience_id Audience ID.
	 * @return array{allowed: int, total: int}
	 */
	public static function descendants_self_join_count( int $audience_id ): array {
		$values = self::descendant_self_join_values( $audience_id );
		return array(
			'allowed' => (int) array_sum( $values ),
			'total'   => count( $values ),
		);
	}

	/**
	 * The self-join value a group created under `$parent_id` starts with
	 * (#1901): its top-level audience's choice for children and
	 * grandchildren. On when every existing descendant allows it; off when
	 * none does, when they disagree, and when the top-level audience has no
	 * descendants yet — no row records a choice until one exists.
	 *
	 * @param int $parent_id The new group's parent.
	 * @return int 1 or 0.
	 */
	public static function inherited_self_join( int $parent_id ): int {
		$chain = self::get_ancestor_ids( $parent_id );
		$root  = (int) end( $chain );
		return '1' === self::descendants_self_join_state( $root ) ? 1 : 0;
	}

	/**
	 * Each descendant's `allow_self_join`, as `1` / `0`.
	 *
	 * @param int $audience_id Audience ID.
	 * @return list<int>
	 */
	private static function descendant_self_join_values( int $audience_id ): array {
		return array_column( self::descendant_rows( $audience_id ), 'allow_self_join' );
	}

	/**
	 * Get ancestor IDs walking up from a given audience ID.
	 *
	 * Returns the ID passed in plus all its parents up to the root.
	 *
	 * @param int $audience_id Starting audience ID.
	 * @return array<int>
	 */
	public static function get_ancestor_ids( int $audience_id ): array {
		// A visited set stops a stored cycle from walking forever (#2243).
		$ids     = array( $audience_id );
		$visited = array( $audience_id => true );
		$current = self::get_by_id( $audience_id );
		while ( $current && ! empty( $current->parent_id ) ) {
			$parent_id = (int) $current->parent_id;
			if ( isset( $visited[ $parent_id ] ) ) {
				break;
			}
			$visited[ $parent_id ] = true;
			$ids[]                 = $parent_id;
			$current               = self::get_by_id( $parent_id );
		}
		return $ids;
	}

	/**
	 * Get audiences that may serve as parents (3-level hierarchy).
	 *
	 * Returns root audiences and their direct children (depth 0 and 1).
	 * Audiences at depth 2 cannot be parents because that would create a 4th level.
	 * Optionally excludes an audience and its descendants to prevent circular refs.
	 *
	 * @param int $exclude_id Audience ID to exclude (along with descendants).
	 * @return list<AudienceRow> Flat list with a 'depth' property on each item
	 */
	public static function get_possible_parents( int $exclude_id = 0 ): array {
		$exclude_ids = array();
		if ( $exclude_id > 0 ) {
			$exclude_ids[] = $exclude_id;
			$exclude_ids   = array_merge( $exclude_ids, self::get_descendant_ids( $exclude_id ) );
		}

		$parents = self::get_parents(); // depth 0.
		$result  = array();

		foreach ( $parents as $parent ) {
			if ( in_array( (int) $parent->id, $exclude_ids, true ) ) {
				continue;
			}
			$parent->depth = 0;
			$result[]      = $parent;

			// depth-1 children.
			$children = self::get_children( (int) $parent->id );
			foreach ( $children as $child ) {
				if ( in_array( (int) $child->id, $exclude_ids, true ) ) {
					continue;
				}
				$child->depth = 1;
				$result[]     = $child;
			}
		}

		return $result;
	}

	/**
	 * Get the full ancestor chain for an audience (for breadcrumb display).
	 *
	 * Returns ordered array from root to the immediate parent.
	 *
	 * @param int $audience_id Audience ID.
	 * @return list<AudienceRow>
	 */
	public static function get_ancestors( int $audience_id ): array {
		$ancestors = array();
		$current   = self::get_by_id( $audience_id );
		$visited   = array( $audience_id => true );

		while ( $current && ! empty( $current->parent_id ) && ! isset( $visited[ (int) $current->parent_id ] ) ) {
			$visited[ (int) $current->parent_id ] = true;
			$parent                               = self::get_by_id( (int) $current->parent_id );
			if ( ! $parent ) {
				break;
			}
			array_unshift( $ancestors, $parent );
			$current = $parent;
		}

		return $ancestors;
	}
}
