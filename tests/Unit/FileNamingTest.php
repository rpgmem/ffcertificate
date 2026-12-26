<?php
/**
 * File-naming guard (#2990).
 *
 * The autoloader finds a class by its name: `class-ffc-<kebab>.php` for a class
 * or a trait, `interface-ffc-<kebab>.php` for an interface, in the directory the
 * namespace maps to. Until #2990 it also tried four other names, so a file
 * could be named any of five ways and still load, and 32 files were: 19 in
 * `self-scheduling/` carried the module prefix their class did not, 12
 * repositories had no `class-`, and one trait the autoloader could not find at
 * all was loaded by four `require_once` lines. Nothing failed, so nothing said
 * which name was the convention.
 *
 * This guard holds every declaration under `includes/` to the one name the
 * autoloader now tries, and it blocks at zero. It reads the declarations from
 * tokens and resolves each through the autoloader itself, so a rule changed in
 * one place cannot silently disagree with the other. A view (a file under a
 * `views/` directory) declares nothing and is included by path; it is held to
 * the `ffc-` prefix instead, except the documentation topics, which are named
 * for what they explain (`DocumentationCoverageTest`).
 *
 * @package FreeFormCertificate\Tests\Unit
 */

declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * @coversNothing Its subject is the agreement between file names and the
 * autoloader across the whole of `includes/`, not one class.
 */
final class FileNamingTest extends TestCase {

	private const ROOT = __DIR__ . '/../../includes';

	private const TESTS = __DIR__ . '/..';

	/**
	 * Every non-view PHP file declares exactly one class, trait, interface or
	 * enum, and the autoloader resolves that declaration to the file itself.
	 */
	public function test_every_declaration_resolves_through_its_primary_name(): void {
		$autoloader = new \FFC_Autoloader( self::ROOT );
		$find       = new \ReflectionMethod( \FFC_Autoloader::class, 'find_class_file' );
		$find->setAccessible( true );

		$failures = array();
		foreach ( self::php_files() as $path ) {
			if ( self::is_view( $path ) ) {
				continue;
			}
			$decl = self::declarations( (string) file_get_contents( $path ) );
			$rel  = self::relative( $path );
			if ( 1 !== count( $decl['names'] ) ) {
				$failures[] = sprintf( '%s declares %d symbols (%s); one file, one declaration.', $rel, count( $decl['names'] ), implode( ', ', $decl['names'] ) );
				continue;
			}
			$fqcn = $decl['namespace'] . '\\' . $decl['names'][0];
			if ( 0 !== strpos( $fqcn, 'FreeFormCertificate\\' ) ) {
				// The autoloader class itself is the one global declaration.
				if ( 'class-ffc-autoloader.php' !== basename( $path ) ) {
					$failures[] = sprintf( '%s declares %s outside the plugin namespace.', $rel, $fqcn );
				}
				continue;
			}
			$found = $find->invoke( $autoloader, substr( $fqcn, strlen( 'FreeFormCertificate\\' ) ) );
			if ( null === $found || realpath( (string) $found ) !== realpath( $path ) ) {
				$failures[] = sprintf(
					'%s declares %s, which the autoloader resolves to %s.',
					$rel,
					$fqcn,
					null === $found ? 'nothing' : self::relative( (string) $found )
				);
			}
		}

		$this->assertSame( array(), $failures, "Name the file for what it declares (class-ffc-<kebab>.php, or interface-ffc-<kebab>.php for an interface):\n" . implode( "\n", $failures ) );
	}

	/**
	 * A view sits in a `views/` directory and carries the `ffc-` prefix; the
	 * documentation topics are the named exception.
	 */
	public function test_every_view_carries_the_prefix(): void {
		$failures = array();
		foreach ( self::php_files() as $path ) {
			if ( ! self::is_view( $path ) || false !== strpos( $path, '/views/documentation/' ) ) {
				continue;
			}
			if ( 0 !== strpos( basename( $path ), 'ffc-' ) ) {
				$failures[] = self::relative( $path );
			}
		}

		$this->assertSame( array(), $failures, 'A view is named ffc-<what-it-renders>.php.' );
	}

