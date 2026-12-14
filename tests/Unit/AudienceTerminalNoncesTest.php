<?php
/**
 * Where a terminal request's nonce is spent (#3272).
 *
 * @package FreeFormCertificate\Tests\Unit
 */

declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Audience\AudienceTerminalNonces;
use PHPUnit\Framework\TestCase;

/**
 * @covers \FreeFormCertificate\Audience\AudienceTerminalNonces
 */
class AudienceTerminalNoncesTest extends TestCase {

	private const WINDOW = 300;

	private const NOW = 1800000000;

	private const KEY = '0123456789abcdef0123456789abcdef';

	/**
	 * The uploads directory of the test.
	 *
	 * @var string
	 */
	private string $uploads = '';

	/**
	 * Stored transients.
	 *
	 * @var array<string, mixed>
	 */
	private array $transients = array();

	/**
	 * Keys the object cache holds.
	 *
	 * @var array<string, mixed>
	 */
	private array $cache = array();

	/**
	 * Whether a persistent object cache is in use.
	 *
	 * @var bool
	 */
	private bool $external = false;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->uploads    = sys_get_temp_dir() . '/ffc-nonces-' . bin2hex( random_bytes( 6 ) );
		$this->transients = array();
		$this->cache      = array();
		$this->external   = false;
		mkdir( $this->uploads );

		Functions\when( 'wp_using_ext_object_cache' )->alias( fn() => $this->external );
		Functions\when( 'wp_cache_add' )->alias(
			function ( $key, $value, $group ) {
				if ( isset( $this->cache[ $group . ':' . $key ] ) ) {
					return false;
				}
				$this->cache[ $group . ':' . $key ] = $value;
				return true;
			}
		);
		Functions\when( 'wp_upload_dir' )->alias( fn() => array( 'basedir' => $this->uploads, 'error' => false ) );
		Functions\when( 'untrailingslashit' )->alias( static fn( $path ) => rtrim( (string) $path, '/\\' ) );
		Functions\when( 'wp_mkdir_p' )->alias( static fn( $dir ) => is_dir( $dir ) || mkdir( $dir, 0755, true ) );
		Functions\when( 'wp_delete_file' )->alias( static fn( $file ) => unlink( $file ) );
		Functions\when( 'get_transient' )->alias( fn( $key ) => $this->transients[ $key ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( $key, $value ) {
				$this->transients[ $key ] = $value;
				return true;
			}
		);
	}

