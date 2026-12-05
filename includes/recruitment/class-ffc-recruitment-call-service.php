<?php
/**
 * Recruitment Call Service
 *
 * The convocation orchestrator: pairs each new `ffc_recruitment_call` row
 * with the corresponding atomic classification status transition
 * (`empty → called`), and pairs each cancellation with the inverse flow
 * (`called|accepted → empty` plus stamping `cancelled_at` on the call row).
 *
 * Sprint 5's state machine handles status-only transitions; this service
 * exists because call creation/cancellation needs both the status flip AND
 * a row insert / column stamp on `ffc_recruitment_call` to land or not
 * land together. Both are wrapped in InnoDB transactions and use the
 * conditional UPDATE primitive on the repository so a lost race cleanly
 * surfaces as `recruitment_state_locked` without leaving an orphan call
 * row.
 *
 * Public surface:
 *
 *   - {@see self::call_single} — convocation for a single classification.
 *     Detects "out of order" automatically by comparing the target row's
 *     id to the result of {@see RecruitmentClassificationRepository::find_lowest_rank_empty}.
 *     Out-of-order calls REQUIRE a non-empty `out_of_order_reason`; in-order
 *     calls require none. Sets `out_of_order = 1` on the call row.
 *
 *   - {@see self::call_bulk} — atomic all-or-nothing bulk convocation. All
 *     classifications must be `empty` and pass the same per-row gates as
 *     `call_single`. Out-of-order reasons are looked up per-row in the
 *     `$out_of_order_reasons` map (keyed by classification ID); a missing
 *     reason for an out-of-order row aborts the bulk.
 *
 *   - {@see self::cancel_call} — append-only cancellation: the call row is
 *     stamped (`cancelled_at` / `cancelled_by` / `cancellation_reason`)
 *     instead of deleted, so the audit trail is preserved. The
 *     classification atomically transitions back to `empty`.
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
 * Service: orchestrate convocation creation and cancellation.
 *
 * Public methods return:
 *
 *   array{
 *     success:  bool,
 *     call_ids: list<int>,     // committed call row IDs (single: one element)
 *     errors:   list<string>,
 *   }
 *
 * `unreached` lists the classifications a call e-mail could not reach —
 * no e-mail on file — so the screen can tell the operator to contact them
 * by other means (#2245). Absent when nothing was sent.
 *
 * `queued` counts the bulk-call e-mails handed to the background batch
 * (#2694); their delivery shows on the Calls tab, call by call.
 *
 * `past` is true when the date and time to assume are already over: the
 * call is recorded and no e-mail is sent, whatever the send mode (#2245).
 *
 * @phpstan-type CallResult array{success: bool, call_ids: list<int>, errors: list<string>, unreached?: list<int>, queued?: int, past?: bool}
 */
final class RecruitmentCallService {

