<?php
/**
 * Audience Terminal Schedule
 *
 * The check-in windows of the targets a terminal holds (#2746, #2890).
 *
 * @package FreeFormCertificate\Audience
 * @since 6.50.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

use FreeFormCertificate\Core\AttendanceTargetRegistry;
use FreeFormCertificate\Core\DateFormatter;
use FreeFormCertificate\Core\TerminalTargetKey;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * When each target of a terminal's queue takes readings.
 *
 * A target's planned window on one of its days comes from the target itself
 * ({@see TerminalTargetInterface::terminal_windows()}); for an audience
 * booking it runs from the moment check-in may open to the automatic close an
 * operator's window would get. A terminal reads for one target at a time, so
 * two targets whose windows cross cannot share a terminal; windows that only
 * touch, one closing at the moment the next opens, can.
 *
 * The planned window is what the queue is checked against. Whether a window
 * is actually open is the target's to say: an audience operator opens
 * check-in when the event starts, and the terminal shows it as open only then.
 *
 * Queues hold {@see TerminalTargetKey} values. The class name keeps the
 * module it was born in; the queue is no longer the audience's alone (#2890).
 *
 * @phpstan-import-type TerminalRow from AudienceTerminalReader
 * @phpstan-import-type TerminalWindow from \FreeFormCertificate\Core\TerminalTargetInterface
 * @phpstan-type PlannedWindow array{target: int|string, date: string, opens: int, closes: int}
 * @phpstan-type PlanEntry array{target: int|string, booking_id: int|string, title: string, place: string, date: string, opens: int, closes: int, opens_label: string, opens_time: string, closes_label: string, hours: string, open: bool, present: int, enrolled: int, ticket: bool, join: bool, join_note: string}
 */
final class AudienceTerminalSchedule {

	/**
	 * The planned check-in windows of one queued target.
	 *
	 * @param int|string $key A {@see TerminalTargetKey}.
	 * @return list<PlannedWindow> Empty for a key no terminal target answers.
	 */
	public static function windows( $key ): array {
		$found = AttendanceTargetRegistry::terminal( $key );
		if ( null === $found ) {
			return array();
		}
		$key = TerminalTargetKey::of( $found['target']->type(), $found['id'] );
		$out = array();
		foreach ( $found['target']->terminal_windows( $found['id'] ) as $window ) {
			$out[] = array(
				'target' => $key,
				'date'   => $window['date'],
				'opens'  => $window['opens'],
				'closes' => $window['closes'],
			);
		}
		return $out;
	}

	/**
	 * Whether two windows cross. Windows that only touch do not.
	 *
	 * @param array $a Window.
	 * @param array $b Window.
	 * @phpstan-param PlannedWindow $a
	 * @phpstan-param PlannedWindow $b
	 * @return bool
	 */
	public static function cross( array $a, array $b ): bool {
		return $a['opens'] < $b['closes'] && $b['opens'] < $a['closes'];
	}

	/**
	 * The first two targets of a queue whose windows still to come cross.
	 *
	 * @param array $keys Queued {@see TerminalTargetKey} values.
	 * @param int   $now  Unix time.
	 * @phpstan-param list<int|string> $keys
	 * @return array{0: int|string, 1: int|string}|null The two keys, in queue order.
	 */
	public static function collision( array $keys, int $now ): ?array {
		$windows = array();
		foreach ( $keys as $key ) {
			$windows[] = array(
				'key'     => $key,
				'windows' => array_values(
					array_filter(
						self::windows( $key ),
						static fn( array $w ): bool => $w['closes'] > $now
					)
				),
			);
		}
		$count = count( $windows );
		for ( $i = 0; $i < $count; $i++ ) {
			for ( $j = $i + 1; $j < $count; $j++ ) {
				foreach ( $windows[ $i ]['windows'] as $a ) {
					foreach ( $windows[ $j ]['windows'] as $b ) {
						if ( self::cross( $a, $b ) ) {
							return array( $windows[ $i ]['key'], $windows[ $j ]['key'] );
						}
					}
				}
			}
		}
		return null;
	}

	/**
	 * The refusal a crossing queue gives, naming both targets.
	 *
	 * @param array $keys Queued {@see TerminalTargetKey} values.
	 * @param int   $now  Unix time.
	 * @phpstan-param list<int|string> $keys
	 * @return \WP_Error|null
	 */
	public static function collision_error( array $keys, int $now ): ?\WP_Error {
		$pair = self::collision( $keys, $now );
		if ( null === $pair ) {
			return null;
		}
		return new \WP_Error(
			'ffc_terminal_overlap',
			sprintf(
				/* translators: 1: an event, 2: the event its check-in collides with */
				__( 'The check-in of "%1$s" overlaps the check-in of "%2$s". A terminal checks in one event at a time: put them on different terminals.', 'ffcertificate' ),
				self::title( $pair[1] ),
				self::title( $pair[0] )
			),
			array( 'status' => 409 )
		);
	}

