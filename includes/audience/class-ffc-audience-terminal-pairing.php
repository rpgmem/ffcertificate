<?php
/**
 * Audience Terminal Pairing
 *
 * Pairing codes, the terminals they create and the tokens terminals use
 * (#2744).
 *
 * @package FreeFormCertificate\Audience
 * @since 7.0.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

use FreeFormCertificate\Core\ActivityLog;
use FreeFormCertificate\Core\AttendanceTargetRegistry;
use FreeFormCertificate\Core\AuthCodeService;
use FreeFormCertificate\Core\EcdsaP256;
use FreeFormCertificate\Core\Encryption;
use FreeFormCertificate\Core\TerminalTargetKey;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pair, authenticate and end terminals.
 *
 * An operator generates a code for the bookings a terminal will serve. The
 * code is `P-XXXX-XXXX-XXXX`: the verification-code scheme with a virtual
 * prefix the verification page refuses before any lookup (#2739). It lives
 * five minutes, pairs once, and the site keeps only its keyed hash.
 *
 * The terminal sends the code with an id it generated for itself, and gets
 * back a token: random, returned once, stored only as its SHA-256. The
 * token is limited to those bookings, ends a set time after the last of them
 * ends (two hours unless the Check-in settings say otherwise), can be ended by hand, and is attributed to the operator who
 * generated the code.
 *
 * @phpstan-import-type TerminalRow from AudienceTerminalReader
 */
final class AudienceTerminalPairing {

	/**
	 * What pairing, listing and ending terminals need.
	 */
	public const CAP = 'ffc_manage_audiences_terminals';

	/**
	 * How long a code lives, in seconds.
	 */
	public const CODE_TTL = 300;

	/**
	 * How far ahead a booking may end, in days.
	 */
	public const DAYS_AHEAD = 7;

	/**
	 * Bookings one terminal may hold.
	 */
	public const MAX_BOOKINGS = 10;

	/**
	 * The virtual prefix of a pairing code.
	 */
	public const PREFIX = 'P';

	/**
	 * The limits in force: Scheduling → Settings → Check-in (#2748), then the
	 * filter.
	 *
	 * @return array{site: int, booking: int}
	 */
	public static function limits(): array {
		$site  = AudienceCheckinSettings::site_limit();
		$event = AudienceCheckinSettings::event_limit();
		/**
		 * Filters how many terminals may be active at once (#2744). The
		 * values arrive from the Check-in settings (#2748).
		 *
		 * @since 7.0.0
		 * @param array<string, mixed> $limits Per site (`site`) and per booking (`booking`).
		 */
		$limits = apply_filters(
			'ffc_terminal_limits',
			array(
				'site'    => $site,
				'booking' => $event,
			)
		);
		return array(
			'site'    => max( 1, isset( $limits['site'] ) && is_numeric( $limits['site'] ) ? (int) $limits['site'] : $site ),
			'booking' => max( 1, isset( $limits['booking'] ) && is_numeric( $limits['booking'] ) ? (int) $limits['booking'] : $event ),
		);
	}

