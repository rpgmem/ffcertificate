<?php
/**
 * Date-message runner.
 *
 * @package FreeFormCertificate\DateMessages
 * @since 6.33.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\DateMessages;

use FreeFormCertificate\Scheduling\SchedulingMailer;
use FreeFormCertificate\Core\SettingsReader;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sends a rule's messages for a range of target days, in batches (#1538).
 *
 * WHY BATCHES, WHEN A MAIL QUEUE DOES THE SENDING. With `total-mail-queue`
 * active, `wp_mail()` only enqueues -- retries and pacing are the queue's job,
 * so this class has none. What remains is PHP's time limit: resolving, building
 * and enqueueing still costs per person, so a page of BATCH_SIZE is handled per
 * request and the rest continues as a single cron event, the shape
 * `ReregistrationEmailHandler::send_reminder_batch()` already uses.
 *
 * ONE RUN, MANY DAYS. A run covers `target_from` to `target_to`. The daily job
 * opens one per active rule over TODAY'S target only. It used to cover
 * yesterday's too, as a catch-up, and the log's unique key kept that from
 * sending twice -- but a day the cron missed then reached people a day late
 * ("happy birthday" the day after), and a refused send was retried the next
 * day, late again (#1598). A missed day is recovered on purpose, from "Send
 * now", which covers whatever range the operator picked, up to MAX_RANGE_DAYS.
 *
 * AN INACTIVE RULE SENDS NOTHING. The daily job selects active rules, `start()`
 * refuses an inactive one, and every batch re-reads the rule, so deactivating
 * it stops a run already in progress (#1598).
 *
 * A REQUEST THAT DIES DOES NOT END THE RUN (#2336). What follows a batch -- the
 * next page or the next day -- is queued before the batch sends anything, and
 * so is a retry of the batch itself, removed once the batch completes. A
 * request killed mid-batch (a timeout on a synchronous SMTP send) therefore
 * leaves both events behind: the retry finishes the page, the claim keeps it
 * from sending twice, and `DeliveryLog::count_once()` keeps it from counting
 * twice. A message that throws is counted as failed and the batch goes on.
 * The daily job queues one start per rule, so one rule cannot stop the next.
 */
final class Runner {

	/**
	 * Continuation hook (single events). Listed in `ScheduledTasks`.
	 */
	public const BATCH_HOOK = 'ffc_date_messages_batch';

	/**
	 * Single event that sends an announcement at its `send_at` (#1949). Its
	 * argument is the rule id; the event runs once, so it is not a recurring task.
	 */
	public const ANNOUNCE_HOOK = 'ffc_date_messages_announce';

	/**
	 * Single event that opens one rule's daily run (#2336). Its arguments are
	 * the rule id and the target day.
	 */
	public const START_HOOK = 'ffc_date_messages_start';

	/**
	 * People handled per request.
	 */
	public const BATCH_SIZE = 200;

	/**
	 * Widest manual range, in days.
	 */
	public const MAX_RANGE_DAYS = 31;

	/**
	 * Seconds between batches.
	 */
	private const BATCH_DELAY = 30;

	/**
	 * Seconds before a batch that did not complete is run again (#2336): longer
	 * than any request may live, so a batch still running is not doubled.
	 */
	private const RETRY_DELAY = 600;

	/**
	 * Times a batch is run again before the run gives up on it.
	 */
	private const MAX_RETRIES = 3;

	/**
	 * Register the continuation callback.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( self::BATCH_HOOK, array( self::class, 'process' ), 10, 4 );
		add_action( self::ANNOUNCE_HOOK, array( self::class, 'process_announcement' ), 10, 1 );
		add_action( self::START_HOOK, array( self::class, 'process_start' ), 10, 2 );
	}

	/**
	 * Today in the site timezone, at midnight.
	 *
	 * @return \DateTimeImmutable
	 */
	public static function today(): \DateTimeImmutable {
		return new \DateTimeImmutable( 'today', wp_timezone() );
	}

