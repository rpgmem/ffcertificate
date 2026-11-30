<?php
/**
 * Recruitment CSV Importer
 *
 * Atomic CSV-driven population of the recruitment classification list for a
 * given notice. The full input is parsed, validated, then either written in
 * a single InnoDB transaction (wipe-and-reinsert) or rolled back so the
 * previous list survives any validation failure.
 *
 * Acts as a service layer over the recruitment repositories: the importer
 * never bypasses {@see RecruitmentCandidateWriter} / {@see
 * RecruitmentClassificationRepository} writes, and it delegates wp_user
 * promotion to the existing {@see \FreeFormCertificate\UserDashboard\UserCreator}
 * (called with the new {@see CapabilityManager::CONTEXT_RECRUITMENT}).
 *
 * Validation rules implemented (mirroring §6 of the implementation plan):
 *
 *   - Headers in English only; missing required headers fail the import.
 *   - At least one of `cpf` / `rf` per row.
 *   - CPF / RF: digits only (punctuation rejected).
 *   - email: lowercased on import; falsy is allowed (no email is the
 *     "candidate not promoted yet" signal).
 *   - score: dot-decimal only (comma rejected).
 *   - adjutancy slug must exist AND be attached to the notice via the
 *     `ffc_recruitment_notice_adjutancy` junction.
 *   - duplicate (cpf + adjutancy) within the CSV → reject.
 *   - same CPF appearing in N rows must agree on candidate-level fields
 *     (name / rf / email / phone / pcd) — first row wins as reference.
 *   - empty rows (every column blank/whitespace) are silently skipped.
 *   - notice must be in `draft` or `preliminary` for `preview` imports.
 *
 * @package FreeFormCertificate\Recruitment
 * @since   6.0.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Recruitment;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Every statement in this class runs against one of the plugin's own ffc_* tables, which WordPress exposes no API for. Caching is decided per read at the repository layer, not per statement (#1042).
/**
 * Service: parse + validate + write recruitment CSV imports atomically.
 *
 * All public methods return a result envelope:
 *
 *   array{
 *     success:  bool,
 *     inserted: int,                 // candidate+classification rows committed
 *     errors:   list<string>,        // human-readable, line-numbered when row-specific
 *   }
 *
 * On `success: false` the database is unchanged (rollback). On `success: true`
 * the candidate and classification tables reflect the imported list and the
 * previous list (if any) for the same `(notice_id, list_type)` has been
 * wiped.
 *
 * @phpstan-import-type Diff from RecruitmentReimportDiff
 * @phpstan-type ImportResult array{success: bool, inserted: int, errors: list<string>, mismatches?: list<array{line: int, candidate_id: int, fields: list<string>}>, diff?: Diff}
 */
final class RecruitmentCsvImporter {

	/**
	 * Run a `preview` import on a notice in `draft` or `preliminary` state.
	 *
	 * Used by `POST /notices/{id}/import` (sprint 9.1). Sprint 5's notice
	 * state machine surfaces a friendlier error if the notice is in
	 * `active` / `closed`; this importer just checks for the basic
	 * write-eligible states.
	 *
	 * @param int    $notice_id            Target notice.
	 * @param string $csv_content          Raw CSV bytes (UTF-8, with or without BOM).
	 * @param bool   $acknowledge_identity The operator accepted the identity mismatches (#2245).
	 * @param bool   $confirm_reimport     The operator confirmed the comparison with the stored list (#2245).
	 * @return ImportResult
	 */
	public static function import_preview( int $notice_id, string $csv_content, bool $acknowledge_identity = false, bool $confirm_reimport = false ): array {
		$notice = RecruitmentNoticeReader::get_by_id( $notice_id );
		if ( null === $notice ) {
			return self::failure( 'recruitment_notice_not_found' );
		}

		$status = $notice->status;
		if ( ! RecruitmentNoticeLocks::allows( RecruitmentNoticeLocks::IMPORT_PREVIEW, (string) $status ) ) {
			return self::failure( 'recruitment_invalid_state_for_preview_import' );
		}

		return self::run( $notice_id, $csv_content, 'preview', (string) $status, $acknowledge_identity, $confirm_reimport );
	}

