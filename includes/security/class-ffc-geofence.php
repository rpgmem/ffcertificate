<?php
/**
 * Geofence
 *
 * Main geofence validation class.
 * Handles date/time and geolocation restrictions for forms.
 *
 * @package FreeFormCertificate
 * @version 3.3.0 - Added strict types and type hints
 * @version 3.2.0 - Migrated to namespace
 * @since   3.0.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Geofence validation for date/time and geolocation restrictions.
 *
 * @since 3.0.0
 */
class Geofence {

	/**
	 * When an operator opened the form early (Unix timestamp, #2341).
	 * It applies to the day it was pressed on only; see {@see self::with_early_open()}.
	 */
	public const EARLY_OPEN_META = '_ffc_csv_public_start_opened_at';

	/**
	 * Resolve a per-phase `datetime_hide_mode_*` value from a geofence config
	 * array, falling back to the legacy single `datetime_hide_mode` when the
	 * new phase key is absent (forms saved before #159 S1 only have the legacy
	 * key). Returns `'message'` if neither is present.
	 *
	 * @param array<string, mixed> $config Geofence config (`_ffc_geofence_config` meta).
	 * @param string               $phase  One of `before`, `during`, `after`.
	 * @return string One of `message`, `title_message`, `hide`.
	 */
	public static function resolve_hide_mode( array $config, string $phase ): string {
		$key  = 'datetime_hide_mode_' . $phase;
		$mode = $config[ $key ] ?? $config['datetime_hide_mode'] ?? 'message';
		return is_string( $mode ) && '' !== $mode ? $mode : 'message';
	}

	/**
	 * Analyze the date/time order in a geofence config. Returns a map of the
	 * offending field name to a human-readable error message. The map is empty
	 * when the order is valid (or when ranges are missing entirely — partial
	 * configs are not in scope for order checks).
	 *
	 * Rules (additive — see #159 S2):
	 *  - `date_end < date_start` → both date inputs invalid (any time_mode).
	 *  - `time_mode='span'`: composed `date_end+time_end ≤ date_start+time_start`
	 *    → both time inputs invalid.
	 *  - `time_mode='daily'` with both times set: `time_end ≤ time_start`
	 *    → both time inputs invalid (overnight recurring slots are not
	 *    supported by the runtime — use `time_mode='span'` with `date_end` set
	 *    to the next day for a single overnight event).
	 *
	 * The same map is consumed in two places: the save handler turns
	 * `array_values()` into the existing `ffc_geofence_error_*` transient, and
	 * the metabox renderer turns `array_keys()` into the invalid state of the
	 * field-message standard on the affected inputs (#1844).
	 *
	 * @param array<string, mixed> $config Geofence config (cleaned or persisted).
	 * @return array<string, string> Field name → error message. Empty if valid.
	 */
	public static function analyze_datetime_order( array $config ): array {
		$errors = array();

		$date_start = isset( $config['date_start'] ) ? (string) $config['date_start'] : '';
		$date_end   = isset( $config['date_end'] ) ? (string) $config['date_end'] : '';
		$time_start = isset( $config['time_start'] ) ? (string) $config['time_start'] : '';
		$time_end   = isset( $config['time_end'] ) ? (string) $config['time_end'] : '';
		$time_mode  = isset( $config['time_mode'] ) ? (string) $config['time_mode'] : 'daily';

		// Resolve the "both fields filled" predicates once and reuse them
		// across the date-order / span / daily checks below. Re-spelling the
		// individual `'' !== $date_start && '' !== $date_end` emptiness tests
		// inline in each branch lets static analysis spuriously correlate the
		// two variables across the early-return boundary; a single boolean
		// keeps the runtime guard intact without that side effect.
		$has_dates = '' !== $date_start && '' !== $date_end;
		$has_times = '' !== $time_start && '' !== $time_end;

		// Event Schedule (Reference) — `class_time_*` drives the
		// `{{schedule}}` placeholder and behaves like a single-day daily
		// range, so end must come after start when both are filled.
		// Evaluated FIRST so it always runs: the early returns below for
		// the date-order / span-mode short-circuits operate on different
		// inputs and would otherwise prevent the class_time check from
		// firing in span mode (the scenario the live editor exposed —
		// the operator inverts Event Schedule alongside a valid Date/Time
		// Restrictions span and only the latter gets red borders).
		$class_time_start = isset( $config['class_time_start'] ) ? (string) $config['class_time_start'] : '';
		$class_time_end   = isset( $config['class_time_end'] ) ? (string) $config['class_time_end'] : '';
		if ( '' !== $class_time_start && '' !== $class_time_end && $class_time_end <= $class_time_start ) {
			$msg                        = __( 'Event Schedule end time must be later than the start time.', 'ffcertificate' );
			$errors['class_time_start'] = $msg;
			$errors['class_time_end']   = $msg;
		}

		// Date order — applies in any time_mode. With "multiple days" on, the
		// end date must be strictly AFTER the start (at least the next day). A
		// single-day form mirrors date_end = date_start, so equal dates are only
		// rejected when multi_day is on.
		$multi_day = isset( $config['multi_day'] ) && '1' === (string) $config['multi_day'];
		if ( $has_dates
			&& ( $multi_day ? $date_end <= $date_start : $date_end < $date_start ) ) {
			$msg                  = $multi_day
				? __( 'For a multi-day event, the end date must be at least one day after the start date.', 'ffcertificate' )
				: __( 'End date is earlier than the start date.', 'ffcertificate' );
			$errors['date_start'] = $msg;
			$errors['date_end']   = $msg;
			// Return early — composed-datetime / daily-time checks below would
			// just stack a redundant error on the same pair of inputs.
			return $errors;
		}

		// Span mode — composed datetime must move forward in time.
		if ( 'span' === $time_mode && $has_dates && $has_times ) {
			$start = $date_start . ' ' . $time_start;
			$end   = $date_end . ' ' . $time_end;
			if ( $end <= $start ) {
				$msg                  = __( 'In span mode, the end datetime must be after the start datetime.', 'ffcertificate' );
				$errors['time_start'] = $msg;
				$errors['time_end']   = $msg;
			}
			return $errors;
		}

		// Daily mode — within a single day, end time must be after start time.
		// Recurring overnight slots (e.g. 22:00–06:00) are not supported by the
		// runtime; for a single overnight event use span mode with date_end on
		// the next day.
		if ( 'daily' === $time_mode && $has_times && $time_end <= $time_start ) {
			$msg                  = __( 'End time must be later than start time. For an overnight single event, switch the Time Mode to "Span" and set the end date to the next day.', 'ffcertificate' );
			$errors['time_start'] = $msg;
			$errors['time_end']   = $msg;
		}

		return $errors;
	}

