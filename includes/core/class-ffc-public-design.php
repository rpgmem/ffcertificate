<?php
/**
 * The look of the public screens, set by an administrator.
 *
 * @package FreeFormCertificate\Core
 * @since 6.37.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Core;

use FreeFormCertificate\Core\SettingsReader;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The public design: an accent, borders, hints, errors, the information
 * notices' colour, the corner radius of the controls and of the cards, the
 * width of the form cards and the font, applied to every
 * `.ffc-shortcode` surface (forms, verification, scheduling, audiences, the
 * user dashboard, recruitment).
 *
 * It overrides the palette's own tokens rather than adding rules, so every
 * component that already reads `--ffc-primary`, `--ffc-border`,
 * `--ffc-radius-sm`, `--ffc-radius-lg` or `--ffc-form-width` follows without
 * being touched.
 *
 * The colours apply to the LIGHT theme only: they are scoped under
 * `:root:not(.ffc-dark-mode):not(.ffc-contrast-high)`, so neither the dark
 * palette nor the high-contrast one (#3106), whose pairs `DarkModeCssTest`
 * measures, is mixed with a colour picked for a white ground at normal
 * contrast. Width, corners and font have no theme and apply in all.
 *
 * Every value is validated here (a `#rrggbb` colour, a bounded integer, a
 * known font) before it reaches the stylesheet, which is what makes the CSS
 * this class prints safe to emit.
 */
final class PublicDesign {

	/**
	 * The look the stylesheet already has: the light palette's own values in
	 * `ffc-common.css`, the `--ffc-radius-sm` and `--ffc-radius-lg` steps and
	 * `--ffc-form-width`.
	 * Switched on with these values, the design changes nothing.
	 */
	public const DEFAULTS = array(
		'accent'      => '#2271b1',
		'border'      => '#8e8f91',
		'muted'       => '#646970',
		'error'       => '#d63638',
		'info'        => '#006ba1',
		'radius'      => 4,
		'card_radius' => 8,
		'width'       => 600,
		'font'        => 'theme',
	);

	/**
	 * The ceiling of both corner settings, the controls' and the cards'.
	 */
	public const RADIUS_MAX = 24;

	/**
	 * How far the information notices' ground is mixed from the picked colour
	 * towards white (#1842).
	 *
	 * Measured against the palette: no single amount reproduces the light
	 * `--ffc-info-bg` (#e5f5fa) from `--ffc-info-border` (#006ba1), because
	 * the sheet's pair was tuned by hand per channel. 0.91 is the closest,
	 * #e8f2f7 at an RGB distance of 5.2, where 0.88 (the accent's light
	 * shade) lands at 11.2. That is why the default colour emits nothing: the
	 * sheet's own pair stays, and only a colour the operator changed is
	 * derived.
	 */
	public const INFO_BG_MIX = 0.91;

	/**
	 * How far the light accent ground is mixed towards white. It was 0.88,
	 * which put the default accent at 4.39:1 on it, below the text floor,
	 * while the palette's own pair (#2271b1 on #e7f3ff) reads at 4.59:1;
	 * links and pills draw the accent there (#2341). 0.91 is the first step
	 * that clears 4.5:1 for the default, and the same mix as the notices'.
	 */
	public const ACCENT_LIGHT_MIX = 0.91;

	/**
	 * The light palette's `--ffc-bg-alt`, the grey of table rows and panels
	 * that hints are read on; the design does not change it.
	 */
	public const BG_ALT = '#f6f7f7';

	/**
	 * How far the danger ground is mixed from the picked error colour towards
	 * white (#1874): the ground of the delete buttons and the danger notices.
	 *
	 * Measured the way INFO_BG_MIX was: 0.93 turns the default error colour
	 * (#d63638) into #fcf1f1, at an RGB distance of 1.0 from the sheet's
	 * hand-tuned `--ffc-danger-bg` (#fcf0f1); 0.92 and 0.94 land at 2.2 and
	 * 3.7. The default still emits nothing, so the sheet's pair, with its
	 * darker text, stays until the operator changes the colour.
	 */
	public const ERROR_BG_MIX = 0.93;

	public const WIDTH_MIN = 320;

	public const WIDTH_MAX = 1200;

