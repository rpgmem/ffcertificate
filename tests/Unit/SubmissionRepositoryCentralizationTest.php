<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use FreeFormCertificate\Repositories\SubmissionRepository;

/**
 * Tests for the three SubmissionRepository methods added in the
 * issue #340 cleanup — `findMagicTokenById()`, `countByFormAndCpfHash()`,
 * and `clearQrCodeCache()`. Each centralizes a call site that used to
 * touch `wp_ffc_submissions` via raw wpdb.
 *
 * @covers \FreeFormCertificate\Repositories\SubmissionRepository
 * @covers \FreeFormCertificate\Repositories\SubmissionReader
 * @covers \FreeFormCertificate\Repositories\SubmissionWriter
 */
class SubmissionRepositoryCentralizationTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/** @var Mockery\MockInterface */
	private $wpdb;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		global $wpdb;
		$wpdb         = Mockery::mock( 'wpdb' )->makePartial();
		$wpdb->prefix = 'wp_';
		$this->wpdb   = $wpdb;

		Functions\when( 'wp_cache_get' )->justReturn( false );
		Functions\when( 'wp_cache_set' )->justReturn( true );
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'wp_cache_flush' )->justReturn( true );
		// clear_cache() with no key asks the backend first (#2241); without
		// group flushing it falls back to wp_cache_flush(), stubbed above.
		Functions\when( 'wp_cache_supports' )->justReturn( false );
		Functions\when( 'wp_cache_flush_group' )->justReturn( true );
		Functions\when( 'delete_transient' )->justReturn( true );

		$this->wpdb->shouldReceive( 'prepare' )
			->andReturnUsing( fn ( $sql ) => $sql )
			->byDefault();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	private function repo(): SubmissionRepository {
		return new SubmissionRepository();
	}

	// ------------------------------------------------------------------
	// findMagicTokenById()
	// ------------------------------------------------------------------

	public function test_find_magic_token_returns_string_when_present(): void {
		$this->wpdb->shouldReceive( 'get_var' )->once()->andReturn( 'tok-abc123' );

		$this->assertSame( 'tok-abc123', $this->repo()->findMagicTokenById( 5 ) );
	}

	public function test_find_magic_token_returns_null_when_row_missing(): void {
		$this->wpdb->shouldReceive( 'get_var' )->once()->andReturn( null );

		$this->assertNull( $this->repo()->findMagicTokenById( 5 ) );
	}

	public function test_find_magic_token_returns_null_when_token_empty_string(): void {
		$this->wpdb->shouldReceive( 'get_var' )->once()->andReturn( '' );

		$this->assertNull( $this->repo()->findMagicTokenById( 5 ) );
	}

	public function test_find_magic_token_short_circuits_on_non_positive_id(): void {
		$this->wpdb->shouldNotReceive( 'get_var' );

		$this->assertNull( $this->repo()->findMagicTokenById( 0 ) );
		$this->assertNull( $this->repo()->findMagicTokenById( -1 ) );
	}

	// ------------------------------------------------------------------
	// countByFormAndCpfHash()
	// ------------------------------------------------------------------

	public function test_count_by_form_and_cpf_hash_returns_int(): void {
		$this->wpdb->shouldReceive( 'get_var' )->once()->andReturn( '3' );

		$this->assertSame( 3, $this->repo()->countByFormAndCpfHash( 7, 'abc' ) );
	}

	public function test_count_by_form_and_cpf_hash_returns_zero_on_null(): void {
		$this->wpdb->shouldReceive( 'get_var' )->once()->andReturn( null );

		$this->assertSame( 0, $this->repo()->countByFormAndCpfHash( 7, 'abc' ) );
	}

	public function test_count_by_form_and_cpf_hash_short_circuits_on_invalid_inputs(): void {
		$this->wpdb->shouldNotReceive( 'get_var' );

		$this->assertSame( 0, $this->repo()->countByFormAndCpfHash( 0, 'abc' ) );
		$this->assertSame( 0, $this->repo()->countByFormAndCpfHash( 7, '' ) );
	}

	// ------------------------------------------------------------------
	// clearQrCodeCache()
	// ------------------------------------------------------------------

	public function test_clear_qr_code_cache_returns_affected_rows(): void {
		$this->wpdb->shouldReceive( 'query' )->once()->andReturn( 12 );

		$this->assertSame( 12, $this->repo()->clearQrCodeCache() );
	}

	public function test_clear_qr_code_cache_returns_zero_when_prepare_fails(): void {
		$this->wpdb->shouldReceive( 'prepare' )->andReturn( null );
		$this->wpdb->shouldNotReceive( 'query' );

		$this->assertSame( 0, $this->repo()->clearQrCodeCache() );
	}

	public function test_clear_qr_code_cache_returns_zero_when_wpdb_query_fails(): void {
		$this->wpdb->shouldReceive( 'query' )->once()->andReturn( false );

		$this->assertSame( 0, $this->repo()->clearQrCodeCache() );
	}

	// ------------------------------------------------------------------
	// sql_user_certificate_count_subquery() — issue #343 group C
	// ------------------------------------------------------------------

	public function test_sql_user_certificate_count_subquery_returns_self_contained_select(): void {
		$sql = $this->repo()->sql_user_certificate_count_subquery();

		$this->assertStringStartsWith( '(SELECT ', $sql );
		$this->assertStringEndsWith( ')', $sql );
		$this->assertStringContainsString( 'wp_ffc_submissions', $sql );
		$this->assertStringContainsString( 'GROUP BY user_id', $sql );
		$this->assertStringContainsString( "status != 'trash'", $sql );
	}

	// ------------------------------------------------------------------
	// Reads moved from the dashboard controllers and UserManager (#3047)
	// ------------------------------------------------------------------

	/**
	 * Record the SQL and arguments the next prepare() receives.
	 *
	 * @return \ArrayObject<int, mixed>
	 */
	private function capture_prepare(): \ArrayObject {
		$seen = new \ArrayObject();
		$this->wpdb->shouldReceive( 'prepare' )->once()->andReturnUsing(
			static function ( ...$args ) use ( $seen ) {
				foreach ( $args as $arg ) {
					$seen[] = $arg;
				}
				return 'Q';
			}
		);
		return $seen;
	}

	public function test_count_certificates_for_user_counts_rows_or_forms(): void {
		$seen = $this->capture_prepare();
		$this->wpdb->shouldReceive( 'get_var' )->once()->with( 'Q' )->andReturn( '4' );

		$this->assertSame( 4, $this->repo()->count_certificates_for_user( 9, true ) );
		$this->assertStringStartsWith( 'SELECT COUNT(DISTINCT form_id) FROM %i WHERE user_id = %d AND status NOT IN (', $seen[0] );
		$this->assertSame( array( 'wp_ffc_submissions', 9 ), array( $seen[1], $seen[2] ) );
		$this->assertSame( \FreeFormCertificate\Core\SubmissionStatus::NOT_A_CERTIFICATE, array_slice( $seen->getArrayCopy(), 3 ) );

		$seen = $this->capture_prepare();
		$this->wpdb->shouldReceive( 'get_var' )->once()->andReturn( null );
		$this->assertSame( 0, $this->repo()->count_certificates_for_user( 9, false ) );
		$this->assertStringStartsWith( 'SELECT COUNT(*) FROM %i', $seen[0] );
	}

	public function test_find_owned_asks_for_the_owner_in_the_query(): void {
		$seen = $this->capture_prepare();
		$this->wpdb->shouldReceive( 'get_row' )->once()->with( 'Q', ARRAY_A )->andReturn( array( 'id' => '5' ) );

		$this->assertSame( array( 'id' => '5' ), $this->repo()->find_owned( 5, 9 ) );
		$this->assertSame( array( 'SELECT * FROM %i WHERE id = %d AND user_id = %d', 'wp_ffc_submissions', 5, 9 ), $seen->getArrayCopy() );

		$this->capture_prepare();
		$this->wpdb->shouldReceive( 'get_row' )->once()->andReturn( null );
		$this->assertNull( $this->repo()->find_owned( 5, 10 ), 'Another person\'s certificate is not found.' );
	}

	public function test_certificates_for_user_joins_the_form_title_newest_first(): void {
		$this->wpdb->posts = 'wp_posts';
		$seen              = $this->capture_prepare();
		$rows              = array( array( 'id' => '5', 'form_title' => 'Course' ) );
		$this->wpdb->shouldReceive( 'get_results' )->once()->with( 'Q', ARRAY_A )->andReturn( $rows );

		$this->assertSame( $rows, $this->repo()->certificates_for_user( 9 ) );
		$this->assertStringContainsString( 'LEFT JOIN %i p ON s.form_id = p.ID', $seen[0] );
		$this->assertStringEndsWith( 'ORDER BY s.submission_date DESC', $seen[0] );
		$this->assertSame( array( 'wp_ffc_submissions', 'wp_posts', 9 ), array( $seen[1], $seen[2], $seen[3] ) );

		$this->capture_prepare();
		$this->wpdb->shouldReceive( 'get_results' )->once()->andReturn( null );
		$this->assertSame( array(), $this->repo()->certificates_for_user( 9 ) );
	}

	public function test_data_payloads_for_user_reads_only_rows_that_carry_one(): void {
		$seen = $this->capture_prepare();
		$this->wpdb->shouldReceive( 'get_col' )->once()->with( 'Q' )->andReturn( array( '{"name":"Ana"}' ) );

		$this->assertSame( array( '{"name":"Ana"}' ), $this->repo()->data_payloads_for_user( 9 ) );
		$this->assertStringContainsString( "AND data != ''", $seen[0] );
		$this->assertSame( array( 'wp_ffc_submissions', 9 ), array( $seen[1], $seen[2] ) );
	}

	public function test_find_user_id_by_hash_reads_the_named_column_only(): void {
		$seen = $this->capture_prepare();
		$this->wpdb->shouldReceive( 'get_var' )->once()->with( 'Q' )->andReturn( '12' );

		$this->assertSame( 12, $this->repo()->find_user_id_by_hash( 'rf_hash', 'h' ) );
		$this->assertSame( array( 'SELECT user_id FROM %i WHERE rf_hash = %s AND user_id IS NOT NULL LIMIT 1', 'wp_ffc_submissions', 'h' ), $seen->getArrayCopy() );

		$this->capture_prepare();
		$this->wpdb->shouldReceive( 'get_var' )->once()->andReturn( null );
		$this->assertNull( $this->repo()->find_user_id_by_hash( 'cpf_hash', 'h' ) );
	}

	public function test_find_user_id_by_hash_refuses_any_other_column(): void {
		$this->wpdb->shouldNotReceive( 'get_var' );

		$this->assertNull( $this->repo()->find_user_id_by_hash( 'email_hash', 'h' ) );
	}

	public function test_count_live_grouped_by_form_leaves_the_trash_out(): void {
		$seen = $this->capture_prepare();
		$this->wpdb->shouldReceive( 'get_results' )->once()->with( 'Q', ARRAY_A )->andReturn(
			array( array( 'form_id' => '3', 'cnt' => '5' ), array( 'form_id' => '8', 'cnt' => '1' ) )
		);

		$this->assertSame( array( 3 => 5, 8 => 1 ), $this->repo()->count_live_grouped_by_form() );
		$this->assertSame( "SELECT form_id, COUNT(*) AS cnt FROM %i WHERE status != 'trash' GROUP BY form_id", $seen[0] );
	}

	// ------------------------------------------------------------------
	// QR cache, moved from the QR generator (#3049)
	// ------------------------------------------------------------------

	public function test_find_qr_cache_answers_null_for_an_empty_column(): void {
		$seen = $this->capture_prepare();
		$this->wpdb->shouldReceive( 'get_var' )->once()->with( 'Q' )->andReturn( 'iVBOR' );
		$this->assertSame( 'iVBOR', $this->repo()->find_qr_cache( 5 ) );
		$this->assertSame( array( 'SELECT qr_code_cache FROM %i WHERE id = %d', 'wp_ffc_submissions', 5 ), $seen->getArrayCopy() );

		$this->capture_prepare();
		$this->wpdb->shouldReceive( 'get_var' )->once()->andReturn( '' );
		$this->assertNull( $this->repo()->find_qr_cache( 5 ) );
	}

	public function test_count_qr_cache_counts_every_row_and_the_cached_ones(): void {
		$this->wpdb->shouldReceive( 'prepare' )->twice()->andReturn( 'TOTAL', 'CACHED' );
		$this->wpdb->shouldReceive( 'get_var' )->with( 'TOTAL' )->once()->andReturn( '12' );
		$this->wpdb->shouldReceive( 'get_var' )->with( 'CACHED' )->once()->andReturn( '4' );

		$this->assertSame( array( 'total' => 12, 'cached' => 4 ), $this->repo()->count_qr_cache() );
	}

	public function test_set_qr_cache_writes_or_clears_the_column(): void {
		$this->wpdb->shouldReceive( 'update' )->once()->with( 'wp_ffc_submissions', array( 'qr_code_cache' => 'iVBOR' ), array( 'id' => 5 ), array( '%s' ), array( '%d' ) )->andReturn( 1 );
		$this->assertTrue( $this->repo()->set_qr_cache( 5, 'iVBOR' ) );

		$this->wpdb->shouldReceive( 'update' )->once()->with( 'wp_ffc_submissions', array( 'qr_code_cache' => null ), array( 'id' => 5 ), array( '%s' ), array( '%d' ) )->andReturn( false );
		$this->assertFalse( $this->repo()->set_qr_cache( 5, null ), 'A refused write says so.' );
	}
}
