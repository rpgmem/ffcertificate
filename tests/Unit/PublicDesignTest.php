<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Core\PublicDesign;
use PHPUnit\Framework\TestCase;

/**
 * The public design: what is stored, the stylesheet it prints, where that
 * stylesheet is appended, and the contrast it reports.
 *
 * @covers \FreeFormCertificate\Core\PublicDesign
 */
class PublicDesignTest extends TestCase {

	/**
	 * What get_option( 'ffc_settings' ) returns.
	 *
	 * @var array<string, mixed>
	 */
	private array $stored = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_option' )->alias( fn() => $this->stored );
		Functions\when( 'is_admin' )->justReturn( false );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_off_by_default_prints_nothing(): void {
		$design = PublicDesign::from_settings();
		$this->assertFalse( $design->enabled );
		$this->assertSame( '', $design->css() );
	}

	public function test_the_defaults_match_the_stylesheet_and_the_declared_settings(): void {
		$common = (string) file_get_contents( __DIR__ . '/../../assets/css/ffc-common.css' );
		$light  = substr( $common, 0, (int) strpos( $common, ':root.ffc-dark-mode' ) );
		foreach (
			array(
				'accent' => '--ffc-primary',
				'border' => '--ffc-border',
				'muted'  => '--ffc-text-muted',
				'error'  => '--ffc-danger',
				'info'   => '--ffc-info-border',
			) as $field => $token
		) {
			$this->assertMatchesRegularExpression( '/' . preg_quote( $token, '/' ) . ':\s*' . preg_quote( PublicDesign::DEFAULTS[ $field ], '/' ) . ';/i', $light, "{$field} defaults to the light {$token}." );
		}
		$this->assertMatchesRegularExpression( '/--ffc-radius-sm:\s*' . PublicDesign::DEFAULTS['radius'] . 'px;/', $light );
		$this->assertMatchesRegularExpression( '/--ffc-radius-lg:\s*' . PublicDesign::DEFAULTS['card_radius'] . 'px;/', $light, 'The card corner defaults to the light --ffc-radius-lg.' );
		$this->assertMatchesRegularExpression( '/--ffc-form-width:\s*' . PublicDesign::DEFAULTS['width'] . 'px;/', $light );
	}

	public function test_invalid_values_take_the_defaults(): void {
		$design = new PublicDesign(
			array(
				'enabled' => '1',
				'accent'  => 'red',
				'border'  => '#12',
				'muted'   => '#ABCDEF',
				'radius'  => '99',
				'width'   => '10',
				'card_radius' => '-3',
				'font'    => 'comic',
			)
		);
		$this->assertSame( PublicDesign::DEFAULTS['accent'], $design->accent );
		$this->assertSame( PublicDesign::DEFAULTS['border'], $design->border );
		$this->assertSame( '#abcdef', $design->muted, 'A valid colour is kept, lower-cased.' );
		$this->assertSame( PublicDesign::RADIUS_MAX, $design->radius );
		$this->assertSame( 0, $design->card_radius, 'Below the floor clamps to square, like the controls\' corner.' );
		$this->assertSame( PublicDesign::WIDTH_MIN, $design->width );
		$this->assertSame( 'theme', $design->font );
	}

	public function test_a_cleared_number_keeps_its_default(): void {
		$design = new PublicDesign(
			array(
				'enabled' => '1',
				'radius'  => '',
				'width'   => '',
				'card_radius' => '',
			)
		);
		$this->assertSame( PublicDesign::DEFAULTS['radius'], $design->radius, 'A cleared field is not square corners.' );
		$this->assertSame( PublicDesign::DEFAULTS['card_radius'], $design->card_radius, 'A cleared card corner is not a square card.' );
		$this->assertSame( PublicDesign::DEFAULTS['width'], $design->width );
		$this->assertSame( 0, ( new PublicDesign( array( 'enabled' => '1', 'radius' => '0' ) ) )->radius, 'A typed 0 is a choice.' );
	}

