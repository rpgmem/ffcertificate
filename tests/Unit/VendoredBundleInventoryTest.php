<?php
/**
 * Vendored-bundle inventory guard (#1208).
 *
 * `libs/js/` carries the third-party JavaScript that actually ships: four
 * hand-vendored bundles, all enqueued at runtime, all inside the distributable
 * zip, and **none of them in any manifest**. The plugin declares zero managed
 * runtime dependencies (`composer.json`'s `require` is `php` alone,
 * `package.json`'s `dependencies` is empty) and `.distignore` drops `/vendor`
 * and `/node_modules`, so everything Dependabot can see is dev/CI tooling that
 * never ships, and everything that ships is invisible to it. A CVE in any of
 * the four will never open a PR here — a person has to notice.
 *
 * #1208 parked the three ways out (audit by hand, declare them in
 * `package.json` purely so Dependabot sees them, or build them from npm and
 * lose byte-for-byte verification against upstream) because none is obviously
 * right, and named two triggers for deciding rather than deferring: a
 * published CVE in one of the four, or a **fifth bundle landing here**. The
 * second trigger was detected by nobody. This is that detector.
 *
 * So REGISTER below is frozen on purpose, and a bundle upgrade is meant to
 * cost an edit to it — that edit is the moment a human is looking at what
 * ships. A fifth entry is not a line to add: it is the trigger, and the
 * decision belongs in #1208 before the register grows.
 *
 * It also holds the shape #1203 installed. The version lives in the filename
 * and the path is built from the constant, so the two halves cannot drift:
 * bumping `FFC_JSPDF_VERSION` without renaming the file 404s the script and
 * breaks PDF generation loudly. With a literal path the constant is only the
 * `?ver=` argument, so the same bump silently serves the OLD bundle under a
 * new cache key and nothing anywhere disagrees. That was live — the
 * appointment-receipt enqueue announced `?ver=2.5.1` for a 4.2.1 bundle — so
 * direction D refuses a version literal anywhere in a `libs/js/` enqueue.
 *
 * WHAT THIS CANNOT SEE: whether a vendored bundle has a CVE, or whether its
 * bytes match upstream. Both need the network and a human. What it guarantees
 * is that the inventory cannot change without somebody saying so.
 *
 * `libs/php/chillerlan/` is the other third-party code that ships, and the PHP
 * half of the same blind spot. It is the QR encoder (#3327): the encoder
 * classes of chillerlan/php-qrcode and the options base they extend,
 * chillerlan/php-settings-container, with every namespace prefixed with
 * `FreeFormCertificate\Vendor\` so another plugin's copy cannot collide. The
 * reader, the image outputs and the Composer metadata are left out: the
 * plugin draws its own SVG and PNG from the matrix. To update it, run
 * Strauss over the new release (`brianhenryie/strauss`, `namespace_prefix`
 * `FreeFormCertificate\Vendor\`), copy `src/Common`, `src/Data` and the root
 * classes again without the `*LuminanceSource*` files, and the two libraries'
 * licences; then bump the two constants and this register together, and
 * regenerate `tests/fixtures/qr-encoder-vectors.json` only if the drawn
 * matrices changed on purpose. The phpqrcode copy it replaced lived at
 * `libs/phpqrcode/` until #3327.
 *
 * Dependency-free on purpose — no WordPress, no Brain\Monkey — like the module
 * boundary, AJAX wiring and suppression guards. It reads source text only.
 *
 * @package FreeFormCertificate\Tests\Unit
 */

declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * @coversNothing
 */
final class VendoredBundleInventoryTest extends TestCase {

