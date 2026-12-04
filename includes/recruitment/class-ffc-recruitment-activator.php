<?php
/**
 * Recruitment Activator
 *
 * Creates database tables for the Recruitment module — Brazilian public-tender
 * ("concurso público") candidate queue management.
 *
 * Six tables, all prefixed `{$wpdb->prefix}ffc_recruitment_`:
 *
 * - ffc_recruitment_adjutancy           Reusable subject/role definitions (subjects).
 * - ffc_recruitment_notice              The edital lifecycle (draft → preliminary → active → closed).
 * - ffc_recruitment_notice_adjutancy    N:N — which adjutancies belong to which notice.
 * - ffc_recruitment_candidate           Standalone candidate list (linked to wp_users on promotion).
 * - ffc_recruitment_classification      Candidate standing per (adjutancy, notice, list_type).
 * - ffc_recruitment_call                Append-only convocation events (with cancellation columns).
 *
 * All tables use ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 — InnoDB is required for
 * the atomic transactional CSV import (preserves the previous list on validation
 * failure via ROLLBACK), and utf8mb4 ensures full Unicode coverage on free-form
 * fields (accented names, emoji in notes).
 *
 * No DB-level FOREIGN KEY constraints are declared. Two distinct axes:
 * (1) intra-module relationships (candidate ↔ notice ↔ classification) are
 * enforced at the repository/state-machine layer, not by DB FKs; (2) the
 * `user_id → wp_users` link is intentionally absent because a candidate is not
 * a WordPress user until promotion. This is a deliberate module choice, not the
 * plugin-wide rule: the core user-owned tables DO carry a `user_id → wp_users`
 * FK as a user-deletion safety net (see MigrationForeignKeys), because dbDelta
 * cannot emit FKs and those rows must not outlive the deleted user.
 *
 * Every timestamp column is a Category A instant: unix UTC seconds written
 * by `time()` and rendered in the site timezone by `DateFormatter`. The
 * housekeeping columns were site-local DATETIMEs until #2679, which V13 of
 * {@see self::maybe_migrate()} converts.
 *
 * @package FreeFormCertificate\Recruitment
 * @since   6.0.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Recruitment;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Schema and data statements against the plugin's own ffc_* tables during activation/migration. WordPress exposes no API for them, and there is nothing to cache on this path.
/**
 * Plugin activation tasks for the Recruitment module.
 *
 * Public entry-point: {@see self::create_tables()} — invoked from the main
 * plugin Activator on activation. Idempotent: each table is gated by an
 * existence check before issuing CREATE TABLE.
 */
class RecruitmentActivator {

	use \FreeFormCertificate\Core\DatabaseHelperTrait;

	/**
	 * Revision of the tables {@see self::create_tables()} creates (#2430).
	 * Bump it in the PR that adds or changes a table, so an install on the
	 * same `FFC_VERSION` (the testes site, between releases) runs the chain
	 * too. `SchemaRevisionRegisterTest` fails a schema change that does not.
	 * The numbered steps of {@see self::maybe_migrate()} keep their own
	 * counter.
	 *
	 * @var string
	 */
	public const SCHEMA_REVISION = '6';

	/**
	 * Option holding the revision last applied. Listed in `uninstall.php`.
	 *
	 * @var string
	 */
	public const SCHEMA_REVISION_OPTION = 'ffc_recruitment_tables_version';

	/**
	 * Create all Recruitment-related tables.
	 *
	 * Called from \FreeFormCertificate\Activator::activate() during plugin
	 * activation. Each individual create method is idempotent (skips when the
	 * table already exists), so this method is safe to call repeatedly across
	 * activation cycles.
	 *
	 * @return void
	 */
	/**
	 * Revision gate: the chain below only needs to run once per
	 * {@see self::SCHEMA_REVISION} (#1231, #2430).
	 *
	 * Without it, `RecruitmentActivator::create_tables()` probed the schema on
	 * EVERY request -- anonymous frontend included -- because `table_exists()`
	 * is an uncached `SHOW TABLES LIKE` and every `add_column_if_missing()`
	 * fires a `SHOW COLUMNS` before deciding to do nothing. Summed across the
	 * `Loader`'s four chains, that was 48 DDL queries per page on an install
	 * with nothing to migrate.
	 *
	 * **The gate is a revision, and NOT a one-shot marker, on purpose.**
	 * These calls exist because an in-place plugin update (wp-admin's "Update"
	 * button) does NOT fire `register_activation_hook` -- the property to
	 * preserve is "the schema heals itself after an update", not "it runs on
	 * every request". The PR that changes a table bumps the revision, and the
	 * chain runs once on the first request after it, between releases too,
	 * which `FFC_VERSION` never did on `develop`. With a one-shot boolean, a
	 * column introduced later would never reach whoever already had the
	 * marker stored.
	 *
	 * The option is written **after** the body, so a failure partway through
	 * does not lock the chain at a version it never finished applying.
	 */
	public static function create_tables(): void {
		// Revision gate (#1231, #2430) -- see the note just above the signature.
		if ( get_option( self::SCHEMA_REVISION_OPTION, '' ) === self::SCHEMA_REVISION ) {
			return;
		}

		self::create_adjutancy_table();
		self::create_notice_table();
		self::create_notice_adjutancy_table();
		self::create_candidate_table();
		self::create_classification_table();
		self::create_call_table();
		self::create_reason_table();
		self::create_import_jobs_table();
		self::create_import_staging_table();

		// The operator's unlink decision (#2694), on tables created before it.
		global $wpdb;
		$candidates = $wpdb->prefix . 'ffc_recruitment_candidate';
		self::add_column_if_missing( $candidates, 'account_unlinked', 'TINYINT(1) UNSIGNED NOT NULL DEFAULT 0', 'user_id' );
		// Each call's e-mail delivery (#2694).
		$calls = $wpdb->prefix . 'ffc_recruitment_call';
		self::add_column_if_missing( $calls, 'email_status', "VARCHAR(16) NOT NULL DEFAULT ''", 'notes' );
		self::add_column_if_missing( $calls, 'email_sent_at', 'BIGINT(20) UNSIGNED DEFAULT NULL', 'email_status' );
		if ( ! self::column_exists( $candidates, 'account_unlinked' ) || ! self::column_exists( $calls, 'email_sent_at' ) ) {
			return; // The next request tries again.
		}

		update_option( self::SCHEMA_REVISION_OPTION, self::SCHEMA_REVISION );
	}

