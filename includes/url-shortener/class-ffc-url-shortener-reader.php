<?php
/**
 * URL Shortener Reader
 *
 * Read-side of the URL shortener repository split (#591 phase-3, Sprint D2).
 * Holds every domain SELECT / lookup / aggregate query for the ffc_short_urls
 * table. Writes live in {@see UrlShortenerWriter}; {@see UrlShortenerRepository}
 * remains the public façade that delegates to both and still exposes the generic
 * CRUD inherited from {@see \FreeFormCertificate\Repositories\AbstractRepository}.
 *
 * Extends AbstractRepository so it reuses the same wpdb binding, table name and
 * cache group as before — the global $wpdb shared across the façade/reader/writer
 * keeps caching and queries coherent.
 *
 * @package FreeFormCertificate\UrlShortener
 * @since 6.12.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\UrlShortener;

use FreeFormCertificate\Repositories\AbstractRepository;
use FreeFormCertificate\Core\ArrayValue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- The sniff only recognises the global $wpdb->prepare(); this class binds wpdb as a property, so every $this->wpdb->prepare() call reads as unprepared SQL. Table names go through %i and every value through a placeholder; {$where_sql}/{$placeholders} are assembled here, {$orderby}/{$order} come from an in_array() allowlist and {$orphan_expr}/{$nevclk_expr}/{$trashed_expr} are literal SQL fragments.
/**
 * Read queries for url shortener records.
 *
 * **The row shapes are read off the `CREATE TABLE` in
 * {@see UrlShortenerActivator::create_tables()}, not off intuition** — the rule
 * the #1060 epic established, because a dishonest shape silences PHPStan and
 * keeps the bug. `$wpdb` returns every column as a string (mysqli without
 * native types), so an `INT` arrives as `'7'`; a column without `NOT NULL` is
 * nullable **even when it declares a `DEFAULT`**, because MySQL treats it so.
 * `ffc_short_urls` gains no column after creation — the activator has no
 * incremental `add_columns` step — so there is no optional key here.
 *
 * Declaring these was the point of #1087 passo 3: this class already reported
 * zero at level 9 because it casts defensively on every access, but its public
 * methods handed out `array<string, mixed>`, which threw the type away at the
 * boundary. The ruler watches the inside of the class, not what it exports.
 *
 * @phpstan-type ShortUrlRow array{
 *     id: numeric-string,
 *     short_code: string,
 *     target_url: string,
 *     post_id: numeric-string|null,
 *     title: string|null,
 *     click_count: numeric-string|null,
 *     last_clicked_at: numeric-string|null,
 *     created_by: numeric-string|null,
 *     created_at: numeric-string,
 *     updated_at: numeric-string,
 *     status: string|null,
 * }
 * @phpstan-type ShortUrlCleanupRow array{
 *     id: numeric-string,
 *     short_code: string,
 *     target_url: string,
 *     post_id: numeric-string|null,
 *     title: string|null,
 *     click_count: numeric-string|null,
 *     status: string|null,
 *     created_at: string,
 *     is_orphaned: numeric-string,
 *     is_never_clicked: numeric-string,
 *     is_trashed: numeric-string,
 * }
 * @phpstan-type BackfillCandidateRow array{ ID: numeric-string, post_title: string }
 * @phpstan-type RetiredCodeRow array{
 *     id: numeric-string,
 *     short_code: string,
 *     short_url_id: numeric-string|null,
 *     post_id: numeric-string|null,
 *     title: string|null,
 *     target_url: string,
 *     reason: string,
 *     retired_at: numeric-string,
 * }
 */
class UrlShortenerReader extends AbstractRepository {

	/**
	 * Get table name.
	 *
	 * @return string
	 */
	protected function get_table_name(): string {
		return $this->wpdb->prefix . 'ffc_short_urls';
	}

	/**
	 * Get cache group.
	 *
	 * @return string
	 */
	protected function get_cache_group(): string {
		return 'ffc_short_urls';
	}

	/**
	 * The keys, other than `id_*`, this group caches a short URL under:
	 * prefix => column. Read by every class that writes the group, so a
	 * disabled, trashed or deleted short URL stops redirecting at once (#2343).
	 *
	 * @var array<string, string>
	 */
	public const LOOKUP_CACHE_KEYS = array(
		'code_' => 'short_code',
		'post_' => 'post_id',
	);