	/**
	 * Run a `definitive` import and promote the notice, as one change (#2245).
	 *
	 * Accepted only on a `preliminary` notice with no calls, checked before
	 * any write. Before #2245 this ran on any notice and the state change came
	 * after the commit, so on a `definitive` or `closed` notice it wiped the
	 * called and hired rows and orphaned their calls, and only then answered
	 * 409. The rows and the transition now share one transaction.
	 *
	 * @param int    $notice_id            Target notice.
	 * @param string $csv_content          Raw CSV bytes.
	 * @param bool   $acknowledge_identity The operator accepted the identity mismatches (#2245).
	 * @param bool   $confirm_reimport     The operator confirmed the comparison with the stored list (#2245).
	 * @return ImportResult
	 */
	public static function import_definitive( int $notice_id, string $csv_content, bool $acknowledge_identity = false, bool $confirm_reimport = false ): array {
		$notice = RecruitmentNoticeReader::get_by_id( $notice_id );
		if ( null === $notice ) {
			return self::failure( 'recruitment_notice_not_found' );
		}

		$blocked = self::definitive_import_block( $notice_id, (string) $notice->status );
		if ( null !== $blocked ) {
			return self::failure( $blocked );
		}

		return self::run( $notice_id, $csv_content, 'definitive', 'definitive', $acknowledge_identity, $confirm_reimport );
	}

	/**
	 * Why a definitive import may not run on this notice, or null when it may.
	 *
	 * Shared by the single-request and the batched path, so both refuse the
	 * same notices before writing anything.
	 *
	 * @param int    $notice_id Notice ID.
	 * @param string $status    The notice's current status.
	 * @return string|null Error code, or null.
	 */
	public static function definitive_import_block( int $notice_id, string $status ): ?string {
		if ( ! RecruitmentNoticeLocks::allows( RecruitmentNoticeLocks::IMPORT_DEFINITIVE, $status ) ) {
			return 'recruitment_definitive_import_requires_preliminary';
		}
		// The definitive list is drawn from a published preliminary one: with
		// no preliminary list there is nothing it can be the outcome of (#2245).
		if ( 0 === RecruitmentClassificationRepository::count_for_notice_list( $notice_id, 'preview' ) ) {
			return 'recruitment_definitive_import_requires_preliminary_list';
		}
		if ( RecruitmentClassificationRepository::count_calls_for_notice( $notice_id ) > 0 ) {
			return 'recruitment_definitive_import_blocked_by_calls';
		}
		return null;
	}

