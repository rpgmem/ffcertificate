<?php
/**
 * Terminal Target Interface
 *
 * What a self-service terminal needs from an attendance target (#2890): when
 * it can be read, what to show, and what one reading means. A module that
 * implements it can be put in a terminal's queue; the terminal code reads
 * nothing of the module's own tables.
 *
 * @package FreeFormCertificate\Core
 * @since   7.0.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * An attendance target a terminal can check in.
 *
 * @phpstan-import-type Verdict from TerminalVerdict
 * @phpstan-type TerminalWindow array{date: string, opens: int, closes: int}
 * @phpstan-type TerminalEntry array{title: string, place: string, hours: string, open: bool, closes: int, present: int, enrolled: int, ticket?: bool}
 * @phpstan-type TerminalReading array{user_id: int, name: string, ticket: bool, at: int, terminal_id: int, queued: bool, ticket_code: string}
 * @phpstan-type TerminalOffer array{id: int, title: string, location_ids: list<string>, opens: int, closes: int}
 * @phpstan-type TerminalCheckouts array{required: bool, pending: list<array{user_id: int, since: int}>, done: list<array{user_id: int, since: int, at: int}>}
 */
interface TerminalTargetInterface extends AttendanceTargetInterface {

	/**
	 * The planned check-in windows of a target, one per day it counts.
	 *
	 * A window is the stretch a terminal may read the target in: the overlap
	 * rule and the terminal's "next event" screen are built from it.
	 *
	 * @param int $target_id Id within the type.
	 * @return list<TerminalWindow> Empty when the target is gone or inactive.
	 */
	public function terminal_windows( int $target_id ): array;

	/**
	 * When the target ends, which is when a terminal holding it may stop.
	 *
	 * @param int $target_id Id within the type.
	 * @return int|null Unix time, or null when the target is gone or inactive.
	 */
	public function terminal_ends_at( int $target_id ): ?int;

	/**
	 * Why the target may not join a terminal's queue, beyond being active and
	 * ending in time, which the caller checks through {@see self::terminal_ends_at()}.
	 *
	 * @param int $target_id Id within the type.
	 * @return \WP_Error|null Null when it may.
	 */
	public function terminal_queue_error( int $target_id ): ?\WP_Error;

	/**
	 * The target's name, as the terminal, the operator and the overlap
	 * refusal show it.
	 *
	 * @param int $target_id Id within the type.
	 * @return string
	 */
	public function terminal_title( int $target_id ): string;

	/**
	 * What the terminal shows for one of the target's windows.
	 *
	 * `closes` may come before the window's planned close, when an operator
	 * closed check-in early; `open` says whether reading is open right now.
	 *
	 * @param int   $target_id Id within the type.
	 * @param array $window    One of {@see self::terminal_windows()}.
	 * @param int   $now       Unix time.
	 * @phpstan-param TerminalWindow $window
	 * @return TerminalEntry
	 */
	public function terminal_entry( int $target_id, array $window, int $now ): array;

	/**
	 * The certificate form a person without the app signs up on from the
	 * terminal's sign-up code (#2968), or 0 when the target takes no sign-up.
	 *
	 * The page the phone is sent to is the page that carries that form,
	 * {@see \FreeFormCertificate\Audience\AudienceTerminalJoinCode::join_page()}.
	 *
	 * @param int $target_id Id within the type.
	 * @return int
	 */
	public function terminal_join_form( int $target_id ): int;

	/**
	 * Why a target offers no on-site sign-up, for the operator's plan
	 * (#2981), or '' when there is nothing to explain: the target takes
	 * sign-up, or its own switch is off by choice.
	 *
	 * @param int $target_id Id within the type.
	 * @return string
	 */
	public function terminal_join_note( int $target_id ): string;

	/**
	 * The targets of this type a terminal paired to a place may hold, open
	 * now or within the next days, soonest first (#2981): the list the
	 * pairing and queue screens offer by GPS location.
	 *
	 * A type the terminal module lists another way returns none.
	 *
	 * @param int $now  Unix time.
	 * @param int $days How many days ahead.
	 * @return list<TerminalOffer>
	 */
	public function terminal_offered( int $now, int $days ): array;

	/**
	 * Whether the target counts a person only once they check out (#2974).
	 *
	 * An on-site sign-up for such a target is a check-in: the submission
	 * makes or reaches the account and issues no certificate.
	 *
	 * @param int $target_id Id within the type.
	 * @return bool
	 */
	public function terminal_requires_checkout( int $target_id ): bool;

	/**
	 * Whether an on-site sign-up's attendance, with the day it records,
	 * completes what the target asks before its certificate (#3231).
	 *
	 * A booking asks its attendance rule, so a sign-up on the first day of
	 * an event over several days issues nothing; the post-event form
	 * follows once the rule is met. A target that is the event itself
	 * answers true. The check-out is asked apart, by
	 * {@see self::terminal_requires_checkout()}.
	 *
	 * @param int $target_id Id within the type.
	 * @param int $user_id   The person, or 0 when the sign-up cannot name them yet: then only the day being recorded counts.
	 * @param int $now       Unix time of the sign-up.
	 * @return bool
	 */
	public function terminal_join_completes_attendance( int $target_id, int $user_id, int $now ): bool;

	/**
	 * The saved geolocation areas an on-site sign-up must be read inside
	 * (#3233), or none when the target asks for no place.
	 *
	 * A booking names, first found: the location the terminal that showed
	 * the code is paired to, the areas of the check-in window covering the
	 * moment, as the projected QR check-in does, then the location of the
	 * booking's environment. A target whose form carries its own location
	 * rule answers none: that rule already applies.
	 *
	 * @param int $target_id   Id within the type.
	 * @param int $terminal_id The terminal that showed the code.
	 * @param int $now         Unix time.
	 * @return list<string> Geofence location ids.
	 */
	public function terminal_join_areas( int $target_id, int $terminal_id, int $now ): array;

	/**
	 * Who still owes a check-out in one of the target's windows, and who
	 * already checked out (#2974), for the terminal's operator menu.
	 *
	 * `required` is false when the target counts a day on the check-in
	 * alone; both lists are then empty. `since` is the check-in, `at` the
	 * check-out. A person whose account is gone is left out.
	 *
	 * @param int   $target_id Id within the type.
	 * @param array $window    One of {@see self::terminal_windows()}.
	 * @phpstan-param TerminalWindow $window
	 * @return TerminalCheckouts
	 */
	public function terminal_checkouts( int $target_id, array $window ): array;

	/**
	 * What one verified reading means for the target, recorded or refused.
	 *
	 * The caller has already verified the code and that the terminal holds
	 * the target. A verdict whose status is {@see TerminalVerdict::RECORDED}
	 * or {@see TerminalVerdict::PENDING} wrote a record; the caller counts it
	 * on the terminal.
	 *
	 * The reading carries the person the code names (`user_id`, and their
	 * short `name`), whether the code carries the site's presence ticket for
	 * the target (`ticket`), its moment (`at`), the terminal that read it,
	 * whether it was queued offline and sent later (`queued`), and a code the
	 * person typed at the terminal for the target, or '' (`ticket_code`).
	 *
	 * @param int   $target_id Id within the type.
	 * @param array $reading   The reading.
	 * @phpstan-param TerminalReading $reading
	 * @return Verdict
	 */
	public function terminal_read( int $target_id, array $reading ): array;
}