	public function test_switching_off_resets_every_value(): void {
		$design = new PublicDesign(
			array(
				'enabled' => '',
				'accent'  => '#7a1f2b',
				'radius'  => '0',
				'font'    => 'plugin',
			)
		);
		$this->assertSame( PublicDesign::DEFAULTS['accent'], $design->accent );
		$this->assertSame( PublicDesign::DEFAULTS['radius'], $design->radius );
		$this->assertSame( PublicDesign::DEFAULTS['card_radius'], $design->card_radius );
		$this->assertSame( 'theme', $design->font );
		$this->assertSame( 0, $design->to_settings()['public_design'] );
	}

	public function test_the_colours_apply_to_the_light_theme_only(): void {
		$css = ( new PublicDesign(
			array(
				'enabled' => '1',
				'accent'  => '#7a1f2b',
				'radius'  => '0',
				'width'   => '800',
				'font'    => 'plugin',
				'card_radius' => '16',
			)
		) )->css();

		$this->assertStringContainsString( '.ffc-shortcode{--ffc-form-width:800px;--ffc-radius-sm:0px;--ffc-radius-md:0px;--ffc-radius-lg:16px;font-family:var(--ffc-font-family);}', $css, 'Shape and font in both themes; the card corner is shape.' );
		$this->assertStringContainsString( ':root:not(.ffc-dark-mode):not(.ffc-contrast-high) .ffc-shortcode{--ffc-primary:#7a1f2b;', $css, 'Colours scoped away from the dark theme.' );
		$this->assertStringContainsString( '--ffc-text-on-primary:#ffffff;', $css, 'White reads best on a dark accent.' );
		$this->assertStringContainsString( '--ffc-focus-ring:rgba(122, 31, 43, 0.75);', $css );
		$this->assertStringNotContainsString( 'ffc-dark-mode .ffc-shortcode{--ffc-primary', str_replace( ':root:not(.ffc-dark-mode)', '', $css ), 'Nothing reaches the dark palette.' );
	}

	public function test_a_light_accent_gets_dark_text_and_a_lighter_hover(): void {
		$css = ( new PublicDesign(
			array(
				'enabled' => '1',
				'accent'  => '#ffd400',
			)
		) )->css();
		$this->assertStringContainsString( '--ffc-text-on-primary:#000000;', $css );
		$this->assertMatchesRegularExpression( '/--ffc-primary-hover:#ffdf40;/', $css, 'The hover moves away from the text colour, so the button text stays readable.' );
	}

	public function test_arial_is_the_third_font(): void {
		$css = ( new PublicDesign( array( 'enabled' => '1', 'font' => 'arial' ) ) )->css();
		$this->assertStringContainsString( 'font-family:arial,sans-serif;', $css );
		$this->assertSame( array( 'theme', 'plugin', 'arial' ), PublicDesign::FONTS, 'The same three choices as the family\'s other plugins, the theme\'s first.' );
	}

	/**
	 * The font the design picks reaches the fields and buttons too. A control
	 * does not inherit `font-family`, so without this rule the labels follow
	 * the choice and the fields beside them stay in the browser's font.
	 *
	 * The rule lives in `ffc-common.css`, which every public surface loads:
	 * while it lived in `ffc-frontend.css` the user dashboard, which does not
	 * load that sheet, drew its controls in the browser's font (#1826).
	 */
	public function test_form_controls_inherit_the_forms_font(): void {
		$css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/ffc-common.css' );
		$this->assertMatchesRegularExpression( '/\.ffc-shortcode :is\(input, select, textarea, button, \.button\) \{\s*font-family: inherit;\s*\}/', $css );
	}

	/**
	 * A surface that names its own font stack beats the design: the rule the
	 * design prints is on `.ffc-shortcode`, one class, and a module sheet that
	 * prints later at the same specificity wins. The user dashboard did exactly
	 * that until #1826.
	 */
	public function test_the_dashboard_does_not_override_the_designs_font(): void {
		$css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/ffc-user-dashboard.css' );
		$this->assertDoesNotMatchRegularExpression( '/(?:^|\})\s*\.ffc-user-dashboard\s*\{[^}]*font-family/', $css );
	}

