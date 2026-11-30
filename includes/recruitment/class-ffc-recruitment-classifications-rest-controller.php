<?php
/**
 * Recruitment Classifications REST Controller
 *
 * Domain controller for the `classifications/*` slice of the
 * `ffc/v1/recruitment` namespace, plus the CSV-import and
 * promote-preview routes that operate on a notice's classification
 * lists. Extracted from the original god-object
 * `RecruitmentRestController` (sprint S2 of #141).
 *
 * @package FreeFormCertificate\Recruitment
 * @since   6.0.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Recruitment;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST controller for the recruitment classifications slice.
 *
 * @phpstan-import-type Diff from RecruitmentReimportDiff
 */
final class RecruitmentClassificationsRestController {

	use RecruitmentRestSupportTrait;

	/** Namespace for all admin + candidate-self routes. */
	public const NAMESPACE = 'ffc/v1';

	/** Resource base. */
	private const REST_BASE = 'recruitment';

	/**
	 * Max accepted CSV upload size (#839 S9). Recruitment classifications are
	 * candidate rosters — a few MB even for large calls; the cap only bounds a
	 * memory-DoS from reading an arbitrarily large upload whole into a string
	 * with `file_get_contents`. The endpoints are already admin-gated, so this
	 * is defense-in-depth, not a hostile-input boundary.
	 */
	private const MAX_CSV_UPLOAD_BYTES = 10485760; // 10 MB.

	/**
	 * Hook callback for `rest_api_init`.
	 *
	 * @param string $ns The namespace to register under (#2994: `ffc/v1`, and the
	 *                   pre-7.0.0 `ffcertificate/v1` while its alias lasts).
	 * @phpstan-param non-falsy-string $ns
	 * @return void
	 */
	public function register_routes( string $ns = self::NAMESPACE ): void {
		$base = '/' . self::REST_BASE;

		register_rest_route(
			$ns,
			$base . '/notices/(?P<id>\d+)/classifications',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'list_classifications' ),
				'permission_callback' => array( $this, 'check_can_view_recruitment' ),
				'args'                => array(
					'list_type'    => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'adjutancy_id' => array(
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			$ns,
			$base . '/notices/(?P<id>\d+)/import',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'import_csv' ),
				'permission_callback' => array( $this, 'check_can_import_csv' ),
			)
		);

