<?php
/**
 * Terminal Join Refusals
 *
 * Writes the activity-log entry for a refused on-site sign-up (#2973).
 *
 * @package FreeFormCertificate\Core
 * @since 6.50.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One `terminal_join_refused` entry per reason and subject per window.
 *
 * The code page is public, so a refusal there can repeat as fast as anyone
 * asks. The first refusal of a window is written at once; the ones after it
 * only count, and the next entry written after the window says how many it
 * folded. The count is kept for a day, so a quiet stretch does not lose it.
 */
final class TerminalJoinRefusals {

	/**
	 * The activity-log action.
	 */
	public const ACTION = 'terminal_join_refused';

	/**
	 * Seconds during which repeated refusals fold into the last entry.
	 */
	public const WINDOW = 600;

	/**
	 * Transient prefix of the folding state.
	 */
	private const PREFIX = 'ffc_join_refusal_';

	/**
	 * Seconds the folding state is kept.
	 */
	private const KEEP = DAY_IN_SECONDS;

	/**
	 * Record a refusal.
	 *
	 * @param string             $reason  Why: a code error code, `pass_expired` or `booking_refused`.
	 * @param array<string, int> $subject What it was for: `terminal_id`, `form_id` or `booking_id`.
	 * @param int|null           $now     Unix time; the tests pass their own.
	 * @return bool Whether an entry was written.
	 */
	public static function record( string $reason, array $subject, ?int $now = null ): bool {
		$now    = $now ?? time();
		$reason = substr( (string) preg_replace( '/[^a-z0-9_]/', '', strtolower( $reason ) ), 0, 64 );
		ksort( $subject );
		$key   = self::PREFIX . substr( hash( 'sha256', $reason . '|' . http_build_query( $subject ) ), 0, 32 );
		$state = get_transient( $key );
		$until = is_array( $state ) && isset( $state['until'] ) ? (int) $state['until'] : 0;
		$held  = is_array( $state ) && isset( $state['folded'] ) ? (int) $state['folded'] : 0;

		if ( $now < $until ) {
			set_transient(
				$key,
				array(
					'until'  => $until,
					'folded' => $held + 1,
				),
				self::KEEP
			);
			return false;
		}

		set_transient(
			$key,
			array(
				'until'  => $now + self::WINDOW,
				'folded' => 0,
			),
			self::KEEP
		);
		$context = array( 'reason' => $reason ) + $subject;
		if ( $held > 0 ) {
			$context['folded'] = $held;
		}
		return ActivityLog::log( self::ACTION, ActivityLog::LEVEL_WARNING, $context );
	}
}