	/**
	 * Run the date/time and geolocation checks against a geofence config.
	 *
	 * The config is the shape {@see normalize_config()} returns; the caller
	 * resolves where it comes from (a form's meta, a shortcode's attributes).
	 * The context only labels the denied-access log entry, so a denial can be
	 * traced back to what was being protected.
	 *
	 * @param array<string, mixed> $config  Normalized geofence config.
	 * @param array<string, mixed> $options Validation options: check_datetime, check_geo, user_location.
	 * @param array<string, mixed> $context What is protected, for the log (e.g. `form_id`).
	 * @return array{allowed: bool, reason?: string, message?: string}
	 */
	public static function check_access( array $config, array $options = array(), array $context = array() ): array {
		$defaults = array(
			'check_datetime' => true,
			'check_geo'      => false, // GPS validation is frontend-only by default.
			'user_location'  => null, // For manual location override (testing).
		);

		$options = wp_parse_args( $options, $defaults );

		// Check admin bypass settings (require manage_options capability).
		$bypass_datetime = self::should_bypass_datetime();
		$bypass_geo      = self::should_bypass_geo();

		// PRIORITY 1: Date/Time Validation (skip if admin bypass enabled).
		if ( $options['check_datetime'] && ! empty( $config['datetime_enabled'] ) && ! $bypass_datetime ) {
			$datetime_check = self::validate_datetime( $config );

			if ( ! $datetime_check['valid'] ) {
				self::log_access_denied( $context, 'datetime_invalid', $datetime_check );

				return array(
					'allowed' => false,
					'reason'  => 'datetime_invalid',
					'message' => $datetime_check['message'],
				);
			}
		}

		// PRIORITY 2: Geolocation Validation (skip if admin bypass enabled).
		if ( $options['check_geo'] && ! empty( $config['geo_enabled'] ) && ! $bypass_geo ) {
			$geo_check = self::validate_geolocation( $config, $options['user_location'] );

			if ( ! $geo_check['valid'] ) {
				self::log_access_denied( $context, 'geolocation_invalid', $geo_check );

				return array(
					'allowed' => false,
					'reason'  => 'geolocation_invalid',
					'message' => $geo_check['message'],
				);
			}
		}

		// All checks passed.
		return array(
			'allowed' => true,
			'reason'  => 'validated',
			'message' => '',
		);
	}