	/**
	 * `theme` inherits the site's font, which is what the screens do today;
	 * `plugin` uses the system font stack of `--ffc-font-family`; `arial` is
	 * Arial. The same three choices as the family's other plugins with a
	 * public form (Email Signature Generator, Institutional Email).
	 */
	public const FONTS = array( 'theme', 'plugin', 'arial' );

	/**
	 * WCAG SC 1.4.3 for text on the white card.
	 */
	public const MIN_TEXT_CONTRAST = 4.5;

	/**
	 * WCAG SC 1.4.11 for a field border, which is not text.
	 */
	public const MIN_BORDER_CONTRAST = 3.0;

	/**
	 * Settings keys in `ffc_settings`, by field.
	 */
	public const KEYS = array(
		'enabled'     => 'public_design',
		'accent'      => 'public_design_accent',
		'border'      => 'public_design_border',
		'muted'       => 'public_design_muted',
		'error'       => 'public_design_error',
		'info'        => 'public_design_info',
		'radius'      => 'public_design_radius',
		'card_radius' => 'public_design_card_radius',
		'width'       => 'public_design_width',
		'font'        => 'public_design_font',
	);

	/**
	 * Whether the design is switched on.
	 *
	 * @var bool
	 */
	public bool $enabled;

	/**
	 * Buttons, links and focus.
	 *
	 * @var string
	 */
	public string $accent;

	/**
	 * Field borders.
	 *
	 * @var string
	 */
	public string $border;

	/**
	 * Hints and secondary text.
	 *
	 * @var string
	 */
	public string $muted;

	/**
	 * Errors.
	 *
	 * @var string
	 */
	public string $error;

	/**
	 * Information notices: their bar and their text; their ground is
	 * derived from it (#1842).
	 *
	 * @var string
	 */
	public string $info;

	/**
	 * Corner radius of fields and buttons, px.
	 *
	 * @var int
	 */
	public int $radius;

	/**
	 * Corner radius of the cards: the form card, the user dashboard and the
	 * cards inside it, px (#1827).
	 *
	 * @var int
	 */
	public int $card_radius;

	/**
	 * Widest a form card grows, px.
	 *
	 * @var int
	 */
	public int $width;

	/**
	 * One of self::FONTS.
	 *
	 * @var string
	 */
	public string $font;

	/**
	 * Normalise raw values. Anything missing or invalid takes the default,
	 * and switching the design off resets every value, so switching it on
	 * again starts from the stylesheet's own look.
	 *
	 * @param array<string, mixed> $raw Field => value (see self::KEYS).
	 */
	public function __construct( array $raw ) {
		$this->enabled = ! empty( $raw['enabled'] );
		$on            = $this->enabled;

		$this->accent      = $on ? self::color( $raw['accent'] ?? null, self::DEFAULTS['accent'] ) : self::DEFAULTS['accent'];
		$this->border      = $on ? self::color( $raw['border'] ?? null, self::DEFAULTS['border'] ) : self::DEFAULTS['border'];
		$this->muted       = $on ? self::color( $raw['muted'] ?? null, self::DEFAULTS['muted'] ) : self::DEFAULTS['muted'];
		$this->error       = $on ? self::color( $raw['error'] ?? null, self::DEFAULTS['error'] ) : self::DEFAULTS['error'];
		$this->info        = $on ? self::color( $raw['info'] ?? null, self::DEFAULTS['info'] ) : self::DEFAULTS['info'];
		$this->radius      = $on ? self::number( $raw['radius'] ?? null, self::DEFAULTS['radius'], 0, self::RADIUS_MAX ) : self::DEFAULTS['radius'];
		$this->card_radius = $on ? self::number( $raw['card_radius'] ?? null, self::DEFAULTS['card_radius'], 0, self::RADIUS_MAX ) : self::DEFAULTS['card_radius'];
		$this->width       = $on ? self::number( $raw['width'] ?? null, self::DEFAULTS['width'], self::WIDTH_MIN, self::WIDTH_MAX ) : self::DEFAULTS['width'];
		$font              = is_string( $raw['font'] ?? null ) ? $raw['font'] : '';
		$this->font        = $on && in_array( $font, self::FONTS, true ) ? $font : self::DEFAULTS['font'];
	}

