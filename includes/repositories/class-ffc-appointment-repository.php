<?php
/**
 * Appointment Repository
 *
 * Data access layer for appointment operations.
 * Follows Repository pattern for separation of concerns.
 *
 * Since the #563 backlog read/write split (A6) this class is a thin façade:
 * domain reads live in {@see AppointmentReader}, domain writes in
 * {@see AppointmentWriter}. The generic CRUD (findById/insert/update/delete/…)
 * inherited from {@see AbstractRepository} stays here so existing callers that
 * use it directly are unaffected. The façade, reader and writer all bind the
 * same global $wpdb, so transactions and FOR UPDATE locks remain coherent.
 *
 * Design note (#563 B3-A): unlike the static repository façades (retired in
 * B3-A), this instance façade is kept by design. It is the transactional
 * aggregate root — `begin_transaction()` → `FOR UPDATE` read → write →
 * `commit()` run on the one shared $wpdb the façade, reader and writer all
 * bind — so it must NOT be retired into separate reader/writer call sites.
 *
 * @package FreeFormCertificate\Repositories
 * @since 4.1.0
 * @version 4.6.10 - Added FOR UPDATE lock support for concurrent booking safety
 */

declare(strict_types=1);

namespace FreeFormCertificate\Repositories;

if ( ! defined( 'ABSPATH' ) ) {
	exit; }

/**
 * Public façade over {@see AppointmentReader} + {@see AppointmentWriter}.
 */
class AppointmentRepository extends AbstractRepository {

	/**
	 * Read-side collaborator.
	 *
	 * @var AppointmentReader
	 */
	private AppointmentReader $reader;

	/**
	 * Write-side collaborator.
	 *
	 * @var AppointmentWriter
	 */
	private AppointmentWriter $writer;

	/**
	 * Constructor — wires up the read/write collaborators.
	 */
	public function __construct() {
		parent::__construct();
		$this->reader = new AppointmentReader();
		$this->writer = new AppointmentWriter();
	}

	/**
	 * Get table name
	 *
	 * @return string
	 */
	protected function get_table_name(): string {
		return $this->wpdb->prefix . 'ffc_self_scheduling_appointments';
	}

	/**
	 * Allowed ORDER BY columns: the generic set plus the two the Appointments
	 * list sorts by (#1770). Without them `sanitize_order_column()` silently
	 * turns a Calendar or Date sort into an `id` sort. The list is the
	 * reader's, so the façade and the reader cannot disagree (#2137).
	 *
	 * @return array<int, string>
	 */
	protected function get_allowed_order_columns(): array {
		return array_merge( parent::get_allowed_order_columns(), AppointmentReader::ORDER_COLUMNS );
	}

	/**
	 * The reader's date sort, with its time tie-breaker (#2288).
	 *
	 * @param string $column    Allowlisted column.
	 * @param string $direction `ASC` or `DESC`.
	 * @return string
	 */
	protected function order_clause( string $column, string $direction ): string {
		return AppointmentReader::date_order_clause( $column, $direction );
	}

	/**
	 * Get cache group.
	 *
	 * @return string
	 */
	protected function get_cache_group(): string {
		return 'ffc_self_scheduling_appointments';
	}

	// ─────────────────────────────────────────────.
	// Reads — delegate to AppointmentReader.
	// ─────────────────────────────────────────────.

	/**
	 * Find appointments by calendar ID
	 *
	 * @param int      $calendar_id Calendar ID.
	 * @param int|null $limit Limit.
	 * @param int      $offset Offset.
	 * @return array<int, array<string, mixed>>
	 */
	public function findByCalendar( int $calendar_id, ?int $limit = null, int $offset = 0 ): array {
		return $this->reader->findByCalendar( $calendar_id, $limit, $offset );
	}

