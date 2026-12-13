<?php
/**
 * Canonical date/time formatter for the plugin.
 *
 * Single point of truth for how date and time values are rendered
 * across admin lists, frontend pages, emails, REST responses and
 * PDFs. Reads from the plugin's own `ffc_settings` option (see
 * General → Date Format) instead of WordPress's `get_option('date_format')`
 * so a site can configure the plugin's behaviour independently of
 * the rest of WP.
 *
 * Schema in `ffc_settings`:
 *   - 'date_format'        — required, fed to wp_date()/date_i18n()
 *                            for the date portion. Empty string falls
 *                            back to the plugin default ('d/m/Y' since
 *                            #244; was 'F j, Y' pre-#244 — installs
 *                            that explicitly saved 'F j, Y' keep it).
 *   - 'time_format'        — required, default 'H:i'. 'custom' delegates
 *                            to 'time_format_custom' (#248).
 *   - 'time_format_custom' — only consulted when time_format === 'custom'.
 *   - 'date_format_custom' — only consulted when date_format === 'custom'.
 *   - 'date_format_pdf'    — optional override applied when callers pass
 *                            $context = 'pdf'. Empty inherits date_format.
 *                            When the value is the 'custom' sentinel,
 *                            `date_format_pdf_custom` is consulted instead
 *                            (#248, same idiom as date_format).
 *   - 'date_format_pdf_custom' — only consulted when date_format_pdf === 'custom'.
 *   - 'time_format_pdf'    — same idea for time. 'custom' delegates to
 *                            'time_format_pdf_custom'.
 *   - 'time_format_pdf_custom' — only consulted when time_format_pdf === 'custom'.
 *
 * The plugin previously had no helper — every call site reached for
 * `get_option('date_format')` (WP-wide) or hardcoded a format string,
 * so the `ffc_settings['date_format']` setting was effectively
 * decorative (only the Settings page preview consumed it). #244
 * threads this helper through the user-visible call sites.
 *
 * @package FreeFormCertificate\Core
 * @since   6.6.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Canonical date/time formatter.
 */
final class DateFormatter {

	/**
	 * Default date format applied when the option is unset or empty.
	 * Aligned with the typical Brazilian locale; admins who saved a
	 * different value via Settings → General keep their choice.
	 */
	public const DEFAULT_DATE_FORMAT = 'd/m/Y';

	/**
	 * Default time format applied when the option is unset or empty.
	 */
	public const DEFAULT_TIME_FORMAT = 'H:i';

	/**
	 * Format a date.
	 *
	 * @param int|string|null           $timestamp_or_string Unix timestamp,
	 *                                                       date string, or
	 *                                                       null. Strings are
	 *                                                       parsed via
	 *                                                       strtotime(). Null
	 *                                                       / unparseable
	 *                                                       values return ''.
	 * @param string                    $context             'default' or 'pdf'
	 *                                                       ('pdf' reads the
	 *                                                       per-context
	 *                                                       override and
	 *                                                       falls back to the
	 *                                                       default format
	 *                                                       if empty).
	 * @param \DateTimeZone|string|null $tz             Optional timezone
	 *                                                  override; defaults
	 *                                                  to the site
	 *                                                  timezone.
	 * @return string Formatted date, or '' on unparseable input.
	 */
	public static function format_date( $timestamp_or_string, string $context = 'default', $tz = null ): string {
		$ts = self::resolve_timestamp( $timestamp_or_string );
		if ( null === $ts ) {
			return '';
		}
		// `wp_date()` may return false on invalid timezone; coerce defensively.
		$formatted = \wp_date( self::resolve_date_format( $context ), $ts, self::resolve_timezone( $tz ) );
		return false === $formatted ? '' : $formatted;
	}

	/**
	 * Format a time.
	 *
	 * Same parameter contract as {@see format_date()}.
	 *
	 * @param int|string|null           $timestamp_or_string Source value.
	 * @param string                    $context             'default' or 'pdf'.
	 * @param \DateTimeZone|string|null $tz             Optional timezone.
	 * @return string Formatted time, or '' on unparseable input.
	 */
	public static function format_time( $timestamp_or_string, string $context = 'default', $tz = null ): string {
		$ts = self::resolve_timestamp( $timestamp_or_string );
		if ( null === $ts ) {
			return '';
		}
		$formatted = \wp_date( self::resolve_time_format( $context ), $ts, self::resolve_timezone( $tz ) );
		return false === $formatted ? '' : $formatted;
	}