	/**
	 * No file under `includes/` names another plugin class file in a string:
	 * the autoloader is the only way a class loads, so a path to one is either
	 * a `require_once` that hides a name the autoloader cannot resolve, or a
	 * dead fallback behind `class_exists()` (which autoloads first). Both
	 * shapes were in the tree until #2990. Strings are read from tokens, so a
	 * comment that names a file is not one.
	 */
	public function test_no_plugin_class_file_is_named_by_path(): void {
		$failures = array();
		foreach ( self::php_files() as $path ) {
			foreach ( token_get_all( (string) file_get_contents( $path ) ) as $token ) {
				if ( is_array( $token ) && T_CONSTANT_ENCAPSED_STRING === $token[0] && self::names_a_class_file( $token[1] ) ) {
					$failures[] = self::relative( $path ) . ':' . $token[2] . ' ' . $token[1];
				}
			}
		}

		$this->assertSame( array(), $failures, "Let the autoloader load plugin classes:\n" . implode( "\n", $failures ) );
	}

	/**
	 * The path matcher catches both shapes #2990 removed and leaves a
	 * WordPress core path, a vendored library and a view alone.
	 */
	public function test_the_path_matcher_draws_the_line_where_the_tree_needs_it(): void {
		$this->assertTrue( self::names_a_class_file( "'includes/user-dashboard/class-ffc-user-manager.php'" ) );
		$this->assertTrue( self::names_a_class_file( "'/class-ffc-recruitment-rest-support-trait.php'" ) );
		$this->assertFalse( self::names_a_class_file( "'wp-admin/includes/class-wp-list-table.php'" ) );
		$this->assertFalse( self::names_a_class_file( "'libs/php/chillerlan/php-qrcode/src/QRCode.php'" ) );
		$this->assertFalse( self::names_a_class_file( "'ffc-tab-modules.php'" ) );
	}

	private static function names_a_class_file( string $literal ): bool {
		return 1 === preg_match( '#(?:^[\'"]|/)(?:class|interface)-ffc-[a-z0-9-]+\.php[\'"]$#', $literal );
	}

	/**
	 * Every PHP file under `tests/` declares a class, trait or interface
	 * named after the file. PHPUnit runs a test class whose name does not
	 * match its file, so a mismatch fails nothing on its own: one ran for
	 * releases as `RecruitmentRecruitmentAdjutancyRepositoryTest` (#2992).
	 * A file may also declare helpers (a stub, a spy) beside that class.
	 * `bootstrap.php` and the data under `fixtures/` declare nothing.
	 */
	public function test_every_test_file_declares_the_class_it_is_named_for(): void {
		$failures = array();
		foreach ( self::test_files() as $path ) {
			$expected = basename( $path, '.php' );
			if ( ! in_array( $expected, self::declarations( (string) file_get_contents( $path ) )['names'], true ) ) {
				$failures[] = substr( $path, strlen( (string) realpath( self::TESTS ) ) - strlen( 'tests' ) ) . " declares no {$expected}.";
			}
		}

		$this->assertSame( array(), $failures, "Name the class after its file:\n" . implode( "\n", $failures ) );
		$this->assertContains( 'FileNamingTest.php', array_map( 'basename', self::test_files() ), 'The tests/ scan no longer reaches this file.' );
	}

