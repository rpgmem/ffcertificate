<?php
/**
 * Direct `$wpdb` use outside the data layer only shrinks (#3030).
 *
 * A Reader or Writer is where the plugin talks to its tables: it shares a cache
 * group across reads and writes, and a test replaces it with one alias mock. A
 * service that sends its own SQL mixes the rule with the storage, is testable
 * only through a `$wpdb` double, and bypasses the Reader's cache. Nothing
 * stopped that from spreading, so the files outside the data layer that still
 * use `$wpdb` are frozen in `tests/fixtures/direct-wpdb-baseline.php`, compared
 * exactly both ways: a new one fails, and one that stopped asks to be removed.
 *
 * EVERY ENTRY SAYS WHY IT STAYS (#3050), opening with one of the three kinds in
 * `KINDS`, so the register reads as a list of decisions rather than a list of
 * debt. A file that is debt does not belong in it: move its query to the
 * Reader. An entry without a known kind fails, and the regeneration keeps the
 * written reasons and refuses a new file that has none.
 *
 * THE DATA LAYER is named by what a file is, never by a list of exceptions: a
 * `*Reader`, `*Writer`, `*Repository`, `*Query` or `*Activator`, anything under
 * `includes/migrations/`, and the three Core pieces every repository is built
 * on. A use is the `$wpdb` variable followed by `->` in code, so a comment or a
 * string that names it is not one. It sees presence, never truth: a repository
 * reached through `self::db()` is the same connection and does not count, which
 * is the shape the data layer uses on purpose.
 *
 * SELF-CHECK: the register is non-empty and compared exactly, so a scan that
 * reads half the tree loses entries and fails (`CLAUDE.md` "The guards",
 * shape 1); a canary pins what counts as a use.
 *
 * Regenerate after an intentional change:
 *   FFC_UPDATE_DIRECT_WPDB_BASELINE=1 vendor/bin/phpunit --filter DataLayerWpdb
 *
 * @package FreeFormCertificate\Tests\Unit
 */

declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * @coversNothing
 */
final class DataLayerWpdbTest extends TestCase {

	private const BASELINE_FILE = __DIR__ . '/../fixtures/direct-wpdb-baseline.php';

	/**
	 * Why a file outside the data layer may still use `$wpdb`, by kind.
	 *
	 * @var array<string, string>
	 */
	public const KINDS = array(
		'data-layer'      => 'owns its table, but its name is not one the guard reads; the fix is a rename, made when a PR already touches the file',
		'cross-module'    => 'one operation reads or writes several modules\' tables, so splitting it across Readers would add module-boundary edges',
		'wordpress-table' => 'a WordPress core table, or its meta keys, with no API for the job',
	);

	/** A file is the data layer when its name says it is one of these. */
	private const DATA_LAYER_NAME = '/-(reader|writer|repository|query|activator)\.php$/';

	/** The Core pieces the repositories are built on, by path. */
	private const DATA_LAYER_FILES = array(
		'includes/core/class-ffc-database-transaction.php',
		'includes/core/class-ffc-database-helper-trait.php',
		'includes/core/class-ffc-static-repository-trait.php',
	);