	/**
	 * Format a combined date + time.
	 *
	 * @param int|string|null           $timestamp_or_string Source value.
	 * @param string                    $context             'default' or 'pdf'.
	 * @param string                    $separator           Glue between date
	 *                                                       and time, default
	 *                                                       one space.
	 * @param \DateTimeZone|string|null $tz             Optional timezone.
	 * @return string `<date><separator><time>`, or '' on unparseable input.
	 */
	public static function format_datetime( $timestamp_or_string, string $context = 'default', string $separator = ' ', $tz = null ): string {
		$ts = self::resolve_timestamp( $timestamp_or_string );
		if ( null === $ts ) {
			return '';
		}
		$resolved_tz = self::resolve_timezone( $tz );
		$date        = \wp_date( self::resolve_date_format( $context ), $ts, $resolved_tz );
		$time        = \wp_date( self::resolve_time_format( $context ), $ts, $resolved_tz );
		if ( false === $date || false === $time ) {
			return '';
		}
		return $date . $separator . $time;
	}

	/**
	 * An instant as ISO 8601 with the site's offset, for API responses (#2342).
	 *
	 * A unix integer (Category A) is an instant already. A `DATETIME` string
	 * is read in the site's timezone, which is how `current_time( 'mysql' )`
	 * wrote it; WordPress pins PHP to UTC, so parsing it bare would shift it
	 * by the offset. Integrations get one format with its offset, whatever
	 * the column stores.
	 *
	 * @param int|string|null $value Unix seconds or a site-local `Y-m-d H:i:s`.
	 * @return string|null `2026-11-02T06:00:00-03:00`, or null when empty or unparseable.
	 */
	public static function iso8601( $value ): ?string {
		if ( null === $value || '' === $value ) {
			return null;
		}

		if ( is_int( $value ) || ctype_digit( (string) $value ) ) {
			$ts = (int) $value;
			if ( $ts <= 0 ) {
				return null;
			}
			$formatted = \wp_date( DATE_ATOM, $ts );
			return false === $formatted ? null : $formatted;
		}

		try {
			return ( new \DateTimeImmutable( (string) $value, \wp_timezone() ) )->format( DATE_ATOM );
		} catch ( \Exception $e ) {
			return null;
		}
	}

	/**
	 * The unix seconds a stored timestamp means (#2679).
	 *
	 * A unix integer (Category A), or its digits as `$wpdb` returns them, is
	 * the instant itself. A `DATETIME` string is read in the site's timezone,
	 * which is how `current_time( 'mysql' )` wrote it, so a column that has
	 * not been converted yet still reads as the right instant.
	 *
	 * @param int|string|null $value Unix seconds or a site-local `Y-m-d H:i:s`.
	 * @return int Unix seconds, or 0 when empty or unparseable.
	 */
	public static function instant_of( $value ): int {
		if ( null === $value || '' === $value ) {
			return 0;
		}
		if ( is_int( $value ) || ctype_digit( (string) $value ) ) {
			return max( 0, (int) $value );
		}
		try {
			return max( 0, ( new \DateTimeImmutable( (string) $value, \wp_timezone() ) )->getTimestamp() );
		} catch ( \Exception $e ) {
			unset( $e );
			return 0;
		}
	}

	/**
	 * A stored timestamp in the configured date and time formats, in the
	 * site's timezone (#2679): unix seconds, or a legacy site-local
	 * `DATETIME` a column held before it stored instants.
	 *
	 * @param int|string|null $value   Unix seconds or a site-local `Y-m-d H:i:s`.
	 * @param string          $context 'default' or 'pdf'.
	 * @return string Formatted date and time, or '' when empty or unparseable.
	 */
	public static function format_instant( $value, string $context = 'default' ): string {
		$ts = self::instant_of( $value );
		return $ts > 0 ? self::format_datetime( $ts, $context ) : '';
	}

