<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use FreeFormCertificate\Core\TerminalJoinPass;
use FreeFormCertificate\Frontend\CertificateFormTarget;
use FreeFormCertificate\Frontend\Submission\SubmissionContext;
use FreeFormCertificate\Frontend\Submission\SubmissionRejected;
use FreeFormCertificate\Frontend\Submission\SuccessResponder;
use FreeFormCertificate\Frontend\Submission\TerminalJoinAccount;
use FreeFormCertificate\Frontend\Submission\TerminalJoinGuard;
use FreeFormCertificate\Tests\Support\ActivityLogBuffer;
use FreeFormCertificate\Tests\Support\CallLog;
use FreeFormCertificate\Tests\Support\FakeCredentials;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * A submission from a phone a terminal's sign-up code sent (#2968): the
 * pass and the password the guard reads, what the account stage does to a
 * new and to an existing account, and the notice that replaces the form.
 *
 * @covers \FreeFormCertificate\Frontend\Submission\TerminalJoinGuard
 * @covers \FreeFormCertificate\Frontend\Submission\TerminalJoinAccount
 * @covers \FreeFormCertificate\Frontend\Submission\SuccessResponder::join_response
 * @covers \FreeFormCertificate\Frontend\Submission\SuccessResponder::join_checkin_response
 */
class TerminalJoinSubmissionTest extends TestCase {

	use MockeryPHPUnitIntegration;

	private const NOW = 1800000000;

	private const FORM = 40;

	private const PASSWORD = 'fake-chosen-password';

	/** @var array<string, mixed> */
	private array $terminal = array(
		'enabled' => '1',
		'join'    => '1',
		'only'    => '',
	);

	/** @var array<string, mixed> */
	private array $transients = array();

