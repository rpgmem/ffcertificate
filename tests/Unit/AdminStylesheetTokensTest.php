<?php
/**
 * Guard: an admin stylesheet paints through tokens, and the tokens are on the page (#1126 B).
 *
 * The dark mode is a token swap. A stylesheet that names its colours literally
 * opts out of it entirely, and the symptom is one-sided — the screen looks
 * right in the theme the literals were picked for and wrong in the other, so
 * review never catches it. #1116 fixed one occurrence (the autosave badge);
 * #1126 measured the population and found seven admin stylesheets with **zero**
 * `var(--ffc-*)` between them.
 *
 * Two directions, because tokenizing a sheet is only half the job:
 *
 *  - **A literal in a declaration.** A ratchet: the converted sheets block at
 *    zero, every other sheet carries its measured count as a baseline that can
 *    only shrink. A file that grows literals fails; a file that loses them also
 *    fails, so the win gets locked in.
 *  - **The tokens have to be declared on that screen.** `var(--ffc-bg-card)`
 *    resolves to nothing when `ffc-common.css` is not on the page, and CSS does
 *    **not** fall back to the previous literal — the whole declaration is
 *    invalid at compute time and the element renders with no background at all.
 *    So converting a sheet whose enqueue does not depend on `ffc-common` makes
 *    the screen worse, not better. Four such sites existed when this was
 *    written; the check is what found them.
 *
 * What it does not see: whether the token chosen is the *right* one. A
 * `var(--ffc-danger)` on a success badge passes here — presence, never
 * correctness, the same limit every other ratchet in this repository has. The
 * contrast half lives in `DarkModeCssTest`, which measures the pairs the CSS
 * actually paints.
 *
 * Dependency-free on purpose — no WordPress, no Brain\Monkey. It reads source
 * text only.
 *
 * @package FreeFormCertificate\Tests\Unit
 */

declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * @coversNothing
 */
final class AdminStylesheetTokensTest extends TestCase {

	/**
	 * Colour literals still allowed per stylesheet, by basename.
	 *
	 * A ratchet, not a target. `0` means the sheet is converted and blocks at
	 * zero. Every other number is what was measured when the guard landed, and
	 * it may only go down — lower it in the PR that lowers the real count.
	 *
	 * ⚠ The first version of this comment said the frontend sheets were
	 * "outside the dark mode's reach, since `.ffc-dark-mode` is only ever added
	 * on a plugin admin screen". **That was wrong.**
	 * `AssetHelper::enqueue_dark_mode()` is called from THREE places, and two
	 * of them are public: the `[ffc_form]` / verification / csv-download
	 * shortcodes, and the user-dashboard shortcode. The class lands on `<html>`
	 * there just as it does in wp-admin, so a frontend sheet full of literals
	 * is the same defect on a page a visitor sees — which is what the 6.24.0
	 * smoke reported before anyone re-read this line.
	 *
	 * @var array<string, int>
	 */
	private const BUDGET = array(
		// Every sheet the plugin paints with is converted. A `0` here is the
		// normal state and the guard blocks at it; the handful of non-zero
		// entries below are decisions, each with its reason INLINE in the CSS,
		// not silent debt.
		'ffc-admin-move-submissions.css' => 0,
		'ffc-visual-editor.css'         => 0,
		'ffc-admin-submission-edit.css' => 0,
		'ffc-admin-submissions.css'     => 0,
		'ffc-admin-utilities.css'       => 0,
		'ffc-appointment-cancellation.css' => 0,
		'ffc-calendar-admin.css'        => 0,
		'ffc-calendar-editor.css'       => 0,
		'ffc-calendar-frontend.css'     => 0,
		'ffc-presence-app.css'          => 0,
		'ffc-app-certificates.css'      => 0,
		'ffc-app-notification-preferences.css' => 0,
		'ffc-app-agenda.css'            => 0,
		'ffc-app-verify.css'            => 0,
		'ffc-terminal-kiosk.css'        => 0,
		'ffc-terminal-operator.css'     => 0,
		'ffc-certificates-dashboard.css' => 0,
		'ffc-custom-fields-admin.css'   => 0,
		'ffc-email-model.css'           => 0,
		'ffc-progress-overlay.css'      => 0,
		'ffc-recruitment-admin.css'     => 0,
		'ffc-recruitment-public.css'    => 0,
		'ffc-reregistration-admin.css'  => 0,
		'ffc-reregistration-frontend.css' => 0,
		'ffc-url-shortener-admin.css'   => 0,
		'ffc-qr-generator.css'          => 0,
		'ffc-admin-components.css'      => 0,
		'ffc-qr-design-fields.css'      => 0,
		'ffc-audience-transfer-list.css' => 0,
		'ffc-working-hours.css'         => 0,

		// Deliberate literals, reason inline at each site:
		// - a white switch knob that would vanish into a dark track;
		// - translucent veils over whatever colour sits underneath;
		// - the white paper of the certificate preview;
		// - the categorical hue scale of the capability groups, one per group;
		// - two vendor brand colours and one code-sample theme.
		'ffc-admin.css'                 => 3,
		'ffc-admin-settings.css'        => 5,
		'ffc-audience.css'              => 2,
		'ffc-audience-checkin.css'      => 0,
		'ffc-audience-attendance.css'   => 0,

		'ffc-audience-admin.css'        => 1,
		'ffc-frontend.css'              => 3,
		'ffc-user-dashboard.css'        => 1,
		'ffc-user-permissions.css'      => 13,

		// The palette itself, and the two sheets whose literals ARE the point:
		// a code-editor theme and a print stylesheet.
		//
		// 117 -> 123 in #1407: the fifth status family, three values per
		// theme. This is the one budget in the register that a PALETTE
		// addition legitimately grows -- everywhere else a literal is a rule
		// opting out of the theme, and here it is how a theme is declared.
		// The ratchet still bites: six is the whole of `--ffc-accent-*`, so a
		// seventh has to be argued.
		//
		// 123 -> 124 in #1748: the ink of the toggle's optional mark. The knob
		// is white in both themes by decision, so what is drawn on it cannot
		// follow a token that lightens in the dark theme.
		//
		// 124 -> 132 in #2202: the holiday and optional-holiday labels, a
		// background and its text per kind, in each theme. Their own tokens
		// rather than the warning family's, because the light theme takes
		// white text there and Scheduling settings may repaint them.
		//
		// 132 -> 134 in #2498: the neutral button's ground and edge in the
		// dark theme. There grey-100 is the striped row's ground and
		// border-light the card's, so a neutral button vanished on both; the
		// light theme keeps those two through var().
		//
		// 134 -> 268 in #3106: the high-contrast palette, a light and a dark
		// block redefining the same colour tokens, plus the fallbacks of the
		// app's high-contrast accent rule for a frame that prints none.
		//
		// 268 -> 276 in #3229: the audience calendar's "Several environments"
		// day, a background and its text in each of the four palette blocks,
		// literal per theme as the holidays are.
		'ffc-common.css'                => 276,
		'ffc-device-check.css'          => 0,
		'ffc-code-editor-dark.css'      => 35,
		// 12 -> 10 in #1881: the button loading state left with its two white
		// literals; it is a ring in the text colour in ffc-common.css now.
		// 10 -> 6 in #2089: the progress overlay and spinner nothing emitted.
		'ffc-pdf-core.css'              => 6,
		// The screenshot viewer in core's "View details" modal (#1716). That
		// iframe is not an FFC screen and does not load ffc-common, so the sheet
		// cannot read a token -- the ffc-pdf-core case. It is also dark in both
		// themes on purpose, like any image viewer: a dark backdrop with white
		// controls, whatever theme the site uses.
		'ffc-screenshots.css'           => 8,
	);

