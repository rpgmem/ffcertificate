<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use FreeFormCertificate\Generators\QrDesign;
use FreeFormCertificate\Generators\QrSvgRenderer;
use PHPUnit\Framework\TestCase;

/**
 * Every design the QR editor offers reads back with a margin (#3330).
 *
 * `QrRoundTripTest` reads the plain matrix; this test reads what an operator
 * actually prints, with each combination of dots, eye frame and eye ball,
 * with a logo and inside every frame. A design that reads only when the image
 * is perfect fails on paper and under a phone's camera, so each one must read
 * four ways:
 *
 * - as drawn;
 * - with the ink spread by 5% of a module on every edge, as a printer does;
 * - with the ink thinned by the same 5%, as a light print or glare does;
 * - at 3 pixels a module, a small code seen from afar.
 *
 * The images come from rsvg-convert, which draws the SVG the plugin serves,
 * and the reader is zbar, which shares no code with the encoder. The ink
 * margin is an SVG `feMorphology` over the whole drawing at 20 pixels a
 * module: eroding an opaque image grows the dark and dilating it grows the
 * light, so the radius of half a design unit is 5% of a module.
 *
 * A design that fails is fixed in the drawing; there is no list of designs
 * allowed to fail, because every one the editor offered held the margin once
 * the drawing was fixed. Both tools are installed by the CI job
 * "QR read-back (zbar)", which sets FFC_REQUIRE_ZBAR so a missing tool
 * fails instead of skipping.
 *
 * @covers \FreeFormCertificate\Generators\QrSvgRenderer
 */
final class QrDesignReadabilityTest extends TestCase {

	/** Pixels a module when the image is drawn sharp. */
	private const SHARP = 20;

	/** Pixels a module for the small-code reading. */
	private const SMALL = 3;

	/** Design units a module (QrSvgRenderer::U). */
	private const UNIT = 10;

	protected function setUp(): void {
		parent::setUp();
		if ( null === self::tool( 'zbarimg' ) || null === self::tool( 'rsvg-convert' ) ) {
			if ( '1' === getenv( 'FFC_REQUIRE_ZBAR' ) ) {
				$this->fail( 'FFC_REQUIRE_ZBAR is set, but zbarimg or rsvg-convert is not on PATH.' );
			}
			$this->markTestSkipped( 'zbarimg and rsvg-convert are needed; the "QR read-back (zbar)" job installs both.' );
		}
		\Brain\Monkey\setUp();
		\Brain\Monkey\Functions\when( 'wp_strip_all_tags' )->alias( static fn( $s ) => strip_tags( (string) $s ) );
		\Brain\Monkey\Functions\when( 'esc_attr' )->alias( static fn( $s ) => htmlspecialchars( (string) $s, ENT_QUOTES ) );
		\Brain\Monkey\Functions\when( 'esc_html' )->alias( static fn( $s ) => htmlspecialchars( (string) $s, ENT_QUOTES ) );
		\Brain\Monkey\Functions\when( '__' )->returnArg();
	}

