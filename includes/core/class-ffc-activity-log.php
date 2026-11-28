<?php
/**
 * ActivityLog
 * Tracks important activities for audit and debugging
 *
 * Features:
 * - Multiple log levels (info, warning, error, debug)
 * - Automatic context capture (user, IP, timestamp)
 * - Query helpers for admin dashboard
 * - Automatic table creation on activation
 * - Cleanup of old logs
 * - 8 actively used convenience methods (v3.1.3: added trashed/restored)
 * - LGPD-specific logging methods (v2.10.0)
 * - Optional context encryption (v2.10.0)
 * - Toggle on/off via Settings > General (v3.1.1)
 * - Column caching to avoid repeated DESCRIBE queries (v3.1.2)
 * - Bulk operation support with temporary logging suspension (v3.1.2)
 * - Fixed: Admin settings now properly enforced (v3.1.4)
 * - Batch write buffer with shutdown flush (v4.6.9)
 * - Automatic cleanup via daily cron (v4.6.9)
 * - Stats caching with transient (v4.6.9)
 * - Refactored: query/stats/cleanup moved to ActivityLogQuery (v4.12.2)
 *
 * @package FreeFormCertificate\Core
 * @version 4.12.2 - Split query/stats/cleanup to ActivityLogQuery
 * @version 4.6.9 - Batch writes, auto-cleanup, stats caching
 * @version 3.3.0 - Added strict types and type hints
 * @version 3.2.0 - Migrated to namespace
 * @since 2.9.1
 */

declare(strict_types=1);

namespace FreeFormCertificate\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Activity Log.
 */
class ActivityLog {

	use DatabaseHelperTrait;

	/**
	 * Log levels
	 */
	const LEVEL_INFO    = 'info';
	const LEVEL_WARNING = 'warning';
	const LEVEL_ERROR   = 'error';
	const LEVEL_DEBUG   = 'debug';

	/**
	 * Numeric severity rank for a level (higher = more severe). Used by the
	 * configurable minimum-level filter.
	 *
	 * @param string $level Level string.
	 * @return int
	 */
	private static function level_rank( string $level ): int {
		switch ( $level ) {
			case self::LEVEL_DEBUG:
				return 0;
			case self::LEVEL_WARNING:
				return 2;
			case self::LEVEL_ERROR:
				return 3;
			case self::LEVEL_INFO:
			default:
				return 1;
		}
	}

	/**
	 * Cache for table columns (performance optimization)
	 * Prevents repeated DESCRIBE queries on each log
	 *
	 * @var array<int, string>|null
	 */
	private static $table_columns_cache = null;

	/**
	 * Flag to temporarily disable logging (for bulk operations)
	 *
	 * @var bool
	 */
	private static $logging_disabled = false;

	/**
	 * Write buffer for batch inserts
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private static array $write_buffer = array();

	/**
	 * Whether shutdown hook is registered
	 *
	 * @var bool
	 */
	private static bool $shutdown_registered = false;

	/**
	 * Max entries before auto-flushing buffer
	 */
	private const BUFFER_THRESHOLD = 20;

