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

		$this->assertNotEmpty( LegacyClassNames::map(), 'The map must list the moved classes.' );

		foreach ( LegacyClassNames::map() as $old_name => $new_name ) {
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

	/**
	 * No plugin code still names a class by the name it had before it moved.
	 *
	 * The bridge keeps an old name working for a third party; inside the plugin
	 * an old name is a reference the move missed, which only shows up as a
	 * deprecation notice on whatever screen reaches it. Templates are code
	 * too -- the first miss was one.
	 */
	public function test_no_plugin_code_names_a_class_by_its_old_name(): void {
		$root     = dirname( __DIR__, 2 );
		$bridge   = realpath( $root . '/includes/core/class-ffc-legacy-class-names.php' );
		$scanned  = 0;
		$stale    = array();
		$patterns = array();
		foreach ( array_keys( LegacyClassNames::map() ) as $old_name ) {
			// The name as PHP source writes it: one backslash between segments.
			$patterns[ $old_name ] = '/(?<![A-Za-z0-9_\\\\])\\\\?' . preg_quote( $old_name, '/' ) . '(?![A-Za-z0-9_])/';
		}

		foreach ( array( 'includes', 'templates' ) as $dir ) {
			$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/' . $dir, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $files as $file ) {
				if ( 'php' !== $file->getExtension() || realpath( $file->getPathname() ) === $bridge ) {
					continue;
				}
				++$scanned;
				$code = '';
				foreach ( token_get_all( (string) file_get_contents( $file->getPathname() ) ) as $token ) {
					if ( is_array( $token ) && in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
						continue;
					}
					$code .= is_array( $token ) ? $token[1] : $token;
				}
				foreach ( $patterns as $old_name => $pattern ) {
					if ( preg_match( $pattern, $code ) ) {
						$stale[] = substr( $file->getPathname(), strlen( $root ) + 1 ) . ' names ' . $old_name;
					}
				}
			}
		}

		// Self-check: an independent recount by another traversal, so a scan that
		// stopped reading files cannot report the tree clean.
		$recount = static function ( string $dir ) use ( &$recount, $bridge ): int {
			$count = 0;
			foreach ( (array) scandir( $dir ) as $entry ) {
				if ( '.' === $entry || '..' === $entry ) {
					continue;
				}
				$path = $dir . '/' . $entry;
				if ( is_dir( $path ) ) {
					$count += $recount( $path );
				} elseif ( str_ends_with( $entry, '.php' ) && realpath( $path ) !== $bridge ) {
					++$count;
				}
			}
			return $count;
		};
		$this->assertSame( $recount( $root . '/includes' ) + $recount( $root . '/templates' ), $scanned, 'The scan must read every PHP file under includes/ and templates/.' );

		// Canary: the pattern finds a qualified and a fully qualified use, and
		// leaves a longer name that merely starts with the old one alone.
		$canary = $patterns['FreeFormCertificate\\SelfScheduling\\CalendarSessions'];
		$this->assertSame( 1, preg_match( $canary, '<?php echo \\FreeFormCertificate\\SelfScheduling\\CalendarSessions::MAX_NAME;' ) );
		$this->assertSame( 1, preg_match( $canary, '<?php use FreeFormCertificate\\SelfScheduling\\CalendarSessions;' ) );
		$this->assertSame( 0, preg_match( $canary, '<?php \\FreeFormCertificate\\SelfScheduling\\CalendarSessionsHelper::x();' ) );

		$this->assertSame( array(), $stale, 'Use the class\'s new name; the old one is for code outside the plugin.' );
	}
}
