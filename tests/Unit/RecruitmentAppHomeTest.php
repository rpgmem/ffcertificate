<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use FreeFormCertificate\Recruitment\RecruitmentAppHome;

/**
 * A candidate's next recruitment call on the app's Home (#3160): the card
 * it makes, its `starts_at` read in the site's timezone, and the gates
 * that leave Home as the app handed it.
 *
 * @covers \FreeFormCertificate\Recruitment\RecruitmentAppHome
 */
class RecruitmentAppHomeTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/** @var array<string, mixed> The `ffc_settings` the stub answers. */
	private array $settings = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->settings = array(
			'date_format' => 'd/m/Y',
			'time_format' => 'H:i',
		);
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_option' )->alias(
			fn( $key, $default = false ) => 'ffc_settings' === $key ? $this->settings : $default
		);
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'America/Sao_Paulo' ) );
		Functions\when( 'admin_url' )->alias( static fn ( $path ) => 'https://example.test/wp-admin/' . $path );
		Functions\when( 'add_query_arg' )->alias( static fn ( array $args, string $url ) => $url . '?' . http_build_query( $args ) );
		Functions\when( 'wp_create_nonce' )->justReturn( 'fake-nonce' );
		Functions\when( 'wp_date' )->alias(
			static fn ( string $format, int $ts, ?\DateTimeZone $tz = null ) => ( new \DateTimeImmutable( '@' . $ts ) )->setTimezone( $tz ?? new \DateTimeZone( 'UTC' ) )->format( $format )
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * A call as RecruitmentDashboardSection::next_call() returns it.
	 *
	 * @return array{call_id: int, subject: string, notice: string, date: string, time: string}
	 */
	private function call(): array {
		return array(
			'call_id' => 55,
			'subject' => 'Mathematics',
			'notice'  => 'Temporary teachers',
			'date'    => '2026-12-20',
			'time'    => '09:30:00',
		);
	}

	public function test_a_call_becomes_a_next_candidate_with_the_calendar_file_and_the_screen(): void {
		$card = RecruitmentAppHome::card( $this->call() );

		$this->assertIsArray( $card );
		$this->assertSame( 'Recruitment call: Mathematics', $card['title'] );
		$this->assertSame( 'Temporary teachers · 20/12/2026 · 09:30', $card['meta'] );
		// 09:30 in São Paulo (UTC-3) is 12:30 UTC.
		$this->assertSame( ( new \DateTimeImmutable( '2026-12-20 12:30:00', new \DateTimeZone( 'UTC' ) ) )->getTimestamp(), $card['starts_at'] );
		$this->assertSame(
			'https://example.test/wp-admin/admin-post.php?action=ffc_recruitment_call_ics&call=55&_wpnonce=fake-nonce',
			$card['actions'][0]['url']
		);
		$this->assertTrue( $card['actions'][0]['primary'] );
		$this->assertSame( 'recruitment', $card['actions'][1]['screen'] );
	}

	public function test_no_call_makes_no_card(): void {
		$this->assertNull( RecruitmentAppHome::card( null ) );
		$this->assertNull( RecruitmentAppHome::card( array( 'call_id' => 0 ) + $this->call() ) );
	}

	public function test_home_is_left_as_handed_for_another_contract_a_visitor_or_a_disabled_module(): void {
		$home = array( 'next' => array( array( 'title' => 'Other plugin' ) ) );
		$user = new \WP_User( 7 );

		$this->assertSame( $home, RecruitmentAppHome::feed( $home, $user, 2 ), 'another contract version' );
		$this->assertSame( $home, RecruitmentAppHome::feed( $home, new \WP_User( 0 ), 1 ), 'a visitor' );
		$this->assertSame( 'not an array', RecruitmentAppHome::feed( 'not an array', $user, 1 ) );

		$this->settings[ \FreeFormCertificate\Core\SettingsReader::module_option_key( 'recruitment' ) ] = false;
		$this->assertSame( $home, RecruitmentAppHome::feed( $home, $user, 1 ), 'the module is off' );
	}

	public function test_hooking_registers_the_home_filter_with_three_arguments(): void {
		Functions\expect( 'add_filter' )->once()->with( 'site_pwa_home', array( RecruitmentAppHome::class, 'feed' ), 10, 3 );

		RecruitmentAppHome::init();
		$this->addToAssertionCount( 1 );
	}
}