	/**
	 * Log an activity
	 *
	 * @param string               $action Action performed (e.g., 'submission_created', 'pdf_generated').
	 * @param string               $level Log level (info, warning, error, debug).
	 * @param array<string, mixed> $context Additional context data.
	 * @param int                  $user_id User ID (0 for anonymous/system).
	 * @param int                  $submission_id Submission ID (0 if not related to submission) - v2.10.0.
	 * @return bool Success
	 */
	public static function log( string $action, string $level = self::LEVEL_INFO, array $context = array(), int $user_id = 0, int $submission_id = 0 ): bool {
		// Logging switched off for a bulk operation: nothing to read.
		if ( self::$logging_disabled ) {
			return false;
		}

		if ( ! \FreeFormCertificate\Settings\SettingsReader::activity_log_enabled() ) {
			return false;
		}

		// Validate level.
		$valid_levels = array( self::LEVEL_INFO, self::LEVEL_WARNING, self::LEVEL_ERROR, self::LEVEL_DEBUG );
		if ( ! in_array( $level, $valid_levels, true ) ) {
			$level = self::LEVEL_INFO;
		}

		// What is recorded is decided per item (#2340). An audit item is
		// written whatever the minimum level, so raising the level never
		// hides who saw or deleted data; a secondary item is filtered by it.
		$item = ActivityLogItems::for_action( $action );
		if ( ! ActivityLogItems::is_audit( $item )
			&& self::level_rank( $level ) < self::level_rank( \FreeFormCertificate\Settings\SettingsReader::activity_log_min_level() ) ) {
			return false;
		}
		if ( ! \FreeFormCertificate\Settings\SettingsReader::activity_log_item_enabled( $item ) ) {
			return false;
		}

		// Encrypt context if the payload carries a field we classify as
		// sensitive. This replaces the older action-whitelist gate with a
		// payload-inspection gate backed by SensitiveFieldRegistry, which
		// unifies the static per-site lists with the dynamic is_sensitive=1
		// reregistration fields. A log call with no sensitive data stays
		// unencrypted regardless of action; conversely, any action carrying
		// a sensitive field in its context now gets encrypted automatically.
		//
		// When the context is encrypted, the plaintext column is NULLed so
		// the row stops dual-storing PII alongside its ciphertext. The read
		// path in ActivityLogQuery decrypts back into `context` on demand.
		$context_json_raw  = wp_json_encode( $context );
		$context_json      = $context_json_raw ? $context_json_raw : '';
		$context_encrypted = null;
		$context_for_db    = $context_json;

		if ( class_exists( '\\FreeFormCertificate\\Core\\Encryption' ) && \FreeFormCertificate\Core\Encryption::is_configured() ) {
			if ( SensitiveFieldRegistry::contains_sensitive( $context ) ) {
				$context_encrypted = \FreeFormCertificate\Core\Encryption::encrypt( $context_json );
				if ( null !== $context_encrypted ) {
					// Successful encrypt: drop plaintext to avoid the leak.
					$context_for_db = null;
				}
			}
		}

		// A context left in clear never carries an address (#2340): with no
		// key, or a failed encryption, each address in it is replaced by a
		// keyed fingerprint, which still tells two entries from one address
		// apart and cannot be read back. The row's own address follows the
		// same rule below.
		if ( null === $context_encrypted ) {
			$scrubbed = self::fingerprint_addresses( $context );
			if ( $scrubbed !== $context ) {
				$scrubbed_json  = wp_json_encode( $scrubbed );
				$context_for_db = $scrubbed_json ? $scrubbed_json : '';
			}
		}

		// The client IP is personal data and is never stored in clear (#1574):
		// it goes into `user_ip_encrypted`, and an IP that cannot be encrypted
		// is not stored at all rather than written in plaintext. The legacy
		// `user_ip` column is no longer written; the "Activity Log: Encrypt
		// Client IPs" migration encrypts and clears what older rows hold.
		$client_ip    = \FreeFormCertificate\Core\RequestInput::get_user_ip();
		$ip_encrypted = null;
		if ( '' !== $client_ip && class_exists( '\\FreeFormCertificate\\Core\\Encryption' ) && \FreeFormCertificate\Core\Encryption::is_configured() ) {
			$ip_encrypted = \FreeFormCertificate\Core\Encryption::encrypt( $client_ip );
		}

		// Prepare log entry for buffer.
		$log_data = array(
			'action'            => sanitize_text_field( $action ),
			'level'             => sanitize_key( $level ),
			'context'           => $context_for_db,
			'context_encrypted' => $context_encrypted,
			'user_id'           => absint( $user_id ),
			'user_ip_encrypted' => $ip_encrypted,
			'submission_id'     => absint( $submission_id ),
			'created_at'        => time(),
		);

		// Add to write buffer.
		self::$write_buffer[] = $log_data;

		// Register shutdown hook on first buffered entry.
		if ( ! self::$shutdown_registered ) {
			add_action(
				'shutdown',
				static function (): void {
					self::flush_buffer();
				}
			);
			self::$shutdown_registered = true;
		}

		// Auto-flush when buffer reaches threshold.
		if ( count( self::$write_buffer ) >= self::BUFFER_THRESHOLD ) {
			self::flush_buffer();
		}

		// Debug system logging (immediate, lightweight).
		if ( class_exists( '\\FreeFormCertificate\\Core\\Debug' ) ) {
			\FreeFormCertificate\Core\Debug::log_activity_log(
				$action,
				array(
					'level'         => strtoupper( $level ),
					'user_id'       => $user_id,
					'ip'            => $client_ip,
					'submission_id' => $submission_id,
					'context'       => $context,
				)
			);
		}

		return true;
	}

