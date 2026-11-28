<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Core\TerminalJoinPass;
use PHPUnit\Framework\TestCase;

/**
 * The pass a valid sign-up code turns into (#2968): it names one terminal
 * and one target, lives TTL seconds and cannot be edited.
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

	public function test_a_pass_names_its_terminal_for_its_target_until_it_expires(): void {
		$pass = TerminalJoinPass::issue( 7, 'certificate_form', 12, self::NOW );

		$this->assertMatchesRegularExpression( '/^7\.certificate_form\.12\.' . ( self::NOW + TerminalJoinPass::TTL ) . '\.[0-9a-f]{64}$/', $pass );
		$this->assertSame( 7, TerminalJoinPass::terminal( $pass, 'certificate_form', 12, self::NOW ) );
		$this->assertSame( 7, TerminalJoinPass::terminal( $pass, 'certificate_form', 12, self::NOW + TerminalJoinPass::TTL - 1 ) );
		$this->assertSame( 0, TerminalJoinPass::terminal( $pass, 'certificate_form', 12, self::NOW + TerminalJoinPass::TTL ), 'expired' );
	}

	public function test_a_pass_works_for_no_other_target(): void {
		$pass = TerminalJoinPass::issue( 7, 'certificate_form', 12, self::NOW );

		$this->assertSame( 0, TerminalJoinPass::terminal( $pass, 'certificate_form', 13, self::NOW ) );
		$this->assertSame( 0, TerminalJoinPass::terminal( $pass, 'audience_booking', 12, self::NOW ) );
	}

	public function test_an_edited_or_foreign_pass_is_refused(): void {
		$pass = TerminalJoinPass::issue( 7, 'certificate_form', 12, self::NOW );

		$this->assertSame( 0, TerminalJoinPass::terminal( '8' . substr( $pass, 1 ), 'certificate_form', 12, self::NOW ), 'another terminal' );
		$later = str_replace( '.' . ( self::NOW + TerminalJoinPass::TTL ) . '.', '.' . ( self::NOW + 86400 ) . '.', $pass );
		$this->assertSame( 0, TerminalJoinPass::terminal( $later, 'certificate_form', 12, self::NOW ), 'a longer life' );
		$this->assertSame( 0, TerminalJoinPass::terminal( '', 'certificate_form', 12, self::NOW ) );
		$this->assertSame( 0, TerminalJoinPass::terminal( 'not a pass', 'certificate_form', 12, self::NOW ) );

		Functions\when( 'wp_salt' )->justReturn( 'fake-salt-of-another-site' );
		$this->assertSame( 0, TerminalJoinPass::terminal( $pass, 'certificate_form', 12, self::NOW ), 'signed by another site' );
	}
}