	/**
	 * Whether a source uses `$wpdb` in code.
	 *
	 * @param string $source PHP source.
	 * @return bool
	 */
	public static function uses_wpdb( string $source ): bool {
		$tokens = token_get_all( $source );
		$count  = count( $tokens );
		for ( $i = 0; $i < $count; $i++ ) {
			if ( ! is_array( $tokens[ $i ] ) || T_VARIABLE !== $tokens[ $i ][0] || '$wpdb' !== $tokens[ $i ][1] ) {
				continue;
			}
			$next = $i + 1;
			while ( $next < $count && is_array( $tokens[ $next ] ) && T_WHITESPACE === $tokens[ $next ][0] ) {
				++$next;
			}
			if ( $next < $count && is_array( $tokens[ $next ] ) && T_OBJECT_OPERATOR === $tokens[ $next ][0] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Files outside the data layer that use `$wpdb`.
	 *
	 * @return list<string> Repository-relative paths, sorted.
	 */
	public static function outside_users(): array {
		$root  = dirname( __DIR__, 2 );
		$found = array();
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/includes', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			$relative = substr( $file->getPathname(), strlen( $root ) + 1 );
			if ( preg_match( self::DATA_LAYER_NAME, $relative ) || 0 === strpos( $relative, 'includes/migrations/' ) || in_array( $relative, self::DATA_LAYER_FILES, true ) ) {
				continue;
			}
			if ( self::uses_wpdb( (string) file_get_contents( $file->getPathname() ) ) ) {
				$found[] = $relative;
			}
		}
		sort( $found );
		return $found;
	}

	/**
	 * The register: file => reason.
	 *
	 * @return array<string, string>
	 */
	private static function register(): array {
		/** @var array<string, string> $register */
		$register = require self::BASELINE_FILE;
		return $register;
	}

	/**
	 * Whether a reason opens with a known kind and says something after it.
	 *
	 * @param string $reason The register's reason.
	 * @return bool
	 */
	public static function is_reason( string $reason ): bool {
		if ( 1 !== preg_match( '/^([a-z-]+): (.+)$/', $reason, $m ) ) {
			return false;
		}
		return isset( self::KINDS[ $m[1] ] ) && strlen( trim( $m[2] ) ) >= 15;
	}

	public function test_no_new_file_outside_the_data_layer_uses_wpdb(): void {
		$current = self::outside_users();

		$this->assertFileExists( self::BASELINE_FILE, 'The register is written by hand: add each file with its reason.' );
		$register = self::register();

		if ( getenv( 'FFC_UPDATE_DIRECT_WPDB_BASELINE' ) ) {
			$this->assertNotEmpty( $current, 'Refusing to write an empty register: the scan found no use at all.' );
			$unreasoned = array_values( array_diff( $current, array_keys( $register ) ) );
			$this->assertSame(
				array(),
				$unreasoned,
				"Refusing to write a file without its reason. Move its query to the Reader, or add it by hand with one of the kinds:\n  "
				. implode( "\n  ", $unreasoned )
			);
			$body = (string) preg_replace( '/^return array\(.*\z/ms', '', (string) file_get_contents( self::BASELINE_FILE ) ) . "return array(\n";
			foreach ( $current as $path ) {
				$body .= "\t" . var_export( $path, true ) . ' => ' . var_export( $register[ $path ], true ) . ",\n";
			}
			$body .= ");\n";
			file_put_contents( self::BASELINE_FILE, $body );
			$this->markTestSkipped( 'Direct-wpdb register regenerated (' . count( $current ) . ' files).' );
		}

		$listed = array_keys( $register );
		$this->assertSame(
			array(),
			array_values( array_diff( $current, $listed ) ),
			"A file outside the data layer now uses \$wpdb:\n  " . implode( "\n  ", array_diff( $current, $listed ) )
			. "\nMove the query to the module's Reader or Writer (a transaction: Core\\DatabaseTransaction)."
		);
		$this->assertSame(
			array(),
			array_values( array_diff( $listed, $current ) ),
			"A file no longer uses \$wpdb — tighten the register:\n  " . implode( "\n  ", array_diff( $listed, $current ) )
			. "\nRegenerate: FFC_UPDATE_DIRECT_WPDB_BASELINE=1 vendor/bin/phpunit --filter DataLayerWpdb"
		);
	}

	/**
	 * Every entry names its kind and says why (#3050).
	 */
	public function test_every_entry_says_why_it_stays(): void {
		$register = self::register();
		$this->assertNotEmpty( $register );

		$bad = array();
		foreach ( $register as $path => $reason ) {
			if ( ! is_string( $reason ) || ! self::is_reason( $reason ) ) {
				$bad[] = $path;
			}
		}
		$this->assertSame(
			array(),
			$bad,
			"These entries have no reason of a known kind (" . implode( ', ', array_keys( self::KINDS ) ) . "):\n  " . implode( "\n  ", $bad )
		);
	}

	/**
	 * What a reason is: a known kind, a colon, and a sentence.
	 */
	public function test_a_reason_opens_with_a_known_kind(): void {
		$this->assertTrue( self::is_reason( 'cross-module: one UNION across the submissions and appointments tables.' ) );
		$this->assertFalse( self::is_reason( 'debt: to be moved later, nobody knows when.' ), 'An unknown kind is not a reason.' );
		$this->assertFalse( self::is_reason( 'data-layer: ok' ), 'A kind needs a sentence after it.' );
		$this->assertFalse( self::is_reason( 'The query reads the options table by LIKE.' ), 'A sentence needs its kind.' );
	}

	/**
	 * What a use is: the variable followed by `->` in code, spacing allowed.
	 */
	public function test_a_use_is_the_variable_followed_by_an_arrow_in_code(): void {
		$this->assertTrue( self::uses_wpdb( '<?php $wpdb->get_var( "x" );' ) );
		$this->assertTrue( self::uses_wpdb( "<?php \$wpdb\n\t->query( 'COMMIT' );" ) );
		$this->assertFalse( self::uses_wpdb( '<?php // $wpdb->query() runs elsewhere.' ) );
		$this->assertFalse( self::uses_wpdb( '<?php /** Uses {@see $wpdb->prepare()}. */ $x = 1;' ) );
		$this->assertFalse( self::uses_wpdb( "<?php \$sql = '\$wpdb->prefix is a literal here';" ) );
		$this->assertTrue( self::uses_wpdb( '<?php $table = "{$wpdb->prefix}ffc_x";' ), 'Interpolation reads the connection, so it counts.' );
		$this->assertFalse( self::uses_wpdb( '<?php global $wpdb; $db = $wpdb;' ), 'Holding the connection is not using it here.' );
	}
}