	/**
	 * Find appointments by user ID
	 *
	 * @param int                $user_id User ID.
	 * @param array<int, string> $statuses Optional status filter.
	 * @param int|null           $limit Limit.
	 * @param int                $offset Offset.
	 * @return array<int, array<string, mixed>>
	 */
	public function findByUserId( int $user_id, array $statuses = array(), ?int $limit = null, int $offset = 0 ): array {
		return $this->reader->findByUserId( $user_id, $statuses, $limit, $offset );
	}

	/**
	 * Find appointments by email
	 *
	 * @param string   $email Email address.
	 * @param int|null $limit Limit.
	 * @param int      $offset Offset.
	 * @return array<int, array<string, mixed>>
	 */
	public function findByEmail( string $email, ?int $limit = null, int $offset = 0 ): array {
		return $this->reader->findByEmail( $email, $limit, $offset );
	}

	/**
	 * Find appointments by CPF/RF
	 *
	 * @param string   $cpf_rf Cpf rf.
	 * @param int|null $limit Limit.
	 * @param int      $offset Offset.
	 * @return array<int, array<string, mixed>>
	 */
	public function findByCpfRf( string $cpf_rf, ?int $limit = null, int $offset = 0 ): array {
		return $this->reader->findByCpfRf( $cpf_rf, $limit, $offset );
	}

	/**
	 * Find appointment by confirmation token
	 *
	 * @param string $token Token.
	 * @return array<string, mixed>|null
	 */
	public function findByConfirmationToken( string $token ): ?array {
		return $this->reader->findByConfirmationToken( $token );
	}

	/**
	 * Find appointment by validation code
	 *
	 * @param string $validation_code Validation code.
	 * @return array<string, mixed>|null
	 */
	public function findByValidationCode( string $validation_code ): ?array {
		return $this->reader->findByValidationCode( $validation_code );
	}

	/**
	 * Get appointments for a specific date and calendar
	 *
	 * @param int                $calendar_id Calendar ID.
	 * @param string             $date Date in Y-m-d format.
	 * @param array<int, string> $statuses Optional status filter.
	 * @param bool               $use_lock Use FOR UPDATE lock (requires active transaction).
	 * @return array<int, array<string, mixed>>
	 */
	public function getAppointmentsByDate( int $calendar_id, string $date, array $statuses = array( 'confirmed', 'pending' ), bool $use_lock = false ): array {
		return $this->reader->getAppointmentsByDate( $calendar_id, $date, $statuses, $use_lock );
	}

	/**
	 * Get appointments for a date range
	 *
	 * @param int                $calendar_id Calendar ID.
	 * @param string             $start_date Start date.
	 * @param string             $end_date End date.
	 * @param array<int, string> $statuses Statuses.
	 * @return array<int, array<string, mixed>>
	 */
	public function getAppointmentsByDateRange( int $calendar_id, string $start_date, string $end_date, array $statuses = array( 'confirmed', 'pending' ) ): array {
		return $this->reader->getAppointmentsByDateRange( $calendar_id, $start_date, $end_date, $statuses );
	}

	/**
	 * The appointments on one date across every calendar, with the calendar's title.
	 *
	 * @param string             $date     Date (Y-m-d).
	 * @param array<int, string> $statuses Statuses.
	 * @return array<int, array<string, mixed>>
	 */
	public function getAllOnDate( string $date, array $statuses ): array {
		return $this->reader->getAllOnDate( $date, $statuses );
	}

	/**
	 * Check if slot is available
	 *
	 * @param int      $calendar_id Calendar ID.
	 * @param string   $date Date.
	 * @param string   $start_time Start time.
	 * @param int      $max_per_slot Max per slot.
	 * @param bool     $use_lock Use FOR UPDATE lock (requires active transaction).
	 * @param int|null $session_id The session counted alone (#2405); null or 0 counts the whole calendar.
	 * @return bool
	 */
	public function isSlotAvailable( int $calendar_id, string $date, string $start_time, int $max_per_slot = 1, bool $use_lock = false, ?int $session_id = null ): bool {
		return $this->reader->isSlotAvailable( $calendar_id, $date, $start_time, $max_per_slot, $use_lock, $session_id );
	}