	/**
	 * Everything `libs/js/` is allowed to contain, frozen.
	 *
	 * Five bundles, each with its licence beside it, named for the same
	 * version (#1952). The fifth, qrcodegen, arrived with the presence QR
	 * code (#2742), which the phone draws offline. jsQR came for the
	 * terminal's camera (#3169) and left before any release, when the
	 * terminal took Site PWA's reader (#3173). The #1208 decision each
	 * triggered is recorded in CLAUDE.md "Parked architecture decisions".
	 *
	 * Every bundle ships minified. Upstream publishes qrcodegen as TypeScript
	 * only, so its file is v1.8.0 compiled with `tsc --target es2015` and then
	 * `npx terser qrcodegen.js --compress --mangle` (terser 5.51.4, #3320),
	 * the same bytes as WaitCast's copy. SHA-256 before the minifier:
	 * 3aa8abbf00917b15de7577e5474bef316c1d5b0e46f5ccf2bb679fd65a738338;
	 * after it: 48615cac46c5d97bee0175066a166b8a360eefaeee542c96af643944b0da49ef.
	 * Read the failure message before editing this list.
	 *
	 * @var array<int, string>
	 */
	private const REGISTER = array(
		'altcha-3.9.2.LICENSE.txt',
		'altcha-3.9.2.umd.min.js',
		'html2canvas-pro-2.7.0.LICENSE.txt',
		'html2canvas-pro-2.7.0.min.js',
		'jspdf-4.2.1.LICENSE.txt',
		'jspdf-4.2.1.umd.min.js',
		'qrcodegen-1.8.0.LICENSE.txt',
		'qrcodegen-1.8.0.min.js',
		'thumbmark-1.14.0.LICENSE.txt',
		'thumbmark-1.14.0.umd.min.js',
	);

	/**
	 * Everything `libs/` is allowed to hold at its top level.
	 *
	 * @var array<int, string>
	 */
	private const LIBS = array( 'js', 'php' );

	/**
	 * Every file under `libs/php/chillerlan/`, frozen (#3327).
	 *
	 * @var array<int, string>
	 */
	private const PHP_LIBRARY = array(
		'php-qrcode/LICENSE-ASL-2.0',
		'php-qrcode/LICENSE-MIT',
		'php-qrcode/NOTICE',
		'php-qrcode/src/Common/BitBuffer.php',
		'php-qrcode/src/Common/ECICharset.php',
		'php-qrcode/src/Common/EccLevel.php',
		'php-qrcode/src/Common/GF256.php',
		'php-qrcode/src/Common/GenericGFPoly.php',
		'php-qrcode/src/Common/MaskPattern.php',
		'php-qrcode/src/Common/Mode.php',
		'php-qrcode/src/Common/Version.php',
		'php-qrcode/src/Data/AlphaNum.php',
		'php-qrcode/src/Data/Byte.php',
		'php-qrcode/src/Data/ECI.php',
		'php-qrcode/src/Data/Hanzi.php',
		'php-qrcode/src/Data/Kanji.php',
		'php-qrcode/src/Data/Number.php',
		'php-qrcode/src/Data/QRCodeDataException.php',
		'php-qrcode/src/Data/QRData.php',
		'php-qrcode/src/Data/QRDataModeAbstract.php',
		'php-qrcode/src/Data/QRDataModeInterface.php',
		'php-qrcode/src/Data/QRMatrix.php',
		'php-qrcode/src/Data/ReedSolomonEncoder.php',
		'php-qrcode/src/QRCode.php',
		'php-qrcode/src/QRCodeException.php',
		'php-qrcode/src/QRCodeReaderOptionsTrait.php',
		'php-qrcode/src/QROptions.php',
		'php-qrcode/src/QROptionsTrait.php',
		'php-settings-container/LICENSE',
		'php-settings-container/src/Attributes/ThrowOnInvalidProperty.php',
		'php-settings-container/src/SettingsContainerAbstract.php',
		'php-settings-container/src/SettingsContainerInterface.php',
	);

	/**
	 * A quoted version-like literal — `'2.5.1'`, `'1.4'`.
	 */
	private const VERSION_LITERAL = "/'\\d+\\.\\d+(\\.\\d+)*'/";

	/**
	 * Absolute path to the repository root.
	 */
	private static function root(): string {
		return dirname( __DIR__, 2 );
	}

