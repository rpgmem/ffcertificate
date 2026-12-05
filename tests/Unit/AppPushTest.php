<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use FreeFormCertificate\Core\AppPush;
use PHPUnit\Framework\TestCase;

/**
 * Push notifications to the installed app (#3093): the kinds declared to
 * Site PWA, the one action every send goes through, and messages that say
 * where to look without naming anyone.
 *
 * @covers \FreeFormCertificate\Core\AppPush
 */
class AppPushTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'trailingslashit' )->alias( static fn( $s ) => rtrim( (string) $s, '/' ) . '/' );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_init_declares_the_kinds_on_site_pwas_filter(): void {
		AppPush::init();
		$this->assertNotFalse( has_filter( 'site_pwa_push_types', array( AppPush::class, 'types' ) ) );
	}

	public function test_the_areas_are_declared_on_by_default_and_the_device_notice_is_not(): void {
		$types = AppPush::types( array( 'other_plugin' => array( 'label' => 'Kept' ) ) );

		$this->assertSame( array( 'label' => 'Kept' ), $types['other_plugin'], 'another plugin\'s kind is kept' );
		$kinds = array( AppPush::RECRUITMENT_CALL, AppPush::APPOINTMENT_REMINDER, AppPush::REREGISTRATION_DEADLINE, AppPush::AUDIENCE_BOOKING, AppPush::CERTIFICATE, AppPush::ANNOUNCEMENT );
		$this->assertCount( count( $kinds ) + 1, $types, 'one switch per area, and nothing else (#3152)' );
		foreach ( $kinds as $kind ) {
			$this->assertArrayHasKey( $kind, $types );
			$this->assertTrue( $types[ $kind ]['default'], $kind . ' is on until the person switches it off' );
			$this->assertNotSame( '', $types[ $kind ]['label'] );
		}
		$this->assertSame( 'Appointments', $types[ AppPush::APPOINTMENT_REMINDER ]['label'], 'the area only (#3100)' );
		$this->assertSame( 'Reregistration', $types[ AppPush::REREGISTRATION_DEADLINE ]['label'] );
		$this->assertStringContainsString( 'approved, cancelled or leaves the waiting list', $types[ AppPush::APPOINTMENT_REMINDER ]['description'] );
		$this->assertSame( 'Certificates', $types[ AppPush::CERTIFICATE ]['label'] );
		$this->assertArrayNotHasKey( AppPush::PRESENCE_DEVICE, $types, 'a security signal no switch should hide' );
		$this->assertSame( 'not an array', AppPush::types( 'not an array' ) );
	}

	public function test_without_site_pwa_nothing_is_sent(): void {
		Actions\expectDone( 'site_pwa_push' )->never();
		$this->assertFalse( AppPush::listening() );
		$this->assertSame( 0, AppPush::send( AppPush::RECRUITMENT_CALL, array( 3 ) ) );
	}

	public function test_a_send_hands_the_accounts_the_message_and_the_kind_to_site_pwa(): void {
		add_action( 'site_pwa_push', '__return_null', 10, 3 );
		Actions\expectDone( 'site_pwa_push' )
			->once()
			->with(
				array( 7, 9 ),
				\Mockery::on(
					static fn( $message ): bool => is_array( $message )
						&& 'New recruitment call' === $message['title']
						&& AppPush::RECRUITMENT_CALL === $message['tag']
						&& '' === $message['url']
				),
				AppPush::RECRUITMENT_CALL
			);

		$this->assertTrue( AppPush::listening() );
		$this->assertSame( 2, AppPush::send( AppPush::RECRUITMENT_CALL, array( 7, '9', 0, -1, 7 ) ), 'ids are integers, positive and once each' );
	}

	public function test_no_account_or_an_unknown_kind_sends_nothing(): void {
		add_action( 'site_pwa_push', '__return_null', 10, 3 );
		Actions\expectDone( 'site_pwa_push' )->never();

		$this->assertSame( 0, AppPush::send( AppPush::APPOINTMENT_REMINDER, array( 0 ) ) );
		$this->assertSame( 0, AppPush::send( AppPush::APPOINTMENT_REMINDER, array() ) );
		$this->assertSame( 0, AppPush::send( 'ffc_unknown', 5 ) );
	}

	public function test_every_message_says_where_to_look_and_opens_its_screen(): void {
		$this->assertSame( array_keys( AppPush::SCREENS ), array_keys( AppPush::events() ), 'every kind lists its events' );
		$titles = array();
		foreach ( AppPush::events() as $kind => $events ) {
			foreach ( $events as $event ) {
				$label   = $kind . '|' . $event;
				$message = AppPush::message( $kind, $event );
				$this->assertIsArray( $message, $label );
				$this->assertNotSame( '', $message['title'] );
				$this->assertStringContainsStringIgnoringCase( 'open the app', $message['body'], $label );
				$this->assertLessThanOrEqual( 80, strlen( $message['title'] ), 'Site PWA cuts a title at 80 characters' );
				$this->assertLessThanOrEqual( 240, strlen( $message['body'] ), 'and a body at 240' );
				$this->assertDoesNotMatchRegularExpression( '/\{\{|%s|%d/', $message['title'] . $message['body'], 'a fixed text: nothing personal is filled in' );
				$this->assertSame( '' === $event ? $kind : $kind . '-' . $event, $message['tag'], 'one notice per event replaces the last of its kind' );
				$titles[] = $message['title'];
			}
		}
		$this->assertSame( $titles, array_unique( $titles ), 'each event says something of its own' );
		$this->assertNull( AppPush::message( 'ffc_unknown' ) );
		$this->assertNull( AppPush::message( AppPush::CERTIFICATE, 'promoted' ), 'an event its kind does not have' );
	}

	public function test_an_event_reaches_site_pwa_in_the_message_tag_and_the_kind_stays_the_area(): void {
		add_action( 'site_pwa_push', '__return_null', 10, 3 );
		Actions\expectDone( 'site_pwa_push' )
			->once()
			->with(
				array( 4 ),
				\Mockery::on( static fn( $message ): bool => is_array( $message ) && 'ffc_certificate-issued' === $message['tag'] ),
				AppPush::CERTIFICATE
			);

		$this->assertSame( 1, AppPush::send( AppPush::CERTIFICATE, 4, AppPush::EVENT_ISSUED ) );
	}

	public function test_a_screen_address_comes_from_site_pwa(): void {
		$this->assertSame( '', AppPush::screen_url( 'recruitment', '\\Nowhere\\Routes' ), 'without Site PWA the app opens its home' );
		$this->assertSame( 'https://example.test/app/s/recruitment/', AppPush::screen_url( 'recruitment', AppPushRoutesDouble::class ) );
		$this->assertSame( array( 'recruitment', 'calendar', 'reregistration', 'presence', 'calendar', 'certificates', 'messages' ), array_values( AppPush::SCREENS ) );
	}
}

/**
 * Stands in for `SitePwa\App\Routes`.
 */
final class AppPushRoutesDouble {

	/**
	 * The address of a route.
	 *
	 * @param string $route Route name.
	 * @return string
	 */
	public static function url( string $route ): string {
		return 'home' === $route ? 'https://example.test/app' : '';
	}
}
