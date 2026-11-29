<?php
/**
 * Naming-convention guard (#2994).
 *
 * Options, tables, AJAX actions, capabilities and cron hooks were all `ffc_`
 * long before anything checked them, and the hooks were the exception: 70 of
 * the ones the plugin fired were `ffcertificate_*` beside 25 that were
 * `ffc_*`, with nothing saying which was meant. #2994 renamed them and kept the
 * old names alive through `Core\LegacyHookNames`; this guard is what stops the
 * split from growing back.
 *
 * It reads every `do_action()` / `apply_filters()` call (and their `_ref_array`
 * forms) under `includes/` and `templates/` from tokens, resolves a hook name
 * given as a class constant, and refuses any name outside `ffc_` that is not a
 * WordPress-core or third-party hook the plugin fires on purpose, named in
 * `FOREIGN` with its reason. A call whose name it cannot read fails rather
 * than being skipped. It blocks at zero.
 *
 * @package FreeFormCertificate\Tests\Unit
 */

declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use FreeFormCertificate\Core\LegacyHookNames;
use PHPUnit\Framework\TestCase;

/**
 * @coversNothing Its subject is a convention across `includes/` and `templates/`,
 * not one class; the bridge's own behaviour is covered by
 * `test_the_bridge_calls_the_old_name_with_every_argument()` below.
 */
final class NamingConventionTest extends TestCase {

	private const REPO = __DIR__ . '/../..';

	private const FIRE = array( 'do_action', 'apply_filters', 'do_action_ref_array', 'apply_filters_ref_array' );

	/**
	 * Hooks the plugin fires that belong to someone else, by name or by the
	 * prefix of a name built at run time, with why it fires them.
	 *
	 * @var array<string, string>
	 */
	private const FOREIGN = array(
		'litespeed_control_set_nocache' => 'LiteSpeed Cache: marks a personal page uncacheable.',
		'litespeed_purge_all'          => 'LiteSpeed Cache: purged after a form change.',
		'litespeed_purge_url'          => 'LiteSpeed Cache: purges one page embedding a form.',
		'site_pwa_app_url'             => 'Site PWA: the app URL of a screen (.claude/rules/pwa-contract.md).',
	);

	public function test_every_hook_the_plugin_fires_starts_with_ffc(): void {
		$failures = array();
		foreach ( self::fire_sites() as $site ) {
			if ( null === $site['name'] ) {
				$failures[] = $site['where'] . ' fires a hook whose name this scan cannot read.';
				continue;
			}
			if ( 0 === strpos( $site['name'], 'ffc_' ) || self::is_foreign( $site['name'] ) ) {
				continue;
			}
			$failures[] = $site['where'] . ' fires ' . $site['name'] . '.';
		}

		$this->assertSame( array(), $failures, "Every hook the plugin fires starts with ffc_ (a core or third-party hook goes in FOREIGN with its reason):\n" . implode( "\n", $failures ) );
	}

	public function test_every_foreign_entry_is_still_fired(): void {
		$names = array_column( self::fire_sites(), 'name' );
		foreach ( array_keys( self::FOREIGN ) as $foreign ) {
			$fired = false;
			foreach ( $names as $name ) {
				if ( null !== $name && ( $name === $foreign || ( '_' === substr( $foreign, -1 ) && 0 === strpos( $name, $foreign ) ) ) ) {
					$fired = true;
					break;
				}
			}
			$this->assertTrue( $fired, "FOREIGN names {$foreign}, which the plugin no longer fires; drop it." );
		}
	}

	/**
	 * The bridge's lists are true: every renamed name is fired as `ffc_<name>`,
	 * filters through `apply_filters`, actions through `do_action`.
	 */
	public function test_the_bridge_lists_only_hooks_the_plugin_fires_by_kind(): void {
		$kinds = array();
		foreach ( self::fire_sites() as $site ) {
			if ( null !== $site['name'] ) {
				$kinds[ $site['name'] ][] = 0 === strpos( $site['function'], 'apply_filters' ) ? 'filter' : 'action';
			}
		}

		foreach ( LegacyHookNames::FILTERS as $name ) {
			$this->assertContains( 'filter', $kinds[ 'ffc_' . $name ] ?? array(), "ffc_{$name} is bridged as a filter but not fired as one." );
		}
		foreach ( LegacyHookNames::ACTIONS as $name ) {
			$this->assertContains( 'action', $kinds[ 'ffc_' . $name ] ?? array(), "ffc_{$name} is bridged as an action but not fired as one." );
		}
		$this->assertSame( array(), array_intersect( LegacyHookNames::FILTERS, LegacyHookNames::ACTIONS ), 'A name is bridged as both kinds.' );
	}

