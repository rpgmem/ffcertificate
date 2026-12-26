<?php
/**
 * Module-boundary guard (#563 / #591 B3).
 *
 * Captures the current cross-module dependency graph of `includes/` as a
 * committed baseline and fails when a NEW edge (sourceModule → targetModule)
 * appears — so cross-module coupling can only shrink, never grow, without a
 * deliberate, reviewed baseline update. This is the "enforce module boundaries"
 * step of B3: no per-module facade is required yet, but the graph is frozen so
 * new violations are caught in CI and the boundaries can be tightened
 * incrementally.
 *
 * A "module" is the first namespace segment after `FreeFormCertificate\`
 * (root-level classes are `Root`). An edge is recorded when a file declared in
 * module A references `FreeFormCertificate\B\...` with B !== A.
 *
 * A REFERENCE THAT BINDS IS COUPLING; ONE THAT MERELY POINTS IS NOT (#1496).
 *
 * This read the file as raw text, so PROSE CREATED AN EDGE. A comment in
 * `IdentityRepair` quoting the PHP error it had measured -- `Class
 * "FreeFormCertificate\Core\SettingsReader" not found` -- invented a
 * `Maintenance>Settings` edge that no statement in that module makes, and this
 * guard failed on it.
 *
 * The obvious fix, building the graph from non-comment tokens, would have made
 * the guard WEAKER, and measuring caught it in time. `PdfGenerator` declares
 * `object $submission_handler` natively and narrows it in the docblock, so
 * `@phpstan-param \FreeFormCertificate\Submissions\SubmissionHandler` is the
 * only statement of a dependency PHPStan actually enforces: move that class and
 * the analysis breaks. In a codebase whose convention is loose native
 * signatures plus precise phpdoc (`CLAUDE.md` -> "PHPStan/phpdoc idioms"), THE
 * DOCBLOCK IS PART OF THE TYPE SYSTEM. Stripping comments would have deleted a
 * real edge from the graph.
 *
 * So a comment line counts only when it carries a TYPE-BEARING tag. Measured
 * over `includes/` when this was written, and the arithmetic closes against the
 * baseline it replaced: 131 = 127 from code + 1 from a docblock type + 3 from
 * `{@see}` pointers. The three that left --- `Core>Privacy`,
 * `Core>UserDashboard`, `UserDashboard>Migrations` --- were decouplings that had
 * already happened and were never locked in, which is the SILENT half of this
 * defect and the worse one: the loud half announces itself by failing, while a
 * lingering `{@see}` keeps a dead edge alive and the ratchet never tightens.
 *
 * Where the classification is uncertain it ERRS TOWARDS KEEPING the edge -- a
 * `{@see}` sitting on the same line as an `@param` description counts. That
 * direction is deliberate: an edge kept in error is visible in the baseline and
 * costs a reviewer a question, while an edge dropped in error is exactly the
 * silent failure above.
 *
 * SELF-CHECK: none is added, because one is already here and stronger than
 * anything added would be. The register is non-empty and frozen, so `assertSame`
 * against it detects its own collapse -- a scan that reads nothing, or half,
 * loses baselined entries and the `removed` direction fires (`CLAUDE.md` ->
 * "Quality gates and testing", self-check shape 1; a floor would be the NEVER
 * there). The one gap that needed closing is update mode, which writes whatever
 * it computed: it now refuses to write an empty graph.
 *
 * Regenerate the baseline after an INTENTIONAL change:
 *   FFC_UPDATE_BOUNDARY_BASELINE=1 vendor/bin/phpunit --filter ModuleBoundary
 * Review the diff — new edges mean new coupling (justify it); removed edges
 * mean coupling was eliminated (good — lock it in).
 *
 * CYCLES HAVE THEIR OWN REGISTER (#3025). The edge baseline cannot tell an edge
 * that closes a cycle from one that does not: regenerating it adds `'Foo>Bar',`
 * and the reviewer has no way to see that `'Bar>Foo'` is already there. So the
 * pairs of modules that depend on each other are derived from the same scan and
 * frozen in `tests/fixtures/module-cycle-baseline.php`, compared exactly both
 * ways -- a new cycle fails even when the edge baseline was regenerated, and a
 * cycle that is gone fails until the register is tightened. Its self-check is
 * the edge baseline's: a non-empty frozen register compared with `assertSame`.
 * Regenerate after an INTENTIONAL change:
 *   FFC_UPDATE_CYCLE_BASELINE=1 vendor/bin/phpunit --filter ModuleBoundary
 *
 * @package FreeFormCertificate\Tests\Unit
 */

declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * @coversNothing
 */
final class ModuleBoundaryTest extends TestCase {

	/** The namespace segment of vendored third-party code, which no module owns. */
	private const VENDOR_PREFIX = 'Vendor';

	private const BASELINE_FILE = __DIR__ . '/../fixtures/module-boundary-baseline.php';

	private const CYCLE_BASELINE_FILE = __DIR__ . '/../fixtures/module-cycle-baseline.php';

	/**
	 * Cycles kept on purpose, each with the reason breaking it costs more than it saves.
	 *
	 * The debt the register started with was broken in #3026 to #3029, so the
	 * register and this list are now the same set, compared exactly: a new
	 * cycle cannot enter without its reason here, and a cycle that is broken
	 * cannot leave a stale reason behind.
	 */
	private const ACCEPTED_CYCLES = array(
		'Admin<->Settings'          => 'Both are the admin screens: Settings holds the settings pages Admin wires, and its tabs reuse '
			. 'Admin endpoints and the certificate-template screens. Neither sits below the other and no lower module '
			. 'depends on either, so separating them moves a dozen classes for no layer gained.',
		'Maintenance<->Migrations'  => 'Both are data-repair tooling over the same tables: a migration strategy reads the identity '
			. 'conflicts Maintenance finds, and a maintenance export reads the foreign-key migration status. Only a shared '
			. 'query home would break it, worth building on a trigger, not on spec.',
		'Services<->UserDashboard'  => 'UserService merges the profile UserDashboard stores and decrypts (UserManager, '
			. 'UserProfileFieldMap); breaking it moves PII decryption code for no caller that needs it. Revisit when a '
			. 'module needs the profile without UserDashboard.',
		'Core<->Reregistration'     => 'SensitiveFieldRegistry pulls the sensitive custom-field keys through the autoloader. '
			. 'Inverting it with a filter would return, and cache, an empty set to any caller that runs '
			. 'before Loader::init_plugin() (an activation request), silently dropping PII handling.',
		'Audience<->Reregistration' => 'Custom fields are scoped by audience and edited from the audience screens. '
			. 'Only a CustomFields module of their own breaks it, which is worth doing on a trigger, not on spec.',
	);

	/**
	 * The modules Core may depend on, each with why: Core is the bottom layer (#3028).
	 *
	 * Every other module depends on Core, so a Core class that reaches a
	 * feature module closes a cycle with it. The list is compared exactly, so
	 * a new dependency fails and a dependency that went away asks to be
	 * deleted from here.
	 */
	private const CORE_DEPENDENCIES = array(
		'Reregistration' => 'SensitiveFieldRegistry reads the sensitive custom-field keys; see Core<->Reregistration in ACCEPTED_CYCLES.',
	);

