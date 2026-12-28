<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use FreeFormCertificate\Generators\QrEncoder;
use PHPUnit\Framework\TestCase;

/**
 * The plugin's QR encoder, chillerlan/php-qrcode behind `QrEncoder` (#3327).
 *
 * `tests/fixtures/qr-encoder-vectors.json` is the corpus: real payloads at
 * every level, each with the version the retired phpqrcode drew it at, the
 * segments and the matrix. Here the PHP side must reproduce it exactly and
 * never grow a code past phpqrcode's version; `qr-encoder-parity.test.js`
 * draws the same matrices with Nayuki's qrcodegen, so the fixture is checked
 * by a second implementation and not only frozen. Regenerate it only on
 * purpose, when an update of the library changes what it draws.
 *
 * @covers \FreeFormCertificate\Generators\QrEncoder
 */
final class QrEncoderTest extends TestCase {

	/**
	 * The fixture's cases.
	 *
	 * @return array<string, array{0: array{text: string, ecc: string, phpqrcode_version: int, version: int, segments: array<int, array{mode: string, data: string}>, rows: array<int, string>}}>
	 */
	public static function vectors(): array {
		$cases = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/qr-encoder-vectors.json' ), true );
		$out   = array();
		foreach ( (array) $cases as $case ) {
			$out[ $case['ecc'] . ' ' . substr( (string) json_encode( $case['text'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), 0, 40 ) ] = array( $case );
		}
		return $out;
	}

	/**
	 * @dataProvider vectors
	 *
	 * @param array{text: string, ecc: string, phpqrcode_version: int, version: int, segments: array<int, array{mode: string, data: string}>, rows: array<int, string>} $case Vector.
	 */
	public function test_it_draws_the_vector_exactly_and_never_larger_than_phpqrcode( array $case ): void {
		$version = QrEncoder::version( $case['text'], $case['ecc'] );

		$this->assertLessThanOrEqual( $case['phpqrcode_version'], $version, 'A code the plugin drew before must not grow: it prints smaller modules in the same space.' );
		$this->assertSame( $case['version'], $version );
		$this->assertSame( $case['segments'], QrEncoder::segments( $case['text'], $version ) );

		$rows = array();
		foreach ( QrEncoder::matrix( $case['text'], $case['ecc'] ) as $row ) {
			$rows[] = implode( '', array_map( 'intval', $row ) );
		}
		$this->assertSame( $case['rows'], $rows );
		$this->assertCount( 4 * $version + 17, $rows, 'The matrix is drawn at the version measured, so capacity and drawing agree.' );
	}

	public function test_the_corpus_covers_every_level_and_mode(): void {
		$levels = array();
		$modes  = array();
		foreach ( self::vectors() as $case ) {
			$levels[ $case[0]['ecc'] ] = true;
			foreach ( $case[0]['segments'] as $segment ) {
				$modes[ $segment['mode'] ] = true;
			}
		}
		ksort( $levels );
		ksort( $modes );

		$this->assertSame( array( 'H', 'L', 'M', 'Q' ), array_keys( $levels ) );
		$this->assertSame( array( 'alphanumeric', 'byte', 'numeric' ), array_keys( $modes ) );
	}

	/**
	 * Character capacities of ISO/IEC 18004 table 7, the numbers a reader of
	 * the standard checks a QR encoder against.
	 *
	 * @return array<string, array{0: string, 1: string, 2: int, 3: int}>
	 */
	public static function capacities(): array {
		return array(
			'byte, version 1-L'          => array( 'a', 'L', 1, 17 ),
			'byte, version 1-H'          => array( 'a', 'H', 1, 7 ),
			'byte, version 10-M'         => array( 'a', 'M', 10, 213 ),
			'byte, version 40-L'         => array( 'a', 'L', 40, 2953 ),
			'byte, version 40-M'         => array( 'a', 'M', 40, 2331 ),
			'byte, version 40-Q'         => array( 'a', 'Q', 40, 1663 ),
			'byte, version 40-H'         => array( 'a', 'H', 40, 1273 ),
			// Numeric count fields widen from 12 to 14 bits at version 27.
			'numeric, version 26-L'      => array( '7', 'L', 26, 3283 ),
			'numeric, version 40-L'      => array( '7', 'L', 40, 7089 ),
			'alphanumeric, version 40-L' => array( 'A', 'L', 40, 4296 ),
		);
	}

	/**
	 * @dataProvider capacities
	 *
	 * @param string $char    A character of the mode.
	 * @param string $ecc     Level.
	 * @param int    $version The version.
	 * @param int    $count   How many characters it holds.
	 */
	public function test_it_holds_what_the_standard_says_and_not_one_more( string $char, string $ecc, int $version, int $count ): void {
		$this->assertSame( $version, QrEncoder::version( str_repeat( $char, $count ), $ecc ) );
		$this->assertSame( 40 === $version ? 0 : $version + 1, QrEncoder::version( str_repeat( $char, $count + 1 ), $ecc ) );
	}

	public function test_a_full_version_40_code_is_drawn(): void {
		$this->assertCount( 177, QrEncoder::matrix( str_repeat( 'a', 1273 ), 'H' ), 'A text that fits exactly is drawn, not refused for a terminator the standard lets a full code drop.' );
	}

	public function test_a_short_digit_run_inside_text_stays_in_bytes(): void {
		$this->assertSame(
			array(
				array(
					'mode' => 'byte',
					'data' => 'ab12cd',
				),
			),
			QrEncoder::segments( 'ab12cd', 1 ),
			'Two digits cost less in bytes than the header a numeric segment needs.'
		);
	}

	public function test_a_long_digit_run_gets_its_own_segment(): void {
		$this->assertSame(
			array(
				array(
					'mode' => 'byte',
					'data' => 'id=',
				),
				array(
					'mode' => 'numeric',
					'data' => '1234567890123456',
				),
			),
			QrEncoder::segments( 'id=1234567890123456', 1 )
		);
	}

	public function test_a_run_too_long_for_its_length_field_is_refused(): void {
		$text = str_repeat( 'a', 256 );

		$this->assertNull( QrEncoder::segments( $text, 9 ), 'Versions 1-9 count bytes in 8 bits.' );
		$this->assertSame( PHP_INT_MAX, QrEncoder::bits( $text, 9 ) );
		$this->assertNotNull( QrEncoder::segments( $text, 10 ) );
	}

	public function test_nothing_is_drawn_for_empty_or_oversized_text(): void {
		$this->assertSame( array(), QrEncoder::matrix( '', 'M' ) );
		$this->assertSame( 0, QrEncoder::version( '', 'M' ) );
		$this->assertSame( array(), QrEncoder::matrix( str_repeat( 'a', 2954 ), 'L' ) );
		$this->assertSame( array(), QrEncoder::segments( '', 1 ) );
	}

	public function test_an_unknown_level_reads_as_m(): void {
		$this->assertSame( QrEncoder::version( 'https://example.org/abc', 'M' ), QrEncoder::version( 'https://example.org/abc', 'X' ) );
		$this->assertSame( QrEncoder::data_bits( 5, 'M' ), QrEncoder::data_bits( 5, 'z' ) );
		$this->assertSame( QrEncoder::data_bits( 5, 'H' ), QrEncoder::data_bits( 5, 'h' ) );
	}

	public function test_the_png_keeps_phpqrcode_geometry(): void {
		$matrix = QrEncoder::matrix( 'https://example.org/s/Ab3dE', 'M' );
		$side   = count( $matrix );
		$png    = QrEncoder::png( $matrix, 10, 4 );
		$image  = imagecreatefromstring( $png );

		$this->assertStringStartsWith( "\x89PNG", $png );
		$this->assertNotFalse( $image );
		$this->assertSame( ( $side + 8 ) * 10, imagesx( $image ) );
		$this->assertSame( ( $side + 8 ) * 10, imagesy( $image ) );
		$this->assertFalse( imageistruecolor( $image ), 'A two-colour palette image, as before.' );

		$rgb = static function ( int $x, int $y ) use ( $image ): int {
			$c = imagecolorsforindex( $image, imagecolorat( $image, $x, $y ) );
			return ( $c['red'] << 16 ) | ( $c['green'] << 8 ) | $c['blue'];
		};
		$this->assertSame( 0xFFFFFF, $rgb( 39, 39 ), 'The quiet zone is white.' );
		$this->assertSame( 0x000000, $rgb( 40, 40 ), 'The finder pattern starts right after it.' );
		$this->assertSame( 0xFFFFFF, $rgb( 5, 45 ), 'The quiet zone runs down the left side too.' );
		$this->assertSame( 0x000000, $rgb( 49, 49 ), 'A module is point pixels wide.' );
	}

	public function test_no_png_without_a_matrix(): void {
		$this->assertSame( '', QrEncoder::png( array(), 10, 4 ) );
	}

	/**
	 * The modules a reader locates a code by, counted by hand from ISO/IEC
	 * 18004: 30 format bits and the dark module in every version, the two
	 * timing rows between the finders, one 5x5 alignment pattern from version
	 * 2, six from version 7 (two of them over the timing rows) and the two
	 * 6x3 version blocks.
	 *
	 * @return array<string, array{0: int, 1: int}>
	 */
	public static function structures(): array {
		return array(
			'version 1' => array( 21, 30 + 1 + 2 * 5 ),
			'version 2' => array( 25, 30 + 1 + 2 * 9 + 25 ),
			'version 7' => array( 45, 30 + 1 + 2 * 29 + 6 * 25 - 2 * 5 + 2 * 18 ),
		);
	}

	/**
	 * @dataProvider structures
	 */
	public function test_structure_counts_the_modules_a_reader_locates_by( int $side, int $count ): void {
		$this->assertSame( $count, array_sum( array_map( 'count', QrEncoder::structure( $side ) ) ) );
	}

	public function test_structure_places_each_kind_where_the_standard_does(): void {
		$v2 = QrEncoder::structure( 25 );
		$this->assertTrue( isset( $v2[6][8], $v2[6][16], $v2[8][6], $v2[16][6] ), 'Timing rows run between the finders.' );
		$this->assertTrue( isset( $v2[16][16], $v2[18][18], $v2[20][20] ), 'Version 2 has one alignment pattern, centred at 18.' );
		$this->assertTrue( isset( $v2[17][8] ), 'The dark module sits at 4v + 9, column 8.' );
		$this->assertTrue( isset( $v2[8][0], $v2[0][8], $v2[8][24], $v2[24][8] ), 'Format bits sit beside each finder.' );
		$this->assertFalse( isset( $v2[0][0] ), 'The finders are drawn as eyes, not listed here.' );
		$this->assertFalse( isset( $v2[12][12] ), 'A data module is not structure.' );
		$this->assertFalse( isset( $v2[0][14] ), 'Version 2 carries no version block.' );

		$v7 = QrEncoder::structure( 45 );
		$this->assertTrue( isset( $v7[0][34], $v7[5][36], $v7[34][0], $v7[36][5] ), 'From version 7 the two version blocks appear.' );
		$this->assertTrue( isset( $v7[22][22] ), 'Version 7 has an alignment pattern at the centre.' );
	}

	public function test_structure_is_empty_for_a_side_no_version_has(): void {
		$this->assertSame( array(), QrEncoder::structure( 20 ) );
		$this->assertSame( array(), QrEncoder::structure( 17 ) );
		$this->assertSame( array(), QrEncoder::structure( 185 ) );
		$this->assertNotSame( array(), QrEncoder::structure( 177 ) );
	}
}