	/**
	 * The daily job: one start event per active rule over today's target
	 * (#2336), so a rule whose run fails cannot keep the next from starting.
	 *
	 * @return void
	 */
	public static function run_daily(): void {
		// The history keeps a year (#1647). Before the kill-switch, which
		// stops sending and has no reason to stop the pruning.
		DeliveryLog::purge_expired();

		if ( SettingsReader::emails_disabled() ) {
			return;
		}

		$today = self::today();
		foreach ( RuleReader::active() as $rule ) {
			// Announcements are sent by their own event or by hand, never by
			// the day. A rule with personal e-mails off still runs, for its
			// managers' summary (#2336).
			if ( $rule->is_announcement() ) {
				continue;
			}
			// A rule sent N days BEFORE the date has a negative offset, so
			// the date it is about today is today minus the offset.
			$target = $today->modify( sprintf( '%+d days', -$rule->offset_days ) );
			$args   = array( $rule->id, $target->format( 'Y-m-d' ) );
			if ( false === wp_next_scheduled( self::START_HOOK, $args ) ) {
				wp_schedule_single_event( time(), self::START_HOOK, $args );
			}
		}
	}

	/**
	 * One rule's daily start (#2336). The rule is read again, so one changed
	 * since the daily job queued it is judged as it is now.
	 *
	 * @param int    $rule_id Rule.
	 * @param string $target  Target day, `Y-m-d`.
	 * @return void
	 */
	public static function process_start( int $rule_id, string $target ): void {
		$rule = RuleReader::get_by_id( $rule_id );
		$day  = \DateTimeImmutable::createFromFormat( '!Y-m-d', $target, wp_timezone() );
		if ( null === $rule || false === $day || ! $rule->is_active || $rule->is_announcement() || SettingsReader::emails_disabled() ) {
			return;
		}
		self::start( $rule, $day, $day, 'cron', 0 );
	}

	/**
	 * Send an announcement now, or once at its `send_at` (#1949).
	 *
	 * A `send_at` of zero means "by hand": the caller starts it with `start()`.
	 * Scheduling clears any earlier event for the rule, so saving a new instant
	 * moves the send rather than adding a second one.
	 *
	 * @param Rule $rule       The announcement rule.
	 * @param int  $created_by Operator who scheduled it.
	 * @return bool|\WP_Error True when an event was queued.
	 */
	public static function schedule_announcement( Rule $rule, int $created_by ) {
		if ( ! $rule->is_announcement() ) {
			return new \WP_Error( 'ffc_date_messages_kind', __( 'Only an announcement can be scheduled.', 'ffcertificate' ) );
		}
		wp_clear_scheduled_hook( self::ANNOUNCE_HOOK, array( $rule->id ) );
		if ( $rule->send_at <= 0 ) {
			$today  = self::today();
			$result = self::start( $rule, $today, $today, 'manual', $created_by );
			return is_wp_error( $result ) ? $result : true;
		}
		return false !== wp_schedule_single_event( $rule->send_at, self::ANNOUNCE_HOOK, array( $rule->id ) );
	}

	/**
	 * The scheduled announcement event: start its run for today.
	 *
	 * A rule deleted or deactivated since it was scheduled sends nothing, which
	 * `start()` already refuses.
	 *
	 * @param int $rule_id Rule.
	 * @return void
	 */
	public static function process_announcement( int $rule_id ): void {
		$rule = RuleReader::get_by_id( $rule_id );
		if ( null === $rule || ! $rule->is_announcement() ) {
			return;
		}
		$today = self::today();
		self::start( $rule, $today, $today, 'announcement', 0 );
	}

	/**
	 * Open a run and process its first batch now.
	 *
	 * @param Rule               $rule       The rule.
	 * @param \DateTimeImmutable $from       First target day.
	 * @param \DateTimeImmutable $to         Last target day.
	 * @param string             $trigger    'cron' or 'manual'.
	 * @param int                $created_by Operator, 0 for the cron.
	 * @return int|\WP_Error Run id.
	 */
	public static function start( Rule $rule, \DateTimeImmutable $from, \DateTimeImmutable $to, string $trigger, int $created_by ) {
		if ( ! $rule->is_active ) {
			return new \WP_Error( 'ffc_date_messages_inactive', __( 'This rule is inactive. Activate it before sending, or use "Send test to me" to check it.', 'ffcertificate' ) );
		}
		$days = (int) $from->diff( $to )->format( '%r%a' );
		if ( $days < 0 || $days >= self::MAX_RANGE_DAYS ) {
			return new \WP_Error(
				'ffc_date_messages_range',
				sprintf(
					/* translators: %d: maximum number of days */
					__( 'Choose a range of 1 to %d days, starting on or before its end.', 'ffcertificate' ),
					self::MAX_RANGE_DAYS
				)
			);
		}

		// An announcement to an audience with nobody in it is nothing to send:
		// no run, no digest, no history line (#1949). The scheduled event just
		// ends; a manual send says why.
		if ( $rule->is_announcement() && array() !== $rule->audience_ids && ! ( new RecipientResolver() )->audience_has_members( $rule->audience_ids ) ) {
			return new \WP_Error( 'ffc_date_messages_empty', __( 'Nobody is in the chosen audiences, so nothing was sent.', 'ffcertificate' ) );
		}

		$run_id = DeliveryLog::start_run( $rule->id, $trigger, $from->format( 'Y-m-d' ), $to->format( 'Y-m-d' ), $created_by );
		if ( $run_id <= 0 ) {
			return new \WP_Error( 'ffc_date_messages_run', __( 'Could not record the run.', 'ffcertificate' ) );
		}

		// Scheduled before the first batch, so a run that finishes in one
		// request still gets its digest.
		Digest::schedule( $run_id, $rule );

		self::process( $run_id, $from->format( 'Y-m-d' ), 0 );
		return $run_id;
	}

