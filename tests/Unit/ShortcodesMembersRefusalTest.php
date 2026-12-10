<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use FreeFormCertificate\Frontend\Shortcodes;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * What a members-only certificate form shows in its own place (#3210): the
 * form for a member, a way to sign in for a visitor, and for anyone else a
 * refusal that names no audience.
 *
 * @covers \FreeFormCertificate\Frontend\Shortcodes::members_refusal
 */
class ShortcodesMembersRefusalTest extends TestCase {

	use MockeryPHPUnitIntegration;

	private const CONFIG = array(
		'restrictions'         => array( 'audience' => '1' ),
		'restricted_audiences' => array( 3 ),
	);

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( 'get_permalink' )->justReturn( 'https://example.com/course/' );
		Functions\when( 'wp_login_url' )->alias( static fn( $to ) => 'https://example.com/login?redirect_to=' . $to );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_a_member_gets_the_form(): void {
		Filters\expectApplied( 'ffc_form_audience_member' )->andReturn( true );

		$this->assertSame( '', Shortcodes::members_refusal( 40, self::CONFIG, 15 ) );
	}

	public function test_an_unrestricted_form_is_always_drawn(): void {
		$this->assertSame( '', Shortcodes::members_refusal( 40, array(), 0 ) );
	}

	public function test_a_visitor_is_sent_to_sign_in_and_back(): void {
		$html = Shortcodes::members_refusal( 40, self::CONFIG, 0 );

		$this->assertStringContainsString( 'id="ffc-form-40"', $html );
		$this->assertStringContainsString( 'This form is for registered members. Sign in to fill it in.', $html );
		$this->assertStringContainsString( 'href="https://example.com/login?redirect_to=https://example.com/course/"', $html );
		$this->assertStringContainsString( 'Sign in', $html );
	}

	public function test_a_non_member_is_refused_without_the_audience_being_named(): void {
		Filters\expectApplied( 'ffc_form_audience_member' )->andReturn( false );

		$html = Shortcodes::members_refusal( 40, self::CONFIG, 15 );

		$this->assertStringContainsString( 'This form is not available to your account.', $html );
		$this->assertStringNotContainsString( 'login', $html, 'A signed-in account is not asked to sign in.' );
	}
}
