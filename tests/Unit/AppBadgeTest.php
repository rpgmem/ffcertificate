<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use FreeFormCertificate\Shortcodes\AppBadge;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * The count this plugin puts on the installed app's icon (#3154): what Home
 * lists as something to do, and nothing that is only news.
 *
 * @covers \FreeFormCertificate\Shortcodes\AppBadge
 */
class AppBadgeTest extends TestCase {

	use MockeryPHPUnitIntegration;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_init_answers_site_pwas_badge_filter(): void {
		Filters\expectAdded( 'site_pwa_badge' )->once()->with( array( AppBadge::class, 'counts' ), 10, 3 );

		AppBadge::init();
	}

	public function test_forms_open_reregistrations_and_certificates_to_complete_are_counted(): void {
		$pending   = array(
			array(
				'type'  => 'confirmed',
				'title' => 'Workshop',
			),
			array(
				'type' => 'form',
				'url'  => 'https://example.test/form/',
			),
			array(
				'type' => 'form',
				'url'  => 'https://example.test/other/',
			),
			array( 'type' => 'form' ),
		);
		$campaigns = array(
			array( 'can_submit' => true ),
			array( 'can_submit' => false ),
			array(),
		);
		$complete  = array( array( 'title' => 'Course' ) );

		$this->assertSame( 4, AppBadge::tally( $pending, $campaigns, $complete ), 'two forms with a link, one open campaign and one certificate to complete' );
		$this->assertSame( 0, AppBadge::tally( array( array( 'type' => 'confirmed' ) ), array(), array() ), 'an attendance confirmed is news, not something to do' );
	}

	public function test_modules_that_are_off_count_nothing_and_read_nothing(): void {
		Functions\when( 'get_option' )->justReturn(
			array(
				'module_audiences_enabled'      => 0,
				'module_reregistration_enabled' => 0,
				'module_certificates_enabled'   => 0,
			)
		);
		Functions\expect( 'user_can' )->never();

		$this->assertSame( 0, AppBadge::waiting( 5, 1_765_000_000 ) );
	}

	public function test_another_contract_no_account_or_a_foreign_shape_leaves_the_counts_as_given(): void {
		Functions\expect( 'get_option' )->never();
		$user     = new \WP_User();
		$user->ID = 5;
		$guest    = new \WP_User();

		$this->assertSame( array( 'other' => 2 ), AppBadge::counts( array( 'other' => 2 ), $user, 2 ) );
		$this->assertSame( array( 'other' => 2 ), AppBadge::counts( array( 'other' => 2 ), $guest, 1 ) );
		$this->assertSame( array( 'other' => 2 ), AppBadge::counts( array( 'other' => 2 ), null, 1 ) );
		$this->assertSame( 'not an array', AppBadge::counts( 'not an array', $user, 1 ) );
	}

	public function test_a_count_joins_the_others_under_its_own_key(): void {
		Functions\when( 'get_option' )->justReturn(
			array(
				'module_audiences_enabled'      => 0,
				'module_reregistration_enabled' => 0,
				'module_certificates_enabled'   => 0,
			)
		);
		$user     = new \WP_User();
		$user->ID = 5;

		$this->assertSame( array( 'other' => 2, AppBadge::KEY => 0 ), AppBadge::counts( array( 'other' => 2 ), $user, AppBadge::API_VERSION ) );
	}
}