	/**
	 * Handle one batch of one target day, then hand off what is left.
	 *
	 * @param int    $run_id  Run.
	 * @param string $target  Target day, `Y-m-d`.
	 * @param int    $after   Keyset cursor.
	 * @param int    $attempt Times this batch already ran and did not complete.
	 * @return void
	 */
	public static function process( int $run_id, string $target, int $after, int $attempt = 0 ): void {
		$run  = DeliveryLog::get_run( $run_id );
		$rule = null === $run ? null : RuleReader::get_by_id( (int) $run['rule_id'] );
		$day  = \DateTimeImmutable::createFromFormat( '!Y-m-d', $target, wp_timezone() );

		if ( null === $run || false === $day ) {
			return;
		}
		if ( null === $rule || ! $rule->is_active || SettingsReader::emails_disabled() ) {
			// A rule deleted or deactivated mid-run, or every e-mail switched
			// off: stop cleanly rather than claim deliveries that should not go out.
			DeliveryLog::finish_run( $run_id );
			return;
		}

		$source = DateSources::for_rule( $rule );
		$page   = ( new RecipientResolver() )->resolve( $rule, $day, $after, self::BATCH_SIZE );
		$today  = self::today();

		// What follows, queued before anything is sent (#2336): the next page,
		// or the next day, and a retry of this batch that only a completed
		// batch removes.
		//
		// A retry queues no follow-up (#2692). The first attempt queued it
		// before it queued the retry, so it is already there or has already
		// run; queuing it again after it ran would resolve the rest of the run
		// a second time.
		$last  = false;
		$first = 0 === $attempt;
		if ( ! $page['complete'] ) {
			if ( $first ) {
				self::schedule( $run_id, $target, $page['cursor'] );
			}
		} else {
			$next = $day->modify( '+1 day' )->format( 'Y-m-d' );
			if ( $next <= (string) $run['target_to'] ) {
				if ( $first ) {
					self::schedule( $run_id, $next, 0 );
				}
			} else {
				$last = true;
			}
		}
		$retry = array( $run_id, $target, $after, $attempt + 1 );
		if ( $attempt < self::MAX_RETRIES ) {
			wp_schedule_single_event( time() + self::RETRY_DELAY, self::BATCH_HOOK, $retry );
		}

		cache_users( array_map( static fn( array $row ): int => $row['user_id'], $page['rows'] ) );

		$occurrence = $rule->occurrence_key( $day );

		// "Already sent" counts the people an earlier run reached (#2692). A
		// replay of this batch meets this run's own deliveries too, and those
		// are already counted as sent.
		$already = array_map( static fn( array $row ): int => $row['user_id'], array_filter( $page['rows'], static fn( array $row ): bool => RecipientResolver::ALREADY_SENT === $row['decision'] ) );
		$own     = array() === $already ? array() : DeliveryLog::delivered_among( $rule->id, $occurrence, $already, 'user', $run_id );

		// The people an announcement reached in this batch, told in the app
		// with one push (#3152).
		$pushed = array();
		foreach ( $page['rows'] as $row ) {
			switch ( $row['decision'] ) {
				case RecipientResolver::WILL_SEND:
					if ( ! $rule->send_to_user ) {
						// Personal e-mails off: the rule runs for its managers'
						// summary only, which lists whose date it is (#2336).
						DeliveryLog::count_once( $run_id, $rule->id, $row['user_id'], $occurrence, 'listed' );
						break;
					}
					if ( self::deliver( $run_id, $rule, $source, $row, $day, $today ) && $rule->is_announcement() ) {
						$pushed[] = $row['user_id'];
					}
					break;
				case RecipientResolver::ALREADY_SENT:
					if ( ! isset( $own[ $row['user_id'] ] ) ) {
						DeliveryLog::count_once( $run_id, $rule->id, $row['user_id'], $occurrence, 'already_sent' );
					}
					break;
				case RecipientResolver::OPTED_OUT:
				case RecipientResolver::NO_EMAIL:
				case RecipientResolver::OUT_OF_AUDIENCE:
					DeliveryLog::count_once( $run_id, $rule->id, $row['user_id'], $occurrence, $row['decision'] );
					break;
			}
		}

		\FreeFormCertificate\Core\AppPush::send( \FreeFormCertificate\Core\AppPush::ANNOUNCEMENT, $pushed );

		// The batch completed: its retry is not needed.
		$pending = wp_next_scheduled( self::BATCH_HOOK, $retry );
		if ( false !== $pending ) {
			wp_unschedule_event( $pending, self::BATCH_HOOK, $retry );
		}

		if ( $last ) {
			DeliveryLog::finish_run( $run_id );
		}
	}