	/**
	 * Count waitlisted entries for a slot (#941 phase 2).
	 *
	 * @param int      $calendar_id Calendar ID.
	 * @param string   $date Date.
	 * @param string   $start_time Start time.
	 * @param bool     $use_lock Use FOR UPDATE lock (requires active transaction).
	 * @param int|null $session_id The session counted alone (#2405); null or 0 counts the whole calendar.
	 * @return int
	 */
	public function countWaitlisted( int $calendar_id, string $date, string $start_time, bool $use_lock = false, ?int $session_id = null ): int {
		return $this->reader->countWaitlisted( $calendar_id, $date, $start_time, $use_lock, $session_id );
	}

	/**
	 * Find the oldest waitlisted entry for a slot (#941 phase 2).
	 *
	 * @param int      $calendar_id Calendar ID.
	 * @param string   $date Date.
	 * @param string   $start_time Start time.
	 * @param bool     $use_lock Use FOR UPDATE lock (requires active transaction).
	 * @param int|null $session_id The session read alone (#2405); null or 0 reads the whole calendar.
	 * @return array<string, mixed>|null
	 */
	public function findOldestWaitlisted( int $calendar_id, string $date, string $start_time, bool $use_lock = false, ?int $session_id = null ): ?array {
		return $this->reader->findOldestWaitlisted( $calendar_id, $date, $start_time, $use_lock, $session_id );
	}

	/**
	 * Per-slot occupancy counts for a calendar (#941 phase 3).
	 *
	 * @param int $calendar_id Calendar ID.
	 * @return array<int, array<string, mixed>>
	 */
	public function getOccupancyCounts( int $calendar_id ): array {
		return $this->reader->getOccupancyCounts( $calendar_id );
	}

	/**
	 * Get upcoming appointments for reminders
	 *
	 * @param int $hours_before Hours before appointment.
	 * @return array<int, array<string, mixed>>
	 */
	public function getUpcomingForReminders( int $hours_before = 24 ): array {
		return $this->reader->getUpcomingForReminders( $hours_before );
	}

	/**
	 * Get booking counts by date range
	 *
	 * @param int    $calendar_id Calendar ID.
	 * @param string $start_date YYYY-MM-DD.
	 * @param string $end_date YYYY-MM-DD.
	 * @return array<string, int>
	 */
	public function getBookingCountsByDateRange( int $calendar_id, string $start_date, string $end_date ): array {
		return $this->reader->getBookingCountsByDateRange( $calendar_id, $start_date, $end_date );
	}

	/**
	 * Aggregate appointment counts grouped by `user_id`.
	 *
	 * @since 6.6.2
	 * @param string|null $exclude_status Status to filter out, or null.
	 * @return array<int, int>
	 */
	public function countAllByUserGrouped( ?string $exclude_status = null ): array {
		return $this->reader->countAllByUserGrouped( $exclude_status );
	}

	/**
	 * Count appointments for a calendar dated before `$date`.
	 *
	 * @since 6.6.2
	 * @param int    $calendar_id Calendar ID.
	 * @param string $date        Cutoff date (`Y-m-d`).
	 * @return int
	 */
	public function countByCalendarBefore( int $calendar_id, string $date ): int {
		return $this->reader->countByCalendarBefore( $calendar_id, $date );
	}

	/**
	 * Count appointments for a calendar dated on or after `$date`.
	 *
	 * @since 6.6.2
	 * @param int    $calendar_id Calendar ID.
	 * @param string $date        Cutoff date (`Y-m-d`).
	 * @return int
	 */
	public function countByCalendarAfter( int $calendar_id, string $date ): int {
		return $this->reader->countByCalendarAfter( $calendar_id, $date );
	}