		// Batched import flow — staging-tables flow (V10).
		//
		// The admin edit page POSTs to /import-job/start (multipart,
		// the CSV travels once) → /import-job/validate (no body) →
		// /import-job/batch (JSON, loops until done) → /import-job/commit.
		//
		// Staging lives in ffc_recruitment_import_jobs +
		// ffc_recruitment_import_staging; the canonical schema is only
		// touched by the swap inside commit. See
		// `RecruitmentCsvImporter::ingest_job()` for the design notes.
		register_rest_route(
			$ns,
			$base . '/notices/(?P<id>\d+)/import-job/start',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'import_job_start' ),
				'permission_callback' => array( $this, 'check_can_import_csv' ),
			)
		);
		register_rest_route(
			$ns,
			$base . '/notices/(?P<id>\d+)/import-job/validate',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'import_job_validate' ),
				'permission_callback' => array( $this, 'check_can_import_csv' ),
				'args'                => array(
					'job_id' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
		register_rest_route(
			$ns,
			$base . '/notices/(?P<id>\d+)/import-job/batch',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'import_job_batch' ),
				'permission_callback' => array( $this, 'check_can_import_csv' ),
				'args'                => array(
					'job_id' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'size'   => array(
						'type'    => 'integer',
						'default' => RecruitmentCsvImporter::BATCH_SIZE_DEFAULT,
					),
				),
			)
		);
		register_rest_route(
			$ns,
			$base . '/notices/(?P<id>\d+)/import-job/commit',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'import_job_commit' ),
				'permission_callback' => array( $this, 'check_can_import_csv' ),
				'args'                => array(
					'job_id' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		register_rest_route(
			$ns,
			$base . '/notices/(?P<id>\d+)/promote-preview',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'promote_preview' ),
				'permission_callback' => array( $this, 'check_can_import_csv' ),
				'args'                => array(
					'mode' => array(
						'type'              => 'string',
						'required'          => true,
						'enum'              => array( 'snapshot', 'definitive_import' ),
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		// ── Classifications ─────────────────────────────────────────────
		register_rest_route(
			$ns,
			$base . '/classifications/(?P<id>\d+)/call',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'call_classification' ),
				'permission_callback' => array( $this, 'check_can_call_candidates' ),
				'args'                => array(
					'date_to_assume'      => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'time_to_assume'      => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'out_of_order_reason' => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'notes'               => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		register_rest_route(
			$ns,
			$base . '/classifications/bulk-call',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'bulk_call_classifications' ),
				'permission_callback' => array( $this, 'check_can_call_candidates' ),
			)
		);

		register_rest_route(
			$ns,
			$base . '/classifications/(?P<id>\d+)/status',
			array(
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => array( $this, 'change_classification_status' ),
				'permission_callback' => array( $this, 'check_can_call_candidates' ),
				'args'                => array(
					'status' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'reason' => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		register_rest_route(
			$ns,
			$base . '/classifications/(?P<id>\d+)/override-to-empty',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'override_classification_to_empty' ),
				'permission_callback' => array( $this, 'check_admin_cap' ),
				'args'                => array(
					'reason' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		register_rest_route(
			$ns,
			$base . '/classifications/(?P<id>\d+)/preview-status',
			array(
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => array( $this, 'change_classification_preview_status' ),
				'permission_callback' => array( $this, 'check_admin_cap' ),
				'args'                => array(
					'preview_status'    => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'preview_reason_id' => array(
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			$ns,
			$base . '/classifications/(?P<id>\d+)/adjutancy',
			array(
				'methods'             => \WP_REST_Server::EDITABLE,
				'callback'            => array( $this, 'change_classification_adjutancy' ),
				'permission_callback' => array( $this, 'check_admin_cap' ),
				'args'                => array(
					'adjutancy_id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			$ns,
			$base . '/classifications/(?P<id>\d+)',
			array(
				'methods'             => \WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'delete_classification' ),
				'permission_callback' => array( $this, 'check_can_delete_recruitment' ),
			)
		);

		register_rest_route(
			$ns,
			$base . '/classifications/(?P<id>\d+)/calls/(?P<call_id>\d+)/cancel',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'cancel_call' ),
				'permission_callback' => array( $this, 'check_can_call_candidates' ),
				'args'                => array(
					'reason' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		register_rest_route(
			$ns,
			$base . '/classifications/(?P<id>\d+)/calls/(?P<call_id>\d+)/resend-email',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'resend_call_email' ),
				'permission_callback' => array( $this, 'check_can_call_candidates' ),
			)
		);
	}

	/**
	 * GET /notices/{id}/classifications
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function list_classifications( \WP_REST_Request $request ): \WP_REST_Response {
		$id           = (int) $request->get_param( 'id' );
		$list_type    = $request->get_param( 'list_type' );
		$adjutancy_id = $request->get_param( 'adjutancy_id' );

		$rows = RecruitmentClassificationRepository::get_for_notice(
			$id,
			is_string( $list_type ) && '' !== $list_type ? $list_type : null,
			is_int( $adjutancy_id ) && $adjutancy_id > 0 ? $adjutancy_id : null
		);

		return new \WP_REST_Response( self::with_site_times( $rows ), 200 );
	}

	/**
	 * Validate an uploaded CSV before it is read whole into memory (#839 S9):
	 * extension allowlist + a hard size cap. Shared by the three import entry
	 * points (`import_csv`, `import_job_start`, definitive-import promote), which
	 * each `file_get_contents()` the upload — an unbounded read that a large
	 * upload could turn into a memory exhaustion.
	 *
	 * The browser-supplied MIME type is trivially spoofable, so the filename
	 * extension is the reliable signal for an admin upload (a `.csv` is plain
	 * text); the size cap is the real DoS guard. Returns a 400/413 `WP_Error`
	 * on rejection, or `null` when the upload is acceptable.
	 *
	 * @param array<string, mixed> $file The `$_FILES['csv_file']` entry.
	 * @return \WP_Error|null
	 */
	private function validate_csv_upload( array $file ): ?\WP_Error {
		$name = isset( $file['name'] ) && is_string( $file['name'] ) ? $file['name'] : '';
		$ext  = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, array( 'csv', 'txt' ), true ) ) {
			return new \WP_Error(
				'recruitment_csv_file_type',
				__( 'Only .csv files are accepted.', 'ffcertificate' ),
				array( 'status' => 400 )
			);
		}

		$size = isset( $file['size'] ) && is_numeric( $file['size'] ) ? (int) $file['size'] : 0;
		if ( $size <= 0 && isset( $file['tmp_name'] ) && is_string( $file['tmp_name'] ) ) {
			$on_disk = filesize( $file['tmp_name'] );
			$size    = false !== $on_disk ? $on_disk : 0;
		}
		if ( $size > self::MAX_CSV_UPLOAD_BYTES ) {
			return new \WP_Error(
				'recruitment_csv_file_too_large',
				sprintf(
					/* translators: %s: human-readable maximum upload size (e.g. "10 MB"). */
					__( 'CSV file is too large (max %s).', 'ffcertificate' ),
					size_format( self::MAX_CSV_UPLOAD_BYTES )
				),
				array( 'status' => 413 )
			);
		}

		return null;
	}

	/**
	 * POST /notices/{id}/import
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function import_csv( \WP_REST_Request $request ) {
		$id    = (int) $request->get_param( 'id' );
		$files = $request->get_file_params();

		/**
		 * The stub types $_FILES tmp_name as string, but PHP makes it an array on
		 * a multi-file upload field — the guard is real.
		 *
		 * @phpstan-ignore booleanNot.alwaysFalse
		 */
		if ( ! isset( $files['csv_file']['tmp_name'] ) || ! is_string( $files['csv_file']['tmp_name'] ) ) {
			return new \WP_Error(
				'recruitment_csv_file_missing',
				__( 'CSV file is required.', 'ffcertificate' ),
				array( 'status' => 400 )
			);
		}

		$upload_error = $this->validate_csv_upload( (array) $files['csv_file'] );
		if ( null !== $upload_error ) {
			return $upload_error;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local upload tmp file; wp_remote_get is for HTTP only.
		$content = file_get_contents( $files['csv_file']['tmp_name'] );
		if ( false === $content ) {
			return new \WP_Error(
				'recruitment_csv_file_unreadable',
				__( 'Could not read CSV file.', 'ffcertificate' ),
				array( 'status' => 400 )
			);
		}

		$result = RecruitmentCsvImporter::import_preview( $id, $content, $this->acknowledged_identity( $request ), $this->confirmed_reimport( $request ) );

		if ( ! empty( $result['mismatches'] ) ) {
			return $this->identity_mismatch_error( $result['mismatches'] );
		}
		if ( isset( $result['diff'] ) ) {
			return $this->reimport_diff_error( $result['diff'] );
		}
		if ( ! $result['success'] ) {
			return $this->wp_error_from_envelope( $result['errors'], 400 );
		}

		return new \WP_REST_Response( $result, 200 );
	}

	/**
	 * POST /notices/{id}/import-job/start
	 *
	 * Multipart upload — same envelope as /import. Reads the CSV file
	 * once, parses + validates it, stages a job, returns { job_id, total }.
	 * The batched flow (start → loop batch → commit) replaces the single
	 * /import call when the operator's CSV is large enough to risk a
	 * gateway timeout.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function import_job_start( \WP_REST_Request $request ) {
		$id    = (int) $request->get_param( 'id' );
		$files = $request->get_file_params();

		/**
		 * The stub types $_FILES tmp_name as string, but PHP makes it an array on
		 * a multi-file upload field — the guard is real.
		 *
		 * @phpstan-ignore booleanNot.alwaysFalse
		 */
		if ( ! isset( $files['csv_file']['tmp_name'] ) || ! is_string( $files['csv_file']['tmp_name'] ) ) {
			return new \WP_Error(
				'recruitment_csv_file_missing',
				__( 'CSV file is required.', 'ffcertificate' ),
				array( 'status' => 400 )
			);
		}

		$upload_error = $this->validate_csv_upload( (array) $files['csv_file'] );
		if ( null !== $upload_error ) {
			return $upload_error;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local upload tmp file.
		$content = file_get_contents( $files['csv_file']['tmp_name'] );
		if ( false === $content ) {
			return new \WP_Error(
				'recruitment_csv_file_unreadable',
				__( 'Could not read CSV file.', 'ffcertificate' ),
				array( 'status' => 400 )
			);
		}

		$result = RecruitmentCsvImporter::ingest_job( $id, $content, 'preview' );
		if ( ! $result['ok'] ) {
			return $this->wp_error_from_envelope( $result['errors'], 400 );
		}

		return new \WP_REST_Response( $result, 200 );
	}

	/**
	 * POST /notices/{id}/import-job/validate
	 *
	 * Phase 2 — runs the SQL `GROUP BY` validation passes against the
	 * staged rows. Returns the per-line error list (possibly empty).
	 * The job's status moves to `validated` on a clean pass or
	 * `invalid` when errors come back; staging is preserved either way.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function import_job_validate( \WP_REST_Request $request ) {
		$job_id = (string) $request->get_param( 'job_id' );

		$result = RecruitmentCsvImporter::validate_job( $job_id, (int) $request->get_param( 'id' ) );
		if ( ! $result['ok'] ) {
			return $this->wp_error_from_envelope( $result['errors'], 400 );
		}

		// Rows that differ from the stored candidate: the client asks the
		// operator, then sends acknowledge_identity with each batch (#2245).
		$result['mismatch_messages'] = RecruitmentImportIdentityCheck::messages( $result['mismatches'] );

		// Even on a clean validate we return 200 with `errors: []` so
		// the JS-side can branch on length without an extra HTTP code.
		return new \WP_REST_Response( $result, 200 );
	}

	/**
	 * POST /notices/{id}/import-job/batch
	 *
	 * Phase 3 — promotes the next `size` staged rows through
	 * upsert_candidate(), persisting the resolved candidate_id back on
	 * the staging row. Loops until `done: true`.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function import_job_batch( \WP_REST_Request $request ) {
		$job_id = (string) $request->get_param( 'job_id' );
		$size   = (int) $request->get_param( 'size' );
		if ( $size <= 0 ) {
			$size = RecruitmentCsvImporter::BATCH_SIZE_DEFAULT;
		}

		$result = RecruitmentCsvImporter::promote_batch( $job_id, (int) $request->get_param( 'id' ), $size, $this->acknowledged_identity( $request ) );
		if ( ! $result['ok'] ) {
			return $this->wp_error_from_envelope( $result['errors'], 400 );
		}

		return new \WP_REST_Response( $result, 200 );
	}

	/**
	 * POST /notices/{id}/import-job/commit
	 *
	 * Phase 4 — atomic swap of the staged classifications into the
	 * canonical `ffc_recruitment_classification` table. One short
	 * transaction; rollback on failure preserves both the prior live
	 * list and the staging rows for a retry.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function import_job_commit( \WP_REST_Request $request ) {
		$job_id = (string) $request->get_param( 'job_id' );

		$result = RecruitmentCsvImporter::commit_job( $job_id, (int) $request->get_param( 'id' ), $this->confirmed_reimport( $request ) );
		if ( ! $result['ok'] && isset( $result['diff'] ) ) {
			return $this->reimport_diff_error( $result['diff'] );
		}
		if ( ! $result['ok'] ) {
			return $this->wp_error_from_envelope( $result['errors'], 400 );
		}

		return new \WP_REST_Response( $result, 200 );
	}

	/**
	 * POST /notices/{id}/promote-preview
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function promote_preview( \WP_REST_Request $request ) {
		$id   = (int) $request->get_param( 'id' );
		$mode = (string) $request->get_param( 'mode' );

		if ( 'snapshot' === $mode ) {
			$result = RecruitmentPromotionService::snapshot_to_definitive( $id );
			if ( ! $result['success'] ) {
				return $this->wp_error_from_envelope( $result['errors'], 409 );
			}
			return new \WP_REST_Response( $result, 200 );
		}

		// definitive_import mode requires an uploaded CSV.
		$files = $request->get_file_params();
		/**
		 * The stub types $_FILES tmp_name as string, but PHP makes it an array on
		 * a multi-file upload field — the guard is real.
		 *
		 * @phpstan-ignore booleanNot.alwaysFalse
		 */
		if ( ! isset( $files['csv_file']['tmp_name'] ) || ! is_string( $files['csv_file']['tmp_name'] ) ) {
			return new \WP_Error(
				'recruitment_csv_file_missing',
				__( 'CSV file is required for definitive_import mode.', 'ffcertificate' ),
				array( 'status' => 400 )
			);
		}

		$upload_error = $this->validate_csv_upload( (array) $files['csv_file'] );
		if ( null !== $upload_error ) {
			return $upload_error;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local upload tmp file; wp_remote_get is for HTTP only.
		$content = file_get_contents( $files['csv_file']['tmp_name'] );
		if ( false === $content ) {
			return new \WP_Error(
				'recruitment_csv_file_unreadable',
				__( 'Could not read CSV file.', 'ffcertificate' ),
				array( 'status' => 400 )
			);
		}

		// The importer refuses a notice that is not `preliminary` or already
		// has calls, and promotes it in the same transaction (#2245).
		$result = RecruitmentCsvImporter::import_definitive( $id, $content, $this->acknowledged_identity( $request ), $this->confirmed_reimport( $request ) );
		if ( ! empty( $result['mismatches'] ) ) {
			return $this->identity_mismatch_error( $result['mismatches'] );
		}
		if ( isset( $result['diff'] ) ) {
			return $this->reimport_diff_error( $result['diff'] );
		}
		if ( ! $result['success'] ) {
			// A notice in the wrong state is a conflict; a bad file is not.
			$code     = (string) ( $result['errors'][0] ?? '' );
			$conflict = in_array( $code, array( 'recruitment_definitive_import_requires_preliminary', 'recruitment_definitive_import_requires_preliminary_list', 'recruitment_definitive_import_blocked_by_calls', 'recruitment_transition_race_lost' ), true )
				|| 0 === strpos( $code, 'recruitment_invalid_transition' );
			return $this->wp_error_from_envelope( $result['errors'], $conflict ? 409 : 400 );
		}

		RecruitmentActivityLogger::notice_promoted( $id, 'definitive_import', 0 );

		return new \WP_REST_Response( $result, 200 );
	}

	/**
	 * Whether the request carries the operator's acknowledgement of the
	 * identity mismatches (#2245).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool
	 */
	private function acknowledged_identity( \WP_REST_Request $request ): bool {
		return true === filter_var( $request->get_param( 'acknowledge_identity' ), FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * Whether the request carries the operator's confirmation of the
	 * comparison with the list it replaces (#2245).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool
	 */
	private function confirmed_reimport( \WP_REST_Request $request ): bool {
		return true === filter_var( $request->get_param( 'confirm_reimport' ), FILTER_VALIDATE_BOOLEAN );
	}

	/**
	 * The 409 an import answers while the comparison with the stored list
	 * waits for the operator. Nothing was written.
	 *
	 * @param array $diff From {@see RecruitmentReimportDiff::compute()}.
	 * @phpstan-param Diff $diff
	 * @return \WP_Error
	 */
	private function reimport_diff_error( array $diff ): \WP_Error {
		$messages = RecruitmentReimportDiff::messages( $diff );
		return new \WP_Error(
			RecruitmentReimportDiff::CONFIRM_CODE,
			RecruitmentErrorMessages::translate( RecruitmentReimportDiff::CONFIRM_CODE ),
			array(
				'status'        => 409,
				'diff_summary'  => $messages['summary'],
				'diff_messages' => $messages['lines'],
			)
		);
	}

	/**
	 * The 409 an import answers while identity mismatches wait for the
	 * operator. It names lines, fields and candidate IDs, never values.
	 *
	 * @param list<array{line: int, candidate_id: int, fields: list<string>}> $mismatches Mismatches.
	 * @return \WP_Error
	 */
	private function identity_mismatch_error( array $mismatches ): \WP_Error {
		return new \WP_Error(
			RecruitmentImportIdentityCheck::MISMATCH_CODE,
			RecruitmentErrorMessages::translate( RecruitmentImportIdentityCheck::MISMATCH_CODE ),
			array(
				'status'            => 409,
				'mismatches'        => $mismatches,
				'mismatch_messages' => RecruitmentImportIdentityCheck::messages( $mismatches ),
			)
		);
	}

	/**
	 * POST /classifications/{id}/call
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function call_classification( \WP_REST_Request $request ) {
		$id           = (int) $request->get_param( 'id' );
		$reason_raw   = (string) ( $request->get_param( 'out_of_order_reason' ) ?? '' );
		$notes_raw    = (string) ( $request->get_param( 'notes' ) ?? '' );
		$reason_param = '' === $reason_raw ? null : $reason_raw;
		$notes_param  = '' === $notes_raw ? null : $notes_raw;

		$result = RecruitmentCallService::call_single(
			$id,
			(string) $request->get_param( 'date_to_assume' ),
			(string) $request->get_param( 'time_to_assume' ),
			get_current_user_id(),
			$reason_param,
			$notes_param,
			$this->notify_email_param( $request )
		);

		if ( ! $result['success'] ) {
			return $this->wp_error_from_envelope( $result['errors'], 409 );
		}

		return new \WP_REST_Response( $result, 201 );
	}

	/**
	 * POST /classifications/bulk-call
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function bulk_call_classifications( \WP_REST_Request $request ) {
		$ids_raw = $request->get_param( 'classification_ids' );
		if ( ! is_array( $ids_raw ) || empty( $ids_raw ) ) {
			return new \WP_Error(
				'recruitment_bulk_call_empty_id_list',
				'',
				array( 'status' => 400 )
			);
		}

		$ids = array_values( array_filter( array_map( 'intval', $ids_raw ) ) );

		$reasons_raw = $request->get_param( 'out_of_order_reasons' );
		$reasons     = is_array( $reasons_raw ) ? array_map( 'sanitize_text_field', $reasons_raw ) : array();

		$notes_raw   = (string) ( $request->get_param( 'notes' ) ?? '' );
		$notes_param = '' === $notes_raw ? null : $notes_raw;

		$result = RecruitmentCallService::call_bulk(
			$ids,
			(string) $request->get_param( 'date_to_assume' ),
			(string) $request->get_param( 'time_to_assume' ),
			get_current_user_id(),
			$reasons,
			$notes_param,
			$this->notify_email_param( $request )
		);

		if ( ! $result['success'] ) {
			$error = $this->wp_error_from_envelope( $result['errors'], 409 );
			// The batch names the row it stopped at, then why: say both in
			// words rather than the marker code (#2245).
			if ( 0 === strpos( (string) $result['errors'][0], 'recruitment_bulk_call_failed_at_classification' ) && isset( $result['errors'][1] ) ) {
				return new \WP_Error(
					$error->get_error_code(),
					RecruitmentErrorMessages::translate( 'recruitment_bulk_call_failed_at_classification' ) . ' ' . RecruitmentErrorMessages::translate( $result['errors'][1] ),
					$error->get_error_data()
				);
			}
			return $error;
		}

		return new \WP_REST_Response( $result, 201 );
	}

	/**
	 * Read the per-call "notify by email" opt-in from the request.
	 *
	 * Returns null when the parameter is absent, so the dispatcher applies
	 * the configured `email_mode` (only `ask` mode consults the opt-in). In
	 * `ask` mode a checked box posts a truthy value; unchecked posts nothing,
	 * which resolves to "don't send". Issue #794.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|null
	 */
	private function notify_email_param( \WP_REST_Request $request ): ?bool {
		$raw = $request->get_param( 'notify_email' );
		if ( null === $raw ) {
			return null;
		}
		// Mirror rest_sanitize_boolean semantics without its templated return
		// type (which PHPStan can't resolve from a mixed param): the string
		// 'false' / '0' / '' are falsey, everything else coerces normally.
		if ( is_string( $raw ) ) {
			$lower = strtolower( $raw );
			if ( 'false' === $lower || '0' === $lower || '' === $lower ) {
				return false;
			}
		}
		return (bool) $raw;
	}

	/**
	 * PATCH /classifications/{id}/status
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function change_classification_status( \WP_REST_Request $request ) {
		$id     = (int) $request->get_param( 'id' );
		$reason = $request->get_param( 'reason' );
		$status = (string) $request->get_param( 'status' );

		// A call and its end belong to the call routes (#2245): `called` set
		// here created no call row and skipped the queue rule, and `empty`
		// left the call active, so its `.ics` still downloaded, "My calls"
		// still showed the date and the next call made a second one.
		if ( 'called' === $status ) {
			return $this->wp_error_from_envelope( array( 'recruitment_status_called_requires_call' ), 409 );
		}
		if ( 'empty' === $status ) {
			return $this->wp_error_from_envelope( array( 'recruitment_status_empty_requires_cancel' ), 409 );
		}

		$result = RecruitmentClassificationStateMachine::transition_to(
			$id,
			$status,
			is_string( $reason ) ? $reason : null
		);
		if ( ! $result['success'] ) {
			return $this->wp_error_from_envelope( $result['errors'], 409 );
		}

		return new \WP_REST_Response( $result, 200 );
	}

	/**
	 * POST /classifications/{id}/override-to-empty
	 *
	 * Admin escape hatch (#Item 8): force a `hired`/`withdrew`/`not_shown`
	 * classification back to `empty`, undoing a realized decision. Bypasses
	 * the terminal guard and the reopen-freeze; the mandatory `reason` is
	 * audited as a privileged override event. Reopening the vacancy and
	 * restoring the candidate's queue position fall out of the status flip
	 * (see {@see RecruitmentClassificationStateMachine::admin_override_to_empty}).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function override_classification_to_empty( \WP_REST_Request $request ) {
		$id     = (int) $request->get_param( 'id' );
		$reason = (string) $request->get_param( 'reason' );
		$result = RecruitmentClassificationStateMachine::admin_override_to_empty( $id, $reason );
		if ( ! $result['success'] ) {
			return $this->wp_error_from_envelope( $result['errors'], 409 );
		}

		return new \WP_REST_Response( $result, 200 );
	}

	/**
	 * PATCH /classifications/{id}/preview-status — set the preliminary
	 * list's visual status (and optional reason). Visual-only — never
	 * touches the §5.2 state machine on the definitive list.
	 *
	 * Validates:
	 *   - the classification exists and is `list_type='preview'`
	 *   - `preview_status` is a known enum value
	 *   - the reason (if any) exists in the catalog AND its `applies_to`
	 *     covers the requested status
	 *   - if the per-status `preview_reason_required_*` flag is set in
	 *     Settings, the reason must be supplied
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function change_classification_preview_status( \WP_REST_Request $request ) {
		$id             = (int) $request->get_param( 'id' );
		$preview_status = (string) $request->get_param( 'preview_status' );
		$reason_id_raw  = $request->get_param( 'preview_reason_id' );
		$reason_id      = is_numeric( $reason_id_raw ) ? (int) $reason_id_raw : 0;

		$cls = RecruitmentClassificationRepository::get_by_id( $id );
		if ( null === $cls ) {
			return new \WP_Error( 'recruitment_classification_not_found', RecruitmentErrorMessages::translate( 'recruitment_classification_not_found' ), array( 'status' => 404 ) );
		}
		if ( 'preview' !== (string) $cls->list_type ) {
			return new \WP_Error( 'recruitment_preview_status_only_on_preview_list', __( 'Preliminary status can only be set on classifications in the preview list.', 'ffcertificate' ), array( 'status' => 409 ) );
		}
		$notice = RecruitmentNoticeReader::get_by_id( (int) $cls->notice_id );
		if ( null === $notice || ! RecruitmentNoticeLocks::allows( RecruitmentNoticeLocks::PREVIEW_MARKS, (string) $notice->status ) ) {
			return new \WP_Error( 'recruitment_preview_status_locked', RecruitmentErrorMessages::translate( 'recruitment_preview_status_locked' ), array( 'status' => 409 ) );
		}

		$valid_statuses = array( 'empty', 'denied', 'granted', 'appeal_denied', 'appeal_granted' );
		if ( ! in_array( $preview_status, $valid_statuses, true ) ) {
			return new \WP_Error( 'recruitment_preview_status_invalid', RecruitmentErrorMessages::translate( 'recruitment_preview_status_invalid' ), array( 'status' => 400 ) );
		}

		// 'empty' clears any pre-existing reason — operators reset by
		// flipping the dropdown back to "no decision".
		if ( 'empty' === $preview_status ) {
			$reason_id = 0;
		}

		$settings = RecruitmentSettings::all();
		if ( 'empty' !== $preview_status ) {
			$required_key = 'preview_reason_required_' . $preview_status;
			$required     = ! empty( $settings[ $required_key ] );
			if ( $required && $reason_id <= 0 ) {
				return new \WP_Error( 'recruitment_preview_reason_required', __( 'A reason is required for this preliminary status.', 'ffcertificate' ), array( 'status' => 400 ) );
			}
		}

		if ( $reason_id > 0 ) {
			$reason = RecruitmentReasonReader::get_by_id( $reason_id );
			if ( null === $reason ) {
				return new \WP_Error( 'recruitment_preview_reason_not_found', RecruitmentErrorMessages::translate( 'recruitment_preview_reason_not_found' ), array( 'status' => 404 ) );
			}
			$applies = RecruitmentReasonReader::decode_applies_to( (string) ( $reason->applies_to ?? '' ) );
			if ( ! in_array( $preview_status, $applies, true ) ) {
				return new \WP_Error( 'recruitment_preview_reason_status_mismatch', __( 'This reason cannot be used with the chosen preliminary status.', 'ffcertificate' ), array( 'status' => 400 ) );
			}
		}

		$ok = RecruitmentClassificationRepository::set_preview_status( $id, $preview_status, $reason_id > 0 ? $reason_id : null );
		if ( ! $ok ) {
			return new \WP_Error( 'recruitment_preview_status_update_failed', RecruitmentErrorMessages::translate( 'recruitment_preview_status_update_failed' ), array( 'status' => 400 ) );
		}

		return new \WP_REST_Response( self::with_site_times( RecruitmentClassificationRepository::get_by_id( $id ) ), 200 );
	}

	/**
	 * PATCH /classifications/{id}/adjutancy — swap a classification's
	 * adjutancy_id. Issue #331 "Edit estendido".
	 *
	 * Validates:
	 *   - the classification exists
	 *   - the new adjutancy exists AND is attached to the classification's
	 *     notice via the `notice_adjutancy` junction (otherwise we'd
	 *     orphan the classification from the notice's effective set)
	 *   - the new adjutancy differs from the current one (no-op detected
	 *     upfront so we don't emit a misleading audit row)
	 *
	 * Surfaces failures as WP_Error with 4xx + a stable code so the
	 * frontend can branch on the reason.
	 *
	 * @since 6.6.2
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function change_classification_adjutancy( \WP_REST_Request $request ) {
		$id               = (int) $request->get_param( 'id' );
		$new_adjutancy_id = (int) $request->get_param( 'adjutancy_id' );

		if ( $new_adjutancy_id <= 0 ) {
			return new \WP_Error( 'ffc_invalid_adjutancy', __( 'A valid adjutancy_id is required.', 'ffcertificate' ), array( 'status' => 400 ) );
		}

		$cls = RecruitmentClassificationRepository::get_by_id( $id );
		if ( null === $cls ) {
			return new \WP_Error( 'ffc_classification_not_found', __( 'Classification not found.', 'ffcertificate' ), array( 'status' => 404 ) );
		}

		// A published definitive list, and a closed notice, keep each row
		// under the adjutancy it was published with (#2245).
		$notice = RecruitmentNoticeReader::get_by_id( (int) $cls->notice_id );
		if ( null === $notice || ! RecruitmentNoticeLocks::allows( RecruitmentNoticeLocks::ROW_ADJUTANCY, (string) $notice->status ) ) {
			return new \WP_Error( 'recruitment_row_adjutancy_locked', RecruitmentErrorMessages::translate( 'recruitment_row_adjutancy_locked' ), array( 'status' => 409 ) );
		}

		$current_adjutancy = (int) $cls->adjutancy_id;
		if ( $current_adjutancy === $new_adjutancy_id ) {
			return new \WP_Error( 'ffc_classification_adjutancy_unchanged', __( 'New adjutancy is the same as the current one.', 'ffcertificate' ), array( 'status' => 409 ) );
		}

		$notice_id = (int) $cls->notice_id;
		if ( ! RecruitmentNoticeAdjutancyRepository::is_attached( $notice_id, $new_adjutancy_id ) ) {
			return new \WP_Error(
				'ffc_classification_adjutancy_not_attached_to_notice',
				__( 'The selected adjutancy is not attached to this notice.', 'ffcertificate' ),
				array( 'status' => 409 )
			);
		}

		if ( ! RecruitmentClassificationRepository::set_adjutancy( $id, $new_adjutancy_id ) ) {
			return new \WP_Error( 'ffc_classification_adjutancy_update_failed', __( 'Could not update the classification.', 'ffcertificate' ), array( 'status' => 500 ) );
		}

		RecruitmentActivityLogger::classification_adjutancy_changed( $id, $current_adjutancy, $new_adjutancy_id );

		return new \WP_REST_Response(
			array(
				'success'           => true,
				'classification_id' => $id,
				'from'              => $current_adjutancy,
				'to'                => $new_adjutancy_id,
			),
			200
		);
	}

	/**
	 * DELETE /classifications/{id}
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_classification( \WP_REST_Request $request ) {
		$id     = (int) $request->get_param( 'id' );
		$result = RecruitmentDeleteService::delete_classification( $id );
		if ( ! $result['success'] ) {
			return $this->wp_error_from_envelope_with_blocked( $result, 409 );
		}
		return new \WP_REST_Response( $result, 200 );
	}

	/**
	 * POST /classifications/{id}/calls/{call_id}/cancel
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function cancel_call( \WP_REST_Request $request ) {
		$call_id = (int) $request->get_param( 'call_id' );

		// An Operator ends the calls they made; a Manager ends any (#2245).
		if ( ! current_user_can( 'ffc_manage_recruitment' ) ) {
			$call = RecruitmentCallReader::get_by_id( $call_id );
			if ( null !== $call && get_current_user_id() !== (int) $call->created_by ) {
				return $this->wp_error_from_envelope( array( 'recruitment_call_not_yours' ), 403 );
			}
		}

		$result = RecruitmentCallService::cancel_call(
			$call_id,
			(string) $request->get_param( 'reason' ),
			get_current_user_id(),
			(int) $request->get_param( 'id' ),
			$this->notify_email_param( $request )
		);
		if ( ! $result['success'] ) {
			return $this->wp_error_from_envelope( $result['errors'], 409 );
		}
		return new \WP_REST_Response( $result, 200 );
	}

	/**
	 * POST /classifications/{id}/calls/{call_id}/resend-email
	 *
	 * Sends the call's convocation e-mail again and records the outcome
	 * (#2694). Refused for a call of another classification, a cancelled
	 * call and a call whose date to assume is over, which is never e-mailed.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function resend_call_email( \WP_REST_Request $request ) {
		$call = RecruitmentCallReader::get_by_id( (int) $request->get_param( 'call_id' ) );
		if ( null === $call || (int) $call->classification_id !== (int) $request->get_param( 'id' ) ) {
			return $this->wp_error_from_envelope( array( 'recruitment_call_not_found' ), 404 );
		}
		if ( null !== $call->cancelled_at ) {
			return $this->wp_error_from_envelope( array( 'recruitment_call_cancelled_no_email' ), 409 );
		}
		if ( RecruitmentCallService::is_past( (string) $call->date_to_assume, (string) $call->time_to_assume ) ) {
			return $this->wp_error_from_envelope( array( 'recruitment_call_past_no_email' ), 409 );
		}

		$sent = RecruitmentCallMailQueue::deliver( (int) $call->id );
		RecruitmentActivityLogger::call_email_resent( (int) $call->id, $sent );

		return new \WP_REST_Response( array( 'sent' => $sent ), 200 );
	}
}
