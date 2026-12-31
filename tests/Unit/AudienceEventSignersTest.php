<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Audience\AudienceEventSigners;
use FreeFormCertificate\Tests\Support\ActivityLogBuffer;
use Mockery;
use PHPUnit\Framework\TestCase;

/**
 * Who signs an audience event's certificate (#3357): the booking's signers,
 * else the calendar's, else the form's.
 *
 * @covers \FreeFormCertificate\Audience\AudienceEventSigners
 * @covers \FreeFormCertificate\Core\CertificateSigners::accept
 * @covers \FreeFormCertificate\Core\CertificateSigners::normalize_ids
 * @covers \FreeFormCertificate\Core\CertificateSigners::positions_of
 * @covers \FreeFormCertificate\Core\CertificateSigners::ids_for_form
 */
final class AudienceEventSignersTest extends TestCase {

	use \Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;

	/** @var array<string, mixed> */
	private array $cache = array();

	/** @var list<array{table: string, data: array<string, mixed>, where: array<string, mixed>}> */
	private array $updates = array();

	private $wpdb_backup;

	private bool $had_wpdb = false;

	/**
	 * What the double answers to an update.
	 *
	 * @var int|false
	 */
	private $update_result = 1;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->cache   = array();
		$this->updates       = array();
		$this->update_result = 1;
		ActivityLogBuffer::stub_functions();
		ActivityLogBuffer::reset();
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_current_user_id' )->justReturn( 3 );
		Functions\when( 'wp_cache_get' )->alias( fn( $key ) => $this->cache[ $key ] ?? false );
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'get_option' )->alias(
			static function ( $key, $default = false ) {
				if ( 'ffc_certificate_signers' === $key ) {
					return array(
						array( 'id' => 1, 'user_id' => 7, 'active' => true ),
						array( 'id' => 2, 'user_id' => 8, 'active' => false ),
						array( 'id' => 4, 'user_id' => 9, 'active' => true ),
					);
				}
				return 'ffc_settings' === $key ? ActivityLogBuffer::ENABLED_SETTINGS : $default;
			}
		);

		$wpdb         = Mockery::mock( 'wpdb' );
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( static fn( $sql ) => $sql );
		$wpdb->shouldReceive( 'get_row' )->andReturn( null );
		$wpdb->shouldReceive( 'get_results' )->andReturn( array() );
		$wpdb->shouldReceive( 'get_var' )->andReturn( null );
		$wpdb->shouldReceive( 'update' )->andReturnUsing(
			function ( $table, $data, $where ) {
				$this->updates[] = array(
					'table' => $table,
					'data'  => $data,
					'where' => $where,
				);
				return $this->update_result;
			}
		);
		$this->had_wpdb    = array_key_exists( 'wpdb', $GLOBALS );
		$this->wpdb_backup = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']   = $wpdb;
	}

	protected function tearDown(): void {
		if ( $this->had_wpdb ) {
			$GLOBALS['wpdb'] = $this->wpdb_backup;
		} else {
			unset( $GLOBALS['wpdb'] );
		}
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * A booking and its calendar in the readers' caches.
	 *
	 * @param string|null $booking  The booking's stored signers.
	 * @param string|null $schedule The calendar's stored signers.
	 */
	private function seed( ?string $booking, ?string $schedule ): void {
		$this->cache['id_5'] = (object) array(
			'id'                  => '5',
			'schedule_id'         => '9',
			'certificate_signers' => $booking,
		);
		$this->cache['id_9'] = (object) array(
			'id'                  => '9',
			'name'                => 'Training',
			'certificate_signers' => $schedule,
		);
	}

	public function test_init_hooks_the_signer_ids_with_three_arguments(): void {
		Functions\expect( 'add_filter' )
			->once()
			->with( 'ffc_certificate_signer_ids', array( AudienceEventSigners::class, 'filter' ), 10, 3 );
		AudienceEventSigners::init();
	}

	public function test_a_stored_value_reads_as_three_positions_and_back(): void {
		$this->assertSame( array( 1 => 4, 2 => 0, 3 => 1 ), AudienceEventSigners::decode( '4,0,1' ) );
		$this->assertSame( array( 1 => 4, 2 => 0, 3 => 0 ), AudienceEventSigners::decode( '4' ), 'a short value fills the missing positions' );
		$this->assertSame( '4,0,1', AudienceEventSigners::encode( array( 1 => 4, 3 => 1 ) ) );
	}

	public function test_no_signer_in_any_position_is_null_both_ways(): void {
		foreach ( array( null, '', '0,0,0', 'x,y', 7 ) as $raw ) {
			$this->assertNull( AudienceEventSigners::decode( $raw ), 'nothing named follows the level above' );
		}
		$this->assertNull( AudienceEventSigners::encode( array( 1 => 0, 2 => 0, 3 => 0 ) ) );
		$this->assertSame( array( 1 => 0, 2 => 0, 3 => 0 ), AudienceEventSigners::own( null ) );
	}

	public function test_the_booking_wins_then_the_calendar_then_nothing(): void {
		$booking  = (object) array( 'certificate_signers' => '4,0,0' );
		$calendar = (object) array( 'certificate_signers' => '1,4,0' );
		$empty    = (object) array( 'certificate_signers' => null );

		$this->assertSame( array( 1 => 4, 2 => 0, 3 => 0 ), AudienceEventSigners::resolve( $booking, $calendar ), 'the booking\'s set wins whole' );
		$this->assertSame( array( 1 => 1, 2 => 4, 3 => 0 ), AudienceEventSigners::resolve( $empty, $calendar ) );
		$this->assertNull( AudienceEventSigners::resolve( $empty, $empty ), 'null leaves the form\'s signers' );
		$this->assertNull( AudienceEventSigners::resolve( null, null ) );
	}

	public function test_a_certificate_from_a_booking_prints_the_event_signers(): void {
		$this->seed( null, '1,0,4' );
		$form = array( 1 => 2, 2 => 0, 3 => 0 );

		$this->assertSame( array( 1 => 1, 2 => 0, 3 => 4 ), AudienceEventSigners::filter( $form, 30, array( 'audience_booking_id' => '5' ) ) );

		$this->seed( '4,0,0', '1,0,4' );
		$this->assertSame( array( 1 => 4, 2 => 0, 3 => 0 ), AudienceEventSigners::filter( $form, 30, array( 'audience_booking_id' => 5 ) ) );
	}

	public function test_a_certificate_with_no_event_keeps_the_form_signers(): void {
		$form = array( 1 => 2, 2 => 0, 3 => 0 );
		$this->assertSame( $form, AudienceEventSigners::filter( $form, 30, array() ) );
		$this->assertSame( $form, AudienceEventSigners::filter( $form, 30, array( 'audience_booking_id' => '0' ) ) );
		$this->assertSame( $form, AudienceEventSigners::filter( $form, 30, array( 'audience_booking_id' => '77' ) ), 'a booking gone' );

		$this->seed( null, null );
		$this->assertSame( $form, AudienceEventSigners::filter( $form, 30, array( 'audience_booking_id' => '5' ) ), 'an event naming none' );
	}

	public function test_a_field_key_names_its_position(): void {
		$this->assertSame( 1, AudienceEventSigners::position_of_field( 'certificate_signer_1' ) );
		$this->assertSame( 3, AudienceEventSigners::position_of_field( 'certificate_signer_3' ) );
		$this->assertSame( 0, AudienceEventSigners::position_of_field( 'certificate_signer_4' ) );
		$this->assertSame( 0, AudienceEventSigners::position_of_field( 'certificate_signer_0' ) );
		$this->assertSame( 0, AudienceEventSigners::position_of_field( 'post_event_form_id' ) );
	}

	public function test_an_inactive_signer_is_kept_where_it_was_but_never_chosen_anew(): void {
		$row = (object) array( 'certificate_signers' => '2,0,0' );

		$this->assertSame( '2,1,0', AudienceEventSigners::merged( $row, array( 2 => 1 ) ), 'an active choice is taken' );
		$this->assertSame( '2,0,0', AudienceEventSigners::merged( $row, array( 1 => 2 ) ), 'the inactive one stays where it was' );
		$this->assertSame( '2,0,0', AudienceEventSigners::merged( $row, array( 2 => 2 ) ), 'but cannot be chosen in another position' );
		$this->assertSame( '4,0,0', AudienceEventSigners::merged( $row, array( 1 => 4 ) ) );
		$this->assertNull( AudienceEventSigners::merged( $row, array( 1 => 0 ) ), 'clearing the last one follows the level above' );
		$this->assertNull( AudienceEventSigners::merged( $row, array( 1 => 99 ) ), 'an unknown signer is none' );
		$this->assertSame( '2,0,0', AudienceEventSigners::merged( $row, array( 4 => 1 ) ), 'a position past the third is ignored' );
	}

	public function test_setting_a_booking_signer_writes_its_column_and_logs_who_set_it(): void {
		$this->seed( null, null );

		$this->assertTrue( AudienceEventSigners::set( 'booking', 5, 1, 4 ) );

		$this->assertSame( 'wp_ffc_audience_bookings', $this->updates[0]['table'] );
		$this->assertSame( array( 'certificate_signers' => '4,0,0' ), $this->updates[0]['data'] );
		$this->assertSame( array( 'id' => 5 ), $this->updates[0]['where'] );
		$last = ActivityLogBuffer::contexts()[ count( ActivityLogBuffer::contexts() ) - 1 ];
		$this->assertSame( 'audience_signers_changed', $last['action'] );
		$this->assertSame(
			array(
				'booking_id' => 5,
				'signer_ids' => array( 4 ),
			),
			$last['context']
		);
	}

	public function test_setting_a_calendar_signer_writes_the_calendar(): void {
		$this->seed( null, '1,0,0' );

		$this->assertTrue( AudienceEventSigners::set( 'schedule', 9, 2, 4 ) );

		$this->assertSame( 'wp_ffc_audience_schedules', $this->updates[0]['table'] );
		$this->assertSame( '1,4,0', $this->updates[0]['data']['certificate_signers'] );
		$this->assertSame( 9, ActivityLogBuffer::contexts()[0]['context']['schedule_id'] );
	}

	public function test_an_unchanged_value_is_written_but_not_logged(): void {
		$this->seed( '4,0,0', null );

		$this->assertTrue( AudienceEventSigners::set( 'booking', 5, 1, 4 ) );

		$this->assertCount( 1, $this->updates );
		$this->assertSame( array(), ActivityLogBuffer::contexts() );
	}

	public function test_a_failed_write_is_reported_and_not_logged(): void {
		$this->seed( null, null );
		$this->update_result = false;

		$this->assertFalse( AudienceEventSigners::set( 'booking', 5, 1, 4 ) );
		$this->assertSame( array(), ActivityLogBuffer::contexts() );
	}

	public function test_a_missing_row_or_position_writes_nothing(): void {
		$this->assertFalse( AudienceEventSigners::set( 'booking', 77, 1, 4 ) );
		$this->seed( null, null );
		$this->assertFalse( AudienceEventSigners::set( 'booking', 5, 0, 4 ) );
		$this->assertFalse( AudienceEventSigners::set( 'booking', 5, 4, 4 ) );
		$this->assertSame( array(), $this->updates );
	}

	public function test_a_post_names_only_the_positions_it_carries(): void {
		$_POST = array(
			'schedule_certificate_signer_1' => '4',
			'schedule_certificate_signer_3' => '0',
		);
		Functions\when( 'wp_unslash' )->returnArg();
		$this->assertSame( array( 1 => 4, 3 => 0 ), AudienceEventSigners::posted( 'schedule_' ) );
		$this->assertSame( array(), AudienceEventSigners::posted( '' ) );
		$_POST = array();
	}
}
