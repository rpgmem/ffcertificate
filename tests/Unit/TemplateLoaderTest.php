<?php
/**
 * Template-loader guard (#2990).
 *
 * A file under `templates/` is reached only by a path somebody builds, so a
 * template whose last loader was deleted keeps shipping and nothing reports
 * it. #2990 measured zero orphans; this guard holds that at zero.
 *
 * The plugin reaches a template in four shapes, and each one is read here:
 *
 *  - **a path literal** — `'templates/admin/x.php'`, or `'/x.php'` after
 *    `__DIR__` — whose segments are a suffix of the template's path;
 *  - **a bare file name** — a view map (`'edit' => 'rule-form.php'`) or a
 *    seeder entry (`'file' => 'default_certificate_1.html'`);
 *  - **an e-mail key** — `EmailTemplates::load( 'certificate-user' )` and
 *    `ffc_render_email_partial( 'appointment-admin-notification' )` name
 *    `templates/emails/<key>.php` by its key;
 *  - **a family built at run time**, named in `FAMILIES` with the literal its
 *    builder starts from, which must still exist.
 *
 * It sees presence, never truth: a literal that matches a template's name
 * passes even when no code path reaches it. The matching is loose on purpose
 * — a false "reached" costs nothing a reviewer cannot see, a false "orphan"
 * would be allowlisted into silence.
 *
 * @package FreeFormCertificate\Tests\Unit
 */

declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * @coversNothing Its subject is the agreement between `templates/` and every
 * place that builds a path into it, not one class.
 */
final class TemplateLoaderTest extends TestCase {

	private const REPO = __DIR__ . '/../..';

	/**
	 * Directories whose files are named by a builder at run time, with the
	 * literal the builder starts from and why the name is not written out.
	 *
	 * @var array<string, array{needle: string, reason: string}>
	 */
	private const FAMILIES = array(
		'certificate-defaults/previous/' => array(
			'needle' => 'templates/certificate-defaults/previous/',
			'reason' => 'DefaultLayoutVersions archives each earlier default body as <slug>-<version>.html and reads it by version.',
		),
		'certificate-defaults/visual/'   => array(
			'needle' => 'visual_certificate_',
			'reason' => 'The seeder builds visual_certificate_<n>.json for each of the six visual models.',
		),
	);

	/**
	 * Members the scan can least afford to miss, one per shape, with the shape
	 * that must reach each.
	 *
	 * @var array<string, string>
	 */
	private const CANARIES = array(
		'admin/url-shortener/retired-codes.php'               => 'path',
		'admin/date-messages/rule-form.php'                   => 'name',
		'certificate-defaults/default_certificate_1.html'     => 'name',
		'emails/certificate-user.php'                         => 'email-key',
		'certificate-defaults/visual/visual_certificate_1.json' => 'family',
	);

	public function test_every_template_has_a_loader(): void {
		$reach    = self::reach();
		$orphans  = array_keys( array_filter( $reach, static fn( ?string $shape ): bool => null === $shape ) );

		$this->assertSame( array(), $orphans, "A template nothing loads is dead weight in every release. Delete it, or name it where it is loaded:\n" . implode( "\n", $orphans ) );
	}

	public function test_every_family_still_has_its_builder(): void {
		$literals = self::literals();
		foreach ( self::FAMILIES as $dir => $family ) {
			$found = false;
			foreach ( $literals as $literal ) {
				if ( false !== strpos( $literal, $family['needle'] ) ) {
					$found = true;
					break;
				}
			}
			$this->assertTrue( $found, "The builder of templates/{$dir} ({$family['needle']}) is gone; the family is no longer reached." );
			$this->assertNotEmpty( glob( self::templates_dir() . '/' . $dir . '*' ), "templates/{$dir} is empty; drop it from FAMILIES." );
		}
	}

	public function test_each_shape_still_reaches_its_canary(): void {
		$reach = self::reach();
		foreach ( self::CANARIES as $file => $shape ) {
			$this->assertArrayHasKey( $file, $reach, "templates/{$file} is no longer in the scan." );
			$this->assertSame( $shape, $reach[ $file ], "templates/{$file} should be reached as a {$shape}." );
		}
	}

	public function test_the_scan_cannot_collapse_in_silence(): void {
		$scanned = array_keys( self::reach() );
		sort( $scanned );

		$recount = self::scandir_recount( self::templates_dir(), '' );
		sort( $recount );

		$this->assertSame( $recount, $scanned, 'The iterator and the scandir recount disagree about which templates exist.' );
	}

	/**
	 * Each template, relative to `templates/`, with the shape that reaches it
	 * or null.
	 *
	 * @return array<string, ?string>
	 */
	private static function reach(): array {
		$literals = self::literals();
		$names    = array_flip( $literals );
		$reach    = array();

		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( self::templates_dir(), \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iterator as $file ) {
			if ( ! $file->isFile() ) {
				continue;
			}
			$rel           = substr( $file->getPathname(), strlen( self::templates_dir() ) + 1 );
			$reach[ $rel ] = self::shape_for( $rel, $literals, $names );
		}

		return $reach;
	}

	/**
	 * @param list<string>       $literals String literals of every loader file.
	 * @param array<string, int> $names    The same, as a set.
	 */
	private static function shape_for( string $rel, array $literals, array $names ): ?string {
		foreach ( self::FAMILIES as $dir => $family ) {
			if ( 0 === strpos( $rel, $dir ) ) {
				return 'family';
			}
		}

		$full = '/templates/' . $rel;
		foreach ( $literals as $literal ) {
			if ( false !== strpos( $literal, '/' ) && '' !== trim( $literal, '/' ) && str_ends_with( $full, '/' . ltrim( $literal, '/' ) ) ) {
				return 'path';
			}
		}

		if ( isset( $names[ basename( $rel ) ] ) ) {
			return 'name';
		}

		if ( 0 === strpos( $rel, 'emails/' ) && isset( $names[ basename( $rel, '.php' ) ] ) ) {
			return 'email-key';
		}

		return null;
	}

	/**
	 * Every single-quoted or plain double-quoted string literal in the code
	 * that can load a template: `includes/`, `templates/` and the plugin's
	 * root files. Tests are not loaders.
	 *
	 * @return list<string>
	 */
	private static function literals(): array {
		static $cache = null;
		if ( null !== $cache ) {
			return $cache;
		}

		$files = array( self::REPO . '/ffcertificate.php' );
		foreach ( array( 'includes', 'templates' ) as $dir ) {
			$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( self::REPO . '/' . $dir, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $iterator as $file ) {
				if ( $file->isFile() && 'php' === $file->getExtension() ) {
					$files[] = $file->getPathname();
				}
			}
		}

		$out = array();
		foreach ( $files as $path ) {
			foreach ( token_get_all( (string) file_get_contents( $path ) ) as $token ) {
				if ( is_array( $token ) && T_CONSTANT_ENCAPSED_STRING === $token[0] ) {
					$out[] = stripcslashes( substr( $token[1], 1, -1 ) );
				}
			}
		}

		$cache = $out;
		return $out;
	}

	/**
	 * @return list<string>
	 */
	private static function scandir_recount( string $dir, string $prefix ): array {
		$out = array();
		foreach ( (array) scandir( $dir ) as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$path = $dir . '/' . $entry;
			if ( is_dir( $path ) ) {
				$out = array_merge( $out, self::scandir_recount( $path, $prefix . $entry . '/' ) );
			} else {
				$out[] = $prefix . $entry;
			}
		}
		return $out;
	}

	private static function templates_dir(): string {
		return (string) realpath( self::REPO . '/templates' );
	}
}
