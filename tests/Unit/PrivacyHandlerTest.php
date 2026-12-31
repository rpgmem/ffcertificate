<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use FreeFormCertificate\Core\Encryption;
use FreeFormCertificate\Privacy\PrivacyHandler;
use FreeFormCertificate\Privacy\PrivacyExporters;
use FreeFormCertificate\Privacy\PrivacyErasers;

/**
 * Tests for PrivacyHandler: exporter/eraser registration,
 * personal data export from multiple tables, and data erasure.
 *
 * @covers \FreeFormCertificate\Privacy\PrivacyHandler
 * @covers \FreeFormCertificate\Privacy\PrivacyExporters
 * @covers \FreeFormCertificate\Privacy\PrivacyErasers
 */
class PrivacyHandlerTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/** @var Mockery\MockInterface */
	private $wpdb;

	/** @var mixed The `$wpdb` global an earlier test left, restored afterwards. */
	private $wpdb_backup;

	/** @var bool Whether `$wpdb` was set before this test. */
	private bool $had_wpdb = false;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->had_wpdb = array_key_exists('wpdb', $GLOBALS);
		if ($this->had_wpdb) {
			$this->wpdb_backup = $GLOBALS['wpdb'];
		}

		global $wpdb;
		$wpdb = Mockery::mock('wpdb');
		$wpdb->prefix = 'wp_';
		$wpdb->posts = 'wp_posts';
		$wpdb->usermeta = 'wp_usermeta';
		$wpdb->last_error = '';
		$this->wpdb = $wpdb;

		Functions\when('__')->returnArg();
		Functions\when('sanitize_title')->alias(function ($title) {
			return strtolower(str_replace(' ', '-', $title));
		});

		// The prepare mock returns the raw SQL by default.
		// For SHOW TABLES queries, it embeds the table name so table_exists()
		// can match it via the get_var mock.
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function () {
			$args = func_get_args();
			$sql = $args[0];
			if (strpos($sql, 'SHOW TABLES LIKE') !== false && isset($args[1])) {
				return 'SHOW TABLES LIKE ' . $args[1];
			}
			return $sql;
		})->byDefault();

		// The eraser reads the subject's documents and submission ids before
		// clearing them (#2343); the exports read the site's date format and
		// a form's field labels.
		$this->wpdb->shouldReceive('get_results')->andReturn(array())->byDefault();
		$this->wpdb->shouldReceive('get_col')->andReturn(array())->byDefault();
		$this->wpdb->shouldReceive('get_var')->andReturn(null)->byDefault();
		// No profile row unless a test supplies one: the profile read runs without a table probe (#3129).
		$this->wpdb->shouldReceive('get_row')->andReturn(null)->byDefault();
		$this->wpdb->shouldReceive('delete')->andReturn(0)->byDefault();
		Functions\when('is_email')->alias(static fn ($v) => false !== strpos((string) $v, '@') ? $v : false);
		$this->wpdb->shouldReceive('esc_like')->andReturnUsing(static fn ($v) => addcslashes((string) $v, '_%\\'))->byDefault();
		Functions\when('get_option')->alias(static fn ($name, $default = false) => $default);
		Functions\when('wp_timezone')->justReturn(new \DateTimeZone('UTC'));
		Functions\when('wp_date')->alias(static fn ($format, $ts) => gmdate($format, (int) $ts));
		Functions\when('get_post_meta')->justReturn('');
		Functions\when('maybe_unserialize')->alias(static fn ($v) => is_string($v) && false !== ($u = @unserialize($v)) ? $u : $v);
	}

	protected function tearDown(): void {
		if ($this->had_wpdb) {
			$GLOBALS['wpdb'] = $this->wpdb_backup;
		} else {
			unset($GLOBALS['wpdb']);
		}
		Monkey\tearDown();
		parent::tearDown();
	}

	// ==================================================================
	// Helpers
	// ==================================================================

	/**
	 * Create a WP_User stub.
	 */
	private function make_user(int $id = 42, string $email = 'user@example.com', string $display_name = 'Test User'): \WP_User {
		$user = new \WP_User($id);
		$user->user_email = $email;
		$user->display_name = $display_name;
		$user->user_registered = '2024-01-01 00:00:00';
		return $user;
	}

	/**
	 * Set up mocks needed when export_profile finds a valid user.
	 *
	 * Since UserManager class exists in the autoloader, class_exists() returns
	 * true and UserManager::get_profile() is called. We make its table_exists
	 * check return false so it falls through to get_userdata().
	 */
	private function mock_profile_dependencies(\WP_User $user): void {
		$this->wpdb->shouldReceive('get_var')
			->andReturn(null)
			->byDefault();

		Functions\when('get_userdata')->justReturn($user);
		// The profile export reads the canonical birth date through the
		// extended profile (#1538), which builds its meta key with
		// sanitize_key().
		Functions\when('sanitize_key')->returnArg();
	}

	/**
	 * Configure get_var mock so that table_exists() returns true for all tables.
	 *
	 * The prepare mock embeds the table name in the SQL for SHOW TABLES queries.
	 * This mock extracts and returns that name so it matches the === check.
	 */
	private function mock_all_tables_exist(): void {
		$this->wpdb->shouldReceive('get_var')
			->andReturnUsing(function ($sql) {
				if (is_string($sql) && strpos($sql, 'SHOW TABLES LIKE ') === 0) {
					return str_replace('SHOW TABLES LIKE ', '', $sql);
				}
				return null;
			});
	}

	/**
	 * Configure get_var mock so that table_exists() returns false for all tables.
	 */
	private function mock_no_tables_exist(): void {
		$this->wpdb->shouldReceive('get_var')
			->andReturn(null);
	}

	/**
	 * Set up common mocks needed by erase_personal_data tests.
	 * ActivityLog::log() calls get_option; we return empty to short-circuit.
	 */
	private function mock_erase_dependencies(): void {
		Functions\when('get_option')->justReturn(array());
		Functions\when('absint')->alias(function ($val) {
			return abs(intval($val));
		});
	}

	// ==================================================================
	// init()
	// ==================================================================

	public function test_init_registers_exporter_and_eraser_filters(): void {
		Functions\expect('add_filter')
			->once()
			->with('wp_privacy_personal_data_exporters', [PrivacyHandler::class, 'register_exporters']);

		Functions\expect('add_filter')
			->once()
			->with('wp_privacy_personal_data_erasers', [PrivacyHandler::class, 'register_erasers']);

		Functions\expect('add_action')
			->once()
			->with('admin_init', [PrivacyHandler::class, 'add_privacy_policy_content']);

		PrivacyHandler::init();
	}

	// ==================================================================
	// add_privacy_policy_content()
	// ==================================================================

	public function test_add_privacy_policy_content_registers_suggested_text(): void {
		Functions\when('esc_html__')->returnArg();
		Functions\when('wp_kses_post')->returnArg();
		Functions\when('get_option')->justReturn(['activity_log_retention_days' => 45]);
		$this->resetRateLimitSettings();

		$captured = null;
		Functions\expect('wp_add_privacy_policy_content')
			->once()
			->andReturnUsing(function ($name, $content) use (&$captured) {
				$captured = [$name, $content];
			});

		PrivacyHandler::add_privacy_policy_content();

		$this->assertSame('Free Form Certificate', $captured[0]);
		// Covers the key PII categories and the configured retention window.
		$this->assertStringContainsString('CPF', $captured[1]);
		$this->assertStringContainsString('45 days', $captured[1]);
		// The tutorial-classed guidance is present (excluded from the copy
		// button by the Policy Guide, but emitted in the markup).
		$this->assertStringContainsString('privacy-policy-tutorial', $captured[1]);
	}

	public function test_the_suggested_text_names_every_flow_and_the_configured_windows(): void {
		Functions\when('esc_html__')->returnArg();
		Functions\when('wp_kses_post')->returnArg();
		Functions\when('get_option')->alias(
			static function ($key, $default_value = false) {
				if ('ffc_settings' === $key) {
					return ['activity_log_retention_days' => 45, 'cleanup_enabled' => 1, 'cleanup_days' => 400];
				}
				if ('ffc_rate_limit_settings' === $key) {
					return ['device' => ['retention_days' => 30]];
				}
				return $default_value;
			}
		);
		$this->resetRateLimitSettings();

		$captured = '';
		Functions\expect('wp_add_privacy_policy_content')->once()->andReturnUsing(
			function ($name, $content) use (&$captured) {
				$captured = $content;
			}
		);

		PrivacyHandler::add_privacy_policy_content();

		foreach (['ipinfo.io', 'location', 'cookie', 'ViaCEP', 'quiz', 'birthday', 'Short links', 'exceed the limits'] as $flow) {
			$this->assertStringContainsStringIgnoringCase($flow, $captured, "The suggested text omits: {$flow}.");
		}
		$this->assertStringNotContainsString('ip-api.com', $captured, 'ip-api.com is no longer asked (#2690).');
		$this->assertStringContainsString('for 30 days', $captured, 'Device signals use the configured retention.');
		$this->assertStringContainsString('400 days after', $captured, 'The submission cleanup is named when it is on.');
		$this->resetRateLimitSettings();
	}

	public function test_the_submission_cleanup_is_not_promised_while_it_is_off(): void {
		Functions\when('esc_html__')->returnArg();
		Functions\when('wp_kses_post')->returnArg();
		Functions\when('get_option')->justReturn(['cleanup_days' => 400]);
		$this->resetRateLimitSettings();

		$captured = '';
		Functions\expect('wp_add_privacy_policy_content')->once()->andReturnUsing(
			function ($name, $content) use (&$captured) {
				$captured = $content;
			}
		);

		PrivacyHandler::add_privacy_policy_content();

		$this->assertStringNotContainsString('deleted automatically', $captured);
		$this->resetRateLimitSettings();
	}

	/**
	 * The rate-limit settings memo would carry one test's values into the
	 * next; the policy text reads the device retention through it.
	 */
	private function resetRateLimitSettings(): void {
		Functions\when('wp_parse_args')->alias(static fn($args, $defaults) => array_merge($defaults, (array) $args));
		$prop = new \ReflectionProperty(\FreeFormCertificate\Security\RateLimitChecker::class, 'settings_cache');
		$prop->setAccessible(true);
		$prop->setValue(null, null);
	}

	// ==================================================================
	// register_exporters()
	// ==================================================================

	public function test_register_exporters_adds_every_entry(): void {
		$result = PrivacyHandler::register_exporters(array());

		$this->assertCount(14, $result);
		// The presence devices joined in #2985.
		$this->assertArrayHasKey('ffcertificate-presence-devices', $result);
		// The terminal readings of certificate forms joined in #2981.
		$this->assertArrayHasKey('ffcertificate-terminal-readings', $result);
		// The activity log and the date-message log joined in #2246.
		$this->assertArrayHasKey('ffcertificate-activity-log', $result);
		$this->assertArrayHasKey('ffcertificate-date-messages', $result);
		$this->assertArrayHasKey('ffcertificate-audience-attendance', $result);
		$this->assertArrayHasKey('ffcertificate-audience-form-invites', $result);
		// Reregistration and recruitment joined in #1574.
		$this->assertArrayHasKey('ffcertificate-reregistration', $result);
		$this->assertArrayHasKey('ffcertificate-recruitment', $result);
		$this->assertArrayHasKey('ffcertificate-profile', $result);
		$this->assertArrayHasKey('ffcertificate-certificates', $result);
		$this->assertArrayHasKey('ffcertificate-appointments', $result);
		$this->assertArrayHasKey('ffcertificate-audience-groups', $result);
		$this->assertArrayHasKey('ffcertificate-audience-bookings', $result);
		$this->assertArrayHasKey('ffcertificate-usermeta', $result);
	}

	public function test_register_exporters_preserves_existing_entries(): void {
		$existing = array(
			'other-plugin' => array(
				'exporter_friendly_name' => 'Other Plugin',
				'callback' => 'other_callback',
			),
		);

		$result = PrivacyHandler::register_exporters($existing);

		$this->assertCount(15, $result);
		$this->assertArrayHasKey('other-plugin', $result);
	}

	public function test_register_exporters_each_entry_has_required_keys(): void {
		$result = PrivacyHandler::register_exporters(array());

		foreach ($result as $key => $exporter) {
			$this->assertArrayHasKey('exporter_friendly_name', $exporter, "Missing exporter_friendly_name for $key");
			$this->assertArrayHasKey('callback', $exporter, "Missing callback for $key");
			$this->assertIsCallable($exporter['callback'], "Callback not callable for $key");
		}
	}

	// ==================================================================
	// register_erasers()
	// ==================================================================

	public function test_register_erasers_adds_the_plugin_and_the_signer_erasers(): void {
		$result = PrivacyHandler::register_erasers(array());

		$this->assertCount(2, $result);
		$this->assertArrayHasKey('ffcertificate', $result);
		// The copy of name and RF a deleted signer leaves behind (#2582).
		$this->assertSame(array(\FreeFormCertificate\Core\CertificateSigners::class, 'erase'), $result['ffcertificate-signers']['callback']);
	}

	public function test_register_erasers_preserves_existing_entries(): void {
		$existing = array(
			'other-eraser' => array(
				'eraser_friendly_name' => 'Other Eraser',
				'callback' => 'other_erase_callback',
			),
		);

		$result = PrivacyHandler::register_erasers($existing);

		$this->assertCount(3, $result);
		$this->assertArrayHasKey('other-eraser', $result);
		$this->assertArrayHasKey('ffcertificate', $result);
	}

	public function test_register_erasers_entry_has_required_keys(): void {
		$result = PrivacyHandler::register_erasers(array());

		$eraser = $result['ffcertificate'];
		$this->assertArrayHasKey('eraser_friendly_name', $eraser);
		$this->assertArrayHasKey('callback', $eraser);
		$this->assertIsCallable($eraser['callback']);
	}

	// ==================================================================
	// export_profile()
	// ==================================================================

	public function test_export_profile_returns_empty_for_nonexistent_user(): void {
		Functions\when('get_user_by')->justReturn(false);

		$result = PrivacyExporters::export_profile('nobody@example.com');

		$this->assertSame(array('data' => array(), 'done' => true), $result);
	}

	public function test_export_profile_returns_empty_on_page_greater_than_one(): void {
		$user = $this->make_user();
		Functions\when('get_user_by')->justReturn($user);

		$result = PrivacyExporters::export_profile('user@example.com', 2);

		$this->assertSame(array('data' => array(), 'done' => true), $result);
	}

	public function test_export_profile_returns_user_data(): void {
		$user = $this->make_user(42, 'user@example.com', 'Jane Doe');
		Functions\when('get_user_by')->justReturn($user);
		Functions\when('get_user_meta')->justReturn('');
		$this->mock_profile_dependencies($user);

		$result = PrivacyExporters::export_profile('user@example.com');

		$this->assertTrue($result['done']);
		$this->assertCount(1, $result['data']);

		$item = $result['data'][0];
		$this->assertSame('ffc-profile', $item['group_id']);
		$this->assertSame('ffc-profile-42', $item['item_id']);

		$names = array_column($item['data'], 'name');
		$this->assertContains('Display Name', $names);
		$this->assertContains('Email', $names);
	}

	public function test_export_profile_includes_registration_date_when_present(): void {
		$user = $this->make_user(42, 'user@example.com', 'Jane Doe');
		Functions\when('get_user_by')->justReturn($user);
		Functions\when('get_user_meta')->justReturn('2024-01-15');
		$this->mock_profile_dependencies($user);

		$result = PrivacyExporters::export_profile('user@example.com');

		$item = $result['data'][0];
		$names = array_column($item['data'], 'name');
		$values = array_column($item['data'], 'value');

		$this->assertContains('Member Since', $names);
		$idx = array_search('Member Since', $names);
		// A site-local DATETIME in the site's format (#2343).
		$this->assertSame('15/01/2024 00:00', $values[$idx]);
	}

	public function test_export_profile_includes_the_terms_the_person_accepted(): void {
		$user = $this->make_user(42, 'user@example.com', 'Jane Doe');
		Functions\when('get_user_by')->justReturn($user);
		Functions\when('get_user_meta')->alias(
			static fn($uid, $key) => \FreeFormCertificate\Core\TermsAcceptance::META === $key ? array('version' => 3, 'at' => 1705276800) : ''
		);
		$this->mock_profile_dependencies($user);

		$item   = PrivacyExporters::export_profile('user@example.com')['data'][0];
		$names  = array_column($item['data'], 'name');
		$values = array_column($item['data'], 'value');

		$idx = array_search('Terms of use accepted', $names, true);
		$this->assertNotFalse($idx, '#3360');
		$this->assertStringStartsWith('Version 3, ', $values[$idx]);
		$this->assertStringContainsString('2024', $values[$idx]);
	}

	/**
	 * The birth date is stored encrypted, so the export decrypts it rather
	 * than handing the subject ciphertext (#1538). The ciphertext is made by
	 * the real Encryption with the bootstrap's key constants, which is also
	 * what decrypts it on the way out.
	 */
	public function test_export_profile_includes_the_decrypted_birth_date(): void {
		$ciphertext = (string) Encryption::encrypt('1990-05-20');
		$this->assertNotSame('', $ciphertext, 'The bootstrap keys must make Encryption usable.');

		$user = $this->make_user(42, 'user@example.com', 'Jane Doe');
		Functions\when('get_user_by')->justReturn($user);
		Functions\when('get_user_meta')->alias(function ($uid, $key) use ($ciphertext) {
			return 'ffc_user_birth_date' === $key ? $ciphertext : '';
		});
		Functions\when('wp_date')->alias(function ($format, $ts) {
			return gmdate('Y-m-d', $ts);
		});
		// DateFormatter reads the configured date format.
		Functions\when('get_option')->justReturn(array());
		$this->mock_profile_dependencies($user);

		$result = PrivacyExporters::export_profile('user@example.com');

		$item   = $result['data'][0];
		$names  = array_column($item['data'], 'name');
		$values = array_column($item['data'], 'value');

		$this->assertContains('Birth date', $names);
		$this->assertSame('1990-05-20', $values[array_search('Birth date', $names, true)]);
		$this->assertNotContains($ciphertext, $values, 'Ciphertext must never reach an LGPD export.');
	}

	// ==================================================================
	// export_certificates()
	// ==================================================================

	public function test_export_certificates_searches_unlinked_records_by_email_hash(): void {
		// No account: before #1574 this returned at once, so a record made
		// without logging in was never exported.
		Functions\when('get_user_by')->justReturn(false);
		$this->wpdb->shouldReceive('get_var')->andReturn('wp_ffc_self_scheduling_appointments')->byDefault();

		$bound = array();
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function () use (&$bound) {
			$args    = func_get_args();
			$bound[] = $args;
			return $args[0];
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn(array());

		$result = PrivacyExporters::export_certificates('nobody@example.com');

		$this->assertSame(array(), $result['data']);
		$owns = $this->find_owns_row_call($bound);
		$this->assertNotNull($owns, 'The rows must be filtered by the subject predicate.');
		$this->assertSame(-1, $owns[1], 'With no account, the account branch must match nothing.');
		$this->assertSame(
			\FreeFormCertificate\Core\SensitiveFieldRegistry::hash_identifier('email', 'nobody@example.com'),
			$owns[2]
		);
	}

	public function test_export_certificates_returns_empty_when_no_submissions(): void {
		$user = $this->make_user();
		Functions\when('get_user_by')->justReturn($user);

		$this->wpdb->shouldReceive('get_results')
			->once()
			->andReturn(array());

		$result = PrivacyExporters::export_certificates('user@example.com');

		$this->assertSame(array(), $result['data']);
		$this->assertTrue($result['done']);
	}

	public function test_export_certificates_exports_submission_data(): void {
		$user = $this->make_user();
		Functions\when('get_user_by')->justReturn($user);

		$submissions = array(
			array(
				'id' => 101,
				'form_id' => 5,
				'submission_date' => '2024-06-01',
				'auth_code' => 'ABCD1234EFGH',
				'consent_given' => 1,
				'email_encrypted' => '',
				'form_title' => 'Contact Form',
			),
		);

		$this->wpdb->shouldReceive('get_results')
			->once()
			->andReturn($submissions);

		$result = PrivacyExporters::export_certificates('user@example.com');

		$this->assertCount(1, $result['data']);
		$this->assertTrue($result['done']);

		$item = $result['data'][0];
		$this->assertSame('ffc-certificates', $item['group_id']);
		$this->assertSame('ffc-cert-101', $item['item_id']);

		// Verify 12-char auth code is formatted as XXXX-XXXX-XXXX
		$auth_data = null;
		foreach ($item['data'] as $d) {
			if ($d['name'] === 'Auth Code') {
				$auth_data = $d;
				break;
			}
		}
		$this->assertNotNull($auth_data);
		$this->assertSame('ABCD-1234-EFGH', $auth_data['value']);
	}

	public function test_export_certificates_short_auth_code_not_formatted(): void {
		$user = $this->make_user();
		Functions\when('get_user_by')->justReturn($user);

		$submissions = array(
			array(
				'id' => 102,
				'form_id' => 1,
				'submission_date' => '2024-06-01',
				'auth_code' => 'SHORT',
				'consent_given' => 0,
				'email_encrypted' => '',
				'form_title' => 'Form',
			),
		);

		$this->wpdb->shouldReceive('get_results')
			->once()
			->andReturn($submissions);

		$result = PrivacyExporters::export_certificates('user@example.com');

		$item = $result['data'][0];
		$auth_data = null;
		foreach ($item['data'] as $d) {
			if ($d['name'] === 'Auth Code') {
				$auth_data = $d;
				break;
			}
		}
		$this->assertNotNull($auth_data);
		$this->assertSame('SHORT', $auth_data['value']);
	}

	public function test_export_certificates_consent_given_shows_yes(): void {
		$user = $this->make_user();
		Functions\when('get_user_by')->justReturn($user);

		$submissions = array(
			array(
				'id' => 103,
				'form_id' => 1,
				'submission_date' => '2024-06-01',
				'auth_code' => '',
				'consent_given' => 1,
				'email_encrypted' => '',
				'form_title' => 'Form',
			),
		);

		$this->wpdb->shouldReceive('get_results')
			->once()
			->andReturn($submissions);

		$result = PrivacyExporters::export_certificates('user@example.com');

		$item = $result['data'][0];
		$consent_data = null;
		foreach ($item['data'] as $d) {
			if ($d['name'] === 'Consent Given') {
				$consent_data = $d;
				break;
			}
		}
		$this->assertNotNull($consent_data);
		$this->assertSame('Yes', $consent_data['value']);
	}

	public function test_export_certificates_consent_not_given_shows_no(): void {
		$user = $this->make_user();
		Functions\when('get_user_by')->justReturn($user);

		$submissions = array(
			array(
				'id' => 104,
				'form_id' => 1,
				'submission_date' => '2024-06-01',
				'auth_code' => '',
				'consent_given' => 0,
				'email_encrypted' => '',
				'form_title' => 'Form',
			),
		);

		$this->wpdb->shouldReceive('get_results')
			->once()
			->andReturn($submissions);

		$result = PrivacyExporters::export_certificates('user@example.com');

		$item = $result['data'][0];
		$consent_data = null;
		foreach ($item['data'] as $d) {
			if ($d['name'] === 'Consent Given') {
				$consent_data = $d;
				break;
			}
		}
		$this->assertNotNull($consent_data);
		$this->assertSame('No', $consent_data['value']);
	}

	public function test_export_certificates_pagination_done_false_when_full_page(): void {
		$user = $this->make_user();
		Functions\when('get_user_by')->justReturn($user);

		$submissions = array();
		for ($i = 0; $i < 50; $i++) {
			$submissions[] = array(
				'id' => $i + 1,
				'form_id' => 1,
				'submission_date' => '2024-01-01',
				'auth_code' => 'ABC',
				'consent_given' => 0,
				'email_encrypted' => '',
				'form_title' => 'Form',
			);
		}

		$this->wpdb->shouldReceive('get_results')
			->once()
			->andReturn($submissions);

		$result = PrivacyExporters::export_certificates('user@example.com');

		$this->assertFalse($result['done']);
		$this->assertCount(50, $result['data']);
	}

	// ==================================================================
	// export_appointments()
	// ==================================================================

	public function test_export_appointments_searches_unlinked_records_by_email_hash(): void {
		// No account: before #1574 this returned at once, so a record made
		// without logging in was never exported.
		Functions\when('get_user_by')->justReturn(false);
		$this->wpdb->shouldReceive('get_var')->andReturn('wp_ffc_self_scheduling_appointments')->byDefault();

		$bound = array();
		$this->wpdb->shouldReceive('prepare')->andReturnUsing(function () use (&$bound) {
			$args    = func_get_args();
			$bound[] = $args;
			return $args[0];
		});
		$this->wpdb->shouldReceive('get_results')->once()->andReturn(array());

		$result = PrivacyExporters::export_appointments('nobody@example.com');

		$this->assertSame(array(), $result['data']);
		$owns = $this->find_owns_row_call($bound);
		$this->assertNotNull($owns, 'The rows must be filtered by the subject predicate.');
		$this->assertSame(-1, $owns[1], 'With no account, the account branch must match nothing.');
		$this->assertSame(
			\FreeFormCertificate\Core\SensitiveFieldRegistry::hash_identifier('email', 'nobody@example.com'),
			$owns[2]
		);
	}

	public function test_export_appointments_returns_empty_when_table_missing(): void {
		$user = $this->make_user();
		Functions\when('get_user_by')->justReturn($user);
		$this->mock_no_tables_exist();

		$result = PrivacyExporters::export_appointments('user@example.com');

		$this->assertSame(array('data' => array(), 'done' => true), $result);
	}

	public function test_export_appointments_returns_empty_when_no_appointments(): void {
		$user = $this->make_user();
		Functions\when('get_user_by')->justReturn($user);
		$this->mock_all_tables_exist();

		$this->wpdb->shouldReceive('get_results')
			->once()
			->andReturn(array());

		$result = PrivacyExporters::export_appointments('user@example.com');

		$this->assertSame(array(), $result['data']);
		$this->assertTrue($result['done']);
	}

	public function test_export_appointments_exports_appointment_data(): void {
		$user = $this->make_user();
		Functions\when('get_user_by')->justReturn($user);
		$this->mock_all_tables_exist();

		$appointments = array(
			array(
				'id' => 201,
				'appointment_date' => '2024-07-15',
				'start_time' => '10:00',
				'end_time' => '11:00',
				'status' => 'confirmed',
				'name' => 'Jane Doe',
				'email_encrypted' => '',
				'phone_encrypted' => '',
				'user_notes' => 'Follow-up visit',
				'calendar_title' => 'Main Calendar',
			),
		);

		$this->wpdb->shouldReceive('get_results')
			->once()
			->andReturn($appointments);

		$result = PrivacyExporters::export_appointments('user@example.com');

		$this->assertCount(1, $result['data']);
		$this->assertTrue($result['done']);

		$item = $result['data'][0];
		$this->assertSame('ffc-appointments', $item['group_id']);
		$this->assertSame('ffc-appt-201', $item['item_id']);

		$names = array_column($item['data'], 'name');
		$this->assertContains('Calendar', $names);
		$this->assertContains('Date', $names);
		$this->assertContains('Time', $names);
		$this->assertContains('Status', $names);
		$this->assertContains('Name', $names);
		$this->assertContains('Notes', $names);
	}

	public function test_export_appointments_pagination_done_false_when_full_page(): void {
		$user = $this->make_user();
		Functions\when('get_user_by')->justReturn($user);
		$this->mock_all_tables_exist();

		$appointments = array();
		for ($i = 0; $i < 50; $i++) {
			$appointments[] = array(
				'id' => $i + 1,
				'appointment_date' => '2024-01-01',
				'start_time' => '09:00',
				'end_time' => '10:00',
				'status' => 'confirmed',
				'name' => 'User',
				'email_encrypted' => '',
				'phone_encrypted' => '',
				'user_notes' => '',
				'calendar_title' => 'Cal',
			);
		}

		$this->wpdb->shouldReceive('get_results')
			->once()
			->andReturn($appointments);

		$result = PrivacyExporters::export_appointments('user@example.com');

		$this->assertFalse($result['done']);
		$this->assertCount(50, $result['data']);
	}

	// ==================================================================
	// export_audience_groups()
	// ==================================================================

	public function test_export_audience_groups_returns_empty_for_nonexistent_user(): void {
		Functions\when('get_user_by')->justReturn(false);

		$result = PrivacyExporters::export_audience_groups('nobody@example.com');

		$this->assertSame(array('data' => array(), 'done' => true), $result);
	}

	public function test_export_audience_groups_returns_empty_when_table_missing(): void {
		$user = $this->make_user();
		Functions\when('get_user_by')->justReturn($user);
		$this->mock_no_tables_exist();

		$result = PrivacyExporters::export_audience_groups('user@example.com');

		$this->assertSame(array('data' => array(), 'done' => true), $result);
	}

	public function test_export_audience_groups_returns_empty_on_page_greater_than_one(): void {
		$user = $this->make_user();
		Functions\when('get_user_by')->justReturn($user);
		$this->mock_all_tables_exist();

		$result = PrivacyExporters::export_audience_groups('user@example.com', 2);

		$this->assertSame(array('data' => array(), 'done' => true), $result);
	}

	public function test_export_audience_groups_exports_group_data(): void {
		$user = $this->make_user();
		Functions\when('get_user_by')->justReturn($user);
		$this->mock_all_tables_exist();

		$groups = array(
			array(
				'audience_name' => 'Engineering Team',
				'color' => '#ff0000',
				'joined_date' => '2024-03-10',
			),
			array(
				'audience_name' => 'Marketing',
				'color' => '#00ff00',
				'joined_date' => '2024-04-20',
			),
		);

		$this->wpdb->shouldReceive('get_results')
			->once()
			->andReturn($groups);

		$result = PrivacyExporters::export_audience_groups('user@example.com');

		$this->assertCount(2, $result['data']);
		$this->assertTrue($result['done']);

		$item = $result['data'][0];
		$this->assertSame('ffc-audience-groups', $item['group_id']);
		$this->assertSame('ffc-group-engineering-team', $item['item_id']);

		$names = array_column($item['data'], 'name');
		$this->assertContains('Audience Name', $names);
		$this->assertContains('Joined Date', $names);
	}

	public function test_export_audience_groups_empty_results(): void {
		$user = $this->make_user();
		Functions\when('get_user_by')->justReturn($user);
		$this->mock_all_tables_exist();

		$this->wpdb->shouldReceive('get_results')
			->once()
			->andReturn(array());

		$result = PrivacyExporters::export_audience_groups('user@example.com');

		$this->assertSame(array(), $result['data']);
		$this->assertTrue($result['done']);
	}

	// ==================================================================
	// export_audience_bookings()
	// ==================================================================

	public function test_export_audience_bookings_returns_empty_for_nonexistent_user(): void {
		Functions\when('get_user_by')->justReturn(false);

		$result = PrivacyExporters::export_audience_bookings('nobody@example.com');

		$this->assertSame(array('data' => array(), 'done' => true), $result);
	}

	public function test_export_audience_bookings_returns_empty_when_table_missing(): void {
		$user = $this->make_user();
		Functions\when('get_user_by')->justReturn($user);
		$this->mock_no_tables_exist();

		$result = PrivacyExporters::export_audience_bookings('user@example.com');

		$this->assertSame(array('data' => array(), 'done' => true), $result);
	}

	public function test_export_audience_bookings_returns_empty_when_no_bookings(): void {
		$user = $this->make_user();
		Functions\when('get_user_by')->justReturn($user);
		$this->mock_all_tables_exist();

		$this->wpdb->shouldReceive('get_results')
			->once()
			->andReturn(array());

		$result = PrivacyExporters::export_audience_bookings('user@example.com');

		$this->assertSame(array(), $result['data']);
		$this->assertTrue($result['done']);
	}

	public function test_export_audience_bookings_exports_booking_data(): void {
		$user = $this->make_user();
		Functions\when('get_user_by')->justReturn($user);
		$this->mock_all_tables_exist();
		// Date and time go through DateFormatter, in the plugin's format (#2676).
		Functions\when('get_option')->justReturn(array());
		Functions\when('wp_date')->alias(static fn($format, $ts) => gmdate($format, (int) $ts));

		$bookings = array(
			array(
				'id' => 301,
				'booking_date' => '2024-08-01',
				'start_time' => '09:00:00',
				'end_time' => '10:00:00',
				'description' => 'Team standup',
				'status' => 'confirmed',
				'is_all_day' => 0,
				'environment_name' => 'Room A',
			),
		);

		$this->wpdb->shouldReceive('get_results')
			->once()
			->andReturn($bookings);

		$result = PrivacyExporters::export_audience_bookings('user@example.com');

		$this->assertCount(1, $result['data']);
		$this->assertTrue($result['done']);

		$item = $result['data'][0];
		$this->assertSame('ffc-audience-bookings', $item['group_id']);
		$this->assertSame('ffc-booking-301', $item['item_id']);

		$time_data = null;
		foreach ($item['data'] as $d) {
			if ($d['name'] === 'Time') {
				$time_data = $d;
				break;
			}
		}
		$this->assertNotNull($time_data);
		$this->assertSame('09:00 - 10:00', $time_data['value'], 'The stored seconds never reach the export.');
		$dates = array_column($item['data'], 'value', 'name');
		$this->assertSame('01/08/2024', $dates['Date']);
	}

	public function test_export_audience_form_invites_returns_empty_without_a_user_or_a_table(): void {
		Functions\when('get_user_by')->justReturn(false);
		$this->assertSame(array('data' => array(), 'done' => true), PrivacyExporters::export_audience_form_invites('nobody@example.com'));

		Functions\when('get_user_by')->justReturn($this->make_user());
		$this->mock_no_tables_exist();
		$this->assertSame(array('data' => array(), 'done' => true), PrivacyExporters::export_audience_form_invites('user@example.com'));
	}

	public function test_export_audience_form_invites_lists_each_invitation(): void {
		Functions\when('get_user_by')->justReturn($this->make_user());
		Functions\when('get_the_title')->justReturn('Evaluation');
		$this->mock_all_tables_exist();
		// The real DateFormatter: an alias mock would outlive this test, which
		// does not run in a process of its own.
		Functions\when('get_option')->justReturn(array());
		Functions\when('wp_date')->alias(static fn($format, $ts) => gmdate('Y-m-d H:i', (int) $ts));
		Functions\when('wp_timezone')->justReturn(new \DateTimeZone('UTC'));
		$this->wpdb->shouldReceive('get_results')->once()->andReturn(
			array(
				array(
					'id'          => 7,
					'form_id'     => 40,
					'sent_at'     => 1800000000,
					'send_count'  => 2,
					'description' => 'Workshop',
				),
			)
		);

		$result = PrivacyExporters::export_audience_form_invites('user@example.com');

		$this->assertTrue($result['done']);
		$this->assertSame('ffc-audience-form-invites', $result['data'][0]['group_id']);
		$this->assertSame('ffc-form-invite-7', $result['data'][0]['item_id']);
		$values = array_column($result['data'][0]['data'], 'value');
		$this->assertSame(array('Workshop', 'Evaluation'), array_slice($values, 0, 2));
		$this->assertStringContainsString('2027', $values[2], 'The last send, formatted.');
		$this->assertSame('2', $values[3]);
	}

	// ==================================================================
	// Paging stability and the two groups added in #2246
	// ==================================================================

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function paged_exporters(): array {
		return array(
			'certificates' => array( 'export_certificates', 't.submission_date DESC, t.id DESC' ),
			'appointments' => array( 'export_appointments', 't.appointment_date DESC, t.id DESC' ),
			'bookings'     => array( 'export_audience_bookings', 'b.booking_date DESC, b.id DESC' ),
		);
	}

	/**
	 * Two rows on the same date must not swap between pages, or one is
	 * exported twice and another never (#2246).
	 *
	 * @dataProvider paged_exporters
	 */
	public function test_a_paged_exporter_breaks_ties_on_the_id( string $method, string $order ): void {
		Functions\when('get_user_by')->justReturn($this->make_user());
		Functions\when('get_option')->justReturn(array());
		$this->mock_all_tables_exist();
		$sql = '';
		$this->wpdb->shouldReceive('get_results')->andReturnUsing(
			function ($query) use (&$sql) {
				if (false !== strpos((string) $query, 'LIMIT')) {
					$sql = (string) $query;
				}
				return array();
			}
		);

		PrivacyExporters::$method('user@example.com');

		$this->assertStringContainsString('ORDER BY ' . $order, preg_replace('/\s+/', ' ', $sql));
	}

	public function test_export_activity_log_returns_empty_without_a_user_or_a_table(): void {
		Functions\when('get_user_by')->justReturn(false);
		$this->assertSame(array('data' => array(), 'done' => true), PrivacyExporters::export_activity_log('nobody@example.com'));

		Functions\when('get_user_by')->justReturn($this->make_user());
		$this->mock_no_tables_exist();
		$this->assertSame(array('data' => array(), 'done' => true), PrivacyExporters::export_activity_log('user@example.com'));
	}

	public function test_export_activity_log_lists_the_user_entries_without_their_context(): void {
		Functions\when('get_user_by')->justReturn($this->make_user());
		$this->mock_all_tables_exist();
		$this->wpdb->shouldReceive('esc_like')->andReturnUsing(static fn($v) => $v);
		$sql = '';
		$this->wpdb->shouldReceive('get_results')->andReturnUsing(
			function ($query) use (&$sql) {
				if (false !== strpos((string) $query, 'SHOW COLUMNS')) {
					return array(); // An install with no encrypted address column.
				}
				$sql = (string) $query;
				return array(
					array('id' => '9', 'action' => 'privacy_request', 'level' => 'info', 'created_at' => '2026-10-30 10:00:00'),
				);
			}
		);

		$result = PrivacyExporters::export_activity_log('user@example.com');

		$this->assertTrue($result['done']);
		$this->assertSame('ffc-activity-log', $result['data'][0]['group_id']);
		$this->assertSame('ffc-activity-9', $result['data'][0]['item_id']);
		$this->assertSame(
			array('Privacy Request', 'Info', '30/10/2026 10:00'),
			array_column($result['data'][0]['data'], 'value')
		);
		$this->assertStringNotContainsString('context', $sql, 'The operator-facing context is never read.');
		$this->assertStringContainsString('ORDER BY created_at DESC, id DESC', $sql);
	}

	public function test_export_date_message_log_lists_each_delivery(): void {
		Functions\when('get_user_by')->justReturn($this->make_user());
		$this->mock_all_tables_exist();
		Functions\when('get_option')->justReturn(array());
		Functions\when('wp_date')->alias(static fn($format, $ts) => gmdate('Y-m-d', (int) $ts));
		Functions\when('wp_timezone')->justReturn(new \DateTimeZone('UTC'));
		$sql = '';
		$this->wpdb->shouldReceive('get_results')->andReturnUsing(
			function ($query) use (&$sql) {
				$sql = (string) $query;
				return array(
					array('id' => '3', 'occurrence_key' => '2026-05-20', 'sent_at' => '1800000000', 'rule_name' => 'Birthday'),
				);
			}
		);

		$result = PrivacyExporters::export_date_message_log('user@example.com');

		$this->assertTrue($result['done']);
		$this->assertSame('ffc-date-messages', $result['data'][0]['group_id']);
		$this->assertSame('ffc-date-message-3', $result['data'][0]['item_id']);
		$values = array_column($result['data'][0]['data'], 'value');
		$this->assertSame('Birthday', $values[0]);
		$this->assertStringContainsString('2026', $values[1]);
		$this->assertStringContainsString('2027', $values[2]);
		$this->assertStringContainsString('ORDER BY l.sent_at DESC, l.id DESC', preg_replace('/\s+/', ' ', $sql));
	}

	public function test_export_date_message_log_returns_empty_without_the_module_table(): void {
		Functions\when('get_user_by')->justReturn($this->make_user());
		$this->mock_no_tables_exist();

		$this->assertSame(array('data' => array(), 'done' => true), PrivacyExporters::export_date_message_log('user@example.com'));
	}

	public function test_export_audience_bookings_shows_all_day_label(): void {
		$user = $this->make_user();
		Functions\when('get_user_by')->justReturn($user);
		$this->mock_all_tables_exist();

		$bookings = array(
			array(
				'id' => 302,
				'booking_date' => '2024-08-02',
				'start_time' => '00:00',
				'end_time' => '23:59',
				'description' => 'Conference',
				'status' => 'confirmed',
				'is_all_day' => 1,
				'environment_name' => 'Hall B',
			),
		);

		$this->wpdb->shouldReceive('get_results')
			->once()
			->andReturn($bookings);

		$result = PrivacyExporters::export_audience_bookings('user@example.com');

		$item = $result['data'][0];
		$time_data = null;
		foreach ($item['data'] as $d) {
			if ($d['name'] === 'Time') {
				$time_data = $d;
				break;
			}
		}
		$this->assertNotNull($time_data);
		$this->assertSame('All Day', $time_data['value']);
	}

	public function test_export_audience_bookings_pagination_done_false_when_full_page(): void {
		$user = $this->make_user();
		Functions\when('get_user_by')->justReturn($user);
		$this->mock_all_tables_exist();

		$bookings = array();
		for ($i = 0; $i < 50; $i++) {
			$bookings[] = array(
				'id' => $i + 1,
				'booking_date' => '2024-01-01',
				'start_time' => '09:00',
				'end_time' => '10:00',
				'description' => '',
				'status' => 'confirmed',
				'is_all_day' => 0,
				'environment_name' => 'Room',
			);
		}

		$this->wpdb->shouldReceive('get_results')
			->once()
			->andReturn($bookings);

		$result = PrivacyExporters::export_audience_bookings('user@example.com');

		$this->assertFalse($result['done']);
	}

	// ==================================================================
	// export_usermeta()
	// ==================================================================

	public function test_export_usermeta_returns_empty_for_nonexistent_user(): void {
		Functions\when('get_user_by')->justReturn(false);

		$result = PrivacyExporters::export_usermeta('nobody@example.com');

		$this->assertSame(array('data' => array(), 'done' => true), $result);
	}

	public function test_export_usermeta_returns_empty_on_page_greater_than_one(): void {
		$user = $this->make_user();
		Functions\when('get_user_by')->justReturn($user);

		$result = PrivacyExporters::export_usermeta('user@example.com', 2);

		$this->assertSame(array('data' => array(), 'done' => true), $result);
	}

	public function test_export_usermeta_returns_empty_when_no_ffc_meta(): void {
		$user = $this->make_user();
		Functions\when('get_user_by')->justReturn($user);

		$this->wpdb->shouldReceive('get_results')
			->once()
			->andReturn(array());

		$result = PrivacyExporters::export_usermeta('user@example.com');

		$this->assertSame(array('data' => array(), 'done' => true), $result);
	}

	public function test_export_usermeta_exports_meta_data(): void {
		$user = $this->make_user();
		Functions\when('get_user_by')->justReturn($user);

		$meta_rows = array(
			array('meta_key' => 'ffc_theme_preference', 'meta_value' => 'dark'),
			array('meta_key' => 'ffc_notification_enabled', 'meta_value' => '1'),
		);

		$this->wpdb->shouldReceive('get_results')
			->once()
			->andReturn($meta_rows);

		$result = PrivacyExporters::export_usermeta('user@example.com');

		$this->assertCount(1, $result['data']);
		$this->assertTrue($result['done']);

		$item = $result['data'][0];
		$this->assertSame('ffc-usermeta', $item['group_id']);
		$this->assertSame('ffc-usermeta-42', $item['item_id']);
		$this->assertCount(2, $item['data']);
		// The key reads as words, not as the stored meta key (#2343).
		$this->assertSame('Theme preference', $item['data'][0]['name']);
		$this->assertSame('dark', $item['data'][0]['value']);
	}

	public function test_export_usermeta_redacts_sensitive_keys(): void {
		$user = $this->make_user();
		Functions\when('get_user_by')->justReturn($user);

		$meta_rows = array(
			array('meta_key' => 'ffc_cpf_rf_hash', 'meta_value' => 'abc123hash'),
			array('meta_key' => 'ffc_some_setting', 'meta_value' => 'visible'),
		);

		$this->wpdb->shouldReceive('get_results')
			->once()
			->andReturn($meta_rows);

		$result = PrivacyExporters::export_usermeta('user@example.com');

		// A one-way hash means nothing to the subject, so it is left out
		// rather than shown as a placeholder (#2343).
		$item = $result['data'][0];
		$this->assertSame(
			array(array('name' => 'Some setting', 'value' => 'visible')),
			$item['data']
		);
	}

	// ==================================================================
	// erase_personal_data()
	// ==================================================================

	public function test_erase_anonymizes_unlinked_records_and_leaves_account_data_alone(): void {
		// No account: the records found by e-mail hash are anonymised, and
		// nothing keyed on an account is touched (#1574).
		Functions\when('get_user_by')->justReturn(false);
		$this->mock_erase_dependencies();
		
		$queries = array();
		$this->wpdb->shouldReceive('query')->andReturnUsing(function ($sql) use (&$queries) {
			$queries[] = $sql;
			return 2;
		});
		// Only the rate-limit tables, which key on the address and not on an
		// account, are touched by a delete (#2343).
		$deleted_from = array();
		$this->wpdb->shouldReceive('delete')->andReturnUsing(function ($table) use (&$deleted_from) {
			$deleted_from[] = $table;
			return 0;
		});
		$this->wpdb->shouldReceive('get_var')->andReturnUsing(function ($sql) {
			return 0 === strpos((string) $sql, 'SHOW TABLES LIKE ') ? substr((string) $sql, 17) : '0';
		});

		$result = PrivacyErasers::erase_personal_data('nobody@example.com');

		$this->assertSame(array('wp_ffc_rate_limits', 'wp_ffc_rate_limit_logs'), $deleted_from);

		$this->assertTrue($result['items_removed']);
		$this->assertCount(2, $queries, 'Submissions and appointments, and no user-meta delete.');
		foreach ($queries as $sql) {
			$this->assertStringContainsString('email_hash = %s', $sql);
			$this->assertStringContainsString('t.email_hash = NULL', $sql, 'The hash that found the row is cleared too.');
		}
	}

	public function test_erase_reports_reregistration_and_recruitment_as_retained(): void {
		$user = $this->make_user();
		Functions\when('get_user_by')->justReturn($user);
		$this->mock_erase_dependencies();
				$this->wpdb->shouldReceive('query')->andReturn(0);
		$this->wpdb->shouldReceive('delete')->andReturn(0);
		$this->wpdb->shouldReceive('get_var')->andReturnUsing(function ($sql) {
			if (0 === strpos((string) $sql, 'SHOW TABLES LIKE ')) {
				return substr((string) $sql, 17);
			}
			return '2';
		});

		$result = PrivacyErasers::erase_personal_data('user@example.com');

		$this->assertTrue($result['items_retained']);
		$this->assertFalse($result['items_removed']);
		$joined = implode(' ', $result['messages']);
		$this->assertStringContainsString('reregistration submissions retained', $joined);
		$this->assertStringContainsString('recruitment candidacies retained', $joined);
	}

	public function test_erase_anonymizes_submissions_no_other_tables(): void {
		$user = $this->make_user();
		Functions\when('get_user_by')->justReturn($user);
		$this->mock_erase_dependencies();
		$this->mock_no_tables_exist();

		// submissions UPDATE returns 3, usermeta DELETE returns 0
		$query_call = 0;
		$this->wpdb->shouldReceive('query')
			->andReturnUsing(function () use (&$query_call) {
				$query_call++;
				if ($query_call === 1) {
					return 3; // submissions anonymize
				}
				return 0; // usermeta delete
			});

		$result = PrivacyErasers::erase_personal_data('user@example.com');

		$this->assertTrue($result['items_removed']);
		$this->assertTrue($result['items_retained']);
		$this->assertTrue($result['done']);
		$this->assertNotEmpty($result['messages']);
	}

	public function test_erase_with_all_tables_existing(): void {
		$user = $this->make_user();
		Functions\when('get_user_by')->justReturn($user);
		$this->mock_erase_dependencies();
		$this->mock_all_tables_exist();

		// wpdb->query calls: submissions, appointments, activity log, usermeta
		$query_call = 0;
		$this->wpdb->shouldReceive('query')
			->andReturnUsing(function () use (&$query_call) {
				$query_call++;
				switch ($query_call) {
					case 1: return 2;  // submissions anonymize
					case 2: return 1;  // appointments anonymize
					case 3: return 0;  // activity log anonymize
					case 4: return 5;  // usermeta delete
					default: return 0;
				}
			});

		// wpdb->delete calls for audience members, booking users, permissions, profiles
		$this->wpdb->shouldReceive('delete')
			->andReturn(1);

		$result = PrivacyErasers::erase_personal_data('user@example.com');

		$this->assertTrue($result['items_removed']);
		$this->assertTrue($result['items_retained']);
		$this->assertTrue($result['done']);
		$this->assertNotEmpty($result['messages']);
	}

	public function test_erase_with_zero_affected_rows(): void {
		$user = $this->make_user();
		Functions\when('get_user_by')->justReturn($user);
		$this->mock_erase_dependencies();
		$this->mock_no_tables_exist();

		$this->wpdb->shouldReceive('query')
			->andReturn(0);

		$result = PrivacyErasers::erase_personal_data('user@example.com');

		$this->assertFalse($result['items_removed']);
		$this->assertFalse($result['items_retained']);
		$this->assertSame(array(), $result['messages']);
		$this->assertTrue($result['done']);
	}

	public function test_erase_deletes_audience_members_and_reports_message(): void {
		$user = $this->make_user();
		Functions\when('get_user_by')->justReturn($user);
		$this->mock_erase_dependencies();
		$this->mock_all_tables_exist();

		// submissions=0, appointments=0, activity_log=0, usermeta=0
		$this->wpdb->shouldReceive('query')
			->andReturn(0);

		// wpdb->delete: audience members=3, every other table 0.
		$this->wpdb->shouldReceive('delete')
			->andReturnUsing(static fn ($table) => 'wp_ffc_audience_members' === $table ? 3 : 0);

		$result = PrivacyErasers::erase_personal_data('user@example.com');

		$this->assertTrue($result['items_removed']);
		$this->assertTrue($result['done']);

		$found_membership_msg = false;
		foreach ($result['messages'] as $msg) {
			if (strpos($msg, '3') !== false && strpos($msg, 'audience') !== false) {
				$found_membership_msg = true;
				break;
			}
		}
		$this->assertTrue($found_membership_msg, 'Expected message about audience memberships removed');
	}

	public function test_erase_deletes_post_event_form_invitations(): void {
		Functions\when('get_user_by')->justReturn($this->make_user());
		$this->mock_erase_dependencies();
		$this->mock_all_tables_exist();
		$this->wpdb->shouldReceive('query')->andReturn(0);
		$deleted = array();
		$this->wpdb->shouldReceive('delete')->andReturnUsing(
			static function ($table, $where) use (&$deleted) {
				$deleted[$table] = $where;
				return 'wp_ffc_audience_form_invites' === $table ? 2 : 0;
			}
		);

		$result = PrivacyErasers::erase_personal_data('user@example.com');

		$this->assertSame(array('user_id' => 42), $deleted['wp_ffc_audience_form_invites'] ?? null);
		$this->assertTrue($result['items_removed']);
	}

	// A presence corrected after check-in closed carries its reason (#3240).
	public function test_attendance_export_shows_a_correction_reason(): void {
		Functions\when('get_user_by')->justReturn($this->make_user());
		$this->mock_all_tables_exist();
		$this->wpdb->shouldReceive('get_results')->once()->andReturn(
			array(
				array(
					'id' => 9,
					'attendance_date' => '2027-03-01',
					'checked_at' => 1800000000,
					'method' => 'manual',
					'mark_reason' => 'Signed the paper list',
					'description' => 'Workshop',
				),
				array(
					'id' => 10,
					'attendance_date' => '2027-03-02',
					'checked_at' => 1800000000,
					'method' => 'qr',
					'mark_reason' => null,
					'description' => 'Workshop',
				),
			)
		);

		$result = PrivacyExporters::export_audience_attendance('user@example.com');

		$names = static fn (array $item): array => array_column($item['data'], 'value', 'name');
		$this->assertSame('Signed the paper list', $names($result['data'][0])['Reason for the change'] ?? null);
		$this->assertArrayNotHasKey('Reason for the change', $names($result['data'][1]));
	}

	public function test_erasure_clears_a_correction_reason_with_the_link(): void {
		Functions\when('get_user_by')->justReturn($this->make_user());
		$this->mock_all_tables_exist();
		$this->mock_erase_dependencies();
		$queries = array();
		$this->wpdb->shouldReceive('query')->andReturnUsing(
			static function ($sql) use (&$queries) {
				$queries[] = $sql;
				return 0;
			}
		);

		PrivacyErasers::erase_personal_data('user@example.com');

		$this->assertContains('UPDATE %i SET user_id = NULL, mark_reason = NULL WHERE user_id = %d', $queries);
	}

	public function test_erase_deletes_user_profile_and_reports_message(): void {
		$user = $this->make_user();
		Functions\when('get_user_by')->justReturn($user);
		$this->mock_erase_dependencies();
		$this->mock_all_tables_exist();

		// submissions=0, appointments=0, activity_log=0, usermeta=0
		$this->wpdb->shouldReceive('query')
			->andReturn(0);

		// wpdb->delete: only the profile row exists. Keyed on the table, so a
		// new relationship erased in between does not shift it (#2024).
		$this->wpdb->shouldReceive('delete')
			->andReturnUsing(static fn($table) => 'wp_ffc_user_profiles' === $table ? 1 : 0);

		$result = PrivacyErasers::erase_personal_data('user@example.com');

		$this->assertTrue($result['items_removed']);
		$this->assertTrue($result['done']);

		$found_profile_msg = false;
		foreach ($result['messages'] as $msg) {
			if (strpos($msg, 'profile') !== false || strpos($msg, 'User profile') !== false) {
				$found_profile_msg = true;
				break;
			}
		}
		$this->assertTrue($found_profile_msg, 'Expected message about user profile deleted');
	}

	public function test_erase_deletes_usermeta_and_reports_message(): void {
		$user = $this->make_user();
		Functions\when('get_user_by')->justReturn($user);
		$this->mock_erase_dependencies();
		$this->mock_no_tables_exist();

		// submissions=0, usermeta=7
		$query_call = 0;
		$this->wpdb->shouldReceive('query')
			->andReturnUsing(function () use (&$query_call) {
				$query_call++;
				if ($query_call === 1) {
					return 0; // submissions
				}
				return 7; // usermeta delete
			});

		$result = PrivacyErasers::erase_personal_data('user@example.com');

		$this->assertTrue($result['items_removed']);
		$this->assertTrue($result['done']);

		$found_settings_msg = false;
		foreach ($result['messages'] as $msg) {
			if (strpos($msg, '7') !== false && strpos($msg, 'settings') !== false) {
				$found_settings_msg = true;
				break;
			}
		}
		$this->assertTrue($found_settings_msg, 'Expected message about user settings removed');
	}

	// ==================================================================
	// Return structure validation
	// ==================================================================

	public function test_export_methods_return_correct_structure(): void {
		Functions\when('get_user_by')->justReturn(false);
		$this->mock_erase_dependencies();
		$this->wpdb->shouldReceive('get_var')->andReturn(null)->byDefault();
		$this->wpdb->shouldReceive('get_results')->andReturn(array())->byDefault();
		$this->wpdb->shouldReceive('query')->andReturn(0)->byDefault();

		$export_methods = [
			'export_profile',
			'export_certificates',
			'export_appointments',
			'export_audience_groups',
			'export_audience_bookings',
			'export_reregistration',
			'export_recruitment',
			'export_usermeta',
		];

		foreach ($export_methods as $method) {
			$result = PrivacyExporters::$method('nobody@example.com');

			$this->assertArrayHasKey('data', $result, "Missing 'data' key in $method return");
			$this->assertArrayHasKey('done', $result, "Missing 'done' key in $method return");
			$this->assertIsArray($result['data'], "'data' should be array in $method");
			$this->assertIsBool($result['done'], "'done' should be bool in $method");
		}
	}

	public function test_erase_returns_correct_structure(): void {
		Functions\when('get_user_by')->justReturn(false);
		$this->mock_erase_dependencies();
		$this->wpdb->shouldReceive('get_var')->andReturn(null)->byDefault();
		$this->wpdb->shouldReceive('get_results')->andReturn(array())->byDefault();
		$this->wpdb->shouldReceive('query')->andReturn(0)->byDefault();

		$result = PrivacyErasers::erase_personal_data('nobody@example.com');

		$this->assertArrayHasKey('items_removed', $result);
		$this->assertArrayHasKey('items_retained', $result);
		$this->assertArrayHasKey('messages', $result);
		$this->assertArrayHasKey('done', $result);
		$this->assertIsArray($result['messages']);
	}

	/**
	 * The prepare() call that built the subject predicate, if any.
	 *
	 * @param array<int, array<int, mixed>> $calls Every prepare() call's arguments.
	 * @return array<int, mixed>|null
	 */
	private function find_owns_row_call(array $calls): ?array {
		foreach ($calls as $args) {
			if (is_string($args[0]) && 0 === strpos($args[0], '(t.user_id = %d')) {
				return $args;
			}
		}
		return null;
	}
}