	/**
	 * Issue a single convocation for one classification.
	 *
	 * @param int         $classification_id   Target classification (must be `empty`).
	 * @param string      $date_to_assume      `YYYY-MM-DD`.
	 * @param string      $time_to_assume      `HH:MM` or `HH:MM:SS`.
	 * @param int         $created_by          WP user ID issuing the call.
	 * @param string|null $out_of_order_reason Required when the target is not the lowest-rank `empty` row.
	 * @param string|null $notes               Optional.
	 * @param bool|null   $notify_email        Per-call "notify by email" choice, consulted only in `ask` mode (#794).
	 * @return CallResult
	 */
	public static function call_single(
		int $classification_id,
		string $date_to_assume,
		string $time_to_assume,
		int $created_by,
		?string $out_of_order_reason = null,
		?string $notes = null,
		?bool $notify_email = null
	): array {
		$schedule = self::normalize_schedule( $date_to_assume, $time_to_assume );
		if ( is_string( $schedule ) ) {
			return self::failure( $schedule );
		}

		\FreeFormCertificate\Core\DatabaseTransaction::begin();

		$result = self::call_one(
			$classification_id,
			$schedule['date'],
			$schedule['time'],
			$created_by,
			$out_of_order_reason,
			$notes
		);

		if ( ! $result['success'] ) {
			\FreeFormCertificate\Core\DatabaseTransaction::rollback();
			return array(
				'success'  => false,
				'call_ids' => array(),
				'errors'   => $result['errors'],
			);
		}

		\FreeFormCertificate\Core\DatabaseTransaction::commit();

		RecruitmentActivityLogger::call_created(
			$result['call_id'],
			$classification_id,
			null !== $out_of_order_reason && '' !== trim( (string) $out_of_order_reason )
		);

		// Best-effort email dispatch — failures here do NOT roll back the
		// committed call (§7). Gated by the configured send mode (#794).
		// A call whose date is already over is a record, not a summons: it
		// never e-mails the candidate (#2245).
		$past      = self::is_past( $schedule['date'], $schedule['time'] );
		$unreached = array();
		if ( ! $past && RecruitmentEmailDispatcher::should_send( $notify_email ) ) {
			if ( ! RecruitmentCallMailQueue::deliver( $result['call_id'] ) ) {
				$unreached[] = $classification_id;
			}
			// Beside the e-mail, to a candidate who has an account (#3093).
			self::push_calls( array( $result['call_id'] ) );
		}

		return array(
			'success'   => true,
			'call_ids'  => array( $result['call_id'] ),
			'errors'    => array(),
			'unreached' => $unreached,
			'past'      => $past,
		);
	}

	/**
	 * Issue a bulk convocation across N classifications, atomic.
	 *
	 * The shared `date_to_assume` / `time_to_assume` are applied to every
	 * call row. Per-row out-of-order reasons are read from
	 * `$out_of_order_reasons[$classification_id]`. The map arrives as a
	 * JSON object over the REST body (string keys on the wire), but PHP
	 * normalises numeric string keys to int on decode, so the lookup uses
	 * the int classification ID directly. Any single-row failure rolls
	 * back the entire batch.
	 *
	 * @param array              $classification_ids   Classifications to convocate (list<int>; must all be `empty`).
	 * @phpstan-param list<int>     $classification_ids
	 * @param string             $date_to_assume       `YYYY-MM-DD` shared across the batch.
	 * @param string             $time_to_assume       `HH:MM` or `HH:MM:SS` shared across the batch.
	 * @param int                $created_by           WP user ID issuing the bulk call.
	 * @param array<int, string> $out_of_order_reasons Keyed by classification ID. PHP coerces numeric-string keys to int, so the runtime key type is int.
	 * @param string|null        $notes                Optional, applied to every call row.
	 * @param bool|null          $notify_email         Per-call "notify by email" choice, consulted only in `ask` mode (#794).
	 * @return CallResult
	 */
	public static function call_bulk(
		array $classification_ids,
		string $date_to_assume,
		string $time_to_assume,
		int $created_by,
		array $out_of_order_reasons = array(),
		?string $notes = null,
		?bool $notify_email = null
	): array {
		if ( empty( $classification_ids ) ) {
			return self::failure( 'recruitment_bulk_call_empty_id_list' );
		}

		$schedule = self::normalize_schedule( $date_to_assume, $time_to_assume );
		if ( is_string( $schedule ) ) {
			return self::failure( $schedule );
		}
		$date_to_assume = $schedule['date'];
		$time_to_assume = $schedule['time'];

		\FreeFormCertificate\Core\DatabaseTransaction::begin();

		$call_ids = array();

		foreach ( $classification_ids as $classification_id ) {
			$reason = $out_of_order_reasons[ $classification_id ] ?? null;

			$result = self::call_one(
				(int) $classification_id,
				$date_to_assume,
				$time_to_assume,
				$created_by,
				$reason,
				$notes
			);

			if ( ! $result['success'] ) {
				\FreeFormCertificate\Core\DatabaseTransaction::rollback();
				return array(
					'success'  => false,
					'call_ids' => array(),
					'errors'   => array_merge(
						array( 'recruitment_bulk_call_failed_at_classification: ' . $classification_id ),
						$result['errors']
					),
				);
			}

			$call_ids[] = $result['call_id'];
		}

		\FreeFormCertificate\Core\DatabaseTransaction::commit();

		RecruitmentActivityLogger::bulk_call_created(
			$classification_ids,
			$call_ids,
			$date_to_assume,
			$time_to_assume
		);

		// The e-mails go out in the background (#2694): sending them here
		// could time out after the calls were committed, with no record of
		// who had been written to. Each call records its own delivery, which
		// the Calls tab shows. Gated by the configured send mode (#794),
		// resolved once for the whole batch.
		$past   = self::is_past( $date_to_assume, $time_to_assume );
		$queued = 0;
		if ( ! $past && RecruitmentEmailDispatcher::should_send( $notify_email ) ) {
			$queued = RecruitmentCallMailQueue::queue( $call_ids );
			self::push_calls( $call_ids );
		}

		return array(
			'success'   => true,
			'call_ids'  => $call_ids,
			'errors'    => array(),
			'unreached' => array(),
			'queued'    => $queued,
			'past'      => $past,
		);
	}