	protected function tearDown(): void {
		\Brain\Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * The texts a printed code most often carries: a signed verification
	 * link, the longest the plugin draws by default, and a short Wi-Fi code,
	 * whose small version leaves a design the least room.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function texts(): array {
		$vector = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/signed-qr-vector.json' ), true );

		return array(
			'signed link' => array( 'https://www.exemplo.sp.gov.br/valid/#token=' . str_repeat( 'a', 32 ) . '&s=' . $vector['full']['s'] ),
			'wifi'        => array( 'WIFI:T:WPA;S:Escola-Rede;P:fake-wifi-123;;' ),
		);
	}

	/**
	 * @dataProvider texts
	 */
	public function test_every_design_reads_with_a_margin( string $text ): void {
		$svgs = array();
		foreach ( self::designs() as $name => $design ) {
			$svgs[ $name ] = QrSvgRenderer::render( $text, $design, '' !== $design->logo ? 'H' : 'M' );
			$this->assertNotSame( '', $svgs[ $name ], $name . ' drew nothing.' );
		}

		$reads = self::read_all( $svgs, $text );
		$this->assertCount( 4 * count( $svgs ), $reads, 'Every design was read four ways.' );

		$unexpected = array();
		foreach ( $reads as $read ) {
			list( $name, $reading, $result ) = $read;
			if ( $result !== $text ) {
				$unexpected[] = $name . ' (' . $reading . ')';
			}
		}
		$this->assertSame( array(), $unexpected, 'These designs do not read with the margin; fix the drawing (QrSvgRenderer), never the margin.' );
	}

	public function test_the_ink_readings_move_the_edges_the_way_they_say(): void {
		list( $text ) = self::texts()['signed link'];
		$svg          = QrSvgRenderer::render( $text, QrDesign::plain(), 'M' );
		$modules      = self::modules( $svg );

		$drawn = self::dark_share( self::raster( $svg, $modules * self::SHARP ) );
		$more  = self::dark_share( self::raster( self::morph( $svg, 'erode' ), $modules * self::SHARP ) );
		$less  = self::dark_share( self::raster( self::morph( $svg, 'dilate' ), $modules * self::SHARP ) );

		// Each reading moves the dark area by a few percent, in its own
		// direction; an unapplied filter would leave all three equal.
		$this->assertGreaterThan( $drawn + 0.01, $more, 'Eroding the image spreads the ink.' );
		$this->assertLessThan( $drawn - 0.01, $less, 'Dilating the image thins the ink.' );

		foreach ( self::read_all( array( 'plain' => $svg ), $text ) as $read ) {
			$this->assertSame( $text, $read[2], 'The plain design reads ' . $read[1] . '.' );
		}
	}

	/**
	 * Every combination of dots, eye frame and eye ball, each dot shape with
	 * a logo, and every frame.
	 *
	 * @return array<string, QrDesign>
	 */
	private static function designs(): array {
		static $designs = null;
		if ( null !== $designs ) {
			return $designs;
		}

		$logo    = 'data:image/png;base64,' . base64_encode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/img/certificate-defaults/default_assinagture_1.png' ) );
		$designs = array();
		foreach ( QrDesign::DOTS as $dots ) {
			foreach ( QrDesign::EYE_FRAMES as $frame ) {
				foreach ( QrDesign::EYE_BALLS as $ball ) {
					$designs[ "$dots/$frame/$ball" ] = new QrDesign( array( 'dots' => $dots, 'eye_frame' => $frame, 'eye_ball' => $ball ) );
				}
			}
			$designs[ "$dots with a logo" ] = new QrDesign( array( 'dots' => $dots, 'logo' => $logo ) );
		}
		foreach ( QrDesign::FRAMES as $frame ) {
			$designs[ "frame $frame" ] = new QrDesign( array( 'dots' => 'rounded', 'frame' => $frame, 'frame_text' => 'Scan me', 'frame_icon' => 'scan' ) );
		}
		return $designs;
	}

	/**
	 * Read every design four ways.
	 *
	 * A reading that fails is read again at 90% and 110% of its size, and
	 * fails only when all three do: zbar misses a sound code now and then at
	 * one exact pixel count (a signed link with a logo failed at 2020 pixels
	 * wide and read at 1800, 2200 and 2400), which is the reader's sampling,
	 * not the design's margin (#3330).
	 *
	 * @param array<string, string> $svgs Design name => SVG.
	 * @param string                $text The text every design encodes.
	 * @return list<array{0: string, 1: string, 2: string}> Name, reading, text zbar read.
	 */
	private static function read_all( array $svgs, string $text ): array {
		$jobs = array();
		$map  = array();
		foreach ( $svgs as $name => $svg ) {
			$modules  = self::modules( $svg );
			$variants = array(
				'as drawn' => array( $svg, $modules * self::SHARP ),
				'ink +5%'  => array( self::morph( $svg, 'erode' ), $modules * self::SHARP ),
				'ink -5%'  => array( self::morph( $svg, 'dilate' ), $modules * self::SHARP ),
				'small'    => array( $svg, $modules * self::SMALL ),
			);
			foreach ( $variants as $reading => $variant ) {
				$id          = 'r' . count( $map );
				$jobs[ $id ] = $variant;
				$map[ $id ]  = array( $name, $reading );
			}
		}
		$texts = self::run_jobs( $jobs );

		// The second chance, for the readings that failed: the text is right
		// when either neighbouring size reads it.
		$retry = array();
		foreach ( $texts as $id => $read ) {
			if ( $read !== $text ) {
				$retry[ $id . 'a' ] = array( $jobs[ $id ][0], $jobs[ $id ][1] * 0.9 );
				$retry[ $id . 'b' ] = array( $jobs[ $id ][0], $jobs[ $id ][1] * 1.1 );
			}
		}
		$again = self::run_jobs( $retry );

		$reads = array();
		foreach ( $map as $id => $where ) {
			$read = $texts[ $id ];
			if ( isset( $again[ $id . 'a' ] ) ) {
				$read = $text === $again[ $id . 'a' ] ? $again[ $id . 'a' ] : $again[ $id . 'b' ];
			}
			$reads[] = array( $where[0], $where[1], $read );
		}
		return $reads;
	}

	/**
	 * Draw and read SVGs in parallel, one file pair each in a temporary
	 * directory; xargs runs them on every core, which takes the run from a
	 * quarter of an hour to a few minutes.
	 *
	 * @param array<string, array{0: string, 1: float}> $jobs Id => SVG and width in pixels.
	 * @return array<string, string> Id => text zbar read, '' for none.
	 */
	private static function run_jobs( array $jobs ): array {
		if ( array() === $jobs ) {
			return array();
		}
		$dir = sys_get_temp_dir() . '/ffc-qr-read-' . bin2hex( random_bytes( 6 ) );
		mkdir( $dir );

		$list = '';
		foreach ( $jobs as $id => $job ) {
			file_put_contents( $dir . '/' . $id . '.svg', $job[0] );
			$list .= (int) round( $job[1] ) . ' ' . $id . "\n";
		}
		file_put_contents( $dir . '/jobs', $list );

		$each = escapeshellarg( (string) self::tool( 'rsvg-convert' ) ) . ' -b white -w "$0" "$1.svg" -o "$1.png" && '
			. escapeshellarg( (string) self::tool( 'zbarimg' ) ) . ' --quiet --raw -Sbinary "$1.png" > "$1.txt" 2>/dev/null; true';
		shell_exec( 'cd ' . escapeshellarg( $dir ) . ' && xargs -P "$(nproc 2>/dev/null || echo 2)" -L 1 sh -c ' . escapeshellarg( $each ) . ' < jobs 2>/dev/null' );

		$texts = array();
		foreach ( array_keys( $jobs ) as $id ) {
			$file         = $dir . '/' . $id . '.txt';
			$texts[ $id ] = is_file( $file ) ? rtrim( (string) file_get_contents( $file ), "\n" ) : '';
		}

		foreach ( (array) glob( $dir . '/*' ) as $file ) {
			unlink( (string) $file );
		}
		rmdir( $dir );
		return $texts;
	}

	/**
	 * A design's width in modules, quiet zone and frame included.
	 *
	 * @param string $svg The design's SVG.
	 */
	private static function modules( string $svg ): float {
		preg_match( '/viewBox="0 0 ([\d.]+)/', $svg, $box );
		return (float) $box[1] / self::UNIT;
	}

	/**
	 * The share of an image's pixels that are dark.
	 *
	 * @param string $png PNG bytes.
	 */
	private static function dark_share( string $png ): float {
		$image = imagecreatefromstring( $png );
		if ( false === $image ) {
			return 0.0;
		}
		$width  = imagesx( $image );
		$height = imagesy( $image );
		$dark   = 0;
		for ( $y = 0; $y < $height; $y++ ) {
			for ( $x = 0; $x < $width; $x++ ) {
				$rgb   = imagecolorsforindex( $image, imagecolorat( $image, $x, $y ) );
				$dark += ( $rgb['red'] + $rgb['green'] + $rgb['blue'] ) < 384 ? 1 : 0;
			}
		}
		return $dark / ( $width * $height );
	}

	/**
	 * The SVG with its whole drawing eroded or dilated by half a design unit.
	 *
	 * @param string $svg      The design's SVG.
	 * @param string $operator erode (more ink) or dilate (less ink).
	 */
	private static function morph( string $svg, string $operator ): string {
		$open = strpos( $svg, '>' ) + 1;
		$head = '<defs><filter id="ffc-test-ink" x="0" y="0" width="1" height="1"><feMorphology operator="' . $operator . '" radius="0.5"/></filter></defs><g filter="url(#ffc-test-ink)">';

		return substr( $svg, 0, $open ) . $head . substr( $svg, $open, strrpos( $svg, '</svg>' ) - $open ) . '</g></svg>';
	}

	/**
	 * An SVG drawn on white at the given width.
	 *
	 * @param string $svg   SVG.
	 * @param float  $width Pixels.
	 */
	private static function raster( string $svg, float $width ): string {
		return self::pipe( escapeshellarg( (string) self::tool( 'rsvg-convert' ) ) . ' -b white -w ' . (int) round( $width ), $svg );
	}

	/**
	 * A command's standard output, run on a temporary file holding the input.
	 *
	 * Patchwork wraps PHP's file streams, so a process pipe cannot be read
	 * here; the input goes through a file, as `QrRoundTripTest` does.
	 *
	 * @param string $command Shell command; the file's path is appended.
	 * @param string $input   Bytes to put in the file.
	 */
	private static function pipe( string $command, string $input ): string {
		$file = (string) tempnam( sys_get_temp_dir(), 'ffc-qr-read-' );
		file_put_contents( $file, $input );
		$out = (string) shell_exec( $command . ' ' . escapeshellarg( $file ) . ' 2>/dev/null' );
		unlink( $file );
		return $out;
	}

	/**
	 * A tool's path on PATH, or null.
	 *
	 * @param string $name Executable.
	 */
	private static function tool( string $name ): ?string {
		foreach ( explode( PATH_SEPARATOR, (string) getenv( 'PATH' ) ) as $dir ) {
			if ( '' !== $dir && is_executable( $dir . '/' . $name ) ) {
				return $dir . '/' . $name;
			}
		}
		return null;
	}
}