	public function test_the_theme_font_adds_no_font_rule(): void {
		$css = ( new PublicDesign( array( 'enabled' => '1' ) ) )->css();
		$this->assertStringNotContainsString( 'font-family', $css );
	}

	public function test_the_default_info_colour_keeps_the_sheets_own_pair(): void {
		$css = ( new PublicDesign( array( 'enabled' => '1' ) ) )->css();
		$this->assertStringNotContainsString( '--ffc-info', $css, 'At the default the hand-tuned light pair stays: no derivation reproduces it exactly (#1842).' );
	}

	public function test_the_derived_ground_is_the_closest_shade_to_todays_default_pair(): void {
		$common = (string) file_get_contents( __DIR__ . '/../../assets/css/ffc-common.css' );
		$light  = substr( $common, 0, (int) strpos( $common, ':root.ffc-dark-mode' ) );
		$this->assertSame( 1, preg_match( '/--ffc-info-bg:\s*(#[0-9a-f]{6});/i', $light, $m ) );
		$sheet = array_map( 'hexdec', str_split( substr( strtolower( $m[1] ), 1 ), 2 ) );

		$distance = static function ( string $hex ) use ( $sheet ): float {
			$rgb = array_map( 'hexdec', str_split( substr( $hex, 1 ), 2 ) );
			return sqrt( ( $rgb[0] - $sheet[0] ) ** 2 + ( $rgb[1] - $sheet[1] ) ** 2 + ( $rgb[2] - $sheet[2] ) ** 2 );
		};

		$design = new PublicDesign( array( 'enabled' => '1' ) );
		$this->assertSame( '#e8f2f7', $design->info_background() );
		$this->assertLessThan( 6.0, $distance( $design->info_background() ), 'Within a few steps of the sheet\'s #e5f5fa.' );

		// No other amount in 0.80..0.99 lands closer, which is how 0.91 was chosen.
		$shade = new \ReflectionMethod( PublicDesign::class, 'shade' );
		$shade->setAccessible( true );
		$best = $distance( $design->info_background() );
		for ( $amount = 0.80; $amount <= 0.991; $amount += 0.01 ) {
			$this->assertGreaterThanOrEqual( $best, $distance( (string) $shade->invoke( null, PublicDesign::DEFAULTS['info'], '#ffffff', $amount ) ) );
		}
	}

	public function test_a_picked_info_colour_draws_bar_and_text_and_derives_the_ground_in_the_light_theme_only(): void {
		$design = new PublicDesign(
			array(
				'enabled' => '1',
				'info'    => '#6B21A8',
			)
		);
		$this->assertSame( '#6b21a8', $design->info );
		$this->assertSame( '#f2ebf7', $design->info_background() );

		$css   = $design->css();
		$light = substr( $css, (int) strpos( $css, ':root:not(.ffc-dark-mode):not(.ffc-contrast-high) .ffc-shortcode{' ) );
		$this->assertStringContainsString( '--ffc-info:#6b21a8;--ffc-info-border:#6b21a8;--ffc-info-text:#6b21a8;--ffc-info-bg:#f2ebf7;--ffc-info-light:#f2ebf7;', $light );
		$this->assertStringNotContainsString( '--ffc-info', substr( $css, 0, (int) strpos( $css, ':root:not(.ffc-dark-mode):not(.ffc-contrast-high)' ) ), 'Nothing in the both-themes block.' );
		$this->assertSame( '#6b21a8', $design->to_settings()['public_design_info'] );
	}

	public function test_an_invalid_info_colour_takes_the_default(): void {
		$this->assertSame( PublicDesign::DEFAULTS['info'], ( new PublicDesign( array( 'enabled' => '1', 'info' => 'blue' ) ) )->info );
		$this->assertSame( PublicDesign::DEFAULTS['info'], ( new PublicDesign( array( 'enabled' => '', 'info' => '#6b21a8' ) ) )->info, 'Switching off resets it.' );
	}

