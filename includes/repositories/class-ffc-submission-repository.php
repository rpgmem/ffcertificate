<?php
/**
 * Submission Repository
 * Handles all database operations for submissions
 *
 * Since the #563 backlog read/write split (A6) this class is a thin façade:
 * domain reads live in {@see SubmissionReader}, domain writes in
 * {@see SubmissionWriter}. The generic CRUD (findById/findAll/insert/update/
 * delete/count/transactions) inherited from {@see AbstractRepository} stays here
 * so existing callers that use it directly are unaffected. The façade, reader and
 * writer all bind the same global $wpdb, so transactions and locks remain
 * coherent.
 *
 * Design note (#563 B3-A): unlike the static repository façades (retired in
 * B3-A), this instance façade is kept by design — it is the transactional
 * aggregate root (read → write → commit on the one shared $wpdb the façade,
 * reader and writer all bind), so it must NOT be retired into separate
 * reader/writer call sites.
 *
 * V3.3.0: Added strict types and type hints for better code safety
 * v3.2.0: Migrated to namespace
 * v3.0.2: Fixed search to work with encrypted data (removed data_encrypted LIKE, added auth_code/magic_token search)
 * v3.0.1: Added methods for CSV export
 *
 * @package FreeFormCertificate\Repositories
 * @since 3.0.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Repositories;

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

/**
 * Public façade over {@see SubmissionReader} + {@see SubmissionWriter}.
 */
class SubmissionRepository extends AbstractRepository {

	/**
	 * Read-side collaborator.
	 *
	 * @var SubmissionReader
	 */
	private SubmissionReader $reader;

	/**
	 * Write-side collaborator.
	 *
	 * @var SubmissionWriter
	 */
	private SubmissionWriter $writer;

	/**
	 * Constructor — wires up the read/write collaborators.
	 */
	public function __construct() {
		parent::__construct();
		$this->reader = new SubmissionReader();
		$this->writer = new SubmissionWriter();
	}