	/**
	 * A context with every address replaced by a keyed fingerprint.
	 *
	 * @param array<mixed> $context Context, or a value inside it.
	 * @return array<mixed>
	 */
	private static function fingerprint_addresses( array $context ): array {
		foreach ( $context as $key => $value ) {
			if ( is_array( $value ) ) {
				$context[ $key ] = self::fingerprint_addresses( $value );
			} elseif ( is_string( $key ) && in_array( $key, SensitiveFieldRegistry::PAYLOAD_ONLY_KEYS, true ) && is_string( $value ) && '' !== $value ) {
				$context[ $key ] = 'fp:' . substr( \FreeFormCertificate\Core\Encryption::keyed_hash( $value, 'activity_log_ip' ), 0, 16 );
			}
		}
		return $context;
	}

	/**
	 * Flush the write buffer to the database, one INSERT per entry.
	 *
	 * Called automatically on shutdown or when the buffer reaches its
	 * threshold. Each entry is its own INSERT because the columns written
	 * vary per entry (an encrypted address or context is written only when
	 * there is one) and a user id of 0 must reach the foreign key as NULL;
	 * the buffer already spares the request a write per log call.
	 *
	 * @since 4.6.9
	 * @return int Number of rows inserted
	 */
	public static function flush_buffer(): int {
		if ( empty( self::$write_buffer ) ) {
			return 0;
		}

		// Re-check admin setting before flushing — entries may have been.
		// buffered while logging was enabled, then disabled before shutdown.
		if ( ! self::is_enabled() ) {
			self::$write_buffer = array();
			return 0;
		}

		global $wpdb;
		$table_name = $wpdb->prefix . 'ffc_activity_log';

		// Get available columns (cached).
		$columns               = self::get_table_columns_cached( $table_name );
		$has_submission_id     = in_array( 'submission_id', $columns, true );
		$has_context_encrypted = in_array( 'context_encrypted', $columns, true );
		$has_ip_encrypted      = in_array( 'user_ip_encrypted', $columns, true );
		$instants              = self::stores_instants();

		$count              = count( self::$write_buffer );
		$entries            = self::$write_buffer;
		self::$write_buffer = array();

		foreach ( $entries as $entry ) {
			// MigrationForeignKeys (4.9.7) adds an ON DELETE SET NULL FK on
			// `user_id` referencing `wp_users(ID)`. The column is nullable,
			// but the existing code path passes `0` for system events
			// (migrations, cron, shutdown handlers) — and `0` is not a valid
			// wp_users.ID, so the FK rejects the INSERT. Coerce `0` to NULL
			// here so the "no user / anonymous" semantics map to a NULL
			// foreign key value, which the FK accepts. wpdb::insert() drops
			// the format when the value is NULL and writes a literal NULL.
			$user_id_for_db = $entry['user_id'] > 0 ? $entry['user_id'] : null;

			// Until the column holds instants (#2340) an entry is written in
			// the site's wall clock, as the column still expects, read when the
			// buffer is flushed: the same request that logged the entry.
			$created_at = is_int( $entry['created_at'] ) ? $entry['created_at'] : time();
			$row_data   = array(
				'action'     => $entry['action'],
				'level'      => $entry['level'],
				'context'    => $entry['context'],
				'user_id'    => $user_id_for_db,
				'created_at' => $instants ? $created_at : current_time( 'mysql' ),
			);
			$row_format = array( '%s', '%s', '%s', '%d', $instants ? '%d' : '%s' );

			if ( $has_submission_id ) {
				$row_data['submission_id'] = $entry['submission_id'];
				$row_format[]              = '%d';
			}

			if ( $has_context_encrypted ) {
				$row_data['context_encrypted'] = $entry['context_encrypted'] ?? '';
				$row_format[]                  = '%s';
			}

			// Before the schema upgrade has reached this install the column is
			// absent, and the IP is dropped rather than written in clear.
			$ip_ciphertext = $entry['user_ip_encrypted'] ?? null;
			if ( $has_ip_encrypted && is_string( $ip_ciphertext ) && '' !== $ip_ciphertext ) {
				$row_data['user_ip_encrypted'] = $ip_ciphertext;
				$row_format[]                  = '%s';
			}

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Insert into the plugin's own log table inside the batch loop; a write has no cache to read from.
			$wpdb->insert( $table_name, $row_data, $row_format );
		}

		return $count;
	}