	/**
	 * Every PHP file under `tests/` except the bootstrap and the fixtures.
	 *
	 * @return list<string>
	 */
	private static function test_files(): array {
		$root  = (string) realpath( self::TESTS );
		$files = array();
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			$path = $file->getPathname();
			if ( 'php' !== $file->getExtension() || $root . '/bootstrap.php' === $path || 0 === strpos( $path, $root . '/fixtures/' ) ) {
				continue;
			}
			$files[] = $path;
		}
		return $files;
	}

	/**
	 * The declaration reader must see what PHP sees: a constant named
	 * NAMESPACE, `Foo::class` and an anonymous `new class` are not
	 * declarations, and a namespace token is read whole.
	 */
	public function test_the_declaration_reader_reads_the_shapes_in_the_tree(): void {
		$source = "<?php\nnamespace FreeFormCertificate\\Audience;\nfinal class AudienceThing {\n"
			. "\tconst NAMESPACE = 'ffc/v1';\n"
			. "\tpublic function x() { \$a = self::class; \$b = new class() {}; return \$a; }\n}\n";

		$this->assertSame(
			array(
				'namespace' => 'FreeFormCertificate\\Audience',
				'names'     => array( 'AudienceThing' ),
			),
			self::declarations( $source )
		);
		$this->assertSame( array( 'RecruitmentRestSupportTrait' ), self::declarations( "<?php\nnamespace X;\ntrait RecruitmentRestSupportTrait {}\n" )['names'] );
		$this->assertSame( array( 'DateSourceInterface' ), self::declarations( "<?php\nnamespace X;\ninterface DateSourceInterface {}\n" )['names'] );
	}

	/**
	 * An empty or shrunken scan must not read as clean: the iterator's file
	 * list equals an independent `scandir()` recount, and it reaches a file
	 * from each of the shapes #2990 renamed.
	 */
	public function test_the_scan_cannot_collapse_in_silence(): void {
		$scanned = self::php_files();
		sort( $scanned );

		$recount = self::scandir_recount( (string) realpath( self::ROOT ) );
		sort( $recount );

		$this->assertSame( $recount, $scanned, 'The iterator and the scandir recount disagree about which files exist.' );

		$names = array_map( 'basename', $scanned );
		foreach ( array( 'class-ffc-appointment-handler.php', 'class-ffc-submission-reader.php', 'class-ffc-recruitment-rest-support-trait.php', 'interface-ffc-date-source-interface.php', 'ffc-tab-modules.php' ) as $member ) {
			$this->assertContains( $member, $names, "The scan no longer reaches {$member}." );
		}
	}

	/**
	 * Every PHP file under `includes/`, by real path.
	 *
	 * @return list<string>
	 */
	private static function php_files(): array {
		$files    = array();
		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( (string) realpath( self::ROOT ), \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iterator as $file ) {
			if ( $file->isFile() && 'php' === $file->getExtension() && 'index.php' !== $file->getFilename() ) {
				$files[] = $file->getPathname();
			}
		}
		return $files;
	}

	/**
	 * The same population by a different traversal.
	 *
	 * @return list<string>
	 */
	private static function scandir_recount( string $dir ): array {
		$out = array();
		foreach ( (array) scandir( $dir ) as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$path = $dir . '/' . $entry;
			if ( is_dir( $path ) ) {
				$out = array_merge( $out, self::scandir_recount( $path ) );
			} elseif ( '.php' === substr( (string) $entry, -4 ) && 'index.php' !== $entry ) {
				$out[] = $path;
			}
		}
		return $out;
	}

	private static function is_view( string $path ): bool {
		return false !== strpos( $path, '/views/' );
	}

	private static function relative( string $path ): string {
		$root = (string) realpath( self::ROOT );
		$real = (string) realpath( $path );
		return 'includes' . substr( '' !== $real ? $real : $path, strlen( $root ) );
	}

	/**
	 * The namespace and the named declarations of a source file.
	 *
	 * @return array{namespace: string, names: list<string>}
	 */
	private static function declarations( string $source ): array {
		$tokens    = token_get_all( $source );
		$namespace = '';
		$names     = array();
		$count     = count( $tokens );

		for ( $i = 0; $i < $count; $i++ ) {
			if ( ! is_array( $tokens[ $i ] ) ) {
				continue;
			}
			$id = $tokens[ $i ][0];
			if ( T_NAMESPACE === $id ) {
				$next = self::next_meaningful( $tokens, $i );
				if ( null !== $next && is_array( $tokens[ $next ] ) && in_array( $tokens[ $next ][0], array( T_NAME_QUALIFIED, T_STRING ), true ) ) {
					$namespace = $tokens[ $next ][1];
				}
				continue;
			}
			if ( ! in_array( $id, array( T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM ), true ) ) {
				continue;
			}
			$prev = self::previous_meaningful( $tokens, $i );
			if ( null !== $prev && is_array( $tokens[ $prev ] ) && in_array( $tokens[ $prev ][0], array( T_DOUBLE_COLON, T_NEW ), true ) ) {
				continue;
			}
			$next = self::next_meaningful( $tokens, $i );
			if ( null !== $next && is_array( $tokens[ $next ] ) && T_STRING === $tokens[ $next ][0] ) {
				$names[] = $tokens[ $next ][1];
			}
		}

		return array(
			'namespace' => $namespace,
			'names'     => $names,
		);
	}

	/**
	 * @param array<int, mixed> $tokens Tokens.
	 */
	private static function next_meaningful( array $tokens, int $i ): ?int {
		for ( $j = $i + 1, $n = count( $tokens ); $j < $n; $j++ ) {
			if ( ! is_array( $tokens[ $j ] ) || ! in_array( $tokens[ $j ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				return $j;
			}
		}
		return null;
	}

	/**
	 * @param array<int, mixed> $tokens Tokens.
	 */
	private static function previous_meaningful( array $tokens, int $i ): ?int {
		for ( $j = $i - 1; $j >= 0; $j-- ) {
			if ( ! is_array( $tokens[ $j ] ) || ! in_array( $tokens[ $j ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				return $j;
			}
		}
		return null;
	}
}