	protected function tearDown(): void {
		$this->remove( $this->uploads );
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Delete a directory tree.
	 *
	 * @param string $path Path.
	 * @return void
	 */
	private function remove( string $path ): void {
		if ( ! file_exists( $path ) ) {
			return;
		}
		if ( is_dir( $path ) && ! is_link( $path ) ) {
			foreach ( array_diff( (array) scandir( $path ), array( '.', '..' ) ) as $entry ) {
				$this->remove( $path . '/' . $entry );
			}
			rmdir( $path );
			return;
		}
		unlink( $path );
	}

	/**
	 * The bucket directories that exist.
	 *
	 * @return list<string>
	 */
	private function buckets(): array {
		$dirs = glob( $this->uploads . '/' . AudienceTerminalNonces::DIRECTORY . '/*', GLOB_ONLYDIR );
		$dirs = array_map( 'basename', false === $dirs ? array() : $dirs );
		sort( $dirs );
		return $dirs;
	}

	public function test_a_nonce_is_spent_once_as_a_file(): void {
		$this->assertTrue( AudienceTerminalNonces::spend( self::KEY, self::NOW, self::NOW, self::WINDOW ) );
		$this->assertFalse( AudienceTerminalNonces::spend( self::KEY, self::NOW, self::NOW + 60, self::WINDOW ), 'a replay' );
		$this->assertTrue( AudienceTerminalNonces::spend( 'ffffffffffffffffffffffffffffffff', self::NOW, self::NOW, self::WINDOW ), 'another nonce' );

		$bucket = $this->uploads . '/' . AudienceTerminalNonces::DIRECTORY . '/' . intdiv( self::NOW, self::WINDOW );
		$this->assertFileExists( $bucket . '/' . self::KEY );
		$this->assertSame( array(), $this->transients, 'no row in wp_options' );
	}

	// A replay carries the signed time it was signed with, so it finds the
	// same bucket whatever the clock says now.
	public function test_a_replay_signed_near_a_bucket_edge_finds_its_file(): void {
		$signed = ( intdiv( self::NOW, self::WINDOW ) + 1 ) * self::WINDOW - 1;
		$this->assertTrue( AudienceTerminalNonces::spend( self::KEY, $signed, $signed, self::WINDOW ) );
		$this->assertFalse( AudienceTerminalNonces::spend( self::KEY, $signed, $signed + self::WINDOW, self::WINDOW ) );
	}

	public function test_the_directory_is_guarded_from_the_web(): void {
		AudienceTerminalNonces::spend( self::KEY, self::NOW, self::NOW, self::WINDOW );
		$base = $this->uploads . '/' . AudienceTerminalNonces::DIRECTORY;

		$this->assertSame( "Deny from all\n", file_get_contents( $base . '/.htaccess' ) );
		$this->assertFileExists( $base . '/index.php' );
	}

	// The first request of a new bucket deletes every bucket a request
	// inside the window can no longer map to, and keeps the rest.
	public function test_a_new_bucket_deletes_the_buckets_past_the_window(): void {
		$current = intdiv( self::NOW, self::WINDOW );
		$base    = $this->uploads . '/' . AudienceTerminalNonces::DIRECTORY;
		foreach ( array( 3, 2, 1 ) as $back ) {
			mkdir( $base . '/' . ( $current - $back ), 0755, true );
			touch( $base . '/' . ( $current - $back ) . '/' . self::KEY );
		}
		$this->assertSame( array( (string) ( $current - 3 ), (string) ( $current - 2 ), (string) ( $current - 1 ) ), $this->buckets() );

		AudienceTerminalNonces::spend( self::KEY, self::NOW, self::NOW, self::WINDOW );

		$this->assertSame( array( (string) ( $current - 1 ), (string) $current ), $this->buckets() );
	}

	// The oldest signed time still inside the window lies in the bucket
	// before the current one, so that bucket must survive.
	public function test_the_bucket_of_the_oldest_time_inside_the_window_is_kept(): void {
		$base   = $this->uploads . '/' . AudienceTerminalNonces::DIRECTORY;
		$oldest = self::NOW - self::WINDOW;
		mkdir( $base . '/' . intdiv( $oldest, self::WINDOW ), 0755, true );

		$this->assertSame( 0, AudienceTerminalNonces::prune( $base, self::NOW, self::WINDOW ) );
		$this->assertTrue( AudienceTerminalNonces::spend( self::KEY, $oldest, self::NOW, self::WINDOW ) );
		$this->assertFalse( AudienceTerminalNonces::spend( self::KEY, $oldest, self::NOW, self::WINDOW ), 'its replay' );
	}

	public function test_a_persistent_object_cache_is_used_instead_of_files(): void {
		$this->external = true;

		$this->assertTrue( AudienceTerminalNonces::spend( self::KEY, self::NOW, self::NOW, self::WINDOW ) );
		$this->assertFalse( AudienceTerminalNonces::spend( self::KEY, self::NOW, self::NOW, self::WINDOW ) );
		$this->assertSame( array(), $this->buckets() );
		$this->assertSame( array(), $this->transients );
	}

	public function test_without_an_upload_directory_the_transient_holds_it(): void {
		Functions\when( 'wp_upload_dir' )->justReturn( array( 'basedir' => $this->uploads, 'error' => 'Unable to create directory.' ) );

		$this->assertTrue( AudienceTerminalNonces::spend( self::KEY, self::NOW, self::NOW, self::WINDOW ) );
		$this->assertFalse( AudienceTerminalNonces::spend( self::KEY, self::NOW, self::NOW, self::WINDOW ) );
		$this->assertSame( array( 'ffc_terminal_nonce_' . self::KEY ), array_keys( $this->transients ) );
	}

	public function test_a_directory_that_cannot_be_made_falls_back_to_the_transient(): void {
		Functions\when( 'wp_mkdir_p' )->justReturn( false );

		$this->assertTrue( AudienceTerminalNonces::spend( self::KEY, self::NOW, self::NOW, self::WINDOW ) );
		$this->assertFalse( AudienceTerminalNonces::spend( self::KEY, self::NOW, self::NOW, self::WINDOW ) );
		$this->assertCount( 1, $this->transients );
	}

	// The uninstaller cannot load the class, so it names the directory itself.
	public function test_the_uninstaller_removes_the_same_directory(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/uninstall.php' );
		$this->assertStringContainsString( "'" . AudienceTerminalNonces::DIRECTORY . "'", $source );
	}
}