	/**
	 * The geofence check of a submission (#2040): the date window, then the
	 * GPS reading the browser sent and the IP, combined the way the form
	 * asks ("GPS or IP", or "GPS and IP").
	 *
	 * The GPS half used to be the browser's alone, so a forged request or a
	 * script turned off passed a GPS-only form, and the IP half was checked
	 * on its own whatever the form's logic said, so "GPS or IP" behaved as
	 * "GPS and IP". The browser still runs its check first, to say so before
	 * the visitor fills the form.
	 *
	 * @param int                  $form_id   Form ID.
	 * @param array<string, mixed> $gps_input What the browser sent, from {@see GpsReading::from_request()}.
	 * @param array<int, string>   $place     Saved locations the submission must be read inside, taking the place of the form's own location rule ({@see self::with_place()}); none for the form's rule.
	 * @return array{allowed: bool, reason: string, message: string}
	 */
	public static function check_submission( int $form_id, array $gps_input, array $place = array() ): array {
		$config = self::with_place( self::get_form_config( $form_id ), $place );
		if ( empty( $config ) ) {
			return array(
				'allowed' => true,
				'reason'  => 'no_restrictions',
				'message' => '',
			);
		}

		$context  = array( 'form_id' => $form_id );
		$datetime = self::check_access( $config, array( 'check_geo' => false ), $context );
		if ( ! $datetime['allowed'] ) {
			return array(
				'allowed' => false,
				'reason'  => (string) ( $datetime['reason'] ?? '' ),
				'message' => (string) ( $datetime['message'] ?? '' ),
			);
		}

		$use_gps = $config['geo_enabled'] && $config['geo_gps_enabled'];
		$use_ip  = $config['geo_enabled'] && $config['geo_ip_enabled'];
		if ( ( ! $use_gps && ! $use_ip ) || self::should_bypass_geo() ) {
			return array(
				'allowed' => true,
				'reason'  => 'validated',
				'message' => '',
			);
		}

		if ( empty( self::gps_areas( $config ) ) ) {
			self::log_access_denied( $context, 'no_areas_defined' );

			return array(
				'allowed' => false,
				'reason'  => 'no_areas_defined',
				'message' => self::no_area_message(),
			);
		}

		$gps = $use_gps
			? GpsReading::decide(
				self::gps_areas( $config ),
				array(
					'reading' => $gps_input['reading'] ?? null,
					'status'  => (string) ( $gps_input['status'] ?? '' ),
				),
				$config['geo_gps_strict'] ? array() : self::gps_fallback_cases(),
				\FreeFormCertificate\Core\GeolocationSettingsReader::gps_cache_ttl(),
				\FreeFormCertificate\Core\GeolocationSettingsReader::gps_accuracy_tolerance()
			)
			: null;
		$ip  = $use_ip ? self::validate_geolocation( $config ) : null;

		if ( null !== $gps && null !== $ip ) {
			$passed = 'and' === ( $config['geo_gps_ip_logic'] ?? 'or' )
				? $gps['pass'] && ! empty( $ip['valid'] )
				: $gps['pass'] || ! empty( $ip['valid'] );
		} else {
			$passed = null !== $gps ? $gps['pass'] : ! empty( $ip['valid'] );
		}

		if ( $passed ) {
			return array(
				'allowed' => true,
				'reason'  => 'validated',
				'message' => '',
			);
		}

		// The reason names the GPS verdict when GPS failed, so the log tells
		// an outside reading from an imprecise or missing one.
		if ( null !== $gps && ! $gps['pass'] ) {
			$reason  = $gps['reason'];
			$message = GpsReading::REASON_OUTSIDE === $reason
				? self::message_or_default( $config, 'msg_geo_blocked', __( 'This form is not available in your location.', 'ffcertificate' ) )
				: self::message_or_default( $config, 'msg_geo_error', __( 'Unable to determine your location.', 'ffcertificate' ) );
		} else {
			$reason  = 'geolocation_invalid';
			$message = (string) ( $ip['message'] ?? '' );
		}

		self::log_access_denied( $context, $reason );

		return array(
			'allowed' => false,
			'reason'  => $reason,
			'message' => $message,
		);
	}

	/**
	 * What a visitor reads when a form's location restriction has no area.
	 *
	 * @return string
	 */
	private static function no_area_message(): string {
		return __( 'This form cannot be used right now: its location restriction has no valid area. Please let the site\'s administrator know.', 'ffcertificate' );
	}

	/**
	 * A form's GPS areas, from its registered locations or its own text.
	 *
	 * @param array<string, mixed> $config Normalized geofence config.
	 * @return array<int, array{lat: float, lng: float, radius: float}>
	 */
	public static function gps_areas( array $config ): array {
		return self::parse_areas( self::resolve_areas_text( $config, 'geo_area_source', 'geo_area_location_ids', 'geo_areas' ) );
	}

	/**
	 * Return the operator-configured block message, or a phase-specific
	 * default when it's missing OR empty.
	 *
	 * The `??` null-coalescing operator only substitutes for `null`, not
	 * for an empty string — so `$config['msg_geo_blocked'] ?? $default`
	 * returned `''` whenever the operator cleared the "Blocked Message"
	 * field (a saved empty string, not an absent key). An empty message
	 * propagated to the AJAX response, where the frontend's
	 * `err.fromServer = !!serverMsg` check (ffc-core.js) treated the
	 * blank as "no server message" and fell back to a generic
	 * "Connection error" — making a legitimate date/time block look like
	 * a silent failure to the visitor. `empty()` catches both the null
	 * and the '' cases so the phase-specific default always wins.
	 *
	 * @param array<string, mixed> $config  Geofence config.
	 * @param string               $key     Message key (msg_geo_*).
	 * @param string               $default Phase-specific fallback copy.
	 * @return string Non-empty message.
	 */
	private static function message_or_default( array $config, string $key, string $default ): string {
		return empty( $config[ $key ] ) ? $default : (string) $config[ $key ];
	}

