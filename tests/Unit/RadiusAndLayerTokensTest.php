<?php
/**
 * Radius and stacking-layer guard (#1171).
 *
 * Two small scales that the #1167 audit found in opposite states. `--ffc-radius-*`
 * was **half adopted** — 82 declarations read it against 186 literals, and 71 of
 * those literals were the `4px` the token already was. `z-index` had **no scale at
 * all**: `1`, `2`, `10`, `100`, `1000`, `9999`, `100000`, `100050`, `100100`,
 * `999999`, `2147483647`.
 *
 * Adoption moved nothing — the 149 radius and 16 layer values converted are all
 * identities, proved by resolving the 294 declarations back to their literal
 * before and after and comparing.
 *
 * **The four escalation values were deliberately NOT collapsed.** `9999`,
 * `100001`, `999999` and the `2147483647` in the PDF sheet are four different
 * answers to one question — "be above the wp-admin bar, which is 99999" — and
 * that is the signature of a stacking war, not a scale waiting to be applied.
 * Collapsing them changes the ORDER between elements on the screens where they
 * coexist, which is a behaviour change rather than a conversion, and it needs
 * screen-by-screen verification. They stay literal, in the budget, visible.
 *
 * `999999` was the exception that could be named without collapsing anything
 * (#1837): it was already the value of every full-screen editor overlay, so
 * `--ffc-z-topmost` declares that same number and the order between those
 * overlays and every `modal` element is unchanged. The other three stay literal.
 *
 * Dependency-free on purpose — it reads source text only.
 *
 * @package FreeFormCertificate\Tests\Unit
 */

declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use FreeFormCertificate\Tests\Support\CssSelectors;
use PHPUnit\Framework\TestCase;

/**
 * @coversNothing
 */
final class RadiusAndLayerTokensTest extends TestCase {

	/**
	 * Sheets that must NOT read any `var(--ffc-*)`.
	 *
	 * Both are enqueued **without** `ffc-common` on purpose — print is light by
	 * definition, and the editor theme is dark in both themes. A token there is
	 * undeclared, and an undeclared custom property invalidates the WHOLE
	 * declaration rather than falling back (#1126). The radius/layer conversion
	 * hit both and `AdminStylesheetTokensTest` direction B is what caught it, so
	 * this list exists to keep the next conversion from rediscovering it.
	 */
	private const NO_PALETTE = array( 'ffc-pdf-core.css', 'ffc-code-editor-dark.css' );

	/**
	 * The declared steps of each scale.
	 */
	// `full` and `pill` are not steps of the ladder -- they are ROLES, and that
	// is why they close the list: circle and pill. `pill` arrived in #1193, when
	// the badge's shape left a PHP literal for the base sheet's `.ffc-pill`.
	private const RADIUS_STEPS = array( 'xs', 'sm', 'md', 'lg', 'full', 'pill' );
	private const LAYER_STEPS  = array( 'raised', 'sticky', 'dropdown', 'overlay', 'modal', 'topmost' );

	/**
	 * Radius literals still allowed per stylesheet. `0` is not a radius.
	 *
	 * 40 remained of 186 when this was written, #1881 took one more (the
	 * loading spinner that left ffc-pdf-core.css) and #2089 another (the
	 * unemitted spinner section of that sheet), and #2210 a third (the
	 * calendar day badge, now the `xs` step). The frequent ones were
	 * `10px` (10), `5px` (6), `2px` (5) and `11px` (5) — near-misses that a step would have to be invented for, and
	 * inventing a step per value is how a scale becomes a dictionary.
	 */
	private const RADIUS_BUDGET = array(
		'ffc-admin-settings.css'         => 2,
		'ffc-admin.css'                  => 2,
		// The app's 26px switch track (#3112): half its height, as the base
		// track's 11px in ffc-common is for 22px; no step fits either.
		'ffc-app-notification-preferences.css' => 1,
		'ffc-audience.css'               => 1,
		'ffc-certificates-dashboard.css' => 2,
		'ffc-code-editor-dark.css'       => 2,
		'ffc-common.css'                 => 2,
		'ffc-custom-fields-admin.css'    => 1,
		'ffc-frontend.css'               => 1,
		'ffc-recruitment-admin.css'      => 2,
		'ffc-recruitment-public.css'     => 1,
		// Screenshot viewer (#1716): no ffc-common in core's modal.
		'ffc-screenshots.css'            => 1,
		'ffc-user-permissions.css'       => 6,
	);