	/**
	 * Claim, build and send one message.
	 *
	 * @param int                                                                              $run_id Run.
	 * @param Rule                                                                             $rule   Rule.
	 * @param DateSourceInterface|null                                                         $source Source.
	 * @param array{user_id: int, email: string, name: string, decision: string, forced: bool} $row Recipient.
	 * @param \DateTimeImmutable                                                               $day    Target day.
	 * @param \DateTimeImmutable                                                               $today  Today.
	 * @return bool Whether the e-mail went out.
	 */
	private static function deliver( int $run_id, Rule $rule, ?DateSourceInterface $source, array $row, \DateTimeImmutable $day, \DateTimeImmutable $today ): bool {
		if ( null === $source ) {
			return false;
		}

		// A dated rule once per date, an announcement once per rule (#2336).
		$occurrence = $rule->occurrence_key( $day );

		// Claim first: a concurrent run that loses the insert does not send.
		if ( ! DeliveryLog::claim( $run_id, $rule->id, $row['user_id'], $occurrence ) ) {
			return false;
		}

		try {
			$message = MessageBuilder::build( $rule, $source, $row, $day, $today );
			// A bulk message carries the one-click unsubscribe headers (#2336).
			$sent = SchedulingMailer::send( $row['email'], $message['subject'], $message['body'], array(), true, $rule->email_source(), $rule->appearance->document_args(), Unsubscribe::headers( $row['user_id'], $rule->opt_out_category() ) );
		} catch ( \Throwable $e ) {
			// One message that cannot be built or sent (a value that will not
			// decrypt, a mailer that throws) is one failure, not the end of
			// the batch (#2336).
			$sent = false;
		}

		if ( $sent ) {
			DeliveryLog::bump( $run_id, 'sent' );
			// A send that failed earlier in this run and went out on a retry
			// is one person, not a failure and a delivery (#2692).
			DeliveryLog::uncount( $run_id, $rule->id, $row['user_id'], $occurrence, 'failed' );
			if ( $row['forced'] ) {
				DeliveryLog::bump( $run_id, 'forced' );
			}
			return true;
		}

		// Refused before it left the plugin: count the failure and release the
		// claim, so a "Send now" over that day may try again. The daily job
		// never does: it only ever looks at today's target.
		DeliveryLog::release( $rule->id, $row['user_id'], $occurrence );
		DeliveryLog::count_once( $run_id, $rule->id, $row['user_id'], $occurrence, 'failed' );
		return false;
	}

	/**
	 * Queue the next batch, once.
	 *
	 * @param int    $run_id Run.
	 * @param string $target Target day.
	 * @param int    $after  Cursor.
	 * @return void
	 */
	private static function schedule( int $run_id, string $target, int $after ): void {
		$args = array( $run_id, $target, $after );
		if ( false === wp_next_scheduled( self::BATCH_HOOK, $args ) ) {
			wp_schedule_single_event( time() + self::BATCH_DELAY, self::BATCH_HOOK, $args );
		}
	}
}
