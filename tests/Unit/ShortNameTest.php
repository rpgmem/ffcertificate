<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use FreeFormCertificate\Core\ShortName;
use PHPUnit\Framework\TestCase;

/**
 * The short name shown where many people can read it (#2981).
 *
 * @covers \FreeFormCertificate\Core\ShortName
 */
class ShortNameTest extends TestCase {

	private function user( string $display_name ): \WP_User {
		$user               = new \WP_User( 7 );
		$user->display_name = $display_name;
		return $user;
	}

	public function test_the_first_name_and_the_initial_of_the_last(): void {
		$this->assertSame( 'Maria S.', ShortName::of( $this->user( 'Maria da Silva' ) ) );
		$this->assertSame( 'Maria', ShortName::of( $this->user( '  Maria  ' ) ), 'one word has no initial' );
		$this->assertSame( 'João É.', ShortName::of( $this->user( "João\tde Ébano" ) ), 'any whitespace splits; the initial is upper case' );
		$this->assertSame( '', ShortName::of( $this->user( '' ) ) );
	}

	public function test_a_long_name_is_cut_on_a_character_boundary(): void {
		$name = ShortName::of( $this->user( str_repeat( 'ã', 60 ) . ' Silva' ) );

		$this->assertLessThanOrEqual( ShortName::BYTES, strlen( $name ) );
		$this->assertTrue( mb_check_encoding( $name, 'UTF-8' ) );
	}
}