	/**
	 * What a terminal shows: every window of its queue still to close, in
	 * the order they open (#2746).
	 *
	 * @param array $terminal Terminal row.
	 * @param int   $now      Unix time.
	 * @phpstan-param TerminalRow $terminal
	 * @return list<PlanEntry>
	 */
	public static function plan( array $terminal, int $now ): array {
		$out = array();
		foreach ( $terminal['targets'] as $key ) {
			$found = AttendanceTargetRegistry::terminal( $key );
			if ( null === $found ) {
				continue;
			}
			foreach ( $found['target']->terminal_windows( $found['id'] ) as $window ) {
				if ( $window['closes'] <= $now ) {
					continue;
				}
				$entry = $found['target']->terminal_entry( $found['id'], $window, $now );
				$join  = null !== AudienceTerminalJoinCode::join_page( $found['target'], $found['id'] );
				$out[] = array(
					'target'       => $key,
					// The name the kiosk script read before #2890; a script
					// cached from then still finds the entry by it.
					'booking_id'   => $key,
					'title'        => $entry['title'],
					'place'        => $entry['place'],
					'date'         => $window['date'],
					'opens'        => $window['opens'],
					'closes'       => $entry['closes'],
					'opens_label'  => DateFormatter::format_datetime( $window['opens'] ),
					'opens_time'   => DateFormatter::format_time( $window['opens'] ),
					'closes_label' => DateFormatter::format_time( $entry['closes'] ),
					'hours'        => $entry['hours'],
					'open'         => $entry['open'],
					'present'      => $entry['present'],
					'enrolled'     => $entry['enrolled'],
					// Whether a reading needs a ticket code, which the
					// terminal asks for before the QR (#2893).
					'ticket'       => ! empty( $entry['ticket'] ),
					// Whether the terminal offers its on-site sign-up code
					// while this entry is open (#2968).
					'join'         => $join,
					// Why an event offers no sign-up, for the operator
					// menu (#2968); '' when it offers one or chose not to.
					'join_note'    => $join ? '' : self::join_note( $found['target'], $found['id'] ),
				);
			}
		}
		usort( $out, static fn( array $a, array $b ): int => array( $a['opens'], is_int( $a['target'] ) ? 0 : 1, $a['target'] ) <=> array( $b['opens'], is_int( $b['target'] ) ? 0 : 1, $b['target'] ) );
		return self::one_at_a_time( $out, $now );
	}

	/**
	 * Why a booking offers no on-site sign-up (#2968): no certificate form
	 * is linked to it, which is what the sign-up is. A form, whose own
	 * switch says whether it takes sign-up, and a booking whose switch is
	 * off by choice, need no note.
	 *
	 * @param \FreeFormCertificate\Core\TerminalTargetInterface $target    The target.
	 * @param int                                               $target_id Id within the type.
	 * @return string
	 */
	private static function join_note( $target, int $target_id ): string {
		if ( ! $target instanceof AudienceAttendanceTarget ) {
			return '';
		}
		$booking = AudienceBookingReader::get_by_id( $target_id );
		if ( null === $booking || AudienceCheckinPolicy::join_form( $booking ) > 0 ) {
			return '';
		}
		return __( 'No certificate form is linked to this event, so the terminal offers no sign-up for people without the app.', 'ffcertificate' );
	}

	/**
	 * Items that overlap wait for the earlier one to close (#2900).
	 *
	 * A terminal paired to a location may hold items whose windows cross.
	 * The terminal shows one at a time: an item that opens while an earlier
	 * one is still open is shown from the moment that one closes, and one
	 * the earlier item covers entirely is not shown. Each reading names its
	 * own item, so this decides only what the screen shows.
	 *
	 * @param array $entries Plan entries, in the order they open.
	 * @param int   $now     Unix time.
	 * @phpstan-param list<PlanEntry> $entries
	 * @return list<PlanEntry>
	 */
	private static function one_at_a_time( array $entries, int $now ): array {
		$out  = array();
		$busy = 0;
		foreach ( $entries as $entry ) {
			if ( $entry['closes'] <= $busy ) {
				continue;
			}
			if ( $entry['opens'] < $busy ) {
				$entry['opens']       = $busy;
				$entry['opens_label'] = DateFormatter::format_datetime( $busy );
				$entry['opens_time']  = DateFormatter::format_time( $busy );
				$entry['open']        = $entry['open'] && $busy <= $now;
			}
			$busy  = $entry['closes'];
			$out[] = $entry;
		}
		return $out;
	}

	/**
	 * A queued target's name, or "Event #id" when no target answers the key.
	 *
	 * @param int|string $key A {@see TerminalTargetKey}.
	 * @return string
	 */
	public static function title( $key ): string {
		$found = AttendanceTargetRegistry::terminal( $key );
		if ( null !== $found ) {
			return $found['target']->terminal_title( $found['id'] );
		}
		$parts = TerminalTargetKey::parse( $key );
		/* translators: %d: event id */
		return sprintf( __( 'Event #%d', 'ffcertificate' ), null === $parts ? 0 : $parts['id'] );
	}
}