	/**
	 * Generate a pairing code.
	 *
	 * @param int      $user_id        The operator.
	 * @param array    $bookings       Target keys ({@see TerminalTargetKey}); a booking id is one.
	 * @param string   $label          What to call the terminal.
	 * @param int      $now            Unix time.
	 * @param int|null $auto_end_hours Hours after the last event the terminal ends itself (#2781); null for the Check-in settings.
	 * @param string   $location_id    A GPS location the terminal follows instead of chosen events (#2900), or ''.
	 * @phpstan-param array<mixed> $bookings
	 * @return array{code: string, expires_at: int, bookings: list<int|string>}|\WP_Error
	 */
	public static function create_code( int $user_id, array $bookings, string $label, int $now, ?int $auto_end_hours = null, string $location_id = '' ) {
		if ( '' !== $location_id ) {
			// A location's items are taken as they are: one may be empty
			// today and fill later, and items may overlap, each reading
			// naming its own (#2900).
			if ( ! AudienceTerminalLocation::exists( $location_id ) ) {
				return new \WP_Error( 'ffc_terminal_location', __( 'There is no such location. Choose one of the locations of Settings → Geolocation.', 'ffcertificate' ), array( 'status' => 400 ) );
			}
			$bookings = AudienceTerminalLocation::items( $location_id, $now );
			$limit    = self::site_limit_error( $now );
		} else {
			$bookings = TerminalTargetKey::clean( $bookings );
			$invalid  = self::queue_error( $bookings, $now );
			if ( null !== $invalid ) {
				return $invalid;
			}
			$limit = self::limit_error( $bookings, $now );
		}
		if ( null !== $limit ) {
			return $limit;
		}

		$label          = self::clean_label( $label );
		$auto_end_hours = self::clean_auto_end( $auto_end_hours );
		for ( $attempt = 0; $attempt < 5; $attempt++ ) {
			$code = self::PREFIX . '-' . AuthCodeService::generate_auth_code();
			$id   = AudienceTerminalWriter::create_pairing( self::code_hash( $code ), $bookings, $label, $user_id, $now, $now + self::CODE_TTL, $auto_end_hours, $location_id );
			if ( $id > 0 ) {
				ActivityLog::log(
					'terminal_pairing_created',
					ActivityLog::LEVEL_INFO,
					array(
						'pairing_id'  => $id,
						'bookings'    => $bookings,
						'location_id' => $location_id,
					),
					$user_id
				);
				return array(
					'code'       => $code,
					'expires_at' => $now + self::CODE_TTL,
					'bookings'   => $bookings,
				);
			}
		}
		return new \WP_Error( 'ffc_terminal_code', __( 'The pairing code could not be saved. Try again.', 'ffcertificate' ), array( 'status' => 500 ) );
	}

	/**
	 * Pair a terminal with a code.
	 *
	 * @param string $code      What the terminal read or the operator typed.
	 * @param string $device_id The id the terminal generated for itself.
	 * @param string $address   Keyed fingerprint of the caller's address.
	 * @param int    $now       Unix time.
	 * @param string $join_key  Base64url of the public key the terminal signs its sign-up codes with (#2968), or ''.
	 * @return array{token: string, terminal_id: int, label: string, bookings: list<int|string>, expires_at: int, join_key: string}|\WP_Error
	 */
	public static function pair( string $code, string $device_id, string $address, int $now, string $join_key = '' ) {
		$device_id = self::clean_device( $device_id );
		if ( '' === $device_id ) {
			return new \WP_Error( 'ffc_terminal_device', __( 'This terminal sent no device id. Reload the page and try again.', 'ffcertificate' ), array( 'status' => 400 ) );
		}
		$device_hash = Encryption::keyed_hash( $device_id, 'terminal_device' );
		// The key every request is signed with (#3000): without one the
		// terminal could not prove it is itself, so it is not paired.
		$raw_key = AudienceTerminalJoinCode::decode( $join_key );
		if ( null === $raw_key || '' === $raw_key || ! EcdsaP256::valid_public( $raw_key ) ) {
			return new \WP_Error( 'ffc_terminal_join_key', __( 'This terminal could not make its key. Check that the browser keeps site data, reload the page and try again.', 'ffcertificate' ), array( 'status' => 400 ) );
		}

		$wait = AudienceTerminalLockout::wait( $device_hash, $address, $now );
		if ( $wait > 0 ) {
			return self::locked( $wait );
		}

		$pairing = AudienceTerminalReader::pairing_by_hash( self::code_hash( $code ) );
		$usable  = null !== $pairing && null === $pairing['used_at'] && $pairing['expires_at'] >= $now;
		if ( ! $usable ) {
			return self::wrong_code( $device_hash, $address, $now );
		}
		// A full site or event refuses before the code is spent, so the
		// operator can end a terminal and the same code still works.
		$follows = '' !== $pairing['location_id'];
		$limit   = $follows ? self::site_limit_error( $now ) : self::limit_error( $pairing['targets'], $now );
		if ( null !== $limit ) {
			return $limit;
		}
		if ( ! AudienceTerminalWriter::spend_pairing( $pairing['id'], $now ) ) {
			return self::wrong_code( $device_hash, $address, $now );
		}
		// A terminal that follows a location does not end after an event:
		// its end moves forward each time it follows the location (#2900).
		$expires = $follows ? AudienceTerminalLocation::expiry( $now, $now ) : self::expiry( $pairing['targets'], $now, $pairing['auto_end_hours'] );
		$token   = bin2hex( random_bytes( 32 ) );
		$id      = AudienceTerminalWriter::create_terminal( self::token_hash( $token ), $device_hash, $pairing['label'], $pairing['targets'], $pairing['created_by'], $now, $expires, $pairing['auto_end_hours'], $pairing['location_id'] );
		if ( $id <= 0 ) {
			return new \WP_Error( 'ffc_terminal_save', __( 'The terminal could not be saved. Generate a new code and try again.', 'ffcertificate' ), array( 'status' => 500 ) );
		}
		AudienceTerminalWriter::link_pairing( $pairing['id'], $id );
		AudienceTerminalLockout::succeed( $device_hash );
		// The key is set once, here: a request signed by any other key is
		// refused (#3000), so a lost key means pairing again.
		$registered = self::register_join_key( $id, $join_key, $now );
		if ( is_wp_error( $registered ) ) {
			AudienceTerminalWriter::revoke( $id, (int) $pairing['created_by'], $now );
			return $registered;
		}

		ActivityLog::log(
			'terminal_paired',
			ActivityLog::LEVEL_INFO,
			array(
				'terminal_id' => $id,
				'bookings'    => $pairing['targets'],
				'expires_at'  => $expires,
			),
			(int) $pairing['created_by']
		);

		return array(
			'token'       => $token,
			'terminal_id' => $id,
			'label'       => $pairing['label'],
			'bookings'    => $pairing['targets'],
			'expires_at'  => $expires,
			'join_key'    => $registered,
		);
	}

