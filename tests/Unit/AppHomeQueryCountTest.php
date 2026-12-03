<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Shortcodes\AppHome;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * What the app home costs in queries (#3129): every module on, a person
 * with bookings, campaigns and a recent certificate. The count is pinned,
 * and it does not grow with the number of bookings or campaigns.
 *
 * @covers \FreeFormCertificate\Shortcodes\AppHome
 */
class AppHomeQueryCountTest extends TestCase {

	use MockeryPHPUnitIntegration;

	private const USER = 7;
	private const NOW  = 1798000000;

	/**
	 * The SQL of every query that reached the database double.
	 *
	 * @var list<string>
	 */
	private array $queries = array();

	/**
	 * The previous global connection.
	 *
	 * @var mixed
	 */
	private $previous_wpdb;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		global $wpdb;
		$this->previous_wpdb = $wpdb ?? null;
		Functions\stubs( array( '__', 'esc_html__', 'esc_html', 'esc_attr', 'esc_url', 'sanitize_key', 'wp_unslash', 'trailingslashit', 'untrailingslashit' ) );
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) => 'ffc_settings' === $key ? array() : $default );
		Functions\when( 'user_can' )->justReturn( true );
		Functions\when( 'update_option' )->justReturn( true );
		Functions\when( 'current_time' )->justReturn( '2026-12-23 10:00:00' );
		Functions\when( 'apply_filters' )->returnArg( 2 );
		Functions\when( 'do_action' )->justReturn( null );
		Functions\when( 'wp_cache_get' )->justReturn( false );
		Functions\when( 'wp_cache_set' )->justReturn( true );
		Functions\when( 'home_url' )->alias( static fn( $path = '' ) => 'https://example.test/' . ltrim( (string) $path, '/' ) );
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'UTC' ) );
		Functions\when( 'wp_date' )->alias(
			static fn( string $format, int $ts, $tz = null ) => ( new \DateTimeImmutable( '@' . $ts ) )->setTimezone( $tz ?? new \DateTimeZone( 'UTC' ) )->format( $format )
		);
	}

	protected function tearDown(): void {
		global $wpdb;
		$wpdb = $this->previous_wpdb;
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_the_home_reads_a_fixed_number_of_queries(): void {
		$this->wire( 1 );
		AppHome::items( self::USER, self::NOW );
		$one = $this->queries;

		$this->wire( 6 );
		AppHome::items( self::USER, self::NOW );

		$this->assertSame( count( $one ), count( $this->queries ), "The home reads per booking or campaign:\n" . implode( "\n", $this->queries ) );
		$this->assertSame( 10, count( $this->queries ), "The home's queries:\n" . implode( "\n", $this->queries ) );
	}

	/**
	 * A fresh database double: one membership, a recent certificate, and
	 * `$bookings` bookings and as many open campaigns.
	 *
	 * @param int $bookings How many bookings and campaigns the person has.
	 */
	private function wire( int $bookings ): void {
		global $wpdb;
		$this->queries = array();
		$wpdb          = Mockery::mock( 'wpdb' );
		$wpdb->prefix  = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( static fn( $sql, ...$args ) => (string) $sql );
		$queries = &$this->queries;
		$rows    = array();
		for ( $i = 1; $i <= $bookings; $i++ ) {
			$rows[] = array(
				'id'               => $i,
				'booking_date'     => gmdate( 'Y-m-d', self::NOW + ( $i - 3 ) * DAY_IN_SECONDS ),
				'end_date'         => null,
				'start_time'       => '09:00:00',
				'end_time'         => '10:00:00',
				'is_all_day'       => 0,
				'status'           => 'active',
				'description'      => 'Event ' . $i,
				'environment_name' => 'Room',
				'schedule_name'    => 'Calendar',
			);
		}
		$campaigns = array();
		for ( $i = 1; $i <= $bookings; $i++ ) {
			$campaigns[] = (object) array(
				'id'               => 10 + $i,
				'title'            => 'Campaign ' . $i,
				'start_date'       => '2026-01-01 00:00:00',
				'end_date'         => '2027-12-31 23:59:59',
				'status'           => 'active',
				'auto_approve'     => 0,
				'ffc_via_audience' => 3,
			);
		}
		foreach ( array( 'get_results', 'get_row', 'get_var', 'get_col' ) as $method ) {
			$wpdb->shouldReceive( $method )->andReturnUsing(
				static function ( $sql ) use ( $method, $rows, $campaigns, &$queries ) {
					$queries[] = $method . ': ' . preg_replace( '/\s+/', ' ', (string) $sql );
					$text = (string) $sql;
					if ( 'get_results' === $method && str_contains( $text, 'SELECT DISTINCT b.*' ) ) {
						return $rows;
					}
					// One membership, a root audience.
					if ( 'get_results' === $method && ( str_contains( $text, 'm.user_id = %d' ) || str_contains( $text, 'WHERE id IN (' ) ) ) {
						return array( (object) array( 'id' => 3, 'name' => 'Teachers', 'parent_id' => null, 'status' => 'active', 'color' => '' ) );
					}
					if ( 'get_row' === $method && str_contains( $text, 'WHERE id = %d' ) ) {
						return (object) array( 'id' => 3, 'name' => 'Teachers', 'parent_id' => null, 'status' => 'active', 'color' => '' );
					}
					// As many active campaigns through it, none answered yet.
					if ( 'get_results' === $method && str_contains( $text, 'ffc_via_audience' ) ) {
						return $campaigns;
					}
					// A certificate issued yesterday.
					if ( 'get_row' === $method && str_contains( $text, 's.submission_date >= %d' ) ) {
						return (object) array( 'id' => 40, 'submission_date' => self::NOW - DAY_IN_SECONDS, 'form_title' => 'Workshop' );
					}
					return 'get_results' === $method || 'get_col' === $method ? array() : null;
				}
			);
		}
	}
}