	/**
	 * Run idempotent post-create migrations.
	 *
	 * Tracked via the `ffc_recruitment_schema_version` option so each
	 * migration step runs exactly once across activation cycles. Hooked
	 * from {@see RecruitmentLoader::init()} on `plugins_loaded` so it
	 * applies even when the plugin was upgraded in place (no fresh
	 * `register_activation_hook` callback firing).
	 *
	 * Steps:
	 *
	 * - v2 (6.1.0): rename status enum value `active` → `definitive` on
	 *   `ffc_recruitment_notice`. v2 originally targeted `final` — that
	 *   intermediate name has been retired in favor of `definitive`
	 *   (which lines up with `classification.list_type='definitive'`).
	 *   Installs that already ran v2 with the old target value get
	 *   migrated by v3 below.
	 * - v3 (6.1.0): rename status enum value `final` → `definitive` for
	 *   the cohort of installs that ran the original v2 (which produced
	 *   `final`). Idempotent: skipped on installs that never had `final`
	 *   in the enum because they're already on the v3-canonical state.
	 *
	 * @return void
	 */
	public static function maybe_migrate(): void {
		$option_key = 'ffc_recruitment_schema_version';
		// `get_option()` is mixed and `(int) array()` is 1. No step below
		// gates on `< 1`, so nothing behaves differently today — this is
		// the unchecked cast made honest, not a fix (#1060).
		$stored  = get_option( $option_key, 0 );
		$current = is_numeric( $stored ) ? (int) $stored : 0;

		if ( $current < 2 ) {
			self::migrate_status_active_to_definitive();
			update_option( $option_key, 2 );
		}

		if ( $current < 3 ) {
			self::migrate_status_final_to_definitive();
			update_option( $option_key, 3 );
		}

		if ( $current < 4 ) {
			self::migrate_add_adjutancy_color();
			update_option( $option_key, 4 );
		}

		if ( $current < 5 ) {
			self::migrate_add_classification_preview_columns();
			self::create_reason_table();
			update_option( $option_key, 5 );
		}

		if ( $current < 6 ) {
			self::migrate_add_classification_csv_extension_columns();
			update_option( $option_key, 6 );
		}

		if ( $current < 7 ) {
			self::migrate_called_at_to_unix();
			update_option( $option_key, 7 );
		}

		if ( $current < 8 ) {
			self::migrate_add_withdrew_status();
			update_option( $option_key, 8 );
		}

		if ( $current < 9 ) {
			self::migrate_list_type_enum_to_varchar();
			update_option( $option_key, 9 );
		}

		if ( $current < 10 ) {
			self::create_import_jobs_table();
			self::create_import_staging_table();
			update_option( $option_key, 10 );
		}

		if ( $current < 11 ) {
			self::migrate_recreate_staging_table_plaintext();
			update_option( $option_key, 11 );
		}

		if ( $current < 12 ) {
			self::migrate_add_classification_pcd_hash();
			update_option( $option_key, 12 );
		}

		// The counter moves only once every column is BIGINT, so a step that
		// did not finish runs again on the next request.
		if ( $current < 13 && self::migrate_timestamps_to_unix() ) {
			update_option( $option_key, 13 );
		}
	}

	/**
	 * V13 -- every timestamp column of the module becomes a Category A
	 * instant (#2679).
	 *
	 * They were site-local DATETIMEs written with `current_time( 'mysql' )`.
	 * The list tables and the candidate edit page show them, and the edit page
	 * parsed them as UTC, showing them shifted by the site's offset. The shared
	 * helper reads each row in `wp_timezone()`, which is how it was written,
	 * and recreates the indexes that name a converted column. `opened_at` and
	 * `closed_at` go with them so the module keeps one convention.
	 *
	 * @return bool Whether every column is now BIGINT (a table that does not exist yet counts as done).
	 */
	private static function migrate_timestamps_to_unix(): bool {
		global $wpdb;
		$p = $wpdb->prefix . 'ffc_recruitment_';

		// Table => column => array( nullable, index to recreate => spec ).
		$plan = array(
			'adjutancy'      => array(
				'created_at' => array( false, array() ),
				'updated_at' => array( false, array() ),
			),
			'notice'         => array(
				'opened_at'  => array( true, array() ),
				'closed_at'  => array( true, array() ),
				'created_at' => array( false, array( 'idx_created' => '(created_at)' ) ),
				'updated_at' => array( false, array() ),
			),
			'candidate'      => array(
				'created_at' => array( false, array( 'idx_created' => '(created_at)' ) ),
				'updated_at' => array( false, array() ),
			),
			'classification' => array(
				'created_at' => array( false, array() ),
				'updated_at' => array( false, array() ),
			),
			'call'           => array(
				'created_at' => array( false, array() ),
				'updated_at' => array( false, array() ),
			),
			'reason'         => array(
				'created_at' => array( false, array() ),
				'updated_at' => array( false, array() ),
			),
			'import_jobs'    => array(
				'created_at' => array( false, array( 'idx_cleanup' => '(created_at)' ) ),
				'updated_at' => array( false, array() ),
			),
		);

		self::add_missing_instants();

		$done = true;
		foreach ( $plan as $suffix => $columns ) {
			$table = $p . $suffix;
			if ( ! self::table_exists( $table ) ) {
				continue;
			}
			foreach ( $columns as $column => $spec ) {
				list( $nullable, $indexes ) = $spec;
				// The import-jobs table is keyed by job_id (#2763).
				self::migrate_datetime_column_to_unix( $table, $column, $nullable, array_keys( $indexes ), $indexes, 'import_jobs' === $suffix ? 'job_id' : 'id' );
				$type = strtolower( (string) self::column_type( $table, $column ) );
				if ( 0 !== strpos( $type, 'bigint' ) ) {
					$done = false;
				}
			}
		}
		return $done;
	}

