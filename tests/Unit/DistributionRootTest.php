<?php
/**
 * What the release zip carries at its root, held to a list (#3264).
 *
 * `release.yml` rsyncs the checkout with `--exclude-from=.distignore`, so the
 * zip is "everything except" a list. Whatever lands at the root ships unless
 * someone remembers to exclude it, and nothing said so: 6.44.0 committed nine
 * screenshots at the root, and every release after it shipped 1.8 MB of them
 * beside `.git-blame-ignore-revs`, `CODE_OF_CONDUCT.md` and
 * `phpcs-tests.xml.dist`. The staging directory itself, `build/`, sits inside
 * the checkout it copies, so the zip also carried an empty copy of its tree.
 *
 * So the root entries that survive `.distignore` are compared exactly with
 * `SHIPPED`, both ways: a new root file fails until it is either listed here
 * (it ships) or excluded there (it does not). Entries `.gitignore` keeps out
 * of a clean checkout (vendor, coverage, caches) cannot reach the zip, which
 * is built from one, so they are not read.
 *
 * What it does not see: anything below the root. A stray file inside
 * `assets/` or `includes/` still ships; the root is where loose files land.
 *
 * Dependency-free on purpose: it reads files, never runs WordPress.
 *
 * @package FreeFormCertificate\Tests\Unit
 */

declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * @coversNothing
 */
class DistributionRootTest extends TestCase {

	/**
	 * Every root entry the zip carries.
	 */
	private const SHIPPED = array(
		'LICENSE',
		'assets',
		'ffcertificate.php',
		'includes',
		'languages',
		'libs',
		'readme.txt',
		'templates',
		'uninstall.php',
	);

	/**
	 * The repository root.
	 *
	 * @return string
	 */
	private static function root(): string {
		return dirname( __DIR__, 2 );
	}

	/**
	 * The patterns of an rsync-style exclude file, comments and blanks dropped.
	 *
	 * @param string $file Path relative to the root.
	 * @return array<int, string>
	 */
	private static function rules( string $file ): array {
		$lines = file( self::root() . '/' . $file, FILE_IGNORE_NEW_LINES ) ?: array();

		return array_values(
			array_filter(
				array_map( 'trim', $lines ),
				static fn ( string $line ): bool => '' !== $line && '#' !== $line[0]
			)
		);
	}

	/**
	 * Whether a root entry is excluded by a list of patterns, the way rsync
	 * reads them: a leading slash anchors the pattern to the root, a pattern
	 * without a slash matches the name anywhere, a trailing slash is dropped.
	 *
	 * @param string             $name  Root entry.
	 * @param array<int, string> $rules Patterns.
	 * @return bool
	 */
	private static function excluded( string $name, array $rules ): bool {
		foreach ( $rules as $rule ) {
			$pattern = rtrim( $rule, '/' );
			if ( str_starts_with( $pattern, '/' ) ) {
				$pattern = substr( $pattern, 1 );
			} elseif ( str_contains( $pattern, '/' ) ) {
				continue;
			}
			if ( fnmatch( $pattern, $name ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The root entries a release zip carries.
	 *
	 * @return array<int, string>
	 */
	private static function shipped(): array {
		$distignore = self::rules( '.distignore' );
		$gitignore  = self::rules( '.gitignore' );
		$found      = array();

		foreach ( scandir( self::root() ) ?: array() as $name ) {
			if ( in_array( $name, array( '.', '..', '.git' ), true ) ) {
				continue;
			}
			if ( self::excluded( $name, $gitignore ) || self::excluded( $name, $distignore ) ) {
				continue;
			}
			$found[] = $name;
		}
		sort( $found );

		return $found;
	}

	public function test_the_zip_root_holds_exactly_the_listed_entries(): void {
		$expected = self::SHIPPED;
		sort( $expected );

		$this->assertSame(
			$expected,
			self::shipped(),
			'A root entry ships that is not listed, or a listed one is gone. List it in SHIPPED if it belongs in the plugin, or exclude it in .distignore.'
		);
	}

	public function test_the_staging_directory_is_excluded(): void {
		$workflow = (string) file_get_contents( self::root() . '/.github/workflows/release.yml' );

		$this->assertSame( 1, preg_match( '#mkdir -p "([\w.-]+)/#', $workflow, $m ), 'release.yml no longer stages in a directory this test can read.' );
		$this->assertTrue(
			self::excluded( $m[1], self::rules( '.distignore' ) ),
			"release.yml stages the zip in {$m[1]}/ inside the checkout it copies, so .distignore must exclude it or the zip carries a copy of its own tree."
		);
	}

	public function test_the_pattern_reader_on_synthetic_rules(): void {
		$rules = array( '/vendor', '/CLAUDE.md', '*.swp', '.DS_Store', 'assets/x.css', '/build/' );

		$this->assertTrue( self::excluded( 'vendor', $rules ) );
		$this->assertTrue( self::excluded( 'CLAUDE.md', $rules ) );
		$this->assertTrue( self::excluded( 'notes.swp', $rules ), 'An unanchored glob matches at the root.' );
		$this->assertTrue( self::excluded( '.DS_Store', $rules ) );
		$this->assertTrue( self::excluded( 'build', $rules ), 'A trailing slash still matches the directory.' );
		$this->assertFalse( self::excluded( 'assets', $rules ), 'A pattern with an inner slash does not reach the root entry.' );
		$this->assertFalse( self::excluded( 'vendor2', $rules ) );
		$this->assertFalse( self::excluded( 'dm.png', $rules ) );
	}
}
