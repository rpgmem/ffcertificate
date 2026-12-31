<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Core\Encryption;
use FreeFormCertificate\Frontend\FormPrefill;
use FreeFormCertificate\Frontend\Submission\SignedInIdentity;
use FreeFormCertificate\Frontend\Submission\SubmissionContext;
use FreeFormCertificate\Tests\Support\FakeCredentials;
use FreeFormCertificate\Tests\Support\Identifiers;
use PHPUnit\Framework\TestCase;

/**
 * A signed-in person's certificate form starts from their account (#3212),
 * and the submission takes the CPF/RF from it.
 *
 * @covers \FreeFormCertificate\Frontend\FormPrefill
 * @covers \FreeFormCertificate\Frontend\Submission\SignedInIdentity
 */
class FormPrefillTest extends TestCase {

	private const USER = 77;

	/** @var array<string, string> */
	private array $user_meta = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'wp_salt' )->justReturn( FakeCredentials::WP_SALT );
		Functions\when( 'get_userdata' )->alias(
			static function ( $id ) {
				$user               = new \WP_User( (int) $id );
				$user->display_name = 'Maria da Silva';
				$user->user_email   = 'Maria@Example.test';
				return $user;
			}
		);
		Functions\when( 'get_user_meta' )->alias( fn( $id, $key = '', $single = false ) => $this->user_meta[ $key ] ?? '' );
		$this->user_meta = array( 'ffc_user_cpf' => (string) Encryption::encrypt( Identifiers::CPF_A ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private static function fields(): array {
		return array(
			array( 'name' => 'nome_completo', 'type' => 'text', 'default_value' => '' ),
			array( 'name' => 'email', 'type' => 'email' ),
			array( 'name' => 'cpf_rf', 'type' => 'text' ),
			array( 'name' => 'school', 'type' => 'text', 'default_value' => 'Typed by the admin' ),
		);
	}

	public function test_the_form_starts_from_the_account_with_only_the_identifier_held(): void {
		$filled = FormPrefill::fill_fields( self::fields(), self::USER );

		$this->assertSame( 'Maria da Silva', $filled[0]['default_value'] );
		$this->assertArrayNotHasKey( 'locked', $filled[0], 'the name stays editable' );
		$this->assertSame( 'maria@example.test', $filled[1]['default_value'] );
		$this->assertArrayNotHasKey( 'locked', $filled[1], 'the e-mail stays editable' );
		$this->assertTrue( $filled[2]['profile_held'], 'the CPF/RF is drawn held, posted by nobody' );
		$this->assertStringNotContainsString( Identifiers::CPF_A, (string) $filled[2]['default_value'], 'and masked: a form is a screen others may see' );
		$this->assertSame( 'Typed by the admin', $filled[3]['default_value'], 'a field the profile does not answer keeps its default' );
	}

	public function test_an_account_without_an_identifier_leaves_the_field_open(): void {
		$this->user_meta = array();
		$had_wpdb        = array_key_exists( 'wpdb', $GLOBALS );
		$backup          = $GLOBALS['wpdb'] ?? null;
		$wpdb            = \Mockery::mock( 'wpdb' );
		$wpdb->prefix    = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturn( 'SQL' );
		$wpdb->shouldReceive( 'get_row' )->andReturn( null );
		$GLOBALS['wpdb'] = $wpdb;

		try {
			$filled = FormPrefill::fill_fields( self::fields(), self::USER );

			$this->assertArrayNotHasKey( 'profile_held', $filled[2] );
			$this->assertArrayNotHasKey( 'default_value', $filled[2] );
			$this->assertSame( '', FormPrefill::identifier( self::USER ) );
		} finally {
			if ( $had_wpdb ) {
				$GLOBALS['wpdb'] = $backup;
			} else {
				unset( $GLOBALS['wpdb'] );
			}
		}
	}

	public function test_no_account_fills_nothing(): void {
		$this->assertSame( self::fields(), FormPrefill::fill_fields( self::fields(), 0 ) );
		$this->assertSame( '', FormPrefill::identifier( 0 ) );
	}

	private function context( array $data ): SubmissionContext {
		$ctx                  = new SubmissionContext();
		$ctx->fields_config   = self::fields();
		$ctx->submission_data = $data;
		$ctx->val_cpf         = (string) ( $data['cpf_rf'] ?? '' );
		return $ctx;
	}

	public function test_a_signed_in_submission_takes_the_accounts_identifier(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( self::USER );
		$ctx = $this->context( array( 'cpf_rf' => Identifiers::CPF_B ) );

		( new SignedInIdentity() )->apply( $ctx );

		$this->assertSame( self::USER, $ctx->account_user_id );
		$this->assertSame( Identifiers::CPF_A, $ctx->submission_data['cpf_rf'], 'a CPF/RF the request carries is replaced' );
		$this->assertSame( Identifiers::CPF_A, $ctx->val_cpf );
	}

	public function test_an_invitation_a_terminal_pass_or_a_visitor_keep_their_own_identity(): void {
		Functions\when( 'get_current_user_id' )->justReturn( self::USER );
		Functions\when( 'is_user_logged_in' )->justReturn( true );

		$invited         = $this->context( array( 'cpf_rf' => Identifiers::CPF_B ) );
		$invited->invite = array( 'user_id' => 5 );
		( new SignedInIdentity() )->apply( $invited );

		$joined                = $this->context( array( 'cpf_rf' => Identifiers::CPF_B ) );
		$joined->join_terminal = 3;
		$joined->join_target   = array( 'target_type' => 'certificate_form', 'target_id' => 5 );
		( new SignedInIdentity() )->apply( $joined );

		// A booking's projected code (#3358) hands out a pass with no terminal.
		$projected              = $this->context( array( 'cpf_rf' => Identifiers::CPF_B ) );
		$projected->join_target = array( 'target_type' => 'audience_booking', 'target_id' => 30 );
		( new SignedInIdentity() )->apply( $projected );

		Functions\when( 'is_user_logged_in' )->justReturn( false );
		$visitor = $this->context( array( 'cpf_rf' => Identifiers::CPF_B ) );
		( new SignedInIdentity() )->apply( $visitor );

		foreach ( array( $invited, $joined, $projected, $visitor ) as $ctx ) {
			$this->assertSame( 0, $ctx->account_user_id );
			$this->assertSame( Identifiers::CPF_B, $ctx->submission_data['cpf_rf'] );
		}
	}

	public function test_a_form_without_an_identifier_field_only_names_the_account(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( self::USER );
		$ctx                = new SubmissionContext();
		$ctx->fields_config = array( array( 'name' => 'email', 'type' => 'email' ) );

		( new SignedInIdentity() )->apply( $ctx );

		$this->assertSame( self::USER, $ctx->account_user_id );
		$this->assertArrayNotHasKey( 'cpf_rf', $ctx->submission_data );
	}
}