	/**
	 * Adds the instants a table created before them never had (#3147).
	 *
	 * The conversion above leaves a missing column alone, so without this the
	 * V13 step never completes and runs again on every request. Each column is
	 * added as its CREATE TABLE declares it, and only where it is missing; the
	 * names stay literal so the schema guards can compare them with the CREATE.
	 *
	 * @return void
	 */
	private static function add_missing_instants(): void {
		global $wpdb;
		$required = 'BIGINT(20) UNSIGNED NOT NULL DEFAULT 0';
		$optional = 'BIGINT(20) UNSIGNED DEFAULT NULL';

		$adjutancy = $wpdb->prefix . 'ffc_recruitment_adjutancy';
		if ( self::table_exists( $adjutancy ) ) {
			self::add_column_if_missing( $adjutancy, 'created_at', $required );
			self::add_column_if_missing( $adjutancy, 'updated_at', $required );
		}

		$notice = $wpdb->prefix . 'ffc_recruitment_notice';
		if ( self::table_exists( $notice ) ) {
			self::add_column_if_missing( $notice, 'opened_at', $optional );
			self::add_column_if_missing( $notice, 'closed_at', $optional );
			self::add_column_if_missing( $notice, 'created_at', $required );
			self::add_column_if_missing( $notice, 'updated_at', $required );
			self::add_index_if_missing( $notice, 'idx_created', '(created_at)' );
		}

		$candidate = $wpdb->prefix . 'ffc_recruitment_candidate';
		if ( self::table_exists( $candidate ) ) {
			self::add_column_if_missing( $candidate, 'created_at', $required );
			self::add_column_if_missing( $candidate, 'updated_at', $required );
			self::add_index_if_missing( $candidate, 'idx_created', '(created_at)' );
		}

		$classification = $wpdb->prefix . 'ffc_recruitment_classification';
		if ( self::table_exists( $classification ) ) {
			self::add_column_if_missing( $classification, 'created_at', $required );
			self::add_column_if_missing( $classification, 'updated_at', $required );
		}

		$call = $wpdb->prefix . 'ffc_recruitment_call';
		if ( self::table_exists( $call ) ) {
			self::add_column_if_missing( $call, 'created_at', $required );
			self::add_column_if_missing( $call, 'updated_at', $required );
		}

		$reason = $wpdb->prefix . 'ffc_recruitment_reason';
		if ( self::table_exists( $reason ) ) {
			self::add_column_if_missing( $reason, 'created_at', $required );
			self::add_column_if_missing( $reason, 'updated_at', $required );
		}

		$jobs = $wpdb->prefix . 'ffc_recruitment_import_jobs';
		if ( self::table_exists( $jobs ) ) {
			self::add_column_if_missing( $jobs, 'created_at', $required );
			self::add_column_if_missing( $jobs, 'updated_at', $required );
			self::add_index_if_missing( $jobs, 'idx_cleanup', '(created_at)' );
		}
	}

