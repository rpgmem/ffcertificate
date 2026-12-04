<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use FreeFormCertificate\Reregistration\CustomFieldReader;
use FreeFormCertificate\Reregistration\CustomFieldWriter;

/**
 * Tests for the custom-field repository read/write split: table names, CRUD,
 * caching, user data, audience hierarchy traversal, and counting.
 *
 * @covers \FreeFormCertificate\Reregistration\CustomFieldReader
 * @covers \FreeFormCertificate\Reregistration\CustomFieldWriter
 */
class CustomFieldRepositoryTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/** @var Mockery\MockInterface */
	private $wpdb;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		// Several methods this class reaches are deprecated (#2089) and emit
		// the notice; stub it so each test chooses the branch rather than
		// inheriting it from an earlier class.
		\Brain\Monkey\Functions\when( '_deprecated_function' )->justReturn( null );

		global $wpdb;
		$wpdb = Mockery::mock('wpdb');
		$wpdb->prefix = 'wp_';
		$wpdb->last_error = '';
		$this->wpdb = $wpdb;

		// #1509: refusing an `is_sensitive` demotion writes an activity-log entry,
		// and `ActivityLog::log()` reads the settings before doing anything. The
		// log is switched OFF here on purpose -- `log()` then returns at its first
		// line, so these tests measure the DROPPED KEY, which is the contract,
		// rather than the logging infrastructure, which is not under test.
		Functions\when('get_option')->justReturn(array( 'activity_log_enabled' => false ));

		Functions\when('wp_cache_get')->justReturn(false);
		Functions\when('wp_cache_set')->justReturn(true);
		Functions\when('wp_cache_delete')->justReturn(true);
		Functions\when('__')->returnArg();

		// pcov does not record lines for files first autoloaded mid-test-method,
		// so preload the reader/writer here for correct coverage attribution.
		class_exists('\\FreeFormCertificate\\Reregistration\\CustomFieldReader');
		class_exists('\\FreeFormCertificate\\Reregistration\\CustomFieldWriter');
		Functions\when('wp_parse_args')->alias(function($args, $defaults = array()) {
			return array_merge($defaults, $args);
		});
		Functions\when('sanitize_text_field')->alias('trim');
		Functions\when('sanitize_key')->alias(function($key) {
			return preg_replace('/[^a-z0-9_\-]/', '', strtolower($key));
		});
		Functions\when('absint')->alias(function($val) { return abs(intval($val)); });
		Functions\when('get_current_user_id')->justReturn(1);
		Functions\when('wp_json_encode')->alias('json_encode');
		Functions\when('sanitize_title')->alias(function($title) {
			return strtolower(preg_replace('/[^a-z0-9_\-]/', '', str_replace(' ', '-', strtolower($title))));
		});

		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function() {
			return func_get_args()[0];
		})->byDefault();

		// Nobody answered any field unless a test says so (#2242): the lock
		// reads the submissions and the profile meta.
		$this->wpdb->shouldReceive('esc_like')->andReturnUsing(static fn($text) => $text)->byDefault();
		$this->wpdb->shouldReceive('get_var')->andReturn(null)->byDefault();
		Functions\when('get_users')->justReturn(array());
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	// ==================================================================
	// Helper: create a field object
	// ==================================================================

	/**
	 * Build a mock field definition object.
	 *
	 * @param array $overrides Properties to override.
	 * @return object
	 */
	private function make_field(array $overrides = []): object {
		$defaults = [
			'id'               => 1,
			'audience_id'      => 10,
			'field_key'        => 'test_field',
			'field_label'      => 'Test Field',
			'field_type'       => 'text',
			'field_options'    => null,
			'validation_rules' => null,
			'sort_order'       => 0,
			'is_required'      => 0,
			'is_active'        => 1,
		];

		return (object) array_merge($defaults, $overrides);
	}

	/**
	 * Build a mock audience object.
	 *
	 * @param int         $id        Audience ID.
	 * @param string      $name      Audience name.
	 * @param int|null    $parent_id Parent audience ID, or null for root.
	 * @return object
	 */
	private function make_audience(int $id, string $name, ?int $parent_id = null): object {
		return (object) [
			'id'        => $id,
			'name'      => $name,
			'parent_id' => $parent_id,
			'status'    => 'active',
		];
	}

	// ==================================================================
	// get_table_name()
	// ==================================================================

	public function test_get_table_name_returns_correct_name(): void {
		$this->assertSame('wp_ffc_custom_fields', CustomFieldReader::get_table_name());
	}

	public function test_get_table_name_uses_wpdb_prefix(): void {
		global $wpdb;
		$wpdb->prefix = 'test_';

		$this->assertSame('test_ffc_custom_fields', CustomFieldReader::get_table_name());

		// Restore
		$wpdb->prefix = 'wp_';
	}

	// ==================================================================
	// get_by_id()
	// ==================================================================

	public function test_get_by_id_returns_field_on_cache_miss(): void {
		$field = $this->make_field(['id' => 5]);

		$this->wpdb->shouldReceive('prepare')->once()->andReturn('QUERY');
		$this->wpdb->shouldReceive('get_row')->once()->andReturn($field);

		$result = CustomFieldReader::get_by_id(5);

		$this->assertNotNull($result);
		$this->assertEquals(5, $result->id);
		$this->assertSame('test_field', $result->field_key);
	}

	public function test_get_by_id_returns_null_when_not_found(): void {
		$this->wpdb->shouldReceive('prepare')->once()->andReturn('QUERY');
		$this->wpdb->shouldReceive('get_row')->once()->andReturn(null);

		$result = CustomFieldReader::get_by_id(999);

		$this->assertNull($result);
	}

	public function test_get_by_id_returns_cached_result(): void {
		$cached_field = $this->make_field(['id' => 7]);

		Functions\when('wp_cache_get')->alias(function($key) use ($cached_field) {
			return $key === 'id_7' ? $cached_field : false;
		});

		// wpdb should NOT be called since cache hit
		$this->wpdb->shouldNotReceive('get_row');

		$result = CustomFieldReader::get_by_id(7);

		$this->assertNotNull($result);
		$this->assertEquals(7, $result->id);
	}

	// ==================================================================
	// get_by_audience()
	// ==================================================================

	public function test_get_by_audience_returns_active_fields_by_default(): void {
		$fields = [
			$this->make_field(['id' => 1, 'audience_id' => 10, 'is_active' => 1]),
			$this->make_field(['id' => 2, 'audience_id' => 10, 'is_active' => 1]),
		];

		$this->wpdb->shouldReceive('prepare')->once()->andReturn('QUERY');
		$this->wpdb->shouldReceive('get_results')->once()->andReturn($fields);

		$result = CustomFieldReader::get_by_audience(10);

		$this->assertCount(2, $result);
	}

	public function test_get_by_audience_returns_all_fields_when_active_only_false(): void {
		$fields = [
			$this->make_field(['id' => 1, 'is_active' => 1]),
			$this->make_field(['id' => 2, 'is_active' => 0]),
		];

		$this->wpdb->shouldReceive('prepare')->once()->andReturn('QUERY');
		$this->wpdb->shouldReceive('get_results')->once()->andReturn($fields);

		$result = CustomFieldReader::get_by_audience(10, false);

		$this->assertCount(2, $result);
	}

	public function test_get_by_audience_returns_empty_array_when_no_fields(): void {
		$this->wpdb->shouldReceive('prepare')->once()->andReturn('QUERY');
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		$result = CustomFieldReader::get_by_audience(10);

		$this->assertSame([], $result);
	}

	public function test_get_by_audience_active_only_includes_active_clause(): void {
		$captured_query = '';
		$this->wpdb->shouldReceive('prepare')->once()->andReturnUsing(function() use (&$captured_query) {
			$captured_query = func_get_args()[0];
			return 'QUERY';
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		CustomFieldReader::get_by_audience(10, true);

		$this->assertStringContainsString('is_active = 1', $captured_query);
	}

	public function test_get_by_audience_active_only_false_excludes_active_clause(): void {
		$captured_query = '';
		$this->wpdb->shouldReceive('prepare')->once()->andReturnUsing(function() use (&$captured_query) {
			$captured_query = func_get_args()[0];
			return 'QUERY';
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn([]);

		CustomFieldReader::get_by_audience(10, false);

		$this->assertStringNotContainsString('is_active = 1', $captured_query);
	}

	// ==================================================================
	// get_by_audience_with_parents()
	// ==================================================================

	public function test_get_by_audience_with_parents_returns_empty_for_invalid_audience(): void {
		// AudienceReader::get_by_id will also use global $wpdb, and
		// we rely on cache returning false + wpdb returning null for the audience lookup.
		$this->wpdb->shouldReceive('prepare')->andReturn('QUERY');
		$this->wpdb->shouldReceive('get_row')->andReturn(null);

		$result = CustomFieldReader::get_by_audience_with_parents(999);

		$this->assertSame([], $result);
	}

	public function test_get_by_audience_with_parents_single_level(): void {
		// Root audience with no parent
		$audience = $this->make_audience(10, 'Root Audience', null);
		$fields = [
			$this->make_field(['id' => 1, 'audience_id' => 10]),
			$this->make_field(['id' => 2, 'audience_id' => 10]),
		];

		// First get_row call: AudienceReader::get_by_id(10) returns the audience
		$this->wpdb->shouldReceive('get_row')
			->andReturn($audience);

		// get_results for get_by_audience(0), the global list (#2502), then
		// get_by_audience(10).
		$this->wpdb->shouldReceive('get_results')
			->twice()
			->andReturn([], $fields);

		$result = CustomFieldReader::get_by_audience_with_parents(10);

		$this->assertCount(2, $result);
		// Each field should have source_audience_id and source_audience_name
		$this->assertEquals(10, $result[0]->source_audience_id);
		$this->assertSame('Root Audience', $result[0]->source_audience_name);
		$this->assertEquals(10, $result[1]->source_audience_id);
	}

	public function test_get_by_audience_with_parents_walks_hierarchy(): void {
		// Hierarchy: grandparent(1) -> parent(5) -> child(10)
		$grandparent = $this->make_audience(1, 'Grandparent', null);
		$parent      = $this->make_audience(5, 'Parent', 1);
		$child       = $this->make_audience(10, 'Child', 5);

		$grandparent_fields = [
			$this->make_field(['id' => 100, 'audience_id' => 1, 'field_key' => 'gp_field']),
		];
		$parent_fields = [
			$this->make_field(['id' => 200, 'audience_id' => 5, 'field_key' => 'parent_field']),
		];
		$child_fields = [
			$this->make_field(['id' => 300, 'audience_id' => 10, 'field_key' => 'child_field']),
		];

		// AudienceReader::get_by_id calls: child(10), then parent(5), then grandparent(1)
		$this->wpdb->shouldReceive('get_row')
			->andReturn($child, $parent, $grandparent);

		// get_by_audience calls: global(0), grandparent(1), parent(5), child(10) - reversed order
		$this->wpdb->shouldReceive('get_results')
			->andReturn([], $grandparent_fields, $parent_fields, $child_fields);

		$result = CustomFieldReader::get_by_audience_with_parents(10);

		// Should have 3 fields total, grandparent first, then parent, then child
		$this->assertCount(3, $result);

		// First field from grandparent
		$this->assertEquals(1, $result[0]->source_audience_id);
		$this->assertSame('Grandparent', $result[0]->source_audience_name);
		$this->assertSame('gp_field', $result[0]->field_key);

		// Second field from parent
		$this->assertEquals(5, $result[1]->source_audience_id);
		$this->assertSame('Parent', $result[1]->source_audience_name);
		$this->assertSame('parent_field', $result[1]->field_key);

		// Third field from child
		$this->assertEquals(10, $result[2]->source_audience_id);
		$this->assertSame('Child', $result[2]->source_audience_name);
		$this->assertSame('child_field', $result[2]->field_key);
	}

	/**
	 * A key the parent and the child both carry renders once, with the
	 * child's definition, in the parent's place (#2225).
	 */
	public function test_get_for_audiences_keeps_one_field_per_key_and_the_child_wins(): void {
		$parent = $this->make_audience(5, 'Parent', null);
		$child  = $this->make_audience(10, 'Child', 5);

		$this->wpdb->shouldReceive('get_row')->andReturn($child, $parent);
		$this->wpdb->shouldReceive('get_results')->andReturn(
			[],
			[
				$this->make_field(['id' => 200, 'audience_id' => 5, 'field_key' => 'vinculo', 'field_label' => 'Parent label']),
				$this->make_field(['id' => 201, 'audience_id' => 5, 'field_key' => 'rf']),
			],
			[
				$this->make_field(['id' => 300, 'audience_id' => 10, 'field_key' => 'vinculo', 'field_label' => 'Child label']),
				$this->make_field(['id' => 301, 'audience_id' => 10, 'field_key' => 'only_child']),
			]
		);

		$result = CustomFieldReader::get_for_audiences([10]);

		$this->assertSame(['vinculo', 'rf', 'only_child'], array_map(fn($f) => $f->field_key, $result));
		$this->assertSame(300, (int) $result[0]->id, 'The child definition replaces the parent one.');
		$this->assertSame('Child label', $result[0]->field_label);
	}

	/**
	 * Two audiences of the same depth carrying one key: the first listed wins.
	 */
	public function test_get_for_audiences_between_equal_depths_the_first_audience_wins(): void {
		$a = $this->make_audience(20, 'A', null);
		$b = $this->make_audience(30, 'B', null);

		$this->wpdb->shouldReceive('get_row')->andReturn($a, $b);
		$this->wpdb->shouldReceive('get_results')->andReturn(
			[],
			[$this->make_field(['id' => 1, 'audience_id' => 20, 'field_key' => 'jornada'])],
			[],
			[$this->make_field(['id' => 2, 'audience_id' => 30, 'field_key' => 'jornada'])]
		);

		$result = CustomFieldReader::get_for_audiences([20, 30]);

		$this->assertCount(1, $result);
		$this->assertSame(1, (int) $result[0]->id);
	}

	public function test_get_by_audience_with_parents_adds_source_properties(): void {
		$audience = $this->make_audience(10, 'My Audience', null);
		$field = $this->make_field(['id' => 1, 'audience_id' => 10]);

		$this->wpdb->shouldReceive('get_row')->andReturn($audience);
		$this->wpdb->shouldReceive('get_results')->twice()->andReturn([], [$field]);

		$result = CustomFieldReader::get_by_audience_with_parents(10);

		$this->assertCount(1, $result);
		$this->assertObjectHasProperty('source_audience_id', $result[0]);
		$this->assertObjectHasProperty('source_audience_name', $result[0]);
		$this->assertEquals(10, $result[0]->source_audience_id);
		$this->assertSame('My Audience', $result[0]->source_audience_name);
	}

	/**
	 * A change an audience makes to a global field keeps the global id --
	 * the id answers are stored under -- and carries the audience's label,
	 * options and source; the key and type stay the global field's (#2502).
	 */
	public function test_resolve_merges_a_change_onto_the_inherited_field_and_keeps_its_id(): void {
		$audience = $this->make_audience(10, 'Kitchen', null);
		$this->wpdb->shouldReceive('get_row')->andReturn($audience);
		$this->wpdb->shouldReceive('get_results')->andReturn(
			[$this->make_field(['id' => 1, 'audience_id' => 0, 'field_key' => 'sindicato', 'field_label' => 'Union', 'field_type' => 'select', 'field_options' => '{"choices":["A"]}'])],
			[$this->make_field(['id' => 9, 'audience_id' => 10, 'overrides_field_id' => '1', 'field_key' => 'sindicato', 'field_label' => 'Kitchen union', 'field_type' => 'text', 'field_options' => '{"choices":["B"]}'])]
		);

		$result = CustomFieldReader::get_by_audience_with_parents(10);

		$this->assertCount(1, $result);
		$this->assertSame(1, (int) $result[0]->id, 'Answers converge on the global field.');
		$this->assertSame('Kitchen union', $result[0]->field_label);
		$this->assertSame('{"choices":["B"]}', $result[0]->field_options);
		$this->assertSame('select', $result[0]->field_type, 'The type follows the global field.');
		$this->assertSame(9, $result[0]->override_id);
		$this->assertSame(10, $result[0]->source_audience_id);
		$this->assertSame(0, $result[0]->definition_audience_id);
	}

	/**
	 * A hidden field leaves the audience's list; resolve() still reports it,
	 * flagged, for the editor.
	 */
	public function test_a_hidden_field_leaves_the_audience_list(): void {
		$audience = $this->make_audience(10, 'Kitchen', null);
		$this->wpdb->shouldReceive('get_row')->andReturn($audience);
		$this->wpdb->shouldReceive('get_results')->andReturn(
			[$this->make_field(['id' => 1, 'audience_id' => 0, 'field_key' => 'email', 'is_required' => '1'])],
			[$this->make_field(['id' => 9, 'audience_id' => 10, 'overrides_field_id' => '1', 'field_key' => 'email', 'is_hidden' => '1'])],
			[$this->make_field(['id' => 1, 'audience_id' => 0, 'field_key' => 'email', 'is_required' => '1'])],
			[$this->make_field(['id' => 9, 'audience_id' => 10, 'overrides_field_id' => '1', 'field_key' => 'email', 'is_hidden' => '1'])]
		);

		$this->assertSame([], CustomFieldReader::get_by_audience_with_parents(10), 'A required field hides too.');

		$resolved = CustomFieldReader::resolve(10);
		$this->assertCount(1, $resolved);
		$this->assertSame('1', $resolved[0]->is_hidden);
	}

	/**
	 * A change pointing at a field the audience does not inherit changes
	 * nothing, and an older per-audience copy stays beside the field it
	 * repeats, as before #2502.
	 */
	public function test_a_stray_change_is_ignored_and_an_older_copy_is_kept(): void {
		$audience = $this->make_audience(10, 'Kitchen', null);
		$this->wpdb->shouldReceive('get_row')->andReturn($audience);
		$this->wpdb->shouldReceive('get_results')->andReturn(
			[$this->make_field(['id' => 1, 'audience_id' => 0, 'field_key' => 'rf'])],
			[
				$this->make_field(['id' => 7, 'audience_id' => 10, 'overrides_field_id' => '99', 'field_key' => 'rf', 'field_label' => 'Stray']),
				$this->make_field(['id' => 8, 'audience_id' => 10, 'field_key' => 'rf', 'field_label' => 'Copy']),
			]
		);

		$result = CustomFieldReader::get_by_audience_with_parents(10);

		$this->assertSame([1, 8], array_map(fn($f) => (int) $f->id, $result));
		$this->assertNotContains('Stray', array_map(fn($f) => $f->field_label, $result));
	}

	public function test_audience_zero_reads_the_global_list_alone(): void {
		$this->wpdb->shouldReceive('get_results')->once()->andReturn(
			[$this->make_field(['id' => 1, 'audience_id' => 0, 'field_key' => 'nome'])]
		);

		$result = CustomFieldReader::get_by_audience_with_parents(0);

		$this->assertCount(1, $result);
		$this->assertSame(0, $result[0]->source_audience_id);
	}

	// ==================================================================
	// create()
	// ==================================================================

	public function test_create_inserts_field_and_returns_id(): void {
		$this->wpdb->insert_id = 42;

		// ensure_unique_key: no existing field with this key
		$this->wpdb->shouldReceive('get_var')->once()->andReturn(0);

		$this->wpdb->shouldReceive('insert')->once()->andReturn(1);

		$result = CustomFieldWriter::create([
			'audience_id'   => 10,
			'field_key'     => 'my_field',
			'field_label'   => 'My Field',
			'field_type'    => 'text',
			'is_required'   => 1,
			'is_active'     => 1,
		]);

		$this->assertSame(42, $result);
	}

	/**
	 * The writer refuses a binding to the login e-mail itself, so no caller
	 * besides the editor can write one either (#2242).
	 */
	public function test_create_refuses_a_binding_to_the_login_email(): void {
		$this->wpdb->shouldNotReceive('insert');

		$this->assertFalse(CustomFieldWriter::create([
			'audience_id'       => 10,
			'field_key'         => 'contact',
			'field_label'       => 'Contact',
			'field_profile_key' => 'user_email',
		]));
	}

	public function test_update_refuses_a_binding_to_the_login_email(): void {
		$this->wpdb->shouldNotReceive('update');

		$this->assertFalse(CustomFieldWriter::update(5, ['field_profile_key' => 'user_email']));
	}

	public function test_update_may_clear_a_binding(): void {
		$this->wpdb->shouldReceive('get_row')->andReturn(null);
		$this->wpdb->shouldReceive('update')->once()->andReturn(1);

		$this->assertTrue(CustomFieldWriter::update(5, ['field_profile_key' => null]));
	}

	public function test_create_returns_false_on_insert_failure(): void {
		// ensure_unique_key: no conflict
		$this->wpdb->shouldReceive('get_var')->once()->andReturn(0);

		$this->wpdb->shouldReceive('insert')->once()->andReturn(false);

		$result = CustomFieldWriter::create([
			'audience_id' => 10,
			'field_key'   => 'fail_field',
			'field_label' => 'Fail',
		]);

		$this->assertFalse($result);
	}

	public function test_create_uses_defaults_for_missing_fields(): void {
		$this->wpdb->insert_id = 1;

		// ensure_unique_key check
		$this->wpdb->shouldReceive('get_var')->once()->andReturn(0);

		$captured_data = null;
		$this->wpdb->shouldReceive('insert')->once()
			->andReturnUsing(function($table, $data) use (&$captured_data) {
				$captured_data = $data;
				return 1;
			});

		CustomFieldWriter::create([
			'audience_id' => 5,
			'field_key'   => 'test',
			'field_label' => 'Test',
		]);

		$this->assertNotNull($captured_data);
		$this->assertSame(5, $captured_data['audience_id']);
		$this->assertSame('text', $captured_data['field_type']); // default
		$this->assertSame(0, $captured_data['sort_order']); // default
		$this->assertSame(0, $captured_data['is_required']); // default
		$this->assertSame(1, $captured_data['is_active']); // default
	}

	public function test_create_falls_back_to_text_for_invalid_field_type(): void {
		$this->wpdb->insert_id = 1;

		$this->wpdb->shouldReceive('get_var')->once()->andReturn(0);

		$captured_data = null;
		$this->wpdb->shouldReceive('insert')->once()
			->andReturnUsing(function($table, $data) use (&$captured_data) {
				$captured_data = $data;
				return 1;
			});

		CustomFieldWriter::create([
			'audience_id' => 5,
			'field_key'   => 'test',
			'field_label' => 'Test',
			'field_type'  => 'invalid_type',
		]);

		$this->assertSame('text', $captured_data['field_type']);
	}

	public function test_create_encodes_array_field_options_as_json(): void {
		$this->wpdb->insert_id = 1;

		$this->wpdb->shouldReceive('get_var')->once()->andReturn(0);

		$captured_data = null;
		$this->wpdb->shouldReceive('insert')->once()
			->andReturnUsing(function($table, $data) use (&$captured_data) {
				$captured_data = $data;
				return 1;
			});

		$options = ['choices' => ['A', 'B', 'C']];
		CustomFieldWriter::create([
			'audience_id'   => 5,
			'field_key'     => 'select_field',
			'field_label'   => 'Select',
			'field_type'    => 'select',
			'field_options' => $options,
		]);

		$this->assertSame(json_encode($options), $captured_data['field_options']);
	}

	public function test_create_keeps_string_field_options_as_is(): void {
		$this->wpdb->insert_id = 1;

		$this->wpdb->shouldReceive('get_var')->once()->andReturn(0);

		$captured_data = null;
		$this->wpdb->shouldReceive('insert')->once()
			->andReturnUsing(function($table, $data) use (&$captured_data) {
				$captured_data = $data;
				return 1;
			});

		$options_json = '{"choices":["X","Y"]}';
		CustomFieldWriter::create([
			'audience_id'   => 5,
			'field_key'     => 'select_field',
			'field_label'   => 'Select',
			'field_type'    => 'select',
			'field_options' => $options_json,
		]);

		$this->assertSame($options_json, $captured_data['field_options']);
	}

	public function test_create_auto_generates_field_key_from_label_when_empty(): void {
		$this->wpdb->insert_id = 1;

		// ensure_unique_key check
		$this->wpdb->shouldReceive('get_var')->once()->andReturn(0);

		$captured_data = null;
		$this->wpdb->shouldReceive('insert')->once()
			->andReturnUsing(function($table, $data) use (&$captured_data) {
				$captured_data = $data;
				return 1;
			});

		CustomFieldWriter::create([
			'audience_id' => 5,
			'field_label' => 'My Test Label',
		]);

		// field_key should be auto-generated (sanitize_key applied to generated key)
		$this->assertNotEmpty($captured_data['field_key']);
	}

	// ==================================================================
	// update()
	// ==================================================================

	public function test_update_returns_true_on_success(): void {
		$this->wpdb->shouldReceive('update')->once()->andReturn(1);

		$result = CustomFieldWriter::update(5, [
			'field_label' => 'Updated Label',
		]);

		$this->assertTrue($result);
	}

	public function test_update_returns_false_on_failure(): void {
		$this->wpdb->shouldReceive('update')->once()->andReturn(false);

		$result = CustomFieldWriter::update(5, [
			'field_label' => 'Updated Label',
		]);

		$this->assertFalse($result);
	}

	public function test_update_returns_false_when_data_is_empty(): void {
		// No wpdb calls should happen
		$this->wpdb->shouldNotReceive('update');

		$result = CustomFieldWriter::update(5, []);

		$this->assertFalse($result);
	}

	// ------------------------------------------------------------------
	// #1509: is_sensitive is a one-way door.
	//
	// Turning it ON is how an administrator starts protecting a field and must
	// stay possible. Turning it OFF does not un-encrypt anything -- it abandons
	// the ciphertext already stored, which then reaches a CSV, a record and the
	// public verification page as the person's CPF. So the demotion is dropped.
	// ------------------------------------------------------------------

	public function test_update_refuses_to_clear_is_sensitive_but_applies_the_rest(): void {
		// The stored row HAS the flag set, which is what makes this a demotion.
		$this->wpdb->shouldReceive('get_row')->andReturn(
			(object) array( 'id' => 5, 'field_key' => 'cpf', 'is_sensitive' => 1 )
		);

		// The write must happen -- and without `is_sensitive` in it.
		$this->wpdb->shouldReceive('update')
			->once()
			->with(
				Mockery::any(),
				Mockery::on(
					static function ( $data ) {
						return is_array( $data )
							&& ! array_key_exists( 'is_sensitive', $data )
							&& 'Renamed' === ( $data['field_label'] ?? null );
					}
				),
				Mockery::any(),
				Mockery::any(),
				Mockery::any()
			)
			->andReturn( 1 );

		$result = CustomFieldWriter::update(
			5,
			array(
				'is_sensitive' => 0,
				'field_label'  => 'Renamed',
			)
		);

		$this->assertTrue( $result, "The operator's other edits must still land; only the demotion is dropped." );
	}

	public function test_update_still_allows_setting_is_sensitive(): void {
		// Promotion, not demotion: nothing is dropped. The stored row is read
		// for the answer lock (#2242), and nobody answered this field.
		$this->wpdb->shouldReceive('get_row')->andReturn($this->make_field(array('id' => 5, 'is_sensitive' => 0)));
		$this->wpdb->shouldReceive('update')
			->once()
			->with(
				Mockery::any(),
				Mockery::on(
					static function ( $data ) {
						return is_array( $data ) && 1 === ( $data['is_sensitive'] ?? null );
					}
				),
				Mockery::any(),
				Mockery::any(),
				Mockery::any()
			)
			->andReturn( 1 );

		$this->assertTrue( CustomFieldWriter::update( 5, array( 'is_sensitive' => 1 ) ) );
	}

	public function test_update_does_not_treat_an_already_unset_flag_as_a_demotion(): void {
		// The stored row does NOT have it set, so writing 0 asks for nothing new
		// and must not be reported as a refusal.
		$this->wpdb->shouldReceive('get_row')->andReturn(
			(object) array( 'id' => 5, 'field_key' => 'hobby', 'is_sensitive' => 0 )
		);

		$this->wpdb->shouldReceive('update')
			->once()
			->with(
				Mockery::any(),
				Mockery::on(
					static function ( $data ) {
						return is_array( $data ) && array_key_exists( 'is_sensitive', $data );
					}
				),
				Mockery::any(),
				Mockery::any(),
				Mockery::any()
			)
			->andReturn( 1 );

		$this->assertTrue( CustomFieldWriter::update( 5, array( 'is_sensitive' => 0 ) ) );
	}

	public function test_update_reports_success_when_the_demotion_was_the_only_change(): void {
		$this->wpdb->shouldReceive('get_row')->andReturn(
			(object) array( 'id' => 5, 'field_key' => 'cpf', 'is_sensitive' => 1 )
		);

		// Nothing left to write, so no query -- and not a failure either: every
		// key the caller is allowed to change is already in the state it asked for.
		$this->wpdb->shouldNotReceive('update');

		$this->assertTrue( CustomFieldWriter::update( 5, array( 'is_sensitive' => 0 ) ) );
	}

	public function test_update_strips_id_and_created_at(): void {
		// Passing only 'id' and 'created_at' should result in empty update data
		$this->wpdb->shouldNotReceive('update');

		$result = CustomFieldWriter::update(5, [
			'id'         => 99,
			'created_at' => '2025-01-01',
		]);

		$this->assertFalse($result);
	}

	public function test_update_clears_cache_after_success(): void {
		$this->wpdb->shouldReceive('update')->once()->andReturn(1);

		// Verify cache is cleared by checking wp_cache_delete is called
		// (it's already stubbed to return true, but we can verify the call happens)
		Functions\when('wp_cache_delete')->alias(function($key, $group) {
			// Ensure it is called with the right key
			$this->assertSame("id_5", $key);
			$this->assertSame('ffc_custom_fields', $group);
			return true;
		});

		CustomFieldWriter::update(5, ['field_label' => 'Updated']);
	}

	public function test_update_ignores_unknown_fields(): void {
		// Only known fields should be passed to wpdb->update
		$captured_data = null;
		$this->wpdb->shouldReceive('update')->once()
			->andReturnUsing(function($table, $data) use (&$captured_data) {
				$captured_data = $data;
				return 1;
			});

		CustomFieldWriter::update(5, [
			'field_label'   => 'Valid',
			'unknown_field' => 'should be ignored',
		]);

		$this->assertArrayHasKey('field_label', $captured_data);
		$this->assertArrayNotHasKey('unknown_field', $captured_data);
	}

	public function test_update_falls_back_to_text_for_invalid_field_type(): void {
		$this->wpdb->shouldReceive('get_row')->andReturn($this->make_field(array('id' => 5)));
		$captured_data = null;
		$this->wpdb->shouldReceive('update')->once()
			->andReturnUsing(function($table, $data) use (&$captured_data) {
				$captured_data = $data;
				return 1;
			});

		CustomFieldWriter::update(5, [
			'field_type' => 'bogus_type',
		]);

		$this->assertSame('text', $captured_data['field_type']);
	}

	public function test_update_encodes_array_options_as_json(): void {
		$captured_data = null;
		$this->wpdb->shouldReceive('update')->once()
			->andReturnUsing(function($table, $data) use (&$captured_data) {
				$captured_data = $data;
				return 1;
			});

		$rules = ['min_length' => 5, 'max_length' => 100];
		CustomFieldWriter::update(5, [
			'validation_rules' => $rules,
		]);

		$this->assertSame(json_encode($rules), $captured_data['validation_rules']);
	}

	// ==================================================================
	// delete()
	// ==================================================================

	public function test_delete_returns_true_on_success(): void {
		// delete() now performs a standard-source guard via get_by_id.
		$this->wpdb->shouldReceive('get_row')->andReturn($this->make_field([
			'id'           => 5,
			'field_source' => 'custom',
		]));
		$this->wpdb->shouldReceive('delete')->once()
			->with('wp_ffc_custom_fields', ['id' => 5], ['%d'])
			->andReturn(1);
		// The audiences' changes to the field go with it (#2502).
		$this->wpdb->shouldReceive('delete')->once()
			->with('wp_ffc_custom_fields', ['overrides_field_id' => 5], ['%d'])
			->andReturn(2);

		$result = CustomFieldWriter::delete(5);

		$this->assertTrue($result);
	}

	public function test_delete_returns_false_on_failure(): void {
		$this->wpdb->shouldReceive('get_row')->andReturn($this->make_field([
			'id'           => 5,
			'field_source' => 'custom',
		]));
		$this->wpdb->shouldReceive('delete')->once()->andReturn(false);

		$result = CustomFieldWriter::delete(5);

		$this->assertFalse($result);
	}

	public function test_delete_clears_cache(): void {
		$this->wpdb->shouldReceive('get_row')->andReturn($this->make_field([
			'id'           => 5,
			'field_source' => 'custom',
		]));
		$this->wpdb->shouldReceive('delete')->twice()->andReturn(1);

		$cache_deleted = false;
		Functions\when('wp_cache_delete')->alias(function($key, $group) use (&$cache_deleted) {
			if ($key === 'id_5' && $group === 'ffc_custom_fields') {
				$cache_deleted = true;
			}
			return true;
		});

		CustomFieldWriter::delete(5);

		$this->assertTrue($cache_deleted);
	}

	public function test_delete_refuses_to_delete_standard_field(): void {
		$this->wpdb->shouldReceive('get_row')->andReturn($this->make_field([
			'id'           => 99,
			'field_source' => 'standard',
		]));
		// delete() should short-circuit before calling $wpdb->delete.
		$this->wpdb->shouldNotReceive('delete');

		$result = CustomFieldWriter::delete(99);

		$this->assertFalse($result);
	}

	// ==================================================================
	// count_by_audience()
	// ==================================================================

	public function test_count_by_audience_returns_count_active_only(): void {
		$this->wpdb->shouldReceive('prepare')->once()->andReturn('QUERY');
		$this->wpdb->shouldReceive('get_var')->once()->andReturn('5');

		$result = CustomFieldReader::count_by_audience(10);

		$this->assertSame(5, $result);
	}

	public function test_count_by_audience_returns_count_all(): void {
		$this->wpdb->shouldReceive('prepare')->once()->andReturn('QUERY');
		$this->wpdb->shouldReceive('get_var')->once()->andReturn('8');

		$result = CustomFieldReader::count_by_audience(10, false);

		$this->assertSame(8, $result);
	}

	public function test_count_by_audience_returns_zero_when_no_fields(): void {
		$this->wpdb->shouldReceive('prepare')->once()->andReturn('QUERY');
		$this->wpdb->shouldReceive('get_var')->once()->andReturn(null);

		$result = CustomFieldReader::count_by_audience(10);

		$this->assertSame(0, $result);
	}

	public function test_count_by_audience_active_only_includes_active_clause(): void {
		$captured_query = '';
		$this->wpdb->shouldReceive('prepare')->once()->andReturnUsing(function() use (&$captured_query) {
			$captured_query = func_get_args()[0];
			return 'QUERY';
		});
		$this->wpdb->shouldReceive('get_var')->once()->andReturn('0');

		CustomFieldReader::count_by_audience(10, true);

		$this->assertStringContainsString('is_active = 1', $captured_query);
	}

	public function test_count_by_audience_not_active_only_excludes_active_clause(): void {
		$captured_query = '';
		$this->wpdb->shouldReceive('prepare')->once()->andReturnUsing(function() use (&$captured_query) {
			$captured_query = func_get_args()[0];
			return 'QUERY';
		});
		$this->wpdb->shouldReceive('get_var')->once()->andReturn('0');

		CustomFieldReader::count_by_audience(10, false);

		$this->assertStringNotContainsString('is_active = 1', $captured_query);
	}

	// ==================================================================
	// get_user_data()
	// ==================================================================

	public function test_get_user_data_returns_array_from_meta(): void {
		$meta_data = ['field_1' => 'value1', 'field_2' => 'value2'];

		Functions\when('get_user_meta')->justReturn($meta_data);

		$result = CustomFieldReader::get_user_data(42);

		$this->assertSame($meta_data, $result);
	}

	public function test_get_user_data_returns_empty_array_when_no_meta(): void {
		Functions\when('get_user_meta')->justReturn('');

		$result = CustomFieldReader::get_user_data(42);

		$this->assertSame([], $result);
	}

	public function test_get_user_data_returns_empty_array_when_meta_is_not_array(): void {
		Functions\when('get_user_meta')->justReturn('not_an_array');

		$result = CustomFieldReader::get_user_data(42);

		$this->assertSame([], $result);
	}

	public function test_get_user_data_returns_empty_array_when_meta_is_null(): void {
		Functions\when('get_user_meta')->justReturn(null);

		$result = CustomFieldReader::get_user_data(42);

		$this->assertSame([], $result);
	}

	// ==================================================================
	// save_user_data()
	// ==================================================================

	public function test_save_user_data_merges_with_existing_data(): void {
		$existing = ['field_1' => 'old_value'];

		Functions\when('get_user_meta')->justReturn($existing);

		$captured_args = null;
		Functions\when('update_user_meta')->alias(function() use (&$captured_args) {
			$captured_args = func_get_args();
			return true;
		});

		CustomFieldWriter::save_user_data(42, ['field_2' => 'new_value']);

		$this->assertNotNull($captured_args);
		$this->assertSame(42, $captured_args[0]); // user_id
		$this->assertSame('ffc_custom_fields_data', $captured_args[1]); // meta key
		// Merged data
		$this->assertSame(['field_1' => 'old_value', 'field_2' => 'new_value'], $captured_args[2]);
	}

	public function test_save_user_data_overwrites_existing_keys(): void {
		$existing = ['field_1' => 'old_value'];

		Functions\when('get_user_meta')->justReturn($existing);

		$captured_args = null;
		Functions\when('update_user_meta')->alias(function() use (&$captured_args) {
			$captured_args = func_get_args();
			return true;
		});

		CustomFieldWriter::save_user_data(42, ['field_1' => 'updated_value']);

		$this->assertSame('updated_value', $captured_args[2]['field_1']);
	}

	public function test_save_user_data_returns_true_on_success(): void {
		Functions\when('get_user_meta')->justReturn([]);
		Functions\when('update_user_meta')->justReturn(true);

		$result = CustomFieldWriter::save_user_data(42, ['field_1' => 'val']);

		$this->assertTrue($result);
	}

	public function test_save_user_data_returns_false_on_failure(): void {
		Functions\when('get_user_meta')->justReturn([]);
		Functions\when('update_user_meta')->justReturn(false);

		$result = CustomFieldWriter::save_user_data(42, ['field_1' => 'val']);

		$this->assertFalse($result);
	}

	// ==================================================================
	// get_all_for_user()
	// ==================================================================

	public function test_get_all_for_user_returns_empty_when_no_audiences(): void {
		// AudienceReader::get_user_audiences returns empty
		$this->wpdb->shouldReceive('get_results')->andReturn([]);

		$result = CustomFieldReader::get_all_for_user(42);

		$this->assertSame([], $result);
	}

	/**
	 * Wire $wpdb as a tiny store over audiences, memberships and fields, with
	 * a working object cache, and count every read that reaches it.
	 *
	 * @param array<int, object>    $audiences Audiences by id.
	 * @param list<int>             $members   The user's direct memberships, in order.
	 * @param list<object>          $fields    Field rows.
	 * @param array<string, int>    $calls     Read counter, by method.
	 */
	private function wire_store(array $audiences, array $members, array $fields, array &$calls): void {
		$cache = array();
		Functions\when('wp_cache_get')->alias(static function ($key, $group = '') use (&$cache) {
			return $cache[$group . '|' . $key] ?? false;
		});
		Functions\when('wp_cache_set')->alias(static function ($key, $value, $group = '') use (&$cache) {
			$cache[$group . '|' . $key] = $value;
			return true;
		});

		$this->wpdb->shouldReceive('prepare')->andReturnUsing(static function (...$args) {
			$sql  = array_shift($args);
			$flat = 1 === count($args) && is_array($args[0]) ? $args[0] : $args;
			return array('sql' => $sql, 'args' => $flat);
		});
		$calls = array('get_results' => 0, 'get_row' => 0);
		$this->wpdb->shouldReceive('get_results')->andReturnUsing(static function ($q) use ($audiences, $members, $fields, &$calls) {
			++$calls['get_results'];
			$sql  = $q['sql'];
			$args = array_map('intval', array_slice($q['args'], 1));
			if (str_contains($sql, 'm.user_id = %d')) {
				return array_map(static fn($id) => clone $audiences[$id], $members);
			}
			if (str_contains($sql, 'WHERE id IN (')) {
				return array_values(array_map(static fn($id) => clone $audiences[$id], array_filter($args, static fn($id) => isset($audiences[$id]))));
			}
			if (str_contains($sql, 'WHERE audience_id IN (')) {
				$rows = array_values(array_filter($fields, static fn($f) => in_array((int) $f->audience_id, $args, true) && 1 === (int) $f->is_active));
				usort($rows, static fn($a, $b) => array((int) $a->audience_id, (int) $a->sort_order, (int) $a->id) <=> array((int) $b->audience_id, (int) $b->sort_order, (int) $b->id));
				return $rows;
			}
			if (str_contains($sql, 'WHERE audience_id = %d')) {
				return array_values(array_filter($fields, static fn($f) => (int) $f->audience_id === $args[0] && 1 === (int) $f->is_active));
			}
			throw new \RuntimeException('Unexpected get_results(): ' . $sql);
		});
		$this->wpdb->shouldReceive('get_row')->andReturnUsing(static function ($q) use ($audiences, &$calls) {
			++$calls['get_row'];
			$id = (int) ($q['args'][1] ?? 0);
			return isset($audiences[$id]) ? clone $audiences[$id] : null;
		});
	}

	public function test_get_all_for_user_returns_fields_from_user_audiences(): void {
		$calls = array();
		$this->wire_store(
			array(10 => $this->make_audience(10, 'Audience A', null)),
			array(10),
			array($this->make_field(['id' => 1, 'audience_id' => 10])),
			$calls
		);

		$result = CustomFieldReader::get_all_for_user(42);

		$this->assertCount(1, $result);
		$this->assertEquals(1, $result[0]->id);
	}

	public function test_get_all_for_user_deduplicates_fields_from_sibling_audiences(): void {
		// User belongs to two sibling audiences (20, 30) sharing parent (10).
		$calls = array();
		$this->wire_store(
			array(
				10 => $this->make_audience(10, 'Parent', null),
				20 => $this->make_audience(20, 'Sibling A', 10),
				30 => $this->make_audience(30, 'Sibling B', 10),
			),
			array(20, 30),
			array(
				$this->make_field(['id' => 100, 'audience_id' => 10]),
				$this->make_field(['id' => 200, 'audience_id' => 20]),
				$this->make_field(['id' => 300, 'audience_id' => 30]),
			),
			$calls
		);

		$result = CustomFieldReader::get_all_for_user(42);

		// The parent's field once, then each sibling's, in membership order.
		$this->assertSame(array(100, 200, 300), array_map(static fn($f) => (int) $f->id, $result));
	}

	/**
	 * The read every app screen makes (#3129): its query count does not grow
	 * with the memberships. Eight memberships across a three-level tree cost
	 * one memberships read, one ancestry read per level and one fields read;
	 * before, it was a fields read per membership and level plus an audience
	 * read per ancestor.
	 */
	public function test_get_all_for_user_reads_a_fixed_number_of_times_whatever_the_memberships(): void {
		$audiences = array(1 => $this->make_audience(1, 'Root', null));
		$fields    = array($this->make_field(['id' => 1, 'audience_id' => 1, 'field_key' => 'root']), $this->make_field(['id' => 2, 'audience_id' => 0, 'field_key' => 'global']));
		$members   = array();
		foreach (array(10, 20) as $mid) {
			$audiences[$mid] = $this->make_audience($mid, 'Mid ' . $mid, 1);
			$fields[]        = $this->make_field(['id' => 100 + $mid, 'audience_id' => $mid, 'field_key' => 'mid_' . $mid]);
			for ($leaf = 1; $leaf <= 4; $leaf++) {
				$id             = $mid + $leaf;
				$audiences[$id] = $this->make_audience($id, 'Leaf ' . $id, $mid);
				$fields[]       = $this->make_field(['id' => 1000 + $id, 'audience_id' => $id, 'field_key' => 'leaf_' . $id]);
				$members[]      = $id;
			}
		}
		$calls = array();
		$this->wire_store($audiences, $members, $fields, $calls);

		$result = CustomFieldReader::get_all_for_user(42);

		// 1 memberships + 2 ancestry levels + 1 fields = 4, against 26 field
		// reads and 12 audience reads for the same tree before #3129: the
		// membership read caches the leaves, so the ancestry walk starts above them.
		$this->assertSame(array('get_results' => 4, 'get_row' => 0), $calls);
		// Every field reached once: global, root, both mids and the eight leaves.
		$this->assertCount(12, $result);
		$this->assertCount(12, array_unique(array_map(static fn($f) => (int) $f->id, $result)));
	}

	/**
	 * A tree of 1 root, 2 mids and $leaves leaves under each, the user a
	 * member of every leaf, one field per audience plus a global one.
	 *
	 * @return array{0: array<int, object>, 1: list<int>, 2: list<object>}
	 */
	private function leaf_tree(int $leaves): array {
		$audiences = array(1 => $this->make_audience(1, 'Root', null));
		$fields    = array($this->make_field(['id' => 1, 'audience_id' => 1, 'field_key' => 'root']), $this->make_field(['id' => 2, 'audience_id' => 0, 'field_key' => 'global']));
		$members   = array();
		foreach (array(10, 20) as $mid) {
			$audiences[$mid] = $this->make_audience($mid, 'Mid ' . $mid, 1);
			$fields[]        = $this->make_field(['id' => 100 + $mid, 'audience_id' => $mid, 'field_key' => 'mid_' . $mid]);
			for ($leaf = 1; $leaf <= $leaves; $leaf++) {
				$id             = $mid + $leaf;
				$audiences[$id] = $this->make_audience($id, 'Leaf ' . $id, $mid);
				$fields[]       = $this->make_field(['id' => 1000 + $id, 'audience_id' => $id, 'field_key' => 'leaf_' . $id]);
				$members[]      = $id;
			}
		}
		return array($audiences, $members, $fields);
	}

	/**
	 * The dashboard's profile read (#3133): the read view costs the same
	 * queries for one membership per mid as for four, where it read each
	 * audience's fields and each ancestor's again per membership.
	 */
	public function test_profile_sections_read_a_fixed_number_of_times_whatever_the_memberships(): void {
		Functions\when('get_user_meta')->justReturn('');
		$counts = array();
		foreach (array(1, 4) as $leaves) {
			list($audiences, $members, $fields) = $this->leaf_tree($leaves);
			$calls                              = array();
			// A fresh double per tree: the first matching expectation wins.
			$GLOBALS['wpdb']             = Mockery::mock('wpdb');
			$GLOBALS['wpdb']->prefix     = 'wp_';
			$GLOBALS['wpdb']->last_error = '';
			$this->wpdb                  = $GLOBALS['wpdb'];
			$this->wire_store($audiences, $members, $fields, $calls);

			$sections = \FreeFormCertificate\Reregistration\ProfileCustomFields::sections(42);

			$this->assertCount(2 * $leaves, $sections, 'One section per membership.');
			// Every field drawn once across the sections: global, root, both mids and the leaves.
			$ids = array();
			foreach ($sections as $section) {
				$ids = array_merge($ids, array_column($section['fields'], 'id'));
			}
			$this->assertCount(4 + 2 * $leaves, array_unique($ids));
			$this->assertCount(count($ids), array_unique($ids));
			$counts[$leaves] = $calls;
		}
		$this->assertSame($counts[1], $counts[4], 'The read view costs the same whatever the memberships.');
		$this->assertSame(0, $counts[4]['get_row']);
	}

	/**
	 * The preload lives for one call: a later single-audience read queries
	 * again, so a write in between is never hidden behind it.
	 */
	public function test_the_preload_does_not_outlive_get_all_for_user(): void {
		$calls = array();
		$this->wire_store(
			array(10 => $this->make_audience(10, 'Audience A', null)),
			array(10),
			array($this->make_field(['id' => 1, 'audience_id' => 10])),
			$calls
		);
		CustomFieldReader::get_all_for_user(42);
		$before = $calls['get_results'];

		$this->assertCount(1, CustomFieldReader::get_by_audience(10));
		$this->assertSame($before + 1, $calls['get_results']);
	}

	// ==================================================================
	// deactivate() / reactivate()
	// ==================================================================

	public function test_deactivate_sets_is_active_to_zero(): void {
		$captured_data = null;
		$this->wpdb->shouldReceive('update')
			->once()
			->andReturnUsing(function($table, $data) use (&$captured_data) {
				$captured_data = $data;
				return 1;
			});

		CustomFieldWriter::deactivate(5);

		$this->assertSame(0, $captured_data['is_active']);
	}

	public function test_reactivate_sets_is_active_to_one(): void {
		$captured_data = null;
		$this->wpdb->shouldReceive('update')
			->once()
			->andReturnUsing(function($table, $data) use (&$captured_data) {
				$captured_data = $data;
				return 1;
			});

		CustomFieldWriter::reactivate(5);

		$this->assertSame(1, $captured_data['is_active']);
	}

	// ==================================================================
	// reorder()
	// ==================================================================

	public function test_reorder_updates_sort_order_for_each_field(): void {
		$call_count = 0;
		$this->wpdb->shouldReceive('update')
			->andReturnUsing(function($table, $data, $where) use (&$call_count) {
				$call_count++;
				return 1;
			});

		$result = CustomFieldWriter::reorder([10, 20, 30]);

		$this->assertTrue($result);
		$this->assertSame(3, $call_count);
	}

	// ==================================================================
	// Constants
	// ==================================================================

	public function test_field_types_constant_contains_expected_types(): void {
		$this->assertContains('text', CustomFieldReader::FIELD_TYPES);
		$this->assertContains('number', CustomFieldReader::FIELD_TYPES);
		$this->assertContains('date', CustomFieldReader::FIELD_TYPES);
		$this->assertContains('select', CustomFieldReader::FIELD_TYPES);
		$this->assertContains('dependent_select', CustomFieldReader::FIELD_TYPES);
		$this->assertContains('checkbox', CustomFieldReader::FIELD_TYPES);
		$this->assertContains('textarea', CustomFieldReader::FIELD_TYPES);
		$this->assertContains('working_hours', CustomFieldReader::FIELD_TYPES);
	}

	public function test_validation_formats_constant_contains_expected_formats(): void {
		$this->assertContains('cpf', CustomFieldReader::VALIDATION_FORMATS);
		$this->assertContains('email', CustomFieldReader::VALIDATION_FORMATS);
		$this->assertContains('phone', CustomFieldReader::VALIDATION_FORMATS);
		$this->assertContains('custom_regex', CustomFieldReader::VALIDATION_FORMATS);
	}

	public function test_user_meta_key_constant(): void {
		$this->assertSame('ffc_custom_fields_data', CustomFieldReader::USER_META_KEY);
	}

	// ==================================================================
	// get_user_field_value() / set_user_field_value()
	// ==================================================================

	public function test_set_user_field_value_saves_correct_key(): void {
		Functions\when('get_user_meta')->justReturn([]);

		$captured_data = null;
		Functions\when('update_user_meta')->alias(function() use (&$captured_data) {
			$captured_data = func_get_args();
			return true;
		});

		CustomFieldWriter::set_user_field_value(42, 7, 'my_value');

		$this->assertArrayHasKey('field_7', $captured_data[2]);
		$this->assertSame('my_value', $captured_data[2]['field_7']);
	}

	// ==================================================================
	// get_field_choices() / get_validation_rules()
	// ==================================================================

	public function test_get_field_choices_parses_json_string(): void {
		$field = $this->make_field([
			'field_options' => '{"choices":["Red","Green","Blue"]}',
		]);

		$choices = CustomFieldReader::get_field_choices($field);

		$this->assertSame(['Red', 'Green', 'Blue'], $choices);
	}

	public function test_get_field_choices_handles_array_options(): void {
		$field = $this->make_field([
			'field_options' => ['choices' => ['A', 'B']],
		]);

		$choices = CustomFieldReader::get_field_choices($field);

		$this->assertSame(['A', 'B'], $choices);
	}

	/**
	 * #1060 — `field_options` is admin-authored JSON, so a choice list can
	 * come back as ints. The validator compares the POSTed value against
	 * this list with a strict `in_array()`, so `[1, 2]` matched nothing
	 * and a legitimate selection was rejected as invalid.
	 */
	public function test_get_field_choices_returns_numeric_choices_as_strings(): void {
		$field = $this->make_field([
			'field_options' => '{"choices":[1,2,3]}',
		]);

		$choices = CustomFieldReader::get_field_choices($field);

		$this->assertSame(['1', '2', '3'], $choices);
		$this->assertTrue(in_array('2', $choices, true), 'A POSTed "2" must match the choice list strictly.');
	}

	/**
	 * #1060 — a nested value cannot be rendered: every consumer either
	 * `esc_attr()`s the entry or prints it. Dropping it keeps the
	 * declared `list<string>` true instead of merely asserted.
	 */
	public function test_get_field_choices_drops_non_scalar_entries(): void {
		$field = $this->make_field([
			'field_options' => ['choices' => ['A', ['nested'], 'B']],
		]);

		$choices = CustomFieldReader::get_field_choices($field);

		$this->assertSame(['A', 'B'], $choices);
	}

	public function test_get_field_choices_returns_empty_when_no_choices(): void {
		$field = $this->make_field(['field_options' => null]);

		$choices = CustomFieldReader::get_field_choices($field);

		$this->assertSame([], $choices);
	}

	public function test_get_validation_rules_parses_json_string(): void {
		$field = $this->make_field([
			'validation_rules' => '{"min_length":3,"max_length":50}',
		]);

		$rules = CustomFieldReader::get_validation_rules($field);

		$this->assertSame(3, $rules['min_length']);
		$this->assertSame(50, $rules['max_length']);
	}

	public function test_get_validation_rules_returns_empty_when_null(): void {
		$field = $this->make_field(['validation_rules' => null]);

		$rules = CustomFieldReader::get_validation_rules($field);

		$this->assertSame([], $rules);
	}

	public function test_get_validation_rules_handles_array_rules(): void {
		$field = $this->make_field([
			'validation_rules' => ['format' => 'email'],
		]);

		$rules = CustomFieldReader::get_validation_rules($field);

		$this->assertSame('email', $rules['format']);
	}

	// ==================================================================
	// get_dependent_choices()
	// ==================================================================

	public function test_get_dependent_choices_returns_groups(): void {
		$field = $this->make_field([
			'field_options' => '{"groups":{"Dept A":["Team 1","Team 2"],"Dept B":["Team 3"]}}',
		]);

		$groups = CustomFieldReader::get_dependent_choices($field);

		$this->assertArrayHasKey('Dept A', $groups);
		$this->assertSame(['Team 1', 'Team 2'], $groups['Dept A']);
		$this->assertSame(['Team 3'], $groups['Dept B']);
	}

	/**
	 * #1060 — same enforcement on the grouped variant: a group whose
	 * value is not a list is skipped, and its scalar children are
	 * normalised to strings for the strict comparison in the validator.
	 */
	public function test_get_dependent_choices_skips_malformed_groups_and_normalises_children(): void {
		$field = $this->make_field([
			'field_options' => '{"groups":{"Dept A":[1,2],"Dept B":"not-a-list","Dept C":["ok",{"x":1}]}}',
		]);

		$groups = CustomFieldReader::get_dependent_choices($field);

		$this->assertSame(['1', '2'], $groups['Dept A']);
		$this->assertArrayNotHasKey('Dept B', $groups);
		$this->assertSame(['ok'], $groups['Dept C']);
	}

	public function test_get_dependent_choices_returns_empty_when_no_groups(): void {
		$field = $this->make_field(['field_options' => '{}']);

		$groups = CustomFieldReader::get_dependent_choices($field);

		$this->assertSame([], $groups);
	}

	// ------------------------------------------------------------------
	// list_sensitive_field_keys() / existing_field_keys_for_audience() /
	// insert_row() — issue #340 centralization
	// ------------------------------------------------------------------

	public function test_list_sensitive_field_keys_returns_empty_when_table_missing(): void {
		$this->wpdb->shouldReceive( 'get_var' )->once()->andReturn( null );

		$this->assertSame( array(), CustomFieldReader::list_sensitive_field_keys() );
	}

	public function test_list_sensitive_field_keys_returns_keys_when_table_present(): void {
		$this->wpdb->shouldReceive( 'get_var' )->once()->andReturn( 'wp_ffc_custom_fields' );
		// Two get_col calls: SHOW COLUMNS guard (column exists) + the actual
		// SELECT DISTINCT field_key. Mock both in the order they fire.
		$this->wpdb->shouldReceive( 'get_col' )
			->twice()
			->andReturn( array( 'is_sensitive' ), array( 'cpf', 'rg', '' ) );

		$keys = CustomFieldReader::list_sensitive_field_keys();

		$this->assertSame( array( 'cpf', 'rg' ), $keys );
	}

	public function test_list_sensitive_field_keys_returns_empty_when_column_missing(): void {
		$this->wpdb->shouldReceive( 'get_var' )->once()->andReturn( 'wp_ffc_custom_fields' );
		// Pre-migration shape: SHOW COLUMNS LIKE 'is_sensitive' returns nothing.
		$this->wpdb->shouldReceive( 'get_col' )->once()->andReturn( array() );
		// The SELECT must not fire on the legacy schema.
		$this->wpdb->shouldNotReceive( 'get_results' );

		$this->assertSame( array(), CustomFieldReader::list_sensitive_field_keys() );
	}

	public function test_existing_field_keys_for_audience_returns_lookup_map(): void {
		$this->wpdb->shouldReceive( 'get_col' )->once()->andReturn( array( 'name', 'email' ) );

		$this->assertSame( array( 'name' => true, 'email' => true ), CustomFieldReader::existing_field_keys_for_audience( 5 ) );
	}

	public function test_existing_field_keys_for_audience_short_circuits_on_a_negative_id(): void {
		$this->wpdb->shouldNotReceive( 'get_col' );

		$this->assertSame( array(), CustomFieldReader::existing_field_keys_for_audience( -1 ) );
	}

	/**
	 * 0 is the global list every audience inherits (#2502): the seeder asks
	 * which standard keys it already carries.
	 */
	public function test_existing_field_keys_for_audience_reads_the_global_list(): void {
		$this->wpdb->shouldReceive( 'get_col' )->once()->andReturn( array( 'cpf', '' ) );

		$this->assertSame( array( 'cpf' => true ), CustomFieldReader::existing_field_keys_for_audience( 0 ) );
	}

	public function test_insert_row_returns_insert_id_on_success(): void {
		$this->wpdb->shouldReceive( 'insert' )->once()->andReturn( 1 );
		$this->wpdb->insert_id = 42;

		$this->assertSame( 42, CustomFieldWriter::insert_row( array( 'audience_id' => 5 ) ) );
	}

	public function test_insert_row_returns_false_on_failure(): void {
		$this->wpdb->shouldReceive( 'insert' )->once()->andReturn( false );

		$this->assertFalse( CustomFieldWriter::insert_row( array( 'audience_id' => 5 ) ) );
	}

	// ==================================================================
	// field_type_labels() — translated display map
	// ==================================================================

	public function test_field_type_labels_covers_exactly_the_supported_types(): void {
		Functions\when( '__' )->returnArg();

		$this->assertSame(
			CustomFieldReader::FIELD_TYPES,
			array_keys( CustomFieldReader::field_type_labels() ),
			'field_type_labels() must map every FIELD_TYPES slug (and no extras) so the select never renders a raw slug.'
		);
	}

	public function test_field_type_labels_are_non_empty_strings(): void {
		Functions\when( '__' )->returnArg();

		foreach ( CustomFieldReader::field_type_labels() as $slug => $label ) {
			$this->assertIsString( $label, "Label for '{$slug}' must be a string." );
			$this->assertNotSame( '', $label, "Label for '{$slug}' must not be empty." );
		}
	}

	// ==================================================================
	// Derived views of get_by_audience()
	// ==================================================================

	/**
	 * Fields of one audience, in sort order, spread over two groups.
	 *
	 * @return list<object>
	 */
	private function mixed_fields(): array {
		return array(
			$this->make_field( array( 'id' => 1, 'field_key' => 'name', 'field_group' => 'personal' ) ),
			$this->make_field( array( 'id' => 2, 'field_key' => 'cpf', 'field_group' => 'personal', 'is_sensitive' => 1, 'field_profile_key' => 'cpf' ) ),
			$this->make_field( array( 'id' => 3, 'field_key' => 'phone', 'field_group' => 'contact', 'field_profile_key' => 'phone' ) ),
			$this->make_field( array( 'id' => 4, 'field_key' => 'loose' ) ),
		);
	}

	public function test_get_by_audience_grouped_keeps_first_seen_group_order(): void {
		$this->wpdb->shouldReceive( 'get_results' )->once()->andReturn( $this->mixed_fields() );

		$grouped = CustomFieldReader::get_by_audience_grouped( 10 );

		$this->assertSame( array( 'personal', 'contact', '' ), array_keys( $grouped ) );
		$this->assertSame( array( 'name', 'cpf' ), array_column( $grouped['personal'], 'field_key' ) );
		$this->assertSame( array( 'loose' ), array_column( $grouped[''], 'field_key' ), 'A field without a group lands under the empty key.' );
	}

	// ==================================================================
	// get_by_key()
	// ==================================================================

	public function test_get_by_key_returns_the_row(): void {
		$field = $this->make_field( array( 'field_key' => 'cpf' ) );
		$this->wpdb->shouldReceive( 'prepare' )->once()
			->with( 'SELECT * FROM %i WHERE audience_id = %d AND field_key = %s LIMIT 1', 'wp_ffc_custom_fields', 10, 'cpf' )
			->andReturn( 'SQL' );
		$this->wpdb->shouldReceive( 'get_row' )->once()->with( 'SQL' )->andReturn( $field );

		$this->assertSame( $field, CustomFieldReader::get_by_key( 10, 'cpf' ) );
	}

	public function test_get_by_key_returns_null_when_absent(): void {
		$this->wpdb->shouldReceive( 'get_row' )->once()->andReturn( null );

		$this->assertNull( CustomFieldReader::get_by_key( 10, 'missing' ) );
	}

	// ==================================================================
	// standard_field_ids_with_label()
	// ==================================================================

	public function test_standard_field_ids_with_label_needs_a_key_and_labels(): void {
		$this->wpdb->shouldNotReceive( 'get_col' );

		$this->assertSame( array(), CustomFieldReader::standard_field_ids_with_label( '', array( 'CPF' ) ) );
		$this->assertSame( array(), CustomFieldReader::standard_field_ids_with_label( 'cpf', array() ) );
	}

	public function test_standard_field_ids_with_label_binds_every_label_and_drops_bad_ids(): void {
		$this->wpdb->shouldReceive( 'prepare' )->once()
			->with(
				"SELECT id FROM %i WHERE field_source = 'standard' AND field_key = %s AND field_label IN ( %s, %s )",
				array( 'wp_ffc_custom_fields', 'cpf', 'CPF', 'CPF/RF' )
			)
			->andReturn( 'SQL' );
		$this->wpdb->shouldReceive( 'get_col' )->once()->with( 'SQL' )->andReturn( array( '7', 'x', '0', 9 ) );

		$this->assertSame( array( 7, 9 ), CustomFieldReader::standard_field_ids_with_label( 'cpf', array( 'a' => 'CPF', 'b' => 'CPF/RF' ) ) );
	}

	public function test_standard_field_ids_with_label_survives_a_failed_query(): void {
		$this->wpdb->shouldReceive( 'get_col' )->once()->andReturn( null );

		$this->assertSame( array(), CustomFieldReader::standard_field_ids_with_label( 'cpf', array( 'CPF' ) ) );
	}

	// ==================================================================
	// Answer lock (#2242)
	// ==================================================================

	/**
	 * A field somebody answered: the submissions read finds its key.
	 */
	private function answered_field( int $id ): object {
		$field = $this->make_field(array('id' => $id, 'field_key' => 'answered_' . $id, 'field_type' => 'text', 'is_sensitive' => 0, 'field_profile_key' => null));
		$this->wpdb->shouldReceive('get_row')->andReturn($field);
		$this->wpdb->shouldReceive('get_var')->andReturn('1');
		return $field;
	}

	public function test_an_answered_field_keeps_key_type_sensitivity_and_binding(): void {
		$this->answered_field(71);
		$captured = null;
		$this->wpdb->shouldReceive('update')->once()->andReturnUsing(static function ($table, $data) use (&$captured) {
			$captured = $data;
			return 1;
		});

		$this->assertTrue(CustomFieldWriter::update(71, array(
			'field_label'       => 'Renamed',
			'field_key'         => 'other_key',
			'field_type'        => 'number',
			'is_sensitive'      => 1,
			'field_profile_key' => 'phone',
		)));

		$this->assertSame(array('field_label' => 'Renamed'), $captured, 'Only the label is written.');
	}

	public function test_an_answered_field_accepts_its_own_values_back(): void {
		// The editor posts the locked controls unchanged: nothing is refused.
		$this->answered_field(72);
		$captured = null;
		$this->wpdb->shouldReceive('update')->once()->andReturnUsing(static function ($table, $data) use (&$captured) {
			$captured = $data;
			return 1;
		});

		CustomFieldWriter::update(72, array('field_key' => 'answered_72', 'field_type' => 'text', 'is_sensitive' => 0, 'field_profile_key' => ''));

		$this->assertSame(array('field_key' => 'answered_72', 'field_type' => 'text', 'is_sensitive' => 0, 'field_profile_key' => ''), $captured);
	}

	public function test_an_unanswered_field_can_change_its_key(): void {
		$this->wpdb->shouldReceive('get_row')->andReturn($this->make_field(array('id' => 73, 'field_key' => 'old_key')));
		$captured = null;
		$this->wpdb->shouldReceive('update')->once()->andReturnUsing(static function ($table, $data) use (&$captured) {
			$captured = $data;
			return 1;
		});

		CustomFieldWriter::update(73, array('field_key' => 'new_key'));

		$this->assertSame('new_key', $captured['field_key']);
	}

	public function test_a_profile_answer_also_locks_the_field(): void {
		$this->wpdb->shouldReceive('get_row')->andReturn($this->make_field(array('id' => 74, 'field_key' => 'k74', 'field_type' => 'text')));
		$this->wpdb->shouldReceive('get_var')->andReturn(null);
		$args = null;
		Functions\when('get_users')->alias(static function ($query) use (&$args) {
			$args = $query;
			return array(9);
		});
		$this->wpdb->shouldNotReceive('update');

		$this->assertTrue(CustomFieldWriter::update(74, array('field_type' => 'number')), 'Nothing left to write is a success.');
		$this->assertSame('"field_74";', $args['meta_value']);
		$this->assertSame('LIKE', $args['meta_compare']);
	}

	public function test_an_answered_field_cannot_be_deleted(): void {
		$this->answered_field(75);
		$this->wpdb->shouldNotReceive('delete');

		$this->assertFalse(CustomFieldWriter::delete(75));
	}

	public function test_the_submissions_read_looks_for_the_key_as_a_json_key(): void {
		$sql = null;
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(static function ($query, ...$args) use (&$sql) {
			$sql = array($query, $args);
			return 'Q';
		});
		$this->wpdb->shouldReceive('get_var')->with('Q')->andReturn(null);

		$this->assertFalse(\FreeFormCertificate\Reregistration\CustomFieldReader::has_answers((object) array('id' => 76, 'field_key' => 'ramal')));
		$this->assertSame('SELECT 1 FROM %i WHERE data LIKE %s LIMIT 1', $sql[0]);
		$this->assertSame(array('wp_ffc_reregistration_submissions', '%"ramal":%'), $sql[1]);
	}
}