	/**
	 * Find appointments for a calendar dated on or after `$date` whose
	 * status is in the allow-list.
	 *
	 * @since 6.6.2
	 * @param int           $calendar_id Calendar ID.
	 * @param string        $date        Cutoff date (`Y-m-d`).
	 * @param array<string> $statuses    Status allow-list.
	 * @return array<int, array<string, mixed>>
	 */
	public function findByCalendarAfterWithStatus( int $calendar_id, string $date, array $statuses = array( 'pending', 'confirmed' ) ): array {
		return $this->reader->findByCalendarAfterWithStatus( $calendar_id, $date, $statuses );
	}

	/**
	 * Ids of a calendar's appointments that one cleanup criterion reaches (#1872).
	 *
	 * @since 6.41.0
	 * @param int    $calendar_id Calendar ID.
	 * @param string $criterion   all | old | cancelled | future.
	 * @param string $date        Cutoff date (`Y-m-d`).
	 * @return array<int, int>
	 */
	public function findIdsForCleanup( int $calendar_id, string $criterion, string $date ): array {
		return $this->reader->findIdsForCleanup( $calendar_id, $criterion, $date );
	}

	/**
	 * Find the next upcoming appointment for a user.
	 *
	 * @since 6.6.2
	 * @param int           $user_id  WP user id.
	 * @param array<string> $statuses Status allow-list.
	 * @return array<string, mixed>|null
	 */
	public function findNextUpcomingForUser( int $user_id, array $statuses = array( 'pending', 'confirmed' ) ): ?array {
		return $this->reader->findNextUpcomingForUser( $user_id, $statuses );
	}

	/**
	 * SQL fragment for the WP_User_Query orderby rewrite.
	 *
	 * @since 6.6.2
	 * @return string
	 */
	public function sql_user_appointment_count_subquery(): string {
		return $this->reader->sql_user_appointment_count_subquery();
	}

	/**
	 * Count matching appointments for the batched CSV export's progress total.
	 *
	 * @since 6.17.0
	 * @param array<int, int>|null $calendar_ids Calendar id(s), or null for all.
	 * @param array<int, string>   $statuses     Status filter (empty = all).
	 * @param string|null          $start_date   Start date (`Y-m-d`).
	 * @param string|null          $end_date     End date (`Y-m-d`).
	 * @param string               $search       List search text (#2244).
	 * @return int
	 */
	public function countForExport( ?array $calendar_ids, array $statuses, ?string $start_date, ?string $end_date, string $search = '' ): int {
		return $this->reader->countForExport( $calendar_ids, $statuses, $start_date, $end_date, $search );
	}

	/**
	 * Keyset page (id-cursor) for the batched CSV export.
	 *
	 * @since 6.17.0
	 * @param array<int, int>|null $calendar_ids Calendar id(s), or null for all.
	 * @param array<int, string>   $statuses     Status filter (empty = all).
	 * @param string|null          $start_date   Start date (`Y-m-d`).
	 * @param string|null          $end_date     End date (`Y-m-d`).
	 * @param int                  $cursor_id    Exclusive upper-bound id.
	 * @param int                  $limit        Page size.
	 * @param string               $search       List search text (#2244).
	 * @return array<int, array<string, mixed>>
	 */
	public function getExportBatch( ?array $calendar_ids, array $statuses, ?string $start_date, ?string $end_date, int $cursor_id, int $limit, string $search = '' ): array {
		return $this->reader->getExportBatch( $calendar_ids, $statuses, $start_date, $end_date, $cursor_id, $limit, $search );
	}

	/**
	 * Lightweight keyset page of only the JSON columns, for dynamic-key discovery.
	 *
	 * @since 6.17.0
	 * @param array<int, int>|null $calendar_ids Calendar id(s), or null for all.
	 * @param array<int, string>   $statuses     Status filter (empty = all).
	 * @param string|null          $start_date   Start date (`Y-m-d`).
	 * @param string|null          $end_date     End date (`Y-m-d`).
	 * @param int                  $cursor_id    Exclusive upper-bound id.
	 * @param int                  $limit        Page size.
	 * @param string               $search       List search text (#2244).
	 * @return array<int, array<string, mixed>>
	 */
	public function getExportKeysBatch( ?array $calendar_ids, array $statuses, ?string $start_date, ?string $end_date, int $cursor_id, int $limit, string $search = '' ): array {
		return $this->reader->getExportKeysBatch( $calendar_ids, $statuses, $start_date, $end_date, $cursor_id, $limit, $search );
	}

