<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Core\TerminalJoinPass;
use PHPUnit\Framework\TestCase;

/**
 * The pass a valid sign-up code turns into (#2968): it names one terminal,
 * one target and the form the sign-up is made on, lives TTL seconds and
 * cannot be edited.
 *
 * @covers \FreeFormCertificate\Core\TerminalJoinPass
 */
class TerminalJoinPassTest extends TestCase {

	private const NOW = 1800000000;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'wp_salt' )->justReturn( 'fake-salt-for-the-join-pass' );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_a_pass_names_its_terminal_and_target_until_it_expires(): void {
		$pass = TerminalJoinPass::issue( 7, 'audience_booking', 30, 12, self::NOW );
		$read = array(
			'terminal_id' => 7,
			'target_type' => 'audience_booking',
			'target_id'   => 30,
		);

		$this->assertMatchesRegularExpression( '/^7\.audience_booking\.30\.12\.' . ( self::NOW + TerminalJoinPass::TTL ) . '\.[0-9a-f]{64}$/', $pass );
		$this->assertSame( $read, TerminalJoinPass::read( $pass, 12, self::NOW ) );
		$this->assertSame( $read, TerminalJoinPass::read( $pass, 12, self::NOW + TerminalJoinPass::TTL - 1 ) );
		$this->assertNull( TerminalJoinPass::read( $pass, 12, self::NOW + TerminalJoinPass::TTL ), 'expired' );
	}

	public function test_a_projected_code_s_pass_names_no_terminal(): void {
		$pass = TerminalJoinPass::issue( 0, 'audience_booking', 30, 12, self::NOW );

		$this->assertStringStartsWith( '0.audience_booking.30.12.', $pass );
		$this->assertSame(
			array(
				'terminal_id' => 0,
				'target_type' => 'audience_booking',
				'target_id'   => 30,
			),
			TerminalJoinPass::read( $pass, 12, self::NOW ),
			'#3358'
		);
		$this->assertNull( TerminalJoinPass::read( '0' . $pass, 12, self::NOW ), 'a leading zero is not a terminal' );
	}

	public function test_a_pass_opens_no_other_form(): void {
		$pass = TerminalJoinPass::issue( 7, 'certificate_form', 12, 12, self::NOW );

		$this->assertNull( TerminalJoinPass::read( $pass, 13, self::NOW ) );
	}

	public function test_an_edited_or_foreign_pass_is_refused(): void {
		$pass = TerminalJoinPass::issue( 7, 'certificate_form', 12, 12, self::NOW );

		$this->assertNull( TerminalJoinPass::read( '8' . substr( $pass, 1 ), 12, self::NOW ), 'another terminal' );
		$later = str_replace( '.' . ( self::NOW + TerminalJoinPass::TTL ) . '.', '.' . ( self::NOW + 86400 ) . '.', $pass );
		$this->assertNull( TerminalJoinPass::read( $later, 12, self::NOW ), 'a longer life' );
		$other = str_replace( '.certificate_form.12.12.', '.certificate_form.12.13.', $pass );
		$this->assertNull( TerminalJoinPass::read( $other, 13, self::NOW ), 'another form' );
		$this->assertNull( TerminalJoinPass::read( '', 12, self::NOW ) );
		$this->assertNull( TerminalJoinPass::read( 'not a pass', 12, self::NOW ) );

		Functions\when( 'wp_salt' )->justReturn( 'fake-salt-of-another-site' );
		$this->assertNull( TerminalJoinPass::read( $pass, 12, self::NOW ), 'signed by another site' );
	}
}
