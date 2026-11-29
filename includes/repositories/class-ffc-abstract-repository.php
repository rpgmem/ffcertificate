<?php
/**
 * Abstract Repository
 * Base class for all repositories
 *
 * @package FreeFormCertificate\Repositories
 * @since 3.0.0
 * @version 4.6.10 - Added transaction support (begin/commit/rollback)
 * @version 3.3.0 - Added strict types and type hints for better code safety
 * @version 3.2.0 - Migrated to namespace
 */

declare(strict_types=1);

namespace FreeFormCertificate\Repositories;

use FreeFormCertificate\Core\ArrayValue;

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- The sniff only recognises the global $wpdb->prepare(); this class binds wpdb as a property, so every $this->wpdb->prepare() call reads as unprepared SQL. Table names go through %i and every value through a placeholder; {$where}/{$placeholders} are placeholder strings built from the conditions array, {$order_by} comes from sanitize_order_column() and {$order} from a two-way ternary.
/**
 * Database repository for abstract records.
 */
abstract class AbstractRepository {

	/**
	 * Wpdb.
	 *
	 * @var \wpdb
	 */
	protected $wpdb;
	/**
	 * Table.
	 *
	 * @var string
	 */
	protected $table;
	/**
	 * Cache group.
	 *
	 * @var string
	 */
	protected $cache_group;
	/**
	 * Cache expiration.
	 *
	 * @var int
	 */
	protected $cache_expiration = 3600;

	/**
	 * Constructor.
	 */
	public function __construct() {
		global $wpdb;
		$this->wpdb        = $wpdb;
		$this->table       = $this->get_table_name();
		$this->cache_group = $this->get_cache_group();
	}

	/**
	 * Get table name.
	 *
	 * @return string
	 */
	abstract protected function get_table_name(): string;
	/**
	 * Get cache group.
	 *
	 * @return string
	 */
	abstract protected function get_cache_group(): string;

	/**
	 * Find by ID
	 *
	 * @param int $id Record ID.
	 * @return array<string, mixed>|null|false
	 */
	public function findById( int $id ) {
		$cache_key = "id_{$id}";

		/**
		 * The object cache is the hole here, not `$wpdb` — `wp_cache_get()`
		 * returns `mixed`, so a cache hit threw the type away while the read
		 * below was typed. That is the #1072 finding, which never reached this
		 * file because the ruler could not see it (#1087 passo 3): it binds
		 * wpdb as a property, so the discovery scan missed it entirely.
		 *
		 * The assertion is on the KEY, not on `get_cache()` itself: the cache
		 * is heterogeneous by key, and only this method knows what it stored
		 * under `id_*`.
		 *
		 * @var array<string, mixed>|false $cached
		 */
		$cached = $this->get_cache( $cache_key );

		if ( false !== $cached ) {
			return $cached;
		}

		/**
		 * A base class for many tables cannot name the columns, and saying so
		 * is the honest shape: what it does know is that `$wpdb` hands back
		 * string keys. A concrete reader declares the real columns; this one
		 * must not pretend to.
		 *
		 * @var array<string, mixed>|null $result
		 */
		$result = $this->wpdb->get_row(
			$this->wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table, $id ),
			ARRAY_A
		);

		if ( $result ) {
			$this->set_cache( $cache_key, $result );
		}

