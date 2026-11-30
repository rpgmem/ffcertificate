<?php
/**
 * Audience Terminal Writer
 *
 * Write-side of the check-in terminals repository (#2744). Reads live in
 * {@see AudienceTerminalReader}.
 *
 * @package FreeFormCertificate\Audience
 * @since 7.0.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Every statement in this class runs against the plugin's own ffc_audience_terminals and ffc_audience_terminal_pairings tables, which WordPress exposes no API for; its reader caches nothing.
/**
 * Write operations for terminals and their pairing codes.
 *
 * @since 7.0.0
 */
class AudienceTerminalWriter {
	use \FreeFormCertificate\Core\StaticRepositoryTrait;

	/**
	 * Record a pairing code an operator generated.
	 *
	 * @param string   $code_hash Keyed hash of the code.
	 * @param array    $bookings  Target keys the terminal will hold ({@see \FreeFormCertificate\Core\TerminalTargetKey}).
	 * @param string   $label     What the operator called the terminal.
	 * @param int      $by        The operator.
	 * @param int      $now       Unix time.
	 * @param int      $expires   Unix time.
	 * @param int|null $auto_end_hours Hours after the last event the terminal ends itself; null for the Check-in settings.
	 * @param string   $location_id    The GPS location the terminal follows (#2900), or ''.
	 * @phpstan-param list<int|string> $bookings
	 * @return int The new row's id, or 0 on failure.
	 */
	public static function create_pairing( string $code_hash, array $bookings, string $label, int $by, int $now, int $expires, ?int $auto_end_hours = null, string $location_id = '' ): int {
		$wpdb = self::db();
		$ok   = $wpdb->insert(
			AudienceTerminalReader::pairings_table(),
			array(
				'code_hash'      => $code_hash,
				'label'          => $label,
				'bookings'       => (string) wp_json_encode( $bookings ),
				'created_by'     => $by,
				'created_at'     => $now,
				'expires_at'     => $expires,
				'auto_end_hours' => $auto_end_hours,
				'location_id'    => $location_id,
			),
			array( '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%s' )
		);
		return false === $ok ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * Spend a pairing code. Only one request can: the update names the
	 * conditions that make the code usable, so a second one changes nothing.
	 *
	 * @param int $id  Pairing id.
	 * @param int $now Unix time.
	 * @return bool Whether this call spent it.
	 */
	public static function spend_pairing( int $id, int $now ): bool {
		$wpdb = self::db();
		return self::run(
			$wpdb->prepare(
				'UPDATE %i SET used_at = %d WHERE id = %d AND used_at IS NULL AND expires_at >= %d',
				AudienceTerminalReader::pairings_table(),
				$now,
				$id,
				$now
			)
		) > 0;
	}

	/**
	 * Note which terminal a spent code created.
	 *
	 * @param int $id          Pairing id.
	 * @param int $terminal_id Terminal id.
	 * @return bool
	 */
	public static function link_pairing( int $id, int $terminal_id ): bool {
		$wpdb = self::db();
		return self::run(
			$wpdb->prepare( 'UPDATE %i SET terminal_id = %d WHERE id = %d', AudienceTerminalReader::pairings_table(), $terminal_id, $id )
		) > 0;
	}

	/**
	 * Record a paired terminal.
	 *
	 * @param string   $token_hash  SHA-256 of its token.
	 * @param string   $device_hash Keyed hash of the device id it sent.
	 * @param string   $label       Label.
	 * @param array    $bookings    Target keys it holds.
	 * @param int|null $by          The operator who generated the code.
	 * @param int      $now         Unix time.
	 * @param int      $expires     Unix time.
	 * @param int|null $auto_end_hours Hours after the last event the terminal ends itself; null for the Check-in settings.
	 * @param string   $location_id    The GPS location the terminal follows (#2900), or ''.
	 * @phpstan-param list<int|string> $bookings
	 * @return int The new row's id, or 0 on failure.
	 */
	public static function create_terminal( string $token_hash, string $device_hash, string $label, array $bookings, ?int $by, int $now, int $expires, ?int $auto_end_hours = null, string $location_id = '' ): int {
		$wpdb = self::db();
		$ok   = $wpdb->insert(
			AudienceTerminalReader::terminals_table(),
			array(
				'token_hash'     => $token_hash,
				'device_hash'    => $device_hash,
				'label'          => $label,
				'bookings'       => (string) wp_json_encode( $bookings ),
				'paired_by'      => $by,
				'paired_at'      => $now,
				'expires_at'     => $expires,
				'auto_end_hours' => $auto_end_hours,
				'location_id'    => $location_id,
			),
			array( '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%s' )
		);
		return false === $ok ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * End a terminal, if it is still active.
	 *
	 * @param int $id  Terminal id.
	 * @param int $by  Who ended it.
	 * @param int $now Unix time.
	 * @return bool Whether a terminal was ended.
	 */
	public static function revoke( int $id, int $by, int $now ): bool {
		$wpdb = self::db();
		return self::run(
			$wpdb->prepare(
				'UPDATE %i SET revoked_at = %d, revoked_by = %d WHERE id = %d AND revoked_at IS NULL',
				AudienceTerminalReader::terminals_table(),
				$now,
				$by,
				$id
			)
		) > 0;
	}

	/**
	 * End a terminal on the site's own decision (#3000), with the reason the
	 * Terminals screen shows, if it is still active.
	 *
	 * @param int    $id     Terminal id.
	 * @param string $reason Why, such as `token_reuse`.
	 * @param int    $now    Unix time.
	 * @return bool Whether a terminal was ended.
	 */
	public static function end_for( int $id, string $reason, int $now ): bool {
		$wpdb = self::db();
		return self::run(
			$wpdb->prepare(
				'UPDATE %i SET revoked_at = %d, ended_reason = %s WHERE id = %d AND revoked_at IS NULL',
				AudienceTerminalReader::terminals_table(),
				$now,
				$reason,
				$id
			)
		) > 0;
	}

	/**
	 * Record the network a terminal called from (#3000).
	 *
	 * @param int      $id         Terminal id.
	 * @param string   $hash       Keyed hash of its network.
	 * @param int|null $changed_at When it last changed network.
	 * @param int      $switches   Changes in a row, each soon after the one before.
	 * @param int|null $alert_at   When the screen was last told.
	 * @return bool
	 */
	public static function note_network( int $id, string $hash, ?int $changed_at, int $switches, ?int $alert_at ): bool {
		$wpdb = self::db();
		return self::run(
			$wpdb->prepare(
				'UPDATE %i SET network_hash = %s, network_changed_at = %d, network_switches = %d, network_alert_at = %d WHERE id = %d',
				AudienceTerminalReader::terminals_table(),
				$hash,
				(int) $changed_at,
				$switches,
				(int) $alert_at,
				$id
			)
		) > 0;
	}

	/**
	 * Offer a terminal its next token (#3000), while it still calls with the
	 * one the offer is made for.
	 *
	 * @param int    $id           Terminal id.
	 * @param string $current_hash SHA-256 of the token it calls with.
	 * @param string $next_hash    SHA-256 of the token offered.
	 * @return bool
	 */
	public static function offer_token( int $id, string $current_hash, string $next_hash ): bool {
		$wpdb = self::db();
		return self::run(
			$wpdb->prepare(
				'UPDATE %i SET next_token_hash = %s WHERE id = %d AND token_hash = %s AND revoked_at IS NULL',
				AudienceTerminalReader::terminals_table(),
				$next_hash,
				$id,
				$current_hash
			)
		) > 0;
	}

	/**
	 * Make the offered token the terminal's own (#3000): the one it called
	 * with until now is kept as the previous token, so a copy of it that
	 * calls later is recognised. Only one request can win, so two that use
	 * the new token together promote it once.
	 *
	 * @param int    $id        Terminal id.
	 * @param string $next_hash SHA-256 of the offered token.
	 * @param int    $now       Unix time.
	 * @return bool Whether this call promoted it.
	 */
	public static function promote_token( int $id, string $next_hash, int $now ): bool {
		$wpdb = self::db();
		return self::run(
			$wpdb->prepare(
				'UPDATE %i SET previous_token_hash = token_hash, token_hash = next_token_hash, next_token_hash = NULL, token_rotated_at = %d WHERE id = %d AND next_token_hash = %s AND revoked_at IS NULL',
				AudienceTerminalReader::terminals_table(),
				$now,
				$id,
				$next_hash
			)
		) > 0;
	}

	/**
	 * Replace the events of an active terminal (#2746).
	 *
	 * @param int                    $id       Terminal id.
	 * @param array                  $bookings Target keys it holds now.
	 * @param array<int|string, int> $removed When each target it no longer holds left.
	 * @param int                    $expires  Unix time.
	 * @phpstan-param list<int|string> $bookings
	 * @return bool Whether an active terminal was changed.
	 */
	public static function set_bookings( int $id, array $bookings, array $removed, int $expires ): bool {
		$wpdb = self::db();
		return self::run(
			$wpdb->prepare(
				'UPDATE %i SET bookings = %s, removed = %s, expires_at = %d WHERE id = %d AND revoked_at IS NULL',
				AudienceTerminalReader::terminals_table(),
				(string) wp_json_encode( $bookings ),
				(string) wp_json_encode( (object) $removed ),
				$expires,
				$id
			)
		) > 0;
	}

	/**
	 * Make an active terminal follow a GPS location from now on (#2900),
	 * with the queue that location holds.
	 *
	 * @param int                    $id          Terminal id.
	 * @param string                 $location_id GPS location id.
	 * @param array                  $bookings    Target keys the location holds now.
	 * @param array<int|string, int> $removed     When each target it no longer holds left.
	 * @param int                    $expires     Unix time.
	 * @phpstan-param list<int|string> $bookings
	 * @return bool Whether an active terminal was changed.
	 */
	public static function set_location( int $id, string $location_id, array $bookings, array $removed, int $expires ): bool {
		$wpdb = self::db();
		return self::run(
			$wpdb->prepare(
				'UPDATE %i SET location_id = %s, bookings = %s, removed = %s, expires_at = %d WHERE id = %d AND revoked_at IS NULL',
				AudienceTerminalReader::terminals_table(),
				$location_id,
				(string) wp_json_encode( $bookings ),
				(string) wp_json_encode( (object) $removed ),
				$expires,
				$id
			)
		) > 0;
	}

	/**
	 * Note that a terminal was heard from, and how many readings it said it
	 * holds unsent.
	 *
	 * @param int $id     Terminal id.
	 * @param int $now    Unix time.
	 * @param int $queued Readings waiting on the terminal.
	 * @return bool
	 */
	public static function touch( int $id, int $now, int $queued = 0 ): bool {
		$wpdb = self::db();
		return self::run(
			$wpdb->prepare( 'UPDATE %i SET last_seen_at = %d, queued = %d WHERE id = %d', AudienceTerminalReader::terminals_table(), $now, max( 0, $queued ), $id )
		) > 0;
	}

	/**
	 * Set the public key a terminal signs its on-site sign-up codes with
	 * (#2968). A terminal whose browser lost its key sends a new one, which
	 * replaces the old.
	 *
	 * @param int    $id  Terminal id.
	 * @param string $key Base64url of the raw P-256 point.
	 * @param int    $now Unix time.
	 * @return bool
	 */
	public static function set_join_key( int $id, string $key, int $now ): bool {
		$wpdb = self::db();
		return self::run(
			$wpdb->prepare( 'UPDATE %i SET join_public_key = %s, join_key_at = %d WHERE id = %d AND revoked_at IS NULL', AudienceTerminalReader::terminals_table(), $key, $now, $id )
		) > 0;
	}

	/**
	 * Count one attendance a terminal recorded (#2748).
	 *
	 * @param int $id Terminal id.
	 * @return bool
	 */
	public static function count_reading( int $id ): bool {
		$wpdb = self::db();
		return self::run(
			$wpdb->prepare( 'UPDATE %i SET readings = readings + 1 WHERE id = %d', AudienceTerminalReader::terminals_table(), $id )
		) > 0;
	}

	/**
	 * Count queued readings a revoked terminal took after its revocation
	 * (#2802).
	 *
	 * @param int $id    Terminal id.
	 * @param int $count How many.
	 * @return bool
	 */
	public static function count_refused_after_revocation( int $id, int $count ): bool {
		if ( $count <= 0 ) {
			return false;
		}
		$wpdb = self::db();
		return self::run(
			$wpdb->prepare( 'UPDATE %i SET refused_after_revocation = refused_after_revocation + %d WHERE id = %d', AudienceTerminalReader::terminals_table(), $count, $id )
		) > 0;
	}

	/**
	 * Delete pairing codes that expired before a moment. A spent or expired
	 * code pairs nothing, so the row only takes space.
	 *
	 * @param int $before Unix time.
	 * @return int Rows deleted.
	 */
	public static function purge_pairings( int $before ): int {
		$wpdb = self::db();
		return self::run(
			$wpdb->prepare( 'DELETE FROM %i WHERE expires_at < %d', AudienceTerminalReader::pairings_table(), $before )
		);
	}

	/**
	 * Delete the pairing codes that have expired, on the daily cleanup
	 * (#2985). Nothing reads a code after it expires: a pairing looks one up
	 * by its hash only to redeem it.
	 *
	 * @return void
	 */
	public static function purge_expired_pairings(): void {
		self::purge_pairings( time() );
	}

	/**
	 * Run one prepared statement.
	 *
	 * @param string|null $sql Prepared SQL.
	 * @return int Rows affected.
	 */
	private static function run( ?string $sql ): int {
		// `prepare()` returns `string|null`, and `query()` takes a string only.
		$rows = is_string( $sql ) ? self::db()->query( $sql ) : false; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepare()'s output, held to test its type.
		return is_int( $rows ) ? $rows : 0;
	}
}