	/**
	 * Repository-relative path, for readable failure messages.
	 */
	private static function relative( string $path ): string {
		return ltrim( str_replace( self::root(), '', $path ), '/' );
	}

	/**
	 * Everything actually sitting in `libs/js/`, sorted.
	 *
	 * @return array<int, string>
	 */
	private static function present(): array {
		return self::entries( 'libs/js' );
	}

	/**
	 * Everything sitting in a directory, sorted.
	 *
	 * @param string $dir Repository-relative directory.
	 * @return array<int, string>
	 */
	private static function entries( string $dir ): array {
		$found = array();

		foreach ( (array) scandir( self::root() . '/' . $dir ) as $entry ) {
			if ( is_string( $entry ) && '.' !== $entry && '..' !== $entry ) {
				$found[] = $entry;
			}
		}

		sort( $found );

		return $found;
	}

	/**
	 * The library version constants, keyed by the bundle prefix they imply.
	 *
	 * `FFC_JSPDF_VERSION` implies `jspdf-`, which is how every filename here
	 * is built; an underscore in the library part is a hyphen in the file
	 * name, so `FFC_HTML2CANVAS_PRO_VERSION` implies `html2canvas-pro-`. The
	 * plugin's own `FFC_VERSION` has no middle segment and so cannot match.
	 *
	 * @return array<string, string> prefix => version
	 */
	private static function library_versions(): array {
		$source = (string) file_get_contents( self::root() . '/ffcertificate.php' );

		preg_match_all(
			"/define\\(\\s*'FFC_([A-Z0-9_]+)_VERSION'\\s*,\\s*'([^']+)'/",
			$source,
			$matches,
			PREG_SET_ORDER
		);

		$versions = array();

		foreach ( $matches as $match ) {
			$versions[ str_replace( '_', '-', strtolower( $match[1] ) ) ] = $match[2];
		}

		return $versions;
	}

	/**
	 * The library part of a bundle's file name: everything before the hyphen
	 * that opens the version (`html2canvas-pro` in `html2canvas-pro-2.7.0.min.js`).
	 *
	 * @param string $entry A file name in `libs/js/`.
	 */
	private static function library_of( string $entry ): ?string {
		return preg_match( '/^(.+?)-\d/', $entry, $match ) ? $match[1] : null;
	}

	/**
	 * Every PHP file under includes/, plus the bootstrap.
	 *
	 * @return array<int, string>
	 */
	private static function sources(): array {
		$found = array( self::root() . '/ffcertificate.php' );

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( self::root() . '/includes', \FilesystemIterator::SKIP_DOTS )
		);

		foreach ( $iterator as $file ) {
			if ( $file->isFile() && 'php' === $file->getExtension() ) {
				$found[] = $file->getPathname();
			}
		}