	/**
	 * Tell the called candidates in the app (#3093). A candidate is reached
	 * only once promoted to an account; one without `user_id` hears by
	 * e-mail alone.
	 *
	 * @param int[]  $call_ids Committed call row IDs.
	 * @param string $event    An AppPush event: '' for the call, EVENT_CANCELLED for its cancellation (#3152).
	 * @return int How many accounts the notice was handed to the app for.
	 */
	private static function push_calls( array $call_ids, string $event = '' ): int {
		if ( ! \FreeFormCertificate\Core\AppPush::listening() ) {
			return 0;
		}
		$user_ids = array();
		foreach ( $call_ids as $call_id ) {
			$call           = RecruitmentCallReader::get_by_id( (int) $call_id );
			$classification = null === $call ? null : RecruitmentClassificationRepository::get_by_id( (int) $call->classification_id );
			$candidate      = null === $classification ? null : RecruitmentCandidateReader::get_by_id( (int) $classification->candidate_id );
			if ( null !== $candidate ) {
				$user_ids[] = (int) ( $candidate->user_id ?? 0 );
			}
		}
		return \FreeFormCertificate\Core\AppPush::send( \FreeFormCertificate\Core\AppPush::RECRUITMENT_CALL, $user_ids, $event );
	}

	/**
	 * Cancel an active call. Atomic: classification rolls back to `empty`
	 * AND the call row gets `cancelled_at` stamped, both inside one
	 * transaction.
	 *
	 * Also the reopen of a `not_shown` row (#2245): the call that led to it
	 * ends with it, so a reopened vacancy carries no active call into the next
	 * one. The candidate is e-mailed when a call they could still act on is
	 * cancelled (`called` / `accepted`), under the same send mode as the call.
	 *
	 * @param int       $call_id           Active call row ID.
	 * @param string    $reason            Cancellation reason (REQUIRED, non-empty).
	 * @param int       $cancelled_by      WP user ID performing the cancel.
	 * @param int|null  $classification_id The classification the request named; the call must belong to it.
	 * @param bool|null $notify_email      Per-call "notify by email" choice, consulted only in `ask` mode.
	 * @return CallResult
	 */
	public static function cancel_call( int $call_id, string $reason, int $cancelled_by, ?int $classification_id = null, ?bool $notify_email = null ): array {
		if ( '' === trim( $reason ) ) {
			return self::failure( 'recruitment_cancel_reason_required' );
		}

		$call = RecruitmentCallReader::get_by_id( $call_id );
		if ( null === $call ) {
			return self::failure( 'recruitment_call_not_found' );
		}

		if ( null !== $classification_id && (int) $call->classification_id !== $classification_id ) {
			return self::failure( 'recruitment_call_not_in_classification' );
		}

		if ( null !== $call->cancelled_at ) {
			return self::failure( 'recruitment_call_already_cancelled' );
		}

		$classification_id = (int) $call->classification_id;
		$classification    = RecruitmentClassificationRepository::get_by_id( $classification_id );
		if ( null === $classification ) {
			return self::failure( 'recruitment_classification_not_found' );
		}

		$current_status = $classification->status;
		if ( ! in_array( $current_status, array( 'called', 'accepted', 'not_shown' ), true ) ) {
			// `hired`/`withdrew`/`empty` mean the call has already moved on —
			// the admin override is the way back from a realized decision.
			return self::failure( 'recruitment_cancel_only_from_called_or_accepted' );
		}

		\FreeFormCertificate\Core\DatabaseTransaction::begin();

		try {
			$transition = RecruitmentClassificationStateMachine::transition_to(
				$classification_id,
				'empty',
				$reason
			);
			if ( ! $transition['success'] ) {
				\FreeFormCertificate\Core\DatabaseTransaction::rollback();
				return array(
					'success'  => false,
					'call_ids' => array(),
					'errors'   => $transition['errors'],
				);
			}

			$affected = RecruitmentCallWriter::mark_cancelled( $call_id, $reason, $cancelled_by );
			if ( 1 !== $affected ) {
				\FreeFormCertificate\Core\DatabaseTransaction::rollback();
				return self::failure( 'recruitment_call_cancel_race_lost' );
			}

			\FreeFormCertificate\Core\DatabaseTransaction::commit();

			RecruitmentActivityLogger::call_cancelled( $call_id, $classification_id, $reason );
		} catch ( \Throwable $e ) {
			\FreeFormCertificate\Core\DatabaseTransaction::rollback();
			return self::failure( 'recruitment_cancel_unexpected_error: ' . $e->getMessage() );
		}

		// Best-effort, after the commit and outside the transaction's guard,
		// like the call e-mail: a mail failure never undoes the cancel. A
		// reopen of a `not_shown` row is not news to a candidate who did not
		// come, so it sends nothing.
		if ( 'not_shown' !== $current_status && RecruitmentEmailDispatcher::should_send( $notify_email ) ) {
			RecruitmentEmailDispatcher::send_for_cancellation( $call_id );
		}
		// The app hears of it whatever the e-mail choice, as of the call (#3152).
		if ( 'not_shown' !== $current_status ) {
			self::push_calls( array( $call_id ), \FreeFormCertificate\Core\AppPush::EVENT_CANCELLED );
		}

		return array(
			'success'  => true,
			'call_ids' => array( $call_id ),
			'errors'   => array(),
		);
	}

