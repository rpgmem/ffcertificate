<?php
/**
 * Submission Reader
 *
 * Read-side of the submission repository split (#563 backlog, A6). Holds every
 * domain SELECT / lookup / aggregate / export-batch query. Writes live in
 * {@see SubmissionWriter}; {@see SubmissionRepository} remains the public façade
 * that delegates to both and still exposes the generic CRUD inherited from
 * {@see AbstractRepository}.
 *
 * Extends AbstractRepository so it reuses the same wpdb binding, table name,
 * cache group and helpers (findAll, get_cache, …) as before — the global $wpdb
 * shared across the façade/reader/writer keeps transactions coherent.
 *
 * @package FreeFormCertificate\Repositories
 * @since   6.12.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Repositories;

use FreeFormCertificate\Core\ArrayValue;

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- {$where_clause}/{$form_ids_placeholders}/{$placeholders} are fragments and %d/%s runs assembled here, {$orderby}/{$order} come from sanitize_order_column() and a two-way ternary, and {$hash_column} is a ternary over two literal column names. Table names go through %i and every value through a placeholder.
/**
 * Read queries for submission records.
 */
class SubmissionReader extends AbstractRepository {

	/**
	 * Transient key for the cached status-count map.
	 *
	 * Kept intentionally short: the count is a handful of integers and the
	 * tabs above the submissions list render it on every admin request, so
	 * even 5 minutes of staleness eliminates a full GROUP BY scan across
	 * potentially hundreds of thousands of rows.
	 */
	private const COUNT_CACHE_KEY = 'ffc_submission_count_by_status';

	/**
	 * How long the count cache lives before being recomputed.
	 */
	private const COUNT_CACHE_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Most accounts a name search matches; a broader term narrows to these.
	 */
	private const NAME_MATCH_LIMIT = 200;

	/**
	 * Cached column existence checks to avoid repeated INFORMATION_SCHEMA queries
	 *
	 * @since 4.6.13
	 * @var array<string, bool>
	 */
	private static array $column_exists_cache = array();

	/**
	 * Check if a column exists in the submissions table (cached per request)
	 *
	 * @since 4.6.13
	 * @param string $column_name Column name to check.
	 * @return bool
	 */
	private function column_exists( string $column_name ): bool {
		$cache_key = $this->table . '.' . $column_name;
		if ( isset( self::$column_exists_cache[ $cache_key ] ) ) {
			return self::$column_exists_cache[ $cache_key ];
		}

		$result = (bool) $this->wpdb->get_var(
			$this->wpdb->prepare(
				'SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
                WHERE TABLE_SCHEMA = %s
                AND TABLE_NAME = %s
                AND COLUMN_NAME = %s',
				DB_NAME,
				$this->table,
				$column_name
			)
		);

		self::$column_exists_cache[ $cache_key ] = $result;
		return $result;
	}

	/**
	 * Get table name.
	 *
	 * @return string
	 */
	protected function get_table_name(): string {
		return SubmissionRepository::get_submissions_table();
	}

	/**
	 * Get cache group.
	 *
	 * @return string
	 */
	protected function get_cache_group(): string {
		return 'ffc_submissions';
	}