	/**
	 * Validate date/time restrictions
	 *
	 * @param array<string, mixed> $config Form geofence configuration.
	 * @return array<string, mixed>
	 */
	public static function validate_datetime( array $config ): array {
		$now          = time();
		$current_date = wp_date( 'Y-m-d', $now );
		$current_time = wp_date( 'H:i', $now );
		$time_mode    = $config['time_mode'] ?? 'daily';

		// Determine if time validation is needed.
		$has_time_range  = ! empty( $config['time_start'] ) && ! empty( $config['time_end'] );
		$has_date_range  = ! empty( $config['date_start'] ) && ! empty( $config['date_end'] );
		$different_dates = $has_date_range && $config['date_start'] !== $config['date_end'];

		// MODE 1: Time spans across dates (start datetime → end datetime).
		if ( 'span' === $time_mode && $has_date_range && $has_time_range && $different_dates ) {
			$tz             = wp_timezone();
			$start_datetime = ( new \DateTimeImmutable( $config['date_start'] . ' ' . $config['time_start'], $tz ) )->getTimestamp();
			$end_datetime   = ( new \DateTimeImmutable( $config['date_end'] . ' ' . $config['time_end'], $tz ) )->getTimestamp();

			if ( $now < $start_datetime ) {
				return array(
					'valid'   => false,
					'message' => GeofenceWindowMessages::message( $config, 'before' ),
					'details' => array(
						'reason' => 'before_start_datetime',
						'mode'   => 'span',
						'now'    => $now,
						'start'  => $start_datetime,
					),
				);
			}

			if ( $now > $end_datetime ) {
				return array(
					'valid'   => false,
					'message' => GeofenceWindowMessages::message( $config, 'after' ),
					'details' => array(
						'reason' => 'after_end_datetime',
						'mode'   => 'span',
						'now'    => $now,
						'end'    => $end_datetime,
					),
				);
			}

			// Within the datetime span - allow access.
			return array(
				'valid'   => true,
				'message' => '',
				'details' => array(),
			);
		}

		// MODE 2: Daily time range (default behavior)
		// Check date range first.
		if ( ! empty( $config['date_start'] ) && $current_date < $config['date_start'] ) {
			return array(
				'valid'   => false,
				'message' => GeofenceWindowMessages::message( $config, 'before' ),
				'details' => array(
					'reason'       => 'before_start_date',
					'current_date' => $current_date,
					'start_date'   => $config['date_start'],
				),
			);
		}

		if ( ! empty( $config['date_end'] ) && $current_date > $config['date_end'] ) {
			return array(
				'valid'   => false,
				'message' => GeofenceWindowMessages::message( $config, 'after' ),
				'details' => array(
					'reason'       => 'after_end_date',
					'current_date' => $current_date,
					'end_date'     => $config['date_end'],
				),
			);
		}

		// Then check daily time range (if within date range).
		if ( $has_time_range ) {
			// Default to 00:00 - 23:59 if empty.
			$time_start = ! empty( $config['time_start'] ) ? $config['time_start'] : '00:00';
			$time_end   = ! empty( $config['time_end'] ) ? $config['time_end'] : '23:59';

			if ( $current_time < $time_start || $current_time > $time_end ) {
				return array(
					'valid'   => false,
					'message' => GeofenceWindowMessages::message( $config, 'during' ),
					'details' => array(
						'reason'       => 'outside_time_range',
						'mode'         => 'daily',
						'current_time' => $current_time,
						'time_start'   => $time_start,
						'time_end'     => $time_end,
					),
				);
			}
		}

		return array(
			'valid'   => true,
			'message' => '',
			'details' => array(),
		);
	}

	/**
	 * Validate geolocation restrictions (IP-based backend validation)
	 *
	 * @param array<string, mixed>      $config Form geofence configuration.
	 * @param array<string, mixed>|null $user_location Manual location override.
	 * @return array<string, mixed>
	 */
	public static function validate_geolocation( array $config, ?array $user_location = null ): array {
		// Parse areas.
		$areas = self::parse_areas( self::resolve_areas_text( $config, 'geo_area_source', 'geo_area_location_ids', 'geo_areas' ) );

		// The location restriction is on and names no valid area: refuse
		// (#2339). Passing it meant a deleted location or a mistyped area
		// silently lifted the restriction the operator asked for.
		if ( empty( $areas ) ) {
			return array(
				'valid'   => false,
				'message' => self::no_area_message(),
				'details' => array( 'reason' => 'no_areas_defined' ),
			);
		}

		// Get user location (IP-based or provided).
		if ( null === $user_location && ! empty( $config['geo_ip_enabled'] ) ) {
			$user_location = \FreeFormCertificate\Integrations\IpGeolocation::get_location();

			if ( is_wp_error( $user_location ) ) {
				// IP API failed - apply fallback.
				return self::handle_ip_fallback( $config, $user_location );
			}
		}

		if ( empty( $user_location ) || empty( $user_location['latitude'] ) || empty( $user_location['longitude'] ) ) {
			return array(
				'valid'   => false,
				'message' => self::message_or_default( $config, 'msg_geo_error', __( 'Unable to determine your location.', 'ffcertificate' ) ),
				'details' => array( 'reason' => 'location_unavailable' ),
			);
		}

		// Determine areas to check (IP areas or GPS areas).
		$check_areas = $areas; // Default: same areas.

		if ( ! empty( $config['geo_ip_enabled'] ) && ! empty( $config['geo_ip_areas_permissive'] ) ) {
			// Use more permissive IP-specific areas if configured.
			$ip_areas = self::parse_areas( self::resolve_areas_text( $config, 'geo_ip_area_source', 'geo_ip_area_location_ids', 'geo_ip_areas' ) );
			if ( ! empty( $ip_areas ) ) {
				$check_areas = $ip_areas;
			}
		}

		// Check if within allowed areas.
		$within = \FreeFormCertificate\Integrations\IpGeolocation::is_within_areas( $user_location, $check_areas, 'or' ); // Always OR logic for multiple areas.

		if ( ! $within ) {
			return array(
				'valid'   => false,
				'message' => self::message_or_default( $config, 'msg_geo_blocked', __( 'This form is not available in your location.', 'ffcertificate' ) ),
				// The position stays out of the result: the denial is logged
				// from it (#2040).
				'details' => array(
					'reason'      => 'outside_allowed_areas',
					'areas_count' => count( $check_areas ),
				),
			);
		}

		return array(
			'valid'   => true,
			'message' => '',
			'details' => array( 'reason' => 'inside_allowed_areas' ),
		);
	}

