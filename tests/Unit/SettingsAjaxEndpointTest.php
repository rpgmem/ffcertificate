<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use FreeFormCertificate\Admin\SettingsAjaxEndpoint;
use FreeFormCertificate\Tests\Support\CallLog;

/**
 * Tests for the generic admin settings AJAX endpoint introduced in 6.5.4.
 *
 * @covers \FreeFormCertificate\Admin\SettingsAjaxEndpoint
 */
class SettingsAjaxEndpointTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/**
	 * The `$wpdb` an earlier test left in the process, restored on teardown.
	 *
	 * @var mixed
	 */
	private $previous_wpdb;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		// The writers record to the activity log; that is covered elsewhere.
		\FreeFormCertificate\Core\ActivityLog::disable_logging();
		Functions\when( 'get_current_user_id' )->justReturn( 1 );

		// The write takes a database lock (#1902). Without a `$wpdb` it is
		// skipped, so every test chooses one rather than inheriting it.
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']     = null;
		Functions\when( 'wp_cache_delete' )->justReturn( true );

		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_key' )->alias( function ( $key ) {
			return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
		} );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'add_action' )->justReturn( true );
		Functions\when( 'check_ajax_referer' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( true );

		// Make wp_send_json_* throw so tests can detect early-exit branches.
		Functions\when( 'wp_send_json_error' )->alias( function ( $data = null ) {
			$msg = is_array( $data ) && isset( $data['message'] ) ? $data['message'] : 'error';
			throw new \RuntimeException( 'json_error: ' . $msg );
		} );
		Functions\when( 'wp_send_json_success' )->alias( function ( $data = null ) {
			throw new \RuntimeException( 'json_success: ' . wp_json_encode( $data ) );
		} );
		// wp_json_encode shim — Brain Monkey doesn't ship one.
		if ( ! function_exists( 'wp_json_encode' ) ) {
			// phpcs:ignore Generic.PHP.LowerCaseConstant
			eval( 'function wp_json_encode( $data ) { return json_encode( $data ); }' );
		}
	}

	protected function tearDown(): void {
		\FreeFormCertificate\Core\ActivityLog::enable_logging();
		unset( $_POST['key'], $_POST['value'], $_POST['nonce'] );
		$GLOBALS['wpdb'] = $this->previous_wpdb;
		Monkey\tearDown();
		parent::tearDown();
	}

	// ==================================================================
	// Allowlist
	// ==================================================================

	public function test_allowlist_includes_the_two_admin_bypass_keys(): void {
		$list = SettingsAjaxEndpoint::allowlist();
		$this->assertArrayHasKey( 'admin_bypass_datetime', $list );
		$this->assertArrayHasKey( 'admin_bypass_geo', $list );
		$this->assertSame( 'ffc_geolocation_settings', $list['admin_bypass_datetime']['option'] );
		$this->assertSame( 'bool', $list['admin_bypass_datetime']['type'] );
		$this->assertSame( 'ffc_manage_settings', $list['admin_bypass_datetime']['cap'] );
	}

	public function test_allowlist_includes_ip_shadow_logging(): void {
		// #901 — the IP Diagnostics shadow-logging toggle autosaves into its
		// own option under the standard settings cap.
		$list = SettingsAjaxEndpoint::allowlist();
		$this->assertArrayHasKey( 'shadow_logging', $list );
		$this->assertSame( 'ffc_ip_diagnostics_settings', $list['shadow_logging']['option'] );
		$this->assertSame( 'bool', $list['shadow_logging']['type'] );
		$this->assertSame( 'ffc_manage_settings', $list['shadow_logging']['cap'] );
	}

	public function test_email_kill_switch_toggles_require_dangerzone(): void {
		// #739 §4.4 — both the inverted "enable emails" toggle and the raw
		// kill-switch slot carry the dangerzone sub-cap.
		$list = SettingsAjaxEndpoint::allowlist();
		$this->assertSame( 'ffc_manage_settings_dangerzone', $list['emails_enabled']['cap'] );
		$this->assertSame( 'ffc_manage_settings_dangerzone', $list['disable_all_emails']['cap'] );
	}

	public function test_arming_the_uninstall_purge_requires_dangerzone(): void {
		// Arming it decides that deleting the plugin wipes every table, so it
		// is a Danger Zone action like the purge itself (#2343).
		$list = SettingsAjaxEndpoint::allowlist();
		$this->assertSame( 'ffc_manage_settings_dangerzone', $list['delete_data_on_uninstall']['cap'] );
		$this->assertSame( 'ffc_settings', $list['delete_data_on_uninstall']['option'] );
	}

	/**
	 * Settings that delete data or switch the audit trail off need the
	 * Danger Zone capability on the autosave too (#2338).
	 */
	public function test_destructive_settings_require_dangerzone(): void {
		$list = SettingsAjaxEndpoint::allowlist();
		foreach ( SettingsAjaxEndpoint::dangerzone_settings() as $key ) {
			$this->assertArrayHasKey( $key, $list, "{$key} is not autosaveable." );
			$this->assertSame( 'ffc_manage_settings_dangerzone', $list[ $key ]['cap'], $key );
		}
		$this->assertContains( 'cleanup_days', SettingsAjaxEndpoint::dangerzone_settings() );
		$this->assertContains( 'activity_log_item_pii_reveal', SettingsAjaxEndpoint::dangerzone_settings(), 'An audit item needs the Danger Zone.' );
		$this->assertNotContains( 'activity_log_item_cert_submissions', SettingsAjaxEndpoint::dangerzone_settings(), 'A secondary item does not.' );
	}

	public function test_bypass_for_admins_requires_manage_options(): void {
		$this->assertSame( 'manage_options', SettingsAjaxEndpoint::allowlist()['user_access_bypass_for_admins']['cap'] );
	}

	/**
	 * Date Messages → Settings, the user dashboard (#2503): the module's own
	 * option, under the capability that edits its rules, and only the days
	 * the control offers.
	 */
	public function test_the_dashboard_message_settings_save_into_the_module_option(): void {
		$list = SettingsAjaxEndpoint::allowlist();

		$days = $list['date_messages_notice_days'];
		$this->assertSame( 'ffc_date_messages_settings', $days['option'] );
		$this->assertSame( array( 'dashboard_notice_days' ), $days['path'] );
		$this->assertSame( 'ffc_manage_date_messages', $days['cap'] );
		$this->assertSame( '7', SettingsAjaxEndpoint::sanitize_value( '7', 'enum', $days ) );
		$this->assertNull( SettingsAjaxEndpoint::sanitize_value( '3', 'enum', $days ) );

		$hide = $list['date_messages_hide_disabled_rules'];
		$this->assertSame( 'ffc_date_messages_settings', $hide['option'] );
		$this->assertSame( array( 'hide_disabled_rules' ), $hide['path'] );
		$this->assertSame( 'bool', $hide['type'] );
		$this->assertSame( 'ffc_manage_date_messages', $hide['cap'] );
	}

	// ==================================================================
	// sanitize_value
	// ==================================================================

	public function test_sanitize_value_bool_truthy_strings(): void {
		$this->assertTrue( SettingsAjaxEndpoint::sanitize_value( '1', 'bool' ) );
		$this->assertTrue( SettingsAjaxEndpoint::sanitize_value( 'true', 'bool' ) );
		$this->assertTrue( SettingsAjaxEndpoint::sanitize_value( 'on', 'bool' ) );
		$this->assertTrue( SettingsAjaxEndpoint::sanitize_value( 'yes', 'bool' ) );
	}

	public function test_sanitize_value_bool_falsy_strings(): void {
		$this->assertFalse( SettingsAjaxEndpoint::sanitize_value( '0', 'bool' ) );
		$this->assertFalse( SettingsAjaxEndpoint::sanitize_value( '', 'bool' ) );
		$this->assertFalse( SettingsAjaxEndpoint::sanitize_value( 'false', 'bool' ) );
		$this->assertFalse( SettingsAjaxEndpoint::sanitize_value( 'random', 'bool' ) );
	}

	public function test_sanitize_value_bool_rejects_arrays(): void {
		$this->assertFalse( SettingsAjaxEndpoint::sanitize_value( array( 'on' ), 'bool' ) );
	}

	public function test_sanitize_value_enum_keeps_a_listed_value_and_refuses_the_rest(): void {
		$entry = array( 'options' => array( '0', '1', '2' ) );
		$this->assertSame( '2', SettingsAjaxEndpoint::sanitize_value( '2', 'enum', $entry ) );
		$this->assertSame( '1', SettingsAjaxEndpoint::sanitize_value( 1, 'enum', $entry ) );
		$this->assertNull( SettingsAjaxEndpoint::sanitize_value( '3', 'enum', $entry ) );
		$this->assertNull( SettingsAjaxEndpoint::sanitize_value( array( '1' ), 'enum', $entry ) );
		$this->assertNull( SettingsAjaxEndpoint::sanitize_value( '1', 'enum' ), 'No list, no value.' );
	}

	public function test_sanitize_value_unknown_type_returns_null(): void {
		$this->assertNull( SettingsAjaxEndpoint::sanitize_value( '1', 'unknown' ) );
	}

	// ==================================================================
	// sanitize_value — int
	// ==================================================================

	public function test_sanitize_value_int_casts_numeric_strings(): void {
		$this->assertSame( 42, SettingsAjaxEndpoint::sanitize_value( '42', 'int' ) );
		$this->assertSame( 0, SettingsAjaxEndpoint::sanitize_value( '', 'int' ) );
		$this->assertSame( 0, SettingsAjaxEndpoint::sanitize_value( 'not a number', 'int' ) );
	}

	public function test_sanitize_value_int_rejects_arrays(): void {
		$this->assertSame( 0, SettingsAjaxEndpoint::sanitize_value( array( 5 ), 'int' ) );
	}

	public function test_sanitize_value_int_clamps_to_min(): void {
		$this->assertSame( 10, SettingsAjaxEndpoint::sanitize_value( '5', 'int', array( 'min' => 10 ) ) );
	}

	public function test_sanitize_value_int_clamps_to_max(): void {
		$this->assertSame( 100, SettingsAjaxEndpoint::sanitize_value( '999', 'int', array( 'max' => 100 ) ) );
	}

	public function test_sanitize_value_int_clamps_both_sides(): void {
		$entry = array( 'min' => 1, 'max' => 10 );
		$this->assertSame( 1, SettingsAjaxEndpoint::sanitize_value( '0', 'int', $entry ) );
		$this->assertSame( 5, SettingsAjaxEndpoint::sanitize_value( '5', 'int', $entry ) );
		$this->assertSame( 10, SettingsAjaxEndpoint::sanitize_value( '20', 'int', $entry ) );
	}

	// ==================================================================
	// sanitize_value — string
	// ==================================================================

	public function test_sanitize_value_string_default_uses_sanitize_text_field(): void {
		Functions\when( 'sanitize_text_field' )->alias( function ( $s ) {
			return trim( preg_replace( '/\s+/', ' ', strip_tags( (string) $s ) ) );
		} );
		$this->assertSame( 'hello world', SettingsAjaxEndpoint::sanitize_value( "  <b>hello</b>\n  world  ", 'string' ) );
	}

	public function test_sanitize_value_string_url_uses_esc_url_raw(): void {
		Functions\when( 'esc_url_raw' )->alias( function ( $u ) {
			return 'esc:' . $u;
		} );
		$this->assertSame(
			'esc:https://example.com/',
			SettingsAjaxEndpoint::sanitize_value( 'https://example.com/', 'string', array( 'as' => 'url' ) )
		);
	}

	public function test_sanitize_value_string_multiline_uses_sanitize_textarea_field(): void {
		Functions\when( 'sanitize_textarea_field' )->alias( function ( $s ) {
			// Trim and collapse only horizontal whitespace; preserve newlines.
			return rtrim( preg_replace( '/[ \t]+/', ' ', (string) $s ) );
		} );
		$this->assertSame(
			"first line\nsecond line",
			SettingsAjaxEndpoint::sanitize_value( "first  line\nsecond  line  ", 'string', array( 'as' => 'multiline_text' ) )
		);
	}

	public function test_sanitize_value_string_rejects_arrays(): void {
		$this->assertSame( '', SettingsAjaxEndpoint::sanitize_value( array( 'x' ), 'string' ) );
	}

	// ==================================================================
	// handle() — guards
	// ==================================================================

	public function test_handle_rejects_missing_key(): void {
		$_POST = array( 'nonce' => 'x', 'value' => '1' );

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'Missing setting key.' );
		SettingsAjaxEndpoint::handle();
	}

	public function test_handle_rejects_unknown_key(): void {
		$_POST = array( 'nonce' => 'x', 'key' => 'not_allowed', 'value' => '1' );

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'not exposed for incremental updates' );
		SettingsAjaxEndpoint::handle();
	}

	public function test_handle_rejects_without_capability(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		$_POST = array( 'nonce' => 'x', 'key' => 'admin_bypass_geo', 'value' => '1' );

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'do not have permission' );
		SettingsAjaxEndpoint::handle();
	}

	// ==================================================================
	// handle() — happy path
	// ==================================================================

	public function test_handle_persists_truthy_value_into_option_array(): void {
		$captured_option = null;
		Functions\when( 'get_option' )->justReturn( array( 'unrelated' => 'preserved' ) );
		Functions\when( 'update_option' )->alias( function ( $key, $value ) use ( &$captured_option ) {
			if ( 'ffc_geolocation_settings' === $key ) {
				$captured_option = $value;
			}
			return true;
		} );

		$_POST = array(
			'nonce' => 'x',
			'key'   => 'admin_bypass_geo',
			'value' => 'true',
		);

		try {
			SettingsAjaxEndpoint::handle();
		} catch ( \RuntimeException $e ) {
			$this->assertStringStartsWith( 'json_success', $e->getMessage() );
		}

		$this->assertSame( 'preserved', $captured_option['unrelated'] );
		$this->assertTrue( $captured_option['admin_bypass_geo'] );
	}

	// ==================================================================
	// handle() — concurrent saves (#1902)
	// ==================================================================

	/**
	 * A `$wpdb` double that answers GET_LOCK / RELEASE_LOCK and logs them.
	 *
	 * @param mixed    $grant What GET_LOCK returns ('1', '0' or null).
	 * @param string[] $log   Receives 'lock' / 'release' in call order.
	 */
	private function lock_db( $grant, array &$log ): object {
		return new class( $grant, $log ) {
			/** @var string */
			public $options = 'wp_options';
			/** @var mixed */
			private $grant;
			/** @var string[] */
			private $log;

			/**
			 * @param mixed    $grant Lock answer.
			 * @param string[] $log   Call log.
			 */
			public function __construct( $grant, array &$log ) {
				$this->grant = $grant;
				$this->log   = &$log;
			}

			/**
			 * @param string $sql  Query.
			 * @param mixed  ...$args Values.
			 */
			public function prepare( $sql, ...$args ): string {
				return $sql;
			}

			/**
			 * @param string $sql Query.
			 * @return mixed
			 */
			public function get_var( $sql ) {
				if ( false !== strpos( $sql, 'RELEASE_LOCK' ) ) {
					$this->log[] = 'release';
					return '1';
				}
				$this->log[] = 'lock';
				return $this->grant;
			}
		};
	}

	/**
	 * The option as this request booted with it, and as the database holds
	 * it after another save landed: get_option() answers the first until
	 * the request drops its boot-time `alloptions`.
	 *
	 * @param string[] $log Receives 'flush' when `alloptions` is dropped.
	 */
	private function stale_until_flushed( array &$log ): void {
		$flushed = false;
		Functions\when( 'wp_cache_delete' )->alias(
			function ( $key, $group = '' ) use ( &$flushed, &$log ) {
				if ( 'alloptions' === $key && 'options' === $group ) {
					$flushed = true;
					$log[]   = 'flush';
				}
				return true;
			}
		);
		Functions\when( 'get_option' )->alias(
			function () use ( &$flushed, &$log ) {
				$log[] = 'read';
				return $flushed
					? array( 'debug_pdf_generator' => true )
					: array();
			}
		);
	}

	public function test_handle_keeps_a_key_another_request_saved_after_this_one_booted(): void {
		$log     = array();
		$written = null;
		$this->stale_until_flushed( $log );
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) use ( &$written, &$log ) {
				$log[]   = 'write';
				$written = $value;
				return true;
			}
		);
		$GLOBALS['wpdb'] = $this->lock_db( '1', $log );
		$_POST           = array( 'nonce' => 'x', 'key' => 'debug_email_handler', 'value' => '1' );

		try {
			SettingsAjaxEndpoint::handle();
		} catch ( \RuntimeException $e ) {
			$this->assertStringStartsWith( 'json_success', $e->getMessage() );
		}

		// The other save's key survives: the array was read after the flush.
		$this->assertSame(
			array(
				'debug_pdf_generator' => true,
				'debug_email_handler' => true,
			),
			$written
		);
		// And the read-modify-write sits inside the lock.
		$this->assertSame( array( 'lock', 'flush', 'read', 'write', 'release' ), $log );
	}

	public function test_handle_refuses_when_the_lock_times_out_and_writes_nothing(): void {
		$log = array();
		$this->stale_until_flushed( $log );
		$writes = CallLog::record( 'update_option', true );
		$GLOBALS['wpdb'] = $this->lock_db( '0', $log );
		$_POST           = array( 'nonce' => 'x', 'key' => 'debug_email_handler', 'value' => '1' );

		try {
			SettingsAjaxEndpoint::handle();
			$this->fail( 'A lock that timed out must not answer success.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringStartsWith( 'json_error', $e->getMessage() );
		}

		$this->assertSame( 0, $writes->count() );
		$this->assertSame( array( 'lock' ), $log );
	}

	/**
	 * GET_LOCK answers that mean the server cannot lock, never a timeout.
	 *
	 * @return array<string, array{0: string|null}>
	 */
	public function cannot_lock_answers(): array {
		return array(
			'an error (NULL)'                   => array( null ),
			'the SQLite driver\'s text (#3314)' => array( '1=1' ),
		);
	}

	/**
	 * @dataProvider cannot_lock_answers
	 *
	 * @param string|null $answer What GET_LOCK returns.
	 */
	public function test_handle_still_reads_fresh_when_the_server_cannot_lock( ?string $answer ): void {
		$log     = array();
		$written = null;
		$this->stale_until_flushed( $log );
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) use ( &$written ) {
				$written = $value;
				return true;
			}
		);
		$GLOBALS['wpdb'] = $this->lock_db( $answer, $log );
		$_POST           = array( 'nonce' => 'x', 'key' => 'debug_email_handler', 'value' => '1' );

		try {
			SettingsAjaxEndpoint::handle();
		} catch ( \RuntimeException $e ) {
			$this->assertStringStartsWith( 'json_success', $e->getMessage() );
		}

		$this->assertTrue( $written['debug_pdf_generator'] );
		$this->assertNotContains( 'release', $log, 'A lock never granted is never released.' );
	}

	public function test_handle_treats_non_array_existing_option_as_empty(): void {
		$captured_option = null;
		Functions\when( 'get_option' )->justReturn( 'not_an_array' );
		Functions\when( 'update_option' )->alias( function ( $key, $value ) use ( &$captured_option ) {
			$captured_option = $value;
			return true;
		} );

		$_POST = array( 'nonce' => 'x', 'key' => 'admin_bypass_datetime', 'value' => '1' );

		try {
			SettingsAjaxEndpoint::handle();
		} catch ( \RuntimeException $e ) {
			// expected
		}

		$this->assertTrue( $captured_option['admin_bypass_datetime'] );
		$this->assertCount( 1, $captured_option );
	}

	// ==================================================================
	// Allowlist — toggle-sweep additions
	// ==================================================================

	public function test_allowlist_covers_ffc_settings_boolean_toggles(): void {
		$list = SettingsAjaxEndpoint::allowlist();
		foreach (
			array(
				'qr_cache_enabled',
				'disable_all_emails',
				'enable_activity_log',
				'debug_pdf_generator',
				'debug_email_handler',
				'debug_form_processor',
				'debug_encryption',
				'debug_geofence',
				'debug_user_manager',
				'debug_rest_api',
				'debug_migrations',
				'debug_activity_log',
				'debug_frontend',
				'debug_admin',
				'debug_self_scheduling',
				'debug_audience',
				'debug_qrcode',
				// #1123 — read to gate the "Access granted" email since it
				// was written, writable only from here on.
				'notify_capability_grant',
			) as $key
		) {
			$this->assertArrayHasKey( $key, $list, "missing allowlist entry for {$key}" );
			$this->assertSame( 'ffc_settings', $list[ $key ]['option'] );
			$this->assertSame( 'bool', $list[ $key ]['type'] );
			$this->assertArrayNotHasKey( 'path', $list[ $key ], "{$key} should be a flat key, not nested" );
		}
	}

	public function test_allowlist_covers_rate_limit_nested_toggles(): void {
		$list = SettingsAjaxEndpoint::allowlist();
		$expected = array(
			'ip_enabled'                       => array( 'ip', 'enabled' ),
			'email_enabled'                    => array( 'email', 'enabled' ),
			'email_check_database'             => array( 'email', 'check_database' ),
			'cpf_enabled'                      => array( 'cpf', 'enabled' ),
			'cpf_check_database'               => array( 'cpf', 'check_database' ),
			'global_enabled'                   => array( 'global', 'enabled' ),
			'device_enabled'                   => array( 'device', 'enabled' ),
			'device_bypass_logged_in_managers' => array( 'device', 'bypass_logged_in_managers' ),
			'device_log_blocks'                => array( 'device', 'log_blocks' ),
		);
		foreach ( $expected as $key => $path ) {
			$this->assertArrayHasKey( $key, $list );
			$this->assertSame( 'ffc_rate_limit_settings', $list[ $key ]['option'] );
			$this->assertSame( $path, $list[ $key ]['path'] );
		}
	}

	// ==================================================================
	// handle() — nested path writes
	// ==================================================================

	public function test_handle_writes_into_nested_path_preserving_siblings(): void {
		$captured_option = null;
		Functions\when( 'get_option' )->justReturn(
			array(
				'ip'    => array(
					'enabled'      => false,
					'max_per_hour' => 5,
				),
				'email' => array( 'enabled' => true ),
			)
		);
		Functions\when( 'update_option' )->alias( function ( $key, $value ) use ( &$captured_option ) {
			if ( 'ffc_rate_limit_settings' === $key ) {
				$captured_option = $value;
			}
			return true;
		} );

		$_POST = array(
			'nonce' => 'x',
			'key'   => 'ip_enabled',
			'value' => '1',
		);

		try {
			SettingsAjaxEndpoint::handle();
		} catch ( \RuntimeException $e ) {
			// wp_send_json_success throws; that's the success branch.
		}

		$this->assertTrue( $captured_option['ip']['enabled'] );
		// Sibling values inside `ip` survive.
		$this->assertSame( 5, $captured_option['ip']['max_per_hour'] );
		// Sibling top-level groups survive.
		$this->assertTrue( $captured_option['email']['enabled'] );
	}

	public function test_handle_creates_intermediate_groups_when_missing(): void {
		$captured_option = null;
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'update_option' )->alias( function ( $key, $value ) use ( &$captured_option ) {
			$captured_option = $value;
			return true;
		} );

		$_POST = array(
			'nonce' => 'x',
			'key'   => 'device_log_blocks',
			'value' => 'true',
		);

		try {
			SettingsAjaxEndpoint::handle();
		} catch ( \RuntimeException $e ) {
			// expected
		}

		$this->assertTrue( $captured_option['device']['log_blocks'] );
	}

	// ==================================================================
	// Allowlist — full-autosave additions (int + string fields)
	// ==================================================================

	public function test_allowlist_covers_flat_typed_non_boolean_keys(): void {
		$list = SettingsAjaxEndpoint::allowlist();
		$expected = array(
			'activity_log_retention_days' => array( 'int', 'ffc_settings' ),
			'public_csv_sync_max_rows'    => array( 'int', 'ffc_settings' ),
			'public_csv_default_limit'    => array( 'int', 'ffc_settings' ),
			'code_editor_theme'           => array( 'string', 'ffc_settings' ),
			'dark_mode'                   => array( 'string', 'ffc_settings' ),
			'cleanup_days'                => array( 'int', 'ffc_settings' ),
			'date_format'                 => array( 'string', 'ffc_settings' ),
			'date_format_custom'          => array( 'string', 'ffc_settings' ),
			'main_address'                => array( 'string', 'ffc_settings' ),
			'csv_download_page_url'       => array( 'string', 'ffc_settings' ),
			'qr_default_size'             => array( 'int', 'ffc_settings' ),
			'qr_default_margin'           => array( 'int', 'ffc_settings' ),
			'qr_default_error_level'      => array( 'string', 'ffc_settings' ),
		);
		foreach ( $expected as $key => list( $type, $option ) ) {
			$this->assertArrayHasKey( $key, $list );
			$this->assertSame( $type, $list[ $key ]['type'] );
			$this->assertSame( $option, $list[ $key ]['option'] );
			$this->assertArrayNotHasKey( 'path', $list[ $key ], "{$key} should be flat" );
		}
		// The url-as field carries the modifier.
		$this->assertSame( 'url', $list['csv_download_page_url']['as'] );
		// Numeric clamps are present where the schema demands.
		$this->assertSame( 100, $list['qr_default_size']['min'] );
		$this->assertSame( 500, $list['qr_default_size']['max'] );
	}

	public function test_allowlist_covers_rate_limit_non_boolean_nested_keys(): void {
		$list = SettingsAjaxEndpoint::allowlist();
		$expected = array(
			'ip_max_per_hour'        => array( array( 'ip',     'max_per_hour' ),     'int' ),
			'ip_message'             => array( array( 'ip',     'message' ),          'string' ),
			'cpf_block_duration'     => array( array( 'cpf',    'block_duration' ),   'int' ),
			'device_message'         => array( array( 'device', 'message' ),          'string' ),
			'logging_max_logs'       => array( array( 'logging', 'max_logs' ),        'int' ),
		);
		foreach ( $expected as $key => list( $path, $type ) ) {
			$this->assertArrayHasKey( $key, $list );
			$this->assertSame( 'ffc_rate_limit_settings', $list[ $key ]['option'] );
			$this->assertSame( $path, $list[ $key ]['path'] );
			$this->assertSame( $type, $list[ $key ]['type'] );
		}
		// The captcha issuing cap is autosaved like its IP-group siblings, and
		// its floor is 0 — the documented "no cap" value, not a missing bound.
		$this->assertSame( array( 'ip', 'captcha_max_per_window' ), $list['ip_captcha_max_per_window']['path'] );
		$this->assertSame( 0, $list['ip_captcha_max_per_window']['min'] );
		$this->assertSame( 10000, $list['ip_captcha_max_per_window']['max'] );
		// Its window travels with it — a cap whose window is not editable is
		// half a setting.
		$this->assertSame( array( 'ip', 'captcha_window_seconds' ), $list['ip_captcha_window_seconds']['path'] );
		$this->assertSame( 1, $list['ip_captcha_window_seconds']['min'] );
		$this->assertSame( 3600, $list['ip_captcha_window_seconds']['max'] );

		// Message textareas declare multiline_text so newlines survive.
		$this->assertSame( 'multiline_text', $list['ip_message']['as'] );
		$this->assertSame( 'multiline_text', $list['device_message']['as'] );
	}

	// ==================================================================
	// handle() — int + string round-trip
	// ==================================================================

	public function test_handle_writes_int_with_clamping(): void {
		$captured = null;
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'update_option' )->alias( function ( $key, $value ) use ( &$captured ) {
			if ( 'ffc_settings' === $key ) {
				$captured = $value;
			}
			return true;
		} );

		$_POST = array(
			'nonce' => 'x',
			'key'   => 'qr_default_size',
			'value' => '999', // above max=500
		);

		try {
			SettingsAjaxEndpoint::handle();
		} catch ( \RuntimeException $e ) {
			// expected
		}

		$this->assertSame( 500, $captured['qr_default_size'] );
	}

	public function test_handle_writes_string_via_sanitize_text_field(): void {
		Functions\when( 'sanitize_text_field' )->alias( function ( $s ) {
			return strip_tags( (string) $s );
		} );
		$captured = null;
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'update_option' )->alias( function ( $key, $value ) use ( &$captured ) {
			$captured = $value;
			return true;
		} );

		$_POST = array(
			'nonce' => 'x',
			'key'   => 'date_format',
			'value' => 'd/m/Y <script>x</script>',
		);

		try {
			SettingsAjaxEndpoint::handle();
		} catch ( \RuntimeException $e ) {
			// expected
		}

		$this->assertSame( 'd/m/Y x', $captured['date_format'] );
	}

	public function test_handle_replaces_non_array_intermediate_with_an_array(): void {
		$captured_option = null;
		// Existing option has a scalar where the path expects a group.
		Functions\when( 'get_option' )->justReturn( array( 'cpf' => 'not_an_array' ) );
		Functions\when( 'update_option' )->alias( function ( $key, $value ) use ( &$captured_option ) {
			$captured_option = $value;
			return true;
		} );

		$_POST = array(
			'nonce' => 'x',
			'key'   => 'cpf_check_database',
			'value' => '1',
		);

		try {
			SettingsAjaxEndpoint::handle();
		} catch ( \RuntimeException $e ) {
			// expected
		}

		$this->assertSame( array( 'check_database' => true ), $captured_option['cpf'] );
	}

	// ==================================================================
	// An empty numeric field is refused, never clamped (#1111 follow-up)
	// ==================================================================

	public function test_a_strong_minimum_above_the_strong_signals_enabled_is_refused(): void {
		// Two strong signals enabled; a minimum of 3 could never match (#2339).
		Functions\when( '__' )->returnArg();
		$wrote = false;
		Functions\when( 'get_option' )->alias(
			static fn( $key, $default = false ) => 'ffc_rate_limit_settings' === $key
				? array( 'device' => array( 'signals_enabled' => array( 'cookie', 'canvas', 'audio' ) ) )
				: $default
		);
		Functions\when( 'update_option' )->alias(
			function () use ( &$wrote ) {
				$wrote = true;
				return true;
			}
		);
		$memo = new \ReflectionProperty( \FreeFormCertificate\Security\RateLimitChecker::class, 'settings_cache' );
		$memo->setAccessible( true );
		$memo->setValue( null, null );

		$_POST = array(
			'nonce' => 'x',
			'key'   => 'device_match_strong_min',
			'value' => '3',
		);

		try {
			SettingsAjaxEndpoint::handle();
			$this->fail( 'expected a refusal' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringStartsWith( 'json_error: The strong-signal minimum (3)', $e->getMessage() );
		}
		$this->assertFalse( $wrote );

		$_POST['value'] = '2';
		try {
			SettingsAjaxEndpoint::handle();
		} catch ( \RuntimeException $e ) {
			$this->assertStringStartsWith( 'json_success', $e->getMessage(), 'A minimum the signals reach is saved.' );
		}
		$this->assertTrue( $wrote );
	}

	public function test_an_empty_int_value_is_refused_instead_of_writing_the_floor(): void {
		// `(int) ''` is 0, so before this guard a cleared field silently wrote
		// the key's own floor. The autosave widget saves on `input`, so a
		// field cleared on the way to retyping it wrote that floor within
		// 400ms with nothing on screen to say so.
		$wrote = false;
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'update_option' )->alias(
			function () use ( &$wrote ) {
				$wrote = true;
				return true;
			}
		);

		$_POST = array(
			'nonce' => 'x',
			'key'   => 'ip_captcha_window_seconds',
			'value' => '',
		);

		$this->expectException( \RuntimeException::class );
		try {
			SettingsAjaxEndpoint::handle();
		} finally {
			$this->assertFalse( $wrote, 'An empty field must leave the stored value untouched.' );
		}
	}

	public function test_a_whitespace_only_int_value_is_refused_too(): void {
		$wrote = false;
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'update_option' )->alias(
			function () use ( &$wrote ) {
				$wrote = true;
				return true;
			}
		);

		$_POST = array(
			'nonce' => 'x',
			'key'   => 'ip_captcha_window_seconds',
			'value' => '   ',
		);

		$this->expectException( \RuntimeException::class );
		try {
			SettingsAjaxEndpoint::handle();
		} finally {
			$this->assertFalse( $wrote );
		}
	}

	public function test_a_deliberate_zero_still_saves(): void {
		// The guard must catch "nothing typed", not "zero typed": 0 is the
		// documented "no cap" value for the captcha issuing limit.
		$captured = null;
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'update_option' )->alias(
			function ( $key, $value ) use ( &$captured ) {
				if ( 'ffc_rate_limit_settings' === $key ) {
					$captured = $value;
				}
				return true;
			}
		);

		$_POST = array(
			'nonce' => 'x',
			'key'   => 'ip_captcha_max_per_window',
			'value' => '0',
		);

		try {
			SettingsAjaxEndpoint::handle();
		} catch ( \RuntimeException $e ) {
			// wp_send_json_success() exits in production; the stub throws.
		}

		$this->assertSame( 0, $captured['ip']['captcha_max_per_window'] );
	}

	public function test_an_empty_string_value_still_saves_for_a_string_key(): void {
		// The guard is scoped to int keys — clearing a text setting is a
		// legitimate way to empty it.
		$captured = null;
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'update_option' )->alias(
			function ( $key, $value ) use ( &$captured ) {
				if ( 'ffc_settings' === $key ) {
					$captured = $value;
				}
				return true;
			}
		);

		$_POST = array(
			'nonce' => 'x',
			'key'   => 'main_address',
			'value' => '',
		);

		try {
			SettingsAjaxEndpoint::handle();
		} catch ( \RuntimeException $e ) {
			// expected
		}

		$this->assertSame( '', $captured['main_address'] );
	}
}