	/**
	 * The design as stored in `ffc_settings`.
	 *
	 * @return self
	 */
	public static function from_settings(): self {
		$raw = array();
		foreach ( self::KEYS as $field => $key ) {
			$raw[ $field ] = SettingsReader::get( $key, 'enabled' === $field ? 0 : self::DEFAULTS[ $field ] );
		}
		return new self( $raw );
	}

	/**
	 * The values to store, keyed by settings key.
	 *
	 * @return array<string, int|string>
	 */
	public function to_settings(): array {
		return array(
			self::KEYS['enabled']     => $this->enabled ? 1 : 0,
			self::KEYS['accent']      => $this->accent,
			self::KEYS['border']      => $this->border,
			self::KEYS['muted']       => $this->muted,
			self::KEYS['error']       => $this->error,
			self::KEYS['info']        => $this->info,
			self::KEYS['radius']      => $this->radius,
			self::KEYS['card_radius'] => $this->card_radius,
			self::KEYS['width']       => $this->width,
			self::KEYS['font']        => $this->font,
		);
	}

	/**
	 * The stylesheet that applies the design; '' when it is off.
	 *
	 * @return string
	 */
	public function css(): string {
		if ( ! $this->enabled ) {
			return '';
		}

		// The cards' corner is `--ffc-radius-lg`, the step the form card, the
		// dashboard and its cards read. Like the controls' corner it is shape,
		// not colour, so it applies in both themes (#1827).
		$shape = sprintf(
			'--ffc-form-width:%1$dpx;--ffc-radius-sm:%2$dpx;--ffc-radius-md:%2$dpx;--ffc-radius-lg:%3$dpx;',
			$this->width,
			$this->radius,
			$this->card_radius
		);
		if ( 'plugin' === $this->font ) {
			$shape .= 'font-family:var(--ffc-font-family);';
		} elseif ( 'arial' === $this->font ) {
			$shape .= 'font-family:arial,sans-serif;';
		}

		$text_on = ContrastColor::on( $this->accent );
		$hover   = $this->accent_hover();
		$rgb     = self::rgb( $this->accent );

		$colors = sprintf(
			'--ffc-primary:%1$s;--ffc-primary-hover:%2$s;--ffc-primary-light:%3$s;--ffc-text-on-primary:%4$s;--ffc-link:%1$s;--ffc-link-hover:%2$s;--ffc-border-focus:%1$s;--ffc-focus-ring:rgba(%5$d, %6$d, %7$d, 0.75);--ffc-border:%8$s;--ffc-text-muted:%9$s;--ffc-danger:%10$s;',
			$this->accent,
			$hover,
			$this->accent_light(),
			$text_on,
			$rgb[0],
			$rgb[1],
			$rgb[2],
			$this->border,
			$this->muted,
			$this->error
		);

		// The danger tone (#1874): the delete buttons and the danger notices
		// read `--ffc-danger-*`, which `--ffc-danger` alone never reached. The
		// picked colour draws their text and border and the ground is derived
		// from it, as for the information notices below; the default emits
		// nothing, so the sheet's hand-tuned pair stays.
		if ( self::DEFAULTS['error'] !== $this->error ) {
			$colors .= sprintf(
				'--ffc-danger-border:%1$s;--ffc-danger-text:%1$s;--ffc-danger-bg:%2$s;--ffc-danger-light:%2$s;',
				$this->error,
				$this->error_background()
			);
		}

		// The information notices (#1842). The operator picks the strong
		// colour, which draws the bar and the text; the ground is derived from
		// it. The default emits nothing, so the sheet's hand-tuned pair stays
		// (see INFO_BG_MIX). `--ffc-info` and `--ffc-info-light` follow too,
		// for the components that read the info tone by those names.
		if ( self::DEFAULTS['info'] !== $this->info ) {
			$colors .= sprintf(
				'--ffc-info:%1$s;--ffc-info-border:%1$s;--ffc-info-text:%1$s;--ffc-info-bg:%2$s;--ffc-info-light:%2$s;',
				$this->info,
				$this->info_background()
			);
		}

		return '.ffc-shortcode{' . $shape . '}:root:not(.ffc-dark-mode):not(.ffc-contrast-high) .ffc-shortcode{' . $colors . '}';
	}