	/**
	 * {@inheritDoc}
	 *
	 * @return array<string, string>
	 */
	protected function alternate_cache_keys(): array {
		return self::LOOKUP_CACHE_KEYS;
	}

	/**
	 * The columns a short URL is read with (#2337): every column but
	 * `qr_cache`, a base64 PNG of several kilobytes that only the QR handler
	 * reads, through {@see self::findQrCacheByShortCode()}. Selecting it on
	 * every redirect, page of the list and export batch carried it into the
	 * object cache and the CSV job for nothing. The list matches
	 * `ShortUrlRow`, and `UrlShortenerRepositoryTest` holds it to the
	 * table's `CREATE TABLE`, minus `qr_cache`.
	 */
	public const ROW_COLUMNS = 'id, short_code, target_url, post_id, title, click_count, last_clicked_at, created_by, created_at, updated_at, status';

	/**
	 * What the object cache holds for a code nobody has (#2337), so a bot
	 * walking random codes does not reach the database on every request.
	 */
	private const MISSING = 'missing';

	/**
	 * How long a missing code is remembered, in seconds. Short, because the
	 * first insert under the code clears it anyway; the bound is for a cache
	 * that misses that clear.
	 */
	private const MISSING_TTL = 60;

	/**
	 * Find a short URL record by its short code.
	 *
	 * @param string $code The short code (e.g. "abc123").
	 * @return ShortUrlRow|null
	 */
	public function findByShortCode( string $code ): ?array {
		$cache_key = 'code_' . $code;

		/**
		 * The object cache is the second hole, and it is not the `$wpdb` one:
		 * `wp_cache_get()` returns `mixed`, so a cache HIT threw the shape away
		 * while the read below was typed. That is the #1072 finding, applied
		 * here only now because this file was invisible to the ruler (#1087).
		 *
		 * @var ShortUrlRow|string|false $cached
		 */
		$cached = $this->get_cache( $cache_key );

		if ( self::MISSING === $cached ) {
			return null;
		}
		if ( is_array( $cached ) ) {
			return $cached;
		}

		/**
		 * The shape is asserted here, at the one place that has read the
		 * `CREATE TABLE`: `$wpdb` hands back `array<mixed>` and cannot know
		 * the columns. Verify it against the activator before changing it —
		 * a dishonest assertion silences PHPStan and keeps the bug (#1060).
		 *
		 * @var ShortUrlRow|null $result
		 */
		$result = $this->wpdb->get_row(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- ROW_COLUMNS is a class constant, a fixed column list.
			$this->wpdb->prepare( 'SELECT ' . self::ROW_COLUMNS . ' FROM %i WHERE short_code = %s', $this->table, $code ),
			ARRAY_A
		);

		if ( $result ) {
			$this->set_cache( $cache_key, $result );
		} else {
			// Remembered briefly; an insert under the code clears it (#2337).
			wp_cache_set( $cache_key, self::MISSING, $this->cache_group, self::MISSING_TTL );
		}

		return $result;
	}

	/**
	 * The post's short URL, in any state (#2337).
	 *
	 * A disabled or trashed link is still the post's link: answering only
	 * active rows is what let a save, the editor or the backfill give the
	 * post a second one. Where a post already has several (left by that
	 * defect), the active one wins, then the newest.
	 *
	 * @param int $post_id WordPress post ID.
	 * @return ShortUrlRow|null
	 */
	public function findByPostId( int $post_id ): ?array {
		$cache_key = 'post_' . $post_id;

		/**
		 * The object cache is the second hole, and it is not the `$wpdb` one:
		 * `wp_cache_get()` returns `mixed`, so a cache HIT threw the shape away
		 * while the read below was typed. That is the #1072 finding, applied
		 * here only now because this file was invisible to the ruler (#1087).
		 *
		 * @var ShortUrlRow|false $cached
		 */
		$cached = $this->get_cache( $cache_key );

		if ( false !== $cached ) {
			return $cached;
		}

		/**
		 * Same assertion as findByShortCode(): the shape is checked against the
		 * activator's CREATE TABLE, not inferred.
		 *
		 * @var ShortUrlRow|null $result
		 */
		$result = $this->wpdb->get_row(
			$this->wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- ROW_COLUMNS is a class constant, a fixed column list.
				'SELECT ' . self::ROW_COLUMNS . ' FROM %i WHERE post_id = %d ORDER BY status = %s DESC, id DESC LIMIT 1',
				$this->table,
				$post_id,
				'active'
			),
			ARRAY_A
		);

