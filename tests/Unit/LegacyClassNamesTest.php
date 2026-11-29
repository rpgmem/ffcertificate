<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Core\LegacyClassNames;
use PHPUnit\Framework\TestCase;

/**
 * The names of classes moved to break a module cycle keep resolving (#3026).
 *
 * An alias is process state: once an old name resolves it stays resolved, so
 * each old name is asked for by one test only.
 *
 * @covers \FreeFormCertificate\Core\LegacyClassNames
 * @covers \FFC_Autoloader
 */
class LegacyClassNamesTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Every entry names a class that left its file and one that loads.
	 *
	 * An old name that still had a file would never reach the bridge, and a new
	 * name with a typo would bridge to nothing, both without an error.
	 */
	public function test_every_old_name_lost_its_file_and_every_new_name_loads(): void {
		$autoloader = new \FFC_Autoloader( FFC_PLUGIN_DIR . 'includes' );
		$find       = new \ReflectionMethod( \FFC_Autoloader::class, 'find_class_file' );
		$find->setAccessible( true );

		$this->assertNotEmpty( LegacyClassNames::MAP, 'The map must list the moved classes.' );

		foreach ( LegacyClassNames::MAP as $old_name => $new_name ) {
			$this->assertNull(
				$find->invoke( $autoloader, substr( $old_name, strlen( 'FreeFormCertificate\\' ) ) ),
				$old_name . ' still has a file, so the autoloader would never hand it to the bridge.'
			);
			$this->assertTrue(
				class_exists( $new_name ) || trait_exists( $new_name ),
				$new_name . ' does not load: the old name would bridge to nothing.'
			);
		}
	}

	/**
	 * Asking for an old class name loads the new class under it, with a notice.
	 */
	public function test_an_old_class_name_resolves_through_the_autoloader_with_a_notice(): void {
		$old_name = 'FreeFormCertificate\\SelfScheduling\\CalendarSessions';
		$new_name = 'FreeFormCertificate\\Scheduling\\CalendarSessions';

		Functions\expect( '_deprecated_class' )->once()->with( $old_name, '7.0.0', $new_name );

		$this->assertTrue( class_exists( $old_name ), 'The old name must resolve through the autoloader.' );
		$this->assertSame(
			$new_name,
			( new \ReflectionClass( $old_name ) )->getName(),
			'The old name must be an alias of the class it moved to, not a copy.'
		);
	}

	/**
	 * A trait is bridged too, although class_exists() does not see one.
	 */
	public function test_an_old_trait_name_is_bridged(): void {
		$old_name = 'FreeFormCertificate\\API\\ReadRateLimitGuardTrait';
		$new_name = 'FreeFormCertificate\\Security\\ReadRateLimitGuardTrait';

		Functions\expect( '_deprecated_class' )->once()->with( $old_name, '7.0.0', $new_name );

		$this->assertTrue( LegacyClassNames::bridge( $old_name ) );
		$this->assertTrue( trait_exists( $old_name, false ), 'The old trait name must now exist.' );
	}

	/**
	 * A name the map does not hold is a plain miss, with no notice.
	 */
	public function test_an_unknown_name_is_not_bridged(): void {
		Functions\expect( '_deprecated_class' )->never();

		$this->assertFalse( LegacyClassNames::bridge( 'FreeFormCertificate\\Nowhere\\Missing' ) );
		$this->assertFalse(
			class_exists( 'FreeFormCertificate\\Nowhere\\AlsoMissing' ),
			'A class with no file and no map entry must stay unknown.'
		);
	}
}
