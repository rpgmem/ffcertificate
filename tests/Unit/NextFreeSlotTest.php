<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\SelfScheduling\NextFreeSlot;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * The next free slot of a personal calendar, for the app's Book view (#3221).
 *
 * @covers \FreeFormCertificate\SelfScheduling\NextFreeSlot
 */
class NextFreeSlotTest extends TestCase {
	use MockeryPHPUnitIntegration;

	/** @var Mockery\MockInterface */
	private $handler;

	/** @var Mockery\MockInterface */
	private $calendars;

	/** @var array<string, mixed> */
	private $transients = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->handler    = Mockery::mock( 'FreeFormCertificate\SelfScheduling\AppointmentHandler' );
		$this->calendars  = Mockery::mock( 'FreeFormCertificate\Repositories\CalendarRepository' );
		$this->transients = array();
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'America/Sao_Paulo' ) );
		Functions\when( 'get_transient' )->alias( fn( $key ) => $this->transients[ $key ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( $key, $value ) {
				$this->transients[ $key ] = $value;
				return true;
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function finder(): NextFreeSlot {
		return new NextFreeSlot( $this->handler, $this->calendars );
	}

	/**
	 * The site's date, `$offset` days from today.
	 */
	private function day( int $offset ): string {
		return ( new \DateTimeImmutable( 'today', new \DateTimeZone( 'America/Sao_Paulo' ) ) )->modify( '+' . $offset . ' days' )->format( 'Y-m-d' );
	}

	/**
	 * @param array<string, mixed> $extra Columns.
	 * @return array<string, mixed>
	 */
	private function calendar( array $extra = array() ): array {
		return array_merge(
			array(
				'id'                  => 5,
				'status'              => 'active',
				'schedule_type'       => 'regular',
				'advance_booking_max' => 30,
				'sessions'            => null,
			),
			$extra
		);
	}

	public function test_it_returns_the_earliest_time_with_a_place_on_the_first_day_that_has_one(): void {
		$this->calendars->shouldReceive( 'findByPostId' )->with( 11 )->once()->andReturn( $this->calendar() );
		$this->handler->shouldReceive( 'get_available_slots' )->andReturnUsing(
			function ( $id, $day ) {
				$this->assertSame( 5, $id, 'the calendar row, not the post' );
				if ( $this->day( 0 ) === $day ) {
					// Full, offered for its waitlist only.
					return array( array( 'time' => '09:00:00', 'available' => 0 ) );
				}
				if ( $this->day( 1 ) === $day ) {
					return new \WP_Error( 'closed', 'closed' );
				}
				if ( $this->day( 2 ) === $day ) {
					return array(
						array( 'time' => '10:30:00', 'available' => 1 ),
						array( 'time' => '08:00:00', 'available' => 2 ),
					);
				}
				$this->fail( 'the scan stops at the first free day' );
			}
		);

		$found = array( 'date' => $this->day( 2 ), 'time' => '08:00' );
		$this->assertSame( $found, $this->finder()->of_post( 11 ) );
		$this->assertSame( $found, $this->transients['ffc_app_next_free_11_0'], 'kept for the next request' );
		$this->assertSame( $found, $this->finder()->of_post( 11 ), 'the second read is the cache' );
	}

	public function test_each_session_counts_and_the_earliest_wins(): void {
		$sessions = (string) json_encode(
			array(
				array( 'id' => 1, 'name' => 'Morning' ),
				array( 'id' => 2, 'name' => 'Afternoon' ),
				array( 'id' => 3, 'name' => 'Gone', 'deleted' => true ),
			)
		);
		$this->calendars->shouldReceive( 'findByPostId' )->andReturn( $this->calendar( array( 'sessions' => $sessions ) ) );
		$asked = array();
		$this->handler->shouldReceive( 'get_available_slots' )->andReturnUsing(
			static function ( $id, $day, $session ) use ( &$asked ) {
				$asked[] = $session;
				return 2 === $session ? array( array( 'time' => '07:45:00', 'available' => 1 ) ) : array( array( 'time' => '09:00:00', 'available' => 1 ) );
			}
		);
		$this->assertSame( array( 'date' => $this->day( 0 ), 'time' => '07:45' ), $this->finder()->of_post( 11 ) );
		$this->assertSame( array( 1, 2 ), $asked, 'the active sessions only' );
	}

	public function test_it_looks_no_further_than_the_window_and_caches_the_miss(): void {
		$this->calendars->shouldReceive( 'findByPostId' )->once()->andReturn( $this->calendar( array( 'advance_booking_max' => 1 ) ) );
		$days = array();
		$this->handler->shouldReceive( 'get_available_slots' )->andReturnUsing(
			static function ( $id, $day ) use ( &$days ) {
				$days[] = $day;
				return array();
			}
		);
		$this->assertNull( $this->finder()->of_post( 11 ) );
		$this->assertSame( array( $this->day( 0 ), $this->day( 1 ) ), $days, 'today and the advance window' );
		$this->assertSame( array(), $this->transients['ffc_app_next_free_11_0'] );
		$this->assertNull( $this->finder()->of_post( 11 ), 'a cached miss is not scanned again' );
	}

	public function test_a_custom_calendar_or_no_limit_looks_the_full_span(): void {
		$this->calendars->shouldReceive( 'findByPostId' )->andReturn(
			$this->calendar( array( 'schedule_type' => 'custom', 'advance_booking_max' => 1 ) ),
			$this->calendar( array( 'advance_booking_max' => 0 ) )
		);
		$count = 0;
		$this->handler->shouldReceive( 'get_available_slots' )->andReturnUsing(
			static function () use ( &$count ) {
				++$count;
				return array();
			}
		);
		$this->assertNull( $this->finder()->of_post( 11 ) );
		$this->assertSame( NextFreeSlot::DAYS, $count );
		$this->assertNull( $this->finder()->of_post( 12 ) );
		$this->assertSame( 2 * NextFreeSlot::DAYS, $count );
	}

	public function test_a_missing_or_inactive_calendar_has_no_free_slot(): void {
		$this->calendars->shouldReceive( 'findByPostId' )->andReturn( null, $this->calendar( array( 'status' => 'inactive' ) ) );
		$this->handler->shouldNotReceive( 'get_available_slots' );
		$this->assertNull( $this->finder()->of_post( 11 ) );
		$this->assertNull( $this->finder()->of_post( 12 ) );
	}

	public function test_a_bypass_holder_has_a_cache_of_their_own(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_post_meta' )->justReturn( array( 'admin_bypass' => 1 ) );
		$this->transients['ffc_app_next_free_11_0'] = array( 'date' => '2026-01-01', 'time' => '09:00' );
		$this->transients['ffc_app_next_free_11_1'] = array( 'date' => '2026-01-02', 'time' => '07:00' );
		$this->calendars->shouldNotReceive( 'findByPostId' );
		$this->assertSame( array( 'date' => '2026-01-02', 'time' => '07:00' ), $this->finder()->of_post( 11 ) );
	}
}

