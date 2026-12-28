<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use FreeFormCertificate\Generators\QrCapacity;
use FreeFormCertificate\Generators\QrEncoder;
use FreeFormCertificate\Generators\QrSvgRenderer;
use PHPUnit\Framework\TestCase;

/**
 * The QR codes the plugin draws read back as exactly the text encoded
 * (#2648).
 *
 * Every other QR test measures the grid: how many modules, how many pixels.
 * None proves that a reader recovers the text, and a signed payload is
 * fragile in exactly that way, since one wrong byte reads as a forged
 * signature (#2639). So this test encodes with the plugin's own path
 * (`QrSvgRenderer::matrix()` for the SVG, `QrEncoder::png()` for the PNG) and
 * decodes with two readers: chillerlan/php-qrcode's, from the dev-only
 * package that never ships, and zbar, which shares no code with the encoder
 * (#3327). A reader corrects errors, as a phone does, so a read-back proves a
 * code scans; that the matrix carries no error to correct is
 * `QrEncoderTest`'s and `qr-encoder-parity.test.js`'s job.
 *
 * @covers \FreeFormCertificate\Generators\QrSvgRenderer::matrix
 * @covers \FreeFormCertificate\Generators\QrCapacity::free_level
 */
final class QrRoundTripTest extends TestCase {

	/** Pixels per module in the images the reader decodes. */
	private const SCALE = 4;

	/**
	 * Every text the plugin encodes, by kind.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function texts(): array {
		$vector = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/signed-qr-vector.json' ), true );
		$link   = 'https://www.exemplo.sp.gov.br/valid/#token=' . str_repeat( 'a', 32 );

		return array(
			'link only'                    => array( $link ),
			'signed, compact'              => array( $link . '&s=' . $vector['compact']['s'] ),
			'signed, full'                 => array( $link . '&s=' . $vector['full']['s'] ),
			// The QR generator encodes free text and vCards as they are typed.
			'accents and escaped separator' => array( 'José | Maria\\ Ação – Formação em Libras' ),
			'short URL'                    => array( 'https://exemplo.test/s/Ab3dE' ),
		);
	}

	/**
	 * A module matrix drawn as the PNG a camera would see: black modules on
	 * white, with a four-module quiet zone.
	 *
	 * @param array<int, array<int, bool>> $matrix Modules, dark = true.
	 */
	private static function png( array $matrix ): string {
		$quiet = 4;
		$side  = ( count( $matrix ) + 2 * $quiet ) * self::SCALE;
		$image = imagecreatetruecolor( $side, $side );
		$white = (int) imagecolorallocate( $image, 255, 255, 255 );
		$black = (int) imagecolorallocate( $image, 0, 0, 0 );
		imagefill( $image, 0, 0, $white );
		foreach ( $matrix as $y => $row ) {
			foreach ( $row as $x => $dark ) {
				if ( $dark ) {
					$left = ( $x + $quiet ) * self::SCALE;
					$top  = ( $y + $quiet ) * self::SCALE;
					imagefilledrectangle( $image, $left, $top, $left + self::SCALE - 1, $top + self::SCALE - 1, $black );
				}
			}
		}
		ob_start();
		imagepng( $image );
		return (string) ob_get_clean();
	}

	/**
	 * The text an independent reader recovers from an image.
	 *
	 * @param string $png PNG bytes.
	 */
	private static function read( string $png ): string {
		$reader = new QRCode( new QROptions( array( 'readerUseImagickIfAvailable' => false ) ) );
		return (string) $reader->readFromBlob( $png );
	}

	/**
	 * @dataProvider texts
	 *
	 * @param string $text What the plugin encodes.
	 */
	public function test_the_svg_path_reads_back_exactly_at_every_level( string $text ): void {
		foreach ( array( 'L', 'M', 'Q', 'H' ) as $level ) {
			$matrix = QrSvgRenderer::matrix( $text, $level );
			$this->assertNotSame( array(), $matrix, 'Precondition: the text was encoded at ' . $level . '.' );

			$this->assertSame( $text, self::read( self::png( $matrix ) ), 'Level ' . $level );
		}
	}