	public function test_a_light_info_colour_is_warned_about_not_darkened(): void {
		$design = new PublicDesign(
			array(
				'enabled' => '1',
				'info'    => '#4fc3f7',
			)
		);
		$weak = $design->weak_contrasts();
		$this->assertSame( array( 'information notices on their background' ), array_column( $weak, 'pair' ) );
		$this->assertSame( array( 4.5 ), array_column( $weak, 'min' ) );
		$this->assertLessThan( 4.5, $weak[0]['ratio'] );
		$this->assertStringContainsString( '--ffc-info-text:#4fc3f7;', $design->css(), 'The operator\'s colour is used as picked.' );
	}

	public function test_the_default_error_colour_keeps_the_sheets_danger_pair(): void {
		$css = ( new PublicDesign( array( 'enabled' => '1' ) ) )->css();
		$this->assertStringContainsString( '--ffc-danger:#d63638;', $css );
		$this->assertStringNotContainsString( '--ffc-danger-', $css, 'At the default the hand-tuned danger pair stays, with its darker text (#1874).' );
	}

	public function test_the_derived_danger_ground_is_the_closest_shade_to_the_sheets_pair(): void {
		$common = (string) file_get_contents( __DIR__ . '/../../assets/css/ffc-common.css' );
		$light  = substr( $common, 0, (int) strpos( $common, ':root.ffc-dark-mode' ) );
		$this->assertSame( 1, preg_match( '/--ffc-danger-bg:\s*(#[0-9a-f]{6});/i', $light, $m ) );
		$sheet = array_map( 'hexdec', str_split( substr( strtolower( $m[1] ), 1 ), 2 ) );

		$distance = static function ( string $hex ) use ( $sheet ): float {
			$rgb = array_map( 'hexdec', str_split( substr( $hex, 1 ), 2 ) );
			return sqrt( ( $rgb[0] - $sheet[0] ) ** 2 + ( $rgb[1] - $sheet[1] ) ** 2 + ( $rgb[2] - $sheet[2] ) ** 2 );
		};

		$design = new PublicDesign( array( 'enabled' => '1' ) );
		$this->assertSame( '#fcf1f1', $design->error_background() );

		// No other amount in 0.80..0.99 lands closer, which is how 0.93 was chosen.
		$shade = new \ReflectionMethod( PublicDesign::class, 'shade' );
		$shade->setAccessible( true );
		$best = $distance( $design->error_background() );
		for ( $amount = 0.80; $amount <= 0.991; $amount += 0.01 ) {
			$this->assertGreaterThanOrEqual( $best, $distance( (string) $shade->invoke( null, PublicDesign::DEFAULTS['error'], '#ffffff', $amount ) ) );
		}
	}

	public function test_a_picked_error_colour_reaches_the_danger_buttons_in_the_light_theme_only(): void {
		$design = new PublicDesign(
			array(
				'enabled' => '1',
				'error'   => '#9C27B0',
			)
		);
		$this->assertSame( '#9c27b0', $design->error );

		$css   = $design->css();
		$light = substr( $css, (int) strpos( $css, ':root:not(.ffc-dark-mode):not(.ffc-contrast-high) .ffc-shortcode{' ) );
		$this->assertStringContainsString(
			'--ffc-danger-border:#9c27b0;--ffc-danger-text:#9c27b0;--ffc-danger-bg:' . $design->error_background() . ';--ffc-danger-light:' . $design->error_background() . ';',
			$light,
			'The tonal danger button reads --ffc-danger-bg, --ffc-danger-text and --ffc-danger-border (#1874).'
		);
		$this->assertStringNotContainsString( '--ffc-danger', substr( $css, 0, (int) strpos( $css, ':root:not(.ffc-dark-mode):not(.ffc-contrast-high)' ) ), 'Nothing in the both-themes block.' );
		$this->assertSame( array(), $design->weak_contrasts(), 'A dark error colour reads on its own ground.' );
	}