	/**
	 * Expected schema version. Bumped whenever this class's CREATE TABLE
	 * statement changes shape (new columns, new indexes, etc.).
	 * Read by maybe_create_table() to decide if dbDelta needs to run on an
	 * existing install.
	 *
	 * 2.1.0 (#1444): `context_encrypted` and `submission_id` join the
	 * statement. Both were written by flush_buffer() and declared by NOTHING
	 * -- no CREATE, no ALTER, anywhere in the tree -- since the gates that
	 * read them arrived in 6.6.4. Bumping this is what reaches an install
	 * that will never be activated again; see maybe_create_table().
	 *
	 * 2.2.0 (#1458): a column on an upgraded install may be `NOT NULL` where
	 * this statement says nothing or says otherwise, and `dbDelta` did not
	 * reconcile it -- measured on production, where `action_type` is `NOT
	 * NULL` with no default and is declared by no statement at all, and
	 * `submission_id` is `NOT NULL` against a `DEFAULT NULL` here. See
	 * {@see self::relax_legacy_not_null()}.
	 *
	 * 2.3.0 (#1458): the three columns nothing writes are dropped where they
	 * are provably empty. See {@see self::drop_dead_legacy_columns()}.
	 *
	 * 2.4.0 (#1574): `user_ip_encrypted` joins the statement. The client IP is
	 * stored there and nowhere else; `user_ip` stays declared only because
	 * rows written before it still hold a plaintext address until the
	 * "Activity Log: Encrypt Client IPs" migration clears it.
	 *
	 * 2.5.0 (#2340): `created_at` stores UTC seconds instead of the site's
	 * wall clock. See {@see ActivityLogInstants}.
	 *
	 * 2.6.0 (#2658): `user_ip` and its index leave the statement, and the
	 * column is dropped where no row still holds an address in it -- the
	 * same evidence gate as the other dead columns.
	 */
	public const SCHEMA_REVISION = '2.6.0';

	/**
	 * First revision whose `created_at` stores instants (#2340).
	 */
	public const INSTANTS_REVISION = '2.5.0';

	/**
	 * Whether `created_at` stores instants, as far as this request knows.
	 *
	 * @var bool|null
	 */
	private static $stores_instants = null;

	/**
	 * Option holding the revision last applied (#2430). Listed in
	 * `uninstall.php`.
	 */
	public const SCHEMA_REVISION_OPTION = 'ffc_activity_log_db_version';

	/**
	 * Create activity log table
	 * Called during plugin activation and from maybe_create_table() on
	 * in-place upgrades.
	 *
	 * 6.6.6: removed the early-return on `table_exists()`. The old guard
	 * meant installs whose table was created in a pre-`action` schema
	 * (pre-4.6.x) never got dbDelta'd to add the `action` column, and
	 * every PreflightStatsService query hit `Unknown column 'action'`.
	 * dbDelta is idempotent — letting it run on every call lets it heal
	 * legacy schemas without breaking fresh installs.
	 *
	 * 2.5.0 (#2340): the creation times are converted to instants FIRST, and
	 * while they are not -- another request holds the lock, or this is a
	 * front-end request -- `dbDelta` does not run: given the BIGINT column
	 * this statement declares, it would `ALTER` the DATETIME in place, which
	 * the server converts to a number like `20261106103000`.
	 *
	 * @return bool Whether the schema is complete, the creation times included.
	 */
	public static function create_table(): bool {
		global $wpdb;
		// A revision past the conversion needs no reading of the column.
		$instants              = self::stores_instants() || ActivityLogInstants::migrate();
		self::$stores_instants = $instants;
		$table_name            = $wpdb->prefix . 'ffc_activity_log';
		$charset_collate       = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            action varchar(100) NOT NULL,
            level varchar(20) NOT NULL DEFAULT 'info',
            context longtext,
            context_encrypted longtext,
            user_id bigint(20) unsigned DEFAULT NULL,
            submission_id bigint(20) unsigned DEFAULT NULL,
            user_ip_encrypted text,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            KEY action (action),
            KEY level (level),
            KEY user_id (user_id),
            KEY submission_id (submission_id),
            KEY created_at (created_at)
        ) {$charset_collate};";

		if ( $instants ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			dbDelta( $sql );
		}

		// BOTH AFTER `dbDelta`, because they are the half `dbDelta` demonstrably
		// does not do -- it never drops a column, and it did not reconcile the
		// nullability. Dropping FIRST so the relax skips a column that has just
		// left: an absent column is already its no-op.
		self::drop_dead_legacy_columns();
		self::relax_legacy_not_null();