	/**
	 * The PNG the certificate and the short URL draw, at the quiet zone the
	 * default models print (2 modules) and at none.
	 *
	 * @dataProvider texts
	 *
	 * @param string $text What the plugin encodes.
	 */
	public function test_the_png_path_reads_back_exactly( string $text ): void {
		foreach ( array( 2, 0 ) as $margin ) {
			$png = QrEncoder::png( QrEncoder::matrix( $text, 'M' ), self::SCALE, $margin );

			// A PNG drawn with no quiet zone is read on a page with room
			// around it, as the certificate prints it: pad it the same way.
			if ( 0 === $margin ) {
				$png = self::padded( $png );
			}

			$this->assertSame( $text, self::read( $png ), 'Margin ' . $margin );
		}
	}

	/**
	 * A code drawn at the level raised for free (#2648) reads back too.
	 *
	 * @dataProvider texts
	 *
	 * @param string $text What the plugin encodes.
	 */
	public function test_a_code_at_the_free_level_reads_back_exactly( string $text ): void {
		$level = QrCapacity::free_level( $text, 'M' );

		$this->assertSame( $text, self::read( self::png( QrSvgRenderer::matrix( $text, $level ) ) ), 'Level ' . $level );
	}

	/**
	 * zbar reads every text at every level, from the SVG matrix and the PNG.
	 *
	 * zbar is a system tool, not a Composer package. The `QR read-back (zbar)`
	 * CI job installs it and sets `FFC_REQUIRE_ZBAR`, which turns its absence
	 * into a failure; elsewhere the test is skipped, so a local run without it
	 * says so instead of passing silently.
	 */
	public function test_zbar_reads_every_code_back_exactly(): void {
		if ( null === self::zbar_path() ) {
			if ( '1' === getenv( 'FFC_REQUIRE_ZBAR' ) ) {
				$this->fail( 'FFC_REQUIRE_ZBAR is set and zbarimg is not installed.' );
			}
			$this->markTestSkipped( 'zbarimg is not installed (apt-get install zbar-tools).' );
		}

		$read = 0;
		foreach ( self::texts() as $name => list( $text ) ) {
			foreach ( array( 'L', 'M', 'Q', 'H' ) as $level ) {
				$matrix = QrEncoder::matrix( $text, $level );
				$this->assertSame( $text, self::zbar( self::png( $matrix ) ), $name . ', SVG matrix at ' . $level );
				$this->assertSame( $text, self::zbar( QrEncoder::png( $matrix, self::SCALE, 2 ) ), $name . ', PNG at ' . $level );
				$read += 2;
			}
		}
		$this->assertSame( 8 * count( self::texts() ), $read );
	}

	/**
	 * Where zbarimg is, or null.
	 */
	private static function zbar_path(): ?string {
		foreach ( explode( PATH_SEPARATOR, (string) getenv( 'PATH' ) ) as $dir ) {
			if ( '' !== $dir && is_executable( $dir . '/zbarimg' ) ) {
				return $dir . '/zbarimg';
			}
		}
		return null;
	}

	/**
	 * The text zbar reads from an image, as raw bytes.
	 *
	 * @param string $png PNG bytes.
	 */
	private static function zbar( string $png ): string {
		$file = (string) tempnam( sys_get_temp_dir(), 'ffc-zbar-' );
		file_put_contents( $file, $png );
		$out = (string) shell_exec( escapeshellarg( (string) self::zbar_path() ) . ' --quiet --raw -Sbinary ' . escapeshellarg( $file ) . ' 2>/dev/null' );
		unlink( $file );
		return rtrim( $out, "\n" );
	}

	public function test_a_code_does_not_read_as_another_text(): void {
		list( $first ) = self::texts()['signed, full'];
		list( $other ) = self::texts()['signed, compact'];

		$this->assertNotSame( $other, self::read( self::png( QrSvgRenderer::matrix( $first, 'M' ) ) ), 'The reader returns what was encoded, not any valid text.' );
	}

	/**
	 * A PNG placed on a white page, with four modules of room on each side.
	 *
	 * @param string $png PNG bytes.
	 */
	private static function padded( string $png ): string {
		$source = imagecreatefromstring( $png );
		if ( false === $source ) {
			throw new \RuntimeException( 'The encoder drew no PNG.' );
		}
		$room  = 4 * self::SCALE;
		$width = imagesx( $source ) + 2 * $room;
		$page  = imagecreatetruecolor( $width, imagesy( $source ) + 2 * $room );
		imagefill( $page, 0, 0, (int) imagecolorallocate( $page, 255, 255, 255 ) );
		imagecopy( $page, $source, $room, $room, 0, 0, imagesx( $source ), imagesy( $source ) );
		ob_start();
		imagepng( $page );
		return (string) ob_get_clean();
	}
}
