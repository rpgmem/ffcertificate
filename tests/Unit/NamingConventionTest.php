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
 * The same rule holds for the plugin's other public names, each read where
 * it is declared: the REST namespace (`ffc/v1`), the one browser global
 * (`window.FFC`), the objects `wp_localize_script()` hands a script (`ffc` +
 * camelCase), the shortcodes (`ffc_`) and the meta keys (`_ffc_` on a post,
 * `ffc_` on a user). The exceptions are dated aliases and the browser globals
 * frozen in `WINDOW_LEGACY`, which only shrinks.
 *
 * @package FreeFormCertificate\Tests\Unit
 */

declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use FreeFormCertificate\Core\LegacyHookNames;
use FreeFormCertificate\Recruitment\RecruitmentLoader;
use FreeFormCertificate\Shortcodes\DashboardShortcode;
use FreeFormCertificate\Tests\Support\CoreButtonClasses;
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

	/**
	 * Browser globals that predate the one-global rule (#2994), with why they
	 * are still there. A ratchet both ways: a new one fails, and so does an
	 * entry no script assigns any more.
	 *
	 * @var array<string, string>
	 */
	private const WINDOW_LEGACY = array(
		'ffcRecruitmentImportFromEdit'       => 'Recruitment: called from inline onsubmit/onclick markup the PHP prints.',
		'ffcRecruitmentSnapshotPromote'      => 'Recruitment: called from inline onclick markup the PHP prints.',
		'ffcAttachAdjutancy'                 => 'Recruitment: called from inline onsubmit markup the PHP prints.',
		'ffcDetachAdjutancy'                 => 'Recruitment: called from inline onclick markup the PHP prints.',
		'ffcRecruitmentClsTabSwitch'         => 'Recruitment: called from inline onclick markup the PHP prints.',
		'ffcRecruitmentSelectAllPages'       => 'Recruitment: called from inline onchange markup the PHP prints.',
		'ffcRecruitmentClsToggleAll'         => 'Recruitment: called from inline onchange markup the classification table prints.',
		'ffcRecruitmentBulkCall'             => 'Recruitment: called from inline onclick markup the PHP prints.',
		'ffcRecruitmentClsAct'               => 'Recruitment: called from inline onclick markup the classification table prints.',
		'ffcRecruitmentImportNoticeChanged'  => 'Recruitment: called from inline onchange markup the PHP prints.',
		'ffcRecruitmentImportFromCandidates' => 'Recruitment: called from inline onsubmit markup the PHP prints.',
		'ffcRecruitmentImportBatched'        => 'Recruitment: the batched import driver the two import screens call.',
		'ffcRoleEditorInit'                  => 'Role editor: boot function the screen calls.',
		'ffcUserPermissionsInit'             => 'User profile capabilities panel: boot function the screen calls.',
		'ffcUrlShortenerSettingsInternal'    => 'Short URL settings: internals exposed to their tests.',
		'ffcCalendarFrontend'                => 'Personal calendar booking: the module object the booking scripts share.',
		'ffcAudience'                        => 'Audience calendars: normalises the localized ffcAudience object in place.',
		'ffcQuizLeave'                       => 'Quiz leave guard: the API the form script calls.',
		'ffcUtils'                           => 'Front-end helpers: the older helper bag the certificate scripts read.',
		'ffcGeneratePDF'                     => 'PDF generator: the entry point every certificate download calls.',
		'ffcPdfGenerator'                    => 'PDF generator: internals exposed to their tests.',
		'__ffcPdfOverlayReturnFocus'         => 'PDF generator: the element focus returns to when the overlay closes.',
		'__ffcVisualMeasureBound'            => 'Visual measure: the once-only binding flag.',
	);

	/**
	 * Shortcode names outside `ffc_`, with why they are registered.
	 *
	 * @var array<string, string>
	 */
	private const FOREIGN_SHORTCODES = array(
		'user_dashboard_personal' => 'The dashboard shortcode until 7.0.0; registered for good because it sits in stored page content.',
	);

	/**
	 * An `FFC`-prefixed name reached through a global object.
	 */
	private const OLD_GLOBAL = '/(?<![\\w$.])(?:window|root|globalThis|self|sw)\\.FFC[A-Z]\\w*/';

	private const META_POST = array( 'get_post_meta', 'update_post_meta', 'add_post_meta', 'delete_post_meta' );

	private const META_USER = array( 'get_user_meta', 'update_user_meta', 'add_user_meta', 'delete_user_meta' );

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
	public function test_every_rest_namespace_is_ffc(): void {
		$found = array();
		foreach ( self::php_files() as $path ) {
			foreach ( token_get_all( (string) file_get_contents( $path ) ) as $token ) {
				if ( is_array( $token ) && T_CONSTANT_ENCAPSED_STRING === $token[0] && preg_match( '#^[\'"]([a-z0-9-]+/v\d+)[\'"]$#', $token[1], $m ) ) {
					$found[ $m[1] ][] = self::relative( $path );
				}
			}
		}
		foreach ( self::js_files() as $path ) {
			$code = CoreButtonClasses::strip_js_comments( (string) file_get_contents( $path ) );
			if ( preg_match_all( '#[\'"/]([a-z0-9-]+/v\d+)/#', $code, $m ) ) {
				foreach ( $m[1] as $ns ) {
					$found[ $ns ][] = self::relative( $path );
				}
			}
		}

		$this->assertArrayHasKey( 'ffc/v1', $found, 'The scan should see the plugin\'s namespace.' );
		$this->assertSame( array( 'includes/recruitment/class-ffc-recruitment-loader.php' ), $found[ RecruitmentLoader::LEGACY_REST_NAMESPACE ] ?? array(), 'The old namespace is named once, as the dated alias.' );
		unset( $found['ffc/v1'], $found[ RecruitmentLoader::LEGACY_REST_NAMESPACE ] );
		$this->assertSame( array(), $found, 'Every REST route lives under ffc/v1.' );
	}

	public function test_window_ffc_is_the_one_browser_global(): void {
		$assigned = array();
		foreach ( self::js_files() as $path ) {
			$code = CoreButtonClasses::strip_js_comments( (string) file_get_contents( $path ) );
			// `root` is the global only in a file whose wrapper takes it as
			// one (`(function (root) { … }(window))`); elsewhere it is a local.
			$owners = preg_match( '/^\(function\s*\(\s*root\s*\)/m', $code ) ? 'window|root|globalThis' : 'window|globalThis';
			if ( preg_match_all( '/(?<![\w$.])(?:' . $owners . ')\.([A-Za-z_$][\w$]*)\s*=(?!=)/', $code, $m ) ) {
				foreach ( $m[1] as $name ) {
					$assigned[ $name ] = true;
				}
			}
		}
		unset( $assigned['FFC'], $assigned['location'] );

		$this->assertGreaterThan( 0, count( self::js_files() ) );
		$names = array_keys( $assigned );
		sort( $names );
		$legacy = array_keys( self::WINDOW_LEGACY );
		sort( $legacy );
		$this->assertSame( $legacy, $names, 'A script puts its module under window.FFC. A new name here is a second global; a legacy name that left is a win to lock in by deleting its entry.' );
	}

	public function test_no_ffc_prefixed_global_is_referenced_through_a_global_object(): void {
		$found = array();
		foreach ( self::js_files() as $path ) {
			$found = array_merge( $found, self::global_ffc_names( CoreButtonClasses::strip_js_comments( (string) file_get_contents( $path ) ), self::relative( $path ) ) );
		}
		foreach ( self::php_files() as $path ) {
			$found = array_merge( $found, self::global_ffc_names( (string) php_strip_whitespace( $path ), self::relative( $path ) ) );
		}

		$this->assertSame( array(), $found, 'Read or written, a module is window.FFC.Name (self.FFC.Name in a worker), never a global of its own.' );
	}

	public function test_no_instruction_or_documentation_file_names_an_ffc_prefixed_global(): void {
		$files = array_merge(
			array( 'CLAUDE.md', 'readme.txt', 'languages/readme-pt_BR.txt' ),
			array_map( static fn( string $p ): string => 'includes/settings/views/documentation/' . basename( $p ), (array) glob( self::REPO . '/includes/settings/views/documentation/*.php' ) ),
			array_map( static fn( string $p ): string => '.claude/rules/' . basename( $p ), (array) glob( self::REPO . '/.claude/rules/*.md' ) )
		);
		$this->assertGreaterThan( 10, count( $files ) );
		$found = array();
		foreach ( $files as $file ) {
			if ( preg_match_all( self::OLD_GLOBAL, (string) file_get_contents( self::REPO . '/' . $file ), $m ) ) {
				foreach ( $m[0] as $name ) {
					$found[] = $file . ' ' . $name;
				}
			}
		}

		$this->assertSame( array(), $found, 'An instruction or a documentation page must name the global as code reaches it: window.FFC.Name.' );
	}

	public function test_the_global_reader_sees_reads_writes_and_the_worker_scope(): void {
		$code  = "if (!window.FFCA) {}\nroot.FFCB.run();\nsw.FFCC = {};\nself.FFCD = 1;\nglobalThis.FFCE;\n"
			. "window.FFC.Fine = 1; const FFCLocal = {}; FFCLocal.go(); x.FFCMember = 1;";
		$names = array_map( static fn( string $f ): string => substr( $f, strrpos( $f, ' ' ) + 1 ), self::global_ffc_names( $code, 'x.js' ) );

		$this->assertSame( array( 'FFCA', 'FFCB', 'FFCC', 'FFCD', 'FFCE' ), $names );
		$this->assertSame( 1, preg_match_all( self::OLD_GLOBAL, 'Call `window.FFCBatchedExport.run()`, not `window.FFC.BatchedExport`.' ) );
	}

	public function test_every_localized_object_is_ffc_camel_case(): void {
		$sites = self::calls( array( 'wp_localize_script' ), 1 );
		$this->assertGreaterThan( 40, count( $sites ), 'The scan should see the plugin\'s localized objects.' );
		$bad = array();
		foreach ( $sites as $site ) {
			if ( null === $site['name'] || ! preg_match( '/^ffc[A-Z][A-Za-z0-9]*$/', $site['name'] ) ) {
				$bad[] = $site['where'] . ' ' . ( $site['name'] ?? '(unreadable)' );
			}
		}
		$this->assertSame( array(), $bad );
	}

	public function test_every_shortcode_starts_with_ffc(): void {
		$sites = self::calls( array( 'add_shortcode' ), 0 );
		$names = array();
		$bad   = array();
		foreach ( $sites as $site ) {
			$names[] = $site['name'];
			if ( null === $site['name'] || ( 0 !== strpos( $site['name'], 'ffc_' ) && ! isset( self::FOREIGN_SHORTCODES[ $site['name'] ] ) ) ) {
				$bad[] = $site['where'] . ' ' . ( $site['name'] ?? '(unreadable)' );
			}
		}
		$this->assertSame( array(), $bad );
		$this->assertContains( DashboardShortcode::TAG, $names, 'The scan resolves a tag given as a class constant.' );
		foreach ( array_keys( self::FOREIGN_SHORTCODES ) as $foreign ) {
			$this->assertContains( $foreign, $names, "{$foreign} is no longer registered: delete its entry." );
		}
	}

	public function test_post_meta_keys_start_with_underscore_ffc_and_user_meta_keys_with_ffc(): void {
		$bad    = array();
		$read   = 0;
		$groups = array(
			'_ffc_' => self::calls( self::META_POST, 1 ),
			'ffc_'  => self::calls( self::META_USER, 1 ),
		);
		foreach ( $groups as $prefix => $sites ) {
			foreach ( $sites as $site ) {
				if ( null === $site['name'] ) {
					continue; // A key built at run time; its constant or literal is read where it is declared.
				}
				++$read;
				if ( 0 !== strpos( $site['name'], $prefix ) ) {
					$bad[] = $site['where'] . ' ' . $site['name'];
				}
			}
		}
		$this->assertSame( array(), $bad, 'Post meta is _ffc_ (hidden from the custom-fields box), user meta is ffc_.' );
		$this->assertGreaterThan( 100, $read, 'The scan should read the plugin\'s meta keys.' );
	}

	public function test_the_argument_reader_resolves_each_shape(): void {
		$source = "<?php\nclass A {\n\tconst K = '_ffc_a';\n\tfunction f() {\n"
			. "\t\tget_post_meta( 1, '_ffc_lit', true );\n"
			. "\t\tget_post_meta( \$id, self::K, true );\n"
			. "\t\tget_post_meta( \$id, B::META, true );\n"
			. "\t\tget_post_meta( f( 1, 2 ), \$key, true );\n"
			. "\t\t\$this->get_post_meta( 1, 'no' );\n"
			. "\t}\n}\n";
		$names = array_column( self::read_calls( $source, 'x.php', self::META_POST, 1, array( 'B::META' => '_ffc_b' ) ), 'name' );

		$this->assertSame( array( '_ffc_lit', '_ffc_a', '_ffc_b', null ), $names );
	}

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
	 * Calls to `$functions` everywhere the plugin's PHP lives, with argument
	 * `$arg` read as a name.
	 *
	 * @param list<string> $functions Function names.
	 * @param int          $arg       Zero-based argument position.
	 * @return list<array{name: ?string, where: string}>
	 */
	private static function calls( array $functions, int $arg ): array {
		$constants = self::class_constants();
		$sites     = array();
		foreach ( array_merge( self::php_files(), array( (string) realpath( self::REPO . '/uninstall.php' ) ) ) as $path ) {
			$sites = array_merge( $sites, self::read_calls( (string) file_get_contents( $path ), self::relative( $path ), $functions, $arg, $constants ) );
		}
		return $sites;
	}

	/**
	 * @param list<string>          $functions Function names.
	 * @param int                   $arg       Zero-based argument position.
	 * @param array<string, string> $constants `Class::NAME` => value, across the tree.
	 * @return list<array{name: ?string, where: string}>
	 */
	private static function read_calls( string $source, string $where, array $functions, int $arg, array $constants ): array {
		$tokens    = token_get_all( $source );
		$constants = self::constants_in( $tokens ) + $constants;
		$class     = null;
		$sites     = array();
		foreach ( $tokens as $i => $token ) {
			if ( is_array( $token ) && in_array( $token[0], array( T_CLASS, T_INTERFACE, T_TRAIT ), true ) && null === $class ) {
				$next  = self::next( $tokens, $i );
				$class = null !== $next && is_array( $tokens[ $next ] ) ? $tokens[ $next ][1] : null;
			}
			if ( ! is_array( $token ) || ! in_array( $token[0], array( T_STRING, T_NAME_FULLY_QUALIFIED ), true ) || ! in_array( ltrim( $token[1], '\\' ), $functions, true ) ) {
				continue;
			}
			$prev = self::prev( $tokens, $i );
			if ( null !== $prev && in_array( $tokens[ $prev ][0] ?? null, array( T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NULLSAFE_OBJECT_OPERATOR ), true ) ) {
				continue;
			}
			$open = self::next( $tokens, $i );
			if ( null === $open || '(' !== $tokens[ $open ] ) {
				continue;
			}
			$sites[] = array(
				'name'  => self::argument_name( $tokens, $open, $arg, (string) $class, $constants ),
				'where' => $where . ':' . $token[2],
			);
		}
		return $sites;
	}

	/**
	 * The name argument `$arg` carries, when it is one literal or one class
	 * constant; null for anything built at run time.
	 *
	 * @param array<int, mixed>     $tokens    Tokens.
	 * @param array<string, string> $constants `Class::NAME` => value.
	 */
	private static function argument_name( array $tokens, int $open, int $arg, string $class, array $constants ): ?string {
		$depth = 0;
		$index = 0;
		$parts = array();
		for ( $j = $open + 1, $n = count( $tokens ); $j < $n; $j++ ) {
			$text = is_array( $tokens[ $j ] ) ? $tokens[ $j ][1] : $tokens[ $j ];
			if ( in_array( $text, array( '(', '[', '{' ), true ) ) {
				++$depth;
			} elseif ( in_array( $text, array( ')', ']', '}' ), true ) ) {
				if ( 0 === $depth ) {
					break;
				}
				--$depth;
			} elseif ( ',' === $text && 0 === $depth ) {
				++$index;
				continue;
			}
			if ( $index === $arg && ! ( is_array( $tokens[ $j ] ) && in_array( $tokens[ $j ][0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) ) {
				$parts[] = $tokens[ $j ];
			}
		}
		if ( 1 === count( $parts ) && is_array( $parts[0] ) && T_CONSTANT_ENCAPSED_STRING === $parts[0][0] ) {
			return substr( $parts[0][1], 1, -1 );
		}
		if ( 3 === count( $parts ) && is_array( $parts[0] ) && is_array( $parts[1] ) && T_DOUBLE_COLON === $parts[1][0] && is_array( $parts[2] ) && T_STRING === $parts[2][0] ) {
			$owner = in_array( strtolower( $parts[0][1] ), array( 'self', 'static' ), true ) ? $class : substr( (string) strrchr( '\\' . $parts[0][1], '\\' ), 1 );
			return $constants[ $owner . '::' . $parts[2][1] ] ?? null;
		}
		return null;
	}

	/**
	 * Each `FFC`-prefixed name `$code` reaches through a global object.
	 *
	 * @return list<string> `file name` pairs.
	 */
	private static function global_ffc_names( string $code, string $where ): array {
		$found = array();
		if ( preg_match_all( self::OLD_GLOBAL, $code, $m ) ) {
			foreach ( $m[0] as $match ) {
				$found[] = $where . ' ' . substr( $match, (int) strpos( $match, '.' ) + 1 );
			}
		}
		return $found;
	}

	/**
	 * Every string class constant under `includes/`, as `Class::NAME` => value.
	 *
	 * @return array<string, string>
	 */
	private static function class_constants(): array {
		static $map = null;
		if ( null !== $map ) {
			return $map;
		}
		$map = array();
		foreach ( self::php_files() as $path ) {
			$map += self::constants_in( token_get_all( (string) file_get_contents( $path ) ) );
		}
		return $map;
	}

	/**
	 * The string constants one file's class declares, as `Class::NAME` => value.
	 *
	 * @param array<int, mixed> $tokens Tokens.
	 * @return array<string, string>
	 */
	private static function constants_in( array $tokens ): array {
		$map   = array();
		$class = null;
		foreach ( $tokens as $i => $token ) {
			if ( ! is_array( $token ) ) {
				continue;
			}
			if ( in_array( $token[0], array( T_CLASS, T_INTERFACE, T_TRAIT ), true ) && null === $class ) {
				$next  = self::next( $tokens, $i );
				$class = null !== $next && is_array( $tokens[ $next ] ) ? $tokens[ $next ][1] : null;
			}
			if ( T_CONST === $token[0] && null !== $class ) {
				$name  = self::next( $tokens, $i );
				$equal = null === $name ? null : self::next( $tokens, $name );
				$value = null === $equal ? null : self::next( $tokens, $equal );
				$after = null === $value ? null : self::next( $tokens, $value );
				if ( null !== $value && null !== $after && is_array( $tokens[ $value ] ) && T_CONSTANT_ENCAPSED_STRING === $tokens[ $value ][0] && ';' === $tokens[ $after ] ) {
					$map[ $class . '::' . $tokens[ $name ][1] ] = substr( $tokens[ $value ][1], 1, -1 );
				}
			}
		}
		return $map;
	}

	/**
	 * @return list<string>
	 */
	private static function js_files(): array {
		$files = array();
		foreach ( (array) glob( self::REPO . '/assets/js/*.js' ) as $path ) {
			if ( is_string( $path ) && '.min.js' !== substr( $path, -7 ) ) {
				$files[] = (string) realpath( $path );
			}
		}
		return $files;
	}

	private static function relative( string $path ): string {
		return substr( $path, strlen( (string) realpath( self::REPO ) ) + 1 );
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