	/**
	 * A stored timestamp as the site-local `Y-m-d H:i:s` the REST responses
	 * have always carried (#2679), so a column moving to UTC seconds does not
	 * change what an integration reads.
	 *
	 * @param int|string|null $value Unix seconds or a site-local `Y-m-d H:i:s`.
	 * @return string `2026-11-02 06:00:00`, or '' when empty or unparseable.
	 */
	public static function site_mysql_datetime( $value ): string {
		$ts = self::instant_of( $value );
		if ( $ts <= 0 ) {
			return '';
		}
		return ( new \DateTimeImmutable( '@' . $ts ) )->setTimezone( \wp_timezone() )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Format a wall-clock DATE string (Category B) in the configured date
	 * format, WITHOUT applying the site timezone.
	 *
	 * Category B values — `appointment_date`, `start_time`/`end_time`, etc.
	 * (see CLAUDE.md "Date / time storage convention") — are stored literally
	 * and mean the same thing regardless of timezone. Passing such a string to
	 * {@see format_date()} mis-renders it: WordPress runs PHP with the default
	 * timezone pinned to UTC, so `strtotime('2026-05-20')` yields the instant
	 * at UTC midnight, and `wp_date()` then re-applies `wp_timezone()` — on a
	 * UTC-3 site a 09:00 wall-clock time displays as 06:00. Pinning the render
	 * timezone to UTC (matching how `strtotime()` parsed it) round-trips the
	 * literal value untouched.
	 *
	 * @param string|null $wallclock Literal DATE string (e.g. 'Y-m-d'),
	 *                               may be empty/null.
	 * @param string      $context   'default' or 'pdf'.
	 * @return string Formatted date, or '' on unparseable input.
	 */
	public static function format_wallclock_date( ?string $wallclock, string $context = 'default' ): string {
		return self::format_date( $wallclock, $context, new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * Format a wall-clock TIME string (Category B) in the configured time
	 * format, WITHOUT applying the site timezone. See
	 * {@see format_wallclock_date()} for the rationale.
	 *
	 * @param string|null $wallclock Literal TIME string (e.g. 'H:i:s'),
	 *                               may be empty/null.
	 * @param string      $context   'default' or 'pdf'.
	 * @return string Formatted time, or '' on unparseable input.
	 */
	public static function format_wallclock_time( ?string $wallclock, string $context = 'default' ): string {
		return self::format_time( $wallclock, $context, new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * What a script needs to print a date the way this class does (#2676):
	 * the plugin's date and time formats, the WordPress locale, and the month,
	 * weekday and meridiem names of that locale. `FFC.formatDate()` and
	 * `FFC.formatTime()` in ffc-core.js read it from `ffcCoreConfig.dates`.
	 *
	 * @return array{date: string, time: string, locale: string, months: list<string>, monthsShort: list<string>, weekdays: list<string>, weekdaysShort: list<string>, meridiem: array{am: string, pm: string, AM: string, PM: string}}
	 */
	public static function script_config(): array {
		global $wp_locale;

		$months         = array();
		$months_short   = array();
		$weekdays       = array();
		$weekdays_short = array();
		$meridiem       = array(
			'am' => 'am',
			'pm' => 'pm',
			'AM' => 'AM',
			'PM' => 'PM',
		);
		if ( $wp_locale instanceof \WP_Locale ) {
			for ( $m = 1; $m <= 12; $m++ ) {
				$name           = (string) $wp_locale->get_month( $m );
				$months[]       = $name;
				$months_short[] = (string) $wp_locale->get_month_abbrev( $name );
			}
			for ( $d = 0; $d <= 6; $d++ ) {
				$name             = (string) $wp_locale->get_weekday( $d );
				$weekdays[]       = $name;
				$weekdays_short[] = (string) $wp_locale->get_weekday_abbrev( $name );
			}
			foreach ( array_keys( $meridiem ) as $key ) {
				$meridiem[ $key ] = (string) $wp_locale->get_meridiem( $key );
			}
		}

		$locale = (string) determine_locale();

		return array(
			'date'          => self::resolve_date_format(),
			'time'          => self::resolve_time_format(),
			'locale'        => str_replace( '_', '-', $locale ),
			'months'        => $months,
			'monthsShort'   => $months_short,
			'weekdays'      => $weekdays,
			'weekdaysShort' => $weekdays_short,
			'meridiem'      => $meridiem,
		);
	}

	/**
	 * Resolve the date format for the requested context.
	 *
	 * @param string $context 'default' or 'pdf'.
	 * @return string The PHP date format string to feed wp_date().
	 */
	public static function resolve_date_format( string $context = 'default' ): string {
		$settings = self::settings();
		$base     = self::pick( $settings, 'date_format', self::DEFAULT_DATE_FORMAT );
		if ( 'custom' === $base ) {
			$custom = self::pick( $settings, 'date_format_custom', '' );
			$base   = '' !== $custom ? $custom : self::DEFAULT_DATE_FORMAT;
		}
		if ( 'pdf' === $context ) {
			$pdf = self::pick( $settings, 'date_format_pdf', '' );
			if ( 'custom' === $pdf ) {
				$pdf = self::pick( $settings, 'date_format_pdf_custom', '' );
			}
			if ( '' !== $pdf ) {
				return self::date_only( $pdf );
			}
		}
		// Pre-#244 installs may have stored a combined value like "d/m/Y H:i"
		// in date_format (the setting was effectively decorative back then).
		// `format_datetime()` would otherwise append `time_format` again and
		// duplicate the time — strip on read.
		return self::date_only( $base );
	}

	/**
	 * Resolve the time format for the requested context.
	 *
	 * @param string $context 'default' or 'pdf'.
	 * @return string The PHP time format string to feed wp_date().
	 */
	public static function resolve_time_format( string $context = 'default' ): string {
		$settings = self::settings();
		$base     = self::pick( $settings, 'time_format', self::DEFAULT_TIME_FORMAT );
		if ( 'custom' === $base ) {
			$custom = self::pick( $settings, 'time_format_custom', '' );
			$base   = '' !== $custom ? $custom : self::DEFAULT_TIME_FORMAT;
		}
		if ( 'pdf' === $context ) {
			$pdf = self::pick( $settings, 'time_format_pdf', '' );
			if ( 'custom' === $pdf ) {
				$pdf = self::pick( $settings, 'time_format_pdf_custom', '' );
			}
			if ( '' !== $pdf ) {
				return $pdf;
			}
		}
		return $base;
	}

	/**
	 * Resolve $timestamp_or_string to a Unix timestamp.
	 *
	 * @param mixed $value Raw input.
	 * @return int|null Timestamp, or null if input couldn't be parsed.
	 */
	private static function resolve_timestamp( $value ): ?int {
		if ( null === $value || '' === $value ) {
			return null;
		}
		if ( is_int( $value ) ) {
			return $value;
		}
		if ( is_numeric( $value ) ) {
			return (int) $value;
		}
		if ( is_string( $value ) ) {
			$ts = strtotime( $value );
			return false === $ts ? null : $ts;
		}
		return null;
	}

	/**
	 * Resolve the timezone argument to something `wp_date()` accepts.
	 *
	 * @param \DateTimeZone|string|null $tz Caller-supplied timezone.
	 * @return \DateTimeZone The resolved timezone (site default when null).
	 */
	private static function resolve_timezone( $tz ): \DateTimeZone {
		if ( $tz instanceof \DateTimeZone ) {
			return $tz;
		}
		if ( is_string( $tz ) && '' !== $tz ) {
			try {
				return new \DateTimeZone( $tz );
			} catch ( \Exception $e ) {
				unset( $e ); // Intentional fall-through to site default below.
			}
		}
		return \wp_timezone();
	}

	/**
	 * Read the plugin's settings option as an array.
	 *
	 * No static caching here — WordPress's options API already caches
	 * `get_option()` in its own object cache per request, so a second
	 * read is essentially free. Avoiding our own static prevents test-
	 * isolation issues (Brain\Monkey resets between tests, but a class-
	 * level static would leak the previous test's value).
	 *
	 * @return array<string, mixed>
	 */
	private static function settings(): array {
		return \FreeFormCertificate\Core\SettingsReader::all();
	}

	/**
	 * Render a `start–end` schedule range as a compact human-readable
	 * string — Category B wall-clock per CLAUDE.md.
	 *
	 * Both inputs are bare HH:MM (or HH:MM:SS) strings WITHOUT timezone
	 * semantics; this helper never reaches for `wp_date()` or
	 * `wp_timezone()` because the value has no instant to translate.
	 * If a future locale needs 12-hour rendering (`8 AM to 7:30 PM`)
	 * the format choice goes through `time_format` in
	 * SettingsReader; for now the output is the PT/EN-friendly
	 * `'8h às 19h30'` / `'8h to 7:30 PM'` shape the issue spec calls
	 * out (#366), which strips the `:00` minute marker.
	 *
	 * Empty / null inputs collapse to empty strings on that side —
	 * a one-sided range renders as just the populated side (e.g.
	 * `'8h'` if only start is set), and both sides empty produce `''`.
	 *
	 * @param string|null $start HH:MM or HH:MM:SS, may be empty/null.
	 * @param string|null $end   HH:MM or HH:MM:SS, may be empty/null.
	 * @return string
	 */
	public static function format_schedule( ?string $start, ?string $end ): string {
		$start_str = self::format_compact_time( $start );
		$end_str   = self::format_compact_time( $end );

		if ( '' === $start_str && '' === $end_str ) {
			return '';
		}
		if ( '' === $end_str ) {
			return $start_str;
		}
		if ( '' === $start_str ) {
			return $end_str;
		}

		return sprintf(
			/* translators: 1: start time HH or HHhMM, 2: end time HH or HHhMM */
			__( '%1$s to %2$s', 'ffcertificate' ),
			$start_str,
			$end_str
		);
	}

	/**
	 * Render the duration of a wall-clock range as an i18n string
	 * (#366). Whole hours collapse to the singular/plural pair
	 * (`'1 hour'` / `'11 hours'`); a fractional range emits the
	 * compact `'%dh %02dmin'` shape (`'11h 30min'`).
	 *
	 * Like {@see format_schedule()} this is pure wall-clock arithmetic
	 * — no `wp_timezone()`, no instant — so a TZ change at the site
	 * level leaves the rendered total untouched. Returns empty when
	 * either side is missing or malformed, when the range is
	 * inverted, or when the delta rounds to zero.
	 *
	 * @param string|null $start HH:MM or HH:MM:SS, may be empty/null.
	 * @param string|null $end   HH:MM or HH:MM:SS, may be empty/null.
	 * @return string
	 */
	public static function format_schedule_total( ?string $start, ?string $end ): string {
		return self::format_duration( self::range_minutes( $start, $end ) );
	}

	/**
	 * The minutes a wall-clock range lasts, 0 when either side is missing or
	 * malformed, or the range is inverted.
	 *
	 * @since 7.5.0
	 * @param string|null $start HH:MM or HH:MM:SS, may be empty/null.
	 * @param string|null $end   HH:MM or HH:MM:SS, may be empty/null.
	 * @return int
	 */
	public static function range_minutes( ?string $start, ?string $end ): int {
		$start_min = self::parse_minutes( $start );
		$end_min   = self::parse_minutes( $end );

		if ( null === $start_min || null === $end_min || $end_min <= $start_min ) {
			return 0;
		}

		return $end_min - $start_min;
	}

	/**
	 * Render a number of minutes the way {@see format_schedule_total()} does:
	 * `'1 hour'` / `'12 hours'` for whole hours, `'11h 30min'` otherwise, and
	 * empty for zero or less. A workload summed over several days (#3241)
	 * goes through it, so it reads like a one-day total.
	 *
	 * @since 7.5.0
	 * @param int $total_min Minutes.
	 * @return string
	 */
	public static function format_duration( int $total_min ): string {
		if ( $total_min <= 0 ) {
			return '';
		}

		$hours   = intdiv( $total_min, 60 );
		$minutes = $total_min % 60;

		if ( 0 === $minutes ) {
			return sprintf(
				/* translators: %d: total number of whole hours */
				_n( '%d hour', '%d hours', $hours, 'ffcertificate' ),
				$hours
			);
		}

		return sprintf(
			/* translators: 1: whole hours, 2: zero-padded minutes — e.g. "11h 30min" */
			__( '%1$dh %2$02dmin', 'ffcertificate' ),
			$hours,
			$minutes
		);
	}

	/**
	 * Compact HH:MM(:SS) → string. `'08:00'` → `'8h'`, `'19:30'` →
	 * `'19h30'`. Returns '' on empty / null / malformed input.
	 *
	 * @param string|null $time HH:MM or HH:MM:SS, may be empty/null.
	 */
	private static function format_compact_time( ?string $time ): string {
		$parts = self::time_parts( $time );
		if ( null === $parts ) {
			return '';
		}
		list( $h, $mn ) = $parts;
		if ( 0 === $mn ) {
			return $h . 'h';
		}
		return $h . 'h' . sprintf( '%02d', $mn );
	}

	/**
	 * HH:MM(:SS) → total minutes since 00:00, or null when malformed.
	 *
	 * @param string|null $time Wall-clock time string.
	 * @return int|null
	 */
	private static function parse_minutes( ?string $time ): ?int {
		$parts = self::time_parts( $time );
		if ( null === $parts ) {
			return null;
		}
		return $parts[0] * 60 + $parts[1];
	}

	/**
	 * Parse an `HH:MM` (optionally `HH:MM:SS`) wall-clock time-of-day string
	 * into `[hour, minute]`, or `null` when malformed. The single source of the
	 * time-of-day regex shared by {@see self::is_valid_time()} and the compact /
	 * minutes formatters.
	 *
	 * @param string|null $time          Wall-clock time string.
	 * @param bool        $allow_seconds Accept an optional `:SS` tail (default true).
	 * @return array{0:int,1:int}|null `[hour, minute]`, or null when invalid.
	 */
	private static function time_parts( ?string $time, bool $allow_seconds = true ): ?array {
		if ( null === $time || '' === $time ) {
			return null;
		}
		$pattern = $allow_seconds
			? '/^([01]\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/'
			: '/^([01]\d|2[0-3]):([0-5]\d)$/';
		if ( 1 !== preg_match( $pattern, $time, $m ) ) {
			return null;
		}
		return array( (int) $m[1], (int) $m[2] );
	}

	/**
	 * Validate a wall-clock time-of-day string (`HH:MM`, hours `00`–`23`,
	 * minutes `00`–`59`). Validation only — does not format.
	 *
	 * @since 6.20.0
	 * @param string $time          Candidate time string.
	 * @param bool   $allow_seconds Accept an optional `:SS` tail (default true).
	 * @return bool
	 */
	public static function is_valid_time( string $time, bool $allow_seconds = true ): bool {
		return null !== self::time_parts( $time, $allow_seconds );
	}

	/**
	 * Validate a wall-clock date string in strict `Y-m-d` form — a real calendar
	 * date, so `2026-02-30` is rejected. Validation only — does not format.
	 *
	 * @since 6.20.0
	 * @param string $date Candidate date string.
	 * @return bool
	 */
	public static function is_valid_date( string $date ): bool {
		$d = \DateTime::createFromFormat( '!Y-m-d', $date );
		return $d && $d->format( 'Y-m-d' ) === $date;
	}

	/**
	 * Pull a key out of $settings with a fallback when missing or empty.
	 *
	 * @param array<string,mixed> $settings Settings array.
	 * @param string              $key      Key to read.
	 * @param string              $default  Fallback when missing/empty.
	 * @return string
	 */
	private static function pick( array $settings, string $key, string $default ): string {
		if ( ! isset( $settings[ $key ] ) ) {
			return $default;
		}
		$value = (string) $settings[ $key ];
		return '' !== $value ? $value : $default;
	}

	/**
	 * Drop PHP time-format characters (a A B g G h H i s u v) from a
	 * `date()` format string so a combined value like "d/m/Y H:i" reduces
	 * to its date portion ("d/m/Y"). Honours backslash escapes — escaped
	 * literals like `\H` keep their `H` rather than being treated as the
	 * hour char. Adjacent whitespace and trailing punctuation that
	 * becomes orphaned after the strip is cleaned up so the result is
	 * presentable on its own.
	 *
	 * Returns the empty string when stripping leaves nothing — callers
	 * decide whether to fall back to a default. See {@see date_only()}
	 * for the variant that applies the plugin default.
	 *
	 * @param string $format Format string straight from settings.
	 * @return string Stripped format, possibly empty.
	 */
	public static function strip_time_chars( string $format ): string {
		$out = '';
		$len = strlen( $format );
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $format[ $i ];
			if ( '\\' === $c && $i + 1 < $len ) {
				$out .= $c . $format[ $i + 1 ];
				++$i;
				continue;
			}
			if ( false !== strpos( 'aABgGhHisuv', $c ) ) {
				continue;
			}
			$out .= $c;
		}
		$collapsed = preg_replace( '/\s+/u', ' ', $out );
		$out       = null === $collapsed ? $out : $collapsed;
		return trim( $out, " \t\n\r\0\x0B,:;-" );
	}

	/**
	 * `strip_time_chars()` with the plugin default applied as fallback.
	 * Used by the runtime resolver so format pipelines never see an empty
	 * format. View code that wants to distinguish "valid stripped value"
	 * from "fell back to default" should call {@see strip_time_chars()}
	 * directly instead.
	 *
	 * @param string $format Format string straight from settings.
	 * @return string Date-only format, never empty.
	 */
	private static function date_only( string $format ): string {
		$stripped = self::strip_time_chars( $format );
		return '' === $stripped ? self::DEFAULT_DATE_FORMAT : $stripped;
	}
}