	private bool $logged_in = false;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => trim( (string) $v ) );
		Functions\when( 'wp_salt' )->justReturn( FakeCredentials::WP_SALT );
		Functions\when( 'get_post_meta' )->alias(
			fn( $id, $key = '' ) => '_ffc_form_config' === $key ? array( CertificateFormTarget::CONFIG_KEY => $this->terminal ) : ''
		);
		Functions\when( 'is_user_logged_in' )->alias( fn() => $this->logged_in );
		Functions\when( 'get_transient' )->alias( fn( $key ) => $this->transients[ $key ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( $key, $value ) {
				$this->transients[ $key ] = $value;
				return true;
			}
		);
	}

	protected function tearDown(): void {
		if ( $this->had_wpdb ) {
			$GLOBALS['wpdb'] = $this->wpdb_backup;
		} else {
			unset( $GLOBALS['wpdb'] );
		}
		Monkey\tearDown();
		parent::tearDown();
	}

	/** @var mixed */
	private $wpdb_backup;

	private bool $had_wpdb = false;

	/**
	 * A terminal-readings table and an activity log that record what the
	 * account stage writes (#2968).
	 *
	 * @return object The table double; its `rows` are the readings written.
	 */
	private function readings(): object {
		ActivityLogBuffer::stub_functions();
		ActivityLogBuffer::reset();
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) => 'ffc_settings' === $key ? ActivityLogBuffer::ENABLED_SETTINGS : $default );
		$db             = new class() {
			public string $prefix = 'wp_';
			/** @var list<array<string, mixed>> */
			public array $rows = array();
			public function prepare( $query, ...$args ) {
				return $query;
			}
			public function get_row( $query = null, $output = OBJECT, $y = 0 ) {
				return null;
			}
			public function insert( $table, $data, $format = null ) {
				$this->rows[] = array( 'table' => $table ) + $data;
				return 1;
			}
		};
		$this->had_wpdb    = array_key_exists( 'wpdb', $GLOBALS );
		$this->wpdb_backup = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']   = $db;
		return $db;
	}

	/**
	 * @param array<string, mixed> $input Posted fields.
	 */
	private function ctx( array $input ): SubmissionContext {
		$ctx          = new SubmissionContext();
		$ctx->input   = $input;
		$ctx->form_id = self::FORM;
		return $ctx;
	}

	private function pass( int $form = self::FORM ): string {
		return TerminalJoinPass::issue( 3, CertificateFormTarget::TYPE, $form, $form, self::NOW );
	}

	private function refusal( SubmissionContext $ctx ): string {
		try {
			( new TerminalJoinGuard() )->apply( $ctx, self::NOW );
		} catch ( SubmissionRejected $rejected ) {
			return (string) $rejected->get_payload()['message'];
		}
		return '';
	}

	public function test_a_pass_with_a_matching_password_is_a_sign_up(): void {
		$ctx = $this->ctx(
			array(
				TerminalJoinPass::QUERY_VAR => $this->pass(),
				'ffc_join_password'         => self::PASSWORD,
				'ffc_join_password_confirm' => self::PASSWORD,
			)
		);

		$this->assertSame( '', $this->refusal( $ctx ) );
		$this->assertSame( 3, $ctx->join_terminal );
		$this->assertSame( self::PASSWORD, $ctx->join_password, 'kept as typed, not sanitised' );
	}

	public function test_the_password_must_be_long_enough_and_repeated(): void {
		$short = $this->ctx(
			array(
				TerminalJoinPass::QUERY_VAR => $this->pass(),
				'ffc_join_password'         => 'fake-7',
				'ffc_join_password_confirm' => 'fake-7',
			)
		);
		$this->assertStringContainsString( 'at least 8 characters', $this->refusal( $short ) );

		$other = $this->ctx(
			array(
				TerminalJoinPass::QUERY_VAR => $this->pass(),
				'ffc_join_password'         => self::PASSWORD,
				'ffc_join_password_confirm' => self::PASSWORD . 'x',
			)
		);
		$this->assertSame( 'The two passwords are not the same.', $this->refusal( $other ) );
		$this->assertSame( '', $other->join_password );
	}

	public function test_a_signed_in_person_signs_up_with_no_password(): void {
		$this->logged_in = true;
		$ctx             = $this->ctx( array( TerminalJoinPass::QUERY_VAR => $this->pass() ) );

		$this->assertSame( '', $this->refusal( $ctx ) );
		$this->assertSame( 3, $ctx->join_terminal );
		$this->assertSame( '', $ctx->join_password, 'the account already exists' );
	}

	public function test_an_expired_or_foreign_pass_is_refused(): void {
		ActivityLogBuffer::stub_functions();
		ActivityLogBuffer::reset();
		Functions\when( 'get_option' )->alias( static fn( $key, $default = false ) => 'ffc_settings' === $key ? ActivityLogBuffer::ENABLED_SETTINGS : $default );

		$this->assertStringContainsString( 'sign-up link expired', $this->refusal( $this->ctx( array( TerminalJoinPass::QUERY_VAR => $this->pass( self::FORM + 1 ) ) ) ) );

		$this->terminal['join'] = '';
		$this->assertStringContainsString( 'sign-up link expired', $this->refusal( $this->ctx( array( TerminalJoinPass::QUERY_VAR => $this->pass() ) ) ), 'the form stopped taking sign-up' );

		$refused = array_values( array_filter( ActivityLogBuffer::contexts(), static fn( array $row ) => 'terminal_join_refused' === $row['action'] ) );
		$this->assertSame(
			array(
				'reason'  => 'pass_expired',
				'form_id' => self::FORM,
			),
			$refused[0]['context'] ?? null,
			'the refusal is logged once; the second folds into the window'
		);
		$this->assertCount( 1, $refused );
	}

	public function test_a_form_that_opens_only_from_the_terminal_needs_a_pass_or_an_invitation(): void {
		$this->assertSame( '', $this->refusal( $this->ctx( array() ) ), 'an ordinary form takes anyone' );

		$this->terminal['only'] = '1';
		$this->assertStringContainsString( 'filled in at the event', $this->refusal( $this->ctx( array() ) ) );

		$invited         = $this->ctx( array() );
		$invited->invite = array(
			'booking_id' => 0,
			'user_id'    => 7,
			'name'       => 'Maria',
			'email'      => 'maria@example.test',
			'event'      => '',
			'completion' => true,
		);
		$this->assertSame( '', $this->refusal( $invited ), 'a terminal completion link opens it' );

		$this->terminal['enabled'] = '';
		$this->assertSame( '', $this->refusal( $this->ctx( array() ) ), 'a form the terminal does not serve stays open' );
	}

	public function test_a_new_account_is_signed_in_and_an_existing_one_gets_one_reset_a_day(): void {
		$signed_in = CallLog::record( 'wp_set_auth_cookie', null );
		Functions\when( 'wp_set_current_user' )->justReturn( null );
		$user             = new \WP_User( 9 );
		$user->user_login = 'maria';
		Functions\when( 'get_userdata' )->justReturn( $user );
		$resets = CallLog::record( 'retrieve_password', true );

		$ctx               = new SubmissionContext();
		$ctx->join_account = array(
			'user_id' => 9,
			'created' => true,
		);
		( new TerminalJoinAccount() )->apply( $ctx );
		$this->assertSame( 1, $signed_in->count() );
		$this->assertSame( 0, $resets->count(), 'a new account needs no reset' );

		$ctx->join_account['created'] = false;
		( new TerminalJoinAccount() )->apply( $ctx );
		( new TerminalJoinAccount() )->apply( $ctx );
		$this->assertSame( 1, $signed_in->count(), 'an existing account is never signed in' );
		$this->assertSame( 1, $resets->count(), 'once a day' );
		$this->assertSame( array( array( 'maria' ) ), $resets->calls() );

		$ctx->join_account = null;
		( new TerminalJoinAccount() )->apply( $ctx );
		$this->assertSame( 1, $resets->count() );
	}

	public function test_the_result_leads_to_the_app_and_masks_the_address(): void {
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( 'is_email' )->justReturn( true );

		$new = SuccessResponder::join_response( true, 'maria@example.test', 'https://example.com/app/s/certificates/' );
		$this->assertNull( $new['pdf_data'] );
		$this->assertTrue( $new['notice'] );
		$this->assertStringContainsString( 'Your account was created', $new['html'] );
		$this->assertStringContainsString( 'href="https://example.com/app/s/certificates/"', $new['html'] );

		$old = SuccessResponder::join_response( false, 'maria@example.test', 'https://example.com/app/s/certificates/' );
		$this->assertStringContainsString( 'You already have an account', $old['html'] );
		$this->assertStringContainsString( 'm***@example.test', $old['html'] );
		$this->assertStringNotContainsString( 'maria@example.test', $old['html'], 'the address is never shown in clear' );
	}

	// A booking's sign-up names the booking and the form (#2968): the pass
	// opens the form even with the form's own switch off, and once the
	// certificate is issued the stage links it to the booking and tells the
	// Audience module, which records the presence.
	public function test_a_bookings_sign_up_links_the_certificate_and_tells_the_booking(): void {
		$this->terminal['join'] = '';
		$ctx                    = $this->ctx(
			array(
				TerminalJoinPass::QUERY_VAR => TerminalJoinPass::issue( 3, 'audience_booking', 77, self::FORM, self::NOW ),
				'ffc_join_password'         => self::PASSWORD,
				'ffc_join_password_confirm' => self::PASSWORD,
			)
		);
		$this->assertSame( '', $this->refusal( $ctx ) );
		$this->assertSame(
			array(
				'target_type' => 'audience_booking',
				'target_id'   => 77,
			),
			$ctx->join_target
		);

		Functions\when( 'wp_set_current_user' )->justReturn( null );
		Functions\when( 'wp_set_auth_cookie' )->justReturn( null );
		$ctx->submission_id = 9;
		$ctx->join_account  = array(
			'user_id' => 42,
			'created' => true,
		);
		$repository = Mockery::mock( \FreeFormCertificate\Repositories\SubmissionRepository::class );
		$repository->shouldReceive( 'update' )->once()->with( 9, array( 'audience_booking_id' => 77 ) )->andReturn( true );
		Actions\expectDone( TerminalJoinAccount::SUBMITTED_ACTION )->once()->with( 'audience_booking', 77, 42, 3, 9 );
		$db = $this->readings();

		( new TerminalJoinAccount( $repository ) )->apply( $ctx );

		// The reading row is what marks the certificate "Terminal" (#2968).
		$this->assertCount( 1, $db->rows );
		$this->assertSame( 'wp_ffc_certificate_terminal_readings', $db->rows[0]['table'] );
		$this->assertSame( self::FORM, $db->rows[0]['form_id'] );
		$this->assertSame( 42, $db->rows[0]['user_id'] );
		$this->assertSame( 3, $db->rows[0]['terminal_id'] );
		$this->assertSame( 'issued', $db->rows[0]['result'] );
		$this->assertSame( TerminalJoinAccount::JOIN_REASON, $db->rows[0]['reason'] );
		$this->assertSame( 9, $db->rows[0]['submission_id'] );

		$logged = array_values( array_filter( ActivityLogBuffer::contexts(), static fn( array $row ) => 'terminal_join_signup' === $row['action'] ) );
		$this->assertCount( 1, $logged );
		$this->assertSame(
			array(
				'form_id'     => self::FORM,
				'terminal_id' => 3,
				'target'      => 'audience_booking:77',
				'new_account' => true,
			),
			$logged[0]['context']
		);
	}

	// A booking's projected code (#3358) hands out a pass with no terminal:
	// the certificate still names the booking and the booking is told, but
	// no terminal reading marks it "Terminal".
	public function test_a_projected_code_s_sign_up_links_the_booking_with_no_terminal_reading(): void {
		$this->terminal['join'] = '';
		$ctx                    = $this->ctx(
			array(
				TerminalJoinPass::QUERY_VAR => TerminalJoinPass::issue( 0, 'audience_booking', 77, self::FORM, self::NOW ),
				'ffc_join_password'         => self::PASSWORD,
				'ffc_join_password_confirm' => self::PASSWORD,
			)
		);
		$this->assertSame( '', $this->refusal( $ctx ) );
		$this->assertSame( 0, $ctx->join_terminal );
		$this->assertSame( array( 'target_type' => 'audience_booking', 'target_id' => 77 ), $ctx->join_target );

		Functions\when( 'wp_set_current_user' )->justReturn( null );
		Functions\when( 'wp_set_auth_cookie' )->justReturn( null );
		$ctx->submission_id = 9;
		$ctx->join_account  = array(
			'user_id' => 42,
			'created' => true,
		);
		$repository = Mockery::mock( \FreeFormCertificate\Repositories\SubmissionRepository::class );
		$repository->shouldReceive( 'update' )->once()->with( 9, array( 'audience_booking_id' => 77 ) )->andReturn( true );
		Actions\expectDone( TerminalJoinAccount::SUBMITTED_ACTION )->once()->with( 'audience_booking', 77, 42, 0, 9 );
		$db = $this->readings();

		( new TerminalJoinAccount( $repository ) )->apply( $ctx );

		$this->assertSame( array(), $db->rows, 'no terminal read it' );
	}

	public function test_a_form_s_own_pass_needs_a_terminal(): void {
		$pass = TerminalJoinPass::issue( 0, CertificateFormTarget::TYPE, self::FORM, self::FORM, self::NOW );
		$this->assertNull( CertificateFormTarget::join_pass( self::FORM, $pass, self::NOW ), 'no projected code issues a form\'s own pass (#3358)' );
		$this->assertNotNull( CertificateFormTarget::join_pass( self::FORM, $this->pass(), self::NOW ) );
	}

	public function test_a_signed_in_person_with_a_projected_code_s_pass_signs_up_as_themselves(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 42 );
		$this->terminal['join'] = '';
		$ctx                    = $this->ctx( array( TerminalJoinPass::QUERY_VAR => TerminalJoinPass::issue( 0, 'audience_booking', 77, self::FORM, self::NOW ) ) );
		$this->assertSame( '', $this->refusal( $ctx ) );

		Actions\expectDone( TerminalJoinAccount::SUBMITTED_ACTION )->once()->with( 'audience_booking', 77, 42, 0, 0 );
		$this->readings();
		$ctx->join_checkin = true;
		( new TerminalJoinAccount() )->apply( $ctx );
	}

	// A sign-up for a target that requires a check-out (#2974) saved no
	// certificate: the stage writes no reading of its own and links
	// nothing, tells the target with no submission, and logs a check-in.
	public function test_a_sign_up_taken_as_a_check_in_tells_the_target_with_no_certificate(): void {
		Functions\when( 'wp_set_current_user' )->justReturn( null );
		$signed_in  = CallLog::record( 'wp_set_auth_cookie', null );
		$repository = Mockery::mock( \FreeFormCertificate\Repositories\SubmissionRepository::class );
		$repository->shouldNotReceive( 'update' );

		$ctx                = new SubmissionContext();
		$ctx->form_id       = self::FORM;
		$ctx->join_terminal = 3;
		$ctx->join_target   = array(
			'target_type' => 'audience_booking',
			'target_id'   => 77,
		);
		$ctx->join_checkin  = true;
		$ctx->join_user_id  = 42;
		$ctx->join_account  = array(
			'user_id' => 42,
			'created' => true,
		);
		Actions\expectDone( TerminalJoinAccount::SUBMITTED_ACTION )->once()->with( 'audience_booking', 77, 42, 3, 0 );
		$db = $this->readings();

		( new TerminalJoinAccount( $repository ) )->apply( $ctx );

		$this->assertSame( 1, $signed_in->count(), 'the new account is still signed in' );
		$this->assertSame( array(), $db->rows, 'no reading is written as issued' );
		$logged = array_values( array_filter( ActivityLogBuffer::contexts(), static fn( array $row ) => 'terminal_join_signup' === $row['action'] ) );
		$this->assertCount( 1, $logged );
		$this->assertTrue( $logged[0]['context']['checkin'] );
	}

	public function test_a_check_in_result_says_the_check_out_is_still_owed(): void {
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( 'is_email' )->justReturn( true );

		$form = SuccessResponder::join_checkin_response( true, '', true, 'https://example.com/app/s/certificates/' );
		$this->assertNull( $form['pdf_data'], 'no certificate before the check-out' );
		$this->assertTrue( $form['notice'] );
		$this->assertSame( 'Check-in recorded', $form['message'] );
		$this->assertStringContainsString( 'The certificate is issued at the check-out', $form['html'] );
		$this->assertStringContainsString( 'Your account was created', $form['html'] );
		$this->assertStringContainsString( 'href="https://example.com/app/s/certificates/"', $form['html'] );

		$booking = SuccessResponder::join_checkin_response( false, 'maria@example.test', false, 'https://example.com/app/s/certificates/' );
		$this->assertStringContainsString( 'Your attendance counts once you check out', $booking['html'] );
		$this->assertStringContainsString( 'm***@example.test', $booking['html'] );
		$this->assertStringNotContainsString( 'maria@example.test', $booking['html'] );

		// A sign-up whose day does not yet meet the booking's rule (#3231)
		// speaks of the attendance owed, never of a check-out.
		$rule = SuccessResponder::join_checkin_response( true, '', false, 'https://example.com/app/s/certificates/', true );
		$this->assertNull( $rule['pdf_data'] );
		$this->assertSame( 'Attendance recorded', $rule['message'] );
		$this->assertStringContainsString( 'once your attendance meets what the event asks', $rule['html'] );
		$this->assertStringNotContainsString( 'check out', $rule['html'] );
	}

	public function test_a_reprint_or_a_form_sign_up_links_no_booking(): void {
		Functions\when( 'wp_set_current_user' )->justReturn( null );
		Functions\when( 'wp_set_auth_cookie' )->justReturn( null );
		$repository = Mockery::mock( \FreeFormCertificate\Repositories\SubmissionRepository::class );
		$repository->shouldNotReceive( 'update' );

		$ctx                = new SubmissionContext();
		$ctx->form_id       = self::FORM;
		$ctx->join_terminal = 3;
		$ctx->join_target   = array(
			'target_type' => CertificateFormTarget::TYPE,
			'target_id'   => self::FORM,
		);
		$ctx->submission_id = 9;
		$ctx->join_account  = array(
			'user_id' => 42,
			'created' => true,
		);
		Actions\expectDone( TerminalJoinAccount::SUBMITTED_ACTION )->once()->with( CertificateFormTarget::TYPE, self::FORM, 42, 3, 9 );
		$db = $this->readings();
		( new TerminalJoinAccount( $repository ) )->apply( $ctx );
		$this->assertCount( 1, $db->rows );

		$ctx->join_target = array(
			'target_type' => 'audience_booking',
			'target_id'   => 77,
		);
		$ctx->is_reprint  = true;
		( new TerminalJoinAccount( $repository ) )->apply( $ctx );
		$this->assertCount( 1, $db->rows, 'a reprint writes no reading' );
	}
}