	/**
	 * One page of the Appointments list under its filters (#2244).
	 *
	 * @param array<string, mixed> $filters  calendar_id / status / start_date / end_date / search.
	 * @param string               $order_by Allowlisted column.
	 * @param string               $order    `ASC` or `DESC`.
	 * @param int                  $limit    Page size.
	 * @param int                  $offset   Offset.
	 * @return array<int, array<string, mixed>>
	 */
	public function findForList( array $filters, string $order_by, string $order, int $limit, int $offset ): array {
		return $this->reader->findForList( $filters, $order_by, $order, $limit, $offset );
	}

	/**
	 * How many appointments the Appointments list's filters match.
	 *
	 * @param array<string, mixed> $filters calendar_id / status / start_date / end_date / search.
	 * @return int
	 */
	public function countForList( array $filters ): int {
		return $this->reader->countForList( $filters );
	}

	// ─────────────────────────────────────────────.
	// Writes — delegate to AppointmentWriter.
	// ─────────────────────────────────────────────.

	/**
	 * Cancel appointment
	 *
	 * @param int         $id Record ID.
	 * @param int|null    $cancelled_by User ID who cancelled.
	 * @param string|null $reason Cancellation reason.
	 * @return int|false
	 */
	public function cancel( int $id, ?int $cancelled_by = null, ?string $reason = null ) {
		return $this->writer->cancel( $id, $cancelled_by, $reason );
	}

	/**
	 * Confirm an appointment that is still pending (#2244).
	 *
	 * @param int      $id          Record ID.
	 * @param int|null $approved_by User ID who approved.
	 * @return int|false Rows changed (0 when the row is no longer pending).
	 */
	public function confirmPending( int $id, ?int $approved_by = null ) {
		return $this->writer->confirmPending( $id, $approved_by );
	}

	/**
	 * Cancel an appointment only if it still carries $from (#2244).
	 *
	 * @param int         $id           Record ID.
	 * @param string      $from         Status the caller read on the row.
	 * @param int|null    $cancelled_by User ID who cancelled.
	 * @param string|null $reason       Cancellation reason.
	 * @return int|false Rows changed (0 when the row moved meanwhile).
	 */
	public function cancelFrom( int $id, string $from, ?int $cancelled_by = null, ?string $reason = null ) {
		return $this->writer->cancelFrom( $id, $from, $cancelled_by, $reason );
	}

	/**
	 * Promote a waitlisted appointment when a spot frees up (#941 phase 2).
	 *
	 * @param int  $id Record ID.
	 * @param bool $requires_approval Whether the calendar requires manual approval.
	 * @return int|false
	 */
	public function promoteFromWaitlist( int $id, bool $requires_approval ) {
		return $this->writer->promoteFromWaitlist( $id, $requires_approval );
	}

	/**
	 * Mark as completed
	 *
	 * @param int $id Record ID.
	 * @return int|false
	 */
	public function markCompleted( int $id ) {
		return $this->writer->markCompleted( $id );
	}

	/**
	 * Mark as no-show
	 *
	 * @param int $id Record ID.
	 * @return int|false
	 */
	public function markNoShow( int $id ) {
		return $this->writer->markNoShow( $id );
	}

	/**
	 * Undo an attendance mark, putting the appointment back to confirmed.
	 *
	 * @param int    $id   Record ID.
	 * @param string $from The attendance status the caller read on the row.
	 * @return int|false
	 */
	public function revertAttendance( int $id, string $from ) {
		return $this->writer->revertAttendance( $id, $from );
	}