	/**
	 * `z-index` literals still allowed per stylesheet.
	 *
	 * They are the debt this guard exists to keep visible: `ffc-pdf-core.css`
	 * carries the most (it cannot read tokens at all), and the rest are the
	 * escalation values described in the class docblock.
	 */
	private const LAYER_BUDGET = array(
		'ffc-admin-settings.css'      => 1,
		'ffc-frontend.css'            => 1,
		'ffc-pdf-core.css'            => 4,
		// Screenshot viewer (#1716): above core's own modal, which sits at
		// 100000+, and with no ffc-common in that iframe to read a layer from.
		'ffc-screenshots.css'         => 1,
		'ffc-url-shortener-admin.css' => 1,
	);

	/**
	 * Literal values a stylesheet writes for one property.
	 *
	 * @param string $path     Absolute path.
	 * @param string $property `border-radius` or `z-index`.
	 * @return array<int, string>
	 */
	private static function literals( string $path, string $property ): array {
		$out = array();

		foreach ( CssSelectors::rules( (string) file_get_contents( $path ) ) as $rule ) {
			$body = (string) preg_replace( '~/\*.*?\*/~s', '', $rule['body'] );

			foreach ( explode( ';', $body ) as $declaration ) {
				if ( ! str_contains( $declaration, ':' ) ) {
					continue;
				}
				list( $name, $value ) = explode( ':', $declaration, 2 );
				$name  = strtolower( trim( $name ) );
				$value = trim( (string) preg_replace( '/\s+/', ' ', $value ) );

				if ( $name !== $property || str_contains( $value, 'var(' ) ) {
					continue;
				}
				// `border-radius: 0` is "no radius", not a value on the scale.
				if ( 'border-radius' === $property && '0' === $value ) {
					continue;
				}
				$out[] = $name . ': ' . $value;
			}
		}

		return $out;
	}