	/**
	 * Submissions table name, with the current site prefix.
	 *
	 * Static accessor for callers that don't hold a repository instance — the
	 * relocation target for the former `Core\Utils::get_submissions_table()`
	 * (#563 Sprint 5 phase 2). Works correctly on Multisite (per-site prefix).
	 *
	 * @since 6.12.0
	 * @return string Fully-prefixed table name.
	 */
	public static function get_submissions_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'ffc_submissions';
	}

	/**
	 * Get table name.
	 *
	 * @return string
	 */
	protected function get_table_name(): string {
		return self::get_submissions_table();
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
	 * {@inheritDoc}
	 *
	 * @return array<string, string>
	 */
	protected function alternate_cache_keys(): array {
		return SubmissionReader::LOOKUP_CACHE_KEYS;
	}

	/**
	 * Get allowed order columns.
	 *
	 * @return array<int, string>
	 */
	protected function get_allowed_order_columns(): array {
		return array( 'id', 'form_id', 'auth_code', 'status', 'submission_date', 'created_at', 'updated_at' );
	}

	// ─────────────────────────────────────────────.
	// Reads — delegate to SubmissionReader.
	// ─────────────────────────────────────────────.

	/**
	 * Audit: submissions whose `user_id` points to a WP user that no longer
	 * exists (orphaned link after the user was deleted). Read-only.
	 *
	 * @param int $limit Max rows.
	 * @return array<int, array<string, mixed>>
	 */
	public function find_orphan_user_links( int $limit = 50 ): array {
		return ( new SubmissionIdentityAudit() )->find_orphan_user_links( $limit );
	}

	/**
	 * Audit: WP users linked to submissions carrying more than one distinct
	 * `cpf_hash` (or `rf_hash`). Read-only.
	 *
	 * @param int $limit Max rows.
	 * @return array<int, array<string, mixed>>
	 */
	public function find_users_with_multiple_identities( int $limit = 50 ): array {
		return ( new SubmissionIdentityAudit() )->find_users_with_multiple_identities( $limit );
	}

	/**
	 * Audit: unlinked submissions whose `cpf_hash` matches a linked one. Read-only.
	 *
	 * @param int $limit Max rows.
	 * @return array<int, array<string, mixed>>
	 */
	public function find_unlinked_with_matching_identity( int $limit = 50 ): array {
		return ( new SubmissionIdentityAudit() )->find_unlinked_with_matching_identity( $limit );
	}

	/**
	 * Audit: a single `cpf_hash` shared across more than one linked `user_id`. Read-only.
	 *
	 * @param int $limit Max rows.
	 * @return array<int, array<string, mixed>>
	 */
	public function find_shared_identities( int $limit = 50 ): array {
		return ( new SubmissionIdentityAudit() )->find_shared_identities( $limit );
	}

	/**
	 * Find by auth code
	 *
	 * @param string $auth_code Auth code.
	 * @return array<string, mixed>|null
	 */
	public function findByAuthCode( string $auth_code ) {
		return $this->reader->findByAuthCode( $auth_code );
	}

	/**
	 * Find by magic token
	 *
	 * @param string $token Token.
	 * @return array<string, mixed>|null
	 */
	public function findByToken( string $token ) {
		return $this->reader->findByToken( $token );
	}

	/**
	 * Get a batch of submissions for export using cursor-based pagination.
	 *
	 * @since 5.0.0
	 * @param array<int, int>|null $form_ids  Form IDs filter (null = all forms).
	 * @param string|null          $status    Status filter.
	 * @param int                  $cursor_id Cursor: fetch rows with id < this value.
	 * @param int                  $limit     Batch size.
	 * @return array<int, array<string, mixed>>
	 */
	public function getExportBatch( ?array $form_ids, ?string $status, int $cursor_id, int $limit ): array {
		return $this->reader->getExportBatch( $form_ids, $status, $cursor_id, $limit );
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
		return $this->reader->getExportKeysBatch( $form_ids, $status, $cursor_id, $limit );
	}

	/**
	 * How many submissions a form holds outside the trash (#2241).
	 *
	 * @param int $form_id Form ID.
	 * @return int
	 */
	public function countLiveByForm( int $form_id ): int {
		return $this->reader->countLiveByForm( $form_id );
	}

	/**
	 * How many rows each form holds, every status included (#2338).
	 *
	 * @return array<int, int> Row count by form ID.
	 */
	public function countAllByForm(): array {
		return $this->reader->countAllByForm();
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
		return $this->reader->countForExport( $form_ids, $status );
	}

	/**
	 * Count published submissions made at or after a moment.
	 *
	 * @since 6.35.0
	 * @param int $since Unix UTC timestamp, inclusive.
	 * @return int
	 */
	public function countPublishedSince( int $since ): int {
		return $this->reader->countPublishedSince( $since );
	}

	/**
	 * Check if any submission has edit information.
	 *
	 * @return bool True if edited_at column exists and has data
	 */
	public function hasEditInfo(): bool {
		return $this->reader->hasEditInfo();
	}

	/**
	 * Find with pagination and filters.
	 *
	 * @param array<string, mixed> $args Arguments.
	 * @return array<string, mixed>
	 */
	public function findPaginated( array $args = array() ): array {
		return $this->reader->findPaginated( $args );
	}

	/**
	 * Count by status.
	 *
	 * @return array<string, int>
	 */
	public function countByStatus(): array {
		return $this->reader->countByStatus();
	}

	/**
	 * Fetch a single submission's `magic_token` column.
	 *
	 * @since 6.6.2
	 * @param int $submission_id Submission row ID.
	 * @return string|null
	 */
	public function findMagicTokenById( int $submission_id ): ?string {
		return $this->reader->findMagicTokenById( $submission_id );
	}

	/**
	 * Count submissions matching `(form_id, cpf_hash)`.
	 *
	 * @since 6.6.2
	 * @param int    $form_id  Form ID.
	 * @param string $cpf_hash SHA-256 hash of the CPF digits.
	 * @return int Always >= 0.
	 */
	public function countByFormAndCpfHash( int $form_id, string $cpf_hash ): int {
		return $this->reader->countByFormAndCpfHash( $form_id, $cpf_hash );
	}

	/**
	 * Count submissions matching `(form_id, rf_hash)`.
	 *
	 * @param int    $form_id Form ID.
	 * @param string $rf_hash SHA-256 hash of the RF digits.
	 * @return int
	 */
	public function countByFormAndRfHash( int $form_id, string $rf_hash ): int {
		return $this->reader->countByFormAndRfHash( $form_id, $rf_hash );
	}

	/**
	 * The latest submission of a form for a CPF/RF or ticket.
	 *
	 * @since 6.43.0
	 * @param int       $form_id   Form ID.
	 * @param string    $cpf_rf    CPF/RF as typed.
	 * @param string    $ticket    Normalised ticket code.
	 * @param bool|null $encrypted Whether the install encrypts; read from Encryption when null.
	 * @return object|null
	 */
	public function findForReprint( int $form_id, string $cpf_rf, string $ticket = '', ?bool $encrypted = null ): ?object {
		return $this->reader->findForReprint( $form_id, $cpf_rf, $ticket, $encrypted );
	}

	/**
	 * A user's newest certificate issued since a moment.
	 *
	 * @param int $user_id User.
	 * @param int $since   Unix time.
	 * @return array{id: int, form_title: string, submission_date: int}|null
	 */
	public function latest_certificate_for_user( int $user_id, int $since ): ?array {
		return $this->reader->latest_certificate_for_user( $user_id, $since );
	}

	/**
	 * How many certificates a user was issued after a moment.
	 *
	 * @param int $user_id User.
	 * @param int $since   Unix time.
	 * @return int
	 */
	public function count_certificates_for_user_since( int $user_id, int $since ): int {
		return $this->reader->count_certificates_for_user_since( $user_id, $since );
	}

	/**
	 * The user a CPF or RF hash belongs to.
	 *
	 * @param string $column `cpf_hash` or `rf_hash`.
	 * @param string $hash   The identifier's hash.
	 * @return int|null
	 */
	public function find_user_id_by_hash( string $column, string $hash ): ?int {
		return $this->reader->find_user_id_by_hash( $column, $hash );
	}

	/**
	 * Submissions per form, trash left out.
	 *
	 * @return array<int, int>
	 */
	public function count_live_grouped_by_form(): array {
		return $this->reader->count_live_grouped_by_form();
	}

	/**
	 * A submission's cached QR code.
	 *
	 * @param int $id Submission ID.
	 * @return string|null
	 */
	public function find_qr_cache( int $id ): ?string {
		return $this->reader->find_qr_cache( $id );
	}

	/**
	 * How many submissions there are, and how many carry a cached QR code.
	 *
	 * @return array{total: int, cached: int}
	 */
	public function count_qr_cache(): array {
		return $this->reader->count_qr_cache();
	}

	/**
	 * Store a submission's QR code, or clear it with null.
	 *
	 * @param int         $id        Submission ID.
	 * @param string|null $qr_base64 The base64 image, or null.
	 * @return bool
	 */
	public function set_qr_cache( int $id, ?string $qr_base64 ): bool {
		return $this->writer->set_qr_cache( $id, $qr_base64 );
	}

	/**
	 * One submission, only when it belongs to the user.
	 *
	 * @param int $id      Submission ID.
	 * @param int $user_id Owner.
	 * @return array<string, mixed>|null
	 */
	public function find_owned( int $id, int $user_id ): ?array {
		return $this->reader->find_owned( $id, $user_id );
	}

	/**
	 * A user's certificates for their dashboard list, newest first.
	 *
	 * @param int $user_id Owner.
	 * @return array<int, array<string, mixed>>
	 */
	public function certificates_for_user( int $user_id ): array {
		return $this->reader->certificates_for_user( $user_id );
	}

	/**
	 * The `data` payloads of a user's submissions that carry one.
	 *
	 * @param int $user_id Owner.
	 * @return array<int, string>
	 */
	public function data_payloads_for_user( int $user_id ): array {
		return $this->reader->data_payloads_for_user( $user_id );
	}

	/**
	 * How many certificates a user holds, or how many forms they hold one for.
	 *
	 * @param int  $user_id  User.
	 * @param bool $per_form Count forms rather than certificates.
	 * @return int
	 */
	public function count_certificates_for_user( int $user_id, bool $per_form ): int {
		return $this->reader->count_certificates_for_user( $user_id, $per_form );
	}

	/**
	 * The encrypted CPF and RF of a user's newest submission that carries one.
	 *
	 * @param int $user_id User.
	 * @return array{cpf_encrypted: string, rf_encrypted: string}|null
	 */
	public function latest_identifier_for_user( int $user_id ): ?array {
		return $this->reader->latest_identifier_for_user( $user_id );
	}

	/**
	 * SQL fragment for the WP_User_Query orderby rewrite.
	 *
	 * @since 6.6.2
	 * @return string SQL subquery fragment (already including the surrounding parentheses).
	 */
	public function sql_user_certificate_count_subquery(): string {
		return $this->reader->sql_user_certificate_count_subquery();
	}

	// ─────────────────────────────────────────────.
	// Writes — delegate to SubmissionWriter.
	// ─────────────────────────────────────────────.

	/**
	 * Bulk-clear the `qr_code_cache` column across every submission row.
	 *
	 * @since 6.6.2
	 * @return int Number of rows whose cache was dropped.
	 */
	public function clearQrCodeCache(): int {
		return $this->writer->clearQrCodeCache();
	}

	/**
	 * Insert a submission row and drop the status-count cache.
	 *
	 * @param array<string, mixed> $data Data.
	 * @return int|false Insert ID on success, false on failure.
	 */
	public function insert( array $data ) {
		return $this->writer->insert( $data );
	}

	/**
	 * Update a submission and drop the status-count cache when status changes.
	 *
	 * @param int                  $id   Record ID.
	 * @param array<string, mixed> $data Data.
	 * @return int|false Rows updated, or false on error.
	 */
	public function update( int $id, array $data ) {
		return $this->writer->update( $id, $data );
	}

	/**
	 * Update status.
	 *
	 * @param int    $id Record ID.
	 * @param string $status Status.
	 * @return int|false
	 */
	public function updateStatus( int $id, string $status ) {
		return $this->writer->updateStatus( $id, $status );
	}

	/**
	 * Bulk update status.
	 *
	 * @param array<int, int> $ids    Submission IDs.
	 * @param string          $status Status.
	 * @return int|false
	 */
	public function bulkUpdateStatus( array $ids, string $status ) {
		return $this->writer->bulkUpdateStatus( $ids, $status );
	}

	/**
	 * Bulk delete.
	 *
	 * @param array<int, int> $ids Submission IDs.
	 * @return int|false
	 */
	public function bulkDelete( array $ids ) {
		return $this->writer->bulkDelete( $ids );
	}

	/**
	 * Move submissions to a different form, skipping conflicts.
	 *
	 * @param int             $from_form_id Source form ID.
	 * @param int             $to_form_id   Target form ID.
	 * @param array<int, int> $ids          Submission IDs.
	 * @return array{moved: list<int>, conflicts: list<int>}
	 */
	public function moveBetweenForms( int $from_form_id, int $to_form_id, array $ids ): array {
		return $this->writer->moveBetweenForms( $from_form_id, $to_form_id, $ids );
	}

	/**
	 * Delete by form ID.
	 *
	 * @param int $form_id Form ID.
	 * @return int|false
	 */
	public function deleteByFormId( int $form_id ) {
		return $this->writer->deleteByFormId( $form_id );
	}

	/**
	 * Update submission with edit tracking.
	 *
	 * @param int                  $id Submission ID.
	 * @param array<string, mixed> $data Data to update.
	 * @return int|false Number of rows updated or false on error
	 */
	public function updateWithEditTracking( int $id, array $data ) {
		return $this->writer->updateWithEditTracking( $id, $data );
	}
}