	/**
	 * Register the public key a terminal signs its requests and its on-site
	 * sign-up codes with (#2968, #3000). The terminal makes the key pair in
	 * its browser and keeps the secret half there; it is registered once, at
	 * pairing, and a terminal whose browser lost it pairs again.
	 *
	 * @param int    $terminal_id Terminal id.
	 * @param string $key         Base64url of the raw P-256 point.
	 * @param int    $now         Unix time.
	 * @return string|\WP_Error The key's fingerprint ({@see self::join_key_id()}).
	 */
	public static function register_join_key( int $terminal_id, string $key, int $now ) {
		$raw = AudienceTerminalJoinCode::decode( $key );
		if ( null === $raw || '' === $raw || ! EcdsaP256::valid_public( $raw ) ) {
			return new \WP_Error( 'ffc_terminal_join_key', __( 'This is not a key the site can use. Reload the terminal and try again.', 'ffcertificate' ), array( 'status' => 400 ) );
		}
		$key = AudienceTerminalJoinCode::encode( $raw );
		if ( ! AudienceTerminalWriter::set_join_key( $terminal_id, $key, $now ) ) {
			return new \WP_Error( 'ffc_terminal_save', __( 'The terminal could not be saved. Try again.', 'ffcertificate' ), array( 'status' => 500 ) );
		}
		return self::join_key_id( $key );
	}

	/**
	 * A short fingerprint of a registered key, for the terminal to tell
	 * whether the key it holds is the one the site checks: the first 16 hex
	 * digits of the SHA-256 of the raw point; '' for no key.
	 *
	 * @param string $key Base64url of the raw point, or ''.
	 * @return string
	 */
	public static function join_key_id( string $key ): string {
		$raw = AudienceTerminalJoinCode::decode( $key );
		return null === $raw || '' === $raw ? '' : substr( hash( 'sha256', $raw ), 0, 16 );
	}