	/**
	 * @return array<string, string> Step => declared value.
	 */
	private static function declared( string $prefix ): array {
		$css = (string) preg_replace( '#/\*.*?\*/#s', '', (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/ffc-common.css' ) );
		$out = array();

		if ( preg_match( '/:root\s*\{(.*?)\}/s', $css, $block ) ) {
			preg_match_all( '/--ffc-' . preg_quote( $prefix, '/' ) . '-([a-z0-9]+)\s*:\s*([^;]+);/i', $block[1], $found, PREG_SET_ORDER );
			foreach ( $found as $m ) {
				$out[ $m[1] ] = trim( $m[2] );
			}
		}

		return $out;
	}

	/**
	 * @return array<string, array{0: string, 1: array<string,int>, 2: string}>
	 */
	public static function provider_scales(): array {
		return array(
			'raio'   => array( 'border-radius', self::RADIUS_BUDGET, 'radius' ),
			'camada' => array( 'z-index', self::LAYER_BUDGET, 'z' ),
		);
	}

	/**
	 * No stylesheet writes more literals than its budget, on either scale.
	 *
	 * @dataProvider provider_scales
	 * @param string             $property CSS property.
	 * @param array<string, int> $budget   Per-sheet allowance.
	 */
	public function test_no_stylesheet_exceeds_its_budget( string $property, array $budget ): void {
		$over = array();

		foreach ( CssSelectors::sheets() as $path ) {
			$sheet = basename( $path );
			$found = self::literals( $path, $property );

			if ( count( $found ) > ( $budget[ $sheet ] ?? 0 ) ) {
				$over[] = sprintf(
					"%s: %d, budget %d\n      %s",
					$sheet,
					count( $found ),
					$budget[ $sheet ] ?? 0,
					implode( "\n      ", array_slice( array_unique( $found ), 0, 5 ) )
				);
			}
		}

		$this->assertSame(
			array(),
			$over,
			"Literal `{$property}` over budget:\n\n  " . implode( "\n\n  ", $over )
			. "\n\nRead the scale. If the value is not in it, leave it literal AND raise the"
			. "\nbudget with the reason — inventing a step per value is how a scale"
			. "\nbecomes a dictionary."
		);
	}

	/**
	 * A sheet that fell below its budget ratchets the budget down.
	 *
	 * @dataProvider provider_scales
	 * @param string             $property CSS property.
	 * @param array<string, int> $budget   Per-sheet allowance.
	 */
	public function test_budgets_ratchet_down( string $property, array $budget ): void {
		$stale = array();

		foreach ( CssSelectors::sheets() as $path ) {
			$sheet = basename( $path );
			$count = count( self::literals( $path, $property ) );

			if ( $count < ( $budget[ $sheet ] ?? 0 ) ) {
				$stale[] = sprintf( '%s: %d, budget still %d', $sheet, $count, $budget[ $sheet ] ?? 0 );
			}
		}

		$this->assertSame( array(), $stale, "Slack in the budget — lower it and lock the win in:\n  " . implode( "\n  ", $stale ) );
	}

	/**
	 * Both scales declare exactly the steps this guard knows about.
	 */
	public function test_both_scales_declare_exactly_their_steps(): void {
		$radius = array_keys( self::declared( 'radius' ) );
		$layer  = array_keys( self::declared( 'z' ) );
		sort( $radius );
		sort( $layer );

		$expected_radius = self::RADIUS_STEPS;
		$expected_layer  = self::LAYER_STEPS;
		sort( $expected_radius );
		sort( $expected_layer );

		$this->assertSame( $expected_radius, $radius, 'A escala de raio mudou de forma.' );
		$this->assertSame( $expected_layer, $layer, 'A escala de camada mudou de forma.' );
	}

	/**
	 * The two palette-less sheets read no token at all.
	 *
	 * Not a style preference: without `ffc-common` on the page the property does
	 * not exist, and an undeclared custom property invalidates the declaration
	 * rather than falling back — the radius would not change, it would VANISH.
	 */
	public function test_the_palette_less_sheets_read_no_token(): void {
		foreach ( self::NO_PALETTE as $sheet ) {
			$path = dirname( __DIR__, 2 ) . '/assets/css/' . $sheet;
			$this->assertFileExists( $path );
			$this->assertDoesNotMatchRegularExpression(
				'/var\(\s*--ffc-/i',
				(string) file_get_contents( $path ),
				"`{$sheet}` is enqueued without `ffc-common`, so a `var(--ffc-*)` there "
				. 'invalidates the whole declaration. Convert it back to a literal.'
			);
		}
	}

	/**
	 * The scan cannot collapse in silence.
	 */
	public function test_the_scan_cannot_collapse_in_silence(): void {
		$radius = 0;
		$layer  = 0;

		foreach ( CssSelectors::sheets() as $path ) {
			$css     = (string) file_get_contents( $path );
			$radius += preg_match_all( '/var\(\s*--ffc-radius-/i', $css );
			$layer  += preg_match_all( '/var\(\s*--ffc-z-/i', $css );
		}

		$this->assertGreaterThan( 200, $radius, 'Almost nobody reads the radius scale — that was the state #1171 found.' );
		$this->assertGreaterThan( 12, $layer, 'Almost nobody reads the layer scale.' );
		$this->assertGreaterThan( 20, count( CssSelectors::sheets() ), 'The scan did not find the sheets.' );
	}
}
