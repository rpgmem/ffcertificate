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

	public function test_no_new_file_outside_the_data_layer_uses_wpdb(): void {
		$current = self::outside_users();

		if ( getenv( 'FFC_UPDATE_DIRECT_WPDB_BASELINE' ) ) {
			$this->assertNotEmpty( $current, 'Refusing to write an empty register: the scan found no use at all.' );
			$body = "<?php\n/**\n * Files outside the data layer that use \$wpdb (#3030) — generated.\n"
				. " * Regenerate: FFC_UPDATE_DIRECT_WPDB_BASELINE=1 vendor/bin/phpunit --filter DataLayerWpdb\n"
				. " * A file not listed here that uses \$wpdb fails; a listed one that stopped fails until removed.\n */\n\nreturn array(\n";
			foreach ( $current as $path ) {
				$body .= "\t'" . $path . "',\n";
			}
			$body .= ");\n";
			file_put_contents( self::BASELINE_FILE, $body );
			$this->markTestSkipped( 'Direct-wpdb register regenerated (' . count( $current ) . ' files).' );
		}

		$this->assertFileExists( self::BASELINE_FILE, 'Run with FFC_UPDATE_DIRECT_WPDB_BASELINE=1 to generate the register.' );
		/** @var list<string> $baseline */
		$baseline = require self::BASELINE_FILE;

		$this->assertSame(
			array(),
			array_values( array_diff( $current, $baseline ) ),
			"A file outside the data layer now uses \$wpdb:\n  " . implode( "\n  ", array_diff( $current, $baseline ) )
			. "\nMove the query to the module's Reader or Writer (a transaction: Core\\DatabaseTransaction)."
		);
		$this->assertSame(
			array(),
			array_values( array_diff( $baseline, $current ) ),
			"A file no longer uses \$wpdb — tighten the register:\n  " . implode( "\n  ", array_diff( $baseline, $current ) )
			. "\nRegenerate: FFC_UPDATE_DIRECT_WPDB_BASELINE=1 vendor/bin/phpunit --filter DataLayerWpdb"
		);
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
