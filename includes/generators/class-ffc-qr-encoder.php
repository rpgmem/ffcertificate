<?php
/**
 * The one place the plugin talks to its QR encoder.
 *
 * @package FreeFormCertificate\Generators
 * @since   7.8.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Generators;

use FreeFormCertificate\Vendor\chillerlan\QRCode\Common\EccLevel;
use FreeFormCertificate\Vendor\chillerlan\QRCode\Common\Version;
use FreeFormCertificate\Vendor\chillerlan\QRCode\Data\QRMatrix;
use FreeFormCertificate\Vendor\chillerlan\QRCode\QRCode;
use FreeFormCertificate\Vendor\chillerlan\QRCode\QROptions;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Encodes text into a QR matrix with chillerlan/php-qrcode (#3327).
 *
 * The library is vendored under `libs/php/php-qrcode/`, its namespace prefixed
 * so another plugin's copy cannot collide. Everything else in the plugin
 * reaches it through this class: `QrSvgRenderer::matrix()` and the PNG for
 * the matrix, `QrCapacity` for the version and the room left.
 *
 * The text is split into numeric, alphanumeric and byte runs before it is
 * encoded, the way the retired phpqrcode did. Encoding everything as bytes
 * grew common payloads by a version or two (a verification URL from 4 to 5),
 * so the split is the optimal one, computed per version group because the
 * length fields widen at versions 10 and 27. The version is then the
 * smallest whose data capacity holds the split's bits, and the matrix is
 * drawn at exactly that version, so a measurement here and a drawn code can
 * never disagree. The version is passed as `version`, never as a range:
 * the library's own guess keeps four bits for a terminator the standard
 * lets a full code drop, so it refuses a text that fits exactly.
 */
final class QrEncoder {

	/** Largest QR code version. */
	public const MAX_VERSION = 40;

	/** A cost no path reaches, kept far from PHP_INT_MAX so adding to it cannot overflow. */
	private const UNREACHABLE = PHP_INT_MAX >> 2;

	/** The 45 characters alphanumeric mode holds. */
	private const ALPHANUMERIC = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ $%*+-./:';

	/**
	 * Character-count field width per mode, for versions 1-9, 10-26 and 27-40
	 * (ISO/IEC 18004 table 3).
	 *
	 * @var array<string, array{int, int, int}>
	 */
	private const LENGTH_BITS = array(
		'numeric'      => array( 10, 12, 14 ),
		'alphanumeric' => array( 9, 11, 13 ),
		'byte'         => array( 8, 16, 16 ),
	);

	/**
	 * Cost of one character in each mode, in sixths of a bit: three digits
	 * take 10 bits, two alphanumerics 11, a byte 8.
	 *
	 * @var array<string, int>
	 */
	private const CHAR_COST = array(
		'numeric'      => 20,
		'alphanumeric' => 33,
		'byte'         => 48,
	);

	/**
	 * The library's constant for each level.
	 *
	 * @var array<string, int>
	 */
	private const LEVELS = array(
		'L' => EccLevel::L,
		'M' => EccLevel::M,
		'Q' => EccLevel::Q,
		'H' => EccLevel::H,
	);

	/**
	 * Rows of modules for the text, without a quiet zone.
	 *
	 * @param string $text Text to encode.
	 * @param string $ecc  L, M, Q or H.
	 * @return array<int, array<int, bool>> Empty when the text is empty or does not fit.
	 */
	public static function matrix( string $text, string $ecc ): array {
		$version = self::version( $text, $ecc );
		if ( 0 === $version ) {
			return array();
		}

		try {
			$code = new QRCode(
				new QROptions(
					array(
						'eccLevel'     => self::LEVELS[ self::level_name( $ecc ) ],
						'version'      => $version,
						'addQuietzone' => false,
					)
				)
			);

			foreach ( self::segments( $text, $version ) ?? array() as $segment ) {
				if ( 'numeric' === $segment['mode'] ) {
					$code->addNumericSegment( $segment['data'] );
				} elseif ( 'alphanumeric' === $segment['mode'] ) {
					$code->addAlphaNumSegment( $segment['data'] );
				} else {
					$code->addByteSegment( $segment['data'] );
				}
			}

			$rows = $code->getQRMatrix()->getBooleanMatrix();
		} catch ( \Throwable $e ) {
			return array();
		}

		$matrix = array();
		foreach ( $rows as $row ) {
			$matrix[] = array_map( 'boolval', array_values( $row ) );
		}

		return $matrix;
	}