	/**
	 * The keys, other than `id_*`, this group caches a submission under:
	 * prefix => column. Read by every class that writes the group, so a write
	 * clears the copies verification reads (#2343).
	 *
	 * @var array<string, string>
	 */
	public const LOOKUP_CACHE_KEYS = array(
		'auth_'  => 'auth_code',
		'token_' => 'magic_token',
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
	 * Get allowed order columns.
	 *
	 * @return array<int, string>
	 */
	protected function get_allowed_order_columns(): array {
		return array( 'id', 'form_id', 'auth_code', 'status', 'submission_date', 'created_at', 'updated_at' );
	}

	/**
	 * Find by auth code
	 *
	 * @param string $auth_code Auth code.
	 * @return array<string, mixed>|null
	 */
	public function findByAuthCode( string $auth_code ) {
		$cache_key = "auth_{$auth_code}";

		/**
		 * The object cache is the hole, not `$wpdb`: `wp_cache_get()` returns
		 * `mixed`, so a cache hit threw the type away. The #1072 finding, which
		 * never reached this file because the ruler could not see it (#1087).
		 *
		 * The assertion is on the KEY — the cache is heterogeneous by key.
		 *
		 * @var array<string, mixed>|false $cached
		 */
		$cached = $this->get_cache( $cache_key );

		if ( false !== $cached ) {
			return $cached;
		}

		$result = $this->wpdb->get_row(
			$this->wpdb->prepare( 'SELECT * FROM %i WHERE auth_code = %s', $this->table, $auth_code ),
			ARRAY_A
		);

		if ( $result ) {
			$this->set_cache( $cache_key, $result );
		}

		return $result;
	}

	/**
	 * Find by magic token
	 *
	 * @param string $token Token.
	 * @return array<string, mixed>|null
	 */
	public function findByToken( string $token ) {
		$cache_key = "token_{$token}";

		/**
		 * The object cache is the hole, not `$wpdb`: `wp_cache_get()` returns
		 * `mixed`, so a cache hit threw the type away. The #1072 finding, which
		 * never reached this file because the ruler could not see it (#1087).
		 *
		 * The assertion is on the KEY — the cache is heterogeneous by key.
		 *
		 * @var array<string, mixed>|false $cached
		 */
		$cached = $this->get_cache( $cache_key );

		if ( false !== $cached ) {
			return $cached;
		}

		$result = $this->wpdb->get_row(
			$this->wpdb->prepare( 'SELECT * FROM %i WHERE magic_token = %s', $this->table, $token ),
			ARRAY_A
		);

		if ( $result ) {
			$this->set_cache( $cache_key, $result );
		}

		return $result;
	}

	/**
	 * Build WHERE clause and prepare args for export queries.
	 *
	 * The clause is declared `literal-string` on purpose: every fragment added
	 * to `$where` is a literal carrying placeholders (`%d` / `%s`) and every
	 * value travels separately in `$prepare_args`, so nothing request-derived
	 * ever reaches the SQL text. PHPStan verifies the claim rather than taking
	 * it — an interpolated value here would fail this method's own return type.
	 * That is what lets the three `prepare()` call sites downstream pass
	 * `literal-string` without a suppression.
	 *
	 * @since 5.0.0
	 * @param array<int, int>|null $form_ids Form IDs filter.
	 * @param string|null          $status   Status filter.
	 * @return array{literal-string, array<int, mixed>} [where_clause, prepare_args] — args include table as first element.
	 */
	private function build_export_where( ?array $form_ids, ?string $status ): array {
		$where        = array();
		$prepare_args = array( $this->table );

		if ( ! empty( $form_ids ) ) {
			$form_ids_int = array_map( 'absint', $form_ids );
			$placeholders = implode( ', ', array_fill( 0, count( $form_ids_int ), '%d' ) );
			$where[]      = "form_id IN ({$placeholders})";
			$prepare_args = array_merge( $prepare_args, $form_ids_int );
		}

		if ( $status ) {
			$where[]        = 'status = %s';
			$prepare_args[] = $status;
		}

		$where_clause = ! empty( $where ) ? 'WHERE ' . implode( ' AND ', $where ) : '';

		return array( $where_clause, $prepare_args );
	}

	/**
	 * Get a batch of submissions for export using cursor-based pagination.
	 *
	 * Uses `id < $cursor` instead of OFFSET for O(1) index seeks regardless of page depth.
	 *
	 * @since 5.0.0
	 * @param array<int, int>|null $form_ids  Form IDs filter (null = all forms).
	 * @param string|null          $status    Status filter.
	 * @param int                  $cursor_id Cursor: fetch rows with id < this value. Use PHP_INT_MAX for first batch.
	 * @param int                  $limit     Batch size.
	 * @return array<int, array<string, mixed>>
	 */
	public function getExportBatch( ?array $form_ids, ?string $status, int $cursor_id, int $limit ): array {
		list( $where_clause, $prepare_args ) = $this->build_export_where( $form_ids, $status );

		// Append cursor condition.
		$cursor_condition = 'id < %d';
		if ( '' === $where_clause ) {
			$where_clause = 'WHERE ' . $cursor_condition;
		} else {
			$where_clause .= ' AND ' . $cursor_condition;
		}
		$prepare_args[] = $cursor_id;
		$prepare_args[] = $limit;

		$query = "SELECT * FROM %i {$where_clause} ORDER BY id DESC LIMIT %d";

		$query = $this->wpdb->prepare( $query, ...$prepare_args );

		$results = $this->wpdb->get_results( $query, ARRAY_A );
		/**
		 * Cast wpdb result to expected shape.
		 *
		 * @var array<int, array<string, mixed>>
		 */
		return is_array( $results ) ? $results : array();
	}

	/**
	 * Get only JSON data columns in batches for dynamic-key discovery.
	 *
	 * @since 5.0.0
	 * @param array<int, int>|null $form_ids  Form IDs filter.
	 * @param string|null          $status    Status filter.
	 * @param int                  $cursor_id Cursor: fetch rows with id < this value.
	 * @param int                  $limit     Batch size.
	 * @return array<int, array<string, mixed>>
	 */
	public function getExportKeysBatch( ?array $form_ids, ?string $status, int $cursor_id, int $limit ): array {
		list( $where_clause, $prepare_args ) = $this->build_export_where( $form_ids, $status );

		$cursor_condition = 'id < %d';
		if ( '' === $where_clause ) {
			$where_clause = 'WHERE ' . $cursor_condition;
		} else {
			$where_clause .= ' AND ' . $cursor_condition;
		}
		$prepare_args[] = $cursor_id;
		$prepare_args[] = $limit;

		$query = "SELECT id, data, data_encrypted FROM %i {$where_clause} ORDER BY id DESC LIMIT %d";

		$query = $this->wpdb->prepare( $query, ...$prepare_args );

		$results = $this->wpdb->get_results( $query, ARRAY_A );
		/**
		 * Cast wpdb result to expected shape.
		 *
		 * @var array<int, array<string, mixed>>
		 */
		return is_array( $results ) ? $results : array();
	}

	/**
	 * How many submissions a form holds outside the trash (#2241).
	 *
	 * Once there is one, the form's field names are stored in its rows and
	 * its layout regenerates certificates already issued.
	 *
	 * @param int $form_id Form ID.
	 * @return int
	 */
	public function countLiveByForm( int $form_id ): int {
		return (int) $this->wpdb->get_var(
			$this->wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE form_id = %d AND status <> %s', $this->table, $form_id, \FreeFormCertificate\Core\SubmissionStatus::TRASH )
		);
	}

	/**
	 * How many rows each form holds, every status included (#2338).
	 *
	 * What a Danger Zone delete of that form removes, which is every row,
	 * trash and quiz attempts too.
	 *
	 * @return array<int, int> Row count by form ID.
	 */
	public function countAllByForm(): array {
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare( 'SELECT form_id, COUNT(*) AS total FROM %i GROUP BY form_id', $this->table ),
			ARRAY_A
		);

		$counts = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$form_id = $row['form_id'] ?? null;
			$total   = $row['total'] ?? null;
			if ( is_numeric( $form_id ) && is_numeric( $total ) ) {
				$counts[ (int) $form_id ] = (int) $total;
			}
		}
		return $counts;
	}

	/**
	 * Count total matching rows for export progress reporting.
	 *
	 * @since 5.0.0
	 * @param array<int, int>|null $form_ids Form IDs filter.
	 * @param string|null          $status   Status filter.
	 * @return int
	 */
	public function countForExport( ?array $form_ids, ?string $status ): int {
		list( $where_clause, $prepare_args ) = $this->build_export_where( $form_ids, $status );

		$query = "SELECT COUNT(*) FROM %i {$where_clause}";

		$query = $this->wpdb->prepare( $query, ...$prepare_args );

		return (int) $this->wpdb->get_var( $query );
	}

	/**
	 * ✅ NEW v3.0.1: Check if any submission has edit information
	 *
	 * @return bool True if edited_at column exists and has data
	 */
	public function hasEditInfo(): bool {
		// Check if edited_at column exists (cached per request).
		if ( ! $this->column_exists( 'edited_at' ) ) {
			return false;
		}

		// `LIMIT 1`, not `COUNT(*)`: the question is "is there any?", and a
		// COUNT walks EVERY matching row to produce a number that is only
		// compared against zero. `edited_at` is not indexed, so the COUNT is a
		// full scan of the submissions table -- the largest in the plugin -- on
		// every render of the screen that decides whether to show the edit
		// column. With `LIMIT 1` the server stops at the first row that
		// satisfies it (#1234).
		$has_data = $this->wpdb->get_var(
			$this->wpdb->prepare( 'SELECT 1 FROM %i WHERE edited_at IS NOT NULL LIMIT 1', $this->table )
		);

		return null !== $has_data;
	}

	/**
	 * Find with pagination and filters
	 * Optimized search for encrypted data (v3.0.2)
	 *
	 * @param array<string, mixed> $args Arguments.
	 * @return array<string, mixed>
	 */
	public function findPaginated( array $args = array() ): array {
		$defaults = array(
			'status'         => 'publish',
			'search'         => '',
			'per_page'       => 20,
			'page'           => 1,
			'orderby'        => 'id',
			'order'          => 'DESC',
			'form_ids'       => array(),
			// A table whose `submission_id` column lists the submissions
			// to keep (#2968): the terminal readings, for "Origin: Terminal".
			'issued_through' => '',
			// Only submissions made for an audience event (#3362).
			'audience_only'  => false,
		);

		$args = wp_parse_args( $args, $defaults );

		// A page below 1 is a negative OFFSET and a size of 0 a division by
		// zero; whatever the caller passed, read a real page (#2342).
		$args['page']     = max( 1, ArrayValue::int( $args, 'page' ) );
		$args['per_page'] = max( 1, ArrayValue::int( $args, 'per_page' ) );

		$where = array( $this->wpdb->prepare( 'status = %s', $args['status'] ) );

		if ( ! empty( $args['form_ids'] ) && is_array( $args['form_ids'] ) ) {
			/**
			 * `$args` is the caller's untyped bag, so `form_ids` is `mixed`
			 * until the is_array() above narrows the container — its elements
			 * still are not, and absint() on a nested array would be 1.
			 *
			 * @var array<array-key, scalar> $form_ids_raw
			 */
			$form_ids_raw          = $args['form_ids'];
			$form_ids_int          = array_map( 'absint', $form_ids_raw );
			$form_ids_placeholders = implode( ', ', array_fill( 0, count( $form_ids_int ), '%d' ) );
            // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $form_ids_placeholders is %d repeated to match count($form_ids_int); Interpolated* is file-disabled above.
			$where[] = $this->wpdb->prepare(
				"form_id IN ({$form_ids_placeholders})",
				...$form_ids_int
			);
            // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		}

		if ( is_string( $args['issued_through'] ) && '' !== $args['issued_through'] ) {
			$where[] = $this->wpdb->prepare( 'id IN (SELECT submission_id FROM %i WHERE submission_id IS NOT NULL)', $args['issued_through'] );
		}

		if ( true === $args['audience_only'] ) {
			$where[] = 'audience_booking_id IS NOT NULL';
		}

		if ( ! empty( $args['search'] ) ) {
			$where[] = $this->search_condition( ArrayValue::string( $args, 'search' ), $where );
		}

		$where_clause = 'WHERE ' . implode( ' AND ', $where );
		$offset       = ( $args['page'] - 1 ) * $args['per_page'];
		$orderby      = $this->sanitize_order_column( ArrayValue::string( $args, 'orderby' ) );
		$order        = strtoupper( ArrayValue::string( $args, 'order' ) ) === 'ASC' ? 'ASC' : 'DESC';

		$items = $this->wpdb->get_results(
			$this->wpdb->prepare(
				/**
				 * `{$where_clause}` is imploded at runtime from the caller's filters and
				 * `{$orderby}` / `{$order}` are resolved from `sanitize_order_column()` and an
				 * ASC/DESC collapse, so the query is not the `literal-string` the stub wants.
				 * Nothing request-derived lands in the SQL text — the WHERE fragments are
				 * literals carrying placeholders, their values travel as prepare arguments,
				 * and the table name is bound with `%i`.
				 *
				 * @phpstan-ignore argument.type
				 */
				"SELECT * FROM %i {$where_clause} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d",
				$this->table,
				$args['per_page'],
				$offset
			),
			ARRAY_A
		);

		/**
		 * The COUNT twin of the query above, interpolating the same runtime
		 * `{$where_clause}`; the values behind its placeholders travel as prepare
		 * arguments and the table is bound with `%i`.
		 *
		 * @phpstan-ignore argument.type
		 */
		$total = (int) $this->wpdb->get_var( $this->wpdb->prepare( "SELECT COUNT(*) FROM %i {$where_clause}", $this->table ) );

		return array(
			'items' => $items,
			'total' => $total,
			'pages' => ceil( $total / $args['per_page'] ),
		);
	}

	/**
	 * The WHERE fragment a search term adds (#2241).
	 *
	 * The indexed lookups come first: id, auth code, the e-mail/CPF/RF
	 * hashes and a magic-token prefix, each answered by an index. The
	 * leading-wildcard LIKE over `data` reads every row, so it runs only
	 * when they find nothing, only on an install without encryption (with
	 * it, `data` is NULL and the scan can match nothing), and only for a
	 * term of 4 characters or more.
	 *
	 * @param string                  $search_term Search term as typed.
	 * @param array<int, string|null> $where  The filters already applied (status, forms).
	 * @param bool|null               $encrypted   Whether rows store their data encrypted; read from Encryption when null.
	 * @return string
	 */
	private function search_condition( string $search_term, array $where, ?bool $encrypted = null ): string {
		$conditions = array();

		if ( is_numeric( $search_term ) ) {
			$conditions[] = $this->wpdb->prepare( 'id = %d', intval( $search_term ) );
		}

		// The column compares case-insensitively, so the term is cleaned
		// rather than wrapped in UPPER(), which kept the unique index from
		// answering. Cleaning also strips the `C-` prefix and the hyphens a
		// pasted code carries.
		$code = \FreeFormCertificate\Core\DocumentFormatter::clean_auth_code( $search_term );
		if ( '' !== $code ) {
			$conditions[] = $this->wpdb->prepare( 'auth_code = %s', $code );
		}

		// One hash PER COLUMN, not one hash for all three (#1313): each
		// identifier has its own canonical form, so `123.456.789-09` matches
		// the digits `cpf_hash` holds.
		$email_hash = $this->hash( 'email', $search_term );
		$id_hash    = $this->hash( 'cpf', $search_term );
		if ( null !== $email_hash ) {
			$conditions[] = $this->wpdb->prepare( 'email_hash = %s', $email_hash );
		}
		if ( null !== $id_hash ) {
			$conditions[] = $this->wpdb->prepare( 'cpf_hash = %s', $id_hash );
			$conditions[] = $this->wpdb->prepare( 'rf_hash = %s', $id_hash );
		}

		// The name lives inside the encrypted data, so no query reaches it;
		// the account a submission is linked to carries one in clear.
		$user_ids = $this->linked_user_ids( $search_term );
		if ( array() !== $user_ids ) {
			$placeholders = implode( ', ', array_fill( 0, count( $user_ids ), '%d' ) );
            // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $placeholders is %d repeated to match count($user_ids); Interpolated* is file-disabled above.
			$conditions[] = $this->wpdb->prepare( "user_id IN ({$placeholders})", ...$user_ids );
            // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		}

		// A B-tree index answers a leading-anchored prefix only.
		$conditions[] = $this->wpdb->prepare( 'magic_token LIKE %s', $this->wpdb->esc_like( $search_term ) . '%' );

		$indexed     = '(' . implode( ' OR ', $conditions ) . ')';
		$encrypted ??= \FreeFormCertificate\Core\Encryption::is_configured();
		if ( strlen( $search_term ) < 4 || $encrypted ) {
			return $indexed;
		}

		$filters = implode( ' AND ', array_merge( $where, array( $indexed ) ) );
		/**
		 * `{$filters}` is imploded from literal fragments whose values were
		 * bound by prepare() above; the table is bound with `%i`.
		 *
		 * @phpstan-ignore argument.type
		 */
		$hit = $this->wpdb->get_var( $this->wpdb->prepare( "SELECT 1 FROM %i WHERE {$filters} LIMIT 1", $this->table ) );
		if ( null !== $hit ) {
			return $indexed;
		}

		return (string) $this->wpdb->prepare(
			"(data IS NOT NULL AND data != '' AND data LIKE %s)",
			'%' . $this->wpdb->esc_like( $search_term ) . '%'
		);
	}

	/**
	 * Count published submissions made at or after a moment.
	 *
	 * `submission_date` is a unix UTC int (Category A), so the bound compares
	 * directly; the caller decides where "today" starts in the site timezone.
	 *
	 * @since 6.35.0
	 * @param int $since Unix UTC timestamp, inclusive.
	 * @return int
	 */
	public function countPublishedSince( int $since ): int {
		return (int) $this->wpdb->get_var(
			$this->wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status = 'publish' AND submission_date >= %d", $this->table, $since )
		);
	}

	/**
	 * Count by status
	 *
	 * @return array<string, int>
	 */
	public function countByStatus(): array {
		/**
		 * A transient is `mixed` by construction — is_array() narrows the
		 * container, never its values.
		 *
		 * @var array<string, int>|false $cached
		 */
		$cached = \get_transient( self::COUNT_CACHE_KEY );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$results = $this->wpdb->get_results(
			$this->wpdb->prepare( 'SELECT status, COUNT(*) as count FROM %i GROUP BY status', $this->table ),
			OBJECT_K
		);

		$counts = array(
			'publish'          => isset( $results['publish'] ) ? (int) $results['publish']->count : 0,
			'trash'            => isset( $results['trash'] ) ? (int) $results['trash']->count : 0,
			'quiz_in_progress' => isset( $results['quiz_in_progress'] ) ? (int) $results['quiz_in_progress']->count : 0,
			'quiz_failed'      => isset( $results['quiz_failed'] ) ? (int) $results['quiz_failed']->count : 0,
			'quiz_pending'     => isset( $results['quiz_pending'] ) ? (int) $results['quiz_pending']->count : 0,
		);

		\set_transient( self::COUNT_CACHE_KEY, $counts, self::COUNT_CACHE_TTL );

		return $counts;
	}

	/**
	 * Fetch a single submission's `magic_token` column. Narrow read used
	 * by the QR-code generator (`PdfGenerator::generate_magic_link_qr`)
	 * so the caller never holds the full row in memory just to get one
	 * field. Issue #340 centralization.
	 *
	 * @since 6.6.2
	 * @param int $submission_id Submission row ID.
	 * @return string|null `null` when the row doesn't exist or the
	 *                     token is empty / NULL.
	 */
	public function findMagicTokenById( int $submission_id ): ?string {
		if ( $submission_id <= 0 ) {
			return null;
		}
		$token = $this->wpdb->get_var(
			$this->wpdb->prepare( 'SELECT magic_token FROM %i WHERE id = %d', $this->table, $submission_id )
		);
		/**
		 * The stub types wpdb::get_var() as non-empty-string, but a genuinely
		 * empty column returns ''.
		 *
		 * @phpstan-ignore identical.alwaysFalse
		 */
		if ( null === $token || '' === $token ) {
			return null;
		}
		return (string) $token;
	}

	/**
	 * Count submissions matching `(form_id, cpf_hash)`. Used by the
	 * CSV-download "participants" mode validator to decide whether the
	 * caller (identified by CPF) actually owns a row in the form. Issue
	 * #340 centralization.
	 *
	 * @since 6.6.2
	 * @param int    $form_id  Form ID.
	 * @param string $cpf_hash SHA-256 hash of the CPF digits.
	 * @return int Always >= 0.
	 */
	public function countByFormAndCpfHash( int $form_id, string $cpf_hash ): int {
		if ( $form_id <= 0 || '' === $cpf_hash ) {
			return 0;
		}
		$count = $this->wpdb->get_var(
			$this->wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE form_id = %d AND cpf_hash = %s',
				$this->table,
				$form_id,
				$cpf_hash
			)
		);
		return null === $count ? 0 : (int) $count;
	}

	/**
	 * Count submissions matching `(form_id, rf_hash)`. The RF twin of
	 * {@see self::countByFormAndCpfHash()}: the bulk issue uses both to refuse
	 * a participant the form already issued to (#1945).
	 *
	 * @since 6.42.0
	 * @param int    $form_id Form ID.
	 * @param string $rf_hash SHA-256 hash of the RF digits.
	 * @return int Always >= 0.
	 */
	public function countByFormAndRfHash( int $form_id, string $rf_hash ): int {
		if ( $form_id <= 0 || '' === $rf_hash ) {
			return 0;
		}
		$count = $this->wpdb->get_var(
			$this->wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE form_id = %d AND rf_hash = %s',
				$this->table,
				$form_id,
				$rf_hash
			)
		);
		return null === $count ? 0 : (int) $count;
	}

	/**
	 * The latest submission of a form for the CPF/RF or ticket a participant
	 * typed (#2241): the one lookup behind a reprint, the quiz attempt count
	 * and the spent-ticket check.
	 *
	 * A ticket, when given, decides alone. It is read by its hash; on an
	 * install without encryption no hash is ever written, so it is read by a
	 * LIKE over the plaintext `data` instead (a compatibility shim, logged in
	 * CLAUDE.md "Legacy and tech debt"). A CPF/RF is read by its hash only,
	 * in the column its digit count selects.
	 *
	 * Never cached: it is a uniqueness probe, and a cached answer would
	 * defeat the check it exists to perform.
	 *
	 * @since 6.43.0
	 * @param int       $form_id   Form ID.
	 * @param string    $cpf_rf    CPF/RF as typed, formatted or not.
	 * @param string    $ticket    Normalised ticket code.
	 * @param bool|null $encrypted Whether the install encrypts; read from Encryption when null.
	 * @return object|null The row, or null when nothing matches.
	 */
	public function findForReprint( int $form_id, string $cpf_rf, string $ticket = '', ?bool $encrypted = null ): ?object {
		$encrypted ??= \FreeFormCertificate\Core\Encryption::is_configured();

		if ( '' !== $ticket ) {
			if ( $encrypted ) {
				$ticket_hash = $this->hash( 'ticket', $ticket );
				return null === $ticket_hash ? null : $this->latest_row( 'SELECT * FROM %i WHERE form_id = %d AND ticket_hash = %s ORDER BY id DESC LIMIT 1', $form_id, $ticket_hash );
			}
			$like = '%' . $this->wpdb->esc_like( '"ticket":"' . $ticket . '"' ) . '%';
			return $this->latest_row( 'SELECT * FROM %i WHERE form_id = %d AND data LIKE %s ORDER BY id DESC LIMIT 1', $form_id, $like );
		}

		$clean = \FreeFormCertificate\Core\DataSanitizer::normalize_cpf_rf( $cpf_rf );
		if ( '' === $clean || ! $encrypted ) {
			return null;
		}
		$id_hash = $this->hash( 'cpf', $clean );
		if ( null === $id_hash ) {
			return null;
		}
		$query = 'rf' === \FreeFormCertificate\Core\DataSanitizer::classify_cpf_rf( $clean )
			? 'SELECT * FROM %i WHERE form_id = %d AND rf_hash = %s ORDER BY id DESC LIMIT 1'
			: 'SELECT * FROM %i WHERE form_id = %d AND cpf_hash = %s ORDER BY id DESC LIMIT 1';
		return $this->latest_row( $query, $form_id, $id_hash );
	}

	/**
	 * Run one `form_id` + value lookup and return its row.
	 *
	 * @param literal-string $query   Query with `%i`, `%d` and `%s` placeholders, in that order.
	 * @param int            $form_id Form ID.
	 * @param string         $value   The value matched.
	 * @return object|null
	 */
	private function latest_row( string $query, int $form_id, string $value ): ?object {
		$row = $this->wpdb->get_row( $this->wpdb->prepare( $query, $this->table, $form_id, $value ) );
		return is_object( $row ) ? $row : null;
	}

	/**
	 * SQL fragment for the WP_User_Query orderby rewrite that sorts
	 * users by "non-trash certificates issued to them". Returns a
	 * self-contained SELECT subquery — the caller wraps it as
	 * `LEFT JOIN (subquery) AS {alias} ON {alias}.user_id = {wp_users}.ID`.
	 *
	 * The table name is baked in here so the admin layer doesn't have to
	 * reach for `Utils::get_submissions_table()`. The output is
	 * intentionally a raw SQL string because WP_User_Query's
	 * `query_from` extension hook only accepts that — issue #343 group C.
	 *
	 * @since 6.6.2
	 * @return string SQL subquery fragment (already including the
	 *                surrounding parentheses).
	 */
	public function sql_user_certificate_count_subquery(): string {
		return "(SELECT user_id, COUNT(*) AS cnt FROM {$this->table} WHERE user_id IS NOT NULL AND status != 'trash' GROUP BY user_id)";
	}

	/**
	 * A user's newest certificate issued since a moment, for the app's Home
	 * (site-pwa#23): what it is and when, never its data.
	 *
	 * Trash and a quiz attempt that did not pass are not certificates, as on
	 * the app's Certificates screen (#1744).
	 *
	 * @param int $user_id User.
	 * @param int $since   Unix time; older certificates are left out.
	 * @return array{id: int, form_title: string, submission_date: int}|null
	 */
	public function latest_certificate_for_user( int $user_id, int $since ): ?array {
		if ( $user_id <= 0 ) {
			return null;
		}
		$hidden = \FreeFormCertificate\Core\SubmissionStatus::NOT_A_CERTIFICATE;
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One %s placeholder per hidden status, filled by prepare(); Interpolated* is file-disabled above.
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				'SELECT s.id, s.submission_date, p.post_title AS form_title FROM %i s LEFT JOIN %i p ON s.form_id = p.ID'
				. ' WHERE s.user_id = %d AND s.submission_date >= %d AND s.status NOT IN (' . implode( ', ', array_fill( 0, count( $hidden ), '%s' ) ) . ')'
				. ' ORDER BY s.submission_date DESC, s.id DESC LIMIT 1',
				$this->table,
				$this->wpdb->posts,
				$user_id,
				$since,
				...$hidden
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( ! is_array( $row ) || ! is_numeric( $row['id'] ?? null ) ) {
			return null;
		}
		$title = $row['form_title'] ?? '';
		$date  = $row['submission_date'] ?? 0;
		return array(
			'id'              => (int) $row['id'],
			'form_title'      => is_string( $title ) ? $title : '',
			'submission_date' => is_numeric( $date ) ? (int) $date : 0,
		);
	}

	/**
	 * How many certificates a user was issued after a moment, for the badge
	 * on the app's Certificates screen (#2893). Trash and a quiz attempt
	 * that did not pass are not certificates, as on the screen itself.
	 *
	 * @param int $user_id User.
	 * @param int $since   Unix time; a certificate issued at it or before is left out.
	 * @return int
	 */
	public function count_certificates_for_user_since( int $user_id, int $since ): int {
		if ( $user_id <= 0 ) {
			return 0;
		}
		$hidden = \FreeFormCertificate\Core\SubmissionStatus::NOT_A_CERTIFICATE;
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One %s placeholder per hidden status, filled by prepare(); Interpolated* is file-disabled above.
		$count = $this->wpdb->get_var(
			$this->wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE user_id = %d AND submission_date > %d AND status NOT IN (' . implode( ', ', array_fill( 0, count( $hidden ), '%s' ) ) . ')',
				$this->table,
				$user_id,
				$since,
				...$hidden
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		return is_numeric( $count ) ? (int) $count : 0;
	}

	/**
	 * One submission, only when it belongs to the user (moved from the user
	 * certificates REST controller, #3047): the owner is part of the query,
	 * so another person's certificate is not found rather than refused after
	 * being read.
	 *
	 * @param int $id      Submission ID.
	 * @param int $user_id Owner.
	 * @return array<string, mixed>|null The row, or null.
	 */
	public function find_owned( int $id, int $user_id ): ?array {
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d AND user_id = %d',
				$this->table,
				$id,
				$user_id
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * A user's certificates for their dashboard list, newest first, each
	 * with its form's title and whether it carries an e-mail (moved from the
	 * user certificates REST controller, #3047). Trash and a quiz attempt
	 * that did not pass are not certificates (#1744).
	 *
	 * @param int $user_id Owner.
	 * @return array<int, array<string, mixed>>
	 */
	public function certificates_for_user( int $user_id ): array {
		$hidden = \FreeFormCertificate\Core\SubmissionStatus::NOT_A_CERTIFICATE;
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One %s placeholder per hidden status, filled by prepare(); Interpolated* is file-disabled above.
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				'SELECT s.id, s.form_id, s.submission_date, s.consent_given, s.auth_code, s.magic_token,
                        (s.email_encrypted IS NOT NULL AND s.email_encrypted <> \'\') AS has_email,
                        p.post_title as form_title
                 FROM %i s
                 LEFT JOIN %i p ON s.form_id = p.ID
                 WHERE s.user_id = %d
                 AND s.status NOT IN (' . implode( ', ', array_fill( 0, count( $hidden ), '%s' ) ) . ')
                 ORDER BY s.submission_date DESC',
				$this->table,
				$this->wpdb->posts,
				$user_id,
				...$hidden
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * The `data` payloads of a user's submissions that carry one, for the
	 * names the user has signed with (moved from `UserManager`, #3047).
	 *
	 * @param int $user_id Owner.
	 * @return array<int, string>
	 */
	public function data_payloads_for_user( int $user_id ): array {
		$rows = $this->wpdb->get_col(
			$this->wpdb->prepare(
				"SELECT data FROM %i
             WHERE user_id = %d
             AND data IS NOT NULL
             AND data != ''",
				$this->table,
				$user_id
			)
		);

		return array_map( 'strval', (array) $rows );
	}

	/**
	 * The user a CPF or RF hash belongs to, from the first submission that
	 * carries it with a user (moved from the admin user search, #3048).
	 *
	 * @param string $column `cpf_hash` or `rf_hash`; anything else answers null.
	 * @param string $hash   The identifier's hash.
	 * @return int|null
	 */
	public function find_user_id_by_hash( string $column, string $hash ): ?int {
		if ( ! in_array( $column, array( 'cpf_hash', 'rf_hash' ), true ) ) {
			return null;
		}
		$user_id = $this->wpdb->get_var(
			$this->wpdb->prepare(
				"SELECT user_id FROM %i WHERE {$column} = %s AND user_id IS NOT NULL LIMIT 1",
				$this->table,
				$hash
			)
		);
		return $user_id ? (int) $user_id : null;
	}

	/**
	 * Submissions per form, trash left out, in one GROUP BY for a list screen
	 * (moved from the form list columns, #3048).
	 *
	 * @return array<int, int> Form id => count.
	 */
	public function count_live_grouped_by_form(): array {
		/**
		 * The GROUP BY projection: `form_id` and its count, each a numeric
		 * string as `$wpdb` returns them.
		 *
		 * @var list<array{form_id: numeric-string, cnt: numeric-string}>|null $rows
		 */
		$rows = $this->wpdb->get_results(
			$this->wpdb->prepare(
				"SELECT form_id, COUNT(*) AS cnt FROM %i WHERE status != 'trash' GROUP BY form_id",
				$this->table
			),
			ARRAY_A
		);

		$counts = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$counts[ (int) $row['form_id'] ] = (int) $row['cnt'];
		}
		return $counts;
	}

	/**
	 * A submission's cached QR code (moved from the QR generator, #3049).
	 *
	 * @param int $id Submission ID.
	 * @return string|null The base64 image, or null when none is cached.
	 */
	public function find_qr_cache( int $id ): ?string {
		$qr = $this->wpdb->get_var(
			$this->wpdb->prepare( 'SELECT qr_code_cache FROM %i WHERE id = %d', $this->table, $id )
		);
		return ! empty( $qr ) ? (string) $qr : null;
	}

	/**
	 * How many submissions there are, and how many carry a cached QR code
	 * (moved from the QR generator's cache statistics, #3049).
	 *
	 * @return array{total: int, cached: int}
	 */
	public function count_qr_cache(): array {
		$total  = $this->wpdb->get_var( $this->wpdb->prepare( 'SELECT COUNT(*) FROM %i', $this->table ) );
		$cached = $this->wpdb->get_var( $this->wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE qr_code_cache IS NOT NULL', $this->table ) );
		return array(
			'total'  => (int) $total,
			'cached' => (int) $cached,
		);
	}

	/**
	 * How many certificates a user holds, counted as their certificate list
	 * lists them (#1744): every one, or one per form for a user without the
	 * history capability (#2246). For the dashboard summary (#3047).
	 *
	 * @param int  $user_id  User.
	 * @param bool $per_form Count forms rather than certificates.
	 * @return int
	 */
	public function count_certificates_for_user( int $user_id, bool $per_form ): int {
		$hidden  = \FreeFormCertificate\Core\SubmissionStatus::NOT_A_CERTIFICATE;
		$counted = $per_form ? 'COUNT(DISTINCT form_id)' : 'COUNT(*)';
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One %s placeholder per hidden status, filled by prepare(); `$counted` is one of two literals; Interpolated* is file-disabled above.
		$count = $this->wpdb->get_var(
			$this->wpdb->prepare(
				'SELECT ' . $counted . ' FROM %i WHERE user_id = %d AND status NOT IN (' . implode( ', ', array_fill( 0, count( $hidden ), '%s' ) ) . ')',
				$this->table,
				$user_id,
				...$hidden
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		return (int) $count;
	}

	/**
	 * The encrypted CPF and RF of a user's newest submission that carries
	 * one (#2891): where a terminal finds the identifier of a person whose
	 * profile holds only its hash.
	 *
	 * @param int $user_id User.
	 * @return array{cpf_encrypted: string, rf_encrypted: string}|null
	 */
	public function latest_identifier_for_user( int $user_id ): ?array {
		if ( $user_id <= 0 ) {
			return null;
		}
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare(
				"SELECT cpf_encrypted, rf_encrypted FROM %i WHERE user_id = %d AND ( ( cpf_encrypted IS NOT NULL AND cpf_encrypted <> '' ) OR ( rf_encrypted IS NOT NULL AND rf_encrypted <> '' ) ) ORDER BY submission_date DESC, id DESC LIMIT 1",
				$this->table,
				$user_id
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return null;
		}
		return array(
			'cpf_encrypted' => is_string( $row['cpf_encrypted'] ?? null ) ? $row['cpf_encrypted'] : '',
			'rf_encrypted'  => is_string( $row['rf_encrypted'] ?? null ) ? $row['rf_encrypted'] : '',
		);
	}

	/**
	 * The accounts whose name or login contains a search term.
	 *
	 * A submission keeps the name only inside its encrypted data, so the
	 * list finds it by name through the account it is linked to; one with
	 * no account is not found by name. A number or an e-mail is answered
	 * by the indexed lookups and asks nothing here.
	 *
	 * @param string $search_term Search term as typed.
	 * @return array<int, int> Up to NAME_MATCH_LIMIT user ids.
	 */
	private function linked_user_ids( string $search_term ): array {
		$term = trim( $search_term );
		if ( mb_strlen( $term ) < 2 || is_numeric( $term ) || false !== strpos( $term, '@' ) ) {
			return array();
		}

		$ids = get_users(
			array(
				'search'         => '*' . $term . '*',
				'search_columns' => array( 'display_name', 'user_login', 'user_nicename' ),
				'fields'         => 'ID',
				'number'         => self::NAME_MATCH_LIMIT,
				'count_total'    => false,
			)
		);

		return array_values( array_filter( array_map( 'intval', (array) $ids ) ) );
	}

	/**
	 * Hash helper.
	 *
	 * Always defers to the salted Encryption::hash so lookups stay
	 * consistent with the values written by SubmissionHandler and
	 * AppointmentRepository. Encryption is a runtime dependency of the
	 * plugin; the older raw hash() fallback was unreachable in any
	 * working install.
	 *
	 * @param string $field_key Logical field key (`cpf`, `rf`, `email`, …).
	 * @param string $value     Value.
	 * @return string|null
	 */
	private function hash( string $field_key, string $value ): ?string {
		return \FreeFormCertificate\Core\SensitiveFieldRegistry::hash_identifier( $field_key, $value );
	}
}