	/**
	 * Inner per-classification call flow. Caller is responsible for
	 * wrapping with `START TRANSACTION` / `COMMIT` / `ROLLBACK`.
	 *
	 * Performs:
	 *
	 *   1. Load classification (must exist, must be `empty`).
	 *   2. Determine out-of-order via `find_lowest_rank_empty` comparison.
	 *   3. Validate `out_of_order_reason` requirement.
	 *   4. Conditional UPDATE classification status `empty → called`.
	 *      If 0 affected, the row is no longer empty (concurrent writer)
	 *      → return race-lost error.
	 *   5. INSERT the call row with `out_of_order` flag set appropriately.
	 *
	 * @param int         $classification_id   Target classification ID.
	 * @param string      $date_to_assume      Date the candidate is summoned to assume.
	 * @param string      $time_to_assume      Time of day for the assumption.
	 * @param int         $created_by          WP user ID issuing the call.
	 * @param string|null $out_of_order_reason Required iff the row is not the lowest-rank empty.
	 * @param string|null $notes               Optional notes attached to the call row.
	 * @return array{success: bool, call_id: int, errors: list<string>}
	 */
	private static function call_one(
		int $classification_id,
		string $date_to_assume,
		string $time_to_assume,
		int $created_by,
		?string $out_of_order_reason,
		?string $notes
	): array {
		$classification = RecruitmentClassificationRepository::get_by_id( $classification_id );
		if ( null === $classification ) {
			return self::inner_failure( 'recruitment_classification_not_found' );
		}

		$blocked = RecruitmentClassificationStateMachine::live_block( $classification );
		if ( null !== $blocked ) {
			return self::inner_failure( $blocked );
		}

		if ( 'empty' !== $classification->status ) {
			return self::inner_failure( 'recruitment_classification_not_empty' );
		}

		// Out-of-order check.
		$lowest_empty    = RecruitmentClassificationRepository::find_lowest_rank_empty(
			(int) $classification->notice_id,
			(int) $classification->adjutancy_id,
			$classification->list_type
		);
		$is_out_of_order = ( null === $lowest_empty ) || ( (int) $lowest_empty->id !== $classification_id );

		if ( $is_out_of_order ) {
			if ( null === $out_of_order_reason || '' === trim( $out_of_order_reason ) ) {
				return self::inner_failure( 'recruitment_out_of_order_requires_reason' );
			}
		}

		// Atomic empty → called.
		$affected = RecruitmentClassificationRepository::set_status(
			$classification_id,
			'empty',
			'called'
		);
		if ( 1 !== $affected ) {
			return self::inner_failure( 'recruitment_state_locked' );
		}

		// Insert the call row.
		$payload = array(
			'classification_id' => $classification_id,
			'date_to_assume'    => $date_to_assume,
			'time_to_assume'    => $time_to_assume,
			'created_by'        => $created_by,
			'out_of_order'      => $is_out_of_order ? 1 : 0,
		);
		if ( $is_out_of_order ) {
			$payload['out_of_order_reason'] = $out_of_order_reason;
		}
		if ( null !== $notes && '' !== $notes ) {
			$payload['notes'] = $notes;
		}

		$call_id = RecruitmentCallWriter::create( $payload );
		if ( false === $call_id ) {
			return self::inner_failure( 'recruitment_call_insert_failed' );
		}

		return array(
			'success' => true,
			'call_id' => (int) $call_id,
			'errors'  => array(),
		);
	}