	/**
	 * Handle IP geolocation fallback when API fails
	 *
	 * @param array<string, mixed> $config Form configuration.
	 * @param \WP_Error            $error Error from IP API.
	 * @return array<string, mixed>
	 */
	private static function handle_ip_fallback( array $config, $error ): array {
		$fallback = \FreeFormCertificate\Core\GeolocationSettingsReader::api_fallback();

		// Use centralized debug system.
		if ( class_exists( '\FreeFormCertificate\Core\Debug' ) ) {
			\FreeFormCertificate\Core\Debug::log_geofence(
				'IP API failed, applying fallback',
				array(
					'error'    => $error->get_error_message(),
					'fallback' => $fallback,
				)
			);
		}

		switch ( $fallback ) {
			case 'allow':
				return array(
					'valid'   => true,
					'message' => '',
					'details' => array(
						'reason' => 'ip_fallback_allow',
						'error'  => $error->get_error_message(),
					),
				);

			case 'block':
				return array(
					'valid'   => false,
					'message' => self::message_or_default( $config, 'msg_geo_error', __( 'Location verification failed.', 'ffcertificate' ) ),
					'details' => array(
						'reason' => 'ip_fallback_block',
						'error'  => $error->get_error_message(),
					),
				);

			case 'gps_only':
			default:
				// GPS validation happens on frontend, so we can't validate here.
				return array(
					'valid'   => true, // Allow through, GPS will validate on frontend.
					'message' => '',
					'details' => array(
						'reason' => 'ip_fallback_gps',
						'note'   => 'GPS validation on frontend',
					),
				);
		}
	}

	/**
	 * Compute the absolute end timestamp for a form based on its geofence config.
	 *
	 * Uses `_ffc_geofence_config['date_end']` combined with `time_end` when present
	 * (respecting `wp_timezone()`). Returns null when no `date_end` is configured,
	 * signalling that the caller cannot make an "is expired" decision.
	 *
	 * Unlike `validate_datetime()`, this helper ignores the `datetime_enabled` flag
	 * — it is intended for features (like public CSV download) that need to know
	 * when a form's collection window ends regardless of whether geofence is active.
	 *
	 * @param int $form_id Form post ID.
	 * @return int|null Unix timestamp of the end moment, or null if `date_end` is missing.
	 */
	public static function get_form_end_timestamp( int $form_id ): ?int {
		$config = get_post_meta( $form_id, '_ffc_geofence_config', true );
		if ( empty( $config ) || ! is_array( $config ) ) {
			return null;
		}

		$date_end = isset( $config['date_end'] ) ? trim( (string) $config['date_end'] ) : '';
		if ( '' === $date_end ) {
			return null;
		}

		$time_end = isset( $config['time_end'] ) ? trim( (string) $config['time_end'] ) : '';
		if ( '' === $time_end ) {
			$time_end = '23:59:59';
		}

		try {
			$dt = new \DateTimeImmutable( $date_end . ' ' . $time_end, wp_timezone() );
		} catch ( \Exception $e ) {
			return null;
		}

		return $dt->getTimestamp();
	}

	/**
	 * Return the absolute start timestamp for a form, regardless of geofence state.
	 *
	 * Mirrors {@see get_form_end_timestamp()} but for the start boundary.
	 *
	 * @param int $form_id Form post ID.
	 * @return int|null Unix timestamp of the start moment, or null if `date_start` is missing.
	 */
	public static function get_form_start_timestamp( int $form_id ): ?int {
		$config = get_post_meta( $form_id, '_ffc_geofence_config', true );
		if ( empty( $config ) || ! is_array( $config ) ) {
			return null;
		}
		$config = self::with_early_open( $form_id, $config );

		$date_start = isset( $config['date_start'] ) ? trim( (string) $config['date_start'] ) : '';
		if ( '' === $date_start ) {
			return null;
		}

		$time_start = isset( $config['time_start'] ) ? trim( (string) $config['time_start'] ) : '';
		if ( '' === $time_start ) {
			$time_start = '00:00:00';
		}

		try {
			$dt = new \DateTimeImmutable( $date_start . ' ' . $time_start, wp_timezone() );
		} catch ( \Exception $e ) {
			return null;
		}

		return $dt->getTimestamp();
	}

	/**
	 * Check whether a form has already ended.
	 *
	 * Returns true only when `get_form_end_timestamp()` returns a valid
	 * timestamp AND the current time is strictly after that timestamp.
	 *
	 * @param int $form_id Form post ID.
	 * @return bool
	 */
	public static function has_form_expired( int $form_id ): bool {
		$end = self::get_form_end_timestamp( $form_id );
		if ( null === $end ) {
			return false;
		}
		return time() > $end;
	}

	/**
	 * Check whether a form ended more than `$days` ago.
	 *
	 * Used by the obsolete shortcode cleanup feature to decide which forms
	 * qualify for sweeping embedded `[ffc_form]` shortcodes off published
	 * posts/pages.
	 *
	 * Returns false for forms that don't have a `date_end` configured or
	 * whose end timestamp is still in the future / within the grace window.
	 *
	 * @param int $form_id Form post ID.
	 * @param int $days    Grace window in days. Must be >= 0.
	 * @return bool
	 */
	public static function has_form_expired_by_days( int $form_id, int $days ): bool {
		$end = self::get_form_end_timestamp( $form_id );
		if ( null === $end ) {
			return false;
		}
		if ( $days < 0 ) {
			$days = 0;
		}
		$cutoff = time() - ( $days * DAY_IN_SECONDS );
		return $end < $cutoff;
	}