		return $result;
	}

	/**
	 * Find multiple records by IDs in a single query.
	 *
	 * @param array<int, int> $ids Array of integer IDs.
	 * @return array<int, array<string, mixed>> Associative array keyed by ID => row data
	 */
	public function findByIds( array $ids ): array {
		$ids = array_unique( array_filter( array_map( 'intval', $ids ) ) );

		if ( empty( $ids ) ) {
			return array();
		}

		// Check cache first, collect misses.
		$results = array();
		$missing = array();
		foreach ( $ids as $id ) {
			/**
			 * The same cache hole as findById(), one method over: a hit seeds
			 * $results with `mixed` and throws away the type the batch read
			 * below declares. Asserted on the KEY — `id_*` is written by this
			 * class and by findById(), and nothing else stores under it.
			 *
			 * @var array<string, mixed>|false $cached
			 */
			$cached = $this->get_cache( "id_{$id}" );
			if ( false !== $cached ) {
				$results[ $id ] = $cached;
			} else {
				$missing[] = $id;
			}
		}

		// Batch load cache misses.
		if ( ! empty( $missing ) ) {
			$safe_ids     = array_map( 'absint', $missing );
			$placeholders = implode( ',', array_fill( 0, count( $safe_ids ), '%d' ) );
            // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders is %d repeated to match count($safe_ids); Interpolated* is file-disabled above.
			/**
			 * Same reasoning as findById(): string keys, unnamed columns.
			 *
			 * @var list<array<string, mixed>>|null $rows
			 */
			$rows = $this->wpdb->get_results(
				$this->wpdb->prepare( "SELECT * FROM %i WHERE id IN ({$placeholders})", $this->table, ...$safe_ids ),
				ARRAY_A
			);
            // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

			if ( is_array( $rows ) ) {
				foreach ( $rows as $row ) {
					// The base class knows `id` exists — it is the column the
					// query filters on — but not its type, so read it through
					// the helper rather than casting an unchecked `mixed`.
					$row_id = ArrayValue::int( $row, 'id' );
					$this->set_cache( "id_{$row_id}", $row );
					$results[ $row_id ] = $row;
				}
			}
		}

		return $results;
	}

	/**
	 * Find all with conditions
	 *
	 * @param array<string, mixed> $conditions Conditions.
	 * @param string               $order_by   Column to order by.
	 * @param string               $order      Order direction (ASC or DESC).
	 * @param int|null             $limit      Maximum number of results.
	 * @param int                  $offset     Query offset.
	 * @return array<int, array<string, mixed>>
	 */
	public function findAll( array $conditions = array(), string $order_by = 'id', string $order = 'DESC', ?int $limit = null, int $offset = 0 ): array {
		$where    = $this->build_where_clause( $conditions );
		$order    = strtoupper( $order ) === 'ASC' ? 'ASC' : 'DESC';
		$order_by = $this->order_clause( $this->sanitize_order_column( $order_by ), $order );
		if ( $limit ) {
			$results = $this->wpdb->get_results(
				/**
				 * The query interpolates `{$where}` from `build_where_clause()`, so it is a
				 * runtime string, not the `literal-string` the `wpdb::prepare()` stub wants.
				 * It cannot be one either, and that is the point: `build_where_clause()`
				 * returns fragments already run through `prepare()`, so the escaped user
				 * values are *inside* the clause. Safety comes from there — each condition is
				 * built as `prepare( '%i = %s', $key, $value )` over a column allowlisted by
				 * `get_allowed_where_columns()` — not from this call. `{$order_by}` is
				 * `order_clause()` over a column allowlisted by `sanitize_order_column()`
				 * and a direction collapsed to `ASC`/`DESC`; the table is bound with `%i`.
				 *
				 * @phpstan-ignore argument.type
				 */
				$this->wpdb->prepare( "SELECT * FROM %i {$where} ORDER BY {$order_by} LIMIT %d OFFSET %d", $this->table, $limit, $offset ),
				ARRAY_A
			);
			/**
			 * Cast wpdb result to expected shape.
			 *
			 * @var array<int, array<string, mixed>>
			 */
			return is_array( $results ) ? $results : array();
		}

		$results = $this->wpdb->get_results(
			/**
			 * The query interpolates `{$where}` from `build_where_clause()`, so it is a
			 * runtime string, not the `literal-string` the `wpdb::prepare()` stub wants.
			 * It cannot be one either, and that is the point: `build_where_clause()`
			 * returns fragments already run through `prepare()`, so the escaped user
			 * values are *inside* the clause. Safety comes from there — each condition is
			 * built as `prepare( '%i = %s', $key, $value )` over a column allowlisted by
			 * `get_allowed_where_columns()` — not from this call. `{$order_by}` is
			 * `order_clause()` over a column allowlisted by `sanitize_order_column()`
			 * and a direction collapsed to `ASC`/`DESC`; the table is bound with `%i`.
			 *
			 * @phpstan-ignore argument.type
			 */
			$this->wpdb->prepare( "SELECT * FROM %i {$where} ORDER BY {$order_by}", $this->table ),
			ARRAY_A
		);
		/**
		 * Cast wpdb result to expected shape.
		 *
		 * @var array<int, array<string, mixed>>
		 */
		return is_array( $results ) ? $results : array();
	}

	/**
	 * Count rows
	 *
	 * @param array<string, mixed> $conditions Conditions.
	 * @return int
	 */
	public function count( array $conditions = array() ): int {
		$where = $this->build_where_clause( $conditions );
		/**
		 * Same shape as `findAll()`: `{$where}` is a `build_where_clause()` result,
		 * so it carries already-prepared conditions and cannot be `literal-string`.
		 * The column allowlist inside that helper is what makes it safe; the table
		 * name is bound with `%i`.
		 *
		 * @phpstan-ignore argument.type
		 */
		return (int) $this->wpdb->get_var( $this->wpdb->prepare( "SELECT COUNT(*) FROM %i {$where}", $this->table ) );
	}

	/**
	 * Insert
	 *
	 * @param array<string, mixed> $data Data.
	 * @return int|false Insert ID on success, false on failure
	 */
	public function insert( array $data ) {
		$result = $this->wpdb->insert( $this->table, $data );

		if ( $result ) {
			// Only a miss could be stale, and no lookup caches one: the keys the
			// new row can be found by are cleared, not the whole group (#2343),
			// which without `flush_group` was the whole site cache.
			$this->clear_cache( 'id_' . (int) $this->wpdb->insert_id );
			$this->clear_alternate_keys( $data );
			return $this->wpdb->insert_id;
		}

		$this->log_db_error( 'insert' );
		return false;
	}

	/**
	 * Update
	 *
	 * @param int                  $id Record ID.
	 * @param array<string, mixed> $data Data.
	 * @return int|false Number of rows updated, or false on error
	 */
	public function update( int $id, array $data ) {
		// The row as it was, so a key it WAS found by is cleared even when the
		// update changes that column (a short code renamed, a token rotated).
		$before = $this->row_for_alternate_keys( $id );

		$result = $this->wpdb->update(
			$this->table,
			$data,
			array( 'id' => $id )
		);

		if ( false !== $result ) {
			$this->clear_cache( "id_{$id}" );
			$this->clear_alternate_keys( $before );
			$this->clear_alternate_keys( $data );
		} else {
			$this->log_db_error( 'update', $id );
		}

		return $result;
	}

	/**
	 * Delete
	 *
	 * @param int $id Record ID.
	 * @return int|false Number of rows deleted, or false on error
	 */
	public function delete( int $id ) {
		$before = $this->row_for_alternate_keys( $id );
		$result = $this->wpdb->delete( $this->table, array( 'id' => $id ) );

		if ( $result ) {
			$this->clear_cache( "id_{$id}" );
			$this->clear_alternate_keys( $before );
		} elseif ( false === $result ) {
			$this->log_db_error( 'delete', $id );
		}

		return $result;
	}

	/**
	 * The keys, other than `id_*`, a reader of this cache group stores a row
	 * under: key prefix => the column whose value completes it (#2343).
	 *
	 * Clearing only `id_*` on a write left those copies alive for their whole
	 * expiry with a persistent object cache -- a disabled short URL kept
	 * redirecting, a deleted certificate kept verifying, a saved calendar kept
	 * its old settings. Every class that writes a group returns the same map,
	 * read from the group's Reader, which owns the keys.
	 *
	 * @return array<string, string>
	 */
	protected function alternate_cache_keys(): array {
		return array();
	}

	/**
	 * The columns a row's alternate keys are built from, read before a write;
	 * nothing is read when the group has no alternate key.
	 *
	 * @param int $id Record ID.
	 * @return array<string, mixed>
	 */
	private function row_for_alternate_keys( int $id ): array {
		$columns = array_values( $this->alternate_cache_keys() );
		if ( array() === $columns ) {
			return array();
		}

		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->table, $id ),
			ARRAY_A
		);

		return is_array( $row ) ? $row : array();
	}

	/**
	 * Clear the alternate keys a row's values complete.
	 *
	 * @param array<string, mixed> $row Row, or the data written.
	 * @return void
	 */
	private function clear_alternate_keys( array $row ): void {
		foreach ( $this->alternate_cache_keys() as $prefix => $column ) {
			$value = $row[ $column ] ?? null;
			if ( is_scalar( $value ) && '' !== (string) $value ) {
				$this->clear_cache( $prefix . $value );
			}
		}
	}

	/**
	 * Sanitize ORDER BY column name against an allowlist.
	 *
	 * @param string $column Requested column name.
	 * @return string Sanitized column name (defaults to 'id' if not allowed)
	 */
	protected function sanitize_order_column( string $column ): string {
		$allowed = $this->get_allowed_order_columns();
		return in_array( $column, $allowed, true ) ? $column : 'id';
	}

	/**
	 * The ORDER BY clause for an allowlisted column and a direction.
	 *
	 * Override to add tie-breakers to a column whose values repeat. Both
	 * arguments are already safe: the column passed `sanitize_order_column()`
	 * and the direction is `ASC` or `DESC`.
	 *
	 * @param string $column    Allowlisted column.
	 * @param string $direction `ASC` or `DESC`.
	 * @return string
	 */
	protected function order_clause( string $column, string $direction ): string {
		return "{$column} {$direction}";
	}

	/**
	 * Get allowed ORDER BY columns. Override in child classes to extend.
	 *
	 * @return array<int, string>
	 */
	protected function get_allowed_order_columns(): array {
		return array( 'id', 'created_at', 'updated_at', 'status' );
	}

	/**
	 * Build WHERE clause
	 *
	 * @param array<string, mixed> $conditions Conditions.
	 * @return string
	 */
	protected function build_where_clause( array $conditions ): string {
		if ( empty( $conditions ) ) {
			return '';
		}

		$allowed_columns = $this->get_allowed_where_columns();

		$where_parts = array();
		foreach ( $conditions as $key => $value ) {
			if ( ! empty( $allowed_columns ) && ! in_array( $key, $allowed_columns, true ) ) {
				continue;
			}

			if ( is_array( $value ) ) {
				$placeholders = implode( ',', array_fill( 0, count( $value ), '%s' ) );
				// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders is %s repeated to match count($value).
				$where_parts[] = $this->wpdb->prepare( "%i IN ({$placeholders})", $key, ...$value );
				// phpcs:enable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			} else {
				$where_parts[] = $this->wpdb->prepare( '%i = %s', $key, $value );
			}
		}

		return ! empty( $where_parts ) ? 'WHERE ' . implode( ' AND ', $where_parts ) : '';
	}

	/**
	 * Allow-list of column names accepted by `build_where_clause()`.
	 *
	 * Returning an empty array (the default) accepts any column — child
	 * classes trust callers to construct `$conditions` from internal /
	 * already-sanitized values rather than user input. The `%i` placeholder
	 * in `build_where_clause()` prevents SQL identifier injection regardless.
	 *
	 * Override and return a non-empty list when a child class accepts
	 * `$conditions` derived from external input (REST query args, form
	 * fields, etc.). Audit at v6.6.1: 0 production children override —
	 * all callers in repos construct conditions internally.
	 *
	 * @return array<int, string>
	 */
	protected function get_allowed_where_columns(): array {
		return array();
	}

	/**
	 * Cache methods
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	protected function get_cache( string $key ) {
		return wp_cache_get( $key, $this->cache_group );
	}

	/**
	 * Set cache.
	 *
	 * @param string $key Key.
	 * @param mixed  $value Value.
	 * @return bool
	 */
	protected function set_cache( string $key, $value ): bool {
		return wp_cache_set( $key, $value, $this->cache_group, $this->cache_expiration );
	}

	/**
	 * Clear cache.
	 *
	 * Without a key, only this repository's group is emptied: `wp_cache_flush()`
	 * empties the whole object cache, every other plugin's entries and, on a
	 * multisite with a persistent cache, every site's (#2241). It stays only as
	 * the fallback for a backend that cannot flush one group.
	 *
	 * `wp_cache_supports()` is called without a `function_exists()` guard on
	 * purpose: WordPress defines it since 6.1, below the plugin's floor, and a
	 * guard would make the branch a test takes depend on whether an earlier
	 * test in the process stubbed the function.
	 *
	 * @param string|null $key Key.
	 * @return void
	 */
	protected function clear_cache( ?string $key = null ): void {
		if ( $key ) {
			wp_cache_delete( $key, $this->cache_group );
		} elseif ( wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( $this->cache_group );
		} else {
			wp_cache_flush();
		}
	}

	/**
	 * Start a database transaction, or join the one already open.
	 *
	 * Counted with the static services' transactions on the same connection
	 * (`Core\DatabaseTransaction`, #3030), so a nested call cannot commit an
	 * outer transaction by opening another.
	 *
	 * @since 4.6.10
	 * @return bool
	 */
	public function begin_transaction(): bool {
		return \FreeFormCertificate\Core\DatabaseTransaction::begin( $this->wpdb );
	}

	/**
	 * Commit the current transaction.
	 *
	 * @since 4.6.10
	 * @return bool
	 */
	public function commit(): bool {
		return \FreeFormCertificate\Core\DatabaseTransaction::commit( $this->wpdb );
	}

	/**
	 * Rollback the current transaction.
	 *
	 * @since 4.6.10
	 * @return bool
	 */
	public function rollback(): bool {
		return \FreeFormCertificate\Core\DatabaseTransaction::rollback( $this->wpdb );
	}

	/**
	 * Log database error from $wpdb->last_error.
	 *
	 * @since 4.6.6
	 * @param string   $operation Operation name (insert, update, delete).
	 * @param int|null $id        Record ID if applicable.
	 */
	protected function log_db_error( string $operation, ?int $id = null ): void {
		if ( empty( $this->wpdb->last_error ) ) {
			return;
		}

		if ( class_exists( '\FreeFormCertificate\Core\Utils' ) ) {
			\FreeFormCertificate\Core\Debug::log_form(
				"Database {$operation} failed",
				array(
					'table' => $this->table,
					'id'    => $id,
					'error' => $this->wpdb->last_error,
				)
			);
		}
	}
}
