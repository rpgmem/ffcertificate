<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use FreeFormCertificate\Frontend\FormAudience;
use FreeFormCertificate\Frontend\Submission\FormMembersGuard;
use FreeFormCertificate\Frontend\Submission\SubmissionContext;
use FreeFormCertificate\Frontend\Submission\SubmissionRejected;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * A certificate form restricted to the members of chosen audiences (#3210):
 * how the form reads its restriction, how it asks the audience module, and
 * the submission stage that refuses everyone else.
 *
 * The audience module is reached only through the member filter, which
 * Brain Monkey answers here.
 *
 * @covers \FreeFormCertificate\Frontend\FormAudience
 * @covers \FreeFormCertificate\Frontend\Submission\FormMembersGuard
 */
class FormMembersTest extends TestCase {

	use MockeryPHPUnitIntegration;

	private const USER = 15;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * A members-only configuration.
	 *
	 * @param mixed $ids The stored audience list.
	 * @return array<string, mixed>
	 */
	private function restricted( $ids = array( 3, 9 ) ): array {
		return array(
			'restrictions'               => array( FormAudience::RESTRICTION => '1' ),
			FormAudience::RESTRICTED_KEY => $ids,
		);
	}

	private function context( array $config, ?array $invite = null ): SubmissionContext {
		$ctx              = new SubmissionContext();
		$ctx->form_id     = 40;
		$ctx->form_config = $config;
		$ctx->invite      = $invite;
		return $ctx;
	}

	/**
	 * Record each question the member filter is asked, answering $answer.
	 *
	 * @param mixed $answer What the audience module answers.
	 * @return \ArrayObject<int, array{0: int, 1: list<int>}>
	 */
	private function member_filter( $answer ): \ArrayObject {
		$asked = new \ArrayObject();
		Filters\expectApplied( FormAudience::MEMBER_FILTER )->andReturnUsing(
			static function ( $is_member, $user_id, $ids ) use ( $answer, $asked ) {
				$asked[] = array( $user_id, $ids );
				return $answer;
			}
		);
		return $asked;
	}

	public function test_members_only_reads_the_restriction_flag(): void {
		$this->assertTrue( FormAudience::members_only( $this->restricted() ) );
		$this->assertFalse( FormAudience::members_only( array() ) );
		$this->assertFalse( FormAudience::members_only( array( 'restrictions' => array( 'audience' => '0' ) ) ) );
		$this->assertFalse( FormAudience::members_only( array( 'restrictions' => 'audience' ) ) );
	}

	public function test_restricted_ids_keep_positive_numbers_once_each(): void {
		$this->assertSame( array( 3, 9, 12 ), FormAudience::restricted_ids( $this->restricted( array( '3', 9, 0, -1, 'x', 3, '12' ) ) ) );
		$this->assertSame( array(), FormAudience::restricted_ids( $this->restricted( '3' ) ) );
		$this->assertSame( array(), FormAudience::restricted_ids( array() ) );
	}

	public function test_an_unrestricted_form_admits_everyone_without_asking(): void {
		Filters\expectApplied( FormAudience::MEMBER_FILTER )->never();

		$this->assertTrue( FormAudience::admits( 0, array() ) );
		$this->assertTrue( FormAudience::admits( self::USER, array( FormAudience::RESTRICTED_KEY => array( 3 ) ) ) );
	}

	public function test_a_visitor_with_no_account_is_never_admitted(): void {
		Filters\expectApplied( FormAudience::MEMBER_FILTER )->never();

		$this->assertFalse( FormAudience::admits( 0, $this->restricted() ) );
	}

	public function test_a_restriction_that_names_no_audience_admits_nobody(): void {
		Filters\expectApplied( FormAudience::MEMBER_FILTER )->never();

		$this->assertFalse( FormAudience::admits( self::USER, $this->restricted( array() ) ) );
	}

	public function test_a_member_is_admitted_on_the_audience_module_answer(): void {
		$asked = $this->member_filter( true );

		$this->assertTrue( FormAudience::admits( self::USER, $this->restricted() ) );
		$this->assertSame( array( array( self::USER, array( 3, 9 ) ) ), $asked->getArrayCopy() );
	}

	public function test_the_form_fails_closed_without_a_true_answer(): void {
		$this->member_filter( false );
		$this->assertFalse( FormAudience::admits( self::USER, $this->restricted() ), 'A no is a no.' );
	}

	public function test_a_truthy_answer_that_is_not_true_does_not_admit(): void {
		$this->member_filter( 1 );
		$this->assertFalse( FormAudience::admits( self::USER, $this->restricted() ), 'Only true admits, so a stray listener cannot open the form.' );
	}

	public function test_the_refusal_never_names_an_audience(): void {
		$this->assertSame( 'This form is not available to your account.', FormAudience::refusal() );
	}

	public function test_the_guard_lets_an_unrestricted_form_through(): void {
		Functions\expect( 'get_current_user_id' )->never();

		( new FormMembersGuard() )->apply( $this->context( array() ) );
		$this->addToAssertionCount( 1 );
	}

	public function test_the_guard_admits_a_signed_in_member(): void {
		Functions\when( 'get_current_user_id' )->justReturn( self::USER );
		$asked = $this->member_filter( true );

		( new FormMembersGuard() )->apply( $this->context( $this->restricted() ) );

		$this->assertSame( self::USER, $asked[0][0] );
	}

	public function test_the_guard_asks_a_visitor_to_sign_in(): void {
		Functions\when( 'get_current_user_id' )->justReturn( 0 );

		try {
			( new FormMembersGuard() )->apply( $this->context( $this->restricted() ) );
			$this->fail( 'A visitor with no account must be refused.' );
		} catch ( SubmissionRejected $e ) {
			$this->assertSame( 'Sign in to submit this form.', $e->get_payload()['message'] );
		}
	}

	public function test_the_guard_refuses_a_signed_in_non_member_without_naming_the_audience(): void {
		Functions\when( 'get_current_user_id' )->justReturn( self::USER );
		$this->member_filter( false );

		try {
			( new FormMembersGuard() )->apply( $this->context( $this->restricted() ) );
			$this->fail( 'A non-member must be refused.' );
		} catch ( SubmissionRejected $e ) {
			$this->assertSame( FormAudience::refusal(), $e->get_payload()['message'] );
		}
	}

	public function test_the_guard_checks_the_invited_account_not_the_signed_in_one(): void {
		Functions\expect( 'get_current_user_id' )->never();
		$asked = $this->member_filter( true );

		( new FormMembersGuard() )->apply( $this->context( $this->restricted(), array( 'user_id' => 77 ) ) );

		$this->assertSame( 77, $asked[0][0] );
	}
}
