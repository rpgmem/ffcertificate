<?php
/**
 * User Profile Repository
 *
 * Data access layer for the `ffc_user_profiles` table — the FFC-side
 * extension to `wp_users` that carries the plugin's custom-field
 * payload (display_name override, custom_data blob, etc.).
 *
 * Centralizes the queries that previously lived inline in
 * `UserManager::get_profile()` and `UserCreator::create_user_profile()`
 * (issue #340 cleanup). `UserService` is the higher-level aggregator
 * that merges WP-core user data + this profile row + capability map
 * into a view-model — it can layer on top of this CRUD primitive when
 * its production wire-up lands (tracked in #322).
 *
 * @package FreeFormCertificate\Repositories
 * @since   6.6.2
 */

declare(strict_types=1);

namespace FreeFormCertificate\Repositories;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- The sniff only recognises the global $wpdb->prepare(); this class binds wpdb as a property, so every $this->wpdb->prepare() call reads as unprepared SQL. Table names go through %i and every value through a placeholder; {$user_id} is an int-typed parameter.
/**
 * Database repository for `ffc_user_profiles` rows.
 *
 * The shape below is read off the `CREATE TABLE` in
 * `UserDashboard\UserDashboardActivator::create_user_profiles_table()`:
 * `$wpdb` returns every column as a string, and every column but `id`
 * and `user_id` is declared without `NOT NULL` — a `DEFAULT ''` does
 * not make a column non-nullable — so it is `string|null` (#1060).
 *
 * @phpstan-type UserProfileRow array{id: numeric-string, user_id: numeric-string, display_name: string|null, phone: string|null, department: string|null, organization: string|null, notes: string|null, preferences: string|null, cpf_hash: string|null, rf_hash: string|null, created_at: string|null, updated_at: string|null}
 */
class UserProfileRepository extends AbstractRepository {

	/**
	 * Get table name.
	 *
	 * @return string
	 */
	protected function get_table_name(): string {
		return $this->wpdb->prefix . 'ffc_user_profiles';
	}