	/**
	 * The modules a reader locates the code by, apart from the three finders.
	 *
	 * Alignment and timing patterns, format and version information and the
	 * dark module do not depend on the text, only on the version, so they are
	 * read off an empty matrix of that size. A design may shape the data
	 * modules as it likes; these stay square, because a reader looks for
	 * their exact geometry (#3330).
	 *
	 * @param int $side Modules per side of the code, without the quiet zone.
	 * @return array<int, array<int, true>> Row => column => true; empty for a side no version has.
	 */
	public static function structure( int $side ): array {
		static $cache = array();
		$version      = intdiv( $side - 17, 4 );
		if ( 0 !== ( $side - 17 ) % 4 || $version < 1 || $version > self::MAX_VERSION ) {
			return array();
		}
		if ( isset( $cache[ $side ] ) ) {
			return $cache[ $side ];
		}

		$matrix = ( new QRMatrix( new Version( $version ), new EccLevel( EccLevel::M ) ) )->initFunctionalPatterns();
		$types  = array( QRMatrix::M_ALIGNMENT, QRMatrix::M_TIMING, QRMatrix::M_FORMAT, QRMatrix::M_VERSION, QRMatrix::M_DARKMODULE_LIGHT );
		$out    = array();
		for ( $y = 0; $y < $side; $y++ ) {
			for ( $x = 0; $x < $side; $x++ ) {
				if ( $matrix->checkTypeIn( $x, $y, $types ) ) {
					$out[ $y ][ $x ] = true;
				}
			}
		}

		$cache[ $side ] = $out;
		return $out;
	}

	/**
	 * A matrix drawn as a PNG: black modules on white, `$margin` modules of
	 * quiet zone on each side, `$point` pixels per module.
	 *
	 * The geometry is the retired phpqrcode's `QRcode::png()`, so a code keeps
	 * its pixel size: `( side + 2 * margin ) * point` on each axis, in a
	 * two-colour palette image.
	 *
	 * @param array<int, array<int, bool>> $matrix Rows of modules, dark = true.
	 * @param int                          $point  Pixels per module, at least 1.
	 * @param int                          $margin Quiet-zone modules, at least 0.
	 * @return string PNG bytes, or '' when there is nothing to draw or GD is missing.
	 */
	public static function png( array $matrix, int $point, int $margin ): string {
		$modules = count( $matrix );
		if ( 0 === $modules || ! function_exists( 'imagecreate' ) ) {
			return '';
		}

		$point  = max( 1, $point );
		$margin = max( 0, $margin );
		$side   = ( $modules + 2 * $margin ) * $point;
		$image  = imagecreate( $side, $side );
		if ( false === $image ) {
			return '';
		}

		// The first colour a palette image allocates is its background.
		imagecolorallocate( $image, 255, 255, 255 );
		$black = (int) imagecolorallocate( $image, 0, 0, 0 );

		foreach ( $matrix as $y => $row ) {
			foreach ( $row as $x => $dark ) {
				if ( $dark ) {
					$left = ( $x + $margin ) * $point;
					$top  = ( $y + $margin ) * $point;
					imagefilledrectangle( $image, $left, $top, $left + $point - 1, $top + $point - 1, $black );
				}
			}
		}

		ob_start();
		imagepng( $image );
		return (string) ob_get_clean();
	}

	/**
	 * The smallest version that holds the text at a level, or 0 when none does.
	 *
	 * @param string $text Text.
	 * @param string $ecc  L, M, Q or H.
	 * @return int
	 */
	public static function version( string $text, string $ecc ): int {
		if ( '' === $text ) {
			return 0;
		}

		// The split depends only on the length-field group, so it is measured
		// once per group rather than once per version.
		$bits = array();
		for ( $version = 1; $version <= self::MAX_VERSION; $version++ ) {
			$group = self::group( $version );
			if ( ! isset( $bits[ $group ] ) ) {
				$bits[ $group ] = self::bits( $text, $version );
			}
			if ( $bits[ $group ] <= self::data_bits( $version, $ecc ) ) {
				return $version;
			}
		}

		return 0;
	}

	/**
	 * Whether the text fits at a level.
	 *
	 * @param string $text Text.
	 * @param string $ecc  L, M, Q or H.
	 * @return bool
	 */
	public static function fits( string $text, string $ecc ): bool {
		return self::version( $text, $ecc ) > 0;
	}

	/**
	 * Bits the text takes at a version, headers included, or PHP_INT_MAX
	 * when a run is too long for that version's length fields.
	 *
	 * @param string $text    Text.
	 * @param int    $version 1-40.
	 * @return int
	 */
	public static function bits( string $text, int $version ): int {
		$segments = self::segments( $text, $version );
		if ( null === $segments ) {
			return PHP_INT_MAX;
		}

		$bits = 0;
		foreach ( $segments as $segment ) {
			$bits += 4 + self::LENGTH_BITS[ $segment['mode'] ][ self::group( $version ) ] + self::data_length( $segment['mode'], strlen( $segment['data'] ) );
		}

		return $bits;
	}

	/**
	 * Data bits a version holds at a level.
	 *
	 * @param int    $version 1-40.
	 * @param string $ecc     L, M, Q or H.
	 * @return int
	 */
	public static function data_bits( int $version, string $ecc ): int {
		$version = max( 1, min( self::MAX_VERSION, $version ) );

		return ( new EccLevel( self::LEVELS[ self::level_name( $ecc ) ] ) )->getMaxBitsForVersion( new Version( $version ) );
	}