	/**
	 * Change the events of an active terminal, from the app or the admin
	 * (#2746). The terminal picks the change up the next time it asks for
	 * its schedule.
	 *
	 * The new queue is held to the rules a pairing is: at least one event,
	 * at most {@see self::MAX_BOOKINGS}, each active and ending within
	 * {@see self::DAYS_AHEAD} days, no two whose check-in windows cross, and
	 * an added event not already held by as many terminals as it may be.
	 * An event that leaves keeps every reading taken for it: the moment it
	 * left is kept, so a reading the terminal took offline before then is
	 * still recorded when it syncs.
	 *
	 * @param int   $id       Terminal id.
	 * @param array $bookings The target keys it should hold ({@see TerminalTargetKey}).
	 * @param int   $by       Who changes it.
	 * @param bool  $any      Whether they may change a terminal someone else paired.
	 * @param int   $now      Unix time.
	 * @phpstan-param array<mixed> $bookings
	 * @return TerminalRow|\WP_Error The terminal as it is now.
	 */
	public static function update_bookings( int $id, array $bookings, int $by, bool $any, int $now ) {
		$terminal = AudienceTerminalReader::terminal( $id );
		if ( null === $terminal || ( ! $any && $terminal['paired_by'] !== $by ) || null !== $terminal['revoked_at'] || $terminal['expires_at'] <= $now ) {
			return new \WP_Error( 'ffc_terminal_missing', __( 'There is no such terminal.', 'ffcertificate' ), array( 'status' => 404 ) );
		}
		if ( '' !== $terminal['location_id'] ) {
			// Its queue is the location's (#2900): a change made here would
			// be undone the next time the terminal follows the location.
			return new \WP_Error( 'ffc_terminal_follows_location', __( 'This terminal follows a location: its events change with the location. End it and pair it again to choose events.', 'ffcertificate' ), array( 'status' => 409 ) );
		}
		$bookings = TerminalTargetKey::clean( $bookings );
		$invalid  = self::queue_error( $bookings, $now );
		if ( null !== $invalid ) {
			return $invalid;
		}
		$added   = array_values( array_diff( $bookings, $terminal['targets'] ) );
		$dropped = array_values( array_diff( $terminal['targets'], $bookings ) );
		if ( array() === $added && array() === $dropped ) {
			return $terminal;
		}
		$limit = self::booking_limit_error( $added, $now );
		if ( null !== $limit ) {
			return $limit;
		}

		$removed = $terminal['removed'];
		foreach ( $dropped as $key ) {
			$removed[ $key ] = $now;
		}
		foreach ( $added as $key ) {
			unset( $removed[ $key ] );
		}
		$expires = self::expiry( $bookings, $now, $terminal['auto_end_hours'] );
		if ( ! AudienceTerminalWriter::set_bookings( $id, $bookings, $removed, $expires ) ) {
			return new \WP_Error( 'ffc_terminal_save', __( 'The terminal could not be saved. Try again.', 'ffcertificate' ), array( 'status' => 500 ) );
		}
		ActivityLog::log(
			'terminal_events_changed',
			ActivityLog::LEVEL_INFO,
			array(
				'terminal_id' => $id,
				'added'       => $added,
				'removed'     => $dropped,
			),
			$by
		);

		$terminal['targets']    = $bookings;
		$terminal['removed']    = $removed;
		$terminal['expires_at'] = $expires;
		return $terminal;
	}

	/**
	 * Make a terminal paired by event follow a GPS location instead (#2900),
	 * from its operator menu, without ending it.
	 *
	 * Its queue becomes what the location holds now, and from then on it
	 * follows the location as a terminal set up By place does. An event that
	 * leaves keeps the moment it left, so a reading taken offline before then
	 * still records.
	 *
	 * @param int    $id          Terminal id.
	 * @param string $location_id GPS location id.
	 * @param int    $by          The operator.
	 * @param int    $now         Unix time.
	 * @return TerminalRow|\WP_Error
	 */
	public static function follow_location( int $id, string $location_id, int $by, int $now ) {
		$terminal = AudienceTerminalReader::terminal( $id );
		if ( null === $terminal || null !== $terminal['revoked_at'] || $terminal['expires_at'] <= $now ) {
			return new \WP_Error( 'ffc_terminal_missing', __( 'There is no such terminal.', 'ffcertificate' ), array( 'status' => 404 ) );
		}
		if ( ! AudienceTerminalLocation::exists( $location_id ) ) {
			return new \WP_Error( 'ffc_terminal_location', __( 'There is no such location. Choose one of the locations of Settings → Geolocation.', 'ffcertificate' ), array( 'status' => 400 ) );
		}
		if ( $location_id === $terminal['location_id'] ) {
			return $terminal;
		}
		$items   = AudienceTerminalLocation::items( $location_id, $now, $terminal['targets'] );
		$added   = array_values( array_diff( $items, $terminal['targets'] ) );
		$dropped = array_values( array_diff( $terminal['targets'], $items ) );
		$removed = $terminal['removed'];
		foreach ( $dropped as $key ) {
			$removed[ $key ] = $now;
		}
		foreach ( $added as $key ) {
			unset( $removed[ $key ] );
		}
		$expires = AudienceTerminalLocation::expiry( $now, $terminal['paired_at'] );
		if ( ! AudienceTerminalWriter::set_location( $id, $location_id, $items, $removed, $expires ) ) {
			return new \WP_Error( 'ffc_terminal_save', __( 'The terminal could not be saved. Try again.', 'ffcertificate' ), array( 'status' => 500 ) );
		}
		// The next schedule request follows the location at once.
		delete_transient( 'ffc_terminal_follow_' . $id );
		ActivityLog::log(
			'terminal_events_changed',
			ActivityLog::LEVEL_INFO,
			array(
				'terminal_id' => $id,
				'location_id' => $location_id,
				'added'       => $added,
				'removed'     => $dropped,
			),
			$by
		);

		$terminal['location_id'] = $location_id;
		$terminal['targets']     = $items;
		$terminal['removed']     = $removed;
		$terminal['expires_at']  = $expires;
		return $terminal;
	}