	/**
	 * A form's geofence config with an event's place in it (#3233).
	 *
	 * An on-site sign-up for a booking that names a place (the terminal's,
	 * the check-in window's or the environment's) is read against it, as
	 * the projected QR check-in is: GPS only, every failure blocking. They take the place of the form's own
	 * location rule; its hours stay. No locations leaves the config as it
	 * was, a form with no config included.
	 *
	 * @param array<string, mixed>|null $config       The form's config, from {@see self::get_form_config()}.
	 * @param array<int, string>        $location_ids Saved geofence locations.
	 * @return array<string, mixed>|null
	 */
	public static function with_place( ?array $config, array $location_ids ): ?array {
		if ( array() === $location_ids ) {
			return $config;
		}
		return self::normalize_config(
			array_merge(
				$config ?? array(),
				array(
					'geo_enabled'           => true,
					'geo_gps_enabled'       => true,
					'geo_ip_enabled'        => false,
					'geo_gps_strict'        => true,
					'geo_area_source'       => 'locations',
					'geo_area_location_ids' => array_values( $location_ids ),
				)
			)
		);
	}

	/**
	 * Get form geofence configuration
	 *
	 * @param int $form_id Form ID.
	 * @return array<string, mixed>|null Configuration array or null if none
	 */
	public static function get_form_config( int $form_id ) {
		$config = get_post_meta( $form_id, '_ffc_geofence_config', true );

		if ( empty( $config ) || ! is_array( $config ) ) {
			return null;
		}

		return self::normalize_config( self::with_early_open( $form_id, $config ) );
	}

	/**
	 * A form's geofence config with today's early opening applied (#2341).
	 *
	 * An operator's "Start Form Now" is stored as the moment it was pressed
	 * ({@see self::EARLY_OPEN_META}), not written into `time_start`, so it
	 * moves only the day it was pressed on: on a multi-day daily form every
	 * later day still opens at its scheduled time. Every reader that decides
	 * or shows whether the form is open reads the config through here.
	 *
	 * @param int                  $form_id Form ID.
	 * @param array<string, mixed> $config  Stored geofence config.
	 * @return array<string, mixed>
	 */
	public static function with_early_open( int $form_id, array $config ): array {
		$opened = self::early_open_today( $form_id );
		if ( null === $opened ) {
			return $config;
		}
		$time = wp_date( 'H:i', $opened );
		if ( ! is_string( $time ) ) {
			return $config;
		}
		$scheduled = isset( $config['time_start'] ) && is_string( $config['time_start'] ) ? trim( $config['time_start'] ) : '';
		if ( '' === $scheduled || substr( $scheduled, 0, 5 ) > $time ) {
			$config['time_start'] = $time;
		}
		return $config;
	}

	/**
	 * When the form was opened early, if that was today in the site timezone.
	 *
	 * @param int $form_id Form ID.
	 * @return int|null Unix timestamp, or null when it was not opened early today.
	 */
	public static function early_open_today( int $form_id ): ?int {
		$raw = get_post_meta( $form_id, self::EARLY_OPEN_META, true );
		if ( ! is_numeric( $raw ) || (int) $raw <= 0 ) {
			return null;
		}
		$opened = (int) $raw;
		return wp_date( 'Y-m-d', $opened ) === wp_date( 'Y-m-d', time() ) ? $opened : null;
	}

	/**
	 * Type the switches of a raw geofence config as booleans.
	 *
	 * Every other key is left as stored. Whatever builds a config — the form
	 * metabox's saved meta, a shortcode's attributes — passes it through here
	 * before handing it to the checks.
	 *
	 * @param array<string, mixed> $config Raw geofence config.
	 * @return array<string, mixed> The same config with its switches typed.
	 */
	public static function normalize_config( array $config ): array {
		$config['datetime_enabled']        = ! empty( $config['datetime_enabled'] );
		$config['geo_enabled']             = ! empty( $config['geo_enabled'] );
		$config['geo_gps_enabled']         = ! empty( $config['geo_gps_enabled'] );
		$config['geo_ip_enabled']          = ! empty( $config['geo_ip_enabled'] );
		$config['geo_ip_areas_permissive'] = ! empty( $config['geo_ip_areas_permissive'] );
		$config['geo_gps_strict']          = ! empty( $config['geo_gps_strict'] );

		return $config;
	}

	/**
	 * Parse areas from textarea format
	 *
	 * Format: "lat, lng, radius" (one per line)
	 *
	 * @param string $areas_text Raw textarea content.
	 * @return array<int, array{lat: float, lng: float, radius: float}> Areas with 'lat', 'lng', 'radius'.
	 */
	public static function parse_areas( string $areas_text ): array {
		if ( empty( $areas_text ) ) {
			return array();
		}

		$lines = explode( "\n", $areas_text );
		$areas = array();

		foreach ( $lines as $line ) {
			$line = trim( $line );
			if ( empty( $line ) ) {
				continue;
			}

			$parts = array_map( 'trim', explode( ',', $line ) );

			if ( count( $parts ) !== 3 ) {
				continue; // Invalid format.
			}

			$lat    = floatval( $parts[0] );
			$lng    = floatval( $parts[1] );
			$radius = floatval( $parts[2] );

			// Validate coordinates.
			if ( $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 || $radius <= 0 ) {
				continue;
			}

			$areas[] = array(
				'lat'    => $lat,
				'lng'    => $lng,
				'radius' => $radius,
			);
		}

		return $areas;
	}

