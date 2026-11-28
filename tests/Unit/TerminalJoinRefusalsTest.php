<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Core\ActivityLog;
use FreeFormCertificate\Core\TerminalJoinRefusals;
use FreeFormCertificate\Frontend\CertificateTerminalReadingRepository;
use FreeFormCertificate\Tests\Support\ActivityLogBuffer;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * Refused on-site sign-ups and undone ones in the activity log (#2973): the
 * entry, the folding of repeats, and the terminal mark on a trashed or
 * restored submission.
 *
 * @covers \FreeFormCertificate\Core\TerminalJoinRefusals
 * @covers \FreeFormCertificate\Frontend\CertificateTerminalReadingRepository::log_context
 */
class TerminalJoinRefusalsTest extends TestCase {

	use MockeryPHPUnitIntegration;

	private const NOW = 1800000000;

	/** @var array<string, mixed> */
	private array $transients = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		ActivityLogBuffer::stub_functions();
		ActivityLogBuffer::reset();
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) => 'ffc_settings' === $key ? ActivityLogBuffer::ENABLED_SETTINGS : $default );
		Functions\when( 'get_transient' )->alias( fn( $key ) => $this->transients[ $key ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( $key, $value ) {
				$this->transients[ $key ] = $value;
				return true;
			}
		);
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * The refusals logged so far.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function refusals(): array {
		$rows = array_filter( ActivityLogBuffer::contexts(), static fn( array $row ): bool => TerminalJoinRefusals::ACTION === $row['action'] );
		return array_values( array_map( static fn( array $row ) => $row['context'], $rows ) );
	}

	public function test_a_refusal_writes_one_warning_with_its_reason_and_subject(): void {
		$this->assertTrue( TerminalJoinRefusals::record( 'ffc_join_stale', array( 'terminal_id' => 7 ), self::NOW ) );

		$this->assertSame(
			array(
				array(
					'reason'      => 'ffc_join_stale',
					'terminal_id' => 7,
				),
			),
			$this->refusals()
		);
		$this->assertSame( ActivityLog::LEVEL_WARNING, ActivityLogBuffer::contexts()[0]['level'] );
	}

	public function test_repeats_inside_the_window_fold_into_the_next_entry(): void {
		TerminalJoinRefusals::record( 'pass_expired', array( 'form_id' => 40 ), self::NOW );
		$this->assertFalse( TerminalJoinRefusals::record( 'pass_expired', array( 'form_id' => 40 ), self::NOW + 10 ) );
		$this->assertFalse( TerminalJoinRefusals::record( 'pass_expired', array( 'form_id' => 40 ), self::NOW + TerminalJoinRefusals::WINDOW - 1 ) );
		$this->assertCount( 1, $this->refusals() );

		$this->assertTrue( TerminalJoinRefusals::record( 'pass_expired', array( 'form_id' => 40 ), self::NOW + TerminalJoinRefusals::WINDOW ) );
		$this->assertSame(
			array(
				'reason'  => 'pass_expired',
				'form_id' => 40,
				'folded'  => 2,
			),
			$this->refusals()[1]
		);
	}

	public function test_another_reason_or_subject_is_not_folded(): void {
		TerminalJoinRefusals::record( 'ffc_join_stale', array( 'terminal_id' => 7 ), self::NOW );
		TerminalJoinRefusals::record( 'ffc_join_closed', array( 'terminal_id' => 7 ), self::NOW );
		TerminalJoinRefusals::record( 'ffc_join_stale', array( 'terminal_id' => 8 ), self::NOW );

		$this->assertCount( 3, $this->refusals() );
	}

	public function test_a_submission_a_terminal_issued_is_marked_on_its_log_context(): void {
		$backup          = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = new class() {
			public string $prefix = 'wp_';
			public function prepare( string $sql, ...$args ): string {
				return $sql . '|' . implode( ',', $args );
			}
			/** @return list<string> */
			public function get_col( string $sql ): array {
				return str_ends_with( $sql, ',12' ) ? array( '12' ) : array();
			}
		};
		try {
			$this->assertSame(
				array(
					'submission_id' => 12,
					'terminal'      => true,
				),
				CertificateTerminalReadingRepository::log_context( array( 'submission_id' => 12 ), 12 )
			);
			$this->assertSame( array( 'submission_id' => 13 ), CertificateTerminalReadingRepository::log_context( array( 'submission_id' => 13 ), 13 ) );
			$this->assertSame( 'not an array', CertificateTerminalReadingRepository::log_context( 'not an array', 12 ) );
		} finally {
			$GLOBALS['wpdb'] = $backup;
		}
	}
}
