<?php
/**
 * Audience Terminal Nonces
 *
 * Where a terminal request's nonce is spent (#3272).
 *
 * @package FreeFormCertificate\Audience
 * @since 7.6.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Records that a nonce was used, and answers whether it had been.
 *
 * Every signed terminal request spends one, and a terminal asks for its
 * schedule every minute, so where they are kept matters. A transient wrote
 * two rows to `wp_options` per request, read before it wrote, which two
 * simultaneous requests could both pass, and left the rows until WordPress
 * swept expired transients once a day. In order of preference:
 *
 * 1. A persistent object cache, through `wp_cache_add()`, which adds only a
 *    key that is absent, atomically, and is shared between servers.
 * 2. An empty file under uploads, created with `fopen( …, 'x' )`, which
 *    fails when the file exists, atomically. Files sit in buckets named by
 *    the signed time divided by the window, so a replay, which carries the
 *    same signed time, finds the same path; the first request of a bucket
 *    deletes the buckets no request inside the window can map to.
 * 3. The transient, where the directory cannot be written.
 *
 * A site served by several machines without a shared upload directory and
 * without an object cache only refuses a replay sent to the machine that
 * saw the original.
 */
final class AudienceTerminalNonces {

	/** Directory under uploads, also named in `uninstall.php`. */
	public const DIRECTORY = 'ffc-terminal-nonces';

	/** Object cache group. */
	private const CACHE_GROUP = 'ffc_terminal_nonces';

	/** Transient prefix of the fallback, the one the nonces used before. */
	private const TRANSIENT_PREFIX = 'ffc_terminal_nonce_';

	/**
	 * Spend a nonce: true the first time, false for a replay.
	 *
	 * @param string $key    32 hex characters naming the terminal and the nonce.
	 * @param int    $signed The time the request was signed, already inside the window.
	 * @param int    $now    Unix time.
	 * @param int    $window Seconds a signed time may be from the clock.
	 * @return bool
	 */
	public static function spend( string $key, int $signed, int $now, int $window ): bool {
		if ( wp_using_ext_object_cache() ) {
			return wp_cache_add( $key, 1, self::CACHE_GROUP, 2 * $window );
		}
		$bucket = self::bucket( $signed, $now, $window );
		if ( null !== $bucket ) {
			$path = $bucket . '/' . $key;
			if ( file_exists( $path ) ) {
				return false;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- Mode x creates the file only when it is absent, atomically, which is the whole check; a request that loses the race gets false and a warning nobody needs.
			$handle = @fopen( $path, 'x' );
			if ( false !== $handle ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the empty file the line above created.
				fclose( $handle );
				return true;
			}
			if ( file_exists( $path ) ) {
				return false;
			}
		}
		return self::spend_transient( $key, $window );
	}

	/**
	 * The directory a signed time's nonces go in, made when absent, or null
	 * when it cannot be.
	 *
	 * @param int $signed Signed time.
	 * @param int $now    Unix time.
	 * @param int $window Seconds a signed time may be from the clock.
	 * @return string|null
	 */
	private static function bucket( int $signed, int $now, int $window ): ?string {
		$base = self::base();
		if ( null === $base ) {
			return null;
		}
		$dir = $base . '/' . intdiv( $signed, $window );
		if ( is_dir( $dir ) ) {
			return $dir;
		}
		$guarded = is_dir( $base );
		if ( ! wp_mkdir_p( $dir ) ) {
			return null;
		}
		if ( ! $guarded ) {
			self::guard( $base );
		}
		self::prune( $base, $now, $window );
		return $dir;
	}

	/**
	 * The directory under uploads, or null when WordPress reports none.
	 *
	 * @return string|null
	 */
	public static function base(): ?string {
		$uploads = wp_upload_dir( null, false );
		return false !== $uploads['error'] ? null : untrailingslashit( $uploads['basedir'] ) . '/' . self::DIRECTORY;
	}

	/**
	 * Keep the web server from listing or serving the directory. The files
	 * are empty and named by a hash, so this is defence in depth.
	 *
	 * @param string $base The directory.
	 * @return void
	 */
	private static function guard( string $base ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Writes the deny rule into the plugin's own directory as it is created; WP_Filesystem is not initialised on a REST request.
		file_put_contents( $base . '/.htaccess', "Deny from all\n" );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- An empty index keeps a server without the deny rule from listing the directory.
		file_put_contents( $base . '/index.php', "<?php\n// Silence is golden.\n" );
	}

	/**
	 * Delete the buckets every signed time of which is now outside the
	 * window, so a request inside it can never map to them.
	 *
	 * A bucket b holds the times b*window to (b+1)*window - 1, and a valid
	 * time is at least now - window, so b is past once
	 * (b+1)*window <= now - window.
	 *
	 * @param string $base   The directory.
	 * @param int    $now    Unix time.
	 * @param int    $window Seconds a signed time may be from the clock.
	 * @return int How many buckets were deleted.
	 */
	public static function prune( string $base, int $now, int $window ): int {
		$last    = intdiv( $now, $window ) - 2;
		$deleted = 0;
		foreach ( (array) glob( $base . '/*', GLOB_ONLYDIR ) as $dir ) {
			$name = is_string( $dir ) ? basename( $dir ) : '';
			if ( 1 !== preg_match( '/^\d+$/', $name ) || (int) $name > $last ) {
				continue;
			}
			foreach ( (array) glob( $dir . '/*' ) as $file ) {
				if ( is_string( $file ) && is_file( $file ) ) {
					wp_delete_file( $file );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- Removes the plugin's own emptied bucket; two requests pruning at once race here harmlessly.
			if ( @rmdir( (string) $dir ) ) {
				++$deleted;
			}
		}
		return $deleted;
	}

	/**
	 * The fallback: a transient, as nonces were kept before.
	 *
	 * @param string $key    Nonce key.
	 * @param int    $window Seconds a signed time may be from the clock.
	 * @return bool
	 */
	private static function spend_transient( string $key, int $window ): bool {
		$name = self::TRANSIENT_PREFIX . $key;
		if ( false !== get_transient( $name ) ) {
			return false;
		}
		set_transient( $name, 1, 2 * $window );
		return true;
	}
}
