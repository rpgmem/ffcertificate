<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Tests for FFC_Autoloader: namespace mapping, kebab-case conversion,
 * class file resolution, and debug helpers.
 *
 * The autoloader is a non-namespaced class (FFC_Autoloader), loaded
 * in bootstrap.php before tests run, so we test the already-registered
 * instance plus a fresh instance for isolated assertions.
 */
class AutoloaderTest extends TestCase {

	private \FFC_Autoloader $autoloader;

	protected function setUp(): void {
		parent::setUp();
		\Brain\Monkey\setUp();
		// Several methods this class reaches are deprecated (#2089) and emit
		// the notice; stub it so each test chooses the branch rather than
		// inheriting it from an earlier class.
		\Brain\Monkey\Functions\when( '_deprecated_function' )->justReturn( null );
		$this->autoloader = new \FFC_Autoloader( FFC_PLUGIN_DIR . 'includes' );
	}

	// ------------------------------------------------------------------
	// Helper: invoke private method via Reflection
	// ------------------------------------------------------------------

	protected function tearDown(): void {
		\Brain\Monkey\tearDown();
		parent::tearDown();
	}

	private function invoke_private( string $method, array $args = [] ) {
		$ref = new \ReflectionMethod( \FFC_Autoloader::class, $method );
		$ref->setAccessible( true );
		return $ref->invoke( $this->autoloader, ...$args );
	}

	// ==================================================================
	// to_kebab_case()
	// ==================================================================

	public function test_to_kebab_case_simple(): void {
		$this->assertSame( 'admin', $this->invoke_private( 'to_kebab_case', [ 'Admin' ] ) );
	}

	public function test_to_kebab_case_multi_word(): void {
		$this->assertSame( 'form-editor', $this->invoke_private( 'to_kebab_case', [ 'FormEditor' ] ) );
	}

	public function test_to_kebab_case_with_acronym_csv(): void {
		$result = $this->invoke_private( 'to_kebab_case', [ 'CsvExporter' ] );
		$this->assertSame( 'csv-exporter', $result );
	}

	public function test_to_kebab_case_with_acronym_rest(): void {
		$result = $this->invoke_private( 'to_kebab_case', [ 'RestController' ] );
		$this->assertSame( 'rest-controller', $result );
	}

	public function test_to_kebab_case_with_acronym_cpt(): void {
		$result = $this->invoke_private( 'to_kebab_case', [ 'SelfSchedulingCPT' ] );
		$this->assertStringContainsString( 'cpt', $result );
	}

	public function test_to_kebab_case_with_acronym_pdf(): void {
		$result = $this->invoke_private( 'to_kebab_case', [ 'PdfGenerator' ] );
		$this->assertSame( 'pdf-generator', $result );
	}

	// ==================================================================
	// get_possible_filenames()
	// ==================================================================

	public function test_get_possible_filenames_standard_class(): void {
		$filenames = $this->invoke_private( 'get_possible_filenames', [ 'Admin' ] );

		$this->assertSame( [ 'class-ffc-admin.php' ], $filenames, 'A class has one file name, and no fallback (#2990).' );
	}

	public function test_get_possible_filenames_self_scheduling_class_has_no_module_prefix(): void {
		$filenames = $this->invoke_private( 'get_possible_filenames', [ 'AppointmentHandler' ] );

		$this->assertSame( [ 'class-ffc-appointment-handler.php' ], $filenames );
	}

	public function test_get_possible_filenames_interface(): void {
		$filenames = $this->invoke_private( 'get_possible_filenames', [ 'MigrationStrategyInterface' ] );

		$this->assertSame(
			[ 'class-ffc-migration-strategy-interface.php', 'interface-ffc-migration-strategy-interface.php' ],
			$filenames
		);
	}

	// ==================================================================
	// get_namespace_map()
	// ==================================================================

	// ==================================================================
	// find_class_file()
	// ==================================================================

	public function test_find_class_file_admin(): void {
		$file = $this->invoke_private( 'find_class_file', [ 'Admin\\Admin' ] );
		$this->assertNotNull( $file );
		$this->assertStringEndsWith( 'class-ffc-admin.php', $file );
	}

	public function test_find_class_file_encryption(): void {
		$file = $this->invoke_private( 'find_class_file', [ 'Core\\Encryption' ] );
		$this->assertNotNull( $file );
		$this->assertStringEndsWith( 'class-ffc-encryption.php', $file );
	}

	public function test_find_class_file_geofence(): void {
		$file = $this->invoke_private( 'find_class_file', [ 'Security\\Geofence' ] );
		$this->assertNotNull( $file );
		$this->assertStringEndsWith( 'class-ffc-geofence.php', $file );
	}

	public function test_find_class_file_self_scheduling_appointment(): void {
		$file = $this->invoke_private( 'find_class_file', [ 'SelfScheduling\\AppointmentHandler' ] );
		$this->assertNotNull( $file );
		$this->assertStringEndsWith( 'class-ffc-appointment-handler.php', $file );
	}

	public function test_find_class_file_repository(): void {
		$file = $this->invoke_private( 'find_class_file', [ 'Repositories\\AbstractRepository' ] );
		$this->assertNotNull( $file );
		$this->assertStringEndsWith( 'class-ffc-abstract-repository.php', $file );
	}

	public function test_find_class_file_unknown_returns_null(): void {
		$file = $this->invoke_private( 'find_class_file', [ 'Nonexistent\\FakeClass' ] );
		$this->assertNull( $file );
	}

	// ==================================================================
	// autoload() — does not load classes outside our namespace
	// ==================================================================

	public function test_autoload_ignores_foreign_namespace(): void {
		// #1030: there is genuinely no side effect to observe here — the point
		// is that the autoloader declines. Assert the class was NOT declared,
		// which is what "ignored" means and what a wrongly-greedy autoloader
		// would break.
		$this->autoloader->autoload( 'Some\\Other\\Namespace\\Class' );

		$this->assertFalse( class_exists( 'Some\\Other\\Namespace\\Class', false ) );
	}

	// ==================================================================
	// debug_class_mapping()
	// ==================================================================

	// ==================================================================
	// register() — integration test
	// ==================================================================

	public function test_register_makes_autoloader_available(): void {
		$this->assertTrue( class_exists( 'FreeFormCertificate\\Core\\Encryption' ) );
	}

	public function test_register_loads_self_scheduling_classes(): void {
		$this->assertTrue( class_exists( 'FreeFormCertificate\\SelfScheduling\\SelfSchedulingActivator' ) );
	}

	public function test_register_loads_migration_strategy_interface(): void {
		$this->assertTrue( interface_exists( 'FreeFormCertificate\\Migrations\\Strategies\\MigrationStrategyInterface' ) );
	}

	/**
	 * The prefixed QR encoder under libs/php/chillerlan/ loads through the
	 * plugin's autoloader, both of its packages (#3327).
	 */
	public function test_autoload_resolves_the_vendored_encoder_under_libs(): void {
		$names = array(
			'FreeFormCertificate\\Vendor\\chillerlan\\QRCode\\Common\\GenericGFPoly',
			'FreeFormCertificate\\Vendor\\chillerlan\\Settings\\SettingsContainerInterface',
		);
		foreach ( $names as $name ) {
			$this->autoloader->autoload( $name );
			$this->assertTrue( class_exists( $name, false ) || interface_exists( $name, false ), $name );
		}
	}
}
