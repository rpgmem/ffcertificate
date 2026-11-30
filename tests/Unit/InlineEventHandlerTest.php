<?php
/**
 * No inline event handler in the plugin's markup (#2996).
 *
 * The `window.ffc*` globals the plugin kept were there because the PHP
 * printed `onclick="ffcX(this)"`; retiring them meant naming each action in
 * a `data-ffc-*` attribute and running it from one delegated listener, and
 * the three public recruitment filters gained a visible submit button
 * instead of submitting on change. It was a per-file ratchet while that
 * moved and blocks at zero now, so its self-check is explicit: the scan must
 * find a handler injected into real files of each kind it reads. It sees
 * presence, never truth: a delegated listener that does the wrong thing
 * passes.
 *
 * @package FreeFormCertificate\Tests\Unit
 */

declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use FreeFormCertificate\Tests\Support\InlineHandlers;
use FreeFormCertificate\Tests\Support\NativeDialogs;
use PHPUnit\Framework\TestCase;

/**
 * @coversNothing
 */
final class InlineEventHandlerTest extends TestCase {

	/**
	 * No script, PHP class or template prints an inline event handler.
	 */
	public function test_no_file_prints_an_inline_handler(): void {
		$found = array();
		foreach ( InlineHandlers::found() as $file => $count ) {
			$found[] = sprintf( '%s x%d', $file, $count );
		}

		$this->assertSame(
			array(),
			$found,
			"An inline event handler was added:\n  " . implode( "\n  ", $found )
			. "\n\nName the action in a data-ffc-* attribute and run it from a delegated listener."
		);
	}

	/**
	 * A handler injected into real files of each kind is found, so a zero
	 * for a file is a reading.
	 */
	public function test_the_scan_finds_a_handler_in_real_files(): void {
		$root  = dirname( __DIR__, 2 );
		$cases = array(
			'assets/js/ffc-core.js'                             => array( "\nvar h = '<a onclick=\"x()\">';\n", false ),
			'includes/core/class-ffc-privacy-policy-link.php'   => array( "\n?><form onsubmit=\"return x(this)\"></form><?php\n", true ),
			'templates/admin/recruitment/notice-edit/bulk-call-toolbar.php' => array( "\necho '<button onClick=\\'x()\\'>';\n", true ),
		);
		foreach ( $cases as $file => list( $injected, $is_php ) ) {
			$this->assertContains( $file, NativeDialogs::files(), $file . ' is no longer scanned.' );
			$src = (string) file_get_contents( $root . '/' . $file );
			$this->assertSame( 0, InlineHandlers::in_code( $src, $is_php ), $file . ' already prints a handler.' );
			$this->assertSame( 1, InlineHandlers::in_code( $src . $injected, $is_php ), 'The scan did not see a handler injected into ' . $file . '.' );
		}
	}

	/**
	 * The shapes on synthetic source: what counts, and what must not.
	 */
	public function test_the_shapes_on_synthetic_source(): void {
		$js = "html += '<input onchange=\"go()\">';\n"
			. "html += \"<a onmouseover='x'>\";\n"
			. "el.onclick = function () {};\n"
			. "var once = 'x'; var json = '{}';\n"
			. "html += '<b data-onclick=\"no\">';\n"
			. "// '<a onclick=\"in a comment\">'\n";

		$this->assertSame( 2, InlineHandlers::in_code( $js, false ), 'The JS shapes no longer read what they exist for -- or a property, a variable or a comment started counting.' );

		$php = '<a onclick="x()">x</a>'
			. "<?php // <a onclick=\"in a comment\">\n"
			. "echo '<form onsubmit=\"return y(this);\">'; \$button = 'b'; \$on = 'x'; ?>"
			. '<i data-ffc-on="1"></i>';

		$this->assertSame( 2, InlineHandlers::in_code( $php, true ), 'The PHP shapes no longer read what they exist for.' );
	}
}