	/**
	 * V12 — PCD moves from the candidate to each notice classification
	 * (#2245). Adds `pcd_hash` to the classification table and to the staging
	 * table the batched import fills. The flags already stored on candidates
	 * are copied by the "PCD per notice" migration card, not here: that walk
	 * is batched, and activation is not the place for it.
	 *
	 * Idempotent via the SHOW COLUMNS guard.
	 *
	 * @return void
	 */
	private static function migrate_add_classification_pcd_hash(): void {
		global $wpdb;
		foreach ( array(
			'ffc_recruitment_classification' => 'hab_emebs',
			'ffc_recruitment_import_staging' => 'pcd',
		) as $suffix => $after ) {
			$table = $wpdb->prefix . $suffix;
			if ( ! self::table_exists( $table ) ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema migration; $table is built from $wpdb->prefix.
			$has = $wpdb->get_var( "SHOW COLUMNS FROM `{$table}` LIKE 'pcd_hash'" );
			if ( null === $has || '' === (string) $has ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema migration; $table and $after are literals of this method.
				$wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN pcd_hash varchar(64) DEFAULT NULL AFTER {$after}" );
			}
		}
	}

	/**
	 * V11 — recreate the staging table with plaintext CPF/RF/email columns
	 * instead of the V10 encrypted+hash pairs. Safe to DROP unconditionally
	 * because the table is ephemeral (24h TTL, reaped by
	 * `cleanup_stale_staging_jobs`) and only ever holds in-flight CSV-import
	 * scratch state. Sites mid-import lose their job; the admin reuploads.
	 *
	 * @since 6.9.0
	 */
	private static function migrate_recreate_staging_table_plaintext(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'ffc_recruitment_import_staging';
		$wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is $wpdb->prefix . 'ffc_recruitment_import_staging' built on the line above; DROP TABLE takes no bound values.
		self::create_import_staging_table();
	}

	/**
	 * V7 schema migration — `ffc_recruitment_call.called_at` flips from
	 * DATETIME (site TZ via `current_time('mysql')`) to BIGINT UNSIGNED
	 * unix UTC seconds (#249 sub-escopo c). `cancelled_at` followed in the
	 * siblings sprint, and `created_at` / `updated_at` in V13 (#2679).
	 *
	 * Idempotent: column-existence checks make each step survive a
	 * partial-failure restart, and the schema-version bump pins the whole
	 * routine to a single run.
	 *
	 * @since 6.6.0
	 */
	private static function migrate_called_at_to_unix(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'ffc_recruitment_call';

		if ( ! self::table_exists( $table ) ) {
			return;
		}

		$has_old = self::column_exists( $table, 'called_at' );
		$has_new = self::column_exists( $table, 'called_at_ts' );

		// Already at the target shape: `called_at` is the BIGINT (no
		// staging column hanging around). This happens on fresh 6.6.0+
		// installs and on uninstall+reinstall cycles where the schema
		// version option was cleared but the table itself was already
		// migrated by a prior activation.
		if ( $has_old && ! $has_new ) {
			$type = self::column_type( $table, 'called_at' );
			if ( null !== $type && false !== stripos( $type, 'int' ) ) {
				return;
			}
		}

		if ( ! $has_new ) {
			if ( ! $has_old ) {
				return; // Fresh table at 6.6.0+ already has the int column.
			}
			self::add_column_if_missing(
				$table,
				'called_at_ts',
				'BIGINT UNSIGNED NOT NULL DEFAULT 0',
				'called_at'
			);
			$has_new = true;
		}

		if ( $has_old ) {
			$tz         = wp_timezone();
			$batch_size = 500;
			do {
				$rows      = $wpdb->get_results(
					$wpdb->prepare( 'SELECT id, called_at FROM %i WHERE called_at_ts = 0 LIMIT %d', $table, $batch_size )
				);
				$row_count = is_array( $rows ) ? count( $rows ) : 0;
				if ( 0 === $row_count ) {
					break;
				}
				/**
				 * The projection names both columns and `$wpdb` returns each
				 * as a string. `called_at` is the pre-migration DATETIME
				 * column, whose definition is no longer in the tree, so it is
				 * read as nullable — which is also why the parse below sits in
				 * a try/catch (#1060).
				 *
				 * @var \stdClass&object{id: numeric-string, called_at: string|null} $row
				 */
				foreach ( $rows as $row ) {
					try {
						$dt = new \DateTimeImmutable( (string) $row->called_at, $tz );
						$wpdb->update(
							$table,
							array( 'called_at_ts' => $dt->getTimestamp() ),
							array( 'id' => (int) $row->id ),
							array( '%d' ),
							array( '%d' )
						);
					} catch ( \Exception $e ) {
						unset( $e );
					}
				}
			} while ( $row_count === $batch_size );

			// Re-check both columns before the destructive ALTERs so a
			// partially-completed prior run (or a stale `column_exists`
			// reading) can't trigger "Can't DROP / Unknown column" noise
			// in debug.log.
			if ( self::column_exists( $table, 'called_at' ) ) {
				$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN %i', $table, 'called_at' ) );
			}
			if ( self::column_exists( $table, 'called_at_ts' ) && ! self::column_exists( $table, 'called_at' ) ) {
				$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i CHANGE %i %i BIGINT UNSIGNED NOT NULL', $table, 'called_at_ts', 'called_at' ) );
			}
		}
	}

	/**
	 * V6 schema migration — add `time_points` (DECIMAL) and `hab_emebs`
	 * (TINYINT) columns to `ffc_recruitment_classification` so the CSV
	 * importer has somewhere to land the optional new fields.
	 *
	 * Both columns default to 0 / 0 so existing rows stay valid; CSVs
	 * that omit the new headers populate the defaults at import time.
	 *
	 * Idempotent via the SHOW COLUMNS guard.
	 *
	 * @return void
	 */
	private static function migrate_add_classification_csv_extension_columns(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'ffc_recruitment_classification';

		if ( ! self::table_exists( $table ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema migration; $table is built from $wpdb->prefix.
		$has_time_points = $wpdb->get_var( "SHOW COLUMNS FROM `{$table}` LIKE 'time_points'" );
		if ( null === $has_time_points || '' === (string) $has_time_points ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema migration.
			$wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN time_points DECIMAL(10,4) NOT NULL DEFAULT 0 AFTER score" );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema migration.
		$has_hab_emebs = $wpdb->get_var( "SHOW COLUMNS FROM `{$table}` LIKE 'hab_emebs'" );
		if ( null === $has_hab_emebs || '' === (string) $has_hab_emebs ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema migration.
			$wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN hab_emebs TINYINT(1) NOT NULL DEFAULT 0 AFTER time_points" );
		}
	}

	/**
	 * V5 schema migration — add `preview_status` enum + `preview_reason_id`
	 * FK columns to `ffc_recruitment_classification`. The columns are
	 * read only when `list_type='preview'` (the §5.2 state machine on
	 * the definitive list still owns the `status` column); they exist on
	 * every row anyway because adding NULL/DEFAULT-bearing columns is
	 * cheaper than partitioning the table by list_type.
	 *
	 * Visual-only: the enum values do not feed into the state machine.
	 *
	 * @return void
	 */
	private static function migrate_add_classification_preview_columns(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'ffc_recruitment_classification';

		if ( ! self::table_exists( $table ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema migration; $table is built from $wpdb->prefix.
		$existing = $wpdb->get_var( "SHOW COLUMNS FROM `{$table}` LIKE 'preview_status'" );
		if ( null === $existing || '' === (string) $existing ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema migration.
			$wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN preview_status ENUM('empty','denied','granted','appeal_denied','appeal_granted') NOT NULL DEFAULT 'empty' AFTER status" );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema migration.
		$existing_reason = $wpdb->get_var( "SHOW COLUMNS FROM `{$table}` LIKE 'preview_reason_id'" );
		if ( null === $existing_reason || '' === (string) $existing_reason ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema migration.
			$wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN preview_reason_id BIGINT(20) UNSIGNED DEFAULT NULL AFTER preview_status" );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema migration.
			$wpdb->query( "ALTER TABLE `{$table}` ADD INDEX idx_preview_reason_id (preview_reason_id)" );
		}
	}

	/**
	 * V4 schema migration — add `color` column to `ffc_recruitment_adjutancy`.
	 *
	 * Holds a per-adjutancy badge background color rendered by the public
	 * shortcode (mirrors the existing per-status color knobs in the
	 * Settings tab). VARCHAR(9) is wide enough for `#RRGGBBAA`.
	 *
	 * @return void
	 */
	private static function migrate_add_adjutancy_color(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'ffc_recruitment_adjutancy';

		if ( ! self::table_exists( $table ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema migration; $table is built from $wpdb->prefix.
		$existing = $wpdb->get_var( "SHOW COLUMNS FROM `{$table}` LIKE 'color'" );
		if ( null !== $existing && '' !== (string) $existing ) {
			return;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema migration.
		$wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN color VARCHAR(9) NOT NULL DEFAULT '#e9ecef' AFTER name" );
	}

	/**
	 * V2 schema migration — rename `active` → `definitive` in the notice
	 * status enum (target updated from the original `final`).
	 *
	 * Three-step ALTER (widen enum, update rows, narrow enum) so the
	 * intermediate state is always consistent with whichever enum
	 * definition the table currently advertises.
	 *
	 * @return void
	 */
	private static function migrate_status_active_to_definitive(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'ffc_recruitment_notice';

		if ( ! self::table_exists( $table ) ) {
			return;
		}

		// Step 1: widen the enum to include both legacy and new values
		// so the UPDATE in step 2 doesn't violate any enum constraint.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema migration; $table is built from $wpdb->prefix.
		$wpdb->query( "ALTER TABLE `{$table}` MODIFY status ENUM('draft','preliminary','active','definitive','closed') NOT NULL DEFAULT 'draft'" );

		// Step 2: rename existing rows.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema migration.
		$wpdb->query( $wpdb->prepare( "UPDATE `{$table}` SET status = %s WHERE status = %s", 'definitive', 'active' ) );

		// Step 3: narrow the enum back to the canonical 6.1.0 set.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema migration.
		$wpdb->query( "ALTER TABLE `{$table}` MODIFY status ENUM('draft','preliminary','definitive','closed') NOT NULL DEFAULT 'draft'" );
	}

	/**
	 * V3 schema migration — rename `final` → `definitive` for installs
	 * that ran the original v2 (which produced `final`).
	 *
	 * Idempotent: when the enum already lacks `final`, the ALTER step 1
	 * widens it back temporarily, the UPDATE catches zero rows, and the
	 * narrow step 3 restores the canonical state. Cheap on installs that
	 * never had `final` to begin with.
	 *
	 * @return void
	 */
	private static function migrate_status_final_to_definitive(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'ffc_recruitment_notice';

		if ( ! self::table_exists( $table ) ) {
			return;
		}

		// Step 1: widen the enum to include both legacy `final` and the
		// new `definitive` so the UPDATE doesn't choke.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema migration.
		$wpdb->query( "ALTER TABLE `{$table}` MODIFY status ENUM('draft','preliminary','final','definitive','closed') NOT NULL DEFAULT 'draft'" );

		// Step 2: flip every `final` row to `definitive`.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema migration.
		$wpdb->query( $wpdb->prepare( "UPDATE `{$table}` SET status = %s WHERE status = %s", 'definitive', 'final' ) );

		// Step 3: narrow the enum back to the canonical state.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema migration.
		$wpdb->query( "ALTER TABLE `{$table}` MODIFY status ENUM('draft','preliminary','definitive','closed') NOT NULL DEFAULT 'draft'" );
	}

	/**
	 * V8 schema migration — widen the classification status enum to include
	 * the new terminal `withdrew` value alongside `hired`. No rows need to
	 * change; the `withdrew` state can only be reached by future transitions
	 * (from `called` or `accepted`).
	 *
	 * @return void
	 */
	private static function migrate_add_withdrew_status(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'ffc_recruitment_classification';

		if ( ! self::table_exists( $table ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema migration.
		$wpdb->query( "ALTER TABLE `{$table}` MODIFY status enum('empty','called','accepted','not_shown','hired','withdrew') NOT NULL DEFAULT 'empty'" );
	}

	/**
	 * V9 schema migration — widens `ffc_recruitment_classification.list_type`
	 * from `ENUM('preview','definitive')` to `VARCHAR(50)`.
	 *
	 * The batched CSV importer (#462) needs to store per-job staging
	 * markers like `__staging_<uuid>` while a job streams batches in.
	 * The pre-existing ENUM rejected those values silently — under
	 * MySQL's default non-strict mode the column gets written as the
	 * empty string `''` instead, and every staging row from every
	 * concurrent job collapsed onto the same `list_type=''` value,
	 * tripping the UNIQUE `(candidate_id, adjutancy_id, notice_id,
	 * list_type)` constraint with a misleading `Duplicate entry
	 * '1668-1-1-'` (the empty fourth component being the giveaway).
	 *
	 * Widening to VARCHAR preserves every existing value verbatim
	 * (the two enum strings `preview` / `definitive` round-trip
	 * cleanly) and lets the batched flow's staging markers persist
	 * alongside the live `preview` / `definitive` rows.
	 *
	 * Also purges any leftover legacy `list_type=''` rows from the
	 * pre-fix attempts so the now-honest UNIQUE constraint doesn't
	 * keep firing on them after the column type change.
	 *
	 * @return void
	 */
	private static function migrate_list_type_enum_to_varchar(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'ffc_recruitment_classification';

		if ( ! self::table_exists( $table ) ) {
			return;
		}

		$type = self::column_type( $table, 'list_type' );
		// Idempotent: skip when the column is already a varchar (a
		// partial-restore or re-activation must not blow up).
		if ( null !== $type && 0 === stripos( $type, 'varchar' ) ) {
			// Still clean up legacy invalid-enum residue even on re-run.
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE list_type NOT IN ('preview','definitive') AND list_type NOT LIKE %s", $table, '__staging\\_%' ) );
			return;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Schema migration.
		$wpdb->query( "ALTER TABLE `{$table}` MODIFY list_type VARCHAR(50) NOT NULL" );

		// Purge the legacy `''` rows the broken staging strategy left
		// behind (every staging marker pre-fix landed as empty string).
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE list_type NOT IN ('preview','definitive') AND list_type NOT LIKE %s", $table, '__staging\\_%' ) );
	}

	/**
	 * Create `ffc_recruitment_adjutancy` table.
	 *
	 * Reusable subject/role definitions ("subjects"). One row per adjutancy,
	 * shared across notices via the junction table.
	 *
	 * @return void
	 */
	private static function create_adjutancy_table(): void {
		global $wpdb;
		$table_name      = $wpdb->prefix . 'ffc_recruitment_adjutancy';
		$charset_collate = $wpdb->get_charset_collate();

		if ( self::table_exists( $table_name ) ) {
			return;
		}

		$sql = "CREATE TABLE {$table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            slug varchar(64) NOT NULL,
            name varchar(255) NOT NULL,
            color varchar(9) NOT NULL DEFAULT '#e9ecef',
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            UNIQUE KEY uq_slug (slug)
        ) ENGINE=InnoDB {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create `ffc_recruitment_notice` table.
	 *
	 * The edital. Lifecycle is governed by the `status` column
	 * (draft → preliminary → active → closed). `was_reopened` flips to 1 on
	 * the first closed → active transition and drives the freeze rule for
	 * `hired`/`not_shown` classifications. `public_columns_config` (JSON) is
	 * the per-notice column-visibility config for the public shortcode.
	 *
	 * @return void
	 */
	private static function create_notice_table(): void {
		global $wpdb;
		$table_name      = $wpdb->prefix . 'ffc_recruitment_notice';
		$charset_collate = $wpdb->get_charset_collate();

		if ( self::table_exists( $table_name ) ) {
			return;
		}

		$sql = "CREATE TABLE {$table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            code varchar(64) NOT NULL,
            name varchar(255) NOT NULL,
            status enum('draft','preliminary','definitive','closed') NOT NULL DEFAULT 'draft',
            opened_at bigint(20) unsigned DEFAULT NULL,
            closed_at bigint(20) unsigned DEFAULT NULL,
            was_reopened tinyint(1) NOT NULL DEFAULT 0,
            public_columns_config longtext NOT NULL,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            UNIQUE KEY uq_code (code),
            KEY idx_status (status),
            KEY idx_created (created_at)
        ) ENGINE=InnoDB {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create `ffc_recruitment_notice_adjutancy` junction table.
	 *
	 * N:N between notices and adjutancies — declares which adjutancies belong
	 * to a given notice. PK is the composite `(notice_id, adjutancy_id)`; a
	 * reverse-lookup index on `adjutancy_id` covers "which notices include
	 * this adjutancy" queries.
	 *
	 * @return void
	 */
	private static function create_notice_adjutancy_table(): void {
		global $wpdb;
		$table_name      = $wpdb->prefix . 'ffc_recruitment_notice_adjutancy';
		$charset_collate = $wpdb->get_charset_collate();

		if ( self::table_exists( $table_name ) ) {
			return;
		}

		$sql = "CREATE TABLE {$table_name} (
            notice_id bigint(20) unsigned NOT NULL,
            adjutancy_id bigint(20) unsigned NOT NULL,
            PRIMARY KEY (notice_id, adjutancy_id),
            KEY idx_adjutancy_id (adjutancy_id)
        ) ENGINE=InnoDB {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create `ffc_recruitment_candidate` table.
	 *
	 * Standalone candidate list (no wp_users link until promotion via the
	 * three §4 triggers). Encrypted columns follow the existing plugin
	 * convention: `*_encrypted` is TEXT, `*_hash` is VARCHAR(64). The hash
	 * columns are computed via the existing Encryption helper so cross-table
	 * matches against `ffc_submissions.cpf_hash` / `rf_hash` work (which is
	 * how §4 trigger 2 looks up an existing wp_user).
	 *
	 * `pcd_hash` is NOT NULL with both domains: HMAC(salt, "1"||id) for PCD,
	 * HMAC(salt, "0"||id) for non-PCD. This keeps the value verifiable
	 * (recompute both candidate domains and compare) without being
	 * enumerable on column scan.
	 *
	 * UNIQUE on `cpf_hash` and on `rf_hash` (each separately) prevents
	 * duplicate candidate rows for the same CPF or RF — a candidate
	 * classified in multiple notices/adjutancies reuses the same row via
	 * additional rows in `ffc_recruitment_classification`.
	 *
	 * @return void
	 */
	private static function create_candidate_table(): void {
		global $wpdb;
		$table_name      = $wpdb->prefix . 'ffc_recruitment_candidate';
		$charset_collate = $wpdb->get_charset_collate();

		if ( self::table_exists( $table_name ) ) {
			return;
		}

		$sql = "CREATE TABLE {$table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned DEFAULT NULL,
            account_unlinked tinyint(1) unsigned NOT NULL DEFAULT 0,
            name varchar(255) NOT NULL,
            cpf_encrypted text DEFAULT NULL,
            cpf_hash varchar(64) DEFAULT NULL,
            rf_encrypted text DEFAULT NULL,
            rf_hash varchar(64) DEFAULT NULL,
            email_encrypted text DEFAULT NULL,
            email_hash varchar(64) DEFAULT NULL,
            phone varchar(32) DEFAULT NULL,
            notes text DEFAULT NULL,
            pcd_hash varchar(64) NOT NULL,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            UNIQUE KEY uq_cpf_hash (cpf_hash),
            UNIQUE KEY uq_rf_hash (rf_hash),
            KEY idx_email_hash (email_hash),
            KEY idx_user_id (user_id),
            KEY idx_created (created_at)
        ) ENGINE=InnoDB {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create `ffc_recruitment_classification` table.
	 *
	 * The candidate's standing per (adjutancy, notice, list_type). `list_type`
	 * discriminates between `preview` (preliminary list) and `definitive`
	 * (definitive list); convocation acts only on `definitive` per the §5.2
	 * invariant.
	 *
	 * Composite index `(notice_id, adjutancy_id, list_type, status, rank)`
	 * covers the hot-path "lowest-rank empty" query used by the in-order
	 * call check and by ranking displays — `status` is placed before `rank`
	 * so the index serves filtered scans efficiently.
	 *
	 * @return void
	 */
	private static function create_classification_table(): void {
		global $wpdb;
		$table_name      = $wpdb->prefix . 'ffc_recruitment_classification';
		$charset_collate = $wpdb->get_charset_collate();

		if ( self::table_exists( $table_name ) ) {
			return;
		}

		$sql = "CREATE TABLE {$table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            candidate_id bigint(20) unsigned NOT NULL,
            adjutancy_id bigint(20) unsigned NOT NULL,
            notice_id bigint(20) unsigned NOT NULL,
            list_type varchar(50) NOT NULL,
            `rank` int(10) unsigned NOT NULL,
            score decimal(10,4) NOT NULL,
            time_points decimal(10,4) NOT NULL DEFAULT 0,
            hab_emebs tinyint(1) NOT NULL DEFAULT 0,
            pcd_hash varchar(64) DEFAULT NULL,
            status enum('empty','called','accepted','not_shown','hired','withdrew') NOT NULL DEFAULT 'empty',
            preview_status enum('empty','denied','granted','appeal_denied','appeal_granted') NOT NULL DEFAULT 'empty',
            preview_reason_id bigint(20) unsigned DEFAULT NULL,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            UNIQUE KEY uq_candidate_adjutancy_notice_list (candidate_id, adjutancy_id, notice_id, list_type),
            KEY idx_notice_adjutancy_list_status_rank (notice_id, adjutancy_id, list_type, status, `rank`),
            KEY idx_candidate_id (candidate_id),
            KEY idx_preview_reason_id (preview_reason_id)
        ) ENGINE=InnoDB {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create `ffc_recruitment_call` table.
	 *
	 * A convocation event. Append-only history: cancellation does not delete
	 * the row; it sets `cancellation_reason`, `cancelled_at`, `cancelled_by`
	 * on the existing row. A subsequent re-call for the same classification
	 * creates a new row.
	 *
	 * The composite index `(classification_id, cancelled_at)` covers both
	 * "active call for classification" lookups (`WHERE classification_id=?
	 * AND cancelled_at IS NULL`) and "all calls history of classification"
	 * listings used by GET /me/recruitment.
	 *
	 * The invariant "out_of_order=1 implies out_of_order_reason is non-empty"
	 * is enforced at the application/repository layer (not as a DB CHECK).
	 *
	 * @return void
	 */
	private static function create_call_table(): void {
		global $wpdb;
		$table_name      = $wpdb->prefix . 'ffc_recruitment_call';
		$charset_collate = $wpdb->get_charset_collate();

		if ( self::table_exists( $table_name ) ) {
			return;
		}

		// `called_at` is Category A (instant) since 6.6.0 — unix UTC seconds.
		// See CLAUDE.md "Date / time storage convention".
		$sql = "CREATE TABLE {$table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            classification_id bigint(20) unsigned NOT NULL,
            called_at bigint(20) unsigned NOT NULL,
            date_to_assume date NOT NULL,
            time_to_assume time NOT NULL,
            out_of_order tinyint(1) NOT NULL DEFAULT 0,
            out_of_order_reason text DEFAULT NULL,
            cancellation_reason text DEFAULT NULL,
            cancelled_at bigint(20) unsigned DEFAULT NULL,
            cancelled_by bigint(20) unsigned DEFAULT NULL,
            notes text DEFAULT NULL,
            email_status varchar(16) NOT NULL DEFAULT '',
            email_sent_at bigint(20) unsigned DEFAULT NULL,
            created_by bigint(20) unsigned NOT NULL,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            KEY idx_classification_cancelled (classification_id, cancelled_at)
        ) ENGINE=InnoDB {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create `ffc_recruitment_reason` table.
	 *
	 * Global catalog of operator-defined "reasons" — labels operators
	 * attach to a preliminary-list classification when setting its
	 * `preview_status`. Like adjutancies in shape but UNLIKE adjutancies
	 * in scope: reasons are reusable across every notice without an
	 * attach junction. The catalog stays small enough that loading the
	 * full set in PHP is acceptable.
	 *
	 * `applies_to` is an empty-or-CSV list of preview_status enum values
	 * (`denied,granted,appeal_denied,appeal_granted`). Empty string means
	 * "applies to every preview status" (the operator left it
	 * unconstrained); a non-empty list narrows the dropdown when the
	 * admin picks a status.
	 *
	 * `color` mirrors the adjutancy `color` shape (#RGB / #RRGGBB /
	 * #RRGGBBAA, lowercase). Renders as a small dot/swatch beside the
	 * reason in the dropdown so operators can spot the right one fast.
	 *
	 * @return void
	 */
	private static function create_reason_table(): void {
		global $wpdb;
		$table_name      = $wpdb->prefix . 'ffc_recruitment_reason';
		$charset_collate = $wpdb->get_charset_collate();

		if ( self::table_exists( $table_name ) ) {
			return;
		}

		$sql = "CREATE TABLE {$table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            slug varchar(64) NOT NULL,
            label varchar(255) NOT NULL,
            color varchar(9) NOT NULL DEFAULT '#e9ecef',
            applies_to varchar(255) NOT NULL DEFAULT '',
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            UNIQUE KEY uq_slug (slug)
        ) ENGINE=InnoDB {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create `ffc_recruitment_import_jobs` table (V10).
	 *
	 * Tracks the state of a batched CSV import. Replaces the previous
	 * transient + tmp file approach that ran into object-cache eviction
	 * mid-batch on hosts fronting MySQL with LiteSpeed Cache /
	 * Memcached LRU. The status column captures the four-phase flow
	 * the importer drives the operator through:
	 *
	 *   ingested → validated → promoting → committed
	 *           ↓
	 *           invalid (validate() found errors; staging is preserved
	 *                    for the operator's inspection until the TTL
	 *                    sweep reaps it)
	 *
	 * `notice_id` is logged for the cleanup sweep + crash-recovery UI,
	 * not used as a foreign key (the table lives in the runtime
	 * staging layer, not the canonical schema).
	 *
	 * @return void
	 */
	private static function create_import_jobs_table(): void {
		global $wpdb;
		$table_name      = $wpdb->prefix . 'ffc_recruitment_import_jobs';
		$charset_collate = $wpdb->get_charset_collate();

		if ( self::table_exists( $table_name ) ) {
			return;
		}

		$sql = "CREATE TABLE {$table_name} (
            job_id varchar(40) NOT NULL,
            notice_id bigint(20) unsigned NOT NULL,
            list_type varchar(20) NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'ingested',
            total int(10) unsigned NOT NULL DEFAULT 0,
            processed_count int(10) unsigned NOT NULL DEFAULT 0,
            user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (job_id),
            KEY idx_notice_status (notice_id, status),
            KEY idx_cleanup (created_at)
        ) ENGINE=InnoDB {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create `ffc_recruitment_import_staging` table (V10).
	 *
	 * Holds the normalized CSV rows for the duration of an import job.
	 * The four phases of the new batched flow each act against this
	 * table only — the canonical `ffc_recruitment_classification`
	 * table is touched ONCE, in `commit_job()`, via a single
	 * `INSERT INTO classification … SELECT FROM staging` inside the
	 * swap transaction. Mid-flow crashes never leave partial state in
	 * the live list.
	 *
	 *   - `cpf_normalized` / `rf_normalized` / `email` store the
	 *     normalised CSV values in plaintext. The staging table is
	 *     ephemeral (24h TTL, behind admin auth, never exposed via
	 *     public REST) and the per-row encrypted+hashed columns the
	 *     canonical `ffc_recruitment_candidate` carries are derived
	 *     during the promote phase, where `upsert_candidate` runs the
	 *     plaintext through `Encryption::encrypt` + `Encryption::hash`
	 *     before writing to the permanent table. Keeping the staging
	 *     plaintext is what unblocks SQL-native validation (`GROUP BY
	 *     cpf_normalized`) and shaves the per-row crypto cost off the
	 *     synchronous ingest request that was tripping gateway
	 *     timeouts on CSVs with hundreds of candidates.
	 *   - `name` and `phone` stay plaintext to match the canonical
	 *     candidate schema (which also stores them in clear).
	 *   - `adjutancy_id` is the slug already resolved to its FK at
	 *     ingestion time so the per-batch promotion loop doesn't have
	 *     to re-query the junction.
	 *   - `candidate_id` / `processed` are filled during phase 3
	 *     (promotion); empty during phases 1 & 2.
	 *
	 * @return void
	 */
	private static function create_import_staging_table(): void {
		global $wpdb;
		$table_name      = $wpdb->prefix . 'ffc_recruitment_import_staging';
		$charset_collate = $wpdb->get_charset_collate();

		if ( self::table_exists( $table_name ) ) {
			return;
		}

		$sql = "CREATE TABLE {$table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            job_id varchar(40) NOT NULL,
            row_no int(10) unsigned NOT NULL,
            line_no int(10) unsigned NOT NULL,
            notice_id bigint(20) unsigned NOT NULL,
            name varchar(255) NOT NULL,
            cpf_normalized varchar(11) NOT NULL DEFAULT '',
            rf_normalized varchar(7) NOT NULL DEFAULT '',
            email varchar(255) NOT NULL DEFAULT '',
            phone varchar(50) NOT NULL DEFAULT '',
            adjutancy_slug varchar(100) NOT NULL,
            adjutancy_id bigint(20) unsigned NOT NULL,
            rank_value int(10) unsigned NOT NULL,
            score decimal(10,4) NOT NULL,
            time_points decimal(10,4) NOT NULL DEFAULT 0,
            hab_emebs tinyint(1) NOT NULL DEFAULT 0,
            pcd tinyint(1) NOT NULL DEFAULT 0,
            pcd_hash varchar(64) DEFAULT NULL,
            candidate_id bigint(20) unsigned DEFAULT NULL,
            processed tinyint(1) NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            UNIQUE KEY uq_job_row (job_id, row_no),
            KEY idx_job_processed (job_id, processed),
            KEY idx_job_adjutancy_cpf (job_id, adjutancy_id, cpf_normalized),
            KEY idx_job_adjutancy_rf (job_id, adjutancy_id, rf_normalized),
            KEY idx_job_adjutancy_email (job_id, adjutancy_id, email)
        ) ENGINE=InnoDB {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}
}