	/**
	 * The optimal split of the text into runs for a version's length fields.
	 *
	 * A dynamic programme over the bytes, after Nayuki's
	 * `makeSegmentsOptimally()`: for every byte it keeps the cheapest way to
	 * end in each mode, where a switch costs a new header. Costs are kept in
	 * sixths of a bit so the 10/3 and 11/2 ratios stay exact.
	 *
	 * @param string $text    Text.
	 * @param int    $version 1-40.
	 * @return array<int, array{mode: string, data: string}>|null Null when a run overflows its length field.
	 */
	public static function segments( string $text, int $version ): ?array {
		$length = strlen( $text );
		if ( 0 === $length ) {
			return array();
		}

		$group = self::group( $version );
		$modes = array( 'numeric', 'alphanumeric', 'byte' );
		$head  = array();
		foreach ( $modes as $mode ) {
			$head[] = ( 4 + self::LENGTH_BITS[ $mode ][ $group ] ) * 6;
		}

		// $cost[ m ]: the cheapest encoding of the bytes so far that ends in
		// mode m. $from[ i ][ m ]: the mode byte i was written in, on that path.
		$cost = $head;
		$from = array();

		for ( $i = 0; $i < $length; $i++ ) {
			$direct = array( self::UNREACHABLE, self::UNREACHABLE, self::UNREACHABLE );
			foreach ( $modes as $m => $mode ) {
				if ( $cost[ $m ] < self::UNREACHABLE && self::holds( $mode, $text[ $i ] ) ) {
					$direct[ $m ] = $cost[ $m ] + self::CHAR_COST[ $mode ];
				}
			}

			// Ending in another mode means closing this run on a whole bit and
			// paying the next run's header. Switches are measured from the
			// direct costs only, so byte i is always labelled with a mode that
			// holds it.
			$cost = $direct;
			$via  = array( 0, 1, 2 );
			foreach ( array_keys( $modes ) as $to ) {
				foreach ( array_keys( $modes ) as $was ) {
					if ( $direct[ $was ] >= self::UNREACHABLE ) {
						continue;
					}
					$switched = (int) ( ceil( $direct[ $was ] / 6 ) * 6 ) + $head[ $to ];
					if ( $switched < $cost[ $to ] ) {
						$cost[ $to ] = $switched;
						$via[ $to ]  = $was;
					}
				}
			}
			$from[] = $via;
		}

		$best = 0;
		foreach ( array( 1, 2 ) as $m ) {
			if ( (int) ( ceil( $cost[ $m ] / 6 ) ) < (int) ( ceil( $cost[ $best ] / 6 ) ) ) {
				$best = $m;
			}
		}
		$per = array();
		for ( $i = $length - 1; $i >= 0; $i-- ) {
			$best      = $from[ $i ][ $best ];
			$per[ $i ] = $modes[ $best ];
		}

		$segments = array();
		$start    = 0;
		for ( $i = 1; $i <= $length; $i++ ) {
			if ( $i === $length || $per[ $i ] !== $per[ $start ] ) {
				$data = substr( $text, $start, $i - $start );
				if ( strlen( $data ) >= ( 1 << self::LENGTH_BITS[ $per[ $start ] ][ $group ] ) ) {
					return null;
				}
				$segments[] = array(
					'mode' => $per[ $start ],
					'data' => $data,
				);
				$start      = $i;
			}
		}

		return $segments;
	}

	/**
	 * Whether a mode can hold one byte of the text.
	 *
	 * @param string $mode numeric, alphanumeric or byte.
	 * @param string $char One byte.
	 * @return bool
	 */
	private static function holds( string $mode, string $char ): bool {
		if ( 'numeric' === $mode ) {
			return $char >= '0' && $char <= '9';
		}
		if ( 'alphanumeric' === $mode ) {
			return false !== strpos( self::ALPHANUMERIC, $char );
		}
		return true;
	}

	/**
	 * Data bits of a run, without its header.
	 *
	 * @param string $mode  numeric, alphanumeric or byte.
	 * @param int    $count Characters in the run.
	 * @return int
	 */
	private static function data_length( string $mode, int $count ): int {
		if ( 'numeric' === $mode ) {
			return intdiv( $count, 3 ) * 10 + array( 0, 4, 7 )[ $count % 3 ];
		}
		if ( 'alphanumeric' === $mode ) {
			return intdiv( $count, 2 ) * 11 + ( $count % 2 ) * 6;
		}
		return $count * 8;
	}

	/**
	 * Which length-field column a version reads: 0 for 1-9, 1 for 10-26, 2 for 27-40.
	 *
	 * @param int $version 1-40.
	 * @return int
	 */
	private static function group( int $version ): int {
		if ( $version <= 9 ) {
			return 0;
		}
		return $version <= 26 ? 1 : 2;
	}

	/**
	 * Normalise a level name.
	 *
	 * @param string $ecc Candidate.
	 * @return string L, M, Q or H.
	 */
	private static function level_name( string $ecc ): string {
		$ecc = strtoupper( $ecc );
		return isset( self::LEVELS[ $ecc ] ) ? $ecc : 'M';
	}
}