	/**
	 * Validate the date and time to assume and bring them to their stored
	 * shape (#2245).
	 *
	 * Each is parsed against its exact format and must print back as what
	 * was given, so an impossible date (`2026-02-30`) or time (`25:00`)
	 * is refused rather than rolled over. The time takes `HH:MM` or
	 * `HH:MM:SS` and is stored with seconds.
	 *
	 * @param string $date `YYYY-MM-DD`.
	 * @param string $time `HH:MM` or `HH:MM:SS`.
	 * @return array{date: string, time: string}|string The normalized pair, or an error code.
	 */
	public static function normalize_schedule( string $date, string $time ) {
		$date = trim( $date );
		$time = trim( $time );

		$day = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date );
		if ( false === $day || $day->format( 'Y-m-d' ) !== $date ) {
			return 'recruitment_call_invalid_date';
		}

		$format = 5 === strlen( $time ) ? 'H:i' : 'H:i:s';
		$clock  = \DateTimeImmutable::createFromFormat( '!' . $format, $time );
		if ( false === $clock || $clock->format( $format ) !== $time ) {
			return 'recruitment_call_invalid_time';
		}

		return array(
			'date' => $date,
			'time' => $clock->format( 'H:i:s' ),
		);
	}

	/**
	 * Whether a date and time to assume are already over, in the site's
	 * time zone (a wall-clock value, CLAUDE.md "Date / time storage
	 * convention").
	 *
	 * @param string $date `YYYY-MM-DD`.
	 * @param string $time `HH:MM:SS`.
	 * @return bool
	 */
	public static function is_past( string $date, string $time ): bool {
		$zone = wp_timezone();
		$when = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $date . ' ' . $time, $zone );
		if ( false === $when ) {
			return false;
		}
		return $when < new \DateTimeImmutable( 'now', $zone );
	}

	/**
	 * Public-facing failure envelope.
	 *
	 * @param string $code Stable error code.
	 * @return CallResult
	 */
	private static function failure( string $code ): array {
		return array(
			'success'  => false,
			'call_ids' => array(),
			'errors'   => array( $code ),
		);
	}

	/**
	 * Inner-flow failure envelope (single classification).
	 *
	 * @param string $code Stable error code.
	 * @return array{success: bool, call_id: int, errors: list<string>}
	 */
	private static function inner_failure( string $code ): array {
		return array(
			'success' => false,
			'call_id' => 0,
			'errors'  => array( $code ),
		);
	}
}