	/**
	 * The accent under the pointer: a quarter of the way towards the button
	 * text's opposite, so it stays on the same side of the accent.
	 *
	 * @return string `#rrggbb`.
	 */
	public function accent_hover(): string {
		$text_on = ContrastColor::on( $this->accent );
		return self::shade( $this->accent, '#ffffff' === $text_on ? '#000000' : '#ffffff', 0.25 );
	}

	/**
	 * The light accent ground (`--ffc-primary-light`): the accent mixed
	 * towards white.
	 *
	 * @return string `#rrggbb`.
	 */
	public function accent_light(): string {
		return self::shade( $this->accent, '#ffffff', self::ACCENT_LIGHT_MIX );
	}

	/**
	 * The warning a design whose colours read poorly earns, or '' when every
	 * pair passes or the design is off. Shared by the save and the live
	 * check, so the two say the same thing (#2341).
	 *
	 * @return string
	 */
	public function contrast_warning(): string {
		if ( ! $this->enabled ) {
			return '';
		}
		$weak = array();
		foreach ( $this->weak_contrasts() as $pair ) {
			/* translators: 1: a colour pair, such as "hints on white"; 2: its contrast ratio; 3: the minimum WCAG asks. */
			$weak[] = sprintf( __( '%1$s (%2$s:1, at least %3$s:1)', 'ffcertificate' ), $pair['pair'], number_format_i18n( $pair['ratio'], 2 ), number_format_i18n( $pair['min'], 1 ) );
		}
		if ( array() === $weak ) {
			return '';
		}
		return sprintf(
			/* translators: %s: the colour pairs, separated by semicolons. */
			__( 'Some colours are hard to read: %s', 'ffcertificate' ),
			implode( '; ', $weak )
		);
	}

	/**
	 * The ground of the information notices: the picked colour mixed towards
	 * white by INFO_BG_MIX.
	 *
	 * @return string `#rrggbb`.
	 */
	public function info_background(): string {
		return self::shade( $this->info, '#ffffff', self::INFO_BG_MIX );
	}

	/**
	 * The ground of the delete buttons and the danger notices: the picked
	 * error colour mixed towards white by ERROR_BG_MIX.
	 *
	 * @return string `#rrggbb`.
	 */
	public function error_background(): string {
		return self::shade( $this->error, '#ffffff', self::ERROR_BG_MIX );
	}

	/**
	 * The pairs the design draws below WCAG's floors, each with its ratio.
	 * Text on the accent is not listed: `ContrastColor::on()` picks it, and
	 * that choice never falls below 4.5:1.
	 *
	 * The information colour is measured on its own derived ground, which is
	 * where it is read; it is never darkened to pass, because the operator
	 * chose it (#1842). A changed error colour is measured on its derived
	 * ground too, where the delete buttons and the danger notices read it;
	 * the default is not, because it draws nothing there (#1874).
	 *
	 * @return list<array{pair: string, ratio: float, min: float}>
	 */
	public function weak_contrasts(): array {
		$text_on = ContrastColor::on( $this->accent );
		$hover   = $this->accent_hover();
		$light   = $this->accent_light();
		// Each row: the colour, what it is read as, its floor, the ground it
		// is read on. Colours the design derives (the hover, the light
		// ground) are measured where they are drawn (#2341).
		$pairs = array(
			array( $this->accent, __( 'links on white', 'ffcertificate' ), self::MIN_TEXT_CONTRAST, '#ffffff' ),
			array( $hover, __( 'links under the pointer, on white', 'ffcertificate' ), self::MIN_TEXT_CONTRAST, '#ffffff' ),
			array( $text_on, __( 'button text under the pointer', 'ffcertificate' ), self::MIN_TEXT_CONTRAST, $hover ),
			array( $this->accent, __( 'links on the light accent background', 'ffcertificate' ), self::MIN_TEXT_CONTRAST, $light ),
			array( $this->muted, __( 'hints on white', 'ffcertificate' ), self::MIN_TEXT_CONTRAST, '#ffffff' ),
			array( $this->muted, __( 'hints on the grey background of rows and panels', 'ffcertificate' ), self::MIN_TEXT_CONTRAST, self::BG_ALT ),
			array( $this->error, __( 'errors on white', 'ffcertificate' ), self::MIN_TEXT_CONTRAST, '#ffffff' ),
			array( $this->border, __( 'field borders on white', 'ffcertificate' ), self::MIN_BORDER_CONTRAST, '#ffffff' ),
			array( $this->info, __( 'information notices on their background', 'ffcertificate' ), self::MIN_TEXT_CONTRAST, $this->info_background() ),
		);
		if ( self::DEFAULTS['error'] !== $this->error ) {
			$pairs[] = array( $this->error, __( 'delete buttons and danger notices on their background', 'ffcertificate' ), self::MIN_TEXT_CONTRAST, $this->error_background() );
		}

		$weak = array();
		foreach ( $pairs as $pair ) {
			$ratio = (float) ContrastColor::ratio( $pair[0], $pair[3] );
			if ( $ratio < $pair[2] ) {
				$weak[] = array(
					'pair'  => $pair[1],
					'ratio' => round( $ratio, 2 ),
					'min'   => $pair[2],
				);
			}
		}
		return $weak;
	}

