<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use FreeFormCertificate\Reregistration\ReregistrationFrontend;

/**
 * Thrown by wp_send_json_error stub to halt execution (simulates die()).
 */
class FrontendJsonErrorException extends \RuntimeException {
	/** @var array<string, mixed> */
	public array $payload;

	public function __construct(array $payload = array()) {
		$this->payload = $payload;
		parent::__construct($payload['message'] ?? 'wp_send_json_error');
	}
}

/**
 * Thrown by wp_send_json_success stub to halt execution (simulates die()).
 */
class FrontendJsonSuccessException extends \RuntimeException {
	/** @var array<string, mixed> */
	public array $payload;

	public function __construct(array $payload = array()) {
		$this->payload = $payload;
		parent::__construct('wp_send_json_success');
	}
}

/**
 * Tests for ReregistrationFrontend: init hook registration,
 * AJAX get_form / submit / save_draft guards and delegation,
 * and backward-compatible delegate methods.
 *
 * @covers \FreeFormCertificate\Reregistration\ReregistrationFrontend
 */
class ReregistrationFrontendTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/** @var array<string, array{0: string, 1: array}> Captured add_action calls */
	private array $registered_actions = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		// The campaign window is read on the site's clock (#2242); pin it
		// inside the fixtures' campaigns.
		Functions\when( 'current_time' )->alias(
			static function ( $type ) {
				return 'Y-m-d' === $type ? '2026-06-15' : ( 'mysql' === $type ? '2026-06-15 12:00:00' : 0 );
			}
		);


		// Translation stubs
		Functions\when('__')->returnArg();
		Functions\when('esc_html__')->returnArg();
		Functions\when('esc_html')->returnArg();
		Functions\when('esc_attr')->returnArg();
		Functions\when('wp_kses_post')->returnArg();

		// Default WP stubs
		Functions\when('absint')->alias(function ($val) {
			return abs(intval($val));
		});
		Functions\when('sanitize_text_field')->alias('trim');
		Functions\when('wp_unslash')->returnArg();
		Functions\when('check_ajax_referer')->justReturn(true);

		// Capture add_action
		$actions = &$this->registered_actions;
		Functions\when('add_action')->alias(function ($hook, $callback) use (&$actions) {
			$actions[$hook] = $callback;
			return true;
		});

		// JSON response stubs — throw to simulate die()
		Functions\when('wp_send_json_error')->alias(function ($data = null) {
			throw new FrontendJsonErrorException(is_array($data) ? $data : array());
		});

		Functions\when('wp_send_json_success')->alias(function ($data = null) {
			throw new FrontendJsonSuccessException(is_array($data) ? $data : array());
		});

		// Mock $wpdb for repository calls
		global $wpdb;
		$wpdb = Mockery::mock('wpdb');
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive('prepare')->andReturnUsing(function () {
			return func_get_args()[0];
		})->byDefault();
		$wpdb->shouldReceive('get_row')->andReturn(null)->byDefault();
		$wpdb->shouldReceive('get_results')->andReturn(array())->byDefault();
		$wpdb->shouldReceive('get_col')->andReturn(array())->byDefault();
		$wpdb->shouldReceive('update')->andReturn(1)->byDefault();

		// Cache stubs
		Functions\when('wp_cache_get')->justReturn(false);
		Functions\when('wp_cache_set')->justReturn(true);
		Functions\when('wp_cache_delete')->justReturn(true);

		$this->registered_actions = array();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
		unset($_POST['reregistration_id'], $_POST['nonce'], $_POST['user_id']);
	}

	// ==================================================================
	// init()
	// ==================================================================

	public function test_init_registers_the_ajax_actions(): void {
		ReregistrationFrontend::init();

		$this->assertArrayHasKey('wp_ajax_ffc_retract_reregistration', $this->registered_actions, 'Retract (#2242).');

		$this->assertArrayHasKey('wp_ajax_ffc_get_reregistration_form', $this->registered_actions);
		$this->assertArrayHasKey('wp_ajax_ffc_submit_reregistration', $this->registered_actions);
		$this->assertArrayHasKey('wp_ajax_ffc_save_reregistration_draft', $this->registered_actions);
		$this->assertArrayHasKey('wp_ajax_ffc_import_previous_reregistration', $this->registered_actions);
	}

	/**
	 * None of the four accepts an anonymous visitor.
	 *
	 * Only `wp_ajax_` is registered, never `wp_ajax_nopriv_`. It is worth
	 * asserting because the new handler returns PII in clear text: a `nopriv`
	 * added by mistake would open reregistration history to whoever is not
	 * logged in.
	 *
	 * @return void
	 */
	public function test_no_handler_is_registered_for_anonymous_visitors(): void {
		ReregistrationFrontend::init();

		foreach ( array_keys( $this->registered_actions ) as $hook ) {
			$this->assertStringStartsNotWith( 'wp_ajax_nopriv_', (string) $hook );
		}
	}

	public function test_init_callbacks_point_to_class_methods(): void {
		ReregistrationFrontend::init();

		$get_form_cb = $this->registered_actions['wp_ajax_ffc_get_reregistration_form'];
		$this->assertIsArray($get_form_cb);
		$this->assertSame(ReregistrationFrontend::class, $get_form_cb[0]);
		$this->assertSame('ajax_get_form', $get_form_cb[1]);
	}

	// ==================================================================
	// ajax_import_previous() — the authorization, which is what matters here
	// ==================================================================

	/**
	 * Outside the campaign nothing is imported -- and no history is even read.
	 *
	 * This is the test that guards the endpoint: it returns PII in CLEAR TEXT,
	 * so the refusal has to come BEFORE any read. The user comes from
	 * `get_current_user_id()`, never from the POST, and the source submission
	 * is looked up by that user -- there is no source id the client can send.
	 *
	 * @return void
	 */
	public function test_ajax_import_previous_refuses_a_user_outside_the_campaign(): void {
		Functions\when('get_current_user_id')->justReturn(1);

		$_POST['reregistration_id'] = 1;

		global $wpdb;
		$rereg = (object) array('id' => 1, 'status' => 'active', 'title' => 'Current');
		// get_by_id -> active campaign; submission lookup -> nothing.
		$wpdb->shouldReceive('get_row')->andReturn($rereg, null);
		$wpdb->shouldReceive('get_results')->andReturn(array());
		$wpdb->shouldNotReceive('insert');

		$ex = null;
		try {
			ReregistrationFrontend::ajax_import_previous();
		} catch (FrontendJsonErrorException $e) {
			$ex = $e;
		}

		$this->assertNotNull($ex);
		$this->assertStringContainsString('not part of this reregistration', $ex->payload['message']);
	}

	/**
	 * With no campaign id, it refuses before anything else.
	 *
	 * @return void
	 */
	public function test_ajax_import_previous_errors_when_no_reregistration_id(): void {
		Functions\when('get_current_user_id')->justReturn(1);
		$_POST['reregistration_id'] = 0;

		$ex = null;
		try {
			ReregistrationFrontend::ajax_import_previous();
		} catch (FrontendJsonErrorException $e) {
			$ex = $e;
		}

		$this->assertNotNull($ex);
		$this->assertStringContainsString('Invalid request', $ex->payload['message']);
	}

	/**
	 * A logged-out user is refused even with a valid id in the POST.
	 *
	 * @return void
	 */
	public function test_ajax_import_previous_errors_when_no_user(): void {
		Functions\when('get_current_user_id')->justReturn(0);
		$_POST['reregistration_id'] = 1;
		// IDOR: the client DOES send a user_id, and it has to be ignored.
		// Without this line the test would pass even if the handler read from
		// the POST -- that is what the mutation showed. With it, reading from
		// the POST makes the handler carry on with user 99 and the test breaks.
		$_POST['user_id'] = 99;

		$ex = null;
		try {
			ReregistrationFrontend::ajax_import_previous();
		} catch (FrontendJsonErrorException $e) {
			$ex = $e;
		}

		$this->assertNotNull($ex);
		$this->assertStringContainsString('Invalid request', $ex->payload['message']);
	}

	// ==================================================================
	// ajax_get_form() — early-exit guards
	// ==================================================================

	public function test_ajax_get_form_errors_when_no_reregistration_id(): void {
		Functions\when('get_current_user_id')->justReturn(1);

		$_POST['reregistration_id'] = 0;

		$ex = null;
		try {
			ReregistrationFrontend::ajax_get_form();
		} catch (FrontendJsonErrorException $e) {
			$ex = $e;
		}

		$this->assertNotNull($ex);
		$this->assertStringContainsString('Invalid request', $ex->payload['message']);
	}

	public function test_ajax_get_form_errors_when_no_user(): void {
		Functions\when('get_current_user_id')->justReturn(0);

		$_POST['reregistration_id'] = 5;

		$ex = null;
		try {
			ReregistrationFrontend::ajax_get_form();
		} catch (FrontendJsonErrorException $e) {
			$ex = $e;
		}

		$this->assertNotNull($ex);
		$this->assertStringContainsString('Invalid request', $ex->payload['message']);
	}

	public function test_ajax_get_form_errors_when_rereg_not_found(): void {
		Functions\when('get_current_user_id')->justReturn(1);

		$_POST['reregistration_id'] = 99;

		// wpdb->get_row returns null (no reregistration found)
		$ex = null;
		try {
			ReregistrationFrontend::ajax_get_form();
		} catch (FrontendJsonErrorException $e) {
			$ex = $e;
		}

		$this->assertNotNull($ex);
		$this->assertStringContainsString('not found or not active', $ex->payload['message']);
	}

	/**
	 * No row AND outside the campaign's audiences: refuse, and create NOTHING.
	 *
	 * This test used to assert the defect. It froze the message "No submission
	 * found for this user." as correct behaviour -- and that message was the
	 * dead end: #1125 put `no_submission` in SUBMITTABLE_STATUSES, the
	 * dashboard drew the button, and the handler refused precisely the state
	 * declared submittable. The refusal still exists, but only for whoever
	 * genuinely does not belong to the campaign.
	 *
	 * The half that matters here is the security one: creating on demand must
	 * not become "any logged-in user earns a row by posting an id".
	 */
	public function test_ajax_get_form_refuses_a_user_outside_the_campaign_audiences(): void {
		Functions\when('get_current_user_id')->justReturn(1);

		$_POST['reregistration_id'] = 1;

		global $wpdb;
		$rereg = (object) array('id' => 1, 'status' => 'active', 'title' => 'Test');
		// get_by_id -> active campaign; submission lookup -> nothing.
		$wpdb->shouldReceive('get_row')->andReturn($rereg, null);
		// get_active_for_user does not return the campaign: user with no audience.
		$wpdb->shouldReceive('get_results')->andReturn(array());
		$wpdb->shouldNotReceive('insert');

		$ex = null;
		try {
			ReregistrationFrontend::ajax_get_form();
		} catch (FrontendJsonErrorException $e) {
			$ex = $e;
		}

		$this->assertNotNull($ex);
		$this->assertStringContainsString('not part of this reregistration', $ex->payload['message']);
	}

	/**
	 * No row but INSIDE the campaign: the row is born, and the flow carries on.
	 *
	 * The happy path that was missing. The suite only had refusal tests for the
	 * three handlers -- including the one that asserted the wrong refusal --,
	 * and the single #1125 test asserts that `no_submission` is in the
	 * constant. That is: the declaration was proven and the behaviour never was.
	 *
	 * It goes through `save_draft` on purpose: it is the shallowest handler
	 * after `submission_for()`, so it proves the creation without needing an
	 * alias mock on the renderer -- which is process-global and would break
	 * neighbouring tests by order (the #1053 / #1177 lesson).
	 */
	public function test_ajax_save_draft_creates_the_missing_row_for_an_entitled_user(): void {
		Functions\when('get_current_user_id')->justReturn(7);
		Functions\when('wp_parse_args')->alias(function ($args, $defaults) {
			return array_merge($defaults, $args);
		});
		Functions\when('wp_json_encode')->alias('json_encode');
		Functions\when('sanitize_textarea_field')->returnArg();

		$_POST['reregistration_id'] = 5;

		$rereg      = (object) array('id' => 5, 'status' => 'active', 'title' => 'Campaign', 'start_date' => '2026-01-01 00:00:00', 'end_date' => '2026-06-30 23:59:00');
		$audience   = (object) array('id' => 3, 'parent_id' => null, 'name' => 'Audience');
		$created    = (object) array('id' => 42, 'reregistration_id' => '5', 'user_id' => '7', 'status' => 'pending');
		$lookups    = 0;

		global $wpdb;
		// `prepare` returning the raw SQL does not tell the two `WHERE id = %d`
		// queries apart (campaign and audience), so here it interpolates.
		$wpdb->shouldReceive('prepare')->andReturnUsing(function (...$args) {
			$sql  = array_shift($args);
			$flat = array();
			foreach ($args as $arg) {
				foreach (is_array($arg) ? $arg : array($arg) as $one) {
					$flat[] = $one;
				}
			}
			return preg_replace_callback('/%[ids]/', function () use (&$flat) {
				return (string) array_shift($flat);
			}, $sql);
		});

		$wpdb->shouldReceive('get_row')->andReturnUsing(
			function ($sql) use ($rereg, $audience, $created, &$lookups) {
				if (false !== strpos($sql, 'reregistration_id = 5 AND user_id = 7')) {
					++$lookups;
					// Before the INSERT it does not exist; after it, it does.
					return $lookups > 1 ? $created : null;
				}
				if (false !== strpos($sql, 'ffc_reregistrations WHERE id = 5')) {
					return $rereg;
				}
				if (false !== strpos($sql, 'ffc_audiences WHERE id = 3')) {
					return $audience;
				}
				return null;
			}
		);

		$wpdb->shouldReceive('get_results')->andReturnUsing(
			function ($sql) use ($rereg, $audience) {
				// The user's audiences.
				if (false !== strpos($sql, 'm.user_id = 7')) {
					return array($audience);
				}
				// The active campaigns of the user's audiences, with the
				// audience each one was reached through (#3129).
				if (false !== strpos($sql, 'AS ffc_via_audience')) {
					return array((object) array_merge((array) $rereg, array('ffc_via_audience' => 3)));
				}
				return array();
			}
		);

		$inserted = array();
		$wpdb->shouldReceive('insert')->once()->andReturnUsing(
			function ($table, $data) use (&$inserted) {
				$inserted = $data;
				return 1;
			}
		);
		$wpdb->insert_id = 42;
		// The draft write tests the row's status in the same statement (#2242).
		$wpdb->shouldReceive('query')->once()->andReturn(1);

		$ex = null;
		try {
			ReregistrationFrontend::ajax_save_draft();
		} catch (FrontendJsonSuccessException $e) {
			$ex = $e;
		}

		$this->assertNotNull($ex, 'the draft should have been saved onto the freshly created row');
		$this->assertSame(5, $inserted['reregistration_id']);
		$this->assertSame(7, $inserted['user_id']);
		$this->assertSame('pending', $inserted['status'], 'the row is born in the same state the seeding writes');
		$this->assertSame(2, $lookups, 'read, create, re-read — the re-read is what resolves the race against the UNIQUE');
	}

	/**
	 * A pending row left from before the person left the campaign's audiences
	 * is not theirs to fill (#2688): the row exists, the membership does not.
	 */
	public function test_ajax_get_form_refuses_a_pending_row_its_owner_no_longer_belongs_to(): void {
		Functions\when('get_current_user_id')->justReturn(1);

		$_POST['reregistration_id'] = 1;

		global $wpdb;
		$rereg      = (object) array('id' => 1, 'status' => 'active', 'title' => 'Test');
		$submission = (object) array('id' => 10, 'status' => 'pending', 'user_id' => 1);
		$wpdb->shouldReceive('get_row')->andReturn($rereg, $submission);
		// get_active_for_user: the user is in no audience any more.
		$wpdb->shouldReceive('get_results')->andReturn(array());
		$wpdb->shouldNotReceive('insert');

		$ex = null;
		try {
			ReregistrationFrontend::ajax_get_form();
		} catch (FrontendJsonErrorException $e) {
			$ex = $e;
		}

		$this->assertNotNull($ex);
		$this->assertStringContainsString('not part of this reregistration', $ex->payload['message']);
	}

	public function test_ajax_get_form_errors_when_submission_already_approved(): void {
		Functions\when('get_current_user_id')->justReturn(1);

		$_POST['reregistration_id'] = 1;

		global $wpdb;
		$rereg = (object) array('id' => 1, 'status' => 'active', 'title' => 'Test');
		$submission = (object) array('id' => 10, 'status' => 'approved', 'user_id' => 1);
		$wpdb->shouldReceive('get_row')
			->andReturn($rereg, $submission);

		$ex = null;
		try {
			ReregistrationFrontend::ajax_get_form();
		} catch (FrontendJsonErrorException $e) {
			$ex = $e;
		}

		$this->assertNotNull($ex);
		$this->assertStringContainsString('already been completed or expired', $ex->payload['message']);
	}

	public function test_ajax_get_form_errors_when_submission_expired(): void {
		Functions\when('get_current_user_id')->justReturn(1);

		$_POST['reregistration_id'] = 1;

		global $wpdb;
		$rereg = (object) array('id' => 1, 'status' => 'active', 'title' => 'Test');
		$submission = (object) array('id' => 10, 'status' => 'expired', 'user_id' => 1);
		$wpdb->shouldReceive('get_row')
			->andReturn($rereg, $submission);

		$ex = null;
		try {
			ReregistrationFrontend::ajax_get_form();
		} catch (FrontendJsonErrorException $e) {
			$ex = $e;
		}

		$this->assertNotNull($ex);
		$this->assertStringContainsString('already been completed or expired', $ex->payload['message']);
	}

	// ==================================================================
	// ajax_submit() — early-exit guards
	// ==================================================================

	public function test_ajax_submit_errors_when_no_reregistration_id(): void {
		Functions\when('get_current_user_id')->justReturn(1);

		$_POST['reregistration_id'] = 0;

		$ex = null;
		try {
			ReregistrationFrontend::ajax_submit();
		} catch (FrontendJsonErrorException $e) {
			$ex = $e;
		}

		$this->assertNotNull($ex);
		$this->assertStringContainsString('Invalid request', $ex->payload['message']);
	}

	public function test_ajax_submit_errors_when_rereg_not_found(): void {
		Functions\when('get_current_user_id')->justReturn(1);

		$_POST['reregistration_id'] = 99;

		$ex = null;
		try {
			ReregistrationFrontend::ajax_submit();
		} catch (FrontendJsonErrorException $e) {
			$ex = $e;
		}

		$this->assertNotNull($ex);
		$this->assertStringContainsString('not found or not active', $ex->payload['message']);
	}

	public function test_ajax_submit_errors_when_submission_already_approved(): void {
		Functions\when('get_current_user_id')->justReturn(1);

		$_POST['reregistration_id'] = 1;

		global $wpdb;
		$rereg = (object) array('id' => 1, 'status' => 'active', 'title' => 'Test');
		$submission = (object) array('id' => 10, 'status' => 'approved', 'user_id' => 1);
		$wpdb->shouldReceive('get_row')
			->andReturn($rereg, $submission);

		$ex = null;
		try {
			ReregistrationFrontend::ajax_submit();
		} catch (FrontendJsonErrorException $e) {
			$ex = $e;
		}

		$this->assertNotNull($ex);
		$this->assertStringContainsString('already been completed or expired', $ex->payload['message']);
	}

	// ==================================================================
	// ajax_save_draft() — early-exit guards
	// ==================================================================

	public function test_ajax_save_draft_errors_when_no_reregistration_id(): void {
		Functions\when('get_current_user_id')->justReturn(1);

		$_POST['reregistration_id'] = 0;

		$ex = null;
		try {
			ReregistrationFrontend::ajax_save_draft();
		} catch (FrontendJsonErrorException $e) {
			$ex = $e;
		}

		$this->assertNotNull($ex);
		$this->assertStringContainsString('Invalid request', $ex->payload['message']);
	}

	public function test_ajax_save_draft_errors_when_rereg_not_active(): void {
		Functions\when('get_current_user_id')->justReturn(1);

		$_POST['reregistration_id'] = 1;

		global $wpdb;
		$rereg = (object) array('id' => 1, 'status' => 'closed', 'title' => 'Test');
		$wpdb->shouldReceive('get_row')->andReturn($rereg);

		$ex = null;
		try {
			ReregistrationFrontend::ajax_save_draft();
		} catch (FrontendJsonErrorException $e) {
			$ex = $e;
		}

		$this->assertNotNull($ex);
		$this->assertStringContainsString('not active', $ex->payload['message']);
	}

	public function test_ajax_save_draft_errors_when_submission_approved(): void {
		Functions\when('get_current_user_id')->justReturn(1);

		$_POST['reregistration_id'] = 1;

		global $wpdb;
		$rereg = (object) array('id' => 1, 'status' => 'active', 'title' => 'Test');
		$submission = (object) array('id' => 10, 'status' => 'approved', 'user_id' => 1);
		$wpdb->shouldReceive('get_row')
			->andReturn($rereg, $submission);

		$ex = null;
		try {
			ReregistrationFrontend::ajax_save_draft();
		} catch (FrontendJsonErrorException $e) {
			$ex = $e;
		}

		$this->assertNotNull($ex);
		$this->assertStringContainsString('already been completed', $ex->payload['message'], 'An approved submission is refused before any write, and the message says why.');
	}

	// ==================================================================
	// ajax_retract() (#2242)
	// ==================================================================

	private function retract(): FrontendJsonErrorException|FrontendJsonSuccessException {
		try {
			ReregistrationFrontend::ajax_retract();
		} catch (FrontendJsonErrorException|FrontendJsonSuccessException $e) {
			return $e;
		}
		$this->fail('ajax_retract() must answer.');
	}

	private function campaign(string $status = 'active'): object {
		return (object) array('id' => 1, 'status' => $status, 'title' => 'Test', 'start_date' => '2026-01-01', 'end_date' => '2026-06-30');
	}

	public function test_ajax_retract_takes_back_an_unreviewed_submission(): void {
		Functions\when('get_current_user_id')->justReturn(1);
		// The activity log is off on an install nobody configured.
		Functions\when('get_option')->alias(static fn ($key, $default = false) => $default);
		$_POST['reregistration_id'] = 1;

		global $wpdb;
		$wpdb->shouldReceive('get_row')->andReturn($this->campaign(), (object) array('id' => 10, 'status' => 'submitted', 'user_id' => 1));
		$writes = array();
		$wpdb->shouldReceive('query')->andReturnUsing(static function ($sql) use (&$writes) {
			$writes[] = $sql;
			return 1;
		});

		$answer = $this->retract();

		$this->assertInstanceOf(FrontendJsonSuccessException::class, $answer);
		$this->assertCount(1, $writes, 'One conditional write.');
		$this->assertStringContainsString('status IN (%s)', $writes[0], 'Only a submission awaiting review moves.');
	}

	/**
	 * @dataProvider provider_retract_refusals
	 */
	public function test_ajax_retract_refuses(string $campaign_status, string $submission_status, string $now): void {
		Functions\when('get_current_user_id')->justReturn(1);
		Functions\when('current_time')->justReturn($now);
		$_POST['reregistration_id'] = 1;

		global $wpdb;
		$wpdb->shouldReceive('get_row')->andReturn($this->campaign($campaign_status), (object) array('id' => 10, 'status' => $submission_status, 'user_id' => 1));
		$wpdb->shouldReceive('query')->never();

		$answer = $this->retract();

		$this->assertInstanceOf(FrontendJsonErrorException::class, $answer);
		$this->assertStringContainsString('can no longer be retracted', $answer->payload['message']);
	}

	/**
	 * @return array<string, array{string, string, string}>
	 */
	public static function provider_retract_refusals(): array {
		return array(
			'already reviewed'     => array('active', 'approved', '2026-06-15 12:00:00'),
			'rejected'             => array('active', 'rejected', '2026-06-15 12:00:00'),
			'still a draft'        => array('active', 'in_progress', '2026-06-15 12:00:00'),
			'window closed'        => array('active', 'submitted', '2026-07-01 00:00:01'),
			'campaign not active'  => array('closed', 'submitted', '2026-06-15 12:00:00'),
		);
	}

	public function test_ajax_retract_errors_when_no_reregistration_id(): void {
		Functions\when('get_current_user_id')->justReturn(1);
		$_POST['reregistration_id'] = 0;

		$answer = $this->retract();

		$this->assertInstanceOf(FrontendJsonErrorException::class, $answer);
		$this->assertSame('Invalid request.', $answer->payload['message']);
	}

	// ==================================================================
	// get_user_reregistrations() — returns structured array
	// ==================================================================

	public function test_get_user_reregistrations_returns_empty_when_no_active(): void {
		global $wpdb;
		$wpdb->shouldReceive('get_results')->andReturn(array());

		$result = ReregistrationFrontend::get_user_reregistrations(1);

		$this->assertIsArray($result);
		$this->assertEmpty($result);
	}

	/**
	 * Answer the campaign reads with the one campaign and the batched
	 * submission read (#3129) with the given rows.
	 *
	 * @param object       $rereg       The active campaign.
	 * @param list<object> $submissions The person's submissions.
	 */
	private function campaignsWithSubmissions(object $rereg, array $submissions): void {
		global $wpdb;
		$wpdb->shouldReceive('get_results')->andReturnUsing(
			static fn($sql) => str_contains((string) $sql, 'reregistration_id IN (') ? $submissions : array($rereg)
		);
	}

	public function test_get_user_reregistrations_maps_can_submit_for_pending(): void {
		global $wpdb;

		$rereg = (object) array(
			'id'            => 5,
			'title'         => 'Campaign 2026',
			'audience_name' => 'Teachers',
			// The membership it was reached through (#3129).
			'ffc_via_audience' => 5,
			'start_date'    => '2026-01-01',
			'end_date'      => '2026-06-30',
			'auto_approve'  => 0,
		);

		// get_results: get_active_for_user -> campaigns, then every campaign's
		// submission in one read (#3129).
		$submission = (object) array('id' => 20, 'reregistration_id' => 5, 'status' => 'pending', 'user_id' => 1, 'magic_token' => '');
		$this->campaignsWithSubmissions($rereg, array($submission));
		$wpdb->shouldReceive('get_row')->andReturn((object) array('id' => 5, 'name' => 'Teachers', 'parent_id' => 0));

		$result = ReregistrationFrontend::get_user_reregistrations(1);

		$this->assertCount(1, $result);
		$this->assertSame(5, $result[0]['id']);
		$this->assertSame('pending', $result[0]['submission_status']);
		$this->assertTrue($result[0]['can_submit']);
		$this->assertFalse($result[0]['can_download'], 'Only an approved record downloads (#2242).');
		$this->assertArrayNotHasKey('magic_link', $result[0], 'The Record is never offered through a public link.');
	}

	/**
	 * @dataProvider provider_review_reason
	 */
	public function test_the_banner_row_carries_the_reason_and_the_retract_flag(string $status, ?string $notes, string $reason, bool $can_retract): void {
		global $wpdb;
		$rereg = (object) array('id' => 5, 'title' => 'Campaign 2026', 'audience_name' => 'Teachers', 'start_date' => '2026-01-01', 'end_date' => '2026-06-30', 'auto_approve' => 0, 'ffc_via_audience' => 5);
		$this->campaignsWithSubmissions($rereg, array((object) array('id' => 20, 'reregistration_id' => 5, 'status' => $status, 'user_id' => 1, 'notes' => $notes)));
		$wpdb->shouldReceive('get_row')->andReturn((object) array('id' => 5, 'name' => 'Teachers', 'parent_id' => 0));

		$result = ReregistrationFrontend::get_user_reregistrations(1);

		$this->assertSame($reason, $result[0]['review_reason']);
		$this->assertSame($can_retract, $result[0]['can_retract']);
	}

	/**
	 * @return array<string, array{string, ?string, string, bool}>
	 */
	public static function provider_review_reason(): array {
		return array(
			'rejected shows the reason'         => array('rejected', ' Attach the document. ', 'Attach the document.', false),
			'returned draft shows the reason'   => array('in_progress', 'Fix the RF.', 'Fix the RF.', false),
			'approved hides its notes'          => array('approved', 'Auto-approved', '', false),
			'submitted may be retracted'        => array('submitted', null, '', true),
			'a draft without notes shows none'  => array('in_progress', null, '', false),
		);
	}

	// ==================================================================
	// get_recently_expired_approved() — the approved banner after the end (#1887)
	// ==================================================================

	/**
	 * Wire the settings window, the site timezone and the magic-link page,
	 * and capture what the repository query was prepared with.
	 *
	 * @param int $days Banner window in days.
	 * @return \ArrayObject<int, array<int, mixed>> Captured prepare() argument lists.
	 */
	private function wireExpiredApproved(int $days): \ArrayObject {
		Functions\when('get_option')->alias(
			static fn($key, $default = false) => 'ffc_settings' === $key ? array('rereg_approved_banner_days' => $days) : 0
		);
		Functions\when('wp_timezone')->alias(static fn() => new \DateTimeZone('America/Sao_Paulo'));
		Functions\when('home_url')->justReturn('https://example.test/valid/');
		Functions\when('trailingslashit')->alias(static fn($u) => rtrim((string) $u, '/') . '/');

		$prepared = new \ArrayObject();
		global $wpdb;
		$wpdb->shouldReceive('prepare')->andReturnUsing(static function () use ($prepared) {
			$prepared[] = func_get_args();
			return func_get_args()[0];
		});

		return $prepared;
	}

	/**
	 * A campaign the daily run has expired, as the repository returns it.
	 */
	private function expiredCampaign(int $id, string $end_date): object {
		return (object) array(
			'id'           => $id,
			'title'        => 'Expired Campaign ' . $id,
			'start_date'   => '2020-01-01 00:00:00',
			'end_date'     => $end_date,
			'auto_approve' => 0,
			'status'       => 'expired',
			// The membership it was reached through (#3129).
			'ffc_via_audience' => $id,
		);
	}

	public function test_expired_approved_campaign_inside_the_window_is_returned_as_an_approved_banner_row(): void {
		$prepared = $this->wireExpiredApproved(30);
		global $wpdb;

		// Ended three days ago: years of margin either side of a 30-day window.
		$end = gmdate('Y-m-d 17:00:00', time() - (3 * 86400));
		$wpdb->shouldReceive('get_results')->andReturn(array($this->expiredCampaign(7, $end)));
		$wpdb->shouldReceive('get_row')->andReturn(
			(object) array('id' => 70, 'status' => 'approved', 'user_id' => 1, 'magic_token' => 'tok', 'auth_code' => 'ABCD1234EFGH', 'reviewed_at' => (string) (time() - (5 * 86400)))
		);

		$result = ReregistrationFrontend::get_recently_expired_approved(1);

		$this->assertCount(1, $result);
		$this->assertSame(7, $result[0]['id']);
		$this->assertSame('approved', $result[0]['submission_status']);
		$this->assertFalse($result[0]['can_submit'], 'An expired campaign is never offered as submittable.');
		$this->assertTrue($result[0]['can_download'], 'An approved record stays downloadable after the campaign ends.');
		$this->assertArrayNotHasKey('magic_link', $result[0]);

		$query = implode(' ', array_map(static fn($args) => (string) $args[0], $prepared->getArrayCopy()));
		$this->assertStringContainsString("s.status = 'approved'", $query);
		$this->assertStringContainsString("r.status = 'expired'", $query);
		$this->assertStringContainsString('r.end_date >= %s OR s.reviewed_at >= %d', $query, 'A positive window bounds the read by date.');
		$this->assertStringContainsString('LIMIT %d', $query);
	}

	public function test_expired_approved_campaign_outside_the_window_is_not_returned(): void {
		$this->wireExpiredApproved(30);
		global $wpdb;

		$wpdb->shouldReceive('get_results')->andReturn(array($this->expiredCampaign(8, '2020-01-01 17:00:00')));
		$wpdb->shouldReceive('get_row')->andReturn(
			(object) array('id' => 80, 'status' => 'approved', 'user_id' => 1, 'magic_token' => 'tok', 'reviewed_at' => (string) gmmktime(12, 0, 0, 1, 2, 2020))
		);

		$this->assertSame(array(), ReregistrationFrontend::get_recently_expired_approved(1));
	}

	public function test_expired_campaign_whose_submission_is_not_approved_is_not_returned(): void {
		$this->wireExpiredApproved(30);
		global $wpdb;

		$end = gmdate('Y-m-d 17:00:00', time() - (3 * 86400));
		$wpdb->shouldReceive('get_results')->andReturn(array($this->expiredCampaign(9, $end)));
		$wpdb->shouldReceive('get_row')->andReturn(
			(object) array('id' => 90, 'status' => 'submitted', 'user_id' => 1, 'magic_token' => 'tok', 'reviewed_at' => null)
		);

		$this->assertSame(array(), ReregistrationFrontend::get_recently_expired_approved(1));
	}

	public function test_a_zero_window_keeps_an_old_expired_approved_campaign_with_no_date_bound(): void {
		$prepared = $this->wireExpiredApproved(0);
		global $wpdb;

		$wpdb->shouldReceive('get_results')->andReturn(array($this->expiredCampaign(10, '2020-01-01 17:00:00')));
		$wpdb->shouldReceive('get_row')->andReturn(
			(object) array('id' => 100, 'status' => 'approved', 'user_id' => 1, 'magic_token' => 'tok', 'reviewed_at' => (string) gmmktime(12, 0, 0, 1, 2, 2020))
		);

		$result = ReregistrationFrontend::get_recently_expired_approved(1);

		$this->assertCount(1, $result, '0 never hides, an expired campaign included.');
		$query = implode(' ', array_map(static fn($args) => (string) $args[0], $prepared->getArrayCopy()));
		$this->assertStringNotContainsString('r.end_date >=', $query);
		$this->assertStringContainsString('LIMIT %d', $query, 'Without a date bound the read is still capped.');
	}

	// ==================================================================
	// can_submit across EVERY status (#1125)
	// ==================================================================
	//
	// The survey that was missing. Before #1125 the set was
	// pending/in_progress/rejected, and the dashboard rendered a banner only
	// for approved/submitted — so `expired` and `no_submission` fell through
	// both, producing a blank screen. The gap was only visible by listing all
	// seven states at once, which is what this provider does.

	/**
	 * @dataProvider provider_can_submit_by_status
	 * @param string $status     Submission status, or '' for no submission row.
	 * @param bool   $can_submit Whether the user may fill the form.
	 */
	public function test_can_submit_is_defined_for_every_status(string $status, bool $can_submit): void {
		global $wpdb;

		$rereg = (object) array(
			'id'            => 5,
			'title'         => 'Campaign 2026',
			'audience_name' => 'Teachers',
			// The membership it was reached through (#3129).
			'ffc_via_audience' => 5,
			'start_date'    => '2026-01-01',
			'end_date'      => '2026-06-30',
			'auto_approve'  => 0,
		);
		$submission = '' === $status
			? null
			: (object) array('id' => 20, 'reregistration_id' => 5, 'status' => $status, 'user_id' => 1, 'magic_token' => 'tok');
		// The campaigns, then every campaign's submission in one read (#3129).
		$this->campaignsWithSubmissions($rereg, null === $submission ? array() : array($submission));

		/*
		 * The audience must resolve: ReregistrationRepository resolves it
		 * through AudienceReader::get_by_id() and returns early when that is
		 * null, which would read as "no campaign" instead of "no submission".
		 */
		$wpdb->shouldReceive('get_row')->andReturn((object) array('id' => 5, 'name' => 'Teachers', 'parent_id' => 0));

		// submitted/approved build a magic link on the way out; the link is not
		// what this test measures, so the page lookup is stubbed flat.
		Functions\when('get_option')->justReturn(0);
		Functions\when('home_url')->justReturn('https://example.test/valid/');
		Functions\when('trailingslashit')->alias(static fn($u) => rtrim((string) $u, '/') . '/');

		$result = ReregistrationFrontend::get_user_reregistrations(1);

		$expected_status = '' === $status ? 'no_submission' : $status;
		$this->assertSame($expected_status, $result[0]['submission_status']);
		$this->assertSame($can_submit, $result[0]['can_submit'], "can_submit wrong for {$expected_status}");
	}

	/**
	 * The button follows the window as well as the status (#2242): a pending
	 * member of a campaign the site clock has passed is not offered a form
	 * the server would refuse.
	 */
	public function test_can_submit_is_false_outside_the_window(): void {
		global $wpdb;

		Functions\when('current_time')->justReturn('2026-07-01 00:00:01');
		$rereg = (object) array(
			'id'            => 5,
			'title'         => 'Campaign 2026',
			'audience_name' => 'Teachers',
			// The membership it was reached through (#3129).
			'ffc_via_audience' => 5,
			'start_date'    => '2026-01-01',
			'end_date'      => '2026-06-30',
			'auto_approve'  => 0,
		);
		$this->campaignsWithSubmissions($rereg, array((object) array('id' => 20, 'reregistration_id' => 5, 'status' => 'pending', 'user_id' => 1, 'magic_token' => '')));
		$wpdb->shouldReceive('get_row')->andReturn((object) array('id' => 5, 'name' => 'Teachers', 'parent_id' => 0));

		$result = ReregistrationFrontend::get_user_reregistrations(1);

		$this->assertSame('pending', $result[0]['submission_status']);
		$this->assertFalse($result[0]['can_submit']);
	}

	/**
	 * @return array<string, array{string, bool}>
	 */
	public static function provider_can_submit_by_status(): array {
		return array(
			// The state before the user begins. It reaches the dashboard two
			// ways — joined the audience after activation, or an administrator
			// deleted the submission — and both must be able to submit.
			'no submission row' => array('', true),
			'pending'           => array('pending', true),
			'in_progress'       => array('in_progress', true),
			'rejected'          => array('rejected', true),
			// Records of a delivery: not reopened by anything short of the
			// administrator deleting the row.
			'submitted'         => array('submitted', false),
			'approved'          => array('approved', false),
			// Handled at the source — reactivation reopens it to pending — so
			// a user should not sit here. Pinned so that if one ever does, the
			// dashboard's catch-all branch is what they see, not a blank.
			'expired'           => array('expired', false),
		);
	}

	/**
	 * The set is a contract, not an implementation detail: the dashboard and
	 * the REST endpoints all branch on it.
	 */
	public function test_no_submission_is_in_the_submittable_set(): void {
		$this->assertContains(
			ReregistrationFrontend::STATUS_NO_SUBMISSION,
			ReregistrationFrontend::SUBMITTABLE_STATUSES,
			'A user with no row has not left a state — they have not started one.'
		);
	}

	public function test_a_delivered_submission_is_never_submittable(): void {
		foreach (array('submitted', 'approved') as $status) {
			$this->assertNotContains(
				$status,
				ReregistrationFrontend::SUBMITTABLE_STATUSES,
				"Reopening {$status} would discard a delivery."
			);
		}
	}
}