	/**
	 * Whether a terminal held an event at a moment: it holds it now, or it
	 * left the queue after that moment (#2746).
	 *
	 * @param array      $terminal Terminal row.
	 * @param int|string $key      A {@see TerminalTargetKey}; a booking id is one.
	 * @param int        $at       Unix time.
	 * @phpstan-param TerminalRow $terminal
	 * @return bool
	 */
	public static function held_at( array $terminal, $key, int $at ): bool {
		$key = TerminalTargetKey::normalize( $key );
		if ( null === $key ) {
			return false;
		}
		return in_array( $key, $terminal['targets'], true )
			|| ( isset( $terminal['removed'][ $key ] ) && $at < $terminal['removed'][ $key ] );
	}

	/**
	 * The terminal a token belongs to, while it may still record attendance.
	 *
	 * Notes that it was heard from at most once a minute, or at once when the
	 * count of readings it holds unsent changed, so the Terminals screen
	 * (#2748) can say which terminal still has readings to send.
	 *
	 * A revoked terminal is let in only to send the queue it kept offline
	 * (#2802), and only while a reading taken before the revocation could
	 * still be recorded: an attestation's lifetime after it.
	 *
	 * @param string   $token        The token the terminal holds.
	 * @param int      $now          Unix time.
	 * @param int|null $queued       Readings the terminal says it holds unsent, or null when it did not say.
	 * @param bool     $to_send_queue Whether the request only sends the queue.
	 * @return TerminalRow|null
	 */
	public static function authenticate( string $token, int $now, ?int $queued = null, bool $to_send_queue = false ): ?array {
		$terminal = self::by_token( $token, $now, $to_send_queue );
		return null === $terminal ? null : self::seen( $terminal, $now, $queued );
	}

	/**
	 * The terminal a token names while it may still call: active, or ended
	 * and only sending its queue within an attestation's lifetime (#2802).
	 * Nothing is written.
	 *
	 * @param string $token         The token the terminal holds.
	 * @param int    $now           Unix time.
	 * @param bool   $to_send_queue Whether the request only sends the queue.
	 * @return TerminalRow|null
	 */
	public static function by_token( string $token, int $now, bool $to_send_queue = false ): ?array {
		$found = self::find_token( $token, $now, $to_send_queue );
		return null !== $found && 'current' === $found['slot'] ? $found['terminal'] : null;
	}