	/**
	 * Append the design's stylesheet to `ffc-common` on public pages.
	 *
	 * Every public screen loads `ffc-common` (it holds the palette), from
	 * several enqueue sites and sometimes late, in the footer. Hooking the
	 * printed tag, rather than one enqueue site, reaches all of them wherever
	 * the sheet is printed.
	 *
	 * @param string $tag    The `<link>` tag WordPress prints.
	 * @param string $handle The stylesheet handle.
	 * @return string
	 */
	public static function append_to_common_style( string $tag, string $handle ): string {
		if ( 'ffc-common' !== $handle || is_admin() ) {
			return $tag;
		}
		$css = self::from_settings()->css();
		if ( '' === $css ) {
			return $tag;
		}
		return $tag . '<style id="ffc-public-design">' . $css . "</style>\n";
	}

	/**
	 * Register the filter. Priority 10, the default: nothing else in the
	 * plugin filters this tag, so ordering does not matter.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_filter( 'style_loader_tag', array( self::class, 'append_to_common_style' ), 10, 2 );
	}

	/**
	 * A `#rrggbb` colour, lower case, or the fallback.
	 *
	 * @param mixed  $raw      Posted value.
	 * @param string $fallback Default.
	 * @return string
	 */
	private static function color( $raw, string $fallback ): string {
		$value = is_string( $raw ) ? strtolower( trim( $raw ) ) : '';
		return 1 === preg_match( '/^#[0-9a-f]{6}$/', $value ) ? $value : $fallback;
	}

	/**
	 * A bounded integer. A cleared field posts '', which means "not set": it,
	 * and anything that is not a number, gives the fallback, never the floor.
	 *
	 * @param mixed $raw      Posted value.
	 * @param int   $fallback Default.
	 * @param int   $min      Lower bound.
	 * @param int   $max      Upper bound.
	 * @return int
	 */
	private static function number( $raw, int $fallback, int $min, int $max ): int {
		$value = is_numeric( $raw ) ? (int) $raw : $fallback;
		return min( $max, max( $min, $value ) );
	}

	/**
	 * Mix a colour towards another.
	 *
	 * @param string $hex     `#rrggbb`.
	 * @param string $towards `#rrggbb`.
	 * @param float  $amount  0 keeps the colour, 1 gives `$towards`.
	 * @return string
	 */
	private static function shade( string $hex, string $towards, float $amount ): string {
		$from = self::rgb( $hex );
		$to   = self::rgb( $towards );
		$out  = '#';
		foreach ( array( 0, 1, 2 ) as $i ) {
			$out .= sprintf( '%02x', (int) round( $from[ $i ] + ( $to[ $i ] - $from[ $i ] ) * $amount ) );
		}
		return $out;
	}

	/**
	 * The channels of a validated `#rrggbb` colour.
	 *
	 * @param string $hex `#rrggbb`.
	 * @return array{0: int, 1: int, 2: int}
	 */
	private static function rgb( string $hex ): array {
		return array(
			(int) hexdec( substr( $hex, 1, 2 ) ),
			(int) hexdec( substr( $hex, 3, 2 ) ),
			(int) hexdec( substr( $hex, 5, 2 ) ),
		);
	}
}