	/**
	 * A listener on the old name runs with every argument the new hook got,
	 * and the bridge names the new hook as the replacement.
	 */
	public function test_the_bridge_calls_the_old_name_with_every_argument(): void {
		$bridges = array();
		$calls   = array();
		\Brain\Monkey\setUp();
		try {
			\Brain\Monkey\Functions\when( 'add_filter' )->alias(
				static function ( $hook, $callback, $priority, $args ) use ( &$bridges ) {
					$bridges[ $hook ] = array( $callback, $priority, $args );
					return true;
				}
			);
			\Brain\Monkey\Functions\when( 'add_action' )->alias(
				static function ( $hook, $callback, $priority, $args ) use ( &$bridges ) {
					$bridges[ $hook ] = array( $callback, $priority, $args );
					return true;
				}
			);
			\Brain\Monkey\Functions\when( 'apply_filters_deprecated' )->alias(
				static function ( $hook, $args, $version, $replacement ) use ( &$calls ) {
					$calls[] = array( $hook, $args, $version, $replacement );
					return 'filtered';
				}
			);
			\Brain\Monkey\Functions\when( 'do_action_deprecated' )->alias(
				static function ( $hook, $args, $version, $replacement ) use ( &$calls ) {
					$calls[] = array( $hook, $args, $version, $replacement );
				}
			);

			LegacyHookNames::register();

			$this->assertCount( count( LegacyHookNames::FILTERS ) + count( LegacyHookNames::ACTIONS ), $bridges );

			$filter = 'ffc_' . LegacyHookNames::FILTERS[0];
			$this->assertSame( 10, $bridges[ $filter ][1] );
			$this->assertSame( 'filtered', ( $bridges[ $filter ][0] )( 'value', 7, array( 'x' ) ) );

			$action = 'ffc_' . LegacyHookNames::ACTIONS[0];
			( $bridges[ $action ][0] )( 1, 'two' );

			$this->assertSame(
				array(
					array( 'ffcertificate_' . LegacyHookNames::FILTERS[0], array( 'value', 7, array( 'x' ) ), '7.0.0', $filter ),
					array( 'ffcertificate_' . LegacyHookNames::ACTIONS[0], array( 1, 'two' ), '7.0.0', $action ),
				),
				$calls
			);
		} finally {
			\Brain\Monkey\tearDown();
		}
	}

	/**
	 * The fire-site reader reads the shapes the tree uses: a literal across
	 * lines, a class constant, an interpolated name, and a method named like a
	 * WordPress function, which is not a call to it.
	 */
	public function test_the_reader_reads_the_shapes_in_the_tree(): void {
		$source = "<?php\nclass X {\n\tconst FILTER = 'ffc_form_invite';\n"
			. "\tfunction a() {\n\t\tapply_filters(\n\t\t\t'ffc_multi_line',\n\t\t\t1\n\t\t);\n"
			. "\t\tapply_filters( self::FILTER, null );\n"
			. "\t\tdo_action( \"admin_post_{\$action}\" );\n"
			. "\t\t\$this->do_action( 'not_a_hook' );\n\t}\n}\n";

		$this->assertSame(
			array( 'ffc_multi_line', 'ffc_form_invite', 'admin_post_' ),
			array_column( self::read_sites( $source, 'x.php' ), 'name' )
		);
	}

	/**
	 * The scan reaches the tree: a regex recount of the calls over
	 * comment-stripped source agrees with the token count.
	 */
	public function test_the_scan_cannot_collapse_in_silence(): void {
		$recount = 0;
		foreach ( self::php_files() as $path ) {
			// A method declared with one of the names is not a call to it.
			$code     = (string) preg_replace( '/\bfunction\s+(?:do_action|apply_filters)\w*/', '', php_strip_whitespace( $path ) );
			$recount += preg_match_all( '/(?<![\w>:$])(?:do_action|apply_filters)(?:_ref_array)?\s*\(/', $code );
		}

		$this->assertSame( $recount, count( self::fire_sites() ) );
		$this->assertGreaterThan( 100, $recount, 'The scan should see the plugin\'s hooks.' );
	}

