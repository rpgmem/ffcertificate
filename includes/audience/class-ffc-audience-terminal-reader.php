<?php
/**
 * Audience Terminal Reader
 *
 * Read-side of the check-in terminals repository (#2744). Writes live in
 * {@see AudienceTerminalWriter}.
 *
 * @package FreeFormCertificate\Audience
 * @since 7.0.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

use FreeFormCertificate\Core\ArrayValue;
use FreeFormCertificate\Core\TerminalTargetKey;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Every statement in this class runs against the plugin's own ffc_audience_terminals and ffc_audience_terminal_pairings tables, which WordPress exposes no API for. Nothing is cached: pairing and authentication read the state at the moment they decide.
/**
 * Read operations for terminals and the pairing codes that create them.
 *
 * @phpstan-type TerminalRow array{id: int, token_hash: string, device_hash: string, label: string, targets: list<int|string>, removed: array<int|string, int>, paired_by: int|null, paired_at: int, expires_at: int, last_seen_at: int|null, queued: int, readings: int, auto_end_hours: int|null, refused_after_revocation: int, location_id: string, join_public_key: string, join_key_at: int|null, next_token_hash: string|null, previous_token_hash: string|null, token_rotated_at: int|null, ended_reason: string, network_hash: string|null, network_changed_at: int|null, network_switches: int, network_alert_at: int|null, revoked_at: int|null, revoked_by: int|null}
 * @phpstan-type PairingRow array{id: int, code_hash: string, targets: list<int|string>, label: string, created_by: int|null, created_at: int, expires_at: int, used_at: int|null, terminal_id: int|null, auto_end_hours: int|null, location_id: string}
 *
 * @since 7.0.0
 */
class AudienceTerminalReader {
	use \FreeFormCertificate\Core\StaticRepositoryTrait;

	/**
	 * Terminals table name.
	 *
	 * @return string
	 */
	public static function terminals_table(): string {
		return self::db()->prefix . 'ffc_audience_terminals';
	}

	/**
	 * Pairings table name.
	 *
	 * @return string
	 */
	public static function pairings_table(): string {
		return self::db()->prefix . 'ffc_audience_terminal_pairings';
	}

