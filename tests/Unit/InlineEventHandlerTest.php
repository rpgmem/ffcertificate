<?php
/**
 * No inline event handler in the plugin's markup (#2996).
 *
 * The `window.ffc*` globals the Recruitment screens kept were there because
 * the PHP printed `onclick="ffcX(this)"`; retiring them meant naming each
 * action in a `data-ffc-*` attribute and running it from one delegated
 * listener. This guard keeps the markup that way: a file that prints a new
 * handler fails, and so does a frozen one whose count changed.
 *
 * `FROZEN` holds what is left, with the reason each stays for now. It is a
 * ratchet both ways, and while it holds entries the exact comparison is its
 * own self-check: a scan that loses a file loses an entry. The injection
 * test below is the self-check that survives the register reaching zero.
 * It sees presence, never truth: a delegated listener that does the wrong
 * thing passes.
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
	 * File => inline handlers it still prints, with the reason.
	 *
	 * @var array<string, array{0: int, 1: string}>
	 */
	private const FROZEN = array(
		'templates/public/recruitment/adjutancy-filter.php'    => array( 1, 'Public filter submits on change; the public recruitment page loads no plugin script, so the listener needs one, or the filter a submit button.' ),
		'templates/public/recruitment/notice-picker.php'       => array( 1, 'Public filter submits on change; the public recruitment page loads no plugin script, so the listener needs one, or the filter a submit button.' ),
		'templates/public/recruitment/subscription-filter.php' => array( 1, 'Public filter submits on change; the public recruitment page loads no plugin script, so the listener needs one, or the filter a submit button.' ),
	);

	/**
	 * The handlers the plugin prints are exactly the frozen ones.
	 */
	public function test_no_file_prints_a_new_inline_handler(): void {
		$frozen = array_map( static fn( array $entry ): int => $entry[0], self::FROZEN );
		ksort( $frozen );
		$found = InlineHandlers::found();
		ksort( $found );

		$this->assertSame(
			$frozen,
			$found,
			"The inline event handlers changed.\n\n"
			. "A new one: name the action in a data-ffc-* attribute and run it from a delegated listener.\n"
			. 'One gone from a frozen file: drop its entry from FROZEN to lock the win in.'
		);
	}

	/**
	 * Every frozen entry says why it stays.
	 */
	public function test_every_frozen_entry_has_a_reason(): void {
		foreach ( self::FROZEN as $file => $entry ) {
			$this->assertGreaterThan( 20, strlen( $entry[1] ), $file . ' needs a reason.' );
		}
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