	/**
	 * Like {@see self::by_token()}, for any token the terminal holds or held
	 * (#3000): the one it calls with, the one the site offered next, or the
	 * one the last rotation replaced. The slot says which; what to do about
	 * it is {@see AudienceTerminalTokenRotation::settle()}'s, once the
	 * request's proof has passed.
	 *
	 * @param string $token         The token the request carries.
	 * @param int    $now           Unix time.
	 * @param bool   $to_send_queue Whether the request only sends the queue.
	 * @return array{terminal: TerminalRow, slot: string}|null
	 */
	public static function find_token( string $token, int $now, bool $to_send_queue = false ): ?array {
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/', $token ) ) {
			return null;
		}
		$found = AudienceTerminalReader::terminal_by_any_token_hash( self::token_hash( $token ) );
		if ( null === $found ) {
			return null;
		}
		$terminal = $found['terminal'];
		if ( null !== $terminal['revoked_at'] ) {
			// An ended terminal sends its queue only with the token it ended with.
			if ( ! $to_send_queue || 'current' !== $found['slot'] || $now - $terminal['revoked_at'] > AudiencePresenceAttestation::TTL ) {
				return null;
			}
		} elseif ( $terminal['expires_at'] <= $now ) {
			return null;
		}
		return $found;
	}

	/**
	 * Record that a terminal called: when, at most once a minute, and how
	 * many readings it says it holds unsent.
	 *
	 * @param array    $terminal The terminal.
	 * @param int      $now      Unix time.
	 * @param int|null $queued   Readings it holds unsent, or null when it did not say.
	 * @phpstan-param TerminalRow $terminal
	 * @return TerminalRow
	 */
	public static function seen( array $terminal, int $now, ?int $queued = null ): array {
		$queued  = null === $queued ? $terminal['queued'] : max( 0, $queued );
		$changed = $queued !== $terminal['queued'];
		if ( $changed || null === $terminal['last_seen_at'] || $now - $terminal['last_seen_at'] >= 60 ) {
			AudienceTerminalWriter::touch( $terminal['id'], $now, $queued );
			$terminal['last_seen_at'] = $now;
			$terminal['queued']       = $queued;
		}
		return $terminal;
	}

	/**
	 * End a terminal.
	 *
	 * @param int  $id    Terminal id.
	 * @param int  $by    Who ends it.
	 * @param bool $any   Whether they may end a terminal someone else paired.
	 * @param int  $now   Unix time.
	 * @return true|\WP_Error
	 */
	public static function revoke( int $id, int $by, bool $any, int $now ) {
		$terminal = AudienceTerminalReader::terminal( $id );
		if ( null === $terminal || ( ! $any && $terminal['paired_by'] !== $by ) ) {
			return new \WP_Error( 'ffc_terminal_missing', __( 'There is no such terminal.', 'ffcertificate' ), array( 'status' => 404 ) );
		}
		if ( ! AudienceTerminalWriter::revoke( $id, $by, $now ) ) {
			return new \WP_Error( 'ffc_terminal_ended', __( 'This terminal was already ended.', 'ffcertificate' ), array( 'status' => 409 ) );
		}
		ActivityLog::log(
			'terminal_revoked',
			ActivityLog::LEVEL_INFO,
			array(
				'terminal_id' => $id,
				'paired_by'   => $terminal['paired_by'],
			),
			$by
		);
		return true;
	}

	/**
	 * The keyed hash a code is stored under. Case, spaces, hyphens and the
	 * virtual prefix do not matter, so a code typed in any of those shapes
	 * finds its row.
	 *
	 * @param string $code The code.
	 * @return string
	 */
	public static function code_hash( string $code ): string {
		$clean = preg_replace( '/[^A-Z0-9]/', '', strtoupper( $code ) ) ?? '';
		if ( 13 === strlen( $clean ) && self::PREFIX === $clean[0] ) {
			$clean = substr( $clean, 1 );
		}
		return Encryption::keyed_hash( $clean, 'terminal_pairing' );
	}

	/**
	 * The hash a token is stored under. The token is 256 random bits, so a
	 * plain digest cannot be reversed by enumeration.
	 *
	 * @param string $token The token.
	 * @return string
	 */
	public static function token_hash( string $token ): string {
		return hash( 'sha256', $token );
	}

	/**
	 * When a terminal stops: the auto-end of the Check-in settings (two hours
	 * by default) after the last of its bookings ends.
	 *
	 * @param array    $bookings       Target keys ({@see TerminalTargetKey}).
	 * @param int      $now            Unix time.
	 * @param int|null $auto_end_hours Hours chosen when the terminal was paired (#2781); null for the Check-in settings.
	 * @phpstan-param list<int|string> $bookings
	 * @return int
	 */
	public static function expiry( array $bookings, int $now, ?int $auto_end_hours = null ): int {
		$last = $now;
		foreach ( $bookings as $key ) {
			$end = self::target_end( $key );
			if ( null !== $end && $end > $last ) {
				$last = $end;
			}
		}
		$hours = self::clean_auto_end( $auto_end_hours );
		return $last + ( null === $hours ? AudienceCheckinSettings::auto_end_seconds() : $hours * HOUR_IN_SECONDS );
	}

	/**
	 * The hours an operator chose for the terminal to end itself after its
	 * last event (#2781), within the Check-in settings' bounds.
	 *
	 * @param int|null $hours Hours, or null for the Check-in settings.
	 * @return int|null
	 */
	public static function clean_auto_end( ?int $hours ): ?int {
		if ( null === $hours || $hours < 1 ) {
			return null;
		}
		return min( $hours, AudienceCheckinSettings::AUTO_END_HOURS_MAX );
	}

	/**
	 * When an active booking ends for a terminal, in the site's time zone:
	 * its booked end, or the automatic close of its last day's check-in when
	 * that comes later (#3380), so a terminal holds the event while check-in
	 * is open.
	 *
	 * @param int $booking_id Booking.
	 * @return int|null Unix time, or null when there is no active booking.
	 */
	public static function booking_end( int $booking_id ): ?int {
		$booking = AudienceBookingReader::get_by_id( $booking_id );
		if ( null === $booking || 'active' !== ( $booking->status ?? '' ) ) {
			return null;
		}
		$day  = is_string( $booking->end_date ?? null ) && '' !== $booking->end_date ? $booking->end_date : (string) ( $booking->booking_date ?? '' );
		$time = (string) ( $booking->end_time ?? '23:59:59' );
		try {
			$end = ( new \DateTimeImmutable( $day . ' ' . $time, wp_timezone() ) )->getTimestamp();
		} catch ( \Exception $e ) {
			unset( $e );
			return null;
		}
		$days = AudienceAttendanceRule::counted_days( $booking );
		if ( array() === $days ) {
			return $end;
		}
		return max( $end, AudienceCheckinWindowWriter::auto_close_at( $booking, $days[ count( $days ) - 1 ] ) );
	}

	/**
	 * When a queued target ends, through the target its key names (#2890).
	 *
	 * @param int|string $key A {@see TerminalTargetKey}.
	 * @return int|null Unix time, or null when no target answers or it is inactive.
	 */
	public static function target_end( $key ): ?int {
		$found = AttendanceTargetRegistry::terminal( $key );
		return null === $found ? null : $found['target']->terminal_ends_at( $found['id'] );
	}

	/**
	 * The refusal a queue of events gives, or null when it may be held.
	 *
	 * @param array $bookings Target keys ({@see TerminalTargetKey}).
	 * @param int   $now      Unix time.
	 * @phpstan-param list<int|string> $bookings
	 * @return \WP_Error|null
	 */
	private static function queue_error( array $bookings, int $now ): ?\WP_Error {
		if ( array() === $bookings ) {
			return new \WP_Error( 'ffc_terminal_no_bookings', __( 'Choose at least one event for the terminal.', 'ffcertificate' ), array( 'status' => 400 ) );
		}
		if ( count( $bookings ) > self::MAX_BOOKINGS ) {
			/* translators: %d: maximum number of events */
			return new \WP_Error( 'ffc_terminal_too_many', sprintf( __( 'A terminal holds at most %d events.', 'ffcertificate' ), self::MAX_BOOKINGS ), array( 'status' => 400 ) );
		}
		foreach ( $bookings as $key ) {
			$found = AttendanceTargetRegistry::terminal( $key );
			$end   = null === $found ? null : $found['target']->terminal_ends_at( $found['id'] );
			if ( null === $found || null === $end || $end < $now || $end > $now + self::DAYS_AHEAD * DAY_IN_SECONDS + DAY_IN_SECONDS ) {
				/* translators: %d: number of days */
				return new \WP_Error( 'ffc_terminal_booking', sprintf( __( 'Every event must be active and end within the next %d days.', 'ffcertificate' ), self::DAYS_AHEAD ), array( 'status' => 400 ) );
			}
			$refusal = $found['target']->terminal_queue_error( $found['id'] );
			if ( null !== $refusal ) {
				return $refusal;
			}
		}
		return AudienceTerminalSchedule::collision_error( $bookings, $now );
	}

	/**
	 * The refusal a limit gives, or null when there is room.
	 *
	 * @param array $bookings Target keys ({@see TerminalTargetKey}).
	 * @param int   $now      Unix time.
	 * @phpstan-param list<int|string> $bookings
	 * @return \WP_Error|null
	 */
	private static function limit_error( array $bookings, int $now ): ?\WP_Error {
		return self::site_limit_error( $now ) ?? self::booking_limit_error( $bookings, $now );
	}

	/**
	 * The refusal the per-site limit gives, or null when there is room.
	 *
	 * @param int $now Unix time.
	 * @return \WP_Error|null
	 */
	private static function site_limit_error( int $now ): ?\WP_Error {
		$limits = self::limits();
		if ( count( AudienceTerminalReader::active_terminals( $now ) ) >= $limits['site'] ) {
			/* translators: %d: maximum number of terminals */
			return new \WP_Error( 'ffc_terminal_site_limit', sprintf( __( 'This site already has %d active terminals. End one before pairing another.', 'ffcertificate' ), $limits['site'] ), array( 'status' => 409 ) );
		}
		return null;
	}

	/**
	 * The refusal the per-event limit gives, or null when every event has room.
	 *
	 * @param array $bookings Target keys ({@see TerminalTargetKey}).
	 * @param int   $now      Unix time.
	 * @phpstan-param list<int|string> $bookings
	 * @return \WP_Error|null
	 */
	private static function booking_limit_error( array $bookings, int $now ): ?\WP_Error {
		$limit = self::limits()['booking'];
		foreach ( $bookings as $key ) {
			if ( AudienceTerminalReader::count_active_for_target( $key, $now ) >= $limit ) {
				/* translators: %d: maximum number of terminals */
				return new \WP_Error( 'ffc_terminal_booking_limit', sprintf( __( 'One of these events already has %d active terminals. End one before pairing another.', 'ffcertificate' ), $limit ), array( 'status' => 409 ) );
			}
		}
		return null;
	}

	/**
	 * Count a wrong code and answer it.
	 *
	 * @param string $device_hash Keyed hash of the device id.
	 * @param string $address     Keyed fingerprint of the address.
	 * @param int    $now         Unix time.
	 * @return \WP_Error
	 */
	private static function wrong_code( string $device_hash, string $address, int $now ): \WP_Error {
		$result = AudienceTerminalLockout::fail( $device_hash, $address, $now );
		ActivityLog::log(
			$result['wait'] > 0 ? 'terminal_pairing_locked' : 'terminal_pairing_refused',
			ActivityLog::LEVEL_WARNING,
			array(
				'device' => substr( $device_hash, 0, 16 ),
				'fails'  => $result['fails'],
				'wait'   => $result['wait'],
			)
		);
		if ( $result['wait'] > 0 ) {
			return self::locked( $result['wait'] );
		}
		return new \WP_Error( 'ffc_terminal_code_wrong', __( 'This pairing code is wrong, used or expired. Generate a new one and try again.', 'ffcertificate' ), array( 'status' => 403 ) );
	}

	/**
	 * The refusal a lock gives. It names the wait, never the code typed.
	 *
	 * @param int $wait Seconds left.
	 * @return \WP_Error
	 */
	private static function locked( int $wait ): \WP_Error {
		return new \WP_Error(
			'ffc_terminal_locked',
			/* translators: %d: minutes */
			sprintf( _n( 'Too many wrong codes. Try again in %d minute.', 'Too many wrong codes. Try again in %d minutes.', (int) ceil( $wait / 60 ), 'ffcertificate' ), (int) ceil( $wait / 60 ) ),
			array(
				'status'      => 429,
				'retry_after' => $wait,
			)
		);
	}

	/**
	 * A device id as the terminal may send it.
	 *
	 * @param string $device_id Raw id.
	 * @return string The id, or '' when it is not one.
	 */
	private static function clean_device( string $device_id ): string {
		return 1 === preg_match( '/^[A-Za-z0-9_-]{16,64}$/', $device_id ) ? $device_id : '';
	}

	/**
	 * A terminal label: plain text, at most 100 characters.
	 *
	 * @param string $label Raw label.
	 * @return string
	 */
	private static function clean_label( string $label ): string {
		return mb_substr( trim( sanitize_text_field( $label ) ), 0, 100 );
	}
}