	/**
	 * A pairing by the keyed hash of its code.
	 *
	 * @param string $code_hash Keyed hash.
	 * @return PairingRow|null
	 */
	public static function pairing_by_hash( string $code_hash ): ?array {
		$wpdb = self::db();
		$row  = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE code_hash = %s LIMIT 1', self::pairings_table(), $code_hash ),
			ARRAY_A
		);
		return is_array( $row ) ? self::shape_pairing( $row ) : null;
	}

	/**
	 * A terminal by id.
	 *
	 * @param int $id Row id.
	 * @return TerminalRow|null
	 */
	public static function terminal( int $id ): ?array {
		$wpdb = self::db();
		$row  = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d LIMIT 1', self::terminals_table(), $id ),
			ARRAY_A
		);
		return is_array( $row ) ? self::shape_terminal( $row ) : null;
	}

	/**
	 * A terminal by the SHA-256 of any token it holds or held (#3000), and
	 * which one: `current`, the token it calls with; `next`, the token the
	 * site offered and the terminal has not used yet; `previous`, the token
	 * the last rotation retired.
	 *
	 * @param string $token_hash Hash.
	 * @return array{terminal: TerminalRow, slot: string}|null
	 */
	public static function terminal_by_any_token_hash( string $token_hash ): ?array {
		$wpdb = self::db();
		$row  = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE token_hash = %s OR next_token_hash = %s OR previous_token_hash = %s LIMIT 1', self::terminals_table(), $token_hash, $token_hash, $token_hash ),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return null;
		}
		$terminal = self::shape_terminal( $row );
		if ( $terminal['token_hash'] === $token_hash ) {
			$slot = 'current';
		} elseif ( $terminal['next_token_hash'] === $token_hash ) {
			$slot = 'next';
		} else {
			$slot = 'previous';
		}
		return array(
			'terminal' => $terminal,
			'slot'     => $slot,
		);
	}

	/**
	 * The terminals that may still record attendance, newest first.
	 *
	 * @param int      $now       Unix time.
	 * @param int|null $paired_by Only those this operator paired, or null for all.
	 * @return list<TerminalRow>
	 */
	public static function active_terminals( int $now, ?int $paired_by = null ): array {
		$wpdb = self::db();
		$rows = null === $paired_by
			? $wpdb->get_results(
				$wpdb->prepare( 'SELECT * FROM %i WHERE revoked_at IS NULL AND expires_at > %d ORDER BY paired_at DESC, id DESC', self::terminals_table(), $now ),
				ARRAY_A
			)
			: $wpdb->get_results(
				$wpdb->prepare( 'SELECT * FROM %i WHERE revoked_at IS NULL AND expires_at > %d AND paired_by = %d ORDER BY paired_at DESC, id DESC', self::terminals_table(), $now, $paired_by ),
				ARRAY_A
			);
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = self::shape_terminal( $row );
		}
		return $out;
	}

	/**
	 * Every terminal still active, and those that ended (on their own or by
	 * hand) since a moment, newest first (#2748).
	 *
	 * @param int $since Unix time.
	 * @return list<TerminalRow>
	 */
	public static function recent_terminals( int $since ): array {
		$wpdb = self::db();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE ( revoked_at IS NULL AND expires_at >= %d ) OR revoked_at >= %d ORDER BY paired_at DESC, id DESC',
				self::terminals_table(),
				$since,
				$since
			),
			ARRAY_A
		);
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = self::shape_terminal( $row );
		}
		return $out;
	}

	/**
	 * How many active terminals hold a target.
	 *
	 * @param int|string $key A {@see TerminalTargetKey}; a booking id is one.
	 * @param int        $now Unix time.
	 * @return int
	 */
	public static function count_active_for_target( $key, int $now ): int {
		return count( self::active_for_target( $key, $now ) );
	}

	/**
	 * How many active terminals follow a GPS location (#2900).
	 *
	 * @param string $location_id GPS location id.
	 * @param int    $now         Unix time.
	 * @return int
	 */
	public static function count_active_for_location( string $location_id, int $now ): int {
		if ( '' === $location_id ) {
			return 0;
		}
		return count( array_filter( self::active_terminals( $now ), static fn( array $terminal ): bool => $location_id === $terminal['location_id'] ) );
	}

	/**
	 * The active terminals that hold a target (#2748), as an event's
	 * Check-in tab lists them.
	 *
	 * @param int|string $key A {@see TerminalTargetKey}; a booking id is one.
	 * @param int        $now Unix time.
	 * @return list<TerminalRow>
	 */
	public static function active_for_target( $key, int $now ): array {
		return self::holding( self::active_terminals( $now ), $key );
	}

	/**
	 * The terminals of a list that hold a target, for a caller that read the
	 * active terminals once and counts several targets against them (#2981).
	 *
	 * @param array $terminals Terminal rows, from {@see self::active_terminals()}.
	 * @param mixed $key       A {@see TerminalTargetKey} or a booking id.
	 * @phpstan-param list<TerminalRow> $terminals
	 * @return list<TerminalRow>
	 */
	public static function holding( array $terminals, $key ): array {
		$key = TerminalTargetKey::normalize( $key );
		return null === $key ? array() : array_values(
			array_filter(
				$terminals,
				static fn( array $terminal ): bool => in_array( $key, $terminal['targets'], true )
			)
		);
	}

	/**
	 * Type one raw terminal row.
	 *
	 * @param array<string, mixed> $row Raw row.
	 * @return TerminalRow
	 */
	private static function shape_terminal( array $row ): array {
		return array(
			'id'                       => ArrayValue::int( $row, 'id' ),
			'token_hash'               => ArrayValue::string( $row, 'token_hash' ),
			'device_hash'              => ArrayValue::string( $row, 'device_hash' ),
			'label'                    => ArrayValue::string( $row, 'label' ),
			// The column keeps its first name, `bookings` (#2744): it is stored.
			'targets'                  => self::targets( ArrayValue::string( $row, 'bookings' ) ),
			'removed'                  => self::removals( ArrayValue::string( $row, 'removed' ) ),
			'paired_by'                => self::nullable_int( $row, 'paired_by' ),
			'paired_at'                => ArrayValue::int( $row, 'paired_at' ),
			'expires_at'               => ArrayValue::int( $row, 'expires_at' ),
			'last_seen_at'             => self::nullable_int( $row, 'last_seen_at' ),
			'queued'                   => ArrayValue::int( $row, 'queued' ),
			'readings'                 => ArrayValue::int( $row, 'readings' ),
			'auto_end_hours'           => self::nullable_int( $row, 'auto_end_hours' ),
			'refused_after_revocation' => ArrayValue::int( $row, 'refused_after_revocation' ),
			'location_id'              => ArrayValue::string( $row, 'location_id' ),
			// Base64url of the raw P-256 point its sign-up codes are signed with (#2968).
			'join_public_key'          => ArrayValue::string( $row, 'join_public_key' ),
			'join_key_at'              => self::nullable_int( $row, 'join_key_at' ),
			// The token the site offered next, the one it replaced, and when (#3000).
			'next_token_hash'          => self::nullable_string( $row, 'next_token_hash' ),
			'previous_token_hash'      => self::nullable_string( $row, 'previous_token_hash' ),
			'token_rotated_at'         => self::nullable_int( $row, 'token_rotated_at' ),
			// Why the site ended the terminal itself, '' otherwise (#3000).
			'ended_reason'             => ArrayValue::string( $row, 'ended_reason' ),
			// The network it last called from, keyed, and how often it alternated (#3000).
			'network_hash'             => self::nullable_string( $row, 'network_hash' ),
			'network_changed_at'       => self::nullable_int( $row, 'network_changed_at' ),
			'network_switches'         => ArrayValue::int( $row, 'network_switches' ),
			'network_alert_at'         => self::nullable_int( $row, 'network_alert_at' ),
			'revoked_at'               => self::nullable_int( $row, 'revoked_at' ),
			'revoked_by'               => self::nullable_int( $row, 'revoked_by' ),
		);
	}

	/**
	 * Type one raw pairing row.
	 *
	 * @param array<string, mixed> $row Raw row.
	 * @return PairingRow
	 */
	private static function shape_pairing( array $row ): array {
		return array(
			'id'             => ArrayValue::int( $row, 'id' ),
			'code_hash'      => ArrayValue::string( $row, 'code_hash' ),
			'targets'        => self::targets( ArrayValue::string( $row, 'bookings' ) ),
			'label'          => ArrayValue::string( $row, 'label' ),
			'created_by'     => self::nullable_int( $row, 'created_by' ),
			'created_at'     => ArrayValue::int( $row, 'created_at' ),
			'expires_at'     => ArrayValue::int( $row, 'expires_at' ),
			'used_at'        => self::nullable_int( $row, 'used_at' ),
			'terminal_id'    => self::nullable_int( $row, 'terminal_id' ),
			'auto_end_hours' => self::nullable_int( $row, 'auto_end_hours' ),
			'location_id'    => ArrayValue::string( $row, 'location_id' ),
		);
	}

	/**
	 * A JSON list of target keys (#2890): booking ids as stored before, and
	 * `type:id` for any other target.
	 *
	 * @param string $json JSON text.
	 * @return list<int|string>
	 */
	public static function targets( string $json ): array {
		$list = json_decode( $json, true );
		return TerminalTargetKey::clean( is_array( $list ) ? $list : array() );
	}

	/**
	 * A JSON map of target key to the moment it left the queue (#2746).
	 *
	 * @param string $json JSON text.
	 * @return array<int|string, int>
	 */
	public static function removals( string $json ): array {
		$map = json_decode( $json, true );
		$out = array();
		foreach ( is_array( $map ) ? $map : array() as $key => $at ) {
			$key = TerminalTargetKey::normalize( $key );
			if ( null !== $key && is_numeric( $at ) && (int) $at > 0 ) {
				$out[ $key ] = (int) $at;
			}
		}
		return $out;
	}

	/**
	 * A nullable integer column.
	 *
	 * @param array<string, mixed> $row Raw row.
	 * @param string               $key Column.
	 * @return int|null
	 */
	private static function nullable_int( array $row, string $key ): ?int {
		return null === ( $row[ $key ] ?? null ) ? null : ArrayValue::int( $row, $key );
	}

	/**
	 * A nullable string column: null when empty too.
	 *
	 * @param array<string, mixed> $row Raw row.
	 * @param string               $key Column.
	 * @return string|null
	 */
	private static function nullable_string( array $row, string $key ): ?string {
		$value = ArrayValue::string( $row, $key );
		return '' === $value ? null : $value;
	}
}