	private static function is_foreign( string $name ): bool {
		foreach ( array_keys( self::FOREIGN ) as $foreign ) {
			if ( $name === $foreign || ( '_' === substr( $foreign, -1 ) && 0 === strpos( $name, $foreign ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @return list<array{function: string, name: ?string, where: string}>
	 */
	private static function fire_sites(): array {
		static $cache = null;
		if ( null === $cache ) {
			$cache = array();
			foreach ( self::php_files() as $path ) {
				$cache = array_merge( $cache, self::read_sites( (string) file_get_contents( $path ), substr( $path, strlen( (string) realpath( self::REPO ) ) + 1 ) ) );
			}
		}
		return $cache;
	}

	/**
	 * @return list<array{function: string, name: ?string, where: string}>
	 */
	private static function read_sites( string $source, string $where ): array {
		$tokens    = token_get_all( $source );
		$constants = array();
		foreach ( $tokens as $i => $token ) {
			if ( is_array( $token ) && T_CONST === $token[0] ) {
				$name  = self::next( $tokens, $i );
				$value = null === $name ? null : self::next( $tokens, self::next( $tokens, $name ) ?? $name );
				if ( null !== $name && null !== $value && is_array( $tokens[ $value ] ) && T_CONSTANT_ENCAPSED_STRING === $tokens[ $value ][0] ) {
					$constants[ $tokens[ $name ][1] ] = substr( $tokens[ $value ][1], 1, -1 );
				}
			}
		}

		$sites = array();
		foreach ( $tokens as $i => $token ) {
			if ( ! is_array( $token ) || ! in_array( $token[0], array( T_STRING, T_NAME_FULLY_QUALIFIED ), true ) ) {
				continue;
			}
			$function = ltrim( $token[1], '\\' );
			if ( ! in_array( $function, self::FIRE, true ) ) {
				continue;
			}
			$prev = self::prev( $tokens, $i );
			if ( null !== $prev && ( in_array( $tokens[ $prev ][0] ?? null, array( T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NULLSAFE_OBJECT_OPERATOR ), true ) ) ) {
				continue;
			}
			$open = self::next( $tokens, $i );
			if ( null === $open || '(' !== $tokens[ $open ] ) {
				continue;
			}
			$arg = self::next( $tokens, $open );
			$sites[] = array(
				'function' => $function,
				'name'     => null === $arg ? null : self::name_at( $tokens, $arg, $constants ),
				'where'    => $where . ':' . $token[2],
			);
		}
		return $sites;
	}

	/**
	 * @param array<int, mixed>     $tokens    Tokens.
	 * @param array<string, string> $constants The file's string constants.
	 */
	private static function name_at( array $tokens, int $i, array $constants ): ?string {
		$token = $tokens[ $i ];
		if ( is_array( $token ) && T_CONSTANT_ENCAPSED_STRING === $token[0] ) {
			return substr( $token[1], 1, -1 );
		}
		if ( '"' === $token ) {
			$next = $tokens[ $i + 1 ] ?? null;
			return is_array( $next ) && T_ENCAPSED_AND_WHITESPACE === $next[0] ? $next[1] : null;
		}
		if ( is_array( $token ) && in_array( $token[0], array( T_STRING, T_STATIC ), true ) && in_array( strtolower( $token[1] ), array( 'self', 'static' ), true ) ) {
			$colon = self::next( $tokens, $i );
			$const = null === $colon ? null : self::next( $tokens, $colon );
			if ( null !== $const && is_array( $tokens[ $const ] ) ) {
				return $constants[ $tokens[ $const ][1] ] ?? null;
			}
		}
		return null;
	}

	/**
	 * @param array<int, mixed> $tokens Tokens.
	 */
	private static function next( array $tokens, int $i ): ?int {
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
	private static function prev( array $tokens, int $i ): ?int {
		for ( $j = $i - 1; $j >= 0; $j-- ) {
			if ( ! is_array( $tokens[ $j ] ) || ! in_array( $tokens[ $j ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				return $j;
			}
		}
		return null;
	}

	/**
	 * @return list<string>
	 */
	private static function php_files(): array {
		$files = array();
		foreach ( array( 'includes', 'templates' ) as $dir ) {
			foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( (string) realpath( self::REPO . '/' . $dir ), \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
				if ( 'php' === $file->getExtension() ) {
					$files[] = $file->getPathname();
				}
			}
		}
		$files[] = (string) realpath( self::REPO . '/ffcertificate.php' );
		return $files;
	}
}