	/**
	 * Source stylesheets, by basename.
	 *
	 * @return array<string, string> Basename => absolute path.
	 */
	/**
	 * How many PHP sources `php_and_template_sources()` should return.
	 *
	 * A hand-rolled recursive `scandir` over the same two directories.
	 */
	private static function source_count_by_scandir(): int {
		$root  = dirname( __DIR__, 2 );
		$count = 0;
		$stack = array( $root . '/includes', $root . '/templates' );

		while ( array() !== $stack ) {
			$dir     = (string) array_pop( $stack );
			$entries = scandir( $dir );

			foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
				if ( '.' === $entry || '..' === $entry ) {
					continue;
				}

				$path = $dir . '/' . $entry;

				if ( is_dir( $path ) ) {
					$stack[] = $path;
					continue;
				}

				if ( str_ends_with( $path, '.php' ) ) {
					++$count;
				}
			}
		}

		return $count;
	}

	/**
	 * Whether a file CALLS `wp_enqueue_style()` or `wp_register_style()`.
	 *
	 * @param string $path Absolute path to a PHP file.
	 */
	private static function calls_a_style_function( string $path ): bool {
		$tokens = @token_get_all( (string) file_get_contents( $path ) );

		foreach ( $tokens as $token ) {
			if ( ! is_array( $token ) || T_STRING !== $token[0] ) {
				continue;
			}
			if ( 'wp_enqueue_style' === $token[1] || 'wp_register_style' === $token[1] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The sheet names, read by `scandir` rather than the `glob` under test.
	 *
	 * @return list<string>
	 */
	private static function sheet_names_by_scandir(): array {
		$out = array();

		foreach ( (array) scandir( dirname( __DIR__, 2 ) . '/assets/css' ) as $entry ) {
			if ( ! is_string( $entry ) || ! str_ends_with( $entry, '.css' ) || str_ends_with( $entry, '.min.css' ) ) {
				continue;
			}
			$out[] = $entry;
		}

		sort( $out );

		return $out;
	}

	/**
	 * Files under `includes/` that call `wp_enqueue_style()` / `wp_register_style()`.
	 *
	 * A hand-rolled recursive `scandir`, deliberately not the
	 * `RecursiveIteratorIterator` `style_calls()` uses.
	 *
	 * @return list<string>
	 */
	private static function files_with_style_call(): array {
		$root  = dirname( __DIR__, 2 );
		$out   = array();
		$stack = array( $root . '/includes' );

		while ( array() !== $stack ) {
			$dir     = (string) array_pop( $stack );
			$entries = scandir( $dir );

			foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
				if ( '.' === $entry || '..' === $entry ) {
					continue;
				}

				$path = $dir . '/' . $entry;

				if ( is_dir( $path ) ) {
					$stack[] = $path;
					continue;
				}

				if ( ! str_ends_with( $path, '.php' ) ) {
					continue;
				}

				// READ TOKENS, NEVER RAW LINES.
				//
				// A regex over the source matches the function name inside a
				// docblock, and this repository has two: the badge palette's
				// `@param` says "a handle already passed to wp_enqueue_style()",
				// and the cancellation handler's says the page "never went
				// through wp_enqueue_style()". The first version of this recount
				// reported both as calls the scan had missed -- the mistake
				// `IdentityConvergenceGuardTest` keeps a canary against, found
				// here by the recount failing on its first run.
				if ( self::calls_a_style_function( $path ) ) {
					$out[] = str_replace( $root . '/', '', $path );
				}
			}
		}

		sort( $out );

		return $out;
	}

	private static function stylesheets(): array {
		$out = array();

		foreach ( (array) glob( dirname( __DIR__, 2 ) . '/assets/css/*.css' ) as $path ) {
			$path = (string) $path;
			if ( str_ends_with( $path, '.min.css' ) ) {
				continue;
			}
			$out[ basename( $path ) ] = $path;
		}

		ksort( $out );

		return $out;
	}

	/**
	 * Declarations in a stylesheet that name a colour literally.
	 *
	 * Reads **declarations**, never selectors: `#ffc-add-working-hour` is an id
	 * selector and matches a 3-digit hex pattern perfectly, so a scanner over
	 * raw text reports every `#ffc-…` element as a colour. Comments go first
	 * for the same reason — this file's own prose cites `#1126`.
	 *
	 * Counts hex, `rgb()`/`hsl()` **and the named colour** (#1168) — the last
	 * one only inside a colour-valued property, because `white` is a word.
	 *
	 * @param string $path Absolute path.
	 * @return array<int, string> The offending declarations, in file order.
	 */
	private static function literals( string $path ): array {
		$css = (string) preg_replace( '#/\*.*?\*/#s', '', (string) file_get_contents( $path ) );

		if ( ! preg_match_all( '/\{([^{}]*)\}/s', $css, $matches ) ) {
			return array();
		}

		$out = array();
		foreach ( $matches[1] as $body ) {
			foreach ( explode( ';', (string) $body ) as $declaration ) {
				$declaration = trim( $declaration );
				if ( '' === $declaration ) {
					continue;
				}
				if ( preg_match( '/#[0-9a-fA-F]{3,8}\b|\brgba?\(|\bhsla?\(/', $declaration ) ) {
					$out[] = $declaration;
					continue;
				}

				// A NAMED colour (#1168). `white` matches none of the patterns
				// above and opts the declaration out of the theme switch as
				// completely as a hex does. This is how four rules in
				// `ffc-admin-submissions.css` — a sheet with a ZERO budget, and
				// therefore certified fully converted — painted white on a dark
				// ground at 1.23 · 2.52 · 2.68 · 2.78:1.
				//
				// It matches only inside a colour property and only as a whole
				// word: `font-family: 'Whitney'` is not a colour literal, and
				// neither is `background: url(white-bg.png)`.
				if ( preg_match( '/^[a-z-]*(?:color|background|border|outline|shadow|fill|stroke)[a-z-]*\s*:/i', $declaration )
					&& preg_match( '/(?<![-\w#])(?:white|black|red|green|blue|yellow|orange|purple|gray|grey|silver|maroon|navy|teal|olive|lime|aqua|fuchsia)(?![-\w])/i', $declaration )
				) {
					$out[] = $declaration;
				}
			}
		}

		return $out;
	}

	// ==================================================================
	// Direção A — o literal de cor
	// ==================================================================

	public function test_no_stylesheet_exceeds_its_literal_budget(): void {
		$over = array();

		foreach ( self::stylesheets() as $name => $path ) {
			$budget = self::BUDGET[ $name ] ?? null;
			if ( null === $budget ) {
				$over[] = "{$name} is not in BUDGET — add it with its measured count (or 0).";
				continue;
			}

			$found = self::literals( $path );
			if ( count( $found ) > $budget ) {
				$excess = array_slice( $found, $budget );
				$over[] = sprintf(
					"%s: %d literals, budget %d. Over by:\n      %s",
					$name,
					count( $found ),
					$budget,
					implode( "\n      ", array_slice( $excess, 0, 8 ) )
				);
			}
		}

		$this->assertSame(
			array(),
			$over,
			"A sheet gained a colour literal — it ignores dark mode:\n  "
			. implode( "\n  ", $over )
			. "\n\nUse var(--ffc-*). If the palette has no such role, create the token in BOTH"
			. "\nblocks (light and dark), never in dark alone."
		);
	}

	public function test_the_literal_budget_is_not_slack(): void {
		$slack = array();

		foreach ( self::stylesheets() as $name => $path ) {
			$budget = self::BUDGET[ $name ] ?? null;
			if ( null === $budget ) {
				continue;
			}

			$found = count( self::literals( $path ) );
			if ( $found < $budget ) {
				$slack[] = "{$name}: {$found} literals, budget {$budget} — lower the budget.";
			}
		}

		$this->assertSame(
			array(),
			$slack,
			"A sheet lost literals and the budget did not follow. The ratchet only shrinks:\n  "
			. implode( "\n  ", $slack )
		);
	}

	// ==================================================================
	// Direction B — the token has to exist on the screen
	// ==================================================================

	/**
	 * Every `wp_enqueue_style` / `wp_register_style` call in `includes/`.
	 *
	 * @return array<int, array{file: string, handle: string, args: string}>
	 */
	private static function style_calls(): array {
		$out = array();

		$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/includes' ) );
		foreach ( $it as $file ) {
			if ( ! $file instanceof \SplFileInfo || 'php' !== $file->getExtension() ) {
				continue;
			}

			$php = (string) file_get_contents( $file->getPathname() );

			// The call's arguments, up to the closing paren of the call. The
			// bodies here never nest a paren-heavy expression past the deps
			// array, so a lazy match to `);` is enough and keeps the guard
			// readable — a full tokenizer would buy nothing.
			if ( ! preg_match_all( '/wp_(?:enqueue|register)_style\(\s*(.*?)\s*\);/s', $php, $matches, PREG_SET_ORDER ) ) {
				continue;
			}

			foreach ( $matches as $match ) {
				$args = (string) $match[1];
				if ( ! preg_match( "/'([a-z0-9_-]+)'/i", $args, $handle ) ) {
					continue;
				}
				$out[] = array(
					'file'   => str_replace( dirname( __DIR__, 2 ) . '/', '', $file->getPathname() ),
					'handle' => $handle[1],
					'args'   => $args,
				);
			}
		}

		return $out;
	}

	/**
	 * A stylesheet that reads a token must be enqueued depending on ffc-common.
	 *
	 * This is the half that is easy to forget and expensive to notice: an
	 * undeclared custom property does not degrade to the old literal, it voids
	 * the declaration. The screen loses the colour entirely, in **both** themes
	 * — strictly worse than the hardcoded hex the conversion replaced.
	 */
	public function test_a_stylesheet_that_reads_tokens_depends_on_ffc_common(): void {
		$reads_tokens = array();
		foreach ( self::stylesheets() as $name => $path ) {
			if ( 'ffc-common.css' === $name ) {
				continue;
			}
			if ( strpos( (string) file_get_contents( $path ), 'var(--ffc-' ) !== false ) {
				$reads_tokens[] = $name;
			}
		}

		// EXACT, NOT `assertNotEmpty` (#1435): one sheet satisfies a non-empty
		// check as well as twenty-six do. The expected set is read through
		// `scandir` rather than the `glob` this scan uses, so a sheet the glob
		// stops seeing fails here instead of quietly leaving the rule.
		$expected = array();
		foreach ( self::sheet_names_by_scandir() as $name ) {
			if ( 'ffc-common.css' === $name ) {
				continue;
			}
			$path = dirname( __DIR__, 2 ) . '/assets/css/' . $name;
			if ( false !== strpos( (string) file_get_contents( $path ), 'var(--ffc-' ) ) {
				$expected[] = $name;
			}
		}

		$this->assertSame(
			$expected,
			$reads_tokens,
			'The sheets this scan says read a token disagree with an independent reading of the directory.'
		);

		$offenders = array();
		foreach ( self::style_calls() as $call ) {
			foreach ( $reads_tokens as $name ) {
				$stem = substr( $name, 0, -4 );
				// The URL argument names the file, with or without the {$s}
				// minified suffix.
				if ( ! preg_match( '#assets/css/' . preg_quote( $stem, '#' ) . '(\{\$\w+\})?\.css#', $call['args'] ) ) {
					continue;
				}
				if ( strpos( $call['args'], "'ffc-common'" ) === false ) {
					$offenders[] = "{$call['file']} → {$call['handle']} ({$name})";
				}
			}
		}

		$this->assertSame(
			array(),
			array_values( array_unique( $offenders ) ),
			"A sheet that reads var(--ffc-*) is enqueued without depending on ffc-common:\n  "
			. implode( "\n  ", array_unique( $offenders ) )
			. "\n\nWithout ffc-common on the page the property does not exist, and an undeclared"
			. "\ncustom property INVALIDATES the whole declaration — it does not fall back."
		);
	}

	// ==================================================================
	// Direction B2 — the toggle has to arrive with the palette
	// ==================================================================

	/**
	 * Methods that put the palette on a screen without enqueueing the toggle,
	 * each because something else does or because the screen is meant to stay
	 * light. The reason is the point of the entry: without it this list becomes
	 * a place to silence the check.
	 *
	 * @var array<string, string>
	 */
	/**
	 * A method that puts the palette itself on the page.
	 *
	 * Named once because the scan matches it twice, over two different units --
	 * the whole file, for the recount, and one method body, for the rule -- and a
	 * recount built from a second copy of the pattern can drift from the rule it
	 * is checking.
	 *
	 * @var string
	 */
	private const PALETTE_ENQUEUE = "/wp_enqueue_style\(\s*'ffc-common'|enqueue_common_style\(/";

	private const TOGGLE_NOT_NEEDED = array(
		// `AdminAssetsManager::enqueue_admin_assets()` enqueues the toggle on
		// every `is_ffc_page()` screen, and these all run on one.
		'includes/admin/class-ffc-admin-activity-log-page.php::enqueue_scripts()' => 'AdminAssetsManager already enqueues the toggle on this screen',
		'includes/admin/class-ffc-role-capability-editor.php::enqueue()' => 'likewise',
		'includes/audience/class-ffc-audience-loader.php::enqueue_admin_assets()' => 'likewise: gated on the ffc-scheduling menu, an is_ffc_page() screen',
		'includes/reregistration/class-ffc-reregistration-admin.php::enqueue_assets()' => 'likewise',
		// The calendar editor is a post screen, not `is_ffc_page()`: its toggle
		// comes from SelfSchedulingAdmin, which matches the same post type.
		'includes/self-scheduling/class-ffc-self-scheduling-editor.php::enqueue_scripts()' => 'SelfSchedulingAdmin::enqueue_admin_assets() enqueues the toggle on this screen',
		'includes/url-shortener/class-ffc-url-shortener-admin-page.php::enqueue_assets()' => 'likewise',
		'includes/recruitment/class-ffc-recruitment-admin-assets-manager.php::maybe_enqueue()' => 'likewise',

		// This IS the method that enqueues the toggle, right below the palette.
		'includes/admin/class-ffc-admin-assets-manager.php::enqueue_admin_base_styles()' => 'the origin of the toggle in the admin itself',

		// The helper itself is not a screen: it is called BY the screens above.
		'includes/core/class-ffc-asset-helper.php::enqueue_common_style()' => 'a helper, not a screen',

		// Deliberately light (#1126): these paint a fragment inside a WordPress
		// core screen that is not `is_ffc_page()` and stays light itself. A dark
		// island inside a light profile page reads as broken, not as a theme.
		'includes/admin/class-ffc-admin-user-custom-fields.php::enqueue_assets()' => 'user profile: a core screen, light by decision',
		'includes/admin/class-ffc-admin-user-capabilities.php::enqueue_scripts()' => 'likewise',
		'includes/admin/class-ffc-admin-user-columns.php::enqueue_styles()' => 'users.php: a core screen, light by decision',
		'includes/url-shortener/class-ffc-url-shortener-meta-box.php::enqueue_assets()' => 'a metabox in the post editor: a core screen, light by decision',
	);

	/**
	 * A method that enqueues a token-reading sheet must also enqueue the toggle.
	 *
	 * The palette alone is not the theme. `.ffc-dark-mode` is put on `<html>` by
	 * `AssetHelper::enqueue_dark_mode()`, and without it every `var(--ffc-*)` on
	 * the page resolves to the light block — no matter how thoroughly the sheet
	 * was tokenised. That is a silent failure with the worst possible shape: the
	 * CSS looks converted, the guard above passes, and the screen is simply
	 * always light.
	 *
	 * It was live on three public surfaces at once — the calendar, the audience
	 * and the recruitment shortcodes — and the 6.24.0 smoke reported all three
	 * as "still light" **after** their stylesheets had been fully converted.
	 *
	 * The check is per **method**, not per file: a class may enqueue on several
	 * hooks and only one of them is the screen that carries the palette.
	 *
	 * @return void
	 */
	/**
	 * Files under `includes/` whose source enqueues the palette.
	 *
	 * A hand-rolled recursive `scandir`, deliberately NOT the
	 * `RecursiveIteratorIterator` the scan it checks uses: two readings of the
	 * same directory tree agree only when both see it whole.
	 *
	 * @return array<string, true>
	 */
	private static function files_matching_palette_enqueue(): array {
		$root  = dirname( __DIR__, 2 );
		$found = array();
		$stack = array( $root . '/includes' );

		while ( array() !== $stack ) {
			$dir     = (string) array_pop( $stack );
			$entries = scandir( $dir );

			foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
				if ( '.' === $entry || '..' === $entry ) {
					continue;
				}

				$path = $dir . '/' . $entry;

				if ( is_dir( $path ) ) {
					$stack[] = $path;
					continue;
				}

				if ( ! str_ends_with( $path, '.php' ) ) {
					continue;
				}

				if ( preg_match( self::PALETTE_ENQUEUE, (string) file_get_contents( $path ) ) ) {
					$found[ str_replace( $root . '/', '', $path ) ] = true;
				}
			}
		}

		return $found;
	}

	public function test_a_method_that_enqueues_the_palette_also_enqueues_the_toggle(): void {
		$offenders = array();
		$seen      = 0;
		$allowed   = self::TOGGLE_NOT_NEEDED;

		$enqueues_palette = array();
		$files_seen       = array();

		// The recount is taken BEFORE the walk and by a different traversal, on
		// purpose: computing it inside the loop makes it circular -- skipping a
		// file skips both sides and the difference holds at zero, the shape
		// `CLAUDE.md` calls worse than useless. The first version of this recount
		// did live in the loop, and the mutation that isolates what the fix buys
		// is a narrow one: skip a single palette-enqueuing file that no
		// TOGGLE_NOT_NEEDED entry names. The staleness check below cannot see
		// that (no listed entry moved) and neither can a circular recount, so
		// both stay green while the rule silently covers one file fewer. The
		// independent recount is the only assertion here that fails.
		$files_with_enqueue = self::files_matching_palette_enqueue();

		$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/includes' ) );
		foreach ( $it as $file ) {
			if ( ! $file instanceof \SplFileInfo || 'php' !== $file->getExtension() ) {
				continue;
			}

			$php  = (string) file_get_contents( $file->getPathname() );
			$rel  = str_replace( dirname( __DIR__, 2 ) . '/', '', $file->getPathname() );
			$body = preg_split( '/\n\t(?:public|protected|private)[^\n]*function\s+(\w+)/', $php, -1, PREG_SPLIT_DELIM_CAPTURE );

			if ( ! is_array( $body ) ) {
				continue;
			}


			for ( $i = 1; $i < count( $body ); $i += 2 ) {
				$method = (string) $body[ $i ];
				$code   = (string) ( $body[ $i + 1 ] ?? '' );

				// Only methods that put ffc-common itself on the page: that is
				// the one sheet whose presence means "this screen is painted by
				// the plugin's palette".
				if ( ! preg_match( self::PALETTE_ENQUEUE, $code ) ) {
					continue;
				}

				++$seen;

				$id                      = "{$rel}::{$method}()";
				$enqueues_palette[ $id ] = ( false !== strpos( $code, 'enqueue_dark_mode(' ) );

				$files_seen[ $rel ] = true;

				if ( isset( $allowed[ $id ] ) ) {
					continue;
				}

				if ( ! $enqueues_palette[ $id ] ) {
					$offenders[] = $id;
				}
			}
		}

		// THE WALK MAY NOT COVER PART OF ITS POPULATION (#1435, the #1428 rule).
		//
		// `assertGreaterThan( 4, $seen )` stood here and was a bare floor: it was
		// tight against the handful of enqueue methods that existed when it was
		// written and is slack against the dozen there are now, so a walk that
		// lost most of the tree would still pass. The recount below is exact and
		// independent in BOTH senses -- a different traversal (the file's own
		// source, read whole) and a different unit (files rather than methods):
		// every file whose source carries the enqueue must have contributed at
		// least one method to the scan. That fails when the walk misses a file
		// and when `preg_split` stops finding methods inside one, and it needs no
		// maintenance, because adding an enqueue moves both sides.
		$this->assertSame(
			array(),
			array_values( array_diff( array_keys( $files_with_enqueue ), array_keys( $files_seen ) ) ),
			'A file enqueues the palette and the method-level scan reported nothing from it: the walk'
			. ' is reading part of the tree, or the method split stopped matching.'
		);

		// THE EXCEPTION MAY NOT OUTLIVE WHAT IT EXCUSES (#1435).
		//
		// The old check here asked only whether the listed METHOD still exists,
		// which is the weaker half -- and the comment it carried ("an allowlist
		// that outlives its usage is a lie the next reader inherits") asked for
		// the stronger one. An entry earns its place only while its method still
		// puts the palette on the page AND still omits the toggle: a method that
		// stopped enqueuing the palette is outside this rule altogether, and one
		// that gained `enqueue_dark_mode()` satisfies the rule and needs no
		// excuse. Both retire the entry, and only the first was caught before.
		$stale = array();
		foreach ( array_keys( $allowed ) as $entry ) {
			if ( ! isset( $enqueues_palette[ $entry ] ) ) {
				$stale[] = $entry . ' (no longer enqueues the palette)';
				continue;
			}
			if ( $enqueues_palette[ $entry ] ) {
				$stale[] = $entry . ' (now enqueues the toggle too)';
			}
		}

		$this->assertSame(
			array(),
			$stale,
			"TOGGLE_NOT_NEEDED entries that no longer excuse anything — drop them to lock the win"
			. " in:\n  " . implode( "\n  ", $stale )
		);

		$this->assertSame(
			array(),
			$offenders,
			"A method puts the palette on the page without putting the dark-mode toggle:\n  "
			. implode( "\n  ", $offenders )
			. "\n\nWithout AssetHelper::enqueue_dark_mode() the .ffc-dark-mode class never reaches"
			. "\n<html>, and every var(--ffc-*) resolves through the light block — the screen stays"
			. "\nlight however tokenized the sheet is."
		);
	}

	// ==================================================================
	// Direction C — the token has to exist
	// ==================================================================

	/**
	 * Custom properties set per element by PHP, not declared in any stylesheet.
	 *
	 * These are data, not palette: the audience colour an operator picked. They
	 * arrive through `style="--ffc-color: …"` on the element, so no `:root`
	 * declares them and none should.
	 *
	 * @var array<string, string>
	 */
	private const INLINE_PROPERTIES = array(
		'--ffc-color'           => 'a cor da audiência/motivo, escrita no style= do elemento',
		'--ffc-terminal-height' => 'the terminal window\'s measured height, written on <html> by ffc-terminal-kiosk.js (#3017)',
	);

	/**
	 * `var(--ffc-x)` must name a property something actually declares.
	 *
	 * This is the half a reader never sees. `var(--ffc-border-medium, #c3c4c7)`
	 * looks like a token with a sensible fallback; the token was never declared,
	 * so the **fallback is what paints** — in both themes, which is precisely
	 * the dark-mode defect the token was supposed to prevent. Seven such names
	 * were live when this landed (`--ffc-bg-subtle`, `--ffc-card-bg`,
	 * `--ffc-warning-dark`, …), one of them inside the very badge #1116 fixed.
	 *
	 * Nothing reports it: the CSS is valid, the page renders, and the colour is
	 * plausible. Only a cross-file comparison sees it.
	 */
	public function test_every_token_read_is_declared_somewhere(): void {
		$declared = array();
		$used     = array();

		foreach ( self::stylesheets() as $name => $path ) {
			$css = (string) file_get_contents( $path );

			if ( preg_match_all( '/(--ffc-[a-z0-9-]+)\s*:/i', $css, $m ) ) {
				foreach ( $m[1] as $token ) {
					$declared[ strtolower( $token ) ] = true;
				}
			}
			if ( preg_match_all( '/var\(\s*(--ffc-[a-z0-9-]+)/i', $css, $m ) ) {
				foreach ( array_unique( $m[1] ) as $token ) {
					$used[ strtolower( $token ) ][] = $name;
				}
			}
		}

		// THE SELF-CHECK IS EXACT, NOT A FLOOR (#1435).
		//
		// `assertGreaterThan( 50, … )` stood here for both scans, and a floor is
		// not a detector: the palette declares 91 tokens, so a scan that lost a
		// third of them stayed green. Both sides below are derived from a second
		// reading and both move on their own when the CSS changes.
		//
		// Declarations: all but two sheets declare nothing, so "every sheet
		// contributed" would be false. What IS exact is that every token
		// `ffc-common.css` declares must be in `$declared` -- the palette is
		// where they live, read here on its own.
		$palette = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/ffc-common.css' );
		preg_match_all( '/(--ffc-[a-z0-9-]+)\s*:/i', $palette, $palette_tokens );

		$this->assertSame(
			array(),
			array_values( array_diff( array_map( 'strtolower', array_unique( $palette_tokens[1] ) ), array_keys( $declared ) ) ),
			'A token ffc-common.css declares is missing from the declaration scan: it is reading part of'
			. ' the palette and reporting as if it had read all of it.'
		);

		// Usage: every sheet whose source carries `var(--ffc-` must appear among
		// the files the usage scan recorded. The two that carry none are
		// `ffc-pdf-core.css` and `ffc-code-editor-dark.css`, deliberately
		// palette-less, and this shape needs no exception for them -- it asks
		// only about the sheets that do.
		$expected_users = array();
		foreach ( self::stylesheets() as $name => $path ) {
			if ( false !== strpos( (string) file_get_contents( $path ), 'var(--ffc-' ) ) {
				$expected_users[ $name ] = true;
			}
		}

		$seen_users = array();
		foreach ( $used as $files ) {
			foreach ( $files as $name ) {
				$seen_users[ $name ] = true;
			}
		}

		$this->assertSame(
			array(),
			array_values( array_diff( array_keys( $expected_users ), array_keys( $seen_users ) ) ),
			'A sheet reads a token and the usage scan recorded nothing from it.'
		);

		$orphans = array();
		foreach ( $used as $token => $files ) {
			if ( isset( $declared[ $token ] ) || isset( self::INLINE_PROPERTIES[ $token ] ) ) {
				continue;
			}
			$orphans[] = $token . ' (' . implode( ', ', array_unique( $files ) ) . ')';
		}

		$this->assertSame(
			array(),
			$orphans,
			"var(--ffc-x) names a property nothing declares — what paints is the fallback,"
			. "\nin BOTH themes, which is exactly the defect the token exists to prevent:\n  "
			. implode( "\n  ", $orphans )
			. "\n\nUse a declared token, or declare the new one in both blocks of ffc-common.css."
			. "\nIf the property is written in the element's style=, record it in INLINE_PROPERTIES."
		);
	}

	// ==================================================================
	// Autoverificação
	// ==================================================================

	/**
	 * The guard's own floor.
	 *
	 * `assertSame( array(), $offenders )` is satisfied by a scan that found
	 * nothing to look at — the shape #1094 found in four guards at once. Both
	 * scans are pinned here: the stylesheet list, and the enqueue-call list.
	 */
	public function test_neither_scan_can_collapse_in_silence(): void {
		// THE TWO FLOORS HERE WERE BOTH `> 20` AND BOTH WERE SLACK (#1435).
		//
		// Tight against the sheets and enqueue calls that existed when they were
		// written, slack against the 28 and the 23 there are now -- a scan that
		// lost a quarter of either stayed green. Both are exact recounts by an
		// independent traversal now, so adding a sheet or a call moves both sides
		// and neither needs maintenance.
		$sheets = self::stylesheets();

		$this->assertSame(
			self::sheet_names_by_scandir(),
			array_keys( $sheets ),
			'The stylesheet glob and an independent `scandir` disagree about which sheets exist: the scan'
			. ' is reading some of them and reporting as if it had read all of them.'
		);

		$calls = self::style_calls();

		$this->assertSame(
			array(),
			array_values( array_diff( self::files_with_style_call(), array_unique( array_column( $calls, 'file' ) ) ) ),
			'A file calls wp_enqueue_style()/wp_register_style() and the call scan recorded nothing from'
			. ' it: the walk missed the file, or the argument match stopped matching.'
		);

		$this->assertContains( 'ffc-common', array_column( $calls, 'handle' ), 'The enqueue scan does not see ffc-common.' );

		// THE LITERAL SCANNER NEEDS NO FLOOR OF ITS OWN (#1435).
		//
		// `assertGreaterThan( 100, count( self::literals( … ) ) )` stood here, and
		// `CLAUDE.md` says a share or a second copy of a scan's own filter is the
		// wrong answer for a scan that filters by property. The right answer was
		// that the check is redundant: BUDGET is asserted in BOTH directions --
		// `test_no_stylesheet_exceeds_its_literal_budget` and
		// `test_the_literal_budget_is_not_slack` -- so found must EQUAL the
		// budget for every sheet. A literal scanner that collapsed would report
		// zero for all 28 and the slack direction fires on all 28. Deleted rather
		// than converted.

		// Every INLINE_PROPERTIES entry must still be read by some stylesheet —
		// an allowlist that outlives its usage is a lie the next reader inherits.
		$css_all = '';
		foreach ( $sheets as $path ) {
			$css_all .= (string) file_get_contents( $path );
		}
		foreach ( array_keys( self::INLINE_PROPERTIES ) as $token ) {
			$this->assertStringContainsString(
				'var(' . $token,
				str_replace( ' ', '', $css_all ),
				"INLINE_PROPERTIES lists {$token}, which no sheet reads."
			);
		}

		// …and must not read an id selector as a colour.
		$this->assertSame(
			array(),
			self::literals( $sheets['ffc-calendar-editor.css'] ),
			'#ffc-add-working-hour is a selector, not a colour.'
		);
	}

	// ==================================================================
	// Direção D — a cor herdada (#1126, quinta rodada)
	// ==================================================================

	/**
	 * The base pair, and the reason it is a rule rather than a habit.
	 *
	 * Text that declares no colour of its own inherits one from OUTSIDE this
	 * repository: in wp-admin from core's `body { color: #3c434a }`, on a public
	 * page from the active theme. Both are near-black, so on a dark ground such
	 * text measures **1,28:1** — which is what the `[ffc_audience]` legend and
	 * the reregistration tab's `<label>Modelo:` were, while every *declared*
	 * pair in those same sheets measured fine. `DarkModeCssTest` cannot see it
	 * by construction: it compares pairs, and here one half is not declared.
	 *
	 * So the palette carries one rule that gives the inherited value a
	 * theme-aware default at each root we own, and this test pins two things
	 * about it: it exists and paints through a token, and every selector in it
	 * still names a wrapper the markup actually renders. The second half is the
	 * staleness check — a root that gets renamed leaves a rule that silently
	 * covers nothing, and the symptom is one screen of grey-on-grey.
	 */
	public function test_the_dark_mode_base_pair_exists_and_uses_a_token(): void {
		$css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/ffc-common.css' );
		$css = (string) preg_replace( '#/\*.*?\*/#s', '', $css );

		$this->assertMatchesRegularExpression(
			'/:root\.ffc-dark-mode\s+body\.wp-admin\s*,/',
			$css,
			'The base rule vanished from the dark block — every text with no colour of its own inherits core\'s #3c434a again.'
		);

		$this->assertStringNotContainsString(
			":root.ffc-dark-mode body {",
			$css,
			'`body` without `.wp-admin` also repaints the THEME\'s text on public pages, which is not ours.'
		);

		$this->assertSame(
			'var(--ffc-text)',
			self::base_pair_colour( $css ),
			'The base rule must paint through a token — a literal here is the defect the block exists to fix.'
		);
	}

	/**
	 * The base pair paints TEXT light; the canvas has to follow, or every page
	 * title and list count sits light-on-light on core's `#f0f0f1`. That shipped:
	 * cards and tables were dark, the page around them was not, and the title of
	 * every FFC screen vanished in dark mode. The text-on-background pair is
	 * measured in DarkModeCssTest; this pins that the background is painted.
	 */
	public function test_the_dark_mode_paints_the_admin_canvas(): void {
		$css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/ffc-common.css' );
		$css = (string) preg_replace( '#/\*.*?\*/#s', '', $css );

		$this->assertMatchesRegularExpression(
			'/:root\.ffc-dark-mode\s+body\.wp-admin\s*\{[^{}]*background-color:\s*var\(--ffc-bg\)/',
			$css,
			'The dark admin canvas vanished: the light text of the base pair is back on core\'s light page.'
		);
	}

	public function test_the_dark_mode_base_pair_names_only_live_roots(): void {
		$css      = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/ffc-common.css' );
		$selector = self::base_pair_selector( (string) preg_replace( '#/\*.*?\*/#s', '', $css ) );

		$roots = array();
		foreach ( explode( ',', $selector ) as $part ) {
			$part = trim( $part );
			if ( preg_match( '/\.(ffc-[\w-]+)$/', $part, $m ) ) {
				$roots[] = $m[1];
			}
		}

		// THE ROOTS ARE A FROZEN REGISTER, NOT A FLOOR (#1435).
		//
		// `assertGreaterThanOrEqual( 3, … )` is satisfied by a selector parse that
		// lost one of four; an exact comparison tolerates nothing. `body.wp-admin`
		// is absent on purpose -- the loop above captures `.ffc-*` roots only, and
		// the admin half of the base pair carries no `ffc-` class. Adding a fourth
		// frontend root means adding it here, which is maintenance this guard owes
		// rather than a defect to design away.
		sort( $roots );

		$this->assertSame(
			array( 'ffc-cancel-page', 'ffc-rereg-form-container', 'ffc-shortcode' ),
			$roots,
			'The base-pair selector no longer names the roots this guard checks — either a root left the'
			. ' rule (update the register) or the selector parse stopped matching.'
		);

		// THE MARKUP FLOOR WAS A BYTE COUNT AND IS NOW A FILE COUNT (#1435).
		//
		// `strlen( $markup ) > 500000` drifted upward with every commit and said
		// nothing about coverage: a walk that lost a third of the tree still
		// cleared it. What matters is that the walk saw every file, so the recount
		// is exact and by a different traversal.
		$sources = self::php_and_template_sources();

		$this->assertSame(
			self::source_count_by_scandir(),
			count( $sources ),
			'The markup walk and an independent `scandir` disagree about how many PHP sources there are:'
			. ' a root the base pair names could read as unrendered because the file was never opened.'
		);

		$markup = '';
		foreach ( $sources as $path ) {
			$markup .= (string) file_get_contents( $path );
		}

		foreach ( $roots as $root ) {
			$this->assertStringContainsString(
				$root,
				$markup,
				"The base rule names .{$root}, which no markup renders — it covers nothing."
			);
		}
	}

	/**
	 * The declaration block of the base-pair rule.
	 *
	 * @param string $css Comment-stripped stylesheet.
	 * @return string The `color` value, or an empty string.
	 */
	private static function base_pair_colour( string $css ): string {
		if ( ! preg_match( '/:root\.ffc-dark-mode\s+body\.wp-admin\s*,[^{}]*\{([^{}]*)\}/s', $css, $m ) ) {
			return '';
		}
		if ( ! preg_match( '/(?<![-\w])color\s*:\s*([^;]+);/', $m[1], $c ) ) {
			return '';
		}

		return trim( $c[1] );
	}

	/**
	 * The selector list of the base-pair rule.
	 *
	 * @param string $css Comment-stripped stylesheet.
	 * @return string
	 */
	private static function base_pair_selector( string $css ): string {
		if ( ! preg_match( '/(:root\.ffc-dark-mode\s+body\.wp-admin\s*,[^{}]*)\{/s', $css, $m ) ) {
			return '';
		}

		return $m[1];
	}

	/**
	 * Every PHP source and template that can render markup.
	 *
	 * @return array<int, string> Absolute paths.
	 */
	private static function php_and_template_sources(): array {
		$root = dirname( __DIR__, 2 );
		$out  = array();

		foreach ( array( $root . '/includes', $root . '/templates' ) as $dir ) {
			$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir ) );
			foreach ( $it as $file ) {
				if ( $file->isFile() && 'php' === $file->getExtension() ) {
					$out[] = $file->getPathname();
				}
			}
		}

		return $out;
	}

	// ==================================================================
	// Direction E — the form control, which does not inherit (#1126)
	// ==================================================================

	/**
	 * Rules that paint a control's ground but leave its text to the browser.
	 *
	 * A `<button>`, `<input>`, `<select>` or `<textarea>` does NOT inherit
	 * `color`: the user agent gives it `buttontext` / `fieldtext`, which is
	 * near-black. So the base pair of Direction D cannot reach it — a control
	 * given one of our dark grounds renders near-black text on it no matter what
	 * any ancestor says. Measured on the audience calendar's month arrows and
	 * "Hoje" button, the two the smoke reported; the same scan found sixteen
	 * more, including every field of the public reregistration form and of the
	 * profile editor, unreported only because nobody had those screens open.
	 *
	 * This one IS statically decidable, which the inherited-colour class is not:
	 * the rule either declares `color` next to its `background` or it does not.
	 *
	 * @return array<string, list<string>> Stylesheet basename => offending selectors.
	 */
	private static function controls_without_a_text_colour(): array {
		$colour = '/(?<![-\w])color\s*:/';
		// A ground that is actually painted — `transparent` and `none` are not.
		$ground = '/(?<![-\w])background(-color)?\s*:\s*(?!none|transparent|0 0|url)/';
		// Text-bearing controls only. A toggle track, a day cell and a
		// `::before` glyph carry no text, so the rule does not apply to them.
		$control = '/(?:^|\s|>)(?:button|textarea|select|input(?:\[[^\]]*\])?|\.[\w-]*(?:btn|input)[\w-]*)$/i';
		// A state modifier inherits the colour of the base rule it overrides,
		// so re-declaring it there would be noise, not safety.
		$modifier = '/::|:disabled|:checked|:hover|:focus|:active/';

		$out = array();
		foreach ( self::stylesheets() as $name => $path ) {
			$css = (string) preg_replace( '#/\*.*?\*/#s', '', (string) file_get_contents( $path ) );
			if ( ! preg_match_all( '/([^{}]+)\{([^{}]*)\}/s', $css, $m, PREG_SET_ORDER ) ) {
				continue;
			}
			foreach ( $m as $rule ) {
				$selector = trim( $rule[1] );
				$body     = $rule[2];
				if ( str_starts_with( $selector, '@' ) || preg_match( $modifier, $selector ) ) {
					continue;
				}
				if ( ! preg_match( $ground, $body ) || preg_match( $colour, $body ) ) {
					continue;
				}
				foreach ( explode( ',', $selector ) as $part ) {
					$part = trim( $part );
					if ( '' !== $part && preg_match( $control, $part ) ) {
						$out[ $name ][] = $part;
					}
				}
			}
		}

		return $out;
	}

	public function test_a_control_given_a_ground_also_declares_its_text_colour(): void {
		$this->assertSame(
			array(),
			self::controls_without_a_text_colour(),
			'A form control does not inherit `color`: whoever paints the ground must paint the text, or the browser uses its own near-black.'
		);
	}

	/**
	 * The scan has to be able to see the shape it forbids, or an empty result
	 * means nothing — the #1071 / #1094 lesson, applied to a new scanner.
	 *
	 * @return void
	 */
	public function test_the_control_scan_can_see_the_shape_it_forbids(): void {
		$offenders = self::detect_controls( ".x button { background: var(--ffc-bg-card); }" );
		$this->assertSame( array( 'x.css' => array( '.x button' ) ), $offenders );

		// …and does not report the two shapes that are correct by construction.
		$this->assertSame(
			array(),
			self::detect_controls( ".x button { color: var(--ffc-text); background: var(--ffc-bg-card); }" ),
			'A rule that declares both halves is correct.'
		);
		$this->assertSame(
			array(),
			self::detect_controls( ".x button:disabled { background: var(--ffc-bg-alt); }" ),
			'A state modifier inherits the colour of the base rule it overrides.'
		);
		$this->assertSame(
			array(),
			self::detect_controls( ".x .ffc-control-toggle-track { background: var(--ffc-bg-alt); }" ),
			'A toggle track carries no text.'
		);
	}

	/**
	 * Run the control scan over one stylesheet's worth of CSS text.
	 *
	 * @param string $css Stylesheet source.
	 * @return array<string, list<string>>
	 */
	private static function detect_controls( string $css ): array {
		$dir  = sys_get_temp_dir() . '/ffc-control-scan-' . uniqid( '', true );
		mkdir( $dir );
		file_put_contents( $dir . '/x.css', $css );

		$colour   = '/(?<![-\w])color\s*:/';
		$ground   = '/(?<![-\w])background(-color)?\s*:\s*(?!none|transparent|0 0|url)/';
		$control  = '/(?:^|\s|>)(?:button|textarea|select|input(?:\[[^\]]*\])?|\.[\w-]*(?:btn|input)[\w-]*)$/i';
		$modifier = '/::|:disabled|:checked|:hover|:focus|:active/';

		$out = array();
		$src = (string) preg_replace( '#/\*.*?\*/#s', '', $css );
		if ( preg_match_all( '/([^{}]+)\{([^{}]*)\}/s', $src, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $rule ) {
				$selector = trim( $rule[1] );
				if ( str_starts_with( $selector, '@' ) || preg_match( $modifier, $selector ) ) {
					continue;
				}
				if ( ! preg_match( $ground, $rule[2] ) || preg_match( $colour, $rule[2] ) ) {
					continue;
				}
				foreach ( explode( ',', $selector ) as $part ) {
					$part = trim( $part );
					if ( '' !== $part && preg_match( $control, $part ) ) {
						$out['x.css'][] = $part;
					}
				}
			}
		}

		unlink( $dir . '/x.css' );
		rmdir( $dir );

		return $out;
	}

	/**
	 * The notice's text nodes are named, and painted through a token.
	 *
	 * The rule above them paints the box and every child inherits it — which is
	 * how it reads in isolation, and how it measured at 13:1 in a Chromium
	 * loaded with WordPress's real admin CSS. On a live install with other
	 * plugins it did not hold: something declares a colour on those nodes
	 * directly, and ANY direct declaration beats an inherited value however
	 * specific its source. Naming the children at 0,3,1 is what fixed it, and
	 * the fix was confirmed on the real install.
	 *
	 * The rule is therefore load-bearing and invisible: delete these five
	 * selectors and nothing else fails, because the box rule still measures
	 * fine and the pair meter compares declared pairs. Same shape as the base
	 * pair of Direction D, and the same reason for pinning it.
	 *
	 * What it does not see — deliberately — is WHICH rule was losing. That was
	 * never identified: the scan ruled out all 28 of our stylesheets and the
	 * five core files that could plausibly carry it. A guard cannot assert
	 * against a rule nobody can name; it can assert that our answer to it is
	 * still here.
	 */
	public function test_the_notice_text_nodes_are_named_and_use_a_token(): void {
		$css = (string) preg_replace(
			'#/\*.*?\*/#s',
			'',
			(string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/ffc-common.css' )
		);

		if ( ! preg_match( '/(:root\.ffc-dark-mode\s+\.notice\s+p\s*,[^{}]*)\{([^{}]*)\}/s', $css, $m ) ) {
			$this->fail( 'The rule naming the notice\'s text nodes vanished — without it the text inherits again, and nothing else fails.' );
		}

		foreach ( array( '.notice p', '.notice li', '.notice strong' ) as $needed ) {
			$this->assertStringContainsString(
				$needed,
				$m[1],
				"The rule stopped covering `{$needed}`."
			);
		}

		$this->assertMatchesRegularExpression(
			'/(?<![-\w])color\s*:\s*var\(--ffc-[\w-]+\)/',
			$m[2],
			'The notice must paint through a token — a literal here is the defect the block exists to fix.'
		);

		// And never with `!important`: answering `!important` with `!important`
		// starts a war the next third-party sheet wins (#1141).
		$this->assertStringNotContainsString(
			'!important',
			$m[2],
			'Escalating to `!important` here is a war the next sheet wins.'
		);
	}

	/**
	 * The shared modal keeps its `.ffc-shortcode` scope.
	 *
	 * This guard was written in #1150 for a reason that no longer applies, and
	 * the history is the useful part. There was a second `.ffc-modal` in
	 * `ffc-reregistration-admin.css`, written WITHOUT a scope prefix, and since
	 * `ffc-common` is a DECLARED dependency of that sheet, both loaded on the
	 * same screen. The prefix was then the ONLY thing keeping the shared rules
	 * off the admin modal — drop it "to tidy up" and that screen inherited a
	 * 500px flex-centred box it was never built for, with nothing red: the
	 * literal ratchet, the pair meter and the dependency direction all stayed
	 * green, because every rule involved was still tokenised and still declared.
	 *
	 * #1154 renamed the admin one to `ffc-rereg-modal*`, so the two names no
	 * longer meet. What #1150 measured is still true — they are different
	 * components, one centring by flex at 500px and the other positioning by
	 * `margin-top` at 820px with an `h2` title — but "separate" no longer rests
	 * on a selector continuing to exist.
	 *
	 * The guard stays, for the ordinary reason every frontend rule has one: a
	 * `.ffc-modal` rule without the prefix reaches whatever the site's theme
	 * calls a modal. That is a weaker claim than the one it was born with, and
	 * it is the honest one.
	 *
	 * @return void
	 */
	public function test_the_shared_modal_keeps_its_scope_prefix(): void {
		$css = (string) preg_replace(
			'#/\*.*?\*/#s',
			'',
			(string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/ffc-common.css' )
		);

		$unscoped = array();
		if ( preg_match_all( '/^([^{}\n]*\.ffc-modal[\w-]*[^{}\n]*)\{/m', $css, $m ) ) {
			foreach ( $m[1] as $selector ) {
				foreach ( explode( ',', $selector ) as $part ) {
					$part = trim( $part );
					if ( '' !== $part && ! str_contains( $part, '.ffc-shortcode' ) ) {
						$unscoped[] = $part;
					}
				}
			}
		}

		$this->assertNotSame( array(), $m[1] ?? array(), 'The modal scan collapsed.' );
		$this->assertSame(
			array(),
			$unscoped,
			'A modal rule without `.ffc-shortcode` in the palette: the sheet loads on the frontend, so it reaches whatever the site theme calls a modal.'
		);
	}


	/**
	 * The reregistration admin modal keeps a name of its own.
	 *
	 * It was `.ffc-modal` — the same name as the shared component, on a sheet
	 * that loads alongside it. #1150 established they are different components
	 * and kept them apart with the `.ffc-shortcode` prefix; #1154 finished the
	 * job by renaming this one, so the separation rests on the names rather
	 * than on a selector continuing to exist.
	 *
	 * The assertion is the absence, not the presence: a half-done rename that
	 * left one `.ffc-modal` rule behind would satisfy a check for the new name
	 * while the old one still collides.
	 *
	 * @return void
	 */
	public function test_the_reregistration_admin_modal_keeps_its_own_name(): void {
		$css = (string) preg_replace(
			'#/\*.*?\*/#s',
			'',
			(string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/ffc-reregistration-admin.css' )
		);

		preg_match_all( '/(?<![\w-])\.ffc-rereg-modal[\w-]*/', $css, $renamed );
		$this->assertNotSame( array(), $renamed[0], 'The admin modal scan collapsed — no rule found.' );

		preg_match_all( '/(?<![\w-])\.?ffc-modal[\w-]*/', $css, $leftover );
		$this->assertSame(
			array(),
			$leftover[0],
			'`ffc-modal` is left over in the reregistration admin sheet: the name collides with `ffc-common.css`\'s shared component again.'
		);
	}

	public function test_every_budget_entry_names_a_real_stylesheet(): void {
		$known = array_keys( self::stylesheets() );

		foreach ( array_keys( self::BUDGET ) as $name ) {
			$this->assertContains( $name, $known, "BUDGET names {$name}, which does not exist." );
		}
	}
}
