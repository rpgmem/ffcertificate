<?php
/**
 * AudienceContract
 *
 * What another plugin may read of Audience Calendars (#3276): the public,
 * active calendars with their spaces, the audiences, and the active bookings
 * of a date range. WaitCast's agenda block is the first consumer
 * (rpgmem/waitcast#477), which shows the events on a reception's panels.
 *
 * Everything runs inside the request, through filters, in the shape of
 * {@see \FreeFormCertificate\Core\IdentityContract}: a consumer asks
 * `ffc_audience_api` for the version first, so it never calls a filter nobody
 * answers, and needs no class of this plugin.
 *
 * It answers what a visitor who is not signed in already sees on a public
 * calendar, and less: never a person (the booking's users, its creator, who
 * cancelled it), never a private or inactive calendar, never a cancelled
 * booking. The calendars read are the public, active ones whatever the
 * caller asks for, so a consumer cannot widen the scope by naming an id.
 *
 * @package FreeFormCertificate\Audience
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The audience-calendar half of the contract with other plugins.
 *
 * @phpstan-import-type ScheduleRow from AudienceScheduleRepository
 * @phpstan-type ContractSpace array{id: int, name: string, color: string}
 * @phpstan-type ContractSchedule array{id: int, name: string, spaces: list<ContractSpace>}
 * @phpstan-type ContractAudience array{id: int, name: string, color: string, parent_id: int}
 * @phpstan-type ContractEvent array{id: int, schedule_id: int, schedule_name: string, space: ContractSpace, title: string, all_day: bool, days: list<string>, times: array<string, array{start: string, end: string}>, audiences: list<array{id: int, name: string, color: string}>}
 */
final class AudienceContract {

	/**
	 * The version this plugin speaks. Raise it only for a change that breaks
	 * a consumer of the previous one; a new key or a new filter is additive.
	 */
	public const API = 1;

	/**
	 * The filter a consumer reads the version from.
	 */
	public const API_FILTER = 'ffc_audience_api';

	/**
	 * The filter that answers the calendars, their spaces and the audiences.
	 */
	public const CATALOGUE_FILTER = 'ffc_audience_catalogue';

	/**
	 * The filter that answers the events of a date range.
	 */
	public const EVENTS_FILTER = 'ffc_audience_events';

	/**
	 * The longest range one read covers, in days, the first included. A
	 * longer range is cut to it, never refused.
	 */
	public const MAX_SPAN_DAYS = 31;

	/**
	 * The most events one read answers.
	 */
	public const MAX_EVENTS = 50;

	/**
	 * Register the filters.
	 */
	public static function init(): void {
		add_filter( self::API_FILTER, array( self::class, 'api' ) );
		add_filter( self::CATALOGUE_FILTER, array( self::class, 'catalogue' ) );
		add_filter( self::EVENTS_FILTER, array( self::class, 'events' ), 10, 2 );
	}

	/**
	 * The version answered to `ffc_audience_api`: this one, unless something
	 * earlier already answered a higher one.
	 *
	 * @param mixed $version What the filter carried so far.
	 * @return int
	 */
	public static function api( $version ): int {
		return max( self::API, is_int( $version ) ? $version : 0 );
	}

	/**
	 * The public, active calendars, each with its active spaces, and the
	 * active audiences, flat, each naming its parent (0 at the top).
	 *
	 * @param mixed $catalogue What the filter carried so far; ignored.
	 * @return array{schedules: list<ContractSchedule>, audiences: list<ContractAudience>}
	 */
	public static function catalogue( $catalogue = null ): array {
		unset( $catalogue );

		$schedules = array();
		foreach ( self::public_schedules() as $schedule ) {
			$spaces = array();
			foreach ( AudienceEnvironmentRepository::get_by_schedule( (int) $schedule->id, 'active' ) as $environment ) {
				$spaces[] = self::space( $environment );
			}
			$schedules[] = array(
				'id'     => (int) $schedule->id,
				'name'   => self::text( $schedule->name ?? '' ),
				'spaces' => $spaces,
			);
		}

		$audiences = array();
		foreach ( AudienceReader::get_all( array( 'status' => 'active' ) ) as $audience ) {
			$audiences[] = array(
				'id'        => (int) $audience->id,
				'name'      => self::text( $audience->name ?? '' ),
				'color'     => self::color( $audience->color ?? '' ),
				'parent_id' => (int) ( $audience->parent_id ?? 0 ),
			);
		}

		return array(
			'schedules' => $schedules,
			'audiences' => $audiences,
		);
	}