	/**
	 * Core import flow: parse → validate → atomic wipe-and-reinsert.
	 *
	 * Returns an envelope; never throws. The transaction is rolled back on
	 * any validation error or DB failure. On success, all rows are committed
	 * and the previous list for `(notice_id, list_type)` has been replaced.
	 *
	 * @param int    $notice_id Notice ID.
	 * @param string $csv_content Raw CSV bytes.
	 * @param string $list_type `preview` or `definitive`.
	 * @param string $status    The notice's status once the import commits.
	 * @param bool   $acknowledge_identity The operator accepted the identity mismatches.
	 * @param bool   $confirm_reimport     The operator confirmed the comparison with the stored list.
	 * @return ImportResult
	 */
	private static function run( int $notice_id, string $csv_content, string $list_type, string $status, bool $acknowledge_identity = false, bool $confirm_reimport = false ): array {
		// Step 1: parse CSV into normalized row arrays.
		$parse = self::parse( $csv_content );
		if ( ! $parse['ok'] ) {
			return self::failure_with_messages( $parse['errors'] );
		}
		$rows = $parse['rows'];

		if ( empty( $rows ) ) {
			return self::failure( 'recruitment_csv_empty' );
		}

		// Step 2: build adjutancy slug → id map for this notice.
		$adjutancy_map = CandidatePersister::build_adjutancy_map( $notice_id );
		if ( empty( $adjutancy_map ) ) {
			return self::failure( 'recruitment_notice_has_no_adjutancies' );
		}

		// Step 3: domain-level validation across all rows.
		$validation = CsvValidator::validate( $rows, $notice_id, $list_type, $adjutancy_map );
		if ( ! empty( $validation ) ) {
			return self::failure_with_messages( $validation );
		}

		// Step 3b: compare the rows with the stored candidates (#2245). A CPF
		// and an RF of different candidates refuse the file; a row that
		// names somebody other than the candidate it matches waits for the
		// operator to accept that the stored identity is kept.
		$identity = RecruitmentImportIdentityCheck::check( self::identity_rows( $rows ) );
		if ( ! empty( $identity['conflicts'] ) ) {
			return self::failure_with_messages( $identity['conflicts'] );
		}
		if ( ! empty( $identity['mismatches'] ) && ! $acknowledge_identity ) {
			$failure               = self::failure( RecruitmentImportIdentityCheck::MISMATCH_CODE );
			$failure['mismatches'] = $identity['mismatches'];
			return $failure;
		}

		// Step 4: transactional write.
		\FreeFormCertificate\Core\DatabaseTransaction::begin();

		try {
			// What the file replaces (#2245): compared below before anything
			// commits, and the manual preliminary marks carried across.
			$stored = RecruitmentClassificationRepository::get_for_notice( $notice_id, $list_type );
			$marks  = 'preview' === $list_type ? RecruitmentReimportDiff::marks( $stored ) : array();

			RecruitmentClassificationRepository::delete_all_for_notice_list( $notice_id, $list_type );

			$inserted   = 0;
			$new_rows   = array();
			$ids_by_key = array();
			foreach ( $rows as $row ) {
				$candidate_id = CandidatePersister::upsert_candidate( $row );
				if ( false === $candidate_id ) {
					\FreeFormCertificate\Core\DatabaseTransaction::rollback();
					return self::failure( 'recruitment_candidate_upsert_failed' );
				}

				$classification_id = RecruitmentClassificationRepository::create(
					array(
						'candidate_id' => $candidate_id,
						'adjutancy_id' => $adjutancy_map[ $row['adjutancy'] ],
						'notice_id'    => $notice_id,
						'list_type'    => $list_type,
						'rank'         => $row['rank'],
						'score'        => $row['score'],
						// Optional CSV-extension columns added in v6 —
						// the repository defaults to 0 / 0 when these
						// keys are missing. hab_emebs accepts the same
						// case-insensitive truthy set as the pcd column
						// (true/1/sim/yes).
						'time_points'  => isset( $row['time_points'] ) && '' !== (string) $row['time_points'] ? (string) $row['time_points'] : '0',
						'hab_emebs'    => CsvParser::parse_pcd_flag( $row['hab_emebs'] ?? '' ) ? 1 : 0,
						// PCD belongs to this notice's row, not to the
						// candidate, who may be general in another (#2245).
						'pcd_hash'     => RecruitmentPcdHasher::compute_for_row(
							$notice_id,
							(int) $candidate_id,
							(int) $adjutancy_map[ $row['adjutancy'] ],
							CsvParser::parse_pcd_flag( $row['pcd'] ?? '' )
						),
					)
				);
				if ( false === $classification_id ) {
					\FreeFormCertificate\Core\DatabaseTransaction::rollback();
					return self::failure( 'recruitment_classification_insert_failed' );
				}

				$adjutancy_id = (int) $adjutancy_map[ $row['adjutancy'] ];
				$ids_by_key[ RecruitmentReimportDiff::key( (int) $candidate_id, $adjutancy_id ) ] = (int) $classification_id;
				$new_rows[] = array(
					'candidate_id' => (int) $candidate_id,
					'adjutancy_id' => $adjutancy_id,
					'rank'         => (int) $row['rank'],
					'score'        => (string) $row['score'],
				);
				++$inserted;
			}

			// A file that replaces a list with rows waits for the operator to
			// read what it changes (#2245). The comparison needs the
			// candidates the rows resolve to, so it runs here and rolls back.
			if ( ! empty( $stored ) && ! $confirm_reimport ) {
				$diff = RecruitmentReimportDiff::compute( $stored, $new_rows );
				if ( ! RecruitmentReimportDiff::is_identical( $diff ) ) {
					\FreeFormCertificate\Core\DatabaseTransaction::rollback();
					$failure         = self::failure( RecruitmentReimportDiff::CONFIRM_CODE );
					$failure['diff'] = $diff;
					return $failure;
				}
			}

			if ( ! RecruitmentReimportDiff::restore_marks( $marks, $ids_by_key ) ) {
				\FreeFormCertificate\Core\DatabaseTransaction::rollback();
				return self::failure( 'recruitment_classification_insert_failed' );
			}

			// The definitive list and the notice's promotion are one change
			// (#2245): a transition that loses rolls the rows back with it.
			if ( 'definitive' === $list_type ) {
				$transition = RecruitmentNoticeStateMachine::transition_to( $notice_id, 'definitive' );
				if ( ! $transition['success'] ) {
					\FreeFormCertificate\Core\DatabaseTransaction::rollback();
					return self::failure_with_messages( $transition['errors'] );
				}
			}

			\FreeFormCertificate\Core\DatabaseTransaction::commit();

			RecruitmentActivityLogger::csv_imported( $notice_id, $list_type, $inserted );
			RecruitmentAccountLinker::schedule( $notice_id, $status );

			return array(
				'success'  => true,
				'inserted' => $inserted,
				'errors'   => array(),
			);
		} catch ( \Throwable $e ) {
			\FreeFormCertificate\Core\DatabaseTransaction::rollback();
			return self::failure( 'recruitment_import_unexpected_error: ' . $e->getMessage() );
		}
	}

