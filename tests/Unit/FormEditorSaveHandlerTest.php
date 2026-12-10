<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use FreeFormCertificate\Tests\Support\FakeCredentials;
use FreeFormCertificate\Tests\Support\FormSubmissionCountWpdb;
use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use FreeFormCertificate\Admin\FormEditorSaveHandler;
use FreeFormCertificate\Admin\FormEditorSaveValidator;

/**
 * Tests for FormEditorSaveHandler: geofence validation logic.
 *
 * Uses Reflection to access private methods for testing pure business logic.
 *
 * @covers \FreeFormCertificate\Admin\FormEditorSaveValidator
 * @covers \FreeFormCertificate\Admin\FormEditorSaveHandler
 */
class FormEditorSaveHandlerTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/** @var FormEditorSaveHandler */
	private $handler;

	/** @var FormEditorSaveValidator */
	private $validator;

	/**
	 * Validation methods moved to FormEditorSaveValidator in the #591 phase-3
	 * split — invoke() reflects these on $this->validator.
	 *
	 * @var array<int, string>
	 */
	/**
	 * The required tags a form is saved against unless a test asks otherwise:
	 * the three the defaults start from, without {{schedule}}.
	 */
	private const REQUIRED_TAGS_SETTINGS = array(
		'required_certificate_tags' => "{{auth_code}}\n{{name}}\n{{cpf_rf}}",
		'required_form_fields'      => array(
			'name'   => array( 'name' => 'name', 'label' => 'Name', 'type' => 'text' ),
			'email'  => array( 'name' => 'email', 'label' => 'Email', 'type' => 'email' ),
			'cpf_rf' => array( 'name' => 'cpf_rf', 'label' => 'CPF/RF', 'type' => 'text' ),
		),
	);

	private $validator_methods = array(
		'missing_required_tags',
		'validate_geofence_config',
		'geofence_message_errors',
		'geofence_error_tab_keys',
		'validate_areas_format',
	);

	protected function setUp(): void {
		parent::setUp();
		FormSubmissionCountWpdb::install();
		Monkey\setUp();
		// SettingsReader reads the required certificate tags (#1734).
		Functions\when( 'get_option' )->alias( static fn( $key ) => 'ffc_settings' === $key ? self::REQUIRED_TAGS_SETTINGS : array() );
		// The background colour is normalised on save; null falls back to white.
		Functions\when( 'sanitize_hex_color' )->justReturn( null );
		Functions\when( 'wp_admin_notice' )->alias(
			static function ( $message, $args = array() ) {
				$ffc_type = isset( $args['type'] ) ? $args['type'] : 'info';
				$ffc_cls  = 'notice notice-' . $ffc_type;
				if ( ! empty( $args['dismissible'] ) ) { $ffc_cls .= ' is-dismissible'; }
				if ( ! empty( $args['additional_classes'] ) ) { $ffc_cls .= ' ' . implode( ' ', $args['additional_classes'] ); }
				$ffc_wrap = ! array_key_exists( 'paragraph_wrap', $args ) || $args['paragraph_wrap'];
				echo '<div class="' . $ffc_cls . '">' . ( $ffc_wrap ? '<p>' . $message . '</p>' : $message ) . '</div>';
			}
		);

		// pcov does not record lines for files first autoloaded mid-test-method,
		// so the handler + extracted validator coverage would attribute to nothing.
		// Preload both classes here so pcov attributes their lines to this test.
		class_exists( '\\FreeFormCertificate\\Admin\\FormEditorSaveHandler' );
		class_exists( '\\FreeFormCertificate\\Admin\\FormEditorSaveValidator' );

		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_key' )->alias( function ( $key ) {
			return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) );
		} );

		// Default: no per-form geofence config. Tests that exercise the
		// Event Schedule → {{schedule}} required-tag gate override this.
		Functions\when( 'get_post_meta' )->justReturn( false );

		$this->handler   = new FormEditorSaveHandler();
		$this->validator = new FormEditorSaveValidator();
	}

	protected function tearDown(): void {
		FormSubmissionCountWpdb::restore();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Invoke a private method on FormEditorSaveHandler, or — for the
	 * validation methods moved to FormEditorSaveValidator (#591 phase-3) —
	 * on the validator instance.
	 */
	private function invoke( string $method, array $args = [] ) {
		$is_validator = in_array( $method, $this->validator_methods, true );
		$target       = $is_validator ? $this->validator : $this->handler;
		$class        = $is_validator ? FormEditorSaveValidator::class : FormEditorSaveHandler::class;
		$ref          = new \ReflectionMethod( $class, $method );
		$ref->setAccessible( true );
		return $ref->invokeArgs( $target, $args );
	}

	/**
	 * Invoke a private static method on FormEditorSaveHandler.
	 */
	private function invoke_static( string $method, array $args = [] ) {
		$ref = new \ReflectionMethod( FormEditorSaveHandler::class, $method );
		$ref->setAccessible( true );
		return $ref->invokeArgs( null, $args );
	}

	// ==================================================================
	// validate_geofence_config()
	// ==================================================================

	// ==================================================================
	// save_* meta writers — untyped request input (#1084)
	// ==================================================================

	/**
	 * Capture what the save_* methods write, with the WP functions they
	 * reach stubbed. Returns [ meta_key => value ] plus the deletions.
	 *
	 * @param string $method Private method on the handler.
	 * @return array{written: array<string, mixed>, deleted: array<int, string>}
	 */
	private function capture_meta_writes( string $method ): array {
		$written = array();
		$deleted = array();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_textarea_field' )->returnArg();
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( 'wp_kses' )->returnArg();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'absint' )->alias( static fn( $v ): int => abs( (int) $v ) );
		Functions\when( 'update_post_meta' )->alias(
			static function ( $id, $key, $value ) use ( &$written ) {
				$written[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_post_meta' )->alias(
			static function ( $id, $key ) use ( &$deleted ) {
				$deleted[] = $key;
				return true;
			}
		);
		$transients = array();
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'set_transient' )->alias(
			static function ( $key, $value ) use ( &$transients ) {
				$transients[ $key ] = $value;
				return true;
			}
		);

		$this->invoke( $method, array( 100 ) );

		return array(
			'written'    => $written,
			'deleted'    => $deleted,
			'transients' => $transients,
		);
	}

	/**
	 * #1084 — behaviour preservation, not a fix: verified passing against
	 * the old code too. `empty( $string['label'] )` is silently true for an
	 * illegal offset, so the `empty()` chain already skipped a non-array
	 * row. The explicit `is_array()` guard states that precondition instead
	 * of inheriting it from that accident, and this test is what stops the
	 * skip from being lost when someone reorders the guards.
	 */
	public function test_saving_keeps_an_early_opening_made_today_and_clears_an_older_one(): void {
		// #2341: an opening made today is today's start; saving the form
		// must not close it again until the scheduled time.
		Functions\when( 'wp_date' )->alias( static fn( string $format, ?int $ts = null ) => gmdate( $format, $ts ?? time() ) );
		$opened = (string) time();
		Functions\when( 'get_post_meta' )->alias(
			static function ( $id, $key ) use ( &$opened ) {
				return '_ffc_csv_public_start_opened_at' === $key ? $opened : '';
			}
		);
		$deleted = array();
		Functions\when( 'delete_post_meta' )->alias(
			static function ( $id, $key ) use ( &$deleted ) {
				$deleted[] = $key;
				return true;
			}
		);

		$this->invoke( 'reset_operator_one_shot_meta', array( 100 ) );
		$this->assertNotContains( '_ffc_csv_public_start_opened_at', $deleted );
		$this->assertContains( '_ffc_csv_public_end_postponed_at', $deleted );

		$opened  = (string) ( time() - 2 * DAY_IN_SECONDS );
		$deleted = array();
		$this->invoke( 'reset_operator_one_shot_meta', array( 100 ) );
		$this->assertContains( '_ffc_csv_public_start_opened_at', $deleted );
		$this->assertContains( '_ffc_csv_public_start_opened_from', $deleted );
	}

	public function test_save_fields_meta_skips_rows_that_are_not_arrays(): void {
		$_POST['ffc_fields'] = array(
			array(
				'label' => 'Nome',
				'name'  => 'nome',
				'type'  => 'text',
			),
			'not-a-row',
		);

		$out = $this->capture_meta_writes( 'save_fields_meta' );
		unset( $_POST['ffc_fields'] );

		$fields = $out['written']['_ffc_form_fields'];
		$this->assertCount( 1, $fields );
		$this->assertSame( 'Nome', $fields[0]['label'] );
	}

	/**
	 * #1084 — a non-scalar field value used to be handed straight to the
	 * sanitiser. It is read typed now, so the row saves with an empty
	 * label instead of the literal `Array`.
	 */
	public function test_save_fields_meta_reads_a_non_scalar_value_as_empty(): void {
		$_POST['ffc_fields'] = array(
			array(
				'label' => array( 'a', 'b' ),
				'name'  => 'nome',
				'type'  => 'text',
			),
		);

		$out = $this->capture_meta_writes( 'save_fields_meta' );
		unset( $_POST['ffc_fields'] );

		$fields = $out['written']['_ffc_form_fields'];
		$this->assertCount( 1, $fields );
		$this->assertSame( '', $fields[0]['label'] );
		$this->assertSame( 'nome', $fields[0]['name'], 'The rest of the row still saves.' );
	}

	/**
	 * #1756 — a field the form already stores keeps its type, matched by
	 * name: the editor offers no type select, and an edited request cannot
	 * turn stored answers into another type. A new name takes the posted type.
	 */
	/**
	 * #2241 — once the form has submissions, a stored field keeps its tag:
	 * the rows hold its value under that name. Without submissions a rename
	 * goes through.
	 *
	 * @dataProvider provider_live_submissions
	 */
	public function test_save_fields_meta_keeps_a_stored_tag_once_the_form_has_submissions( int $live, string $expected ): void {
		FormSubmissionCountWpdb::restore();
		FormSubmissionCountWpdb::install( $live );
		Functions\when( 'get_post_meta' )->alias(
			static fn( $id, $key ) => '_ffc_form_fields' === $key ? array( array( 'name' => 'course', 'type' => 'text' ) ) : ''
		);
		$_POST['ffc_fields'] = array(
			array(
				'label'         => 'Course',
				'name'          => 'course_title',
				'original_name' => 'course',
				'type'          => 'text',
			),
		);

		$out = $this->capture_meta_writes( 'save_fields_meta' );
		unset( $_POST['ffc_fields'] );

		$this->assertSame( $expected, $out['written']['_ffc_form_fields'][0]['name'] );
	}

	/** @return array<string, array{int, string}> */
	public static function provider_live_submissions(): array {
		return array(
			'with submissions, the tag is kept' => array( 3, 'course' ),
			'without, a rename goes through'    => array( 0, 'course_title' ),
		);
	}

	public function test_save_fields_meta_keeps_the_stored_type_of_an_existing_field(): void {
		Functions\when( 'get_post_meta' )->alias(
			static fn( $id, $key ) => '_ffc_form_fields' === $key
				? array(
					array( 'name' => 'course', 'type' => 'radio' ),
					'not-a-row',
					array( 'type' => 'info' ),
				)
				: ''
		);
		$_POST['ffc_fields'] = array(
			array(
				'label' => 'Course',
				'name'  => 'course',
				'type'  => 'text',
			),
			array(
				'label' => 'Notes',
				'name'  => 'notes',
				'type'  => 'textarea',
			),
		);

		$out = $this->capture_meta_writes( 'save_fields_meta' );
		unset( $_POST['ffc_fields'] );

		$fields = $out['written']['_ffc_form_fields'];
		$this->assertSame( 'radio', $fields[0]['type'], 'The stored type wins over the posted one.' );
		$this->assertSame( 'textarea', $fields[1]['type'], 'A field the form does not store yet takes the posted type.' );
	}

	/**
	 * #1574 — a hidden field's value was never stored, so it always
	 * submitted an empty one. It is kept for that type only.
	 */
	public function test_save_fields_meta_stores_the_value_of_a_hidden_field_only(): void {
		$_POST['ffc_fields'] = array(
			array(
				'name'          => 'turma',
				'type'          => 'hidden',
				'default_value' => '2026-A',
			),
			array(
				'name'          => 'nome',
				'type'          => 'text',
				'default_value' => 'ignored',
			),
		);

		$out = $this->capture_meta_writes( 'save_fields_meta' );
		unset( $_POST['ffc_fields'] );

		$fields = $out['written']['_ffc_form_fields'];
		$this->assertSame( '2026-A', $fields[0]['default_value'] );
		$this->assertSame( '', $fields[1]['default_value'] );
	}

	/**
	 * #1729 — options are saved as a list, so one may contain a comma, and
	 * the field's limits ride along; a row from an older editor still posts
	 * the comma string and is converted.
	 */
	public function test_save_fields_meta_stores_options_as_a_list_with_the_limits(): void {
		$_POST['ffc_fields'] = array(
			array(
				'name'       => 'langs',
				'type'       => 'checkbox',
				'choices'    => array( 'PHP', 'Yes, both', '' ),
				'max_select' => '2',
				'shuffle'    => '1',
			),
			array(
				'name'    => 'uf',
				'type'    => 'select',
				'options' => 'SP, RJ',
			),
			array(
				'name'       => 'notes',
				'type'       => 'textarea',
				'max_length' => '500',
			),
		);

		$out = $this->capture_meta_writes( 'save_fields_meta' );
		unset( $_POST['ffc_fields'] );

		$fields = $out['written']['_ffc_form_fields'];
		$this->assertSame( array( 'PHP', 'Yes, both' ), $fields[0]['choices'] );
		$this->assertSame( '2', $fields[0]['max_select'] );
		$this->assertSame( '1', $fields[0]['shuffle'] );
		$this->assertArrayNotHasKey( 'options', $fields[0] );
		$this->assertSame( array( 'SP', 'RJ' ), $fields[1]['choices'] );
		$this->assertSame( '500', $fields[2]['max_length'] );
		$this->assertArrayNotHasKey( 'choices', $fields[2] );
	}

	/**
	 * #1734, #1741 — a required field is stored as required with the type
	 * the table gives it, and a form missing one is told which.
	 */
	public function test_save_fields_meta_forces_required_fields_and_reports_the_missing_ones(): void {
		$_POST['ffc_fields'] = array(
			array(
				'name' => 'name',
				'type' => 'textarea',
			),
			array(
				'name' => 'email',
				'type' => 'text',
			),
			array(
				'name' => 'course',
				'type' => 'text',
			),
		);

		$out = $this->capture_meta_writes( 'save_fields_meta' );
		unset( $_POST['ffc_fields'] );

		$fields = $out['written']['_ffc_form_fields'];
		$this->assertSame( '1', $fields[0]['required'] );
		$this->assertSame( 'text', $fields[0]['type'], 'A posted type cannot change a required field.' );
		$this->assertSame( '1', $fields[1]['required'] );
		$this->assertSame( 'email', $fields[1]['type'] );
		$this->assertSame( '', $fields[2]['required'] );
		$this->assertSame( array( 'cpf_rf' ), $out['transients']['ffc_save_fields_error_7'] );
	}

	/**
	 * #1730 — the option rows store their points and correct marks, a
	 * checkbox cannot cap its selections below its correct options, and a
	 * scored question that cannot be marked is reported.
	 */
	public function test_save_fields_meta_stores_the_quiz_and_fits_the_question(): void {
		Functions\when( 'number_format_i18n' )->alias( static fn( $n ) => (string) $n );
		$_POST['ffc_fields'] = array(
			array(
				'label'          => 'Pick two',
				'name'           => 'q1',
				'type'           => 'checkbox',
				'choices'        => array( 'A', 'B', 'C' ),
				'choice_points'  => array( '', '', '' ),
				'choice_correct' => array( '1', '0', '1' ),
				'max_select'     => '1',
				'quiz_block'     => '1',
				'quiz_scored'    => '1',
				'quiz_mode'      => 'correct',
			),
			array(
				'label'      => 'Year',
				'name'       => 'q2',
				'type'       => 'number',
				'quiz_block' => '1',
				'quiz_scored' => '1',
			),
			array(
				'name'          => 'q3',
				'type'          => 'radio',
				'choices'       => array( 'X', 'Y' ),
				'choice_points' => array( '10', '0' ),
				'quiz_block'    => '1',
				'quiz_scored'   => '1',
				'quiz_mode'     => 'points',
			),
		);

		$out = $this->capture_meta_writes( 'save_fields_meta' );
		unset( $_POST['ffc_fields'] );

		$fields = $out['written']['_ffc_form_fields'];
		$this->assertSame( array( 'A', 'C' ), $fields[0]['correct'] );
		$this->assertSame( '2', $fields[0]['max_select'], 'Raised to the number of correct options.' );
		$this->assertSame( '10,0', $fields[2]['points'], 'The points string is rebuilt from the option rows.' );
		$this->assertSame(
			array(
				'Pick two: the maximum selections was raised to 2, the number of correct options.',
				'Year: no correct answer is set, so the question is not scored.',
			),
			$out['transients']['ffc_save_quiz_warning_7']
		);
	}

	/**
	 * #1084 — `sanitize_textarea_field( (string) array() )` is the literal
	 * `Array` plus a PHP warning, and that string was stored as the
	 * per-form device-limit message. An unusable value now reads as empty,
	 * which is the documented "inherit the global" state.
	 */
	/**
	 * A form turned into a quiz in the same save loses the terminal (#2892):
	 * the switch, the quiz and the window are saved by different tabs, so the
	 * check runs once all of them have, and the editor says why.
	 */
	public function test_a_form_that_cannot_take_the_terminal_has_it_turned_off_after_saving(): void {
		$config = array(
			'quiz_enabled' => '1',
			'terminal'     => array(
				'enabled' => '1',
				'who'     => 'any',
			),
		);
		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key ) => '_ffc_form_config' === $key ? $config : '' );
		Functions\when( 'wp_cache_delete' )->justReturn( true );

		$writes = $this->capture_meta_writes( 'enforce_terminal_eligibility' );

		$this->assertSame( '', $writes['written']['_ffc_form_config']['terminal']['enabled'] );
		$this->assertSame( 'any', $writes['written']['_ffc_form_config']['terminal']['who'], 'who may receive is kept for when it is turned back on' );
		$this->assertSame( 'A form with a quiz cannot issue at the terminal: the certificate needs the answers.', $writes['transients']['ffc_save_terminal_off_7'] );
	}

	// The form's check-out rule (#2974): bounded as it is read, and an
	// emptied minute reads as its default.
	public function test_the_check_out_rule_is_saved_bounded(): void {
		$method = new \ReflectionMethod( \FreeFormCertificate\Admin\FormEditorSaveHandler::class, 'checkout_config' );
		$method->setAccessible( true );

		$this->assertSame(
			array(
				'checkout'              => '1',
				'checkout_rule'         => 'window',
				'checkout_min_stay'     => '60',
				'checkout_opens_before' => '1440',
				'checkout_closes_after' => '0',
			),
			$method->invoke(
				null,
				array(
					'checkout'              => '1',
					'checkout_rule'         => 'window',
					'checkout_min_stay'     => '',
					'checkout_opens_before' => '99999',
					'checkout_closes_after' => '-3',
				)
			)
		);
		$this->assertSame( '', $method->invoke( null, array() )['checkout'], 'off unless set' );
		$this->assertSame( 'stay', $method->invoke( null, array( 'checkout_rule' => 'x' ) )['checkout_rule'] );
	}

	public function test_a_terminal_that_is_off_is_left_alone_after_saving(): void {
		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key ) => '_ffc_form_config' === $key ? array( 'quiz_enabled' => '1' ) : '' );

		$writes = $this->capture_meta_writes( 'enforce_terminal_eligibility' );

		$this->assertSame( array(), $writes['written'] );
		$this->assertSame( array(), $writes['transients'] );
	}

	public function test_save_device_limit_meta_does_not_store_a_non_scalar_message(): void {
		$_POST['ffc_device_limit'] = array(
			'present' => '1',
			'enabled' => '1',
			'message' => array( 'oops' ),
		);

		$out = $this->capture_meta_writes( 'save_device_limit_meta' );
		unset( $_POST['ffc_device_limit'] );

		$this->assertArrayNotHasKey( '_ffc_device_limit_message', $out['written'] );
		$this->assertContains( '_ffc_device_limit_message', $out['deleted'] );
	}

	/**
	 * #1084 — the posted location-id list went through
	 * `array_map( 'sanitize_key', … )`, which is handed whatever the
	 * request nested there. A nested array is dropped now.
	 */
	public function test_sanitized_key_list_drops_non_scalar_entries(): void {
		$out = $this->invoke_static(
			'sanitized_key_list',
			array( array( 'loc-1', array( 'nested' ), 'loc-2' ) )
		);

		$this->assertSame( array( 'loc-1', 'loc-2' ), $out );
	}

	// ==================================================================
	// display_save_errors() — legacy html/ linter warning (#865 Phase 4)
	// ==================================================================

	public function test_display_save_errors_renders_html_lint_warning(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		$this->on_screen( 'ffc_form' );
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_html_e' )->alias( static function ( $t ) { echo $t; } );
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'admin_url' )->returnArg();
		// Only the html_lint transient is present; the missing-tags and
		// geofence probes return false (no other notices).
		Functions\when( 'get_transient' )->alias(
			static function ( $key ) {
				return false !== strpos( $key, 'ffc_html_lint_' )
					? array( 'https://x.test/plugins/ffcertificate/html/logo.png' )
					: false;
			}
		);
		$deleted = array();
		Functions\when( 'delete_transient' )->alias(
			static function ( $key ) use ( &$deleted ) {
				$deleted[] = $key;
				return true;
			}
		);

		ob_start();
		$this->handler->display_save_errors();
		$html = (string) ob_get_clean();

		// The offending URL is surfaced, at warning severity, and dismissed.
		$this->assertStringContainsString( 'ffcertificate/html/logo.png', $html );
		$this->assertStringContainsString( 'notice-warning', $html );
		$this->assertContains( 'ffc_html_lint_7', $deleted );
	}

	public function test_display_save_errors_silent_when_no_html_lint(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		$this->on_screen( 'ffc_form' );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'delete_transient' )->justReturn( true );

		ob_start();
		$this->handler->display_save_errors();
		$html = (string) ob_get_clean();

		$this->assertStringNotContainsString( 'notice-warning', $html );
	}

	public function test_geofence_valid_gps_config_returns_no_errors(): void {
		$config = array(
			'geo_gps_enabled' => '1',
			'geo_ip_enabled' => '0',
			'geo_ip_areas_permissive' => '0',
			'geo_areas' => "-23.5505,-46.6333,500",
			'geo_ip_areas' => '',
		);

		$errors = $this->invoke( 'validate_geofence_config', array( $config ) );
		$this->assertSame( array(), $errors );
	}

	public function test_geofence_gps_enabled_no_areas_returns_error(): void {
		$config = array(
			'geo_gps_enabled' => '1',
			'geo_ip_enabled' => '0',
			'geo_ip_areas_permissive' => '0',
			'geo_areas' => '',
			'geo_ip_areas' => '',
		);

		$errors = $this->invoke( 'validate_geofence_config', array( $config ) );
		$this->assertCount( 1, $errors );
		$this->assertStringContainsString( 'GPS', $errors[0] );
	}

	public function test_geofence_ip_permissive_no_areas_returns_error(): void {
		$config = array(
			'geo_gps_enabled' => '0',
			'geo_ip_enabled' => '1',
			'geo_ip_areas_permissive' => '1',
			'geo_areas' => '',
			'geo_ip_areas' => '',
		);

		$errors = $this->invoke( 'validate_geofence_config', array( $config ) );
		$this->assertCount( 1, $errors );
		$this->assertStringContainsString( 'IP', $errors[0] );
	}

	public function test_geofence_both_disabled_returns_no_errors(): void {
		$config = array(
			'geo_gps_enabled' => '0',
			'geo_ip_enabled' => '0',
			'geo_ip_areas_permissive' => '0',
			'geo_areas' => '',
			'geo_ip_areas' => '',
		);

		$errors = $this->invoke( 'validate_geofence_config', array( $config ) );
		$this->assertSame( array(), $errors );
	}

	public function test_geofence_ip_non_permissive_empty_areas_no_error(): void {
		$config = array(
			'geo_gps_enabled' => '0',
			'geo_ip_enabled' => '1',
			'geo_ip_areas_permissive' => '0',
			'geo_areas' => '',
			'geo_ip_areas' => '',
		);

		$errors = $this->invoke( 'validate_geofence_config', array( $config ) );
		$this->assertSame( array(), $errors );
	}

	public function test_geofence_gps_invalid_areas_propagates_format_errors(): void {
		$config = array(
			'geo_gps_enabled' => '1',
			'geo_ip_enabled' => '0',
			'geo_ip_areas_permissive' => '0',
			'geo_areas' => "invalid_format",
			'geo_ip_areas' => '',
		);

		$errors = $this->invoke( 'validate_geofence_config', array( $config ) );
		$this->assertNotEmpty( $errors );
		$this->assertStringContainsString( 'Invalid format', $errors[0] );
	}

	public function test_geofence_both_gps_and_ip_errors_combined(): void {
		$config = array(
			'geo_gps_enabled' => '1',
			'geo_ip_enabled' => '1',
			'geo_ip_areas_permissive' => '1',
			'geo_areas' => "invalid",
			'geo_ip_areas' => "also_invalid",
		);

		$errors = $this->invoke( 'validate_geofence_config', array( $config ) );
		$this->assertGreaterThanOrEqual( 2, count( $errors ) );
	}

	// ==================================================================
	// missing_required_tags()
	// ==================================================================

	public function test_missing_required_tags_flags_all_when_layout_empty(): void {
		// No saved list → SettingsReader returns the default trio.
		Functions\when( 'get_option' )->alias( static fn( $key ) => 'ffc_settings' === $key ? self::REQUIRED_TAGS_SETTINGS : array() );

		$missing = $this->invoke( 'missing_required_tags', array( '<p>nothing here</p>' ) );
		$this->assertSame( array( '{{auth_code}}', '{{name}}', '{{cpf_rf}}' ), $missing );
	}

	public function test_missing_required_tags_empty_when_all_present(): void {
		Functions\when( 'get_option' )->alias( static fn( $key ) => 'ffc_settings' === $key ? self::REQUIRED_TAGS_SETTINGS : array() );

		$layout  = '{{auth_code}} {{name}} {{cpf_rf}}';
		$missing = $this->invoke( 'missing_required_tags', array( $layout ) );
		$this->assertSame( array(), $missing );
	}

	public function test_missing_required_tags_accepts_nome_alias_for_name(): void {
		Functions\when( 'get_option' )->alias( static fn( $key ) => 'ffc_settings' === $key ? self::REQUIRED_TAGS_SETTINGS : array() );

		// {{nome}} satisfies the {{name}} requirement.
		$layout  = '{{auth_code}} {{nome}} {{cpf_rf}}';
		$missing = $this->invoke( 'missing_required_tags', array( $layout ) );
		$this->assertSame( array(), $missing );
	}

	public function test_missing_required_tags_honours_configured_list(): void {
		Functions\when( 'get_option' )->alias( function ( $key ) {
			return ( 'ffc_settings' === $key )
				? array( 'required_certificate_tags' => "{{auth_code}}\n{{course}}", 'required_form_fields' => array() )
				: array();
		} );

		$layout  = '{{auth_code}} only';
		$missing = $this->invoke( 'missing_required_tags', array( $layout ) );
		$this->assertSame( array( '{{course}}' ), $missing );
	}

	public function test_missing_required_tags_requires_schedule_when_configured_even_without_a_time(): void {
		// Settings → Certificates lists {{schedule}}: the tag is asked of
		// every form, whether or not its Event Schedule has a time yet.
		Functions\when( 'get_option' )->alias( function ( $key ) {
			return ( 'ffc_settings' === $key )
				? array( 'required_certificate_tags' => "{{auth_code}}\n{{name}}\n{{cpf_rf}}\n{{schedule}}" )
				: array();
		} );

		$layout  = '{{auth_code}} {{name}} {{cpf_rf}}';
		$missing = $this->invoke( 'missing_required_tags', array( $layout ) );
		$this->assertSame( array( '{{schedule}}' ), $missing );
	}

	public function test_missing_required_tags_does_not_ask_schedule_when_not_configured(): void {
		// The counterpart of the test above, with the settings stated here
		// rather than read from REQUIRED_TAGS_SETTINGS. `required_form_fields`
		// is what marks an install saved after the two settings split (#1741):
		// without it the legacy reader adds {{schedule}} on its own, so a list
		// that does not name it asks for it anyway.
		Functions\when( 'get_option' )->alias( function ( $key ) {
			return ( 'ffc_settings' === $key )
				? array(
					'required_certificate_tags' => "{{auth_code}}\n{{name}}\n{{cpf_rf}}",
					'required_form_fields'      => array(),
				)
				: array();
		} );

		$layout  = '{{auth_code}} {{name}} {{cpf_rf}}';
		$missing = $this->invoke( 'missing_required_tags', array( $layout ) );
		$this->assertSame( array(), $missing );
	}

	// ==================================================================
	// geofence_error_tab_keys()
	// ==================================================================

	public function test_geofence_error_tab_keys_area_error_maps_to_geolocation(): void {
		$config = array(
			'geo_gps_enabled' => '1',
			'geo_ip_enabled' => '0',
			'geo_ip_areas_permissive' => '0',
			'geo_areas' => '',
			'geo_ip_areas' => '',
		);
		$errors = $this->invoke( 'validate_geofence_config', array( $config ) );
		$keys   = $this->invoke( 'geofence_error_tab_keys', array( $config, $errors ) );
		$this->assertSame( array( 'geolocation' ), $keys );
	}

	public function test_geofence_error_tab_keys_datetime_error_maps_to_time(): void {
		$config = array(
			'datetime_enabled' => '1',
			'date_start' => '2026-12-31',
			'date_end'   => '2026-01-01',
		);
		$errors = $this->invoke( 'validate_geofence_config', array( $config ) );
		$this->assertNotEmpty( $errors );
		$keys = $this->invoke( 'geofence_error_tab_keys', array( $config, $errors ) );
		$this->assertSame( array( 'time' ), $keys );
	}

	public function test_geofence_error_tab_keys_combined_maps_to_both(): void {
		$config = array(
			'datetime_enabled' => '1',
			'date_start' => '2026-12-31',
			'date_end'   => '2026-01-01',
			'geo_gps_enabled' => '1',
			'geo_ip_enabled' => '0',
			'geo_ip_areas_permissive' => '0',
			'geo_areas' => '',
			'geo_ip_areas' => '',
		);
		$errors = $this->invoke( 'validate_geofence_config', array( $config ) );
		$keys   = $this->invoke( 'geofence_error_tab_keys', array( $config, $errors ) );
		$this->assertSame( array( 'time', 'geolocation' ), $keys );
	}

	// ==================================================================
	// Geofence block-message minimum length (Time + Geolocation)
	// ==================================================================

	private const VALID_MSG = 'This form is closed outside its scheduled window.'; // 49 chars.

	public function test_empty_datetime_messages_save_and_fall_back_to_the_defaults(): void {
		// An empty message shows its moment's default (#2241), so it no
		// longer blocks the save.
		$config = array(
			'datetime_enabled'  => '1',
			'date_start'        => '2026-01-01',
			'date_end'          => '2026-01-01',
			'msg_before_open'   => '',
			'msg_after_close'   => '',
			'msg_outside_hours' => '',
		);
		$this->assertSame( array(), $this->invoke( 'validate_geofence_config', array( $config ) ) );
	}

	public function test_short_datetime_message_blocks_save(): void {
		$config = array(
			'datetime_enabled' => '1',
			'date_start'       => '2026-01-01',
			'date_end'         => '2026-01-01',
			'msg_after_close'  => 'Closed.', // 7 chars < 25.
		);
		$errors = $this->invoke( 'validate_geofence_config', array( $config ) );
		$this->assertNotEmpty( $errors );
		$this->assertStringContainsString( 'left empty for the default', implode( ' | ', $errors ) );
	}

	public function test_valid_datetime_message_passes(): void {
		$config = array(
			'datetime_enabled' => '1',
			'date_start'       => '2026-01-01',
			'date_end'         => '2026-01-01',
			'msg_before_open'  => self::VALID_MSG,
			'msg_after_close'  => self::VALID_MSG,
		);
		$errors = $this->invoke( 'validate_geofence_config', array( $config ) );
		$this->assertSame( array(), $errors );
	}

	public function test_datetime_message_not_checked_when_restriction_disabled(): void {
		// datetime_enabled off → the message is never shown, so an empty
		// one must NOT block the save.
		$config = array(
			'datetime_enabled' => '0',
			'msg_datetime'     => '',
		);
		$errors = $this->invoke( 'validate_geofence_config', array( $config ) );
		$this->assertSame( array(), $errors );
	}

	public function test_short_datetime_message_routes_to_time_tab_not_geolocation(): void {
		// Dates are in valid order (no datetime-order error); the ONLY
		// failure is the short message. It must route to 'time', proving
		// the new length error isn't mis-bucketed as a geolocation error.
		$config = array(
			'datetime_enabled' => '1',
			'date_start'       => '2026-01-01',
			'date_end'         => '2026-01-02',
			'time_start'       => '08:00',
			'time_end'         => '17:00',
			'time_mode'        => 'span',
			'msg_outside_hours' => 'too short',
		);
		$errors = $this->invoke( 'validate_geofence_config', array( $config ) );
		$keys   = $this->invoke( 'geofence_error_tab_keys', array( $config, $errors ) );
		$this->assertSame( array( 'time' ), $keys );
	}

	public function test_short_geo_messages_block_save_and_route_to_geolocation(): void {
		$config = array(
			'geo_enabled'     => '1',
			'msg_geo_blocked' => 'no',  // too short.
			'msg_geo_error'   => 'err', // too short.
		);
		$errors = $this->invoke( 'validate_geofence_config', array( $config ) );
		// Two geo message errors (blocked + error).
		$this->assertCount( 2, $errors );
		$keys = $this->invoke( 'geofence_error_tab_keys', array( $config, $errors ) );
		$this->assertSame( array( 'geolocation' ), $keys );
	}

	public function test_geo_messages_not_checked_when_geo_disabled(): void {
		$config = array(
			'geo_enabled'     => '0',
			'msg_geo_blocked' => '',
			'msg_geo_error'   => '',
		);
		$errors = $this->invoke( 'validate_geofence_config', array( $config ) );
		$this->assertSame( array(), $errors );
	}

	// ==================================================================
	// validate_areas_format()
	// ==================================================================

	public function test_areas_valid_single_line(): void {
		$errors = $this->invoke( 'validate_areas_format', array( "-23.5505,-46.6333,500", 'GPS' ) );
		$this->assertSame( array(), $errors );
	}

	public function test_areas_valid_multiple_lines(): void {
		$areas = "-23.5505,-46.6333,500\n-22.9068,-43.1729,1000";
		$errors = $this->invoke( 'validate_areas_format', array( $areas, 'GPS' ) );
		$this->assertSame( array(), $errors );
	}

	public function test_areas_valid_with_spaces_around_commas(): void {
		$errors = $this->invoke( 'validate_areas_format', array( "-23.5505 , -46.6333 , 500", 'GPS' ) );
		$this->assertSame( array(), $errors );
	}

	public function test_areas_invalid_format_returns_error(): void {
		$errors = $this->invoke( 'validate_areas_format', array( "not_valid", 'GPS' ) );
		$this->assertCount( 1, $errors );
		$this->assertStringContainsString( 'Invalid format', $errors[0] );
		$this->assertStringContainsString( 'GPS', $errors[0] );
	}

	public function test_areas_latitude_out_of_range_high(): void {
		$errors = $this->invoke( 'validate_areas_format', array( "91.0,-46.6,500", 'GPS' ) );
		$this->assertNotEmpty( $errors );
		$this->assertStringContainsString( 'latitude', $errors[0] );
	}

	public function test_areas_latitude_out_of_range_low(): void {
		$errors = $this->invoke( 'validate_areas_format', array( "-91.0,-46.6,500", 'GPS' ) );
		$this->assertNotEmpty( $errors );
		$this->assertStringContainsString( 'latitude', $errors[0] );
	}

	public function test_areas_longitude_out_of_range_high(): void {
		$errors = $this->invoke( 'validate_areas_format', array( "23.5,181.0,500", 'GPS' ) );
		$this->assertNotEmpty( $errors );
		$this->assertStringContainsString( 'longitude', $errors[0] );
	}

	public function test_areas_longitude_out_of_range_low(): void {
		$errors = $this->invoke( 'validate_areas_format', array( "23.5,-181.0,500", 'GPS' ) );
		$this->assertNotEmpty( $errors );
		$this->assertStringContainsString( 'longitude', $errors[0] );
	}

	public function test_areas_zero_radius_returns_error(): void {
		$errors = $this->invoke( 'validate_areas_format', array( "23.5,-46.6,0", 'GPS' ) );
		$this->assertNotEmpty( $errors );
		$this->assertStringContainsString( 'Radius', $errors[0] );
	}

	public function test_areas_edge_latitude_90_valid(): void {
		$errors = $this->invoke( 'validate_areas_format', array( "90.0,-46.6,500", 'GPS' ) );
		$this->assertSame( array(), $errors );
	}

	public function test_areas_edge_latitude_minus90_valid(): void {
		$errors = $this->invoke( 'validate_areas_format', array( "-90.0,-46.6,500", 'GPS' ) );
		$this->assertSame( array(), $errors );
	}

	public function test_areas_edge_longitude_180_valid(): void {
		$errors = $this->invoke( 'validate_areas_format', array( "23.5,180.0,500", 'GPS' ) );
		$this->assertSame( array(), $errors );
	}

	public function test_areas_edge_longitude_minus180_valid(): void {
		$errors = $this->invoke( 'validate_areas_format', array( "23.5,-180.0,500", 'GPS' ) );
		$this->assertSame( array(), $errors );
	}

	public function test_areas_mixed_valid_and_invalid_lines(): void {
		$areas = "-23.5,-46.6,500\ninvalid\n91.0,-46.6,100";
		$errors = $this->invoke( 'validate_areas_format', array( $areas, 'IP' ) );
		// Line 2 has invalid format, line 3 has invalid latitude
		$this->assertCount( 2, $errors );
		$this->assertStringContainsString( 'IP', $errors[0] );
	}

	public function test_areas_empty_lines_skipped(): void {
		$areas = "-23.5,-46.6,500\n\n-22.9,-43.1,1000";
		$errors = $this->invoke( 'validate_areas_format', array( $areas, 'GPS' ) );
		$this->assertSame( array(), $errors );
	}

	public function test_areas_integer_coordinates_valid(): void {
		$errors = $this->invoke( 'validate_areas_format', array( "23,-46,500", 'GPS' ) );
		$this->assertSame( array(), $errors );
	}

	public function test_areas_type_label_appears_in_error(): void {
		$errors = $this->invoke( 'validate_areas_format', array( "bad", 'IP' ) );
		$this->assertStringContainsString( 'IP', $errors[0] );
	}

	// ==================================================================
	// save_form_data() — postpone-end one-shot reset
	// ==================================================================

	/**
	 * Admin save must clear the postpone-end one-shot meta so the operator
	 * can postpone again within the newly-configured close window.
	 *
	 * `EarlyOpenAction` has no persistent flag (its one-shot is structural:
	 * once `date_start` is in the past, eligibility flips to `already_started`),
	 * so only the postpone-end pair gets cleared here.
	 */
	public function test_save_form_data_clears_postpone_end_one_shot(): void {
		Functions\when( 'wp_verify_nonce' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'sanitize_textarea_field' )->returnArg();
		Functions\when( 'absint' )->alias( static fn( $v ) => (int) $v );
		Functions\when( 'get_option' )->alias( static fn( $key ) => 'ffc_settings' === $key ? self::REQUIRED_TAGS_SETTINGS : array() );

		$deleted = array();
		Functions\when( 'delete_post_meta' )->alias(
			static function ( $id, $key ) use ( &$deleted ): bool {
				$deleted[] = array( (int) $id, (string) $key );
				return true;
			}
		);
		Functions\when( 'update_post_meta' )->justReturn( true );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'set_transient' )->justReturn( true );

		$_POST = array( 'ffc_form_nonce' => 'abc' );

		$this->handler->save_form_data( 42 );

		$keys = array_column( $deleted, 1 );
		$this->assertContains( '_ffc_csv_public_end_postponed_at', $keys );
		$this->assertContains( '_ffc_csv_public_end_postponed_from', $keys );
		$this->assertContains( 42, array_column( $deleted, 0 ) );
	}

	public function test_save_form_data_skips_reset_when_nonce_invalid(): void {
		Functions\when( 'wp_verify_nonce' )->justReturn( false );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wp_unslash' )->returnArg();

		$deleted = array();
		Functions\when( 'delete_post_meta' )->alias(
			static function ( $id, $key ) use ( &$deleted ): bool {
				$deleted[] = $key;
				return true;
			}
		);

		$_POST = array( 'ffc_form_nonce' => 'bad' );
		$this->handler->save_form_data( 42 );

		$this->assertSame( array(), $deleted, 'No deletes when nonce check fails.' );
	}

	// ==================================================================
	// Sprint 2 / #238 — skip-on-off save semantics
	// ==================================================================

	/**
	 * Common stub setup for save_form_data() integration tests:
	 * green nonce + caps + helper stubs.
	 */
	private function stub_for_save(): array {
		Functions\when( 'wp_verify_nonce' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'sanitize_textarea_field' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_kses' )->alias( static fn( $s ) => (string) $s );
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'absint' )->alias( static fn( $v ) => (int) $v );
		Functions\when( 'delete_post_meta' )->justReturn( true );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'get_option' )->alias( static fn( $key ) => 'ffc_settings' === $key ? self::REQUIRED_TAGS_SETTINGS : array() );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		// Cache helpers used by the geofence save path's purge calls.
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'wp_cache_flush_group' )->justReturn( true );
		Functions\when( 'do_action' )->justReturn( null );

		$written = array();
		Functions\when( 'update_post_meta' )->alias(
			static function ( $id, $key, $value ) use ( &$written ): bool {
				$written[ $key ] = $value;
				return true;
			}
		);
		return [ &$written ];
	}

	/**
	 * Email send_user_email OFF → email_subject and email_body are NOT in
	 * the new $clean_config. The merge with $current_config preserves the
	 * prior values. (Sprint 2)
	 */
	public function test_email_off_preserves_subject_and_body(): void {
		$bag = $this->stub_for_save();
		$written = &$bag[0];

		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key ) => array() );

		$_POST = array(
			'ffc_form_nonce' => 'ok',
			'ffc_config'     => array(
				'pdf_layout'       => '{{auth_code}} {{name}} {{cpf_rf}}',
				'send_user_email'  => '0',
				'email_subject'    => 'fresh subject from form',
				'email_body'       => 'fresh body from form',
			),
		);

		$this->handler->save_form_data( 10 );

		$form_config = $written['_ffc_form_config'];
		$this->assertSame( '0', $form_config['send_user_email'] );
		$this->assertArrayNotHasKey( 'email_subject', $form_config, 'email_subject must NOT be written when send_user_email is off' );
		$this->assertArrayNotHasKey( 'email_body', $form_config, 'email_body must NOT be written when send_user_email is off' );
	}

	/**
	 * The Audience tab (#3209): an empty picker posts nothing and unlinks
	 * every audience, while with the module off the tab is not drawn and
	 * the stored link is kept.
	 */
	public function test_an_empty_audience_picker_unlinks_while_the_module_is_on(): void {
		$bag     = $this->stub_for_save();
		$written = &$bag[0];
		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key ) => '_ffc_form_config' === $key ? array( 'audiences' => array( 4 ) ) : array() );

		$_POST = array(
			'ffc_form_nonce' => 'ok',
			'ffc_config'     => array( 'pdf_layout' => '{{auth_code}} {{name}} {{cpf_rf}}' ),
		);
		$this->handler->save_form_data( 10 );

		$this->assertSame( array(), $written['_ffc_form_config']['audiences'] );
	}

	public function test_the_audience_link_is_kept_while_the_module_is_off(): void {
		$bag     = $this->stub_for_save();
		$written = &$bag[0];
		Functions\when( 'get_option' )->alias( static fn( $key ) => 'ffc_settings' === $key ? self::REQUIRED_TAGS_SETTINGS + array( 'module_audiences_enabled' => 0 ) : array() );
		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key ) => '_ffc_form_config' === $key ? array( 'audiences' => array( 4 ) ) : array() );

		$_POST = array(
			'ffc_form_nonce' => 'ok',
			'ffc_config'     => array( 'pdf_layout' => '{{auth_code}} {{name}} {{cpf_rf}}' ),
		);
		$this->handler->save_form_data( 10 );

		$this->assertSame( array( 4 ), $written['_ffc_form_config']['audiences'] );
	}

	/**
	 * Audience members only (#3210): the flag and the admitted audiences are
	 * saved while the module is on, the list cut to audiences that exist;
	 * with the module off the row is not drawn, so the stored choice stays.
	 */
	public function test_the_members_only_restriction_saves_existing_audiences(): void {
		$bag     = $this->stub_for_save();
		$written = &$bag[0];
		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key ) => array() );
		$backup          = $GLOBALS['wpdb'] ?? null;
		$wpdb            = \Mockery::mock( 'wpdb' );
		$wpdb->prefix    = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( static fn( $sql ) => $sql );
		$wpdb->shouldReceive( 'get_col' )->with( 'SELECT id FROM %i' )->andReturn( array( '3', '9' ) );
		// The config write's named lock: no server lock, so it writes unlocked.
		$wpdb->shouldReceive( 'get_var' )->andReturn( null );
		$GLOBALS['wpdb'] = $wpdb;

		$_POST = array(
			'ffc_form_nonce' => 'ok',
			'ffc_config'     => array(
				'pdf_layout'           => '{{auth_code}} {{name}} {{cpf_rf}}',
				'restrictions'         => array( 'audience' => '1' ),
				'restricted_audiences' => array( '9', '77', 'x' ),
			),
		);
		try {
			$this->handler->save_form_data( 10 );
		} finally {
			$GLOBALS['wpdb'] = $backup;
		}

		$this->assertSame( '1', $written['_ffc_form_config']['restrictions']['audience'] );
		$this->assertSame( array( 9 ), $written['_ffc_form_config']['restricted_audiences'] );
	}

	public function test_the_members_only_restriction_off_writes_no_audience_list(): void {
		$bag     = $this->stub_for_save();
		$written = &$bag[0];
		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key ) => array() );

		$_POST = array(
			'ffc_form_nonce' => 'ok',
			'ffc_config'     => array(
				'pdf_layout'           => '{{auth_code}} {{name}} {{cpf_rf}}',
				'restricted_audiences' => array( '9' ),
			),
		);
		$this->handler->save_form_data( 10 );

		$this->assertSame( '0', $written['_ffc_form_config']['restrictions']['audience'] );
		$this->assertArrayNotHasKey( 'restricted_audiences', $written['_ffc_form_config'] );
	}

	public function test_the_members_only_restriction_is_kept_while_the_module_is_off(): void {
		$bag     = $this->stub_for_save();
		$written = &$bag[0];
		Functions\when( 'get_option' )->alias( static fn( $key ) => 'ffc_settings' === $key ? self::REQUIRED_TAGS_SETTINGS + array( 'module_audiences_enabled' => 0 ) : array() );
		$stored = array(
			'restrictions'         => array( 'audience' => '1' ),
			'restricted_audiences' => array( 4 ),
		);
		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key ) => '_ffc_form_config' === $key ? $stored : array() );

		$_POST = array(
			'ffc_form_nonce' => 'ok',
			'ffc_config'     => array( 'pdf_layout' => '{{auth_code}} {{name}} {{cpf_rf}}' ),
		);
		$this->handler->save_form_data( 10 );

		$this->assertSame( '1', $written['_ffc_form_config']['restrictions']['audience'] );
		$this->assertSame( array( 4 ), $written['_ffc_form_config']['restricted_audiences'] );
	}

	public function test_email_on_writes_subject_and_body(): void {
		$bag = $this->stub_for_save();
		$written = &$bag[0];

		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key ) => array() );

		$_POST = array(
			'ffc_form_nonce' => 'ok',
			'ffc_config'     => array(
				'pdf_layout'       => '{{auth_code}} {{name}} {{cpf_rf}}',
				'send_user_email'  => '1',
				'email_subject'    => 'hello',
				'email_body'       => '<p>body</p>',
			),
		);

		$this->handler->save_form_data( 10 );

		$form_config = $written['_ffc_form_config'];
		$this->assertSame( '1', $form_config['send_user_email'] );
		$this->assertSame( 'hello', $form_config['email_subject'] );
		$this->assertSame( '<p>body</p>', $form_config['email_body'] );
	}

	/**
	 * Device Fingerprint: a blank "Max submissions per device" must inherit the
	 * global default (delete the meta), NOT hard-force a value — the read path
	 * (`get_device_effective_settings`) falls back to the global when the meta
	 * is absent.
	 */
	public function test_device_limit_blank_max_inherits_global_not_forced(): void {
		$bag     = $this->stub_for_save();
		$written = &$bag[0];

		$deleted = array();
		Functions\when( 'delete_post_meta' )->alias(
			static function ( $id, $key ) use ( &$deleted ): bool {
				$deleted[] = $key;
				return true;
			}
		);
		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key ) => array() );

		$_POST = array(
			'ffc_form_nonce'   => 'ok',
			'ffc_config'       => array( 'pdf_layout' => '{{auth_code}} {{name}} {{cpf_rf}}' ),
			'ffc_device_limit' => array(
				'enabled'   => '1',
				'max'       => '',
				'threshold' => '',
				'message'   => '',
			),
		);

		$this->handler->save_form_data( 10 );

		$this->assertArrayNotHasKey( '_ffc_device_limit_max', $written, 'blank max must not be written to a forced value' );
		$this->assertContains( '_ffc_device_limit_max', $deleted, 'blank max must delete the meta so the global default is inherited' );
	}

	/**
	 * Device Fingerprint: an explicit max is persisted (clamped to >= 1).
	 */
	public function test_device_limit_explicit_max_is_persisted(): void {
		$bag     = $this->stub_for_save();
		$written = &$bag[0];

		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key ) => array() );

		$_POST = array(
			'ffc_form_nonce'   => 'ok',
			'ffc_config'       => array( 'pdf_layout' => '{{auth_code}} {{name}} {{cpf_rf}}' ),
			'ffc_device_limit' => array(
				'enabled' => '1',
				'max'     => '5',
			),
		);

		$this->handler->save_form_data( 10 );

		$this->assertSame( 5, $written['_ffc_device_limit_max'] );
	}

	/**
	 * Device Fingerprint: a blank "Minimum strong signals" inherits the global
	 * default (delete the meta), same inherit-from-global semantic as max /
	 * threshold.
	 */
	public function test_device_limit_blank_strong_min_inherits_global(): void {
		$bag     = $this->stub_for_save();
		$written = &$bag[0];

		$deleted = array();
		Functions\when( 'delete_post_meta' )->alias(
			static function ( $id, $key ) use ( &$deleted ): bool {
				$deleted[] = $key;
				return true;
			}
		);
		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key ) => array() );

		$_POST = array(
			'ffc_form_nonce'   => 'ok',
			'ffc_config'       => array( 'pdf_layout' => '{{auth_code}} {{name}} {{cpf_rf}}' ),
			'ffc_device_limit' => array(
				'enabled'    => '1',
				'strong_min' => '',
			),
		);

		$this->handler->save_form_data( 10 );

		$this->assertArrayNotHasKey( '_ffc_device_strong_min', $written, 'blank strong_min must not be force-written' );
		$this->assertContains( '_ffc_device_strong_min', $deleted, 'blank strong_min must delete the meta so the global default is inherited' );
	}

	/**
	 * Device Fingerprint: an explicit strong_min is persisted, and 0 (disable
	 * the strong tier) is a valid stored value — not treated as "inherit".
	 */
	public function test_device_limit_explicit_strong_min_is_persisted(): void {
		$bag     = $this->stub_for_save();
		$written = &$bag[0];

		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key ) => array() );

		$_POST = array(
			'ffc_form_nonce'   => 'ok',
			'ffc_config'       => array( 'pdf_layout' => '{{auth_code}} {{name}} {{cpf_rf}}' ),
			'ffc_device_limit' => array(
				'enabled'    => '1',
				'strong_min' => '0',
			),
		);

		$this->handler->save_form_data( 10 );

		$this->assertSame( 0, $written['_ffc_device_strong_min'] );
	}

	/**
	 * Public Operator Access: a blank Download Limit inherits the global default
	 * (delete the meta) instead of force-saving the resolved global value.
	 */
	public function test_public_csv_blank_limit_inherits_global_not_forced(): void {
		$bag     = $this->stub_for_save();
		$written = &$bag[0];

		$deleted = array();
		Functions\when( 'delete_post_meta' )->alias(
			static function ( $id, $key ) use ( &$deleted ): bool {
				$deleted[] = $key;
				return true;
			}
		);
		// Existing hash so the save skips hash generation; '' for everything else.
		Functions\when( 'get_post_meta' )->alias(
			static fn( $id, $key ) => '_ffc_csv_public_hash' === $key ? 'existinghash' : ''
		);

		$_POST = array(
			'ffc_form_nonce' => 'ok',
			'ffc_config'     => array( 'pdf_layout' => '{{auth_code}} {{name}} {{cpf_rf}}' ),
			'ffc_csv_public' => array(
				'enabled' => '1',
				'limit'   => '',
			),
		);

		$this->handler->save_form_data( 10 );

		$this->assertArrayNotHasKey( '_ffc_csv_public_limit', $written, 'blank limit must not be written to a forced value' );
		$this->assertContains( '_ffc_csv_public_limit', $deleted, 'blank limit must delete the meta so the global default is inherited' );
	}

	public function test_public_csv_explicit_limit_is_persisted(): void {
		$bag     = $this->stub_for_save();
		$written = &$bag[0];

		Functions\when( 'get_post_meta' )->alias(
			static fn( $id, $key ) => '_ffc_csv_public_hash' === $key ? 'existinghash' : ''
		);

		$_POST = array(
			'ffc_form_nonce' => 'ok',
			'ffc_config'     => array( 'pdf_layout' => '{{auth_code}} {{name}} {{cpf_rf}}' ),
			'ffc_csv_public' => array(
				'enabled' => '1',
				'limit'   => '7',
			),
		);

		$this->handler->save_form_data( 10 );

		$this->assertSame( 7, $written['_ffc_csv_public_limit'] );
	}

	/**
	 * The 4 restriction toggles independently gate their own data fields.
	 * Each off → the corresponding meta is omitted from the new write.
	 */
	public function test_restriction_toggles_off_skip_their_data_fields(): void {
		$bag = $this->stub_for_save();
		$written = &$bag[0];

		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key ) => array() );

		$_POST = array(
			'ffc_form_nonce' => 'ok',
			'ffc_config'     => array(
				'pdf_layout'           => '{{auth_code}} {{name}} {{cpf_rf}}',
				'restrictions'         => array(),   // ALL four off
				'allowed_users_list'   => 'fresh-allow',
				'denied_users_list'    => 'fresh-deny',
				'validation_code'      => FakeCredentials::FORM_PASSWORD_NEW,
				'generated_codes_list' => 'fresh-tickets',
			),
		);

		$this->handler->save_form_data( 10 );

		$form_config = $written['_ffc_form_config'];
		$this->assertArrayNotHasKey( 'allowed_users_list', $form_config );
		$this->assertArrayNotHasKey( 'denied_users_list', $form_config );
		$this->assertArrayNotHasKey( 'validation_code', $form_config );
		$this->assertArrayNotHasKey( 'generated_codes_list', $form_config );
		// The 4 toggle states themselves ARE recorded.
		$this->assertSame( '0', $form_config['restrictions']['password'] );
		$this->assertSame( '0', $form_config['restrictions']['allowlist'] );
		$this->assertSame( '0', $form_config['restrictions']['denylist'] );
		$this->assertSame( '0', $form_config['restrictions']['ticket'] );
	}

	public function test_restriction_password_only_on_writes_validation_code_only(): void {
		$bag = $this->stub_for_save();
		$written = &$bag[0];

		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key ) => array() );

		$_POST = array(
			'ffc_form_nonce' => 'ok',
			'ffc_config'     => array(
				'pdf_layout'           => '{{auth_code}} {{name}} {{cpf_rf}}',
				'restrictions'         => array( 'password' => '1' ),
				'validation_code'      => FakeCredentials::FORM_PASSWORD,
				'allowed_users_list'   => 'should-not-save',
				'denied_users_list'    => 'should-not-save',
				'generated_codes_list' => 'should-not-save',
			),
		);

		$this->handler->save_form_data( 10 );

		$form_config = $written['_ffc_form_config'];
		$this->assertSame( FakeCredentials::FORM_PASSWORD, $form_config['validation_code'] );
		$this->assertArrayNotHasKey( 'allowed_users_list', $form_config );
		$this->assertArrayNotHasKey( 'denied_users_list', $form_config );
		$this->assertArrayNotHasKey( 'generated_codes_list', $form_config );
	}

	/**
	 * The QR mode (#2639) is stored as one of the three modes, anything else
	 * as Link only.
	 *
	 * @dataProvider qr_modes
	 */
	public function test_the_qr_mode_is_stored_sanitized( string $posted, string $stored ): void {
		$bag     = $this->stub_for_save();
		$written = &$bag[0];

		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key ) => array() );

		$_POST = array(
			'ffc_form_nonce' => 'ok',
			'ffc_config'     => array(
				'pdf_layout' => '{{auth_code}} {{name}} {{cpf_rf}}',
				'qr_mode'    => $posted,
			),
		);

		$this->handler->save_form_data( 10 );

		$this->assertSame( $stored, $written['_ffc_form_config']['qr_mode'] );
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function qr_modes(): array {
		return array(
			'full'    => array( 'full', 'full' ),
			'compact' => array( 'compact', 'compact' ),
			'link'    => array( 'link', 'link' ),
			'unknown' => array( '<script>', 'link' ),
		);
	}

	/**
	 * Quiz quiz_enabled OFF → 4 sub-options skipped; merge preserves old.
	 */
	public function test_quiz_off_skips_sub_options(): void {
		$bag = $this->stub_for_save();
		$written = &$bag[0];

		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key ) => array() );

		$_POST = array(
			'ffc_form_nonce' => 'ok',
			'ffc_config'     => array(
				'pdf_layout'         => '{{auth_code}} {{name}} {{cpf_rf}}',
				// quiz_enabled key absent → '0'
				'quiz_passing_score' => '99',
				'quiz_max_attempts'  => '5',
				'quiz_show_score'    => '1',
				'quiz_show_correct'  => '1',
			),
		);

		$this->handler->save_form_data( 10 );

		$form_config = $written['_ffc_form_config'];
		$this->assertSame( '0', $form_config['quiz_enabled'] );
		$this->assertArrayNotHasKey( 'quiz_passing_score', $form_config );
		$this->assertArrayNotHasKey( 'quiz_max_attempts', $form_config );
		$this->assertArrayNotHasKey( 'quiz_show_score', $form_config );
		$this->assertArrayNotHasKey( 'quiz_show_correct', $form_config );
	}

	/**
	 * Multi-day toggle OFF + datetime_enabled ON → date_end mirrors
	 * date_start so the runtime bounds the form to a single calendar day.
	 * time_mode is left exactly as posted (no longer forced to 'span') —
	 * a single-day event with a time window is "daily mode, one day", and
	 * validate_datetime's `date_start !== date_end` guard neutralises span
	 * for equal dates anyway, so forcing it was unnecessary.
	 */
	public function test_multi_day_off_mirrors_end_date_and_preserves_time_mode(): void {
		$bag = $this->stub_for_save();
		$written = &$bag[0];

		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key ) => array() );

		$_POST = array(
			'ffc_form_nonce' => 'ok',
			'ffc_geofence'   => array(
				'datetime_enabled' => '1',
				// multi_day absent → '0' (single-day event)
				'date_start'       => '2026-05-20',
				'date_end'         => '2026-05-25', // would-be multi-day end
				'time_start'       => '08:00',
				'time_end'         => '17:00',
				'time_mode'        => 'daily',
				// ≥25 chars so the block-message length gate passes.
				'msg_before_open'  => 'This form is closed outside its scheduled window.',
			),
		);

		$this->handler->save_form_data( 10 );

		$merged = $written['_ffc_geofence_config'];
		$this->assertSame( '0', $merged['multi_day'], 'multi_day persisted as off' );
		$this->assertSame( '2026-05-20', $merged['date_end'], 'date_end forced to mirror date_start' );
		$this->assertSame( 'daily', $merged['time_mode'], 'time_mode preserved as-posted (not forced to span)' );
		$this->assertSame( '08:00', $merged['time_start'], 'time_start preserved verbatim' );
		$this->assertSame( '17:00', $merged['time_end'], 'time_end preserved verbatim' );
	}

	/**
	 * Multi-day toggle ON → end_date and time_mode are persisted as-posted
	 * (no normalisation), confirming the off-path override is gated on the
	 * toggle and doesn't accidentally fire when multi_day is on.
	 */
	public function test_multi_day_on_preserves_end_date_and_time_mode(): void {
		$bag = $this->stub_for_save();
		$written = &$bag[0];

		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key ) => array() );

		$_POST = array(
			'ffc_form_nonce' => 'ok',
			'ffc_geofence'   => array(
				'datetime_enabled' => '1',
				'multi_day'        => '1',
				'date_start'       => '2026-05-20',
				'date_end'         => '2026-05-25',
				'time_start'       => '08:00',
				'time_end'         => '17:00',
				'time_mode'        => 'daily',
				// ≥25 chars so the block-message length gate passes.
				'msg_before_open'  => 'This form is closed outside its scheduled window.',
			),
		);

		$this->handler->save_form_data( 10 );

		$merged = $written['_ffc_geofence_config'];
		$this->assertSame( '1', $merged['multi_day'] );
		$this->assertSame( '2026-05-25', $merged['date_end'] );
		$this->assertSame( 'daily', $merged['time_mode'] );
	}

	/**
	 * The three out-of-window messages are saved and replace the single one
	 * the form carried before (#2241); an empty one is saved empty.
	 */
	public function test_datetime_messages_save_and_replace_the_single_message(): void {
		$bag     = $this->stub_for_save();
		$written = &$bag[0];

		Functions\when( 'get_post_meta' )->alias(
			static fn( $id, $key ) => '_ffc_geofence_config' === $key ? array( 'msg_datetime' => 'The single message every moment used to show.' ) : array()
		);

		$_POST = array(
			'ffc_form_nonce' => 'ok',
			'ffc_geofence'   => array(
				'datetime_enabled'  => '1',
				'date_start'        => '2026-05-20',
				'date_end'          => '2026-05-20',
				'time_mode'         => 'daily',
				'msg_before_open'   => 'Opens on 20 May at eight in the morning.',
				'msg_after_close'   => 'Closed: the registration period has ended.',
				'msg_outside_hours' => '',
			),
		);

		$this->handler->save_form_data( 10 );

		$merged = $written['_ffc_geofence_config'];
		$this->assertSame( 'Opens on 20 May at eight in the morning.', $merged['msg_before_open'] );
		$this->assertSame( 'Closed: the registration period has ended.', $merged['msg_after_close'] );
		$this->assertSame( '', $merged['msg_outside_hours'] );
		$this->assertArrayNotHasKey( 'msg_datetime', $merged );
	}

	/**
	 * DateTime datetime_enabled OFF → 9 sub-options skipped; merge picks up
	 * preserved values from the prior _ffc_geofence_config meta.
	 */
	public function test_datetime_off_preserves_via_merge_with_current_config(): void {
		$bag = $this->stub_for_save();
		$written = &$bag[0];

		$existing_geofence = array(
			'datetime_enabled' => '1',
			'date_start'       => '2024-01-01',
			'date_end'         => '2024-01-31',
			'time_start'       => '08:00',
			'time_end'         => '18:00',
			'time_mode'        => 'daily',
			'msg_datetime'     => 'old message',
		);
		Functions\when( 'get_post_meta' )->alias(
			static function ( $id, $key ) use ( $existing_geofence ) {
				if ( '_ffc_geofence_config' === $key ) {
					return $existing_geofence;
				}
				return array();
			}
		);

		$_POST = array(
			'ffc_form_nonce' => 'ok',
			'ffc_geofence'   => array(
				// datetime_enabled absent → '0'
				'date_start'   => 'should-not-overwrite',
				'time_start'   => 'should-not-overwrite',
				'msg_datetime' => 'spurious value',
			),
		);

		$this->handler->save_form_data( 10 );

		$merged = $written['_ffc_geofence_config'];
		$this->assertSame( '0', $merged['datetime_enabled'], 'toggle state recorded as off' );
		$this->assertSame( '2024-01-01', $merged['date_start'], 'date_start preserved from prior config' );
		$this->assertSame( '08:00', $merged['time_start'], 'time_start preserved' );
		$this->assertSame( 'old message', $merged['msg_datetime'], 'msg_datetime preserved' );
	}

	/**
	 * Geolocation geo_enabled OFF → all geo sub-options skipped, including
	 * the nested permissive ones. Merge preserves prior values.
	 */
	public function test_geolocation_off_preserves_via_merge(): void {
		$bag = $this->stub_for_save();
		$written = &$bag[0];

		$existing = array(
			'geo_enabled'      => '1',
			'geo_gps_enabled'  => '1',
			'geo_areas'        => '-23.55,-46.63,500',
			'geo_hide_mode'    => 'message',
			'msg_geo_blocked'  => 'old blocked',
		);
		Functions\when( 'get_post_meta' )->alias(
			static fn( $id, $key ) => ( '_ffc_geofence_config' === $key ) ? $existing : array()
		);

		$_POST = array(
			'ffc_form_nonce' => 'ok',
			'ffc_geofence'   => array(
				// geo_enabled absent → '0'
				'geo_areas'       => 'should-not-overwrite',
				'msg_geo_blocked' => 'spurious',
			),
		);

		$this->handler->save_form_data( 10 );

		$merged = $written['_ffc_geofence_config'];
		$this->assertSame( '0', $merged['geo_enabled'] );
		$this->assertSame( '-23.55,-46.63,500', $merged['geo_areas'] );
		$this->assertSame( 'old blocked', $merged['msg_geo_blocked'] );
	}

	/**
	 * Nested toggle: geo_enabled ON + geo_ip_areas_permissive OFF →
	 * permissive sub-options (ip_area_source / ids / areas) preserved.
	 */
	public function test_ip_permissive_off_preserves_ip_area_fields(): void {
		$bag = $this->stub_for_save();
		$written = &$bag[0];

		$existing = array(
			'geo_ip_areas_permissive'  => '1',
			'geo_ip_area_source'       => 'custom',
			'geo_ip_areas'             => 'old-ip-areas',
		);
		Functions\when( 'get_post_meta' )->alias(
			static fn( $id, $key ) => ( '_ffc_geofence_config' === $key ) ? $existing : array()
		);

		$_POST = array(
			'ffc_form_nonce' => 'ok',
			'ffc_geofence'   => array(
				'geo_enabled'     => '1',                 // outer master on
				// geo_ip_areas_permissive absent → '0'
				'geo_ip_areas'    => 'should-not-overwrite',
				// ≥25 chars each so the geo message-length gate passes.
				'msg_geo_blocked' => 'This form is not available in your region.',
				'msg_geo_error'   => 'We could not verify your location. Try again.',
			),
		);

		$this->handler->save_form_data( 10 );

		$merged = $written['_ffc_geofence_config'];
		$this->assertSame( '0', $merged['geo_ip_areas_permissive'] );
		$this->assertSame( 'old-ip-areas', $merged['geo_ip_areas'], 'IP areas preserved when permissive off' );
	}

	// ==================================================================
	// sanitize_schedule_exception_config() (#366 Sprint 2)
	// ==================================================================

	public function test_schedule_exception_toggle_absent_defaults_to_off(): void {
		$result = $this->invoke_static( 'sanitize_schedule_exception_config', array( array() ) );

		$this->assertSame( '0', $result['schedule_exception_enabled'] );
		$this->assertSame( '', $result['class_time_start'] );
		$this->assertSame( '', $result['class_time_end'] );
		$this->assertSame( 'now', $result['schedule_default_mode'], 'default mode defaults to "now" when unset' );
	}

	public function test_schedule_exception_toggle_present_records_on(): void {
		$result = $this->invoke_static( 'sanitize_schedule_exception_config', array( array(
			'schedule_exception_enabled' => '1',
			'class_time_start'           => '08:00',
			'class_time_end'             => '19:30',
			'schedule_default_mode'      => 'manual',
		) ) );

		$this->assertSame( '1', $result['schedule_exception_enabled'] );
		$this->assertSame( '08:00', $result['class_time_start'] );
		$this->assertSame( '19:30', $result['class_time_end'] );
		$this->assertSame( 'manual', $result['schedule_default_mode'] );
	}

	public function test_schedule_exception_default_mode_whitelists(): void {
		$result = $this->invoke_static( 'sanitize_schedule_exception_config', array( array(
			'schedule_default_mode' => 'whatever-the-attacker-sent',
		) ) );

		$this->assertSame( 'now', $result['schedule_default_mode'], 'unknown mode folds back to "now"' );
	}

	public function test_the_event_date_is_kept_only_as_a_real_date_and_an_end_after_the_start(): void {
		$result = $this->invoke_static( 'sanitize_schedule_exception_config', array( array(
			'class_date_start' => '2025-12-19',
			'class_date_end'   => '2025-12-20',
		) ) );
		$this->assertSame( '2025-12-19', $result['class_date_start'] );
		$this->assertSame( '2025-12-20', $result['class_date_end'] );

		$result = $this->invoke_static( 'sanitize_schedule_exception_config', array( array(
			'class_date_start' => '2025-12-19',
			'class_date_end'   => '2025-12-18',
		) ) );
		$this->assertSame( '', $result['class_date_end'], 'an End before the Start reads as a one-day event' );

		$result = $this->invoke_static( 'sanitize_schedule_exception_config', array( array(
			'class_date_start' => '<script>',
			'class_date_end'   => '2025-12-20',
		) ) );
		$this->assertSame( array( '', '' ), array( $result['class_date_start'], $result['class_date_end'] ), 'no valid start, no event date' );
	}

	public function test_schedule_exception_empty_class_times_stay_empty(): void {
		// Empty strings preserve the "fall back to geofence baseline"
		// semantic. The helper must NOT replace them with a default time.
		$result = $this->invoke_static( 'sanitize_schedule_exception_config', array( array(
			'schedule_exception_enabled' => '1',
			'class_time_start'           => '',
			'class_time_end'             => '',
		) ) );

		$this->assertSame( '', $result['class_time_start'] );
		$this->assertSame( '', $result['class_time_end'] );
	}

	public function test_save_form_data_persists_schedule_exception_keys(): void {
		$bag     = $this->stub_for_save();
		$written = &$bag[0];

		Functions\when( 'get_post_meta' )->justReturn( array() );

		$_POST = array(
			'ffc_form_nonce' => 'ok',
			'ffc_geofence'   => array(
				'schedule_exception_enabled' => '1',
				'class_time_start'           => '08:00',
				'class_time_end'             => '17:30',
				'schedule_default_mode'      => 'manual',
			),
		);

		$this->handler->save_form_data( 10 );

		$this->assertArrayHasKey( '_ffc_geofence_config', $written );
		$merged = $written['_ffc_geofence_config'];
		$this->assertSame( '1', $merged['schedule_exception_enabled'] );
		$this->assertSame( '08:00', $merged['class_time_start'] );
		$this->assertSame( '17:30', $merged['class_time_end'] );
		$this->assertSame( 'manual', $merged['schedule_default_mode'] );
	}

	// ==================================================================
	// Remaining save branches and the post-save notices
	// ==================================================================

	public function test_save_form_data_refuses_a_user_who_cannot_edit_the_post(): void {
		Functions\when( 'wp_verify_nonce' )->justReturn( true );
		Functions\when( 'wp_unslash' )->returnArg();
		$checked = null;
		Functions\when( 'current_user_can' )->alias(
			static function ( $cap, $id = null ) use ( &$checked ) {
				$checked = array( $cap, $id );
				return false;
			}
		);
		$touched = false;
		Functions\when( 'delete_post_meta' )->alias(
			static function () use ( &$touched ) {
				$touched = true;
				return true;
			}
		);

		$_POST = array( 'ffc_form_nonce' => 'ok' );
		$this->handler->save_form_data( 42 );

		$this->assertSame( array( 'edit_post', 42 ), $checked );
		$this->assertFalse( $touched, 'nothing is reset or written without edit_post' );
	}

	public function test_save_fields_meta_drops_rows_with_nothing_to_store(): void {
		$bag     = $this->stub_for_save();
		$written = &$bag[0];
		Functions\when( 'get_post_meta' )->justReturn( array() );

		$_POST = array(
			'ffc_form_nonce' => 'ok',
			'ffc_fields'     => array(
				array( 'type' => 'text' ),
				array(
					'label' => 'Name',
					'name'  => 'nome',
					'type'  => 'text',
				),
			),
		);
		$this->handler->save_form_data( 10 );

		$this->assertCount( 1, $written['_ffc_form_fields'] );
		$this->assertSame( 'Name', $written['_ffc_form_fields'][0]['label'] );
	}

	public function test_every_gated_config_section_is_written_when_its_toggle_is_on(): void {
		$bag     = $this->stub_for_save();
		$written = &$bag[0];
		Functions\when( 'get_post_meta' )->justReturn( '' );

		$_POST = array(
			'ffc_form_nonce' => 'ok',
			'ffc_config'     => array(
				'pdf_layout'           => '{{auth_code}} {{name}} {{cpf_rf}}',
				'send_admin_email'     => '1',
				'email_admin'          => 'boss@example.org',
				'restrictions'         => array(
					'allowlist' => '1',
					'denylist'  => '1',
					'ticket'    => '1',
				),
				'allowed_users_list'   => "111\n222",
				'denied_users_list'    => '333',
				'generated_codes_list' => 'ABC',
				'quiz_enabled'         => '1',
				'quiz_passing_score'   => '80',
				'quiz_max_attempts'    => '3',
				'quiz_show_score'      => '1',
				'quiz_reset_on_leave'  => '1',
			),
		);
		$this->handler->save_form_data( 10 );

		$config = $written['_ffc_form_config'];
		$this->assertSame( 'boss@example.org', $config['email_admin'] );
		$this->assertSame( "111\n222", $config['allowed_users_list'] );
		$this->assertSame( '333', $config['denied_users_list'] );
		$this->assertSame( 'ABC', $config['generated_codes_list'] );
		$this->assertArrayNotHasKey( 'validation_code', $config, 'the password toggle stayed off' );
		$this->assertSame( 80, $config['quiz_passing_score'] );
		$this->assertSame( 3, $config['quiz_max_attempts'] );
		$this->assertSame( '1', $config['quiz_show_score'] );
		$this->assertSame( '0', $config['quiz_show_correct'] );
		$this->assertSame( '1', $config['quiz_reset_on_leave'], 'The leave-the-window reset is stored (#1731).' );
	}

	/**
	 * #1745 — the leave level is a closed list: Strict is kept, anything
	 * that is not a level is stored as Off.
	 */
	public function test_the_quiz_leave_level_is_kept_or_falls_to_off(): void {
		foreach ( array( '2' => '2', 'on' => '0' ) as $posted => $stored ) {
			$bag     = $this->stub_for_save();
			$written = &$bag[0];
			Functions\when( 'get_post_meta' )->justReturn( '' );
			$_POST = array(
				'ffc_form_nonce' => 'ok',
				'ffc_config'     => array(
					'pdf_layout'          => '{{auth_code}} {{name}} {{cpf_rf}}',
					'quiz_enabled'        => '1',
					'quiz_reset_on_leave' => $posted,
				),
			);
			$this->handler->save_form_data( 10 );
			$this->assertSame( $stored, $written['_ffc_form_config']['quiz_reset_on_leave'], "posted {$posted}" );
			unset( $written );
		}
	}

	public function test_a_layout_missing_a_required_tag_refuses_the_save(): void {
		$bag       = $this->stub_for_save();
		$written   = &$bag[0];
		$transient = array();
		Functions\when( 'set_transient' )->alias(
			static function ( $key, $value ) use ( &$transient ) {
				$transient[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\expect( 'add_filter' )->once()->with( 'redirect_post_location', array( \FreeFormCertificate\Admin\FormEditorSaveHandler::class, 'drop_updated_message' ) );

		$_POST = array(
			'ffc_form_nonce' => 'ok',
			'ffc_config'     => array(
				'pdf_layout' => '{{name}} {{cpf_rf}}',
			),
		);
		$this->handler->save_form_data( 10 );

		$this->assertArrayNotHasKey( '_ffc_form_config', $written, 'nothing is written while a required tag is missing' );
		$this->assertContains( '{{auth_code}}', $transient['ffc_save_error_1'] );
	}

	public function test_a_refused_save_drops_the_post_updated_message(): void {
		Functions\when( 'remove_query_arg' )->alias(
			static function ( $key, $url ) {
				list( $base, $query ) = explode( '?', (string) $url, 2 );
				parse_str( $query, $args );
				unset( $args[ $key ] );
				return $base . '?' . http_build_query( $args );
			}
		);

		$this->assertSame(
			'post.php?post=10&action=edit',
			\FreeFormCertificate\Admin\FormEditorSaveHandler::drop_updated_message( 'post.php?post=10&action=edit&message=1' )
		);
	}

	public function test_a_layout_pointing_at_html_is_saved_with_a_warning(): void {
		$bag       = $this->stub_for_save();
		$written   = &$bag[0];
		$transient = array();
		Functions\when( 'set_transient' )->alias(
			static function ( $key, $value ) use ( &$transient ) {
				$transient[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'get_post_meta' )->justReturn( '' );

		$_POST = array(
			'ffc_form_nonce' => 'ok',
			'ffc_config'     => array(
				'pdf_layout' => '<img src="https://x.test/wp-content/plugins/ffcertificate/html/logo.png"> {{auth_code}} {{name}} {{cpf_rf}}',
				'bg_image'   => 'https://x.test/wp-content/plugins/ffcertificate/html/bg.jpg',
			),
		);
		$this->handler->save_form_data( 10 );

		$this->assertArrayHasKey( '_ffc_form_config', $written, 'the html/ link warning is non-blocking' );
		$this->assertSame(
			array( 'https://x.test/wp-content/plugins/ffcertificate/html/logo.png', 'https://x.test/wp-content/plugins/ffcertificate/html/bg.jpg' ),
			$transient['ffc_html_lint_1']
		);
	}

	public function test_geofence_ip_area_fields_are_saved_when_ip_permissive_is_on(): void {
		$bag     = $this->stub_for_save();
		$written = &$bag[0];
		Functions\when( 'get_post_meta' )->justReturn( '' );

		$_POST = array(
			'ffc_form_nonce' => 'ok',
			'ffc_geofence'   => array(
				'geo_enabled'              => '1',
				'geo_ip_enabled'           => '1',
				'geo_ip_areas_permissive'  => '1',
				'geo_ip_area_source'       => 'somewhere-else',
				'geo_ip_area_location_ids' => array( 'sp', array( 'nested' ), 'rj' ),
				'geo_ip_areas'             => '-23.5, -46.6, 5000',
				'msg_geo_blocked'          => 'You are outside the allowed area for this form.',
				'msg_geo_error'            => 'We could not determine where you are right now.',
			),
		);
		$this->handler->save_form_data( 10 );

		$geo = $written['_ffc_geofence_config'];
		$this->assertSame( 'custom', $geo['geo_ip_area_source'], 'an unknown source folds to custom' );
		$this->assertSame( array( 'sp', 'rj' ), $geo['geo_ip_area_location_ids'] );
		$this->assertSame( '-23.5, -46.6, 5000', $geo['geo_ip_areas'] );
	}

	public function test_an_invalid_geofence_is_not_saved_and_routes_its_errors(): void {
		$bag       = $this->stub_for_save();
		$written   = &$bag[0];
		$transient = array();
		Functions\when( 'set_transient' )->alias(
			static function ( $key, $value ) use ( &$transient ) {
				$transient[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'get_post_meta' )->justReturn( '' );

		$_POST = array(
			'ffc_form_nonce' => 'ok',
			'ffc_geofence'   => array(
				'geo_enabled'     => '1',
				'geo_gps_enabled' => '1',
				'geo_areas'       => '',
			),
		);
		$this->handler->save_form_data( 10 );

		$this->assertArrayNotHasKey( '_ffc_geofence_config', $written );
		$this->assertNotEmpty( $transient['ffc_geofence_error_1'] );
		$this->assertContains( 'geolocation', $transient['ffc_geofence_error_tabs_1'] );
	}

	public function test_first_enable_of_public_access_generates_a_hash_and_defaults_to_audit(): void {
		$bag     = $this->stub_for_save();
		$written = &$bag[0];
		Functions\when( 'get_post_meta' )->justReturn( '' );

		$_POST = array(
			'ffc_form_nonce' => 'ok',
			'ffc_csv_public' => array(
				'enabled'       => '1',
				'reset_counter' => '1',
				'cpf_mode'      => 'none',
			),
		);
		$this->handler->save_form_data( 10 );

		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $written['_ffc_csv_public_hash'] );
		$this->assertArrayNotHasKey( '_ffc_csv_public_count', $written, 'Resetting the counter is a button since #1755; the save ignores the old field.' );
		$this->assertSame( 'audit', $written['_ffc_csv_public_cpf_mode'], 'a just-enabled download always logs who pulled it' );
	}

	public function test_save_keeps_an_existing_hash_and_an_unknown_mode_reads_as_none(): void {
		$bag     = $this->stub_for_save();
		$written = &$bag[0];
		Functions\when( 'get_post_meta' )->alias(
			static function ( $id, $key ) {
				if ( '_ffc_csv_public_hash' === $key ) {
					return 'oldhash';
				}
				return '_ffc_csv_public_enabled' === $key ? '1' : '';
			}
		);

		$_POST = array(
			'ffc_form_nonce' => 'ok',
			'ffc_csv_public' => array(
				'enabled'         => '1',
				'regenerate_hash' => '1',
				'cpf_mode'        => 'bogus',
			),
		);
		$this->handler->save_form_data( 10 );

		$this->assertArrayNotHasKey( '_ffc_csv_public_hash', $written, 'Regenerating is a button since #1755; a posted regenerate_hash no longer replaces the hash on save.' );
		$this->assertSame( 'none', $written['_ffc_csv_public_cpf_mode'], 'already enabled: an explicit none is respected' );
		$this->assertArrayNotHasKey( '_ffc_csv_public_count', $written );
	}

	public function test_the_cpf_whitelist_keeps_only_distinct_eleven_digit_cpfs(): void {
		$bag     = $this->stub_for_save();
		$written = &$bag[0];
		Functions\when( 'get_post_meta' )->justReturn( 'hash' );

		$_POST = array(
			'ffc_form_nonce' => 'ok',
			'ffc_csv_public' => array(
				'enabled'       => '1',
				'cpf_mode'      => 'whitelist',
				'cpf_whitelist' => "123.456.789-01\n12345678901, 999\r\n987.654.321-00",
			),
		);
		$this->handler->save_form_data( 10 );

		$this->assertSame( 'whitelist', $written['_ffc_csv_public_cpf_mode'] );
		$this->assertSame( "12345678901\n98765432100", $written['_ffc_csv_public_cpf_whitelist'] );
	}

	public function test_an_emptied_cpf_whitelist_is_deleted(): void {
		$this->stub_for_save();
		Functions\when( 'get_post_meta' )->justReturn( 'hash' );
		$deleted = array();
		Functions\when( 'delete_post_meta' )->alias(
			static function ( $id, $key ) use ( &$deleted ): bool {
				$deleted[] = $key;
				return true;
			}
		);

		$_POST = array(
			'ffc_form_nonce' => 'ok',
			'ffc_csv_public' => array(
				'enabled'       => '1',
				'cpf_whitelist' => "  \n ",
			),
		);
		$this->handler->save_form_data( 10 );

		$this->assertContains( '_ffc_csv_public_cpf_whitelist', $deleted );
	}

	public function test_device_limit_threshold_and_message_are_clamped_and_stored(): void {
		$bag     = $this->stub_for_save();
		$written = &$bag[0];
		Functions\when( 'get_post_meta' )->justReturn( '' );

		$_POST = array(
			'ffc_form_nonce'   => 'ok',
			'ffc_device_limit' => array(
				'enabled'   => '1',
				'threshold' => '40',
				'message'   => 'This device already submitted.',
			),
		);
		$this->handler->save_form_data( 10 );

		$this->assertSame( 12, $written['_ffc_device_match_threshold'] );
		$this->assertSame( 'This device already submitted.', $written['_ffc_device_limit_message'] );
	}

	/**
	 * Answer get_current_screen() with a screen of the given post type.
	 *
	 * @param string $post_type Post type of the screen.
	 */
	private function on_screen( string $post_type ): void {
		$screen            = new \stdClass();
		$screen->post_type = $post_type;
		Functions\when( 'get_current_screen' )->justReturn( $screen );
	}

	public function test_display_save_errors_reads_nothing_outside_the_form_screen(): void {
		foreach ( array( 'post', '' ) as $post_type ) {
			$this->on_screen( $post_type );
			$reads = 0;
			Functions\when( 'get_transient' )->alias(
				static function () use ( &$reads ) {
					++$reads;
					return array( '{{name}}' );
				}
			);

			ob_start();
			$this->handler->display_save_errors();
			$html = (string) ob_get_clean();

			$this->assertSame( 0, $reads, "No transient is read on a '{$post_type}' screen (#3145)." );
			$this->assertSame( '', $html );
		}
	}

	public function test_display_save_errors_reads_nothing_without_a_screen(): void {
		Functions\when( 'get_current_screen' )->justReturn( null );
		$reads = 0;
		Functions\when( 'get_transient' )->alias(
			static function () use ( &$reads ) {
				++$reads;
				return false;
			}
		);

		$this->handler->display_save_errors();

		$this->assertSame( 0, $reads );
	}

	/**
	 * Run display_save_errors() with the given transients present.
	 *
	 * @param array<string, mixed> $transients Key (without the user suffix) => value.
	 * @return array{0: string, 1: array<int, string>} Output and deleted keys.
	 */
	private function display_with( array $transients ): array {
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		$this->on_screen( 'ffc_form' );
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_html_e' )->alias( static function ( $t ) { echo $t; } );
		Functions\when( 'get_transient' )->alias(
			static function ( $key ) use ( $transients ) {
				return $transients[ preg_replace( '/_7$/', '', $key ) ] ?? false;
			}
		);
		$deleted = array();
		Functions\when( 'delete_transient' )->alias(
			static function ( $key ) use ( &$deleted ) {
				$deleted[] = $key;
				return true;
			}
		);

		ob_start();
		$this->handler->display_save_errors();
		return array( (string) ob_get_clean(), $deleted );
	}

	public function test_display_save_errors_lists_the_missing_tags(): void {
		list( $html, $deleted ) = $this->display_with( array( 'ffc_save_error' => array( '{{name}}', array( 'x' ), '{{cpf_rf}}' ) ) );

		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( '<code>{{name}}, {{cpf_rf}}</code>', $html, 'a non-scalar entry is dropped' );
		$this->assertStringContainsString( 'The form was not saved.', $html, 'The notice says nothing was saved, not only that something is missing.' );
		$this->assertSame( array( 'ffc_save_error_7' ), $deleted );
	}

	public function test_display_save_errors_lists_geofence_errors_and_clears_the_tab_routing(): void {
		list( $html, $deleted ) = $this->display_with( array( 'ffc_geofence_error' => array( 'Areas are required.', array( 'x' ) ) ) );

		$this->assertStringContainsString( 'Geolocation Configuration Error:', $html );
		$this->assertStringContainsString( '<li>Areas are required.</li>', $html );
		$this->assertStringContainsString( '<li></li>', $html );
		$this->assertSame( array( 'ffc_geofence_error_7', 'ffc_geofence_error_tabs_7' ), $deleted );
	}

	/**
	 * A template 50 that declares one required field, and records of what the
	 * save writes (#2581).
	 *
	 * @return \ArrayObject<string, array<mixed>> Keys `meta`, `deleted` and `transients`.
	 */
	private function stub_template_link(): \ArrayObject {
		$bag              = new \ArrayObject( array( 'meta' => array(), 'deleted' => array(), 'transients' => array() ) );
		$post             = new \WP_Post( (object) array( 'ID' => 50 ) );
		$post->post_type   = 'ffc_cert_template';
		$post->post_status = 'publish';
		Functions\when( 'get_post' )->alias( static fn( $id ) => 50 === (int) $id ? $post : null );
		Functions\when( 'get_post_meta' )->alias(
			static function ( $id, $key ) {
				if ( 50 === (int) $id && '_ffc_template_fields' === $key ) {
					return array( array( 'key' => 'local', 'label' => 'Place', 'required' => '1' ), array( 'key' => 'acao', 'label' => 'Action' ) );
				}
				if ( 11 === (int) $id && '_ffc_template_values' === $key ) {
					return array( 'old_key' => 'kept' );
				}
				return '';
			}
		);
		Functions\when( 'update_post_meta' )->alias(
			static function ( $id, $key, $value ) use ( $bag ) {
				$bag['meta'] = array_merge( $bag['meta'], array( $key => $value ) );
				return true;
			}
		);
		Functions\when( 'delete_post_meta' )->alias(
			static function ( $id, $key ) use ( $bag ) {
				$bag['deleted'] = array_merge( $bag['deleted'], array( $key ) );
				return true;
			}
		);
		Functions\when( 'set_transient' )->alias(
			static function ( $key, $value ) use ( $bag ) {
				$bag['transients'] = array_merge( $bag['transients'], array( $key => $value ) );
				return true;
			}
		);
		Functions\when( 'get_current_user_id' )->justReturn( 3 );
		Functions\when( 'wp_unslash' )->returnArg();
		return $bag;
	}

	public function test_a_form_set_to_a_template_stores_the_reference_and_only_that_templates_values(): void {
		$bag   = $this->stub_template_link();
		$_POST = array(
			'ffc_layout_source'      => 'template',
			'ffc_layout_template_id' => '50',
			'ffc_template_values'    => array(
				'50' => array( 'local' => 'Sala 2', 'intruso' => 'x' ),
				'60' => array( 'local' => 'other template' ),
			),
		);

		$this->invoke( 'save_template_link_meta', array( 11 ) );

		$this->assertSame( 50, $bag['meta']['_ffc_layout_template_id'] );
		$this->assertSame( array( 'old_key' => 'kept', 'local' => 'Sala 2', 'acao' => '' ), $bag['meta']['_ffc_template_values'], 'a value for a removed field stays stored; an undeclared key is dropped' );
		$this->assertSame( array(), $bag['transients'], 'the required field is filled' );
		$_POST = array();
	}

	public function test_a_required_template_field_left_empty_saves_with_a_warning(): void {
		$bag   = $this->stub_template_link();
		$_POST = array(
			'ffc_layout_source'      => 'template',
			'ffc_layout_template_id' => '50',
		);

		$this->invoke( 'save_template_link_meta', array( 11 ) );

		$this->assertSame( 50, $bag['meta']['_ffc_layout_template_id'] );
		$this->assertSame( array( 'Place' ), $bag['transients']['ffc_save_template_values_warning_3'] );
		$_POST = array();
	}

	public function test_own_layout_or_an_unusable_template_drops_the_reference(): void {
		foreach ( array( array( 'ffc_layout_source' => 'own', 'ffc_layout_template_id' => '50' ), array( 'ffc_layout_source' => 'template', 'ffc_layout_template_id' => '99' ) ) as $post ) {
			$bag   = $this->stub_template_link();
			$_POST = $post;
			$this->invoke( 'save_template_link_meta', array( 11 ) );
			$this->assertSame( array( '_ffc_layout_template_id' ), $bag['deleted'] );
			$this->assertSame( array(), $bag['meta'], 'the values stay for a return to the template' );
		}
		$_POST = array();
	}

	public function test_a_save_without_the_layout_source_leaves_the_reference_alone(): void {
		$bag   = $this->stub_template_link();
		$_POST = array();
		$this->invoke( 'save_template_link_meta', array( 11 ) );
		$this->assertSame( array(), $bag['deleted'] );
		$this->assertSame( array(), $bag['meta'] );
	}

	/**
	 * Signers 1 (active) and 2 (inactive), and form 11 naming `$current`.
	 *
	 * @return \ArrayObject<string, array<mixed>> Keys `meta` and `deleted`.
	 */
	private function stub_signers( string $current ): \ArrayObject {
		$bag = $this->stub_template_link();
		Functions\when( 'get_option' )->alias(
			static fn( $key, $default = false ) => 'ffc_certificate_signers' === $key
				? array( array( 'id' => 1, 'user_id' => 7, 'active' => true ), array( 'id' => 2, 'user_id' => 8, 'active' => false ) )
				: ( 'ffc_settings' === $key ? self::REQUIRED_TAGS_SETTINGS : array() )
		);
		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key ) => '_ffc_signer_id' === $key ? $current : '' );
		return $bag;
	}

	public function test_a_form_stores_an_active_signer_and_keeps_its_own_inactive_one(): void {
		$bag   = $this->stub_signers( '' );
		$_POST = array( 'ffc_signer_id' => '1' );
		$this->invoke( 'save_signer_meta', array( 11 ) );
		$this->assertSame( 1, $bag['meta']['_ffc_signer_id'] );

		$bag   = $this->stub_signers( '' );
		$_POST = array( 'ffc_signer_id' => '2' );
		$this->invoke( 'save_signer_meta', array( 11 ) );
		$this->assertSame( array(), $bag['meta'], 'an inactive signer is not a new choice' );

		$bag   = $this->stub_signers( '2' );
		$_POST = array( 'ffc_signer_id' => '2' );
		$this->invoke( 'save_signer_meta', array( 11 ) );
		$this->assertSame( 2, $bag['meta']['_ffc_signer_id'], 'a form keeps the signer it already had' );

		$bag   = $this->stub_signers( '1' );
		$_POST = array( 'ffc_signer_id' => '0' );
		$this->invoke( 'save_signer_meta', array( 11 ) );
		$this->assertSame( array( '_ffc_signer_id' ), $bag['deleted'] );
		$_POST = array();
	}

	public function test_each_signer_position_saves_under_its_own_key(): void {
		$bag   = $this->stub_signers( '' );
		$_POST = array(
			'ffc_signer_id'   => '0',
			'ffc_signer_id_2' => '1',
			'ffc_signer_id_3' => '2',
		);
		$this->invoke( 'save_signer_meta', array( 11 ) );
		$this->assertSame( array( '_ffc_signer_id_2' => 1 ), $bag['meta'], 'an inactive signer is not a new choice in any position' );
		$this->assertSame( array( '_ffc_signer_id' ), $bag['deleted'] );

		$bag   = $this->stub_signers( '' );
		$_POST = array( 'ffc_signer_id_3' => '1' );
		$this->invoke( 'save_signer_meta', array( 11 ) );
		$this->assertSame( array( '_ffc_signer_id_3' => 1 ), $bag['meta'], 'a position the form did not post is left alone' );
		$this->assertSame( array(), $bag['deleted'] );
		$_POST = array();
	}

	public function test_the_event_date_is_saved_when_another_geofence_setting_fails(): void {
		// GPS on with no area fails validation; the event date typed on the
		// same save has no part in it and is kept (#2626).
		$bag   = $this->stub_template_link();
		Functions\when( 'sanitize_textarea_field' )->alias( static fn( $v ) => trim( (string) $v ) );
		$_POST = array(
			'ffc_geofence' => array(
				'_save'            => '1',
				'geo_enabled'      => '1',
				'geo_gps_enabled'  => '1',
				'geo_area_source'  => 'custom',
				'geo_areas'        => '',
				'class_date_start' => '2026-03-10',
				'class_date_end'   => '2026-03-12',
			),
		);
		$this->invoke( 'save_geofence_meta', array( 11 ) );

		$this->assertArrayHasKey( 'ffc_geofence_error_3', $bag['transients'], 'the error is still reported' );
		$saved = $bag['meta']['_ffc_geofence_config'] ?? null;
		$this->assertIsArray( $saved, 'the event date is written' );
		$this->assertSame( '2026-03-10', $saved['class_date_start'] );
		$this->assertSame( '2026-03-12', $saved['class_date_end'] );
		$this->assertArrayNotHasKey( 'geo_enabled', $saved, 'what failed is not written' );
		$_POST = array();
	}
}