	/**
	 * The active bookings of a range on the public, active calendars.
	 *
	 * The query takes `start_date` (Y-m-d, required), `end_date` (Y-m-d, the
	 * start date when absent, cut to {@see MAX_SPAN_DAYS}), and optional
	 * lists `schedule_ids`, `space_ids` and `audience_ids`, an empty or absent
	 * list meaning every one. An audience matches its own bookings and those
	 * of its sub-audiences. `limit` (at most {@see MAX_EVENTS}) caps the
	 * answer. A malformed date answers no event.
	 *
	 * An event spanning several days is one event, its `days` the days it
	 * books (skipped days left out, days outside the range kept, so a
	 * consumer can say "until Thursday"), and `times` the hours it takes on
	 * each of them (H:i). Events come in the order of their first day in the
	 * range, then of their start time on it.
	 *
	 * @param mixed $events What the filter carried so far; ignored.
	 * @param mixed $query  The query described above.
	 * @return list<ContractEvent>
	 */
	public static function events( $events = null, $query = array() ): array {
		unset( $events );
		$query = is_array( $query ) ? $query : array();

		$start = self::date( $query['start_date'] ?? null );
		if ( null === $start ) {
			return array();
		}
		$end = array_key_exists( 'end_date', $query ) ? self::date( $query['end_date'] ) : $start;
		if ( null === $end || $end < $start ) {
			return array();
		}
		$last = gmdate( 'Y-m-d', (int) strtotime( $start . ' +' . ( self::MAX_SPAN_DAYS - 1 ) . ' days UTC' ) );
		$end  = min( $end, $last );

		$names = array();
		foreach ( self::public_schedules() as $schedule ) {
			$names[ (int) $schedule->id ] = self::text( $schedule->name ?? '' );
		}
		$wanted = self::ids( $query['schedule_ids'] ?? null );
		if ( array() !== $wanted ) {
			$names = array_intersect_key( $names, array_flip( $wanted ) );
		}
		// An empty list of calendars reads nothing: the reader answers it
		// without a query.
		$rows = AudienceBookingReader::get_all(
			array(
				'schedule_ids' => array_keys( $names ),
				'start_date'   => $start,
				'end_date'     => $end,
				'status'       => 'active',
			)
		);

		$spaces = self::ids( $query['space_ids'] ?? null );
		if ( array() !== $spaces ) {
			$rows = array_values( array_filter( $rows, static fn( $row ): bool => in_array( (int) $row->environment_id, $spaces, true ) ) );
		}

		$audiences = AudienceBookingReader::get_audiences_for_bookings( array_map( static fn( $row ): int => (int) $row->id, $rows ) );
		$wanted    = self::audience_scope( self::ids( $query['audience_ids'] ?? null ) );

		$colors = array();
		$found  = array();
		foreach ( $rows as $row ) {
			$attached = $audiences[ (int) $row->id ] ?? array();
			if ( null !== $wanted && ! self::matches( $attached, $wanted ) ) {
				continue;
			}

			$days     = AudienceBookingRules::booked_days( (string) $row->booking_date, isset( $row->end_date ) ? (string) $row->end_date : null, isset( $row->skipped_dates ) ? (string) $row->skipped_dates : null );
			$in_range = array_values( array_filter( $days, static fn( string $day ): bool => $day >= $start && $day <= $end ) );
			if ( array() === $in_range ) {
				continue;
			}

			$times = array();
			foreach ( $days as $day ) {
				$hours         = AudienceBookingRules::stored_day_times( $row, $day );
				$times[ $day ] = array(
					'start' => $hours['start_time'],
					'end'   => $hours['end_time'],
				);
			}

			$schedule_id = (int) $row->schedule_id;
			if ( ! isset( $colors[ $schedule_id ] ) ) {
				$colors[ $schedule_id ] = array();
				foreach ( AudienceEnvironmentRepository::get_by_schedule( $schedule_id ) as $environment ) {
					$colors[ $schedule_id ][ (int) $environment->id ] = self::color( $environment->color ?? '' );
				}
			}

			$found[] = array(
				'sort'  => $in_range[0] . ' ' . $times[ $in_range[0] ]['start'] . ' ' . str_pad( (string) $row->id, 10, '0', STR_PAD_LEFT ),
				'event' => array(
					'id'            => (int) $row->id,
					'schedule_id'   => $schedule_id,
					'schedule_name' => $names[ $schedule_id ] ?? '',
					'space'         => array(
						'id'    => (int) $row->environment_id,
						'name'  => self::text( $row->environment_name ?? '' ),
						'color' => $colors[ $schedule_id ][ (int) $row->environment_id ] ?? '',
					),
					'title'         => self::text( $row->description ?? '' ),
					'all_day'       => (bool) (int) ( $row->is_all_day ?? 0 ),
					'days'          => $days,
					'times'         => $times,
					'audiences'     => array_map(
						static fn( $audience ): array => array(
							'id'    => (int) $audience->id,
							'name'  => self::text( $audience->name ?? '' ),
							'color' => self::color( $audience->color ?? '' ),
						),
						$attached
					),
				),
			);
		}

		usort( $found, static fn( array $a, array $b ): int => strcmp( $a['sort'], $b['sort'] ) );

		$limit = isset( $query['limit'] ) && is_numeric( $query['limit'] ) ? (int) $query['limit'] : self::MAX_EVENTS;
		$limit = max( 0, min( self::MAX_EVENTS, $limit ) );

		return array_slice( array_column( $found, 'event' ), 0, $limit );
	}