	/**
	 * Check if admin should bypass datetime restrictions
	 *
	 * @return bool True if current user is admin and bypass is enabled
	 */
	public static function should_bypass_datetime(): bool {
		if ( ! is_user_logged_in() || ! current_user_can( 'manage_options' ) ) {
			return false;
		}

		return \FreeFormCertificate\Core\GeolocationSettingsReader::admin_bypass_datetime();
	}

	/**
	 * Check if admin should bypass geolocation restrictions
	 *
	 * @return bool True if current user is admin and bypass is enabled
	 */
	public static function should_bypass_geo(): bool {
		if ( ! is_user_logged_in() || ! current_user_can( 'manage_options' ) ) {
			return false;
		}

		return \FreeFormCertificate\Core\GeolocationSettingsReader::admin_bypass_geo();
	}

	/**
	 * Get frontend configuration for form (JavaScript)
	 *
	 * @param int $form_id Form ID.
	 * @return array<string, mixed>|null Configuration for frontend or null if no restrictions
	 */
	public static function get_frontend_config( int $form_id ) {
		$config = self::get_form_config( $form_id );

		if ( empty( $config ) ) {
			return null;
		}

		return self::build_frontend_config( $config, array( 'formId' => $form_id ) );
	}

	/**
	 * Build the configuration the frontend geofence scripts read.
	 *
	 * The identity keys lead the array, so the script can tell what it is
	 * guarding: a form passes `formId`; other guarded content passes its own.
	 *
	 * @param array<string, mixed> $config   Normalized geofence config.
	 * @param array<string, mixed> $identity Keys naming what is guarded (e.g. `formId`).
	 * @return array<string, mixed> Configuration for the frontend.
	 */
	public static function build_frontend_config( array $config, array $identity = array() ): array {
		$config = self::normalize_config( $config );

		// Check admin bypass for each restriction type.
		$bypass_datetime = self::should_bypass_datetime();
		$bypass_geo      = self::should_bypass_geo();

		// If both restrictions are bypassed, return special config.
		if ( $bypass_datetime && $bypass_geo ) {
			return array_merge(
				$identity,
				array(
					'adminBypass' => true,
					'bypassInfo'  => array(
						'hasDatetime' => $config['datetime_enabled'],
						'hasGeo'      => $config['geo_enabled'],
					),
					'datetime'    => array( 'enabled' => false ),
					'geo'         => array( 'enabled' => false ),
					'global'      => array(
						'debug' => class_exists( '\FreeFormCertificate\Core\Debug' )
						&& \FreeFormCertificate\Core\Debug::is_enabled( \FreeFormCertificate\Core\Debug::AREA_GEOFENCE ),
					),
				)
			);
		}

		// Build frontend config.
		// Check if any bypass is active.
		$has_partial_bypass = $bypass_datetime || $bypass_geo;

		// Get global geolocation settings.
		$gps_cache_ttl = \FreeFormCertificate\Core\GeolocationSettingsReader::gps_cache_ttl();

		// A place an event names blocks every failure (#3233), as its
		// projected QR check-in does.
		$cases        = $config['geo_gps_strict'] ? array() : self::gps_fallback_cases();
		$gps_fallback = array(
			'permissionDenied'    => 'allow' === ( $cases['permission_denied'] ?? 'block' ),
			'noApi'               => 'allow' === ( $cases['no_api'] ?? 'block' ),
			'positionUnavailable' => 'allow' === ( $cases['position_unavailable'] ?? 'block' ),
			'timeout'             => 'allow' === ( $cases['timeout'] ?? 'block' ),
			'safetyTimer'         => 'allow' === ( $cases['safety_timer'] ?? 'block' ),
		);

		$frontend_config = array_merge(
			$identity,
			array(
				'adminBypass' => $has_partial_bypass,
				'bypassInfo'  => $has_partial_bypass ? array(
					'hasDatetime' => $bypass_datetime && $config['datetime_enabled'],
					'hasGeo'      => $bypass_geo && $config['geo_enabled'],
				) : null,
				'datetime'    => array(
					'enabled'        => ! $bypass_datetime && $config['datetime_enabled'],
					'dateStart'      => $config['date_start'] ?? '',
					'dateEnd'        => $config['date_end'] ?? '',
					'timeStart'      => $config['time_start'] ?? '',
					'timeEnd'        => $config['time_end'] ?? '',
					'timeMode'       => $config['time_mode'] ?? 'daily', // 'span' or 'daily'
					// One message per moment (#2241): before it opens, after
					// it closes, outside the daily hours.
					'messages'       => GeofenceWindowMessages::all( $config ),
					// Per-phase hide modes (#159). Each one falls back to the legacy
					// single `datetime_hide_mode` for forms saved before #159 S1.
					'hideModeBefore' => self::resolve_hide_mode( $config, 'before' ),
					'hideModeDuring' => self::resolve_hide_mode( $config, 'during' ),
					'hideModeAfter'  => self::resolve_hide_mode( $config, 'after' ),
				),
				'geo'         => array(
					'enabled'        => ! $bypass_geo && $config['geo_enabled'],
					'gpsEnabled'     => ! $bypass_geo && $config['geo_gps_enabled'],
					'ipEnabled'      => ! $bypass_geo && $config['geo_ip_enabled'],
					'areas'          => self::parse_areas( self::resolve_areas_text( $config, 'geo_area_source', 'geo_area_location_ids', 'geo_areas' ) ),
					'gpsIpLogic'     => $config['geo_gps_ip_logic'] ?? 'or', // 'and' or 'or'
					'messageBlocked' => $config['msg_geo_blocked'] ?? '',
					'messageError'   => $config['msg_geo_error'] ?? '',
					'hideMode'       => $config['geo_hide_mode'] ?? 'message', // 'hide' or 'message'
					'gpsFallback'    => $gps_fallback, // Per-case allow/block map — honoured by frontend on GPS failure.
					'cacheEnabled'   => true, // Always enable frontend cache.
					'cacheTtl'       => $gps_cache_ttl, // From global settings.
					'tolerance'      => \FreeFormCertificate\Core\GeolocationSettingsReader::gps_accuracy_tolerance(), // Error allowed, × an area's radius (#2070).
					'weakShare'      => \FreeFormCertificate\Core\GeolocationSettingsReader::gps_weak_share(), // Above it an accepted reading is called weak (#2072).
				),
				'global'      => array(
					'debug' => class_exists( '\FreeFormCertificate\Core\Debug' )
						&& \FreeFormCertificate\Core\Debug::is_enabled( \FreeFormCertificate\Core\Debug::AREA_GEOFENCE ),
				),
			)
		);

		return $frontend_config;
	}