		return $found;
	}

	/**
	 * Every statement that names a file under `libs/js/`.
	 *
	 * A reference is reported with the whole statement it sits in — from the
	 * `libs/js/` line up to the `);` that closes the call — because the defect
	 * this catches lives in a LATER argument (the `$ver` one), not on the line
	 * carrying the path.
	 *
	 * It matches the opening quote of the PATH LITERAL (`'libs/js/`), never the
	 * bare directory name: the `define()` lines that declare the four constants
	 * mention `libs/js/` in their trailing comment, so a looser match reports the
	 * version declarations themselves as hard-coded literals.
	 *
	 * @return array<int, array{where: string, statement: string}>
	 */
	private static function libs_js_statements(): array {
		$found = array();

		foreach ( self::sources() as $file ) {
			$lines = explode( "\n", (string) file_get_contents( $file ) );

			foreach ( $lines as $i => $line ) {
				if ( ! str_contains( $line, "'libs/js/" ) ) {
					continue;
				}

				$statement = $line;

				for ( $j = $i; $j < min( $i + 15, count( $lines ) ); $j++ ) {
					if ( $j > $i ) {
						$statement .= "\n" . $lines[ $j ];
					}

					if ( str_contains( $lines[ $j ], ');' ) ) {
						break;
					}
				}

				$found[] = array(
					'where'     => self::relative( $file ) . ':' . ( $i + 1 ),
					'statement' => $statement,
				);
			}
		}

		return $found;
	}

	public function test_libs_js_holds_exactly_the_registered_inventory(): void {
		$register = self::REGISTER;
		sort( $register );

		$this->assertSame(
			$register,
			self::present(),
			"`libs/js/` no longer matches the frozen register.\n\n"
			. "A NEW entry is trigger 2 of #1208 — a fifth hand-vendored bundle is the point at\n"
			. "which auditing by hand starts compounding, and #1208 says to DECIDE between\n"
			. "declaring the bundles in `package.json` and building them from npm rather than\n"
			. "defer again. Nothing here ever opens a Dependabot PR, so this list is the only\n"
			. "record of what third-party code actually ships.\n\n"
			. "A CHANGED entry is a bundle upgrade. That is fine, and the register is meant to\n"
			. "cost this edit: it is the moment somebody looks at what ships. Rename the file,\n"
			. 'bump the matching FFC_*_VERSION constant, and update the line here.'
		);
	}

	public function test_libs_holds_only_the_registered_libraries(): void {
		$this->assertSame(
			self::LIBS,
			self::entries( 'libs' ),
			"`libs/` holds a directory nobody registered. Third-party code here ships in the zip and is\n"
			. 'invisible to Dependabot, so it is decided in an issue before it lands (#1208, #2643).'
		);

		$this->assertSame(
			array( 'chillerlan' ),
			self::entries( 'libs/php' ),
			'`libs/php/` holds a library nobody registered: add it to PHP_LIBRARY and the main file, in an issue first.'
		);

		$register = self::PHP_LIBRARY;
		sort( $register );

		$files    = array();
		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( self::root() . '/libs/php/chillerlan', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iterator as $file ) {
			$files[] = substr( $file->getPathname(), strlen( self::root() . '/libs/php/chillerlan/' ) );
		}
		sort( $files );

		$this->assertSame(
			$register,
			$files,
			"`libs/php/chillerlan/` no longer matches the frozen register. It is prefixed third-party code\n"
			. "that ships (see this file's docblock): a changed file list is a change to it, so say why\n"
			. 'in the PR and update PHP_LIBRARY.'
		);
	}

	public function test_every_bundle_filename_carries_its_constant(): void {
		$versions = self::library_versions();
		$offenders = array();

		foreach ( self::present() as $entry ) {
			if ( ! str_ends_with( $entry, '.js' ) ) {
				continue;
			}

			$prefix   = self::library_of( $entry );
			$constant = 'FFC_' . strtoupper( str_replace( '-', '_', (string) $prefix ) ) . '_VERSION';

			if ( null === $prefix || ! isset( $versions[ $prefix ] ) ) {
				$offenders[] = $entry . ' — no ' . $constant . ' constant declares it';
				continue;
			}

			if ( ! str_starts_with( $entry, $prefix . '-' . $versions[ $prefix ] . '.' ) ) {
				$offenders[] = $entry . ' — ' . $constant . ' says ' . $versions[ $prefix ];
			}
		}

		$this->assertSame(
			array(),
			$offenders,
			"A vendored bundle's filename disagrees with the constant that builds its path.\n"
			. "This is not cosmetic: the enqueue is `'libs/js/jspdf-' . FFC_JSPDF_VERSION . '.umd.min.js'`,\n"
			. "so a filename the constant does not name is a script that 404s. Rename the file and\n"
			. "the constant together (#1203):\n\n  "
			. implode( "\n  ", $offenders )
		);
	}

	public function test_every_bundle_ships_its_licence(): void {
		$present  = self::present();
		$missing  = array();
		$bundles  = 0;

		foreach ( $present as $entry ) {
			if ( ! str_ends_with( $entry, '.js' ) ) {
				continue;
			}

			++$bundles;
			$library = self::library_of( $entry );
			$version = null === $library ? null : ( self::library_versions()[ $library ] ?? null );
			$licence = $library . '-' . $version . '.LICENSE.txt';

			if ( null === $version || ! in_array( $licence, $present, true ) ) {
				$missing[] = $entry . ' — expected ' . $licence;
			}
		}

		$this->assertGreaterThan( 0, $bundles, 'No bundle was read, and an empty scan must never read as clean.' );
		$this->assertSame(
			array(),
			$missing,
			"A vendored bundle ships without its licence. Every one is MIT, which lets the plugin\n"
			. "redistribute it on one condition: the copyright notice travels with the copy. Copy the\n"
			. "package's LICENSE file beside the bundle, named for the same version (#1952):\n\n  "
			. implode( "\n  ", $missing )
		);
	}

	/**
	 * The PHP encoder is registered in the main file like the bundles (#3321).
	 *
	 * Its files carry no version and the directories have none in their names,
	 * so the constants are the one place the releases are written down, read
	 * by a person auditing what ships rather than by code.
	 */
	public function test_the_main_file_declares_the_php_library_versions(): void {
		$versions = self::library_versions();

		$this->assertSame( '6.0.1', $versions['php-qrcode'] ?? null, 'FFC_PHP_QRCODE_VERSION names the vendored chillerlan/php-qrcode release.' );
		$this->assertSame( '3.3.0', $versions['php-settings-container'] ?? null, 'FFC_PHP_SETTINGS_CONTAINER_VERSION names the release php-qrcode was prefixed with.' );
		$this->assertArrayNotHasKey( 'phpqrcode', $versions, 'phpqrcode left in #3327.' );
		foreach ( array( 'php-qrcode', 'php-settings-container' ) as $library ) {
			$this->assertDirectoryExists( self::root() . '/libs/php/chillerlan/' . $library . '/src' );
		}
	}


	public function test_every_library_constant_has_a_bundle(): void {
		$present = self::present();
		$orphans = array();

		foreach ( self::library_versions() as $prefix => $version ) {
			if ( is_dir( self::root() . '/libs/php/chillerlan/' . $prefix ) ) {
				continue; // A PHP library with its own directory under libs/, not a bundle.
			}

			$matched = false;

			foreach ( $present as $entry ) {
				if ( str_starts_with( $entry, $prefix . '-' . $version . '.' ) && str_ends_with( $entry, '.js' ) ) {
					$matched = true;
					break;
				}
			}

			if ( ! $matched ) {
				$orphans[] = 'FFC_' . strtoupper( str_replace( '-', '_', $prefix ) ) . "_VERSION = '" . $version . "' — no matching bundle in libs/js/";
			}
		}

		$this->assertSame(
			array(),
			$orphans,
			"A library version constant names a bundle that is not there. Either the file was\n"
			. "renamed without the constant, or the constant was bumped without swapping the file —\n"
			. "the second is the silent half, because it serves the OLD bundle under a new cache key\n"
			. "wherever a path is built from a literal instead (#1203):\n\n  "
			. implode( "\n  ", $orphans )
		);
	}

	public function test_no_libs_js_enqueue_names_a_version_literal(): void {
		$offenders = array();

		foreach ( self::libs_js_statements() as $reference ) {
			if ( preg_match( self::VERSION_LITERAL, $reference['statement'] ) ) {
				$offenders[] = $reference['where'];
			}
		}

		$this->assertSame(
			array(),
			$offenders,
			"A `libs/js/` enqueue carries a hard-coded version literal. Pass the FFC_*_VERSION\n"
			. "constant instead, for the path AND for the `\$ver` argument — the appointment-receipt\n"
			. "enqueue hard-coded '2.5.1' and was left behind when jsPDF moved to 4.2.1, so that\n"
			. "screen announced a cache key for a bundle it was not serving (#1203):\n\n  "
			. implode( "\n  ", $offenders )
		);
	}

	/**
	 * Every `libs/js/` path an enqueue builds names a file that is there (#3321).
	 *
	 * The constant half was already held: a bumped version with no renamed file
	 * fails above. The suffix half was not. Renaming a bundle to `.umd.min.js`
	 * while one enqueue still built `.umd.js` passed every test, and served a
	 * 404 for the script. So each path is resolved with the main file's
	 * constants, and the file it names must exist.
	 */
	public function test_every_libs_js_path_resolves_to_a_file(): void {
		$versions = self::library_versions();
		$missing  = array();
		$resolved = array();

		foreach ( self::libs_js_statements() as $reference ) {
			if ( 1 !== preg_match( "/'libs\\/js\\/([a-z0-9-]+)-'\\s*\\.\\s*\\\\?FFC_([A-Z0-9_]+)_VERSION\\s*\\.\\s*'([^']+)'/", $reference['statement'], $m ) ) {
				$missing[] = $reference['where'] . ' — the path is not built as `\'libs/js/<library>-\' . FFC_<LIBRARY>_VERSION . \'<suffix>\'`';
				continue;
			}

			$library = str_replace( '_', '-', strtolower( $m[2] ) );
			$file    = $m[1] . '-' . ( $versions[ $library ] ?? '?' ) . $m[3];

			if ( ! is_file( self::root() . '/libs/js/' . $file ) ) {
				$missing[] = $reference['where'] . ' — libs/js/' . $file . ' does not exist';
				continue;
			}

			$resolved[ $file ] = true;
		}

		$this->assertSame( array(), $missing, "A `libs/js/` enqueue names a file that is not there, so the browser gets a 404:\n\n  " . implode( "\n  ", $missing ) );

		$scripts = array_values( array_filter( self::present(), static fn ( string $entry ): bool => str_ends_with( $entry, '.js' ) ) );
		sort( $scripts );
		$found = array_keys( $resolved );
		sort( $found );
		$this->assertSame( $scripts, $found, 'Every bundle in libs/js/ is reached by a resolved enqueue path; a scan that resolves fewer has stopped early.' );
	}

	public function test_the_scan_finds_the_bundles_and_their_enqueues(): void {
		$this->assertNotSame(
			array(),
			self::present(),
			'libs/js/ scanned empty — the directory moved, and an empty scan must never read as clean.'
		);

		$statements = self::libs_js_statements();

		// THE MESSAGE BELOW STATED THE RIGHT INVARIANT AND THE ASSERTION DID
		// NOT CHECK IT (#1428).
		//
		// "Every vendored bundle is enqueued from somewhere" is exactly the
		// property worth holding -- but the assertion counted references
		// against a floor of four while the real population is ten, leaving six
		// of slack. Measured: a collector silently returning half the
		// statements clears the floor with five and leaves this green, which is
		// the #1423 shape.
		//
		// So the check is now the sentence: each bundle must appear. It is
		// relational rather than a floor, so it neither goes stale when a
		// bundle is added nor tolerates a partial scan -- the first half of the
		// walk covers html2canvas and jspdf only, and altcha and thumbmark sit
		// beyond it.
		$enqueued = array();

		foreach ( $statements as $reference ) {
			foreach ( self::present() as $bundle ) {
				if ( str_contains( $reference['statement'], 'libs/js/' . self::library_of( $bundle ) . '-' ) ) {
					$enqueued[ $bundle ] = true;
				}
			}
		}

		$this->assertSame(
			array(),
			array_values( array_diff( self::present(), array_keys( $enqueued ) ) ),
			'A bundle sits in `libs/js/` and no PHP enqueue references it. Either it is dead weight in'
			. ' the distributable, or the scan stopped before reaching its enqueue -- and a scan that'
			. ' stops early silently approves direction D for everything past that point.'
		);

		$multiline = 0;

		foreach ( $statements as $reference ) {
			if ( str_contains( $reference['statement'], "\n" ) ) {
				++$multiline;
			}
		}

		$this->assertGreaterThan(
			0,
			$multiline,
			'No multi-line enqueue was captured. The `$ver` argument sits on its own line in the '
			. 'multi-line form, so a scan that only ever sees one line cannot catch the defect '
			. 'direction D exists for.'
		);
	}
}