	/**
	 * The identity columns of parsed rows, in the shape the check reads.
	 *
	 * @param list<array<string, mixed>> $rows Parsed rows.
	 * @return list<array{line: int, cpf: string, rf: string, email: string, name: string}>
	 */
	private static function identity_rows( array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'line'  => (int) ( $row['_line'] ?? 0 ),
				'cpf'   => is_string( $row['cpf'] ?? null ) ? $row['cpf'] : '',
				'rf'    => is_string( $row['rf'] ?? null ) ? $row['rf'] : '',
				'email' => is_string( $row['email'] ?? null ) ? $row['email'] : '',
				'name'  => is_string( $row['name'] ?? null ) ? $row['name'] : '',
			);
		}
		return $out;
	}

	/**
	 * Parse raw CSV content into normalized associative rows.
	 *
	 * Stable public entry point; delegates to {@see CsvParser::parse()} (the
	 * pure string→rows layer extracted in #563 Sprint 6).
	 *
	 * @param string $content Raw CSV (UTF-8; BOM stripped if present).
	 * @return array{ok: bool, rows: list<array<string, mixed>>, errors: list<string>}
	 */
	public static function parse( string $content ): array {
		return CsvParser::parse( $content );
	}

	/**
	 * Build a failed-import result envelope with a single error.
	 *
	 * @param string $code Error code.
	 * @return ImportResult
	 */
	private static function failure( string $code ): array {
		return array(
			'success'  => false,
			'inserted' => 0,
			'errors'   => array( $code ),
		);
	}

	/**
	 * Build a failed-import result envelope with N errors.
	 *
	 * @param array $messages Error codes / messages (list<string>).
	 * @phpstan-param list<string> $messages
	 * @return ImportResult
	 */
	private static function failure_with_messages( array $messages ): array {
		return array(
			'success'  => false,
			'inserted' => 0,
			'errors'   => $messages,
		);
	}

	/**
	 * Batch size used by AJAX callers when they don't override it.
	 *
	 * Aligned with `CsvExporter::EXPORT_BATCH_SIZE`. Candidate INSERTs are
	 * heavier than the exporter's reads (each candidate runs through
	 * `wp_create_user` when promotion fires, plus encryption + activity
	 * log), so smaller batches are safer on cheap hosts; the JS clamps any
	 * caller-provided value to `[10, 100]`.
	 */
	public const BATCH_SIZE_DEFAULT = 50;

	// ──────────────────────────────────────────────────────────────────────.
	// Staging-based batched-import flow (V10). Large notices time out on a
	// single synchronous request, so admin imports run as a four-phase job.
	// The implementation lives in {@see CsvStagingService}; the four public
	// entry points below stay here as stable façade delegators (the REST
	// controller + the batched test-suite reference them by this class name).
	// The synchronous single-request flow (`run()`, used by promote-preview)
	// stays on this class and shares candidate writes via CandidatePersister.
	// ──────────────────────────────────────────────────────────────────────.

	/**
	 * Phase 1 — ingest raw CSV into the staging tables. {@see CsvStagingService::ingest_job()}.
	 *
	 * @param int    $notice_id   Target notice.
	 * @param string $csv_content Raw CSV bytes (UTF-8, with or without BOM).
	 * @param string $list_type   `preview` or `definitive`.
	 * @return array{ok: true, job_id: string, total: int}|array{ok: false, errors: list<string>}
	 */
	public static function ingest_job( int $notice_id, string $csv_content, string $list_type ) {
		return CsvStagingService::ingest_job( $notice_id, $csv_content, $list_type );
	}

	/**
	 * Phase 2 — SQL-validate the staged rows. {@see CsvStagingService::validate_job()}.
	 *
	 * @param string $job_id    Job identifier.
	 * @param int    $notice_id The notice the request names.
	 * @return array{ok: true, errors: list<string>, mismatches: list<array{line: int, candidate_id: int, fields: list<string>}>}|array{ok: false, errors: list<string>}
	 */
	public static function validate_job( string $job_id, int $notice_id ) {
		return CsvStagingService::validate_job( $job_id, $notice_id );
	}

	/**
	 * Phase 3 — promote one chunk of staged rows. {@see CsvStagingService::promote_batch()}.
	 *
	 * @param string $job_id               Job identifier.
	 * @param int    $notice_id            The notice the request names.
	 * @param int    $size                 Rows to process in this batch (clamped to 10–100).
	 * @param bool   $acknowledge_identity The operator accepted the identity mismatches (#2245).
	 * @return array{ok: true, processed: int, total: int, done: bool}|array{ok: false, errors: list<string>}
	 */
	public static function promote_batch( string $job_id, int $notice_id, int $size, bool $acknowledge_identity = false ) {
		return CsvStagingService::promote_batch( $job_id, $notice_id, $size, $acknowledge_identity );
	}

	/**
	 * Phase 4 — atomic swap of the staged list into the live table. {@see CsvStagingService::commit_job()}.
	 *
	 * @param string $job_id           Job identifier.
	 * @param int    $notice_id        The notice the request names.
	 * @param bool   $confirm_reimport The operator confirmed the comparison with the stored list (#2245).
	 * @return array{ok: true, inserted: int}|array{ok: false, errors: list<string>, diff?: Diff}
	 */
	public static function commit_job( string $job_id, int $notice_id, bool $confirm_reimport = false ) {
		return CsvStagingService::commit_job( $job_id, $notice_id, $confirm_reimport );
	}
}
