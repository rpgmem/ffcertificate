<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Audience\AudienceBookingTokens;
use Mockery;
use PHPUnit\Framework\TestCase;

/**
 * The booking tokens of a certificate (#3240): {{event_environment}},
 * {{event_calendar}} and {{event_audiences}}, read from the submission's
 * stored booking through the `ffc_certificate_data` filter.
 *
 * @covers \FreeFormCertificate\Audience\AudienceBookingTokens
 */
final class AudienceBookingTokensTest extends TestCase {

	use \Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;

	/**
	 * What the object cache holds, by key: the booking and calendar rows the
	 * readers return without a query.
	 *
	 * @var array<string, object>
	 */
	private array $cache = array();

	/** @var mixed The `$wpdb` global an earlier test left, restored afterwards. */
	private $wpdb_backup;

	/** @var bool Whether `$wpdb` was set before this test. */
	private bool $had_wpdb = false;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->cache = array();
		Functions\when( 'wp_cache_get' )->alias( fn( $key ) => $this->cache[ $key ] ?? false );
		Functions\when( 'wp_cache_set' )->justReturn( true );

		// A booking not in the cache is gone: the reader's query finds nothing.
		$wpdb         = Mockery::mock( 'wpdb' );
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( static fn( $sql ) => $sql );
		$wpdb->shouldReceive( 'get_row' )->andReturn( null );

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
	 * A booking in environment "Auditório" of calendar 9, for two audiences.
	 */
	private function seed_booking(): void {
		$this->cache['id_5'] = (object) array(
			'id'               => '5',
			'environment_name' => 'Auditório',
			'schedule_id'      => '9',
			'audiences'        => array(
				(object) array( 'name' => 'Grade 5' ),
				(object) array( 'name' => 'Grade 6' ),
			),
			'users'            => array(),
		);
		$this->cache['id_9'] = (object) array(
			'id'   => '9',
			'name' => 'Training',
		);
	}

	public function test_init_hooks_the_certificate_data_with_three_arguments(): void {
		Functions\expect( 'add_filter' )
			->once()
			->with( 'ffc_certificate_data', array( AudienceBookingTokens::class, 'filter' ), 10, 3 );
		AudienceBookingTokens::init();
	}

	public function test_a_submission_from_a_booking_prints_its_environment_calendar_and_audiences(): void {
		$this->seed_booking();

		$data = AudienceBookingTokens::filter( array( 'name' => 'Ana' ), 12, array( 'audience_booking_id' => '5' ) );

		$this->assertSame( 'Ana', $data['name'], 'The rest of the data is kept.' );
		$this->assertSame( 'Auditório', $data['event_environment'] );
		$this->assertSame( 'Training', $data['event_calendar'] );
		$this->assertSame( 'Grade 5, Grade 6', $data['event_audiences'] );
	}

	public function test_a_submission_with_no_booking_prints_the_three_empty(): void {
		foreach ( array( array(), array( 'audience_booking_id' => null ), array( 'audience_booking_id' => '0' ) ) as $row ) {
			$data = AudienceBookingTokens::filter( array(), 12, $row );
			$this->assertSame(
				array(
					'event_environment' => '',
					'event_calendar'    => '',
					'event_audiences'   => '',
				),
				$data,
				'No booking leaves no literal tag on the certificate.'
			);
		}
	}

	public function test_a_booking_gone_prints_the_three_empty(): void {
		$data = AudienceBookingTokens::filter( array(), 12, array( 'audience_booking_id' => '7' ) );
		$this->assertSame( '', $data['event_environment'] );
		$this->assertSame( '', $data['event_calendar'] );
		$this->assertSame( '', $data['event_audiences'] );
	}

	public function test_stored_values_under_the_same_keys_are_replaced_by_the_booking(): void {
		$this->seed_booking();
		$data = AudienceBookingTokens::filter( array( 'event_environment' => 'typed' ), 12, array( 'audience_booking_id' => 5 ) );
		$this->assertSame( 'Auditório', $data['event_environment'] );
	}

	public function test_data_that_is_not_an_array_passes_through(): void {
		$this->assertSame( 'x', AudienceBookingTokens::filter( 'x', 12, array( 'audience_booking_id' => 5 ) ) );
	}

	public function test_a_booking_without_audiences_or_calendar_prints_the_environment_alone(): void {
		$values = AudienceBookingTokens::values(
			(object) array(
				'environment_name' => 'Room 2',
				'audiences'        => array( (object) array( 'name' => '' ), 'not an object' ),
			),
			null
		);
		$this->assertSame( 'Room 2', $values['event_environment'] );
		$this->assertSame( '', $values['event_calendar'] );
		$this->assertSame( '', $values['event_audiences'] );
	}
}