	/**
	 * The calendars the contract reads: public and active, whatever is asked.
	 *
	 * @return list<ScheduleRow>
	 */
	private static function public_schedules(): array {
		return AudienceScheduleRepository::get_all(
			array(
				'status'     => 'active',
				'visibility' => 'public',
			)
		);
	}

	/**
	 * A space as the contract answers it.
	 *
	 * @param object $environment Environment row.
	 * @return ContractSpace
	 */
	private static function space( object $environment ): array {
		return array(
			'id'    => (int) ( $environment->id ?? 0 ),
			'name'  => self::text( $environment->name ?? '' ),
			'color' => self::color( $environment->color ?? '' ),
		);
	}

	/**
	 * The audience ids a filter accepts: the ones asked and every audience
	 * under them, or null when none was asked (every booking matches).
	 *
	 * @param array<int, int> $asked Audience ids.
	 * @return array<int, true>|null
	 */
	private static function audience_scope( array $asked ): ?array {
		if ( array() === $asked ) {
			return null;
		}

		$children = array();
		foreach ( AudienceReader::get_all() as $audience ) {
			$children[ (int) ( $audience->parent_id ?? 0 ) ][] = (int) $audience->id;
		}

		$scope = array();
		$queue = $asked;
		while ( array() !== $queue ) {
			$id = (int) array_shift( $queue );
			if ( isset( $scope[ $id ] ) ) {
				continue;
			}
			$scope[ $id ] = true;
			foreach ( $children[ $id ] ?? array() as $child ) {
				$queue[] = $child;
			}
		}
		return $scope;
	}

	/**
	 * Whether a booking names an audience in the scope.
	 *
	 * @param array<int, \stdClass> $attached The booking's audiences.
	 * @param array<int, true>      $scope    Accepted audience ids.
	 * @return bool
	 */
	private static function matches( array $attached, array $scope ): bool {
		foreach ( $attached as $audience ) {
			if ( isset( $scope[ (int) $audience->id ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Positive integer ids from a list; anything else is dropped.
	 *
	 * @param mixed $value A list of ids.
	 * @return list<int>
	 */
	private static function ids( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$ids = array();
		foreach ( $value as $id ) {
			if ( is_numeric( $id ) && (int) $id > 0 ) {
				$ids[ (int) $id ] = (int) $id;
			}
		}
		return array_values( $ids );
	}

	/**
	 * A wall-clock date (Y-m-d) that exists, or null.
	 *
	 * @param mixed $value A date.
	 * @return string|null
	 */
	private static function date( $value ): ?string {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts ) ) {
			return null;
		}
		return checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ? $value : null;
	}

	/**
	 * Plain text, for a consumer that may print it anywhere.
	 *
	 * @param mixed $value A stored name or description.
	 * @return string
	 */
	private static function text( $value ): string {
		return is_scalar( $value ) ? trim( wp_strip_all_tags( (string) $value ) ) : '';
	}

	/**
	 * A hex colour, or the empty string.
	 *
	 * @param mixed $value A stored colour.
	 * @return string
	 */
	private static function color( $value ): string {
		$color = is_string( $value ) ? sanitize_hex_color( $value ) : null;
		return is_string( $color ) ? $color : '';
	}
}
