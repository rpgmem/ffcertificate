<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * No client names a captcha field (#1307, #3304).
 *
 * This is the shape #1305 shipped in. The certificate verification handler
 * built its request out of the fields it knew about:
 *
 *     FFC.request('ffc_verify_certificate', {
 *         ffc_auth_code:     authCode,
 *         ffc_captcha_ans:   captchaAns,    // math
 *         ffc_captcha_hash:  captchaHash,   // math
 *         ffc_honeypot_trap: honeypot
 *     })
 *
 * ALTCHA posts one field named `altcha`. It was on no list, so the proof the
 * visitor had just watched the widget produce was never sent, and a public page
 * answered "Please complete the verification" to every attempt until somebody
 * reported it. The fix was to stop enumerating: all four surfaces now submit the
 * whole form, so a field a future provider introduces travels on its own.
 *
 * **What has no guard is the enumerating coming back.** `AjaxWiringTest`
 * cross-checks action names, never payload shape. So this states the property
 * the fix established: anything that submits must send the form. The code that
 * REFRESHED a math challenge was the one exception, and it left with the math
 * challenge (#3304), so the register of exceptions is empty and stays empty.
 *
 * It sees names, never behaviour — a client that submits nothing at all names
 * no captcha field and passes. That case needs resolving which actions are
 * captcha-guarded, and #1307 parks it with the reason: the certificate form
 * reaches the gate through `Frontend\Submission\SecurityFieldsGuard`, a composed
 * class that is not an AJAX handler, so a scan resolving one hop would report
 * the guarded set as smaller than it is and read as clean.
 *
 * @coversNothing
 */
class CaptchaFieldNameTest extends TestCase {

	/**
	 * Field names that are unambiguous wherever they appear.
	 *
	 * The pair the removed math challenge posted means "the captcha field" and
	 * nothing else, so a client reaching for it again is caught. `altcha` is
	 * deliberately NOT here: the same token is the custom element
	 * (`altcha-widget`), a CSS class (`ffc-altcha-row`), the widget's i18n store
	 * (`window.$altcha`) and the provider id in both dispatches
	 * (`payload.provider === 'altcha'`). It is matched by POSITION instead, in
	 * {@see self::FIELD_POSITION_PATTERNS}.
	 *
	 * @var list<string>
	 */
	private const UNAMBIGUOUS_FIELDS = array(
		'ffc_captcha_ans',
		'ffc_captcha_hash',
	);

	/**
	 * Where a name is being used AS a field name.
	 *
	 * Narrow on purpose: the point is to catch a client reaching for the field,
	 * not one mentioning the provider.
	 *
	 * @var list<string>
	 */
	private const FIELD_POSITION_PATTERNS = array(
		'/\[\s*name\s*=\s*[\'"]altcha[\'"]\s*\]/',   // input[name="altcha"]
		'/\bname\s*=\s*[\'"]altcha[\'"]/',            // name="altcha"
		'/[\'"]?\baltcha\b[\'"]?\s*:/',               // { altcha: … } / 'altcha':
	);

	/**
	 * Absolute path of the non-minified script directory.
	 */
	private function js_dir(): string {
		return dirname( __DIR__, 2 ) . '/assets/js';
	}

	/**
	 * Every non-minified script, basename => source with comments removed.
	 *
	 * **Comments are stripped, and that is not tidiness.** `ffc-frontend.js`
	 * carries two comments naming `altcha` — they are the explanation of the
	 * #1305 fix, written where the fix is. A scan that read them would fail on
	 * its own rationale, which is the fastest way to get a guard deleted.
	 *
	 * @return array<string, string>
	 */
	private function sources(): array {
		$found = array();

		foreach ( (array) glob( $this->js_dir() . '/*.js' ) as $path ) {
			$path = (string) $path;
			if ( substr( $path, -7 ) === '.min.js' ) {
				continue;
			}

			$found[ basename( $path ) ] = self::strip_comments( (string) file_get_contents( $path ) );
		}

		return $found;
	}

	/**
	 * Source with comments removed.
	 *
	 * A method rather than two lines inline so the stripping can be tested on
	 * its own — see `test_a_field_named_in_a_comment_is_not_a_finding()`. It is
	 * the second thing in this file whose absence would otherwise change
	 * nothing measurable, and this session's own lesson is that such a
	 * safeguard either earns a falsifiable test or should not be there.
	 *
	 * `(^|\s)` before `//` is deliberate: it keeps `https://…` inside a string
	 * literal intact, which a bare `//` rule would cut the line at.
	 *
	 * @param string $source Raw script.
	 * @return string
	 */
	private static function strip_comments( string $source ): string {
		$source = (string) preg_replace( '#/\*.*?\*/#s', '', $source );

		return (string) preg_replace( '#(^|\s)//.*$#m', '$1', $source );
	}

	/**
	 * The captcha field names one comment-stripped source reaches for.
	 *
	 * @param string $source Comment-stripped script.
	 * @return list<string>
	 */
	private static function names_in( string $source ): array {
		$hits = array();

		foreach ( self::UNAMBIGUOUS_FIELDS as $field ) {
			if ( false !== strpos( $source, $field ) ) {
				$hits[] = $field;
			}
		}

		foreach ( self::FIELD_POSITION_PATTERNS as $pattern ) {
			if ( 1 === preg_match( $pattern, $source ) ) {
				$hits[] = 'altcha';
				break;
			}
		}

		return $hits;
	}

	/**
	 * Files naming a captcha field, basename => the names found.
	 *
	 * @return array<string, list<string>>
	 */
	private function namers(): array {
		$namers = array();

		foreach ( $this->sources() as $file => $source ) {
			$hits = self::names_in( $source );
			if ( array() !== $hits ) {
				$namers[ $file ] = $hits;
			}
		}

		return $namers;
	}

	/**
	 * Self-check: the scan reads the scripts, and it finds a name in code.
	 *
	 * The #1071 / #1094 rule every guard here carries. The register of files
	 * allowed to name a field reached zero with #3304, so the tree no longer
	 * proves the matcher works; a synthetic source does, one per way a client
	 * can reach for a field, and the script count is taken by a second
	 * traversal (`scandir`) so a scan that loses files fails.
	 */
	public function test_the_scan_reads_the_scripts_and_finds_names(): void {
		$sources = $this->sources();
		$listed  = array_values(
			array_filter(
				(array) scandir( $this->js_dir() ),
				static fn( $f ) => '.js' === substr( (string) $f, -3 ) && '.min.js' !== substr( (string) $f, -7 )
			)
		);

		$this->assertDirectoryExists( $this->js_dir() );
		$this->assertSame( count( $listed ), count( $sources ), 'The scan read a different set of scripts than the directory holds.' );
		$this->assertGreaterThan( 20, count( $sources ), 'Far fewer scripts than this repository has.' );

		$this->assertSame( array( 'ffc_captcha_ans' ), self::names_in( "data.ffc_captcha_ans = x;" ) );
		$this->assertSame( array( 'ffc_captcha_hash' ), self::names_in( "\$form.find('input[name=\"ffc_captcha_hash\"]')" ) );
		$this->assertSame( array( 'altcha' ), self::names_in( "\$form.find('input[name=\"altcha\"]')" ) );
		$this->assertSame( array( 'altcha' ), self::names_in( "FFC.request('x', { altcha: proof })" ) );
		$this->assertSame( array(), self::names_in( "if (payload.provider === 'altcha') { reset(); }" ), 'Naming the provider is not naming the field.' );
	}

	/**
	 * Self-check: a name written in PROSE is not a finding.
	 *
	 * Asserted on a synthetic source rather than on whichever file happens to
	 * carry such a comment today. The first version of this test pointed at
	 * `ffc-frontend.js`, whose two `altcha` comments explain the #1305 fix —
	 * and it could not fail, because that prose matches no field-position
	 * pattern anyway. A safeguard nothing can break is not one.
	 *
	 * The case is real rather than hypothetical: the fix's own rationale lives
	 * in comments beside the code it changed, and a guard that failed on its
	 * own explanation would be deleted within a release.
	 */
	public function test_a_field_named_in_a_comment_is_not_a_finding(): void {
		$prose = <<<'JS'
			// The ffc_captcha_ans field used to be listed here by hand.
			/* Under ALTCHA the posted field is name="altcha", which was on no list. */
			var url = 'https://example.invalid/ffc_captcha_hash';
			FFC.request('ffc_x', $form.serialize());
JS;

		$stripped = self::strip_comments( $prose );

		$this->assertStringNotContainsString( 'ffc_captcha_ans', $stripped, 'A line comment survived the stripper.' );
		$this->assertStringNotContainsString( 'name="altcha"', $stripped, 'A block comment survived the stripper.' );
		$this->assertStringContainsString(
			'https://example.invalid',
			$stripped,
			'The `//` of a URL was treated as a comment, which would silently truncate real code.'
		);
	}

	/**
	 * Self-check: the file whose comments prompted the stripper is still clean.
	 *
	 * `ffc-frontend.js` names `altcha` twice, in comments, and in no other way
	 * — that is the file #1305 fixed, and the comments are the fix's rationale.
	 * If it ever shows up as a namer, either the stripper broke or that file
	 * went back to reaching for the field by hand. Both are worth failing on.
	 */
	public function test_a_file_naming_a_field_only_in_comments_is_not_a_namer(): void {
		$raw = (string) file_get_contents( $this->js_dir() . '/ffc-frontend.js' );

		$this->assertStringContainsString(
			'`altcha`',
			$raw,
			'The canary is gone: ffc-frontend.js no longer mentions the field in prose, so this test proves nothing. Point it at another file that does.'
		);

		$this->assertArrayNotHasKey( 'ffc-frontend.js', $this->namers() );
	}

	/**
	 * Self-check: skipping the minified bundles is a real exclusion.
	 *
	 * They carry the same tokens, so scanning them would report any future
	 * namer twice — asserted rather than assumed, because an exclusion that
	 * excludes nothing is a line nobody can question later.
	 */
	public function test_the_minified_bundles_would_have_matched(): void {
		$minified = (array) glob( $this->js_dir() . '/*.min.js' );

		$this->assertNotEmpty( $minified, 'No minified bundle to exclude: the exclusion is dead.' );
		$this->assertStringContainsString( 'altcha-widget', (string) file_get_contents( $this->js_dir() . '/ffc-frontend-helpers.min.js' ) );
		foreach ( array_keys( $this->sources() ) as $file ) {
			$this->assertStringEndsNotWith( '.min.js', $file );
		}
	}

	/**
	 * The guard itself: no script names a captcha field.
	 */
	public function test_no_script_names_a_captcha_field(): void {
		$found = array();
		foreach ( $this->namers() as $file => $fields ) {
			$found[] = $file . ' (' . implode( ', ', $fields ) . ')';
		}

		$this->assertSame(
			array(),
			$found,
			'These scripts name a captcha field. A path that SUBMITS must send the whole form instead — enumerating the fields is how #1305 left ALTCHA unsendable on a public page. A path that must refresh a challenge by field name is a new decision, not an exemption to add here.'
		);
	}
}
