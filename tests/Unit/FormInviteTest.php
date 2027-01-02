<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use FreeFormCertificate\Frontend\FormInvite;
use FreeFormCertificate\Frontend\Submission\InviteGuard;
use FreeFormCertificate\Frontend\Submission\SubmissionContext;
use FreeFormCertificate\Frontend\Submission\SubmissionRejected;
use FreeFormCertificate\Tests\Support\Identifiers;
use PHPUnit\Framework\TestCase;

/**
 * The certificate form's side of a personal invitation (#1948).
 *
 * @covers \FreeFormCertificate\Frontend\FormInvite
 * @covers \FreeFormCertificate\Frontend\Submission\InviteGuard
 */
class FormInviteTest extends TestCase {

	private const INVITE = array(
		'booking_id' => 5,
		'user_id'    => 7,
		'name'       => 'ana souza',
		'email'      => 'Ana@Example.org',
		'event'      => 'Workshop',
		'completion' => false,
		'cpf_rf'     => '',
	);

	private const COMPLETION = array(
		'booking_id' => 0,
		'user_id'    => 7,
		'name'       => 'ana souza',
		'email'      => 'Ana@Example.org',
		'event'      => 'Workshop',
		'completion' => true,
		'cpf_rf'     => Identifiers::RF_A,
	);

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
	}

	protected function tearDown(): void {
		$_POST = array();
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private static function fields(): array {
		return array(
			array(
				'name' => 'nome_completo',
				'type' => 'text',
			),
			array(
				'name' => 'email',
				'type' => 'email',
			),
			array(
				'name' => 'cpf_rf',
				'type' => 'text',
			),
			array(
				'name' => 'rating',
				'type' => 'select',
			),
		);
	}

	private function context( array $post, array $config = array() ): SubmissionContext {
		$ctx                  = new SubmissionContext();
		$ctx->input           = $post;
		$ctx->form_id         = 40;
		$ctx->form_config     = $config;
		$ctx->fields_config   = self::fields();
		$ctx->submission_data = array(
			'nome_completo' => 'Someone Else',
			'email'         => 'forged@example.org',
			'cpf_rf'        => Identifiers::CPF_A,
			'rating'        => 'Good',
		);
		$ctx->user_email      = 'forged@example.org';
		$ctx->val_cpf         = Identifiers::CPF_A;
		return $ctx;
	}

	public function test_invite_only_reads_its_restriction(): void {
		$this->assertTrue( FormInvite::invite_only( array( 'restrictions' => array( 'invite' => '1' ) ) ) );
		$this->assertFalse( FormInvite::invite_only( array( 'restrictions' => array( 'invite' => '0' ) ) ) );
		$this->assertFalse( FormInvite::invite_only( array() ) );
	}

	public function test_resolve_returns_the_answer_and_refuses_when_nobody_answers(): void {
		Filters\expectApplied( FormInvite::FILTER )->once()->with( null, 40, 'code', '123' )->andReturn( self::INVITE );
		$this->assertSame( self::INVITE, FormInvite::resolve( 40, 'code', '123' ) );

		$unanswered = FormInvite::resolve( 40, 'code' );
		$this->assertInstanceOf( \WP_Error::class, $unanswered, 'With the audience module off, a link is refused.' );
		$this->assertSame( 'invalid', $unanswered->get_error_code() );
	}

	public function test_a_refusal_passes_through(): void {
		Filters\expectApplied( FormInvite::FILTER )->andReturn( new \WP_Error( 'closed', 'Closed.' ) );

		$this->assertSame( 'closed', FormInvite::resolve( 40, 'code' )->get_error_code() );
	}

	public function test_name_and_email_are_filled_and_locked_and_nothing_else(): void {
		$filled = FormInvite::fill_fields( self::fields(), self::INVITE );

		$this->assertSame( 'ana souza', $filled[0]['default_value'] );
		$this->assertTrue( $filled[0]['locked'] );
		$this->assertSame( 'Ana@Example.org', $filled[1]['default_value'] );
		$this->assertTrue( $filled[1]['locked'] );
		$this->assertArrayNotHasKey( 'locked', $filled[2], 'The CPF/RF is typed, never filled in.' );
		$this->assertArrayNotHasKey( 'locked', $filled[3] );
	}

	public function test_the_guard_overwrites_the_posted_identity_with_the_invited_one(): void {
		Functions\when( 'FreeFormCertificate\Core\mb_convert_case' )->alias( 'mb_convert_case' );
		Filters\expectApplied( FormInvite::FILTER )->once()->with( null, 40, 'code', Identifiers::CPF_A )->andReturn( self::INVITE );
		$ctx = $this->context( array( 'ffc_invite' => 'code' ) );

		( new InviteGuard() )->apply( $ctx );

		$this->assertSame( 'ana@example.org', $ctx->user_email );
		$this->assertSame( 'Ana@Example.org', $ctx->submission_data['email'] );
		$this->assertNotSame( 'Someone Else', $ctx->submission_data['nome_completo'] );
		$this->assertSame( 'Good', $ctx->submission_data['rating'], 'The answers are the person\'s own.' );
		$this->assertSame( 5, $ctx->invite['booking_id'] );
	}

	public function test_a_completion_link_draws_the_profile_identifier_masked_and_posts_nothing(): void {
		$filled = FormInvite::fill_fields( self::fields(), self::COMPLETION );

		$this->assertTrue( $filled[2]['profile_held'] );
		$this->assertStringNotContainsString( Identifiers::RF_A, $filled[2]['default_value'], 'never the clear number on a screen' );
		$this->assertSame( FormInvite::masked_identifier( Identifiers::RF_A ), $filled[2]['default_value'] );

		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_html_e' )->alias( static function ( $text ) {
			echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- test stub.
		} );
		$html = ( new \FreeFormCertificate\Frontend\FormFieldRenderer() )->render( $filled[2] + array( 'label' => 'CPF/RF', 'required' => '1' ), 'tel' );
		$this->assertStringNotContainsString( 'name=', $html, 'the request carries no CPF/RF' );
		$this->assertStringContainsString( 'readonly', $html );
		$this->assertStringNotContainsString( 'id="cpf', $html, 'the CPF/RF mask script leaves it alone' );
	}

	public function test_an_invitation_that_is_not_a_completion_carries_no_identifier(): void {
		Filters\expectApplied( FormInvite::FILTER )->once()->andReturn( array( 'cpf_rf' => Identifiers::RF_A ) + self::INVITE );

		$this->assertSame( '', FormInvite::resolve( 40, 'code' )['cpf_rf'] );
	}

	public function test_the_guard_writes_the_profile_identifier_over_a_posted_one(): void {
		Functions\when( 'FreeFormCertificate\Core\mb_convert_case' )->alias( 'mb_convert_case' );
		Filters\expectApplied( FormInvite::FILTER )->once()->andReturn( self::COMPLETION );
		$ctx = $this->context( array( 'ffc_invite' => 'code' ) );

		( new InviteGuard() )->apply( $ctx );

		$this->assertSame( Identifiers::RF_A, $ctx->submission_data['cpf_rf'] );
		$this->assertSame( Identifiers::RF_A, $ctx->val_cpf );
	}

	public function test_only_what_the_profile_answers_is_taken_and_what_it_lacks_stays_open(): void {
		Functions\when( 'sanitize_key' )->alias( static fn( $k ) => strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $k ) ) );
		$fields = array(
			array( 'name' => 'school', 'type' => 'select', 'options' => 'North, South', 'profile_source' => 'field:escola' ),
			array( 'name' => 'unit', 'type' => 'text', 'profile_source' => 'field:unidade' ),
			array( 'name' => 'notes', 'type' => 'text' ),
		);

		$picked = FormInvite::pick_profile_values( $fields, array( 'field:escola' => 'South' ) );

		$this->assertSame( array( 'school' => 'South' ), $picked, 'the unit the profile lacks and the plain field stay for the person' );
		$this->assertSame( array(), FormInvite::profile_values( $fields, self::INVITE ), 'only a completion link takes from the profile' );
	}

	public function test_a_locked_choice_is_disabled_since_readonly_does_nothing_on_it(): void {
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'selected' )->alias( static fn( $a, $b, $echo = true ) => (string) $a === (string) $b ? ' selected' : '' );
		$field = array( 'name' => 'school', 'label' => 'School', 'type' => 'select', 'options' => 'North, South', 'default_value' => 'South', 'locked' => true );

		$html = ( new \FreeFormCertificate\Frontend\FormFieldRenderer() )->render( $field, 'select' );

		$this->assertMatchesRegularExpression( '/<select[^>]* disabled>/', $html );
		unset( $field['locked'] );
		$this->assertDoesNotMatchRegularExpression( '/<select[^>]* disabled>/', ( new \FreeFormCertificate\Frontend\FormFieldRenderer() )->render( $field, 'select' ) );
	}

	public function test_the_guard_refuses_a_refused_invitation(): void {
		Filters\expectApplied( FormInvite::FILTER )->andReturn( new \WP_Error( 'identity_taken', 'Not yours.' ) );

		$this->expectException( SubmissionRejected::class );
		( new InviteGuard() )->apply( $this->context( array( 'ffc_invite' => 'code' ) ) );
	}

	public function test_without_a_code_the_form_is_open_unless_it_admits_invitations_only(): void {
		$open = $this->context( array() );
		( new InviteGuard() )->apply( $open );
		$this->assertNull( $open->invite );
		$this->assertSame( 'forged@example.org', $open->user_email, 'An open form keeps what was typed.' );

		try {
			( new InviteGuard() )->apply( $this->context( array(), array( 'restrictions' => array( 'invite' => '1' ) ) ) );
			$this->fail( 'An invite-only form refuses a submission without a code.' );
		} catch ( SubmissionRejected $rejected ) {
			$this->assertStringContainsString( 'invitation only', $rejected->get_payload()['message'] );
		}
	}

	public function test_a_bound_form_requires_an_invitation_whatever_its_restriction_says(): void {
		Filters\expectApplied( FormInvite::REQUIRED_FILTER )->once()->with( false, 40 )->andReturn( true );

		try {
			( new InviteGuard() )->apply( $this->context( array() ) );
			$this->fail( 'A form a module binds to invitations refuses a submission without a code.' );
		} catch ( SubmissionRejected $rejected ) {
			$this->assertStringContainsString( 'invitation only', $rejected->get_payload()['message'] );
		}
	}

	public function test_a_sign_up_pass_admits_a_person_to_a_form_that_takes_invitations_only(): void {
		// An event's sign-up form is its post-event form (#3382).
		Functions\when( 'wp_salt' )->justReturn( \FreeFormCertificate\Tests\Support\FakeCredentials::WP_SALT );
		$pass = \FreeFormCertificate\Core\TerminalJoinPass::issue( 0, 'audience_booking', 30, 40, time() );
		$ctx  = $this->context( array( 'ffc_join_pass' => $pass ), array( 'restrictions' => array( 'invite' => '1' ) ) );
		( new InviteGuard() )->apply( $ctx );
		$this->assertNull( $ctx->invite, 'the pass is read by the terminal guard, not as an invitation' );

		try {
			( new InviteGuard() )->apply( $this->context( array( 'ffc_join_pass' => 'fake-expired-pass' ), array( 'restrictions' => array( 'invite' => '1' ) ) ) );
			$this->fail( 'An expired pass admits no one.' );
		} catch ( SubmissionRejected $rejected ) {
			$this->assertStringContainsString( 'invitation only', $rejected->get_payload()['message'] );
		}
	}

	public function test_requires_invite_reads_the_restriction_before_asking_the_filter(): void {
		Filters\expectApplied( FormInvite::REQUIRED_FILTER )->never();
		$this->assertTrue( FormInvite::requires_invite( 40, array( 'restrictions' => array( 'invite' => '1' ) ) ) );
	}

	public function test_requires_invite_accepts_only_a_true_answer(): void {
		Filters\expectApplied( FormInvite::REQUIRED_FILTER )->once()->andReturn( '1' );
		$this->assertFalse( FormInvite::requires_invite( 40, array() ), 'A truthy value that is not true is not an answer.' );
	}
}