	public function test_a_light_error_colour_is_warned_about_on_its_ground_too(): void {
		$weak = ( new PublicDesign(
			array(
				'enabled' => '1',
				'error'   => '#ef5350',
			)
		) )->weak_contrasts();
		$this->assertSame( array( 'errors on white', 'delete buttons and danger notices on their background' ), array_column( $weak, 'pair' ) );
		$this->assertSame( array( 4.5, 4.5 ), array_column( $weak, 'min' ) );
	}

	public function test_the_defaults_raise_no_contrast_warning(): void {
		$this->assertSame( array(), ( new PublicDesign( array( 'enabled' => '1' ) ) )->weak_contrasts() );
	}

	public function test_weak_pairs_are_named_with_their_floor(): void {
		$weak = ( new PublicDesign(
			array(
				'enabled' => '1',
				'accent'  => '#ffd400',
				'border'  => '#eeeeee',
			)
		) )->weak_contrasts();
		$this->assertSame( array( 'links on white', 'links under the pointer, on white', 'links on the light accent background', 'field borders on white' ), array_column( $weak, 'pair' ) );
		$this->assertSame( array( 4.5, 4.5, 4.5, 3.0 ), array_column( $weak, 'min' ) );
	}

	/**
	 * #2341 — the pairs the design derives are measured where they are
	 * read: hints on the grey of rows and panels, the accent on its light
	 * ground, the hover under the pointer.
	 */
	public function test_derived_grounds_are_measured_where_they_are_drawn(): void {
		// A hint grey that passes on white (4.6:1) and fails on #f6f7f7.
		$weak = ( new PublicDesign(
			array(
				'enabled' => '1',
				'muted'   => '#757575',
			)
		) )->weak_contrasts();
		$this->assertSame( array( 'hints on the grey background of rows and panels' ), array_column( $weak, 'pair' ) );

		$design = new PublicDesign( array( 'enabled' => '1' ) );
		$this->assertSame( '#ebf2f8', $design->accent_light(), 'The default accent clears 4.5:1 on its light ground.' );
		$this->assertGreaterThanOrEqual( 4.5, \FreeFormCertificate\Core\ContrastColor::ratio( PublicDesign::DEFAULTS['accent'], $design->accent_light() ) );
		$this->assertStringContainsString( '--ffc-primary-light:#ebf2f8;', $design->css() );
	}

	public function test_the_warning_names_the_weak_pairs_and_is_empty_when_off_or_clean(): void {
		Functions\when( 'number_format_i18n' )->alias( static fn( $n, $d = 0 ) => number_format( (float) $n, $d ) );
		$weak = new PublicDesign(
			array(
				'enabled' => '1',
				'border'  => '#eeeeee',
			)
		);
		$this->assertStringContainsString( 'field borders on white (1.16:1, at least 3.0:1)', $weak->contrast_warning() );
		$this->assertSame( '', ( new PublicDesign( array( 'enabled' => '1' ) ) )->contrast_warning() );
		$this->assertSame( '', ( new PublicDesign( array( 'border' => '#eeeeee' ) ) )->contrast_warning(), 'Off, the colours are not used.' );
	}

	public function test_the_stylesheet_follows_ffc_common_on_public_pages_only(): void {
		$this->stored = array(
			'public_design'        => 1,
			'public_design_accent' => '#7a1f2b',
		);
		$tag = "<link rel='stylesheet' id='ffc-common-css' href='x.css' />\n";

		$out = PublicDesign::append_to_common_style( $tag, 'ffc-common' );
		$this->assertStringStartsWith( $tag, $out );
		$this->assertStringContainsString( '<style id="ffc-public-design">', $out );

		$this->assertSame( $tag, PublicDesign::append_to_common_style( $tag, 'ffc-frontend-css' ), 'Only after the palette sheet.' );

		Functions\when( 'is_admin' )->justReturn( true );
		$this->assertSame( $tag, PublicDesign::append_to_common_style( $tag, 'ffc-common' ), 'Never in the admin.' );
	}