	/**
	 * The profiles table's full name, for a caller that probes it before
	 * reading (#3047), as `SubmissionRepository::get_submissions_table()` does.
	 *
	 * @return string
	 */
	public static function get_profiles_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'ffc_user_profiles';
	}

	/**
	 * Cache group for the inherited cache helpers.
	 *
	 * @return string
	 */
	protected function get_cache_group(): string {
		return 'ffc_user_profiles';
	}

	/**
	 * Find a profile row by its WP user id.
	 *
	 * @since 6.6.2
	 * @param int $user_id WordPress user ID.
	 * @return array<string, mixed>|null
	 * @phpstan-return UserProfileRow|null
	 */
	public function findByUserId( int $user_id ): ?array {
		if ( $user_id <= 0 ) {
			return null;
		}
		$row = $this->wpdb->get_row(
			$this->wpdb->prepare( 'SELECT * FROM %i WHERE user_id = %d', $this->table, $user_id ),
			ARRAY_A
		);
		/**
		 * Cast wpdb result to typed shape.
		 *
		 * @var UserProfileRow|null
		 */
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Which accounts the identity index files under one identifier hash.
	 *
	 * THE INDEX, WHICH IS THE ONLY PLACE THIS QUESTION IS CHEAP.
	 *
	 * The record stores answer "whose rows carry this" and the identity
	 * screen already reads them that way. This answers the other half --
	 * which account the index CLAIMS holds it -- which is what lets the
	 * account-search dialog lead with the account that is probably the
	 * answer instead of asking the operator to remember a number (#1397).
	 *
	 * The column is chosen from a closed list rather than interpolated,
	 * because `%i` on a caller-supplied name would still let a typo compose
	 * a statement against a column that does not exist.
	 *
	 * @since 6.28.4
	 * @param string $column `cpf_hash` or `rf_hash`.
	 * @param string $hash   The stored hash.
	 * @return array<int, int> Account ids, in no particular order.
	 */
	public function findUserIdsByHash( string $column, string $hash ): array {
		if ( ! in_array( $column, array( 'cpf_hash', 'rf_hash' ), true ) || '' === $hash ) {
			return array();
		}

		$found = $this->wpdb->get_col(
			$this->wpdb->prepare(
				'SELECT user_id FROM %i WHERE %i = %s AND user_id > 0',
				$this->table,
				$column,
				$hash
			)
		);

		return array_values( array_unique( array_map( 'intval', (array) $found ) ) );
	}

	/**
	 * Whether a profile row exists for the supplied user_id.
	 * Cheaper than `findByUserId()` when the caller only needs the
	 * boolean (no SELECT *).
	 *
	 * @since 6.6.2
	 * @param int $user_id WordPress user ID.
	 * @return bool
	 */
	public function existsForUserId( int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		$id = $this->wpdb->get_var(
			$this->wpdb->prepare( 'SELECT id FROM %i WHERE user_id = %d', $this->table, $user_id )
		);
		// `$id` is a string ("42") in real wpdb when the row exists,
		// or null when missing. Mocks sometimes return 0 / "0" — treat
		// any non-positive integer interpretation as "missing".
		/**
		 * The stub types wpdb::get_var() as non-empty-string; the '' guard also
		 * covers the mocked values the docblock above describes.
		 *
		 * @phpstan-ignore notIdentical.alwaysTrue
		 */
		return null !== $id && '' !== $id && (int) $id > 0;
	}

	/**
	 * Create a profile row for a freshly-promoted WP user. No-op when
	 * a row already exists for the same user_id (race-safe — the call
	 * is idempotent).
	 *
	 * @since 6.6.2
	 * @param int    $user_id      WordPress user ID.
	 * @param string $display_name Initial display_name value.
	 * @return int|false Insert id, or false on failure / when a row
	 *                   already existed.
	 */
	public function createForUser( int $user_id, string $display_name ) {
		if ( $user_id <= 0 ) {
			return false;
		}
		if ( $this->existsForUserId( $user_id ) ) {
			return false;
		}

		$now      = current_time( 'mysql' );
		$inserted = $this->wpdb->insert(
			$this->table,
			array(
				'user_id'      => $user_id,
				'display_name' => $display_name,
				'created_at'   => $now,
				'updated_at'   => $now,
			),
			array( '%d', '%s', '%s', '%s' )
		);

		if ( false === $inserted ) {
			return false;
		}
		$this->clear_cache();
		return (int) $this->wpdb->insert_id;
	}

	/**
	 * Upsert a column slice for the supplied `user_id`. Inserts when
	 * no row exists for the user, otherwise UPDATEs in place. Used by
	 * `UserProfileService::update_profile_table()` to persist dynamic
	 * column sets (which fields land here depends on the field map,
	 * not on a fixed schema view).
	 *
	 * No-op when `$data` is empty.
	 *
	 * Issue #340 centralization.
	 *
	 * @since 6.6.2
	 * @param int                  $user_id WP user id.
	 * @param array<string, mixed> $data    Column => value slice to persist.
	 * @return bool True on a successful write, false on failure / invalid input.
	 */
	public function upsertForUserId( int $user_id, array $data ): bool {
		if ( $user_id <= 0 || empty( $data ) ) {
			return false;
		}

		if ( $this->existsForUserId( $user_id ) ) {
			$affected = $this->wpdb->update( $this->table, $data, array( 'user_id' => $user_id ) );
			if ( false === $affected ) {
				return false;
			}
			$this->clear_cache( "user_{$user_id}" );
			return true;
		}

		$data['user_id'] = $user_id;
		$inserted        = $this->wpdb->insert( $this->table, $data );
		if ( false === $inserted ) {
			return false;
		}
		$this->clear_cache();
		return true;
	}
}