		if ( $result ) {
			$this->set_cache( $cache_key, $result );
		}

		return $result;
	}

	/**
	 * Short URLs that already send to a destination, newest first (#1586).
	 *
	 * Compared against the stored `target_url` exactly: the destination is
	 * cleaned the same way on save, and normalising further (a trailing
	 * slash, a scheme) could call two different pages one, or miss a real
	 * duplicate. Trashed rows are left out; a disabled one is still a short
	 * URL the operator may want to reuse.
	 *
	 * @param string $target_url Destination as it would be stored.
	 * @param int    $limit      Most rows returned.
	 * @return array<int, ShortUrlRow>
	 */
	public function findByTargetUrl( string $target_url, int $limit = 10 ): array {
		/**
		 * Same assertion as findByShortCode(): the shape is checked against the
		 * activator's CREATE TABLE, not inferred.
		 *
		 * @var array<int, ShortUrlRow>|null $rows
		 */
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- ROW_COLUMNS is a class constant, a fixed column list.
				'SELECT ' . self::ROW_COLUMNS . ' FROM %i WHERE target_url = %s AND status <> %s ORDER BY id DESC LIMIT %d',
				$this->table,
				$target_url,
				'trashed',
				max( 1, $limit )
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Check if a short code already exists.
	 *
	 * @param string $code Short code to check.
	 * @return bool
	 */
	public function codeExists( string $code ): bool {
		$count = (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE short_code = %s',
				$this->table,
				$code
			)
		);

		return $count > 0;
	}

	/**
	 * Whether a code was retired and may never be issued again (#2337).
	 *
	 * Compared under the column's collation, like {@see codeExists()}, so a
	 * code retired in one case also blocks it in another wherever the key
	 * would.
	 *
	 * @param string $code Short code.
	 * @return bool
	 */
	public function codeRetired( string $code ): bool {
		$count = (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE short_code = %s',
				$this->retired_table(),
				$code
			)
		);

		return $count > 0;
	}

	/**
	 * Count the retired codes matching a search (#2337).
	 *
	 * @param string $search Search term (code, title or destination); '' for all.
	 * @return int
	 */
	public function countRetired( string $search = '' ): int {
		if ( '' === $search ) {
			return (int) $this->wpdb->get_var(
				$this->wpdb->prepare( 'SELECT COUNT(*) FROM %i', $this->retired_table() )
			);
		}

		$like = '%' . $this->wpdb->esc_like( $search ) . '%';
		return (int) $this->wpdb->get_var(
			$this->wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE short_code LIKE %s OR title LIKE %s OR target_url LIKE %s',
				$this->retired_table(),
				$like,
				$like,
				$like
			)
		);
	}

	/**
	 * A page of retired codes, most recently retired first (#2337).
	 *
	 * @param string $search   Search term (code, title or destination); '' for all.
	 * @param int    $page     Page, from 1.
	 * @param int    $per_page Rows per page.
	 * @return array<int, RetiredCodeRow>
	 */
	public function findRetiredPaginated( string $search, int $page, int $per_page ): array {
		$per_page = max( 1, $per_page );
		$offset   = ( max( 1, $page ) - 1 ) * $per_page;

		if ( '' === $search ) {
			$sql = $this->wpdb->prepare(
				'SELECT id, short_code, short_url_id, post_id, title, target_url, reason, retired_at FROM %i ORDER BY retired_at DESC, id DESC LIMIT %d OFFSET %d',
				$this->retired_table(),
				$per_page,
				$offset
			);
		} else {
			$like = '%' . $this->wpdb->esc_like( $search ) . '%';
			$sql  = $this->wpdb->prepare(
				'SELECT id, short_code, short_url_id, post_id, title, target_url, reason, retired_at FROM %i WHERE short_code LIKE %s OR title LIKE %s OR target_url LIKE %s ORDER BY retired_at DESC, id DESC LIMIT %d OFFSET %d',
				$this->retired_table(),
				$like,
				$like,
				$like,
				$per_page,
				$offset
			);
		}

		/**
		 * The shape is read off UrlShortenerActivator::create_retired_table().
		 *
		 * @var list<RetiredCodeRow>|null $rows
		 */
		$rows = $this->wpdb->get_results( $sql, ARRAY_A );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * The oldest trashed links, a batch at a time, for Empty Trash (#2337).
	 *
	 * @param int $limit Rows per batch.
	 * @return array<int, ShortUrlRow>
	 */
	public function findTrashedBatch( int $limit ): array {
		/**
		 * Same assertion as findByShortCode(), for a list of rows.
		 *
		 * @var list<ShortUrlRow>|null $rows
		 */
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- ROW_COLUMNS is a class constant, a fixed column list.
				'SELECT ' . self::ROW_COLUMNS . ' FROM %i WHERE status = %s ORDER BY id ASC LIMIT %d',
				$this->table,
				'trashed',
				max( 1, $limit )
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * The retired codes table.
	 *
	 * @return string
	 */
	private function retired_table(): string {
		return $this->wpdb->prefix . 'ffc_short_url_retired';
	}

	/**
	 * Find paginated short URLs for admin listing.
	 *
	 * @param array<string, mixed> $args {.
	 *     @type int    $per_page  Items per page (default 20).
	 *     @type int    $page      Current page (default 1).
	 *     @type string $orderby   Column to sort by (default 'created_at').
	 *     @type string $order     ASC or DESC (default 'DESC').
	 *     @type string $search    Search term for title/target_url.
	 *     @type string $status    Filter by status (default 'all').
	 * }
	 * @return array{items: array<int, ShortUrlRow>, total: int}
	 */
	public function findPaginated( array $args = array() ): array {
		$defaults = array(
			'per_page' => 20,
			'page'     => 1,
			'orderby'  => 'created_at',
			'order'    => 'DESC',
			'search'   => '',
			'status'   => 'all',
		);
		$args     = wp_parse_args( $args, $defaults );

		// Inline WHERE build kept here (rather than build_export_where) so the
		// query stays a literal-string for the wpdb::prepare() type-check; the
		// helper is used by the export methods, which suppress the check.
		$where_clauses = array();
		$where_values  = array();

		if ( 'all' === $args['status'] ) {
			// "All" excludes trashed items (like WordPress core).
			$where_clauses[] = 'status != %s';
			$where_values[]  = 'trashed';
		} else {
			$where_clauses[] = 'status = %s';
			$where_values[]  = $args['status'];
		}

		if ( ! empty( $args['search'] ) ) {
			$like            = '%' . $this->wpdb->esc_like( ArrayValue::string( $args, 'search' ) ) . '%';
			$where_clauses[] = '(title LIKE %s OR target_url LIKE %s OR short_code LIKE %s)';
			$where_values[]  = $like;
			$where_values[]  = $like;
			$where_values[]  = $like;
		}

		$where_sql = 'WHERE ' . implode( ' AND ', $where_clauses );

		$allowed_columns = array( 'id', 'title', 'short_code', 'click_count', 'created_at', 'status' );
		$orderby         = in_array( $args['orderby'], $allowed_columns, true ) ? $args['orderby'] : 'created_at';
		$order           = strtoupper( ArrayValue::string( $args, 'order' ) ) === 'ASC' ? 'ASC' : 'DESC';

		$offset   = ( max( 1, ArrayValue::int( $args, 'page' ) ) - 1 ) * ArrayValue::int( $args, 'per_page' );
		$per_page = ArrayValue::int( $args, 'per_page' );

		// Build count query.
		$count_query = "SELECT COUNT(*) FROM %i {$where_sql}";
		$count_args  = array_merge( array( $this->table ), $where_values );

		$total = (int) $this->wpdb->get_var(
			$this->wpdb->prepare( $count_query, ...$count_args )
		);

		// Build items query.
		$items_query = 'SELECT ' . self::ROW_COLUMNS . " FROM %i {$where_sql} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d";
		$items_args  = array_merge( array( $this->table ), $where_values, array( $per_page, $offset ) );

		/**
		 * Same assertion as findByShortCode(), for a list of rows.
		 *
		 * @var list<ShortUrlRow>|null $items
		 */
		$items = $this->wpdb->get_results(
			$this->wpdb->prepare( $items_query, ...$items_args ),
			ARRAY_A
		);

		return array(
			'items' => $items ? $items : array(),
			'total' => $total,
		);
	}

	/**
	 * Build the shared WHERE clause (status + search) used by the admin list
	 * and the CSV export. `status = 'all'` excludes trashed rows.
	 *
	 * @param array<string, mixed> $filters {.
	 *     @type string $status Status filter ('all' excludes trashed).
	 *     @type string $search Search term (title / target_url / short_code).
	 * }
	 * @return array<int, mixed> `[ $where_sql, $where_values ]`.
	 * @phpstan-return array{0: string, 1: array<int, string>}
	 */
	private function build_export_where( array $filters ): array {
		// `$filters` is the caller's untyped bag; ArrayValue refuses a
		// non-scalar instead of letting `(string) array()` become "Array"
		// and reach the WHERE as a filter that matches nothing (#1072).
		$status = ArrayValue::string( $filters, 'status', 'all' );
		$search = ArrayValue::string( $filters, 'search' );

		$where_clauses = array();
		$where_values  = array();

		if ( 'all' === $status ) {
			// "All" excludes trashed items (like WordPress core).
			$where_clauses[] = 'status != %s';
			$where_values[]  = 'trashed';
		} else {
			$where_clauses[] = 'status = %s';
			$where_values[]  = $status;
		}

		if ( '' !== $search ) {
			$like            = '%' . $this->wpdb->esc_like( $search ) . '%';
			$where_clauses[] = '(title LIKE %s OR target_url LIKE %s OR short_code LIKE %s)';
			$where_values[]  = $like;
			$where_values[]  = $like;
			$where_values[]  = $like;
		}

		return array( 'WHERE ' . implode( ' AND ', $where_clauses ), $where_values );
	}

	/**
	 * Count rows matching the export filters (status + search).
	 *
	 * @param array<string, mixed> $filters Status + search.
	 * @return int
	 */
	public function countForExport( array $filters ): int {
		list( $where_sql, $where_values ) = $this->build_export_where( $filters );

		$query = "SELECT COUNT(*) FROM %i {$where_sql}";
		$args  = array_merge( array( $this->table ), $where_values );

		/**
		 * The interpolated part is a literal WHERE from build_export_where().
		 *
		 * @phpstan-ignore argument.type
		 */
		$prepared = $this->wpdb->prepare( $query, ...$args );

		return (int) $this->wpdb->get_var( $prepared );
	}

	/**
	 * Keyset page for the batched CSV export: rows with `id < $cursor`, newest
	 * first (`id DESC`), limited to `$size`. Keyset (not LIMIT/OFFSET) so the
	 * paging stays stable across concurrent inserts/deletes during a long export.
	 *
	 * @param array<string, mixed> $filters Status + search.
	 * @param int                  $cursor  Exclusive upper-bound id (PHP_INT_MAX on the first page).
	 * @param int                  $size    Page size.
	 * @return array<int, ShortUrlRow>
	 */
	public function findByCursor( array $filters, int $cursor, int $size ): array {
		list( $where_sql, $where_values ) = $this->build_export_where( $filters );

		$query = 'SELECT ' . self::ROW_COLUMNS . " FROM %i {$where_sql} AND id < %d ORDER BY id DESC LIMIT %d";
		$args  = array_merge( array( $this->table ), $where_values, array( $cursor, $size ) );

		/**
		 * The interpolated part is a literal WHERE from build_export_where().
		 *
		 * @phpstan-ignore argument.type
		 */
		$prepared = $this->wpdb->prepare( $query, ...$args );

		/**
		 * Same assertion as findByShortCode(), for a list of rows.
		 *
		 * @var list<ShortUrlRow>|null $rows
		 */
		$rows = $this->wpdb->get_results( $prepared, ARRAY_A );

		return $rows ? $rows : array();
	}

	/**
	 * Count published posts of the given post types that have no short URL
	 * in any state — the number of rows the backfill would create. A disabled
	 * or trashed link is still the post's link, so the backfill never gives
	 * a post a second one (#2337).
	 *
	 * @param array<string> $post_types Post types to consider.
	 * @return int
	 */
	public function countBackfillCandidates( array $post_types ): int {
		$post_types = array_values( array_filter( array_map( 'strval', $post_types ) ) );
		if ( empty( $post_types ) ) {
			return 0;
		}

		$placeholders = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );

		$sql = "SELECT COUNT(*)
			FROM %i p
			LEFT JOIN %i s ON s.post_id = p.ID
			WHERE p.post_status = 'publish'
				AND p.post_type IN ( {$placeholders} )
				AND s.id IS NULL";

		$args = array_merge(
			array( $this->wpdb->posts, $this->table ),
			$post_types
		);

		// The interpolated part is a literal `%s, %s, …` placeholder list.
		$prepared = $this->wpdb->prepare( $sql, ...$args );

		return (int) $this->wpdb->get_var( $prepared );
	}

	/**
	 * Keyset page of published posts of the given post types that have no
	 * short URL in any state yet (#2337), newest first (`ID DESC`), bounded by `id < $cursor`.
	 * Keyset (not LIMIT/OFFSET) so paging stays stable while the batch inserts
	 * new short URLs mid-run. Used by the settings-tab backfill.
	 *
	 * @param array<string> $post_types Post types to consider.
	 * @param int           $cursor     Exclusive upper-bound post ID (PHP_INT_MAX on the first page).
	 * @param int           $size       Page size.
	 * @return array<int, BackfillCandidateRow>
	 */
	public function findBackfillCandidates( array $post_types, int $cursor, int $size ): array {
		$post_types = array_values( array_filter( array_map( 'strval', $post_types ) ) );
		if ( empty( $post_types ) ) {
			return array();
		}

		$placeholders = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );

		$sql = "SELECT p.ID, p.post_title
			FROM %i p
			LEFT JOIN %i s ON s.post_id = p.ID
			WHERE p.post_status = 'publish'
				AND p.post_type IN ( {$placeholders} )
				AND s.id IS NULL
				AND p.ID < %d
			ORDER BY p.ID DESC
			LIMIT %d";

		$args = array_merge(
			array( $this->wpdb->posts, $this->table ),
			$post_types,
			array( $cursor, $size )
		);

		// The interpolated part is a literal `%s, %s, …` placeholder list.
		$prepared = $this->wpdb->prepare( $sql, ...$args );

		/**
		 * `wp_posts`, not `ffc_short_urls`: this query selects `p.ID` and
		 * `p.post_title` from core's table, so the shape is its own.
		 *
		 * @var list<BackfillCandidateRow>|null $rows
		 */
		$rows = $this->wpdb->get_results( $prepared, ARRAY_A );

		return $rows ? $rows : array();
	}

	/**
	 * Find short URLs that are candidates for cleanup under the enabled criteria.
	 *
	 * Three independent criteria, OR-combined:
	 *   - `orphaned`:      `post_id` is set but the referenced post no longer exists.
	 *   - `never_clicked`: `click_count = 0` and the row was created more than
	 *                      `$never_clicked_days` ago.
	 *   - `trashed`:       `status = 'trashed'`.
	 *
	 * Each returned row carries `is_orphaned`, `is_never_clicked` and `is_trashed`
	 * flags (computed for every row regardless of which criteria were enabled) so
	 * the caller can label exactly why a row matched. Read-only — never mutates.
	 *
	 * @param array{orphaned?:bool, never_clicked?:bool, trashed?:bool} $criteria Enabled criteria.
	 * @param int                                                       $never_clicked_days Grace window (days) for the never_clicked criterion.
	 * @return array<int, ShortUrlCleanupRow> Empty when no criteria enabled.
	 */
	public function find_cleanup_candidates( array $criteria, int $never_clicked_days ): array {
		$days = max( 0, $never_clicked_days );

		// `created_at` is an instant (#2337): compared with a cutoff in UTC
		// seconds, never with the database session's clock.
		$orphan_expr  = '( s.post_id IS NOT NULL AND p.ID IS NULL )';
		$nevclk_expr  = '( s.click_count = 0 AND s.created_at < %d )';
		$trashed_expr = "( s.status = 'trashed' )";

		$where = array();
		if ( ! empty( $criteria['orphaned'] ) ) {
			$where[] = $orphan_expr;
		}
		if ( ! empty( $criteria['never_clicked'] ) ) {
			$where[] = $nevclk_expr;
		}
		if ( ! empty( $criteria['trashed'] ) ) {
			$where[] = $trashed_expr;
		}
		if ( empty( $where ) ) {
			return array();
		}

		// Placeholders appear in this order in the string: SELECT %d (is_never_clicked),
		// FROM %i (short_urls), JOIN %i (posts), then WHERE %d only if never_clicked enabled.
		$sql = "SELECT s.id, s.short_code, s.target_url, s.post_id, s.title, s.click_count, s.status, s.created_at,
				{$orphan_expr} AS is_orphaned,
				{$nevclk_expr} AS is_never_clicked,
				{$trashed_expr} AS is_trashed
			FROM %i s
			LEFT JOIN %i p ON p.ID = s.post_id
			WHERE " . implode( ' OR ', $where ) . '
			ORDER BY s.id ASC';

		$cutoff = time() - $days * DAY_IN_SECONDS;
		$args   = array( $cutoff, $this->table, $this->wpdb->posts );
		if ( ! empty( $criteria['never_clicked'] ) ) {
			$args[] = $cutoff;
		}

		/**
		 * A projection, not the whole row: eight columns plus the three
		 * computed `is_*` flags, which arrive as '0'/'1' strings like every
		 * other column.
		 *
		 * @var list<ShortUrlCleanupRow>|null $rows
		 */
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare( $sql, ...$args ),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Get aggregate statistics.
	 *
	 * @return array{total_links: int, active_links: int, total_clicks: int, trashed_links: int}
	 */
	public function getStats(): array {
		/**
		 * Four aggregates, not a row — and `SUM()` comes back as a numeric
		 * string like every column, or NULL on an empty table (the COALESCE
		 * only covers total_clicks).
		 *
		 * @var array{total_links: numeric-string|null, active_links: numeric-string|null, total_clicks: numeric-string, trashed_links: numeric-string|null}|null $row
		 */
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT
                    SUM(CASE WHEN status != 'trashed' THEN 1 ELSE 0 END) AS total_links,
                    SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS active_links,
                    COALESCE(SUM(CASE WHEN status != 'trashed' THEN click_count ELSE 0 END), 0) AS total_clicks,
                    SUM(CASE WHEN status = 'trashed' THEN 1 ELSE 0 END) AS trashed_links
                FROM %i",
				$this->table
			),
			ARRAY_A
		);

		return array(
			'total_links'   => (int) ( $row['total_links'] ?? 0 ),
			'active_links'  => (int) ( $row['active_links'] ?? 0 ),
			'total_clicks'  => (int) ( $row['total_clicks'] ?? 0 ),
			'trashed_links' => (int) ( $row['trashed_links'] ?? 0 ),
		);
	}

	/**
	 * Read the cached QR PNG payload for a short code. Issue #340
	 * centralization (replaces a raw SELECT in
	 * `UrlShortenerQrHandler::get_qr_cache`).
	 *
	 * @since 6.6.2
	 * @param string $short_code Short URL code.
	 * @return string Base64-encoded PNG, or empty string when no
	 *                cache row exists / column is NULL.
	 */
	public function findQrCacheByShortCode( string $short_code ): string {
		if ( '' === $short_code ) {
			return '';
		}
		$value = $this->wpdb->get_var(
			$this->wpdb->prepare( 'SELECT qr_cache FROM %i WHERE short_code = %s', $this->table, $short_code )
		);
		/**
		 * The stub types wpdb::get_var() as non-empty-string, but a genuinely
		 * empty column returns ''.
		 *
		 * @phpstan-ignore notIdentical.alwaysTrue
		 */
		return is_string( $value ) && '' !== $value ? $value : '';
	}
}
