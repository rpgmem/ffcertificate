<?php
/**
 * NextFreeSlot
 *
 * The first time a personal calendar can still be booked, for the line under
 * each calendar on the app's Book view (#3221). It asks the same slot reader
 * the booking page asks, day by day from today, and stops at the first day
 * with a place, so what it says is what the page would offer.
 *
 * @package FreeFormCertificate\SelfScheduling
 * @since   7.4.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\SelfScheduling;

use FreeFormCertificate\Repositories\CalendarRepository;
use FreeFormCertificate\Scheduling\CalendarSessions;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Finds and caches the next free slot of a personal calendar.
 */
class NextFreeSlot {

	/**
	 * The most days ahead it looks: the line is a hint, and a calendar with
	 * nothing free in this window reads as such rather than costing a scan of
	 * its whole advance window on every miss.
	 */
	public const DAYS = 14;

	/**
	 * How long an answer is kept, in seconds. A booking made in the meantime
	 * can leave the hint one slot early; the booking page is what decides.
	 */
	public const TTL = 300;

	/**
	 * The slot reader.
	 *
	 * @var AppointmentHandler|null
	 */
	private $handler;

	/**
	 * The calendar store.
	 *
	 * @var CalendarRepository|null
	 */
	private $calendars;

	/**
	 * Both collaborators can be handed in by a test.
	 *
	 * @param AppointmentHandler|null $handler   Slot reader.
	 * @param CalendarRepository|null $calendars Calendar store.
	 */
	public function __construct( ?AppointmentHandler $handler = null, ?CalendarRepository $calendars = null ) {
		$this->handler   = $handler;
		$this->calendars = $calendars;
	}

	/**
	 * The next free slot of the calendar a post holds, or null when none is
	 * free within {@see self::DAYS} days or the calendar cannot be booked.
	 *
	 * The answer is cached per calendar and per bypass, because a holder of
	 * the bypass capability is offered slots others are not.
	 *
	 * @param int $post_id The `ffc_self_scheduling` post.
	 * @return array{date: string, time: string}|null Wall-clock date and time.
	 */
	public function of_post( int $post_id ): ?array {
		$bypass = CalendarRepository::userHasSchedulingBypass( null, $post_id ) ? 1 : 0;
		$key    = 'ffc_app_next_free_' . $post_id . '_' . $bypass;
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return isset( $cached['date'], $cached['time'] ) ? array(
				'date' => (string) $cached['date'],
				'time' => (string) $cached['time'],
			) : null;
		}
		$found = $this->scan( $post_id );
		set_transient( $key, null === $found ? array() : $found, self::TTL );
		return $found;
	}

	/**
	 * The scan itself, uncached.
	 *
	 * @param int $post_id The `ffc_self_scheduling` post.
	 * @return array{date: string, time: string}|null
	 */
	private function scan( int $post_id ): ?array {
		$calendar = $this->calendars()->findByPostId( $post_id );
		if ( null === $calendar || 'active' !== ( $calendar['status'] ?? '' ) ) {
			return null;
		}
		$id   = (int) ( $calendar['id'] ?? 0 );
		$days = self::DAYS;
		// The advance window is the validator's rule, and it applies where the
		// weekly pattern does, as on the booking page.
		$advance = (int) ( $calendar['advance_booking_max'] ?? 0 );
		if ( 'custom' !== ( $calendar['schedule_type'] ?? 'regular' ) && $advance > 0 ) {
			$days = min( $days, $advance + 1 );
		}
		$sessions = CalendarSessions::of_calendar( $calendar );
		$scopes   = CalendarSessions::in_use( $sessions ) ? array_column( CalendarSessions::active( $sessions ), 'id' ) : array( null );

		$today = new \DateTimeImmutable( 'today', wp_timezone() );
		for ( $offset = 0; $offset < $days; $offset++ ) {
			$day  = $today->modify( '+' . $offset . ' days' )->format( 'Y-m-d' );
			$time = $this->first_time( $id, $day, $scopes );
			if ( null !== $time ) {
				return array(
					'date' => $day,
					'time' => $time,
				);
			}
		}
		return null;
	}

	/**
	 * The earliest slot of a day with a place left, across the sessions.
	 *
	 * @param int               $id     Calendar id.
	 * @param string            $day    Wall-clock 'Y-m-d'.
	 * @param array<int, mixed> $scopes Session ids, or a single null.
	 * @return string|null 'H:i'.
	 */
	private function first_time( int $id, string $day, array $scopes ): ?string {
		$first = null;
		foreach ( $scopes as $session ) {
			$slots = $this->handler()->get_available_slots( $id, $day, $session );
			if ( ! is_array( $slots ) ) {
				continue;
			}
			foreach ( $slots as $slot ) {
				// A full slot is listed when its waitlist has room; that is
				// not a free time.
				if ( (int) ( $slot['available'] ?? 0 ) < 1 ) {
					continue;
				}
				$time = substr( (string) ( $slot['time'] ?? '' ), 0, 5 );
				if ( '' !== $time && ( null === $first || $time < $first ) ) {
					$first = $time;
				}
			}
		}
		return $first;
	}

	/**
	 * The slot reader, made on first use.
	 *
	 * @return AppointmentHandler
	 */
	private function handler(): AppointmentHandler {
		if ( null === $this->handler ) {
			$this->handler = new AppointmentHandler();
		}
		return $this->handler;
	}

	/**
	 * The calendar store, made on first use.
	 *
	 * @return CalendarRepository
	 */
	private function calendars(): CalendarRepository {
		if ( null === $this->calendars ) {
			$this->calendars = new CalendarRepository();
		}
		return $this->calendars;
	}
}
