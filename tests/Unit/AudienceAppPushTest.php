<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use FreeFormCertificate\Audience\AudienceAppPush;
use FreeFormCertificate\Core\AppPush;
use Mockery;
use PHPUnit\Framework\TestCase;

/**
 * The event-booking notices in the installed app (#3152): the people on a
 * booking hear that they were booked, that it changed or that it was
 * cancelled, whatever the calendar's e-mails, and never the person who did it.
 *
 * @covers \FreeFormCertificate\Audience\AudienceAppPush
 */
class AudienceAppPushTest extends TestCase {

	use \Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;

	/** @var mixed The `$wpdb` global an earlier test left, restored afterwards. */
	private $wpdb_backup;

	/** @var bool Whether `$wpdb` was set before this test. */
	private bool $had_wpdb = false;

	/**
	 * The tables each query read, in order.
	 *
	 * @var list<string>
	 */
	private array $read = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		// The booking reader looks for a cached booking first (#3268).
		Functions\when( 'wp_cache_get' )->justReturn( false );
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_current_user_id' )->justReturn( 1 );

		$this->had_wpdb    = array_key_exists( 'wpdb', $GLOBALS );
		$this->wpdb_backup = $GLOBALS['wpdb'] ?? null;

		$wpdb         = Mockery::mock( 'wpdb' );
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			static fn( string $sql, ...$args ): string => $sql . ' -- ' . implode( ',', array_map( 'strval', $args ) )
		);
		$wpdb->shouldReceive( 'get_col' )->andReturnUsing(
			function ( string $sql ): array {
				$this->read[] = 'users';
				return array( '1', '4', '6' );
			}
		);
		$wpdb->shouldReceive( 'get_results' )->andReturnUsing(
			function (): array {
				$this->read[] = 'audiences';
				return array();
			}
		);
		$GLOBALS['wpdb'] = $wpdb;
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

	public function test_init_listens_after_the_e_mail_queue(): void {
		foreach ( array( 'created', 'changed', 'cancelled', 'overridden' ) as $method ) {
			Actions\expectAdded( 'ffc_audience_booking_' . $method )
				->once()
				->withArgs(
					static fn( $callback, $priority = 10 ): bool => array( AudienceAppPush::class, $method ) === $callback && 20 === $priority
				);
		}

		AudienceAppPush::init();
	}

	public function test_without_the_app_no_booking_is_read(): void {
		Actions\expectDone( 'site_pwa_push' )->never();

		AudienceAppPush::created( 3 );
		AudienceAppPush::changed( 3 );
		AudienceAppPush::cancelled( 3 );
		AudienceAppPush::overridden( 3 );
		$this->assertSame( array(), $this->read, 'the lookups run only while Site PWA listens' );
	}

	public function test_each_change_tells_the_people_on_the_booking_but_the_actor(): void {
		Functions\when( 'has_action' )->justReturn( 10 );
		$tags = array();
		Actions\expectDone( 'site_pwa_push' )
			->times( 5 )
			->whenHappen(
				function ( $ids, $message, $kind ) use ( &$tags ): void {
					$this->assertSame( array( 4, 6 ), $ids, 'account 1 made the change' );
					$this->assertSame( AppPush::AUDIENCE_BOOKING, $kind );
					$tags[] = $message['tag'];
				}
			);

		AudienceAppPush::created( 3 );
		AudienceAppPush::changed( 3 );
		AudienceAppPush::cancelled( 3, 'reason', array() );
		AudienceAppPush::overridden( 3, 8, 'reason', array() );
		AudienceAppPush::overridden( 3, 8, 'reason', array( '2026-12-10' ) );

		$this->assertSame(
			array( 'ffc_audience_booking-created', 'ffc_audience_booking-changed', 'ffc_audience_booking-cancelled', 'ffc_audience_booking-cancelled', 'ffc_audience_booking-changed' ),
			$tags,
			'an override that took every day cancels the booking; one that took some changes it'
		);
	}

	public function test_a_series_cancelled_together_is_told_once_on_its_lead(): void {
		Functions\when( 'has_action' )->justReturn( 10 );
		Actions\expectDone( 'site_pwa_push' )->once();

		AudienceAppPush::cancelled( 12, 'reason', array( 'series_lead' => 10 ) );
		AudienceAppPush::cancelled( 10, 'reason', array( 'series_lead' => 10 ) );
	}

	// Every space of an event cancelled together pushes once (#3348).
	public function test_every_space_of_an_event_cancelled_together_is_told_once(): void {
		Functions\when( 'has_action' )->justReturn( 10 );
		Actions\expectDone( 'site_pwa_push' )->once();

		AudienceAppPush::cancelled( 21, 'reason', array( 'group_lead' => 20, 'series_ids' => array( 20 ) ) );
		AudienceAppPush::cancelled( 20, 'reason', array( 'group_lead' => 20, 'series_ids' => array( 20 ) ) );
	}
}