	public function test_off_appends_nothing(): void {
		$tag = "<link rel='stylesheet' id='ffc-common-css' href='x.css' />\n";
		$this->assertSame( $tag, PublicDesign::append_to_common_style( $tag, 'ffc-common' ) );
	}

	public function test_init_hooks_the_printed_tag(): void {
		PublicDesign::init();
		$this->assertSame( 10, has_filter( 'style_loader_tag', array( PublicDesign::class, 'append_to_common_style' ) ) );
	}

	/**
	 * Inside the app the app's look wins (#3110). Public Design's `<style>`
	 * prints after `ffc-common`, so it wins any tie: every rule of the sheet
	 * that maps a token to the app's look must outrank every rule of Public
	 * Design setting the same token. #3106 added a `:not()` to Public Design's
	 * colour selector, the two drew level, and the app's screens went back to
	 * Public Design's blue.
	 */
	public function test_the_app_rules_outrank_the_design_inside_the_app(): void {
		$sheet = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/ffc-common.css' );
		$app   = array();
		foreach ( \FreeFormCertificate\Tests\Support\CssSelectors::rules( $sheet ) as $rule ) {
			if ( str_contains( $rule['selector'], '.site-pwa-app' ) && str_contains( $rule['body'], '--ffc-' ) ) {
				$app[] = $rule;
			}
		}
		$this->assertGreaterThanOrEqual( 3, count( $app ), 'The scan found the app rules: colours, corners and high contrast.' );

		$css = ( new PublicDesign(
			array(
				'enabled'     => '1',
				'accent'      => '#7a1f2b',
				'radius'      => '0',
				'card_radius' => '16',
				'border'      => '#333333',
			)
		) )->css();
		preg_match_all( '/([^{}]+)\{([^}]*)\}/', $css, $design, PREG_SET_ORDER );
		$this->assertNotEmpty( $design, 'The design printed rules.' );

		$compared = 0;
		foreach ( $app as $rule ) {
			preg_match_all( '/(--ffc-[a-z0-9-]+)\s*:/', $rule['body'], $tokens );
			foreach ( $design as $match ) {
				$shared = array_filter( $tokens[1], static fn( string $token ): bool => str_contains( $match[2], $token . ':' ) );
				if ( array() === $shared ) {
					continue;
				}
				++$compared;
				$this->assertGreaterThan(
					self::specificity( trim( $match[1] ) ),
					self::specificity( $rule['selector'] ),
					sprintf( '`%s` must outrank Public Design\'s `%s`, which prints later, for %s.', $rule['selector'], trim( $match[1] ), implode( ', ', $shared ) )
				);
			}
		}
		$this->assertGreaterThanOrEqual( 2, $compared, 'Colours and corners were both compared.' );
	}

	/**
	 * A selector's specificity as one comparable number: ids, then classes,
	 * attributes and pseudo-classes (a `:not()` counts its argument), then
	 * elements. Enough for the selectors compared above, which use nothing
	 * else.
	 *
	 * @param string $selector One selector.
	 */
	private static function specificity( string $selector ): int {
		$rest = str_replace( ':not(', ' ', str_replace( ')', ' ', $selector ) );
		$ids  = preg_match_all( '/#[\w-]+/', $rest );
		$rest = (string) preg_replace( '/#[\w-]+/', ' ', $rest );
		$cls  = preg_match_all( '/\.[\w-]+|\[[^\]]*\]|:[\w-]+/', $rest );
		$rest = (string) preg_replace( '/\.[\w-]+|\[[^\]]*\]|:[\w-]+/', ' ', $rest );
		$el   = preg_match_all( '/(?<![\w-])[a-z][\w-]*/i', $rest );
		return (int) $ids * 10000 + (int) $cls * 100 + (int) $el;
	}
}
