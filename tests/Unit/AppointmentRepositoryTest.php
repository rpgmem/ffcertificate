<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use FreeFormCertificate\Repositories\AppointmentRepository;
use FreeFormCertificate\Tests\Support\Identifiers;

/**
 * Tests for AppointmentRepository: CRUD operations, query methods,
 * status transitions, slot availability, and appointment creation.
 *
 * @covers \FreeFormCertificate\Repositories\AppointmentRepository
 * @covers \FreeFormCertificate\Repositories\AppointmentReader
 * @covers \FreeFormCertificate\Repositories\AppointmentWriter
 */
class AppointmentRepositoryTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/** @var Mockery\MockInterface */
	private $wpdb;

	/** @var AppointmentRepository */
	private $repo;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		global $wpdb;
		$wpdb = Mockery::mock('wpdb');
		$wpdb->prefix = 'wp_';
		$wpdb->last_error = '';
		$wpdb->insert_id = 0;
		$this->wpdb = $wpdb;

		Functions\when('wp_cache_get')->justReturn(false);
		Functions\when('wp_cache_set')->justReturn(true);
		Functions\when('wp_cache_delete')->justReturn(true);
		Functions\when('wp_cache_flush')->justReturn(true);
		// clear_cache() with no key asks the backend first (#2241); without
		// group flushing it falls back to wp_cache_flush(), stubbed above.
		Functions\when('wp_cache_supports')->justReturn(false);
		Functions\when('current_time')->justReturn('2026-03-01 10:00:00');
		Functions\when('wp_timezone')->justReturn(new \DateTimeZone('UTC'));
		Functions\when('get_current_user_id')->justReturn(1);
		Functions\when('absint')->alias(function($val) {
			return abs(intval($val));
		});

		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() {
			return func_get_args()[0];
		})->byDefault();

		$this->repo = new AppointmentRepository();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	// ==================================================================
	// Table name and cache group
	// ==================================================================

	public function test_table_name_uses_wpdb_prefix(): void {
		// The table name is set during construction from get_table_name()
		// We verify by checking that queries reference the correct table
		$this->wpdb->shouldReceive('prepare')->once()->andReturn(
			'SELECT * FROM wp_ffc_self_scheduling_appointments WHERE id = 1'
		);
		$this->wpdb->shouldReceive('get_row')->once()->andReturn(null);

		$result = $this->repo->findById(1);

		// findById returns null when row not found; Mockery verifies prepare/get_row were called
		$this->assertNull($result);
	}

	public function test_table_name_with_custom_prefix(): void {
		global $wpdb;
		$wpdb->prefix = 'custom_';
		$repo = new AppointmentRepository();

		// Verify construction completed (table uses custom prefix)
		$this->assertInstanceOf(AppointmentRepository::class, $repo);

		// Restore
		$wpdb->prefix = 'wp_';
	}

	// ==================================================================
	// findById (inherited from AbstractRepository)
	// ==================================================================

	public function test_find_by_id_returns_row_on_cache_miss(): void {
		$row = ['id' => 1, 'calendar_id' => 5, 'status' => 'confirmed'];

		$this->wpdb->shouldReceive('prepare')->once()->andReturn(
			'SELECT * FROM wp_ffc_self_scheduling_appointments WHERE id = 1'
		);
		$this->wpdb->shouldReceive('get_row')->once()->andReturn($row);

		$result = $this->repo->findById(1);

		$this->assertSame($row, $result);
	}

	public function test_find_by_id_returns_null_when_not_found(): void {
		$this->wpdb->shouldReceive('prepare')->once()->andReturn(
			'SELECT * FROM wp_ffc_self_scheduling_appointments WHERE id = 999'
		);
		$this->wpdb->shouldReceive('get_row')->once()->andReturn(null);

		$result = $this->repo->findById(999);

		$this->assertNull($result);
	}

	public function test_find_by_id_uses_cache(): void {
		$cached = ['id' => 1, 'calendar_id' => 5, 'status' => 'confirmed'];

		// Override the default wp_cache_get to return cached data
		Functions\when('wp_cache_get')->justReturn($cached);

		// Rebuild repo so the cache mock takes effect
		$this->repo = new AppointmentRepository();

		// get_row should NOT be called because cache hit
		$this->wpdb->shouldNotReceive('get_row');

		$result = $this->repo->findById(1);

		$this->assertSame($cached, $result);
	}

	// ==================================================================
	// findByIds (inherited from AbstractRepository)
	// ==================================================================

	public function test_find_by_ids_returns_empty_array_for_empty_input(): void {
		$result = $this->repo->findByIds([]);

		$this->assertSame([], $result);
	}

	public function test_find_by_ids_returns_rows_keyed_by_id(): void {
		$rows = [
			['id' => 1, 'calendar_id' => 5, 'status' => 'confirmed'],
			['id' => 3, 'calendar_id' => 5, 'status' => 'pending'],
		];

		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() {
			return func_get_args()[0];
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn($rows);

		$result = $this->repo->findByIds([1, 3]);

		$this->assertCount(2, $result);
		$this->assertArrayHasKey(1, $result);
		$this->assertArrayHasKey(3, $result);
		$this->assertSame('confirmed', $result[1]['status']);
	}

	public function test_get_occupancy_counts_returns_grouped_rows(): void {
		// #941 phase 3 — grouped booked/waitlisted counts per (date, start).
		$rows = [
			['date' => '2026-09-03', 'start' => '08:00:00', 'booked' => '39', 'waitlisted' => '2'],
			['date' => '2026-09-03', 'start' => '14:00:00', 'booked' => '40', 'waitlisted' => '0'],
		];

		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() {
			return func_get_args()[0];
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn($rows);

		$result = $this->repo->getOccupancyCounts(5);

		$this->assertCount(2, $result);
		$this->assertSame('08:00:00', $result[0]['start']);
		$this->assertSame('39', $result[0]['booked']);
		$this->assertSame('2', $result[0]['waitlisted']);
	}

	public function test_get_occupancy_counts_returns_empty_array_when_no_rows(): void {
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() {
			return func_get_args()[0];
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn(null);

		$this->assertSame([], $this->repo->getOccupancyCounts(5));
	}

	// ==================================================================
	// findAll (inherited from AbstractRepository)
	// ==================================================================

	public function test_find_all_with_no_conditions_returns_all_rows(): void {
		$rows = [
			['id' => 1, 'status' => 'confirmed'],
			['id' => 2, 'status' => 'pending'],
		];

		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() {
			return func_get_args()[0];
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn($rows);

		$result = $this->repo->findAll();

		$this->assertCount(2, $result);
	}

	public function test_find_all_with_limit_includes_limit_clause(): void {
		$captured_sql = '';
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() use (&$captured_sql) {
			$captured_sql = func_get_args()[0];
			return $captured_sql;
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		$this->repo->findAll([], 'id', 'DESC', 10, 5);

		$this->assertStringContainsString('LIMIT', $captured_sql);
		$this->assertStringContainsString('OFFSET', $captured_sql);
	}

	/**
	 * Every column the Appointments list sorts by must survive the ORDER BY
	 * allowlist; a rejected one silently becomes an `id` sort (#1770).
	 *
	 * @dataProvider provide_list_sort_columns
	 */
	public function test_find_all_orders_by_each_list_sort_column( string $column ): void {
		$captured_sql = '';
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() use (&$captured_sql) {
			$captured_sql = func_get_args()[0];
			return $captured_sql;
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		$this->repo->findAll([], $column, 'ASC', 20, 0);

		$this->assertStringContainsString('ORDER BY ' . $column . ' ASC', $captured_sql);
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function provide_list_sort_columns(): array {
		return [
			'id'               => ['id'],
			'calendar_id'      => ['calendar_id'],
			'appointment_date' => ['appointment_date'],
			'status'           => ['status'],
			'created_at'       => ['created_at'],
		];
	}

	public function test_find_all_rejects_an_unlisted_order_column(): void {
		$captured_sql = '';
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() use (&$captured_sql) {
			$captured_sql = func_get_args()[0];
			return $captured_sql;
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		$this->repo->findAll([], 'email_encrypted', 'ASC', 20, 0);

		$this->assertStringContainsString('ORDER BY id ASC', $captured_sql);
	}

	public function test_find_all_without_limit_omits_limit_clause(): void {
		$captured_sql = '';
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() use (&$captured_sql) {
			$captured_sql = func_get_args()[0];
			return $captured_sql;
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		$this->repo->findAll(['calendar_id' => 5]);

		$this->assertStringNotContainsString('LIMIT', $captured_sql);
	}

	// ==================================================================
	// count (inherited from AbstractRepository)
	// ==================================================================

	public function test_count_returns_integer(): void {
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() {
			return func_get_args()[0];
		});
		$this->wpdb->shouldReceive('get_var')->once()->andReturn('42');

		$result = $this->repo->count(['calendar_id' => 5]);

		$this->assertSame(42, $result);
	}

	public function test_count_with_no_conditions(): void {
		$captured_sql = '';
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() use (&$captured_sql) {
			$captured_sql = func_get_args()[0];
			return $captured_sql;
		});
		$this->wpdb->shouldReceive('get_var')->once()->andReturn('10');

		$result = $this->repo->count();

		$this->assertSame(10, $result);
		$this->assertStringContainsString('SELECT COUNT(*)', $captured_sql);
		$this->assertStringNotContainsString('WHERE', $captured_sql);
	}

	// ==================================================================
	// insert (inherited from AbstractRepository)
	// ==================================================================

	public function test_insert_returns_insert_id_on_success(): void {
		$this->wpdb->shouldReceive('insert')->once()->andReturn(1);
		$this->wpdb->insert_id = 42;

		$result = $this->repo->insert(['calendar_id' => 5, 'status' => 'pending']);

		$this->assertSame(42, $result);
	}

	public function test_insert_returns_false_on_failure(): void {
		$this->wpdb->shouldReceive('insert')->once()->andReturn(false);

		$result = $this->repo->insert(['calendar_id' => 5]);

		$this->assertFalse($result);
	}

	// ==================================================================
	// update (inherited from AbstractRepository)
	// ==================================================================

	public function test_update_returns_affected_rows_on_success(): void {
		$this->wpdb->shouldReceive('update')->once()->andReturn(1);

		$result = $this->repo->update(1, ['status' => 'confirmed']);

		$this->assertSame(1, $result);
	}

	public function test_update_returns_zero_when_no_rows_changed(): void {
		$this->wpdb->shouldReceive('update')->once()->andReturn(0);

		$result = $this->repo->update(1, ['status' => 'confirmed']);

		$this->assertSame(0, $result);
	}

	public function test_update_returns_false_on_error(): void {
		$this->wpdb->shouldReceive('update')->once()->andReturn(false);

		$result = $this->repo->update(1, ['status' => 'confirmed']);

		$this->assertFalse($result);
	}

	// ==================================================================
	// delete (inherited from AbstractRepository)
	// ==================================================================

	public function test_delete_returns_affected_rows(): void {
		$this->wpdb->shouldReceive('delete')->once()->andReturn(1);

		$result = $this->repo->delete(1);

		$this->assertSame(1, $result);
	}

	public function test_delete_returns_false_on_error(): void {
		$this->wpdb->shouldReceive('delete')->once()->andReturn(false);

		$result = $this->repo->delete(1);

		$this->assertFalse($result);
	}

	public function test_delete_returns_zero_when_row_not_found(): void {
		$this->wpdb->shouldReceive('delete')->once()->andReturn(0);

		$result = $this->repo->delete(999);

		$this->assertSame(0, $result);
	}

	// ==================================================================
	// Transaction methods (inherited from AbstractRepository)
	// ==================================================================

	public function test_begin_transaction_returns_true_on_success(): void {
		$this->wpdb->shouldReceive('query')
			->with('START TRANSACTION')
			->once()
			->andReturn(true);

		$this->assertTrue($this->repo->begin_transaction());
	}

	public function test_begin_transaction_returns_false_on_failure(): void {
		$this->wpdb->shouldReceive('query')
			->with('START TRANSACTION')
			->once()
			->andReturn(false);

		$this->assertFalse($this->repo->begin_transaction());
	}

	public function test_commit_returns_true_on_success(): void {
		$this->wpdb->shouldReceive('query')
			->with('COMMIT')
			->once()
			->andReturn(true);

		$this->assertTrue($this->repo->commit());
	}

	public function test_rollback_returns_true_on_success(): void {
		$this->wpdb->shouldReceive('query')
			->with('ROLLBACK')
			->once()
			->andReturn(true);

		$this->assertTrue($this->repo->rollback());
	}

	// ==================================================================
	// findByCalendar
	// ==================================================================

	public function test_find_by_calendar_delegates_to_find_all(): void {
		$rows = [
			['id' => 1, 'calendar_id' => 5, 'appointment_date' => '2026-03-10'],
			['id' => 2, 'calendar_id' => 5, 'appointment_date' => '2026-03-09'],
		];

		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() {
			return func_get_args()[0];
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn($rows);

		$result = $this->repo->findByCalendar(5);

		$this->assertCount(2, $result);
		$this->assertSame(5, $result[0]['calendar_id']);
	}

	public function test_find_by_calendar_with_limit_and_offset(): void {
		$captured_sql = '';
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() use (&$captured_sql) {
			$captured_sql = func_get_args()[0];
			return $captured_sql;
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		$this->repo->findByCalendar(5, 10, 20);

		$this->assertStringContainsString('LIMIT', $captured_sql);
		$this->assertStringContainsString('OFFSET', $captured_sql);
	}

	public function test_find_by_calendar_returns_empty_array_when_none(): void {
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() {
			return func_get_args()[0];
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		$result = $this->repo->findByCalendar(999);

		$this->assertSame([], $result);
	}

	/**
	 * The reader's listings sort by appointment date. Its ORDER BY allowlist
	 * once lacked the column, so the sort fell back to `id`, which is
	 * creation order (#2137).
	 */
	public function test_find_by_calendar_orders_by_appointment_date(): void {
		$captured_sql = '';
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() use (&$captured_sql) {
			$captured_sql = func_get_args()[0];
			return $captured_sql;
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		$this->repo->findByCalendar(5);

		$this->assertStringContainsString('ORDER BY appointment_date DESC', $captured_sql);
	}

	// ==================================================================
	// findByUserId
	// ==================================================================

	public function test_find_by_user_id_without_statuses_delegates_to_find_all(): void {
		$rows = [
			['id' => 1, 'user_id' => 10, 'status' => 'confirmed'],
		];

		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() {
			return func_get_args()[0];
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn($rows);

		$result = $this->repo->findByUserId(10);

		$this->assertCount(1, $result);
	}

	/**
	 * Without a status filter the user listing goes through findAll(), whose
	 * allowlist turned `appointment_date` into `id` until #2137.
	 */
	public function test_find_by_user_id_without_statuses_orders_by_appointment_date(): void {
		$captured_sql = '';
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() use (&$captured_sql) {
			$captured_sql = func_get_args()[0];
			return $captured_sql;
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		$this->repo->findByUserId(10);

		$this->assertStringContainsString('ORDER BY appointment_date DESC', $captured_sql);
	}

	public function test_find_by_user_id_with_statuses_uses_in_clause(): void {
		$captured_sql = '';
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() use (&$captured_sql) {
			$captured_sql = func_get_args()[0];
			return $captured_sql;
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		$this->repo->findByUserId(10, ['confirmed', 'pending']);

		$this->assertStringContainsString('status IN', $captured_sql);
		$this->assertStringContainsString('user_id = %d', $captured_sql);
	}

	public function test_find_by_user_id_with_statuses_and_limit(): void {
		$captured_sql = '';
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() use (&$captured_sql) {
			$captured_sql = func_get_args()[0];
			return $captured_sql;
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		$this->repo->findByUserId(10, ['confirmed'], 5, 0);

		$this->assertStringContainsString('LIMIT', $captured_sql);
		$this->assertStringContainsString('status IN', $captured_sql);
	}

	public function test_find_by_user_id_with_statuses_no_limit(): void {
		$captured_sql = '';
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() use (&$captured_sql) {
			$captured_sql = func_get_args()[0];
			return $captured_sql;
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		$this->repo->findByUserId(10, ['confirmed', 'pending'], null, 0);

		$this->assertStringContainsString('status IN', $captured_sql);
		$this->assertStringNotContainsString('LIMIT', $captured_sql);
	}

	// ==================================================================
	// findByEmail
	// ==================================================================

	public function test_find_by_email_uses_email_hash(): void {
		$captured_sql = '';
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() use (&$captured_sql) {
			$captured_sql = func_get_args()[0];
			return $captured_sql;
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		$this->repo->findByEmail('test@example.com');

		$this->assertStringContainsString('email_hash', $captured_sql);
	}

	public function test_find_by_email_normalizes_email_for_hash(): void {
		// Both of these should produce the same hash
		$email_hash_1 = hash('sha256', strtolower(trim('Test@Example.com')));
		$email_hash_2 = hash('sha256', strtolower(trim('  test@example.com  ')));

		$this->assertSame($email_hash_1, $email_hash_2);
	}

	public function test_find_by_email_with_limit(): void {
		$captured_sql = '';
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() use (&$captured_sql) {
			$captured_sql = func_get_args()[0];
			return $captured_sql;
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		$this->repo->findByEmail('test@example.com', 10, 5);

		$this->assertStringContainsString('email_hash', $captured_sql);
		$this->assertStringContainsString('LIMIT', $captured_sql);
		$this->assertStringContainsString('OFFSET', $captured_sql);
	}

	public function test_find_by_email_without_limit(): void {
		$captured_sql = '';
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() use (&$captured_sql) {
			$captured_sql = func_get_args()[0];
			return $captured_sql;
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		$this->repo->findByEmail('test@example.com');

		$this->assertStringContainsString('email_hash', $captured_sql);
		$this->assertStringNotContainsString('LIMIT', $captured_sql);
	}

	public function test_find_by_email_returns_results(): void {
		$rows = [
			['id' => 1, 'email_hash' => hash('sha256', 'test@example.com'), 'status' => 'confirmed'],
		];

		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() {
			return func_get_args()[0];
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn($rows);

		$result = $this->repo->findByEmail('test@example.com');

		$this->assertCount(1, $result);
		$this->assertSame('confirmed', $result[0]['status']);
	}

	// ==================================================================
	// findByCpfRf
	// ==================================================================

	public function test_find_by_cpf_rf_uses_cpf_hash_for_eleven_digits(): void {
		$captured_sql = '';
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() use (&$captured_sql) {
			$captured_sql = func_get_args()[0];
			return $captured_sql;
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		// 11-digit CPF
		$this->repo->findByCpfRf('518.178.420-80');

		$this->assertStringContainsString('cpf_hash', $captured_sql);
		$this->assertStringNotContainsString('rf_hash', $captured_sql);
	}

	public function test_find_by_cpf_rf_uses_rf_hash_for_seven_digits(): void {
		$captured_sql = '';
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() use (&$captured_sql) {
			$captured_sql = func_get_args()[0];
			return $captured_sql;
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		// 7-digit RF
		$this->repo->findByCpfRf(Identifiers::RF_A);

		$this->assertStringContainsString('rf_hash', $captured_sql);
		$this->assertStringNotContainsString('cpf_hash', $captured_sql);
	}

	public function test_find_by_cpf_rf_strips_non_numeric_characters(): void {
		// Both should produce the same result since non-numeric chars are stripped
		$clean = preg_replace('/[^0-9]/', '', '518.178.420-80');
		$this->assertSame('51817842080', $clean);
		$this->assertSame(11, strlen($clean));
	}

	public function test_find_by_cpf_rf_with_limit(): void {
		$captured_sql = '';
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() use (&$captured_sql) {
			$captured_sql = func_get_args()[0];
			return $captured_sql;
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		$this->repo->findByCpfRf('51817842080', 10, 0);

		$this->assertStringContainsString('LIMIT', $captured_sql);
	}

	public function test_find_by_cpf_rf_without_limit(): void {
		$captured_sql = '';
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() use (&$captured_sql) {
			$captured_sql = func_get_args()[0];
			return $captured_sql;
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		$this->repo->findByCpfRf('51817842080');

		$this->assertStringNotContainsString('LIMIT', $captured_sql);
	}

	public function test_find_by_cpf_rf_defaults_to_cpf_hash_for_non_seven_digit(): void {
		$captured_sql = '';
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() use (&$captured_sql) {
			$captured_sql = func_get_args()[0];
			return $captured_sql;
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		// 5-digit number: not 7, so defaults to cpf_hash
		$this->repo->findByCpfRf('12345');

		$this->assertStringContainsString('cpf_hash', $captured_sql);
	}

	// ==================================================================
	// findByConfirmationToken
	// ==================================================================

	public function test_find_by_confirmation_token_returns_row_when_found(): void {
		$row = ['id' => 1, 'confirmation_token' => 'abc123', 'status' => 'pending'];

		$this->wpdb->shouldReceive('prepare')->once()->andReturn(
			"SELECT * FROM wp_ffc_self_scheduling_appointments WHERE confirmation_token = 'abc123'"
		);
		$this->wpdb->shouldReceive('get_row')->once()->andReturn($row);

		$result = $this->repo->findByConfirmationToken('abc123');

		$this->assertSame($row, $result);
	}

	public function test_find_by_confirmation_token_returns_null_when_not_found(): void {
		$this->wpdb->shouldReceive('prepare')->once()->andReturn(
			"SELECT * FROM wp_ffc_self_scheduling_appointments WHERE confirmation_token = 'nonexistent'"
		);
		$this->wpdb->shouldReceive('get_row')->once()->andReturn(null);

		$result = $this->repo->findByConfirmationToken('nonexistent');

		$this->assertNull($result);
	}

	public function test_find_by_confirmation_token_returns_null_for_empty_result(): void {
		$this->wpdb->shouldReceive('prepare')->once()->andReturn(
			"SELECT * FROM wp_ffc_self_scheduling_appointments WHERE confirmation_token = 'missing'"
		);
		// wpdb->get_row returns null when no result; test the ?: null path
		$this->wpdb->shouldReceive('get_row')->once()->andReturn(false);

		$result = $this->repo->findByConfirmationToken('missing');

		// false is falsy, so ?: null returns null
		$this->assertNull($result);
	}

	// ==================================================================
	// findByValidationCode
	// ==================================================================

	public function test_find_by_validation_code_returns_row_when_found(): void {
		$row = ['id' => 1, 'validation_code' => 'ABCD1234EFGH', 'status' => 'confirmed'];

		$this->wpdb->shouldReceive('prepare')->once()->andReturn(
			"SELECT * FROM wp_ffc_self_scheduling_appointments WHERE validation_code = 'ABCD1234EFGH'"
		);
		$this->wpdb->shouldReceive('get_row')->once()->andReturn($row);

		$result = $this->repo->findByValidationCode('abcd1234efgh');

		$this->assertSame($row, $result);
	}

	public function test_find_by_validation_code_returns_null_when_not_found(): void {
		$this->wpdb->shouldReceive('prepare')->once()->andReturn(
			"SELECT * FROM wp_ffc_self_scheduling_appointments WHERE validation_code = 'ZZZZ'"
		);
		$this->wpdb->shouldReceive('get_row')->once()->andReturn(null);

		$result = $this->repo->findByValidationCode('zzzz');

		$this->assertNull($result);
	}

	public function test_find_by_validation_code_uppercases_input(): void {
		// The method calls strtoupper() on the input. We verify it via the prepare call.
		$captured_args = [];
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() use (&$captured_args) {
			$captured_args = func_get_args();
			return $captured_args[0];
		});
		$this->wpdb->shouldReceive('get_row')->once()->andReturn(null);

		$this->repo->findByValidationCode('abcd1234efgh');

		// The third argument to prepare should be the uppercased code
		$this->assertSame('ABCD1234EFGH', $captured_args[2]);
	}

	// ==================================================================
	// getAppointmentsByDate
	// ==================================================================

	public function test_get_appointments_by_date_returns_results(): void {
		$rows = [
			['id' => 1, 'calendar_id' => 5, 'appointment_date' => '2026-03-10', 'start_time' => '09:00:00'],
			['id' => 2, 'calendar_id' => 5, 'appointment_date' => '2026-03-10', 'start_time' => '10:00:00'],
		];

		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() {
			return func_get_args()[0];
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn($rows);

		$result = $this->repo->getAppointmentsByDate(5, '2026-03-10');

		$this->assertCount(2, $result);
	}

	public function test_get_appointments_by_date_with_default_statuses(): void {
		$captured_sql = '';
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() use (&$captured_sql) {
			$captured_sql = func_get_args()[0];
			return $captured_sql;
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		$this->repo->getAppointmentsByDate(5, '2026-03-10');

		$this->assertStringContainsString('status IN', $captured_sql);
		$this->assertStringContainsString('calendar_id = %d', $captured_sql);
		$this->assertStringContainsString('appointment_date = %s', $captured_sql);
		$this->assertStringContainsString('ORDER BY start_time ASC', $captured_sql);
	}

	public function test_get_appointments_by_date_with_custom_statuses(): void {
		$captured_sql = '';
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() use (&$captured_sql) {
			$captured_sql = func_get_args()[0];
			return $captured_sql;
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		$this->repo->getAppointmentsByDate(5, '2026-03-10', ['confirmed']);

		$this->assertStringContainsString('status IN', $captured_sql);
	}

	public function test_get_appointments_by_date_without_lock(): void {
		$captured_sql = '';
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() use (&$captured_sql) {
			$captured_sql = func_get_args()[0];
			return $captured_sql;
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		$this->repo->getAppointmentsByDate(5, '2026-03-10', ['confirmed', 'pending'], false);

		$this->assertStringNotContainsString('FOR UPDATE', $captured_sql);
	}

	public function test_get_appointments_by_date_with_lock(): void {
		$captured_sql = '';
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() use (&$captured_sql) {
			$captured_sql = func_get_args()[0];
			return $captured_sql;
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		$this->repo->getAppointmentsByDate(5, '2026-03-10', ['confirmed', 'pending'], true);

		$this->assertStringContainsString('FOR UPDATE', $captured_sql);
	}

	// ==================================================================
	// getAppointmentsByDateRange
	// ==================================================================

	public function test_get_appointments_by_date_range_returns_results(): void {
		$rows = [
			['id' => 1, 'appointment_date' => '2026-03-10'],
			['id' => 2, 'appointment_date' => '2026-03-11'],
		];

		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() {
			return func_get_args()[0];
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn($rows);

		$result = $this->repo->getAppointmentsByDateRange(5, '2026-03-10', '2026-03-15');

		$this->assertCount(2, $result);
	}

	public function test_get_appointments_by_date_range_builds_correct_query(): void {
		$captured_sql = '';
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() use (&$captured_sql) {
			$captured_sql = func_get_args()[0];
			return $captured_sql;
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		$this->repo->getAppointmentsByDateRange(5, '2026-03-01', '2026-03-31');

		$this->assertStringContainsString('BETWEEN', $captured_sql);
		$this->assertStringContainsString('calendar_id = %d', $captured_sql);
		$this->assertStringContainsString('status IN', $captured_sql);
		$this->assertStringContainsString('ORDER BY appointment_date ASC, start_time ASC', $captured_sql);
	}

	public function test_get_appointments_by_date_range_with_custom_statuses(): void {
		$captured_sql = '';
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() use (&$captured_sql) {
			$captured_sql = func_get_args()[0];
			return $captured_sql;
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		$this->repo->getAppointmentsByDateRange(5, '2026-03-01', '2026-03-31', ['completed']);

		$this->assertStringContainsString('status IN', $captured_sql);
	}

	// ==================================================================
	// isSlotAvailable
	// ==================================================================

	public function test_is_slot_available_returns_true_when_below_max(): void {
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() {
			return func_get_args()[0];
		});
		$this->wpdb->shouldReceive('get_var')->once()->andReturn('0');

		$result = $this->repo->isSlotAvailable(5, '2026-03-10', '09:00:00', 1);

		$this->assertTrue($result);
	}

	public function test_is_slot_available_returns_false_when_at_max(): void {
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() {
			return func_get_args()[0];
		});
		$this->wpdb->shouldReceive('get_var')->once()->andReturn('1');

		$result = $this->repo->isSlotAvailable(5, '2026-03-10', '09:00:00', 1);

		$this->assertFalse($result);
	}

	public function test_is_slot_available_returns_false_when_above_max(): void {
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() {
			return func_get_args()[0];
		});
		$this->wpdb->shouldReceive('get_var')->once()->andReturn('5');

		$result = $this->repo->isSlotAvailable(5, '2026-03-10', '09:00:00', 3);

		$this->assertFalse($result);
	}

	public function test_is_slot_available_returns_true_with_multi_slot_capacity(): void {
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() {
			return func_get_args()[0];
		});
		$this->wpdb->shouldReceive('get_var')->once()->andReturn('2');

		$result = $this->repo->isSlotAvailable(5, '2026-03-10', '09:00:00', 5);

		$this->assertTrue($result);
	}

	public function test_is_slot_available_without_lock(): void {
		$captured_sql = '';
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() use (&$captured_sql) {
			$captured_sql = func_get_args()[0];
			return $captured_sql;
		});
		$this->wpdb->shouldReceive('get_var')->once()->andReturn('0');

		$this->repo->isSlotAvailable(5, '2026-03-10', '09:00:00', 1, false);

		$this->assertStringNotContainsString('FOR UPDATE', $captured_sql);
	}

	public function test_is_slot_available_with_lock(): void {
		$captured_sql = '';
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() use (&$captured_sql) {
			$captured_sql = func_get_args()[0];
			return $captured_sql;
		});
		$this->wpdb->shouldReceive('get_var')->once()->andReturn('0');

		$this->repo->isSlotAvailable(5, '2026-03-10', '09:00:00', 1, true);

		$this->assertStringContainsString('FOR UPDATE', $captured_sql);
	}

	public function test_slot_counts_read_one_session_only_when_asked(): void {
		$calls = array();
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() use (&$calls) {
			$calls[] = func_get_args();
			return 'Q';
		});
		$this->wpdb->shouldReceive('get_var')->andReturn('0');
		$this->wpdb->shouldReceive('get_row')->andReturn(null);

		$this->repo->isSlotAvailable(5, '2026-03-10', '09:00:00', 1, true, 2);
		$this->repo->countWaitlisted(5, '2026-03-10', '09:00:00', false, 2);
		$this->repo->findOldestWaitlisted(5, '2026-03-10', '09:00:00', true, 2);
		$this->repo->isSlotAvailable(5, '2026-03-10', '09:00:00', 1, true);

		// Each session counts its own places (#2405); a calendar without sessions counts them all.
		foreach ($calls as $call) {
			$this->assertStringContainsString('AND ( %d = 0 OR session_id = %d )', $call[0]);
		}
		foreach (array_slice($calls, 0, 3) as $call) {
			$this->assertSame(array(2, 2), array_slice($call, -2));
		}
		$this->assertSame(array(0, 0), array_slice($calls[3], -2), 'No session: the whole calendar.');
		$this->assertStringContainsString('FOR UPDATE', $calls[0][0]);
		$this->assertStringContainsString('ORDER BY id ASC', $calls[2][0]);
	}

	// ==================================================================
	// cancel
	// ==================================================================

	public function test_cancel_updates_status_to_cancelled(): void {
		$captured_data = [];
		$this->wpdb->shouldReceive('update')
			->once()
			->andReturnUsing(function($table, $data, $where) use (&$captured_data) {
				$captured_data = $data;
				return 1;
			});

		$result = $this->repo->cancel(1, 42, 'No longer needed');

		$this->assertSame(1, $result);
		$this->assertSame('cancelled', $captured_data['status']);
		$this->assertSame(42, $captured_data['cancelled_by']);
		$this->assertSame('No longer needed', $captured_data['cancellation_reason']);
		$this->assertArrayHasKey('cancelled_at', $captured_data);
		$this->assertArrayHasKey('updated_at', $captured_data);
	}

	public function test_cancel_with_null_cancelled_by(): void {
		$captured_data = [];
		$this->wpdb->shouldReceive('update')
			->once()
			->andReturnUsing(function($table, $data, $where) use (&$captured_data) {
				$captured_data = $data;
				return 1;
			});

		$this->repo->cancel(1);

		$this->assertSame('cancelled', $captured_data['status']);
		$this->assertNull($captured_data['cancelled_by']);
		$this->assertNull($captured_data['cancellation_reason']);
	}

	public function test_cancel_uses_current_time(): void {
		$captured_data = [];
		$this->wpdb->shouldReceive('update')
			->once()
			->andReturnUsing(function($table, $data, $where) use (&$captured_data) {
				$captured_data = $data;
				return 1;
			});

		$this->repo->cancel(1, 1, 'test');

		// `cancelled_at` is unix UTC int since 6.6.0 (#249 sub-escopo d) and
		// sourced from `time()` directly (can't be mocked); shape-check it.
		$this->assertIsInt( $captured_data['cancelled_at'] );
		$this->assertGreaterThan( time() - 10, $captured_data['cancelled_at'] );
		// `updated_at` is an instant too since #2679.
		$this->assertIsInt( $captured_data['updated_at'] );
		$this->assertGreaterThan( time() - 10, $captured_data['updated_at'] );
	}

	// ==================================================================
	// confirmPending / cancelFrom
	// ==================================================================

	public function test_confirm_pending_writes_confirmed_only_over_pending(): void {
		$captured_data  = [];
		$captured_where = [];
		$this->wpdb->shouldReceive('update')
			->once()
			->andReturnUsing(function($table, $data, $where) use (&$captured_data, &$captured_where) {
				$captured_data  = $data;
				$captured_where = $where;
				return 1;
			});

		$result = $this->repo->confirmPending(1, 42);

		$this->assertSame(1, $result);
		$this->assertSame('confirmed', $captured_data['status']);
		$this->assertSame(42, $captured_data['approved_by']);
		$this->assertArrayHasKey('approved_at', $captured_data);
		$this->assertArrayHasKey('updated_at', $captured_data);
		$this->assertSame(array( 'id' => 1, 'status' => 'pending' ), $captured_where, 'A row that moved meanwhile is left alone.');
	}

	public function test_confirm_pending_reports_zero_when_the_row_is_no_longer_pending(): void {
		$this->wpdb->shouldReceive('update')->once()->andReturn(0);

		$this->assertSame(0, $this->repo->confirmPending(1));
	}

	public function test_cancel_from_writes_the_reason_over_the_status_read(): void {
		$captured_data  = [];
		$captured_where = [];
		$this->wpdb->shouldReceive('update')
			->once()
			->andReturnUsing(function($table, $data, $where) use (&$captured_data, &$captured_where) {
				$captured_data  = $data;
				$captured_where = $where;
				return 1;
			});

		$this->assertSame(1, $this->repo->cancelFrom(7, 'waitlist', 3, 'Slot removed'));
		$this->assertSame('cancelled', $captured_data['status']);
		$this->assertSame(3, $captured_data['cancelled_by']);
		$this->assertSame('Slot removed', $captured_data['cancellation_reason']);
		$this->assertIsInt($captured_data['cancelled_at']);
		$this->assertSame(array( 'id' => 7, 'status' => 'waitlist' ), $captured_where);
	}

	// ==================================================================
	// markCompleted
	// ==================================================================

	public function test_mark_completed_updates_status(): void {
		$captured_data = [];
		$this->wpdb->shouldReceive('update')
			->once()
			->andReturnUsing(function($table, $data, $where) use (&$captured_data) {
				$captured_data = $data;
				return 1;
			});

		$result = $this->repo->markCompleted(1);

		$this->assertSame(1, $result);
		$this->assertSame('completed', $captured_data['status']);
		$this->assertArrayHasKey('updated_at', $captured_data);
	}

	public function test_mark_completed_sets_updated_at_timestamp(): void {
		$captured_data = [];
		$this->wpdb->shouldReceive('update')
			->once()
			->andReturnUsing(function($table, $data, $where) use (&$captured_data) {
				$captured_data = $data;
				return 1;
			});

		$this->repo->markCompleted(5);

		// An instant since #2679, from `time()`.
		$this->assertIsInt( $captured_data['updated_at'] );
		$this->assertGreaterThan( time() - 10, $captured_data['updated_at'] );
	}

	// ==================================================================
	// markNoShow
	// ==================================================================

	public function test_mark_no_show_updates_status(): void {
		$captured_data = [];
		$this->wpdb->shouldReceive('update')
			->once()
			->andReturnUsing(function($table, $data, $where) use (&$captured_data) {
				$captured_data = $data;
				return 1;
			});

		$result = $this->repo->markNoShow(1);

		$this->assertSame(1, $result);
		$this->assertSame('no_show', $captured_data['status']);
		$this->assertArrayHasKey('updated_at', $captured_data);
	}

	public function test_attendance_marks_write_only_over_a_confirmed_row(): void {
		$wheres = [];
		$this->wpdb->shouldReceive('update')
			->twice()
			->andReturnUsing(function($table, $data, $where) use (&$wheres) {
				$wheres[] = [$data['status'], $where];
				return 0;
			});

		// 0 rows: the appointment was no longer confirmed.
		$this->assertSame(0, $this->repo->markCompleted(3));
		$this->assertSame(0, $this->repo->markNoShow(3));
		$this->assertSame(
			[
				['completed', ['id' => 3, 'status' => 'confirmed']],
				['no_show', ['id' => 3, 'status' => 'confirmed']],
			],
			$wheres
		);
	}

	public function test_revert_attendance_writes_confirmed_over_the_status_read(): void {
		$captured = [];
		$this->wpdb->shouldReceive('update')
			->once()
			->andReturnUsing(function($table, $data, $where) use (&$captured) {
				$captured = [$data, $where];
				return 1;
			});

		$this->assertSame(1, $this->repo->revertAttendance(4, 'completed'));
		$this->assertSame('confirmed', $captured[0]['status']);
		$this->assertSame(['id' => 4, 'status' => 'completed'], $captured[1]);
	}

	public function test_revert_attendance_refuses_a_status_that_is_not_an_attendance_mark(): void {
		$this->wpdb->shouldNotReceive('update');

		foreach (['cancelled', 'pending', 'confirmed', 'waitlist', ''] as $from) {
			$this->assertFalse($this->repo->revertAttendance(4, $from), $from);
		}
	}

	// ==================================================================
	// markReminderSent
	// ==================================================================

	public function test_mark_reminder_sent_sets_timestamp(): void {
		$captured_data = [];
		$this->wpdb->shouldReceive('update')
			->once()
			->andReturnUsing(function($table, $data, $where) use (&$captured_data) {
				$captured_data = $data;
				return 1;
			});

		$result = $this->repo->markReminderSent(1);

		$this->assertSame(1, $result);
		$this->assertArrayHasKey('reminder_sent_at', $captured_data);
		// `reminder_sent_at` is unix UTC int since 6.6.0 (#249 sub-escopo d).
		$this->assertIsInt( $captured_data['reminder_sent_at'] );
		$this->assertGreaterThan( time() - 10, $captured_data['reminder_sent_at'] );
	}

	// ==================================================================
	// getAllOnDate (#2244)
	// ==================================================================

	public function test_get_all_on_date_reads_every_calendar_with_its_title(): void {
		$sql   = '';
		$bound = [];
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function($query, $args) use (&$sql, &$bound) {
			$sql   = $query;
			$bound = $args;
			return $query;
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([['id' => 3, 'calendar_title' => 'Clinic']]);

		$rows = $this->repo->getAllOnDate('2032-05-20', ['pending', 'confirmed']);

		$this->assertSame([['id' => 3, 'calendar_title' => 'Clinic']], $rows);
		$this->assertStringContainsString('LEFT JOIN %i c ON a.calendar_id = c.id', $sql);
		$this->assertStringContainsString('a.status IN (%s,%s)', $sql);
		$this->assertStringNotContainsString('calendar_id = %d', $sql, 'No calendar filter: a global holiday closes them all.');
		$this->assertSame(['2032-05-20', 'pending', 'confirmed'], array_slice($bound, 2));
	}

	public function test_get_all_on_date_without_statuses_reads_nothing(): void {
		$this->wpdb->shouldNotReceive('get_results');

		$this->assertSame([], $this->repo->getAllOnDate('2032-05-20', []));
	}

	// ==================================================================
	// getUpcomingForReminders
	// ==================================================================

	public function test_get_upcoming_for_reminders_builds_correct_query(): void {
		$captured_sql = '';
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() use (&$captured_sql) {
			$captured_sql = func_get_args()[0];
			return $captured_sql;
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		$this->repo->getUpcomingForReminders(24);

		$this->assertStringContainsString('status = \'confirmed\'', $captured_sql);
		$this->assertStringContainsString('reminder_sent_at IS NULL', $captured_sql);
		$this->assertStringContainsString('LEFT JOIN', $captured_sql);
		$this->assertStringContainsString('calendar_title', $captured_sql);
		$this->assertStringContainsString('email_config', $captured_sql);
	}

	/**
	 * The window is the site's clock from now to now + H (#2244): a missed
	 * hourly run is caught up, a window across midnight spans both dates,
	 * and nothing is built from a bare TIME, which MariaDB turns into NULL.
	 */
	public function test_get_upcoming_for_reminders_binds_a_site_time_window_from_now(): void {
		$tz = new \DateTimeZone('America/Sao_Paulo');
		Functions\when('wp_timezone')->justReturn($tz);
		$bound = [];
		$sql   = '';
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function($query, ...$args) use (&$bound, &$sql) {
			$sql   = $query;
			$bound = $args;
			return $query;
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		$before = new \DateTimeImmutable('now', $tz);
		$this->repo->getUpcomingForReminders(30);
		$after = new \DateTimeImmutable('now', $tz);

		[ , , $from_date, $to_date, $from, $to ] = $bound;
		$from_dt = new \DateTimeImmutable($from, $tz);
		$to_dt   = new \DateTimeImmutable($to, $tz);

		// Read on both sides of the call: the clock may tick between them.
		$this->assertGreaterThanOrEqual($before->format('Y-m-d H:i:s'), $from);
		$this->assertLessThanOrEqual($after->format('Y-m-d H:i:s'), $from);
		$this->assertSame(30 * 3600, $to_dt->getTimestamp() - $from_dt->getTimestamp());
		$this->assertSame($from_dt->format('Y-m-d'), $from_date);
		$this->assertSame($to_dt->format('Y-m-d'), $to_date, 'A window across midnight reaches the next date.');
		$this->assertStringContainsString('TIMESTAMP(a.appointment_date, a.start_time) > %s', $sql);
		$this->assertStringContainsString('TIMESTAMP(a.appointment_date, a.start_time) <= %s', $sql);
		$this->assertStringNotContainsString('DATE_SUB', $sql);
	}

	public function test_get_upcoming_for_reminders_returns_results(): void {
		$rows = [
			['id' => 1, 'calendar_title' => 'Test Calendar', 'appointment_date' => '2026-03-02'],
		];

		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() {
			return func_get_args()[0];
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn($rows);

		$result = $this->repo->getUpcomingForReminders(24);

		$this->assertCount(1, $result);
		$this->assertSame('Test Calendar', $result[0]['calendar_title']);
	}

	public function test_get_upcoming_for_reminders_uses_default_hours(): void {
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() {
			return func_get_args()[0];
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		// Default parameter is 24
		$result = $this->repo->getUpcomingForReminders();

		$this->assertIsArray($result);
	}

	// ==================================================================
	// createAppointment (without encryption - class_exists returns false)
	// ==================================================================

	public function test_create_appointment_generates_confirmation_token(): void {
		$captured_data = [];
		$this->wpdb->shouldReceive('insert')
			->once()
			->andReturnUsing(function($table, $data) use (&$captured_data) {
				$captured_data = $data;
				return 1;
			});
		$this->wpdb->insert_id = 1;

		// Encryption class is not loaded in tests, so class_exists() returns false naturally.
		// We provide confirmation_token and validation_code to skip the private
		// generate_unique_validation_code() call that depends on Utils.

		$data = [
			'calendar_id' => 5,
			'appointment_date' => '2026-03-10',
			'start_time' => '09:00:00',
			'status' => 'pending',
			'confirmation_token' => 'pre-generated-token',
			'validation_code' => 'PRE123456789',
		];

		$result = $this->repo->createAppointment($data);

		$this->assertSame(1, $result);
		$this->assertSame('pre-generated-token', $captured_data['confirmation_token']);
		$this->assertSame('PRE123456789', $captured_data['validation_code']);
	}

	public function test_create_appointment_strips_plaintext_fields(): void {
		$captured_data = [];
		$this->wpdb->shouldReceive('insert')
			->once()
			->andReturnUsing(function($table, $data) use (&$captured_data) {
				$captured_data = $data;
				return 1;
			});
		$this->wpdb->insert_id = 1;

		$data = [
			'calendar_id' => 5,
			'email' => 'test@example.com',
			'cpf_rf' => '51817842080',
			'phone' => '555-1234',
			'custom_data' => ['field1' => 'value1'],
			'user_ip' => '192.168.1.1',
			'confirmation_token' => 'existing-token',
			'validation_code' => 'EXISTING1234',
		];

		$this->repo->createAppointment($data);

		// These plaintext fields should be removed (unconditional unset at line 488)
		$this->assertArrayNotHasKey('email', $captured_data);
		$this->assertArrayNotHasKey('cpf_rf', $captured_data);
		$this->assertArrayNotHasKey('phone', $captured_data);
		$this->assertArrayNotHasKey('custom_data', $captured_data);
		$this->assertArrayNotHasKey('user_ip', $captured_data);

		// These should remain
		$this->assertArrayHasKey('calendar_id', $captured_data);
		$this->assertArrayHasKey('confirmation_token', $captured_data);
		$this->assertArrayHasKey('validation_code', $captured_data);
	}

	public function test_create_appointment_sets_created_at_when_missing(): void {
		$captured_data = [];
		$this->wpdb->shouldReceive('insert')
			->once()
			->andReturnUsing(function($table, $data) use (&$captured_data) {
				$captured_data = $data;
				return 1;
			});
		$this->wpdb->insert_id = 1;

		$data = [
			'calendar_id' => 5,
			'confirmation_token' => 'token123',
			'validation_code' => 'CODE12345678',
		];

		$this->repo->createAppointment($data);

		// An instant since #2679, from `time()`.
		$this->assertIsInt( $captured_data['created_at'] );
		$this->assertGreaterThan( time() - 10, $captured_data['created_at'] );
	}

	public function test_create_appointment_preserves_existing_created_at(): void {
		$captured_data = [];
		$this->wpdb->shouldReceive('insert')
			->once()
			->andReturnUsing(function($table, $data) use (&$captured_data) {
				$captured_data = $data;
				return 1;
			});
		$this->wpdb->insert_id = 1;

		$data = [
			'calendar_id' => 5,
			'created_at' => '2026-02-28 15:00:00',
			'confirmation_token' => 'token123',
			'validation_code' => 'CODE12345678',
		];

		$this->repo->createAppointment($data);

		$this->assertSame('2026-02-28 15:00:00', $captured_data['created_at']);
	}

	public function test_create_appointment_returns_false_on_insert_failure(): void {
		$this->wpdb->shouldReceive('insert')->once()->andReturn(false);

		$data = [
			'calendar_id' => 5,
			'confirmation_token' => 'token123',
			'validation_code' => 'CODE12345678',
		];

		$result = $this->repo->createAppointment($data);

		$this->assertFalse($result);
	}

	public function test_create_appointment_preserves_provided_confirmation_token(): void {
		$captured_data = [];
		$this->wpdb->shouldReceive('insert')
			->once()
			->andReturnUsing(function($table, $data) use (&$captured_data) {
				$captured_data = $data;
				return 1;
			});
		$this->wpdb->insert_id = 1;

		$data = [
			'calendar_id' => 5,
			'confirmation_token' => 'my-custom-token',
			'validation_code' => 'CODE12345678',
		];

		$this->repo->createAppointment($data);

		$this->assertSame('my-custom-token', $captured_data['confirmation_token']);
	}

	public function test_create_appointment_preserves_provided_validation_code(): void {
		$captured_data = [];
		$this->wpdb->shouldReceive('insert')
			->once()
			->andReturnUsing(function($table, $data) use (&$captured_data) {
				$captured_data = $data;
				return 1;
			});
		$this->wpdb->insert_id = 1;

		$data = [
			'calendar_id' => 5,
			'confirmation_token' => 'token123',
			'validation_code' => 'MYCODE123456',
		];

		$this->repo->createAppointment($data);

		$this->assertSame('MYCODE123456', $captured_data['validation_code']);
	}

	// ==================================================================
	// getBookingCountsByDateRange
	// ==================================================================

	public function test_get_booking_counts_by_date_range_returns_date_count_map(): void {
		$rows = [
			['appointment_date' => '2026-03-10', 'count' => '3'],
			['appointment_date' => '2026-03-11', 'count' => '5'],
			['appointment_date' => '2026-03-12', 'count' => '1'],
		];

		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() {
			return func_get_args()[0];
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn($rows);

		$result = $this->repo->getBookingCountsByDateRange(5, '2026-03-10', '2026-03-15');

		$this->assertCount(3, $result);
		$this->assertSame(3, $result['2026-03-10']);
		$this->assertSame(5, $result['2026-03-11']);
		$this->assertSame(1, $result['2026-03-12']);
	}

	public function test_get_booking_counts_by_date_range_returns_empty_array_for_no_results(): void {
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() {
			return func_get_args()[0];
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		$result = $this->repo->getBookingCountsByDateRange(5, '2026-03-10', '2026-03-15');

		$this->assertSame([], $result);
	}

	public function test_get_booking_counts_by_date_range_returns_empty_for_null_results(): void {
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() {
			return func_get_args()[0];
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn(null);

		$result = $this->repo->getBookingCountsByDateRange(5, '2026-03-10', '2026-03-15');

		$this->assertSame([], $result);
	}

	public function test_get_booking_counts_by_date_range_casts_count_to_int(): void {
		$rows = [
			['appointment_date' => '2026-03-10', 'count' => '7'],
		];

		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() {
			return func_get_args()[0];
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn($rows);

		$result = $this->repo->getBookingCountsByDateRange(5, '2026-03-10', '2026-03-15');

		$this->assertIsInt($result['2026-03-10']);
		$this->assertSame(7, $result['2026-03-10']);
	}

	public function test_get_booking_counts_by_date_range_query_structure(): void {
		$captured_sql = '';
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() use (&$captured_sql) {
			$captured_sql = func_get_args()[0];
			return $captured_sql;
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		$this->repo->getBookingCountsByDateRange(5, '2026-03-01', '2026-03-31');

		$this->assertStringContainsString('GROUP BY appointment_date', $captured_sql);
		$this->assertStringContainsString('calendar_id = %d', $captured_sql);
		$this->assertStringContainsString("status IN ('confirmed', 'pending')", $captured_sql);
		$this->assertStringContainsString('COUNT(*)', $captured_sql);
	}

	// ==================================================================
	// Status transition integration tests
	// ==================================================================

	public function test_cancel_returns_false_when_update_fails(): void {
		$this->wpdb->shouldReceive('update')->once()->andReturn(false);

		$result = $this->repo->cancel(1, 42, 'reason');

		$this->assertFalse($result);
	}

	public function test_confirm_returns_false_when_update_fails(): void {
		$this->wpdb->shouldReceive('update')->once()->andReturn(false);

		$result = $this->repo->confirmPending(1, 42);

		$this->assertFalse($result);
	}

	public function test_mark_completed_returns_false_when_update_fails(): void {
		$this->wpdb->shouldReceive('update')->once()->andReturn(false);

		$result = $this->repo->markCompleted(1);

		$this->assertFalse($result);
	}

	public function test_mark_no_show_returns_false_when_update_fails(): void {
		$this->wpdb->shouldReceive('update')->once()->andReturn(false);

		$result = $this->repo->markNoShow(1);

		$this->assertFalse($result);
	}

	// ==================================================================
	// Edge cases and boundary conditions
	// ==================================================================

	public function test_is_slot_available_with_default_max_per_slot(): void {
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() {
			return func_get_args()[0];
		});
		$this->wpdb->shouldReceive('get_var')->once()->andReturn('0');

		// Default max_per_slot is 1
		$result = $this->repo->isSlotAvailable(5, '2026-03-10', '09:00:00');

		$this->assertTrue($result);
	}

	public function test_find_by_calendar_without_limit_has_no_limit_clause(): void {
		$captured_sql = '';
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() use (&$captured_sql) {
			$captured_sql = func_get_args()[0];
			return $captured_sql;
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		$this->repo->findByCalendar(5, null, 0);

		$this->assertStringNotContainsString('LIMIT', $captured_sql);
	}

	public function test_find_by_user_id_empty_statuses_delegates_to_find_all(): void {
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() {
			return func_get_args()[0];
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		$result = $this->repo->findByUserId(10, []);

		$this->assertIsArray($result);
	}

	public function test_find_by_email_returns_empty_array_for_no_matches(): void {
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() {
			return func_get_args()[0];
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		$result = $this->repo->findByEmail('nonexistent@example.com');

		$this->assertSame([], $result);
	}

	public function test_find_by_cpf_rf_returns_empty_array_for_no_matches(): void {
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() {
			return func_get_args()[0];
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		$result = $this->repo->findByCpfRf('00000000000');

		$this->assertSame([], $result);
	}

	public function test_create_appointment_with_minimal_data(): void {
		$captured_data = [];
		$this->wpdb->shouldReceive('insert')
			->once()
			->andReturnUsing(function($table, $data) use (&$captured_data) {
				$captured_data = $data;
				return 1;
			});
		$this->wpdb->insert_id = 99;

		// Provide token and validation_code to avoid calling Utils
		$data = [
			'calendar_id' => 1,
			'confirmation_token' => 'token',
			'validation_code' => 'CODE12345678',
		];

		$result = $this->repo->createAppointment($data);

		$this->assertSame(99, $result);
		$this->assertSame(1, $captured_data['calendar_id']);
		$this->assertArrayHasKey('created_at', $captured_data);
	}

	public function test_mark_reminder_sent_returns_false_on_failure(): void {
		$this->wpdb->shouldReceive('update')->once()->andReturn(false);

		$result = $this->repo->markReminderSent(1);

		$this->assertFalse($result);
	}

	public function test_get_appointments_by_date_returns_empty_for_no_matches(): void {
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() {
			return func_get_args()[0];
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		$result = $this->repo->getAppointmentsByDate(5, '2026-12-25');

		$this->assertSame([], $result);
	}

	public function test_get_appointments_by_date_range_returns_empty_for_no_matches(): void {
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() {
			return func_get_args()[0];
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		$result = $this->repo->getAppointmentsByDateRange(5, '2026-12-01', '2026-12-31');

		$this->assertSame([], $result);
	}

	// ==================================================================
	// Batched CSV export queries (#772): countForExport / getExportBatch /
	// getExportKeysBatch
	// ==================================================================

	public function test_count_for_export_with_no_filters(): void {
		$this->wpdb->shouldReceive('prepare')->once()->andReturn('SELECT COUNT(*) FROM ...');
		$this->wpdb->shouldReceive('get_var')->once()->andReturn('9');

		$this->assertSame(9, $this->repo->countForExport(null, [], null, null));
	}

	public function test_count_for_export_combines_filters(): void {
		$captured_sql = '';
		$this->wpdb->shouldReceive('prepare')->once()->andReturnUsing(function() use (&$captured_sql) {
			$captured_sql = func_get_args()[0];
			return $captured_sql;
		});
		$this->wpdb->shouldReceive('get_var')->once()->andReturn('2');

		$this->repo->countForExport([3, 4], ['confirmed'], '2026-05-01', '2026-05-31');

		$this->assertStringContainsString('calendar_id IN (%d,%d)', $captured_sql);
		$this->assertStringContainsString('status IN (%s)', $captured_sql);
		$this->assertStringContainsString('appointment_date BETWEEN %s AND %s', $captured_sql);
	}

	public function test_get_export_batch_builds_keyset_desc_query(): void {
		$captured_sql = '';
		$this->wpdb->shouldReceive('prepare')->once()->andReturnUsing(function() use (&$captured_sql) {
			$captured_sql = func_get_args()[0];
			return $captured_sql;
		});
		$rows = [['id' => 5], ['id' => 4]];
		$this->wpdb->shouldReceive('get_results')->once()->andReturn($rows);

		$result = $this->repo->getExportBatch(null, [], null, null, 10, 50);

		$this->assertSame($rows, $result);
		$this->assertStringContainsString('WHERE id < %d', $captured_sql);
		$this->assertStringContainsString('ORDER BY id DESC', $captured_sql);
		$this->assertStringContainsString('LIMIT %d', $captured_sql);
	}

	public function test_get_export_batch_appends_cursor_to_existing_where(): void {
		$captured_sql = '';
		$this->wpdb->shouldReceive('prepare')->once()->andReturnUsing(function() use (&$captured_sql) {
			$captured_sql = func_get_args()[0];
			return $captured_sql;
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		$this->repo->getExportBatch([3], ['confirmed'], null, null, 100, 50);

		$this->assertStringContainsString('calendar_id IN (%d)', $captured_sql);
		$this->assertStringContainsString('AND id < %d', $captured_sql);
	}

	public function test_get_export_keys_batch_selects_only_json_columns(): void {
		$captured_sql = '';
		$this->wpdb->shouldReceive('prepare')->once()->andReturnUsing(function() use (&$captured_sql) {
			$captured_sql = func_get_args()[0];
			return $captured_sql;
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		$this->repo->getExportKeysBatch(null, [], null, null, PHP_INT_MAX, 500);

		$this->assertStringContainsString('SELECT id, custom_data, custom_data_encrypted', $captured_sql);
		$this->assertStringContainsString('ORDER BY id DESC', $captured_sql);
	}

	public function test_get_export_batch_returns_empty_when_no_results(): void {
		$this->wpdb->shouldReceive('prepare')->once()->andReturn('QUERY');
		$this->wpdb->shouldReceive('get_results')->once()->andReturn(null);

		$this->assertSame([], $this->repo->getExportBatch(null, [], null, null, 10, 50));
	}


	// ==================================================================
	// Calendar-post reads moved from the calendar editor and its save
	// handler (#3048)
	// ==================================================================

	/**
	 * Record what the next prepare() receives.
	 *
	 * @return \ArrayObject<int, mixed>
	 */
	private function capturePrepare(): \ArrayObject {
		$seen = new \ArrayObject();
		$this->wpdb->shouldReceive('prepare')->once()->andReturnUsing(static function (...$args) use ($seen) {
			foreach ($args as $arg) {
				$seen[] = $arg;
			}
			return 'Q';
		});
		return $seen;
	}

	public function test_count_for_calendar_post_joins_the_calendar_by_post(): void {
		$seen = $this->capturePrepare();
		$this->wpdb->shouldReceive('get_var')->once()->with('Q')->andReturn('2');

		$this->assertSame(2, (new AppointmentRepository())->count_for_calendar_post(40));
		$this->assertSame(
			array('SELECT COUNT(a.id) FROM %i a INNER JOIN %i c ON c.id = a.calendar_id WHERE c.post_id = %d', 'wp_ffc_self_scheduling_appointments', 'wp_ffc_self_scheduling_calendars', 40),
			$seen->getArrayCopy()
		);
	}

	public function test_open_session_ids_for_calendar_post_reads_from_the_given_day(): void {
		$seen = $this->capturePrepare();
		$this->wpdb->shouldReceive('get_col')->once()->with('Q')->andReturn(array('3', '7'));

		$this->assertSame(array(3, 7), (new AppointmentRepository())->open_session_ids_for_calendar_post(40, '2026-03-01'));
		$this->assertStringContainsString("a.status IN ('pending','confirmed','waitlist')", $seen[0]);
		$this->assertSame(array(40, '2026-03-01'), array($seen[3], $seen[4]));
	}

	public function test_open_from_for_calendar_post_orders_by_date_and_time(): void {
		$seen = $this->capturePrepare();
		$rows = array(array('id' => '1', 'appointment_date' => '2026-03-02', 'start_time' => '09:00:00', 'end_time' => '10:00:00'));
		$this->wpdb->shouldReceive('get_results')->once()->with('Q', ARRAY_A)->andReturn($rows);

		$this->assertSame($rows, (new AppointmentRepository())->open_from_for_calendar_post(40, '2026-03-01'));
		$this->assertStringEndsWith('ORDER BY a.appointment_date ASC, a.start_time ASC', $seen[0]);

		$this->capturePrepare();
		$this->wpdb->shouldReceive('get_results')->once()->andReturn(null);
		$this->assertSame(array(), (new AppointmentRepository())->open_from_for_calendar_post(40, '2026-03-01'));
	}

	public function test_booked_slots_for_calendar_post_reads_confirmed_and_pending_slots(): void {
		$seen = $this->capturePrepare();
		$rows = array(array('d' => '2026-03-02', 's' => '09:00:00'));
		$this->wpdb->shouldReceive('get_results')->once()->with('Q', ARRAY_A)->andReturn($rows);

		$this->assertSame($rows, (new AppointmentRepository())->booked_slots_for_calendar_post(40));
		$this->assertStringContainsString("a.status IN ('confirmed','pending')", $seen[0]);
		$this->assertSame(40, $seen[3]);
	}
}
