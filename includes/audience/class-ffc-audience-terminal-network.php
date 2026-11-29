<?php
/**
 * AudienceTerminalNetwork
 *
 * Which network a terminal calls from, and an alert when it keeps
 * alternating between two (#3000).
 *
 * @package FreeFormCertificate\Audience
 * @since 7.0.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

use FreeFormCertificate\Core\ActivityLog;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A tablet at an entrance calls from one network. One that changes networks
 * once (another Wi-Fi, mobile data) is ordinary. One that goes back and forth,
 * each change soon after the one before, is what two copies of the same
 * terminal look like, each calling from its own place. The site records
 * that, writes the activity log and says so on the Terminals screen; it ends
 * nothing, because a weak Wi-Fi that drops to mobile data now and then can
 * look the same.
 *
 * The network is a keyed hash of the address's /24 or /48
 * ({@see \FreeFormCertificate\Core\IpAddress::network_fingerprint()}), never
 * the address.
 *
 * @phpstan-import-type TerminalRow from AudienceTerminalReader
 */
final class AudienceTerminalNetwork {

	/** How soon after the one before a change counts as part of a run, in seconds. */
	public const WINDOW = 15 * MINUTE_IN_SECONDS;

	/** How many changes in a run make an alert. */
	public const SWITCHES = 3;

	/** How long the Terminals screen keeps showing an alert, in seconds. */
	public const SHOWN = DAY_IN_SECONDS;

	/**
	 * Note the network a request came from.
	 *
	 * @param array  $terminal The terminal.
	 * @param string $network  Keyed hash of the caller's network, '' when unresolved.
	 * @param int    $now      Unix time.
	 * @phpstan-param TerminalRow $terminal
	 * @return TerminalRow
	 */
	public static function note( array $terminal, string $network, int $now ): array {
		if ( '' === $network || $terminal['network_hash'] === $network ) {
			return $terminal;
		}
		if ( null === $terminal['network_hash'] ) {
			// The first network it is seen from is no change.
			$switches = 0;
		} else {
			$last     = (int) $terminal['network_changed_at'];
			$switches = $last > 0 && $now - $last <= self::WINDOW ? $terminal['network_switches'] + 1 : 1;
		}
		$alert_at = (int) $terminal['network_alert_at'];
		if ( $switches >= self::SWITCHES && $now - $alert_at > self::WINDOW ) {
			$alert_at = $now;
			ActivityLog::log(
				'terminal_networks_alternating',
				ActivityLog::LEVEL_WARNING,
				array(
					'terminal_id' => $terminal['id'],
					'changes'     => $switches,
				)
			);
		}
		AudienceTerminalWriter::note_network( $terminal['id'], $network, $now, $switches, $alert_at );
		$terminal['network_hash']       = $network;
		$terminal['network_changed_at'] = $now;
		$terminal['network_switches']   = $switches;
		$terminal['network_alert_at']   = $alert_at;
		return $terminal;
	}

	/**
	 * Whether the Terminals screen should show a terminal's alert.
	 *
	 * @param array $terminal The terminal.
	 * @param int   $now      Unix time.
	 * @phpstan-param TerminalRow $terminal
	 * @return bool
	 */
	public static function alerting( array $terminal, int $now ): bool {
		$alert_at = (int) $terminal['network_alert_at'];
		return $alert_at > 0 && $now - $alert_at <= self::SHOWN && null === $terminal['revoked_at'];
	}
}