	/**
	 * Compute the current set of cross-module edges.
	 *
	 * @return array<string, true> Set keyed by "Source>Target".
	 */
	public static function compute_edges(): array {
		$root  = dirname( __DIR__, 2 ) . '/includes';
		$edges = array();

		$iter = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS )
		);

		foreach ( $iter as $file ) {
			$path = $file->getPathname();
			if ( substr( $path, -4 ) !== '.php' ) {
				continue;
			}
			if ( strpos( $path, '/libraries/' ) !== false ) {
				continue;
			}
			$text = file_get_contents( $path );
			if ( false === $text ) {
				continue;
			}
			// Declared module = first namespace segment (Root when bare).
			if ( ! preg_match( '/namespace\s+FreeFormCertificate(?:\\\\([A-Za-z0-9_]+))?(?:\\\\[A-Za-z0-9_]+)*\s*;/', $text, $m ) ) {
				continue;
			}
			$src = empty( $m[1] ) ? 'Root' : $m[1];

			// Referenced modules = first segment after FreeFormCertificate\, read
			// from the code plus the docblock tags that state a type.
			foreach ( self::referenced_modules( $text ) as $tgt ) {
				if ( $tgt === $src ) {
					continue;
				}
				$edges[ $src . '>' . $tgt ] = true;
			}
		}

		ksort( $edges );
		return $edges;
	}

	/**
	 * Tags whose value is a type an analyser resolves, so naming a class there
	 * BINDS this file to it. `{@see}`, and prose generally, do not.
	 *
	 * `@throws` is in the list because an unresolvable exception class is a
	 * PHPStan error like any other. The `phpstan-` and `psalm-` prefixes are
	 * matched rather than enumerated, because a new one of those is always a
	 * type tag and a list would go stale in silence.
	 */
	private const TYPE_TAG = '/@(?:(?:phpstan-|psalm-)?(?:param|var|return|throws)\b|(?:phpstan|psalm)-[a-z-]+)/';

	/**
	 * The modules a file references, reading code and types but not pointers.
	 *
	 * The two halves are gathered into blobs and matched once each, rather than
	 * per token, so a name the tokeniser happens to split across tokens is still
	 * seen. On 8.3/8.4 a namespaced name is one token, but that is a property of
	 * the PHP version and not of this guard, and the whole-blob match costs
	 * nothing to keep.
	 *
	 * @param string $text The file's source.
	 * @return array<int, string> Distinct module names, in no meaningful order.
	 */
	private static function referenced_modules( string $text ): array {
		$code = '';
		$type = '';

		foreach ( token_get_all( $text ) as $token ) {
			if ( ! is_array( $token ) ) {
				// A single-character token: punctuation, which carries no name.
				continue;
			}

			if ( ! in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
				$code .= $token[1] . "\n";
				continue;
			}

			// One doc comment is a single token spanning many lines, so the tag
			// and the class it types have to be paired up line by line.
			foreach ( preg_split( '/\R/', $token[1] ) as $line ) {
				if ( preg_match( self::TYPE_TAG, $line ) ) {
					$type .= $line . "\n";
				}
			}
		}

		$found = array();

		foreach ( array( $code, $type ) as $blob ) {
			if ( preg_match_all( '/FreeFormCertificate\\\\([A-Za-z0-9_]+)\\\\/', $blob, $mm ) ) {
				$found = array_merge( $found, $mm[1] );
			}
		}

		// `FreeFormCertificate\Vendor\` prefixes third-party code vendored under
		// `libs/` (#3327). It is not a module of the plugin, so reaching it is
		// not cross-module coupling; `VendoredBundleInventoryTest` freezes it.
		return array_values( array_diff( array_unique( $found ), array( self::VENDOR_PREFIX ) ) );
	}

	/**
	 * The cross-module dependency graph must not grow new edges.
	 */
	public function test_no_new_cross_module_coupling(): void {
		$current = self::compute_edges();

		// Update mode: rewrite the baseline from the current graph.
		if ( getenv( 'FFC_UPDATE_BOUNDARY_BASELINE' ) ) {
			// An empty graph means the scan broke, not that the coupling went
			// away. Every other direction of this guard detects its own collapse
			// through the frozen register; update mode is the one that would
			// happily write the collapse down as the new truth.
			$this->assertNotEmpty(
				$current,
				'Refusing to write an empty baseline: the scan found no cross-module edge at all, '
				. 'which means it failed to read includes/ rather than that the coupling is gone.'
			);

			$keys = array_keys( $current );
			sort( $keys );
			$body  = "<?php\n/**\n * Module-boundary baseline (#563/#591 B3) — generated.\n"
				. " * Regenerate: FFC_UPDATE_BOUNDARY_BASELINE=1 vendor/bin/phpunit --filter ModuleBoundary\n"
				. " * Each entry is a \"SourceModule>TargetModule\" cross-module edge that\n"
				. " * currently exists and is therefore allowed. The guard fails on any edge\n"
				. " * NOT listed here (new coupling) or any listed edge that no longer exists\n"
				. " * (coupling removed — tighten the baseline).\n */\n\nreturn array(\n";
			foreach ( $keys as $k ) {
				$body .= "\t'" . $k . "',\n";
			}
			$body .= ");\n";
			file_put_contents( self::BASELINE_FILE, $body );
			$this->markTestSkipped( 'Boundary baseline regenerated (' . count( $keys ) . ' edges).' );
		}

		$this->assertFileExists( self::BASELINE_FILE, 'Run with FFC_UPDATE_BOUNDARY_BASELINE=1 to generate the baseline.' );
		/** @var list<string> $baseline_list */
		$baseline_list = require self::BASELINE_FILE;
		$baseline      = array_fill_keys( $baseline_list, true );

		$new_edges = array_values( array_diff( array_keys( $current ), array_keys( $baseline ) ) );
		$removed   = array_values( array_diff( array_keys( $baseline ), array_keys( $current ) ) );

		$this->assertSame(
			array(),
			$new_edges,
			"New cross-module coupling introduced (not in the B3 baseline):\n  "
			. implode( "\n  ", $new_edges )
			. "\nIf this coupling is intentional, regenerate the baseline:\n"
			. '  FFC_UPDATE_BOUNDARY_BASELINE=1 vendor/bin/phpunit --filter ModuleBoundary'
		);

		$this->assertSame(
			array(),
			$removed,
			"Cross-module coupling was removed — tighten the B3 baseline to lock it in:\n  "
			. implode( "\n  ", $removed )
			. "\nRegenerate: FFC_UPDATE_BOUNDARY_BASELINE=1 vendor/bin/phpunit --filter ModuleBoundary"
		);
	}
	/**
	 * Core depends on no feature module beyond the listed ones (#3028).
	 */
	public function test_core_depends_only_on_the_listed_modules(): void {
		$targets = array();
		foreach ( array_keys( self::compute_edges() ) as $edge ) {
			list( $from, $to ) = explode( '>', $edge, 2 );
			if ( 'Core' === $from ) {
				$targets[] = $to;
			}
		}
		sort( $targets );

		$allowed = array_keys( self::CORE_DEPENDENCIES );
		sort( $allowed );

		$this->assertSame(
			$allowed,
			$targets,
			"Core is the bottom layer: a Core class must not reach a feature module. Move the shared piece into Core, "
			. "or let the module hand Core what it needs. A dependency that went away is deleted from CORE_DEPENDENCIES."
		);
	}

	/**
	 * The pairs of modules that depend on each other, in either direction.
	 *
	 * @param array<string, true> $edges Set keyed by "Source>Target", as compute_edges() returns.
	 * @return list<string> Sorted "A<->B" pairs, A before B in byte order.
	 */
	public static function cycles( array $edges ): array {
		$cycles = array();

		foreach ( array_keys( $edges ) as $edge ) {
			list( $from, $to ) = explode( '>', $edge, 2 );
			if ( strcmp( $from, $to ) < 0 && isset( $edges[ $to . '>' . $from ] ) ) {
				$cycles[] = $from . '<->' . $to;
			}
		}

		sort( $cycles );
		return $cycles;
	}

	/**
	 * No pair of modules may start depending on each other.
	 */
	public function test_no_new_module_cycle(): void {
		$current = self::cycles( self::compute_edges() );

		if ( getenv( 'FFC_UPDATE_CYCLE_BASELINE' ) ) {
			// An empty list is a scan that read nothing, until the day the last
			// cycle is broken; that day the guard is rewritten, not regenerated.
			$this->assertNotEmpty(
				$current,
				'Refusing to write an empty cycle register: the scan found no cycle at all, '
				. 'which is a scan that failed far more often than a graph that is clean.'
			);

			$body = "<?php\n/**\n * Module-cycle register (#3025) — generated.\n"
				. " * Regenerate: FFC_UPDATE_CYCLE_BASELINE=1 vendor/bin/phpunit --filter ModuleBoundary\n"
				. " * Each entry is a pair of modules that depend on each other. The guard fails\n"
				. " * on a pair NOT listed here (a new cycle) and on a listed pair that no longer\n"
				. " * exists (a cycle broken — tighten the register).\n */\n\nreturn array(\n";
			foreach ( $current as $cycle ) {
				$body .= "\t'" . $cycle . "',\n";
			}
			$body .= ");\n";
			file_put_contents( self::CYCLE_BASELINE_FILE, $body );
			$this->markTestSkipped( 'Cycle register regenerated (' . count( $current ) . ' cycles).' );
		}

		$this->assertFileExists( self::CYCLE_BASELINE_FILE, 'Run with FFC_UPDATE_CYCLE_BASELINE=1 to generate the cycle register.' );
		/** @var list<string> $baseline */
		$baseline = require self::CYCLE_BASELINE_FILE;

		$this->assertSame(
			array(),
			array_values( array_diff( $current, $baseline ) ),
			"Two modules now depend on each other (not in the cycle register):\n  "
			. implode( "\n  ", array_diff( $current, $baseline ) )
			. "\nBreak the cycle (move the shared class down, or invert the dependency). If it is "
			. "intentional, regenerate:\n  FFC_UPDATE_CYCLE_BASELINE=1 vendor/bin/phpunit --filter ModuleBoundary"
		);

		$this->assertSame(
			array(),
			array_values( array_diff( $baseline, $current ) ),
			"A module cycle was broken — tighten the register to lock it in:\n  "
			. implode( "\n  ", array_diff( $baseline, $current ) )
			. "\nRegenerate: FFC_UPDATE_CYCLE_BASELINE=1 vendor/bin/phpunit --filter ModuleBoundary"
		);

		$accepted = array_keys( self::ACCEPTED_CYCLES );
		sort( $accepted );
		$this->assertSame(
			$baseline,
			$accepted,
			'Every cycle in the register carries its reason in ACCEPTED_CYCLES, and every reason names a cycle that exists: '
			. 'add the reason with the cycle, or delete the one whose cycle was broken.'
		);
	}

	/**
	 * What a cycle is: two edges in opposite directions, counted once.
	 *
	 * Without it, a cycles() that returned nothing would agree with a register
	 * regenerated by that same broken function, and the guard would go quiet.
	 */
	public function test_a_cycle_is_two_opposite_edges_counted_once(): void {
		$edges = array_fill_keys(
			array( 'Alpha>Beta', 'Beta>Alpha', 'Beta>Gamma', 'Delta>Alpha', 'Gamma>Delta' ),
			true
		);

		$this->assertSame(
			array( 'Alpha<->Beta' ),
			self::cycles( $edges ),
			'A>B plus B>A is one cycle, written once in byte order; a one-way edge is not a cycle, '
			. 'and neither is a longer loop, which this register does not claim to see.'
		);
	}

	/**
	 * A class named only by a pointer is documentation, not coupling.
	 *
	 * This is the shape that produced #1496: the guard read the file as text, so
	 * a `{@see}` and a quoted error message both registered as dependencies.
	 */
	public function test_a_pointer_in_a_comment_is_not_an_edge(): void {
		$source = <<<'PHP'
		<?php
		namespace FreeFormCertificate\Maintenance;

		/**
		 * Healing runs beside {@see \FreeFormCertificate\Privacy\PrivacyHandler}.
		 *
		 * Measured: a standalone script dies with
		 * `Class "FreeFormCertificate\Core\SettingsReader" not found`.
		 */
		class Thing {
			// See also \FreeFormCertificate\Audience\AudienceReader for the same shape.
		}
		PHP;

		$this->assertSame(
			array(),
			self::referenced_modules( $source ),
			'A pointer, a quoted error and a trailing note are prose: none of them binds this file '
			. 'to another module, so none of them may create an edge.'
		);
	}

	/**
	 * A class named by a type tag IS coupling, wherever it is written.
	 *
	 * Without this case the cheapest way to make the guard green is to ignore
	 * comments outright, which silently deletes the `Generators>Submissions`
	 * edge -- a dependency PHPStan enforces and the native signature does not
	 * state. So this canary is not symmetry: it is what stops the wrong fix.
	 */
	public function test_a_type_tag_in_a_docblock_is_an_edge(): void {
		$source = <<<'PHP'
		<?php
		namespace FreeFormCertificate\Generators;

		class Thing {
			/**
			 * @param  object $handler The handler.
			 * @phpstan-param \FreeFormCertificate\Submissions\SubmissionHandler $handler
			 * @return \FreeFormCertificate\Core\Result|null
			 */
			public function run( object $handler ) {
				return null;
			}
		}
		PHP;

		$found = self::referenced_modules( $source );
		sort( $found );

		$this->assertSame(
			array( 'Core', 'Submissions' ),
			$found,
			'A docblock type is the only statement of the dependency when the native signature is '
			. 'looser, so it must count -- both on a phpstan- tag and on a plain @return.'
		);
	}

}