		return $instants;
	}

	/**
	 * Whether `created_at` stores UTC seconds (#2340).
	 *
	 * Known for certain once this request healed the table; otherwise read
	 * from the revision the healing last recorded, which it records only
	 * once the column is converted.
	 *
	 * @return bool
	 */
	public static function stores_instants(): bool {
		if ( null === self::$stores_instants ) {
			$stored                = get_option( self::SCHEMA_REVISION_OPTION, '' );
			self::$stores_instants = is_string( $stored ) && '' !== $stored && version_compare( $stored, self::INSTANTS_REVISION, '>=' );
		}
		return self::$stores_instants;
	}

	/**
	 * Forget what this request knows of the column, for tests.
	 *
	 * @return void
	 */
	public static function reset_instants_cache(): void {
		self::$stores_instants = null;
	}

	/**
	 * Columns no code writes, dropped only where they are provably empty.
	 *
	 * @var array<int, string>
	 */
	private const LEGACY_DEAD = array( 'action_type', 'action_details', 'user_agent', 'user_ip' );

	/**
	 * Drop the dead legacy columns, and refuse on any install that uses them.
	 *
	 * MEASURED BEFORE IT WAS WRITTEN, ON BOTH HALVES (#1458).
	 *
	 * *Nobody reads them*: `action_type` and `action_details` have zero
	 * occurrences anywhere under `includes/`, and every `user_agent` hit in the
	 * tree belongs to another table -- the appointments and rate-limit ones.
	 *
	 * *They hold nothing*: on the production install, 14,062 rows and not one
	 * carrying a value in any of the three. The row total is what makes that a
	 * measurement rather than an absence -- zero non-empty values over zero
	 * rows would say nothing.
	 *
	 * THE COUNT IS IN THE CODE BECAUSE ONE INSTALL IS NOT EVERY INSTALL.
	 *
	 * That reading is one database, and this plugin runs on others. So the
	 * evidence does not become a memory of the pull request that carried it:
	 * every column is counted here, immediately before it would be dropped,
	 * and a single row carrying a value calls the whole thing off for that
	 * column. On an install where `action_details` holds audit history this
	 * drops nothing and leaves the columns as they are -- relaxed and inert
	 * after {@see self::relax_legacy_not_null()} -- which is the only
	 * acceptable outcome for an LGPD trail that cannot be restored.
	 *
	 * `user_ip` joined in 2.6.0 (#2658): nothing has written it since #1574,
	 * and a row still holding an address is exactly what the count refuses
	 * on, so the column waits for the "Activity Log: Encrypt Client IPs"
	 * migration and goes at the next schema revision after it. Dropping it
	 * drops its index with it.
	 *
	 * `submission_id` is deliberately NOT here. It is a live column the
	 * statement declares and the queries read; its `NOT NULL` is the relax's
	 * to fix, not this method's.
	 *
	 * @return void
	 */
	private static function drop_dead_legacy_columns(): void {
		global $wpdb;

		$table = $wpdb->prefix . 'ffc_activity_log';

		foreach ( self::LEGACY_DEAD as $column ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- One read of the plugin's own log table on a version bump; `prepare()` with `%i` is exactly what is being used, and a schema reading must not be served from a cache written before the schema changed.
			$found = $wpdb->get_row( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, $column ), ARRAY_A );

			// Absent is the ordinary case: no `CREATE` in this plugin declares
			// any of the three, so a fresh install has never had them.
			if ( ! is_array( $found ) ) {
				continue;
			}

			// `<> ''` BESIDE `IS NOT NULL`, because a legacy column is `NOT
			// NULL` without a default and its rows therefore hold the empty
			// string rather than NULL -- counting nulls alone would report
			// every one of those 14,062 rows as carrying a value.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- As above; the count is the evidence gate and must read the table, never a cache.
			$in_use = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE %i IS NOT NULL AND %i <> %s', $table, $column, $column, '' ) );

			if ( $in_use > 0 ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared -- A schema change on the plugin's own log table is the whole point of this method; there is no cache to read a write from, and the identifiers go through `%i`.
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN %i', $table, $column ) );

			// The names cache is keyed on nothing and memoised for the request,
			// so a column that just left would still be reported as present.
			self::clear_column_cache();
		}
	}

	/**
	 * Columns that must accept NULL, and did not on an upgraded install.
	 *
	 * `submission_id` is declared `DEFAULT NULL` by the statement above and
	 * `action_type` is declared by no statement in this plugin at all -- it is
	 * a leftover from a pre-6.6.4 schema, which `dbDelta` can never drop and
	 * never touches.
	 *
	 * @var array<int, string>
	 */
	private const LEGACY_NULLABLE = array( 'action_type', 'submission_id' );

	/**
	 * Let the legacy columns accept NULL, where the server says they do not.
	 *
	 * WHY THIS IS NOT SOMETHING `dbDelta` DOES.
	 *
	 * Measured on the production install (#1458): `action_type varchar(50)
	 * NOT NULL` with **no default**, declared by no statement in this plugin,
	 * and `submission_id bigint NOT NULL` against the `DEFAULT NULL` the
	 * statement above declares -- with `ffc_activity_log_db_version` reading
	 * current, so the healing had run and left both as they were.
	 *
	 * Nothing is broken there TODAY, and only because that host's `sql_mode`
	 * carries no `STRICT_TRANS_TABLES`: `action_type` silently takes `''` on
	 * every insert. Under a strict mode -- which the CI runner's MariaDB
	 * already uses, so CI is stricter than production -- every activity-log
	 * write would fail with `Field 'action_type' doesn't have a default
	 * value`, and the audit trail would stop recording. A fresh install can
	 * never reproduce it, because the column is not in any `CREATE`.
	 *
	 * IT RELAXES, IT NEVER DROPS. Dropping `action_type`, `action_details` and
	 * `user_agent` is what #1458 proposes and is NOT done here: no consumer
	 * reads them (measured -- zero occurrences of the first two anywhere under
	 * `includes/`, and every `user_agent` hit belongs to another table), but
	 * "nobody reads it" is not "it is empty", and on a pre-6.6.4 install
	 * `action_details` may hold audit history. Destroying an LGPD trail needs
	 * a count from a real install first -- the `cpf_rf_encrypted` shape.
	 *
	 * IDEMPOTENT BY READING THE SERVER, not by a flag. A column already
	 * nullable, or absent, is skipped, so this costs one `SHOW COLUMNS` per
	 * column on an install that has nothing to fix and can be re-run for free.
	 * That is also what makes it honest on a fresh install, where neither
	 * column has the legacy shape.
	 *
	 * @return void
	 */
	private static function relax_legacy_not_null(): void {
		global $wpdb;

		$table = $wpdb->prefix . 'ffc_activity_log';

		foreach ( self::LEGACY_NULLABLE as $column ) {
			// `SHOW COLUMNS` RATHER THAN `get_table_columns_cached()`, which
			// answers NAMES only (`get_col( 'DESCRIBE …', 0 )`). What decides
			// this is nullability and the stored type, and neither is in that
			// answer -- so reusing it would mean reading the wrong thing for
			// the convenience of a cache this path does not need: it runs on
			// a version bump, not per request.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- One read of the plugin's own log table on a version bump; `prepare()` with `%i` is exactly what is being used, and a schema reading must not be served from a cache written before the schema changed.
			$found = $wpdb->get_row( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, $column ), ARRAY_A );

			// `ArrayValue::string()` RATHER THAN A CAST, because a row value is
			// `mixed` and level 9 refuses to cast it -- which is what the row
			// shapes gate reported on the first push of this method. It is the
			// idiom `ActivityLogQuery` already uses one file over, so the
			// narrowing is in one place rather than re-derived per call site.
			if ( ! is_array( $found ) || 'NO' !== ArrayValue::string( $found, 'Null' ) ) {
				continue;
			}

			$type = ArrayValue::string( $found, 'Type' );

			// THE TYPE IS THE SERVER'S ANSWER AND IT IS STILL VALIDATED.
			//
			// It cannot be a placeholder -- a column type is not a value, and
			// `%i` quotes identifiers, not type expressions -- so it is
			// interpolated, and the only safe way to interpolate is to refuse
			// anything that is not the shape a type has. A column whose type
			// this cannot recognise is left exactly as it is: the strict-mode
			// hazard is worth fixing, and not at the price of composing SQL
			// out of a string this code did not check.
			if ( 1 !== preg_match( '/^[a-z]+(\(\d+(,\d+)?\))?( unsigned)?( zerofill)?$/', $type ) ) {
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- A schema change on the plugin's own log table is the whole point of this method; there is no cache to read a write from; `$type` is matched against the pattern above and the identifiers go through `%i`.
			$wpdb->query( $wpdb->prepare( "ALTER TABLE %i MODIFY COLUMN %i {$type} NULL DEFAULT NULL", $table, $column ) );
		}
	}

	/**
	 * Run create_table() once when the stored db version is older than the
	 * code's expected version. Mirrors RateLimitActivator::maybe_create_tables()
	 * — covers in-place plugin upgrades that don't fire register_activation_hook.
	 */
	public static function maybe_create_table(): void {
		$stored = get_option( self::SCHEMA_REVISION_OPTION, '' );
		if ( self::SCHEMA_REVISION === $stored ) {
			return;
		}
		if ( self::create_table() ) {
			update_option( self::SCHEMA_REVISION_OPTION, self::SCHEMA_REVISION );
		}
	}

	/**
	 * Log submission created
	 *
	 * @param int                  $submission_id Submission ID.
	 * @param array<string, mixed> $data Additional data (form_id, encrypted status, etc).
	 * @return bool Success
	 */
	public static function log_submission_created( int $submission_id, array $data = array() ): bool {
		return self::log(
			'submission_created',
			self::LEVEL_INFO,
			$data,
			get_current_user_id(),
			$submission_id
		);
	}

	/**
	 * Log submission updated
	 *
	 * @param int $submission_id Submission ID.
	 * @param int $admin_user_id Admin User ID.
	 */
	public static function log_submission_updated( int $submission_id, int $admin_user_id ): bool {
		return self::log(
			'submission_updated',
			self::LEVEL_INFO,
			array(
				'submission_id' => $submission_id,
			),
			$admin_user_id
		);
	}

	/**
	 * Log submission deleted
	 *
	 * @param int $submission_id Submission ID.
	 * @param int $admin_user_id Admin User ID.
	 */
	public static function log_submission_deleted( int $submission_id, int $admin_user_id = 0 ): bool {
		return self::log(
			'submission_deleted',
			self::LEVEL_WARNING,
			array(
				'submission_id' => $submission_id,
			),
			$admin_user_id
		);
	}

	/**
	 * The context of a submission's lifecycle entry.
	 *
	 * The module that issued the submission adds what it knows through
	 * `ffc_submission_log_context`, such as that a terminal issued it (#2973).
	 *
	 * @param int $submission_id Submission ID.
	 * @return array<string, mixed>
	 */
	private static function submission_context( int $submission_id ): array {
		$context  = array( 'submission_id' => $submission_id );
		$filtered = apply_filters( 'ffc_submission_log_context', $context, $submission_id );
		return is_array( $filtered ) ? $filtered + $context : $context;
	}

	/**
	 * Log submission trashed
	 *
	 * @param int $submission_id Submission ID.
	 * @return bool Success
	 */
	public static function log_submission_trashed( int $submission_id ): bool {
		return self::log(
			'submission_trashed',
			self::LEVEL_INFO,
			self::submission_context( $submission_id ),
			get_current_user_id(),
			$submission_id
		);
	}

	/**
	 * Log submission restored
	 *
	 * @param int $submission_id Submission ID.
	 * @return bool Success
	 */
	public static function log_submission_restored( int $submission_id ): bool {
		return self::log(
			'submission_restored',
			self::LEVEL_INFO,
			self::submission_context( $submission_id ),
			get_current_user_id(),
			$submission_id
		);
	}

	/**
	 * Log data access (LGPD audit trail)
	 *
	 * @param int                  $submission_id Submission ID.
	 * @param array<string, mixed> $context Access context (method, IP, etc).
	 * @return bool Success
	 */
	public static function log_data_accessed( int $submission_id, array $context = array() ): bool {
		return self::log(
			'data_accessed',
			self::LEVEL_INFO,
			$context,
			get_current_user_id(),
			$submission_id
		);
	}

	/**
	 * Log access denied
	 *
	 * The refused address is the row's own, kept encrypted like every
	 * other row's; the context carries the reason only. It carried the
	 * address in clear too until #2109.
	 *
	 * @param string $reason Reason.
	 */
	public static function log_access_denied( string $reason ): bool {
		return self::log(
			'access_denied',
			self::LEVEL_WARNING,
			array(
				'reason' => $reason,
			)
		);
	}

	/**
	 * Log settings changed
	 *
	 * @param string $setting_key Setting key.
	 * @param int    $admin_user_id Admin User ID.
	 */
	public static function log_settings_changed( string $setting_key, int $admin_user_id ): bool {
		return self::log(
			'settings_changed',
			self::LEVEL_INFO,
			array(
				'setting' => $setting_key,
			),
			$admin_user_id
		);
	}

	/**
	 * Log password changed
	 *
	 * @since 4.9.9
	 * @param int $user_id User who changed their password.
	 * @return bool
	 */
	public static function log_password_changed( int $user_id ): bool {
		return self::log( 'password_changed', self::LEVEL_INFO, array(), $user_id );
	}

	/**
	 * Log user profile updated
	 *
	 * @since 4.9.9
	 * @param int                $user_id  User whose profile was updated.
	 * @param array<int, string> $fields   Fields that were changed.
	 * @param int                $actor_id Who made the edit when it is not that
	 *                                     user, as under view-as (#2690); the row
	 *                                     then names the actor and the context the
	 *                                     account edited. 0 when the user edited
	 *                                     their own profile.
	 * @return bool
	 */
	public static function log_profile_updated( int $user_id, array $fields = array(), int $actor_id = 0 ): bool {
		$context = array(
			'fields' => $fields,
		);
		if ( $actor_id > 0 && $actor_id !== $user_id ) {
			$context['target_user_id'] = $user_id;
			$user_id                   = $actor_id;
		}

		return self::log( 'profile_updated', self::LEVEL_INFO, $context, $user_id );
	}

	/**
	 * Log capabilities granted to a user
	 *
	 * @since 4.9.9
	 * @param int                $user_id      Target user.
	 * @param string             $context      Context: 'certificate', 'appointment', 'audience'.
	 * @param array<int, string> $capabilities Capabilities granted.
	 * @return bool
	 */
	public static function log_capabilities_granted( int $user_id, string $context, array $capabilities = array() ): bool {
		return self::log(
			'capabilities_granted',
			self::LEVEL_INFO,
			array(
				'context'        => $context,
				'capabilities'   => $capabilities,
				// The account that received them; the row's user is who
				// granted them, or 0 for a grant no one made by hand (#2340).
				'target_user_id' => $user_id,
			),
			get_current_user_id() > 0 ? get_current_user_id() : 0,
			0
		);
	}

	/**
	 * Log privacy request created
	 *
	 * @since 4.9.9
	 * @param int    $user_id User who requested.
	 * @param string $type    Request type (export_personal_data | remove_personal_data).
	 * @return bool
	 */
	public static function log_privacy_request( int $user_id, string $type ): bool {
		return self::log(
			'privacy_request_created',
			self::LEVEL_INFO,
			array(
				'type' => $type,
			),
			$user_id
		);
	}

	/**
	 * Get table columns with caching (public since v4.12.2 for ActivityLogQuery)
	 *
	 * @param string $table_name Table name.
	 * @return array<int, string> Column names
	 */
	public static function get_table_columns_cached( string $table_name ): array {
		global $wpdb;

		// Return cached value if available.
		if ( null !== self::$table_columns_cache ) {
			return self::$table_columns_cache;
		}

		// Query columns and cache result.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- DESCRIBE of the plugin's own log table; the result is memoised in a static for the rest of the request, which is the caching the sniff is asking for.
		self::$table_columns_cache = $wpdb->get_col( $wpdb->prepare( 'DESCRIBE %i', $table_name ), 0 );

		return self::$table_columns_cache;
	}

	/**
	 * Temporarily disable logging (for bulk operations)
	 * Improves performance when performing many operations
	 *
	 * @return void
	 */
	public static function disable_logging(): void {
		self::$logging_disabled = true;
	}

	/**
	 * Re-enable logging after bulk operations
	 *
	 * @return void
	 */
	public static function enable_logging(): void {
		self::$logging_disabled = false;
	}

	/**
	 * Clear column cache (call after table structure changes)
	 *
	 * @return void
	 */
	public static function clear_column_cache() {
		self::$table_columns_cache = null;
	}

	/**
	 * Check if Activity Log is enabled in admin settings
	 * Use this method to check before performing logging operations
	 *
	 * @return bool True if enabled, false otherwise
	 */
	public static function is_enabled(): bool {
		return \FreeFormCertificate\Settings\SettingsReader::activity_log_enabled();
	}
}
