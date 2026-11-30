<?php
/**
 * The scan behind `InlineEventHandlerTest` (#2996): every inline event
 * handler attribute -- `onclick="…"`, `onsubmit="…"`, `onchange="…"` -- the
 * plugin prints, per file.
 *
 * An inline handler is code inside markup: it reaches the script only
 * through a global, which is what kept the `window.ffc*` functions alive,
 * it cannot be covered by a Content Security Policy without
 * `'unsafe-inline'`, and no script test sees it. The plugin names the
 * action in a `data-ffc-*` attribute instead and one delegated listener
 * runs it.
 *
 * Read: the same files `NativeDialogs` reads -- the non-minified scripts
 * under `assets/js/` with comments stripped, and the PHP under `includes/`
 * and `templates/` with PHP comments dropped by the tokenizer, inline HTML
 * and strings kept. A handler counts when an event attribute name starts a
 * word (not `data-onclick`, not `$button`) and is followed by `=` and a
 * quote, escaped or not, so `el.onclick = function` and `var once = 'x'`
 * are not markup and do not count.
 *
 * @package FreeFormCertificate\Tests\Support
 */

declare(strict_types=1);

namespace FreeFormCertificate\Tests\Support;

/**
 * Inline event handler attributes in the plugin's own source.
 */
final class InlineHandlers {

	/**
	 * An event attribute followed by `=` and a quote, escaped or not.
	 */
	private const PATTERN = '/(?<![\w$.-])on(click|dblclick|submit|change|input|load|error|focus|blur|reset|select|scroll|resize|wheel|contextmenu|beforeunload|unload|paste|copy|cut|toggle|invalid|drop|drag\w*|key\w+|mouse\w+|touch\w+|pointer\w+|animation\w+|transition\w+)\s*=\s*\\\\?["\']/i';

	/**
	 * File => count, files with none left out.
	 *
	 * @return array<string, int>
	 */
	public static function found(): array {
		$out  = array();
		$root = dirname( __DIR__, 2 );
		foreach ( NativeDialogs::files() as $file ) {
			$count = self::in_code( (string) file_get_contents( $root . '/' . $file ), '.php' === substr( $file, -4 ) );
			if ( $count > 0 ) {
				$out[ $file ] = $count;
			}
		}

		return $out;
	}

	/**
	 * How many inline handlers one source prints.
	 *
	 * @param string $src    The source.
	 * @param bool   $is_php Whether it is PHP (else JS).
	 */
	public static function in_code( string $src, bool $is_php ): int {
		$code = $is_php ? self::strip_php_comments( $src ) : CoreButtonClasses::strip_js_comments( $src );

		return (int) preg_match_all( self::PATTERN, $code );
	}

	/**
	 * PHP with its comments dropped and everything else kept.
	 *
	 * @param string $src PHP source.
	 */
	private static function strip_php_comments( string $src ): string {
		$out = '';
		foreach ( token_get_all( $src ) as $token ) {
			if ( is_array( $token ) ) {
				$out .= ( T_COMMENT === $token[0] || T_DOC_COMMENT === $token[0] ) ? ' ' : $token[1];
			} else {
				$out .= $token;
			}
		}

		return $out;
	}
}