	/**
	 * Count the appointments the close-out would change.
	 *
	 * @param string $cutoff Last appointment date, `Y-m-d` (wall-clock).
	 * @return array{confirmed: int, pending: int}
	 */
	public function countDueForCloseout( string $cutoff ): array {
		return $this->reader->countDueForCloseout( $cutoff );
	}

	/**
	 * Mark one batch of confirmed appointments up to $cutoff as completed.
	 *
	 * @param string $cutoff Last appointment date, `Y-m-d`.
	 * @param int    $limit  Rows per batch.
	 * @return int|false
	 */
	public function completeConfirmedUpTo( string $cutoff, int $limit ) {
		return $this->writer->completeConfirmedUpTo( $cutoff, $limit );
	}

	/**
	 * Cancel one batch of pending and waitlisted appointments up to $cutoff.
	 *
	 * @param string $cutoff Last appointment date, `Y-m-d`.
	 * @param string $reason Cancellation reason.
	 * @param int    $limit  Rows per batch.
	 * @return int|false
	 */
	public function expireUnconfirmedUpTo( string $cutoff, string $reason, int $limit ) {
		return $this->writer->expireUnconfirmedUpTo( $cutoff, $reason, $limit );
	}

	/**
	 * Mark reminder as sent
	 *
	 * @param int $id Record ID.
	 * @return int|false
	 */
	public function markReminderSent( int $id ) {
		return $this->writer->markReminderSent( $id );
	}

	/**
	 * Create appointment with encryption support
	 *
	 * @param array<string, mixed> $data Data.
	 * @return int|false
	 */
	public function createAppointment( array $data ) {
		return $this->writer->createAppointment( $data );
	}

	/**
	 * Delete the appointments whose ids are given (#1872).
	 *
	 * @since 6.41.0
	 * @param array<int, int> $ids Appointment ids.
	 * @return int Rows deleted.
	 */
	public function deleteByIds( array $ids ): int {
		return $this->writer->deleteByIds( $ids );
	}

	/**
	 * Bulk-link anonymous appointment rows to a just-created WP user.
	 *
	 * @since 6.6.2
	 * @param int    $user_id     Newly-created WP user id.
	 * @param string $hash_column Hash column to match against.
	 * @param string $hash_value  Hash digest.
	 * @return int Rows linked.
	 */
	public function linkByIdentifierHash( int $user_id, string $hash_column, string $hash_value ): int {
		return $this->writer->linkByIdentifierHash( $user_id, $hash_column, $hash_value );
	}

	/**
	 * How many appointments the calendar of a post holds, any status.
	 *
	 * @param int $post_id Calendar post id.
	 * @return int
	 */
	public function count_for_calendar_post( int $post_id ): int {
		return $this->reader->count_for_calendar_post( $post_id );
	}

	/**
	 * The sessions of a calendar post that hold an open appointment on or after a day.
	 *
	 * @param int    $post_id Calendar post id.
	 * @param string $from    First day, Y-m-d.
	 * @return list<int>
	 */
	public function open_session_ids_for_calendar_post( int $post_id, string $from ): array {
		return $this->reader->open_session_ids_for_calendar_post( $post_id, $from );
	}

	/**
	 * A calendar post's open appointments on or after a day.
	 *
	 * @param int    $post_id Calendar post id.
	 * @param string $from    First day, Y-m-d.
	 * @return array<int, array<string, mixed>>
	 */
	public function open_from_for_calendar_post( int $post_id, string $from ): array {
		return $this->reader->open_from_for_calendar_post( $post_id, $from );
	}

	/**
	 * The booked (date, start) slots of a calendar post.
	 *
	 * @param int $post_id Calendar post id.
	 * @return array<int, array{d: string, s: string}>
	 */
	public function booked_slots_for_calendar_post( int $post_id ): array {
		return $this->reader->booked_slots_for_calendar_post( $post_id );
	}
}