	/**
	 * The "When GPS fails" policy: each failure case and whether it lets the
	 * visitor through. The browser applies it before the form shows and the
	 * server applies it to the submission (#2040), so both read it here.
	 *
	 * @return array<string, string> Case => allow|block.
	 */
	public static function gps_fallback_cases(): array {
		// Source of truth is `gps_fallback_cases` from the settings tab; if
		// it's missing (pre-fallback-presets installs that haven't re-saved
		// settings yet) fall back to the legacy single-string field. The
		// hybrid defaults below are kept inline (rather than calling
		// TabGeolocation::preset_to_cases) so this method has no
		// settings-tab dependency at unit-test time.
		$cases = \FreeFormCertificate\Core\GeolocationSettingsReader::get( 'gps_fallback_cases' );
		if ( ! is_array( $cases ) ) {
			$legacy = \FreeFormCertificate\Core\GeolocationSettingsReader::get( 'gps_fallback', '' );
			if ( 'block' === $legacy ) {
				$cases = array(
					'permission_denied'    => 'block',
					'no_api'               => 'block',
					'position_unavailable' => 'block',
					'timeout'              => 'block',
					'safety_timer'         => 'block',
				);
			} elseif ( 'allow' === $legacy ) {
				$cases = array(
					'permission_denied'    => 'allow',
					'no_api'               => 'allow',
					'position_unavailable' => 'allow',
					'timeout'              => 'allow',
					'safety_timer'         => 'allow',
				);
			} else {
				// Hybrid: user-driven failures allow, technical block.
				$cases = array(
					'permission_denied'    => 'allow',
					'no_api'               => 'allow',
					'position_unavailable' => 'block',
					'timeout'              => 'block',
					'safety_timer'         => 'block',
				);
			}
		}
		$policy = array();
		foreach ( GpsReading::CASES as $case ) {
			$policy[ $case ] = 'allow' === ( $cases[ $case ] ?? 'block' ) ? 'allow' : 'block';
		}
		return $policy;
	}

	/**
	 * Resolve area text from config, supporting both named locations and custom text.
	 *
	 * @param array<string, mixed> $config     Form geofence configuration.
	 * @param string               $source_key Config key for the source type.
	 * @param string               $ids_key    Config key for location IDs array.
	 * @param string               $text_key   Config key for raw text fallback.
	 * @return string Areas in "lat, lng, radius" format (one per line).
	 */
	private static function resolve_areas_text( array $config, string $source_key, string $ids_key, string $text_key ): string {
		$source = $config[ $source_key ] ?? 'custom';

		if ( 'locations' === $source && ! empty( $config[ $ids_key ] ) && is_array( $config[ $ids_key ] ) ) {
			return GeofenceLocationRegistry::resolve_to_areas_text( $config[ $ids_key ] );
		}

		return $config[ $text_key ] ?? '';
	}

	/**
	 * Log access denied event
	 *
	 * @param array<string, mixed> $context What was protected (e.g. `form_id`).
	 * @param string               $reason  Denial reason.
	 * @param array<string, mixed> $details Additional details.
	 */
	private static function log_access_denied( array $context, string $reason, array $details = array() ): void {
		if ( ! class_exists( '\FreeFormCertificate\Core\ActivityLog' ) ) {
			return;
		}

		\FreeFormCertificate\Core\ActivityLog::log_access_denied( $reason );

		// Use centralized debug system.
		if ( class_exists( '\FreeFormCertificate\Core\Debug' ) ) {
			\FreeFormCertificate\Core\Debug::log_geofence(
				'Access denied',
				array_merge(
					$context,
					array( 'reason' => $reason ),
					$details
				)
			);
		}
	}
}
