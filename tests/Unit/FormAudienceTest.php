<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use FreeFormCertificate\Frontend\FormAudience;
use FreeFormCertificate\Frontend\Submission\FormAudienceGuard;
use FreeFormCertificate\Frontend\Submission\SubmissionContext;
use FreeFormCertificate\Frontend\Submission\SubmissionRejected;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * The certificate form's side of the group a person declares (#3209): which
 * audiences a form links, how it reads the audience module's answer, the
 * snapshot the chosen group leaves in the submission, and the guard that
 * takes the choice from the request.
 *
 * The audience module is only ever reached through the filter and the action,
 * which Brain Monkey answers and records here.
 *
 * @covers \FreeFormCertificate\Frontend\FormAudience
 * @covers \FreeFormCertificate\Frontend\Submission\FormAudienceGuard
 */
class FormAudienceTest extends TestCase {

	use MockeryPHPUnitIntegration;

	private const FORM = 40;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'absint' )->alias( static fn( $value ): int => abs( (int) $value ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * A choice as the audience module answers it.
	 *
	 * @param list<string> $path Chain, top level first.
	 * @return array{id: int, name: string, path: list<string>}
	 */
	private function choice( int $id, string $name, array $path ): array {
		return array(
			'id'   => $id,
			'name' => $name,
			'path' => $path,
		);
	}

	private function context( array $input = array() ): SubmissionContext {
		$ctx                  = new SubmissionContext();
		$ctx->form_id         = self::FORM;
		$ctx->form_config     = array( FormAudience::CONFIG_KEY => array( 3, 9 ) );
		$ctx->submission_data = array( 'name' => 'Ana Souza' );
		$ctx->input           = $input;
		return $ctx;
	}

	public function test_linked_ids_keep_positive_numbers_once_each(): void {
		$config = array( FormAudience::CONFIG_KEY => array( '3', 9, 0, -2, 'x', 3, null, '12' ) );

		$this->assertSame( array( 3, 9, 12 ), FormAudience::linked_ids( $config ) );
	}

	public function test_linked_ids_are_empty_without_a_list(): void {
		$this->assertSame( array(), FormAudience::linked_ids( array() ) );
		$this->assertSame( array(), FormAudience::linked_ids( array( FormAudience::CONFIG_KEY => '3' ) ) );
	}

	public function test_a_form_with_no_linked_audience_asks_nobody(): void {
		Filters\expectApplied( FormAudience::FILTER )->never();

		$this->assertSame( array(), FormAudience::choices( self::FORM, array() ) );
	}

	public function test_choices_pass_the_form_and_its_ids_to_the_audience_module(): void {
		$leaf = $this->choice( 5, 'Morning', array( 'School', 'Morning' ) );
		Filters\expectApplied( FormAudience::FILTER )
			->once()
			->with( array(), self::FORM, array( 3, 9 ) )
			->andReturn( array( $leaf ) );

		$this->assertSame( array( $leaf ), FormAudience::choices( self::FORM, array( FormAudience::CONFIG_KEY => array( 3, 9 ) ) ) );
	}

	public function test_choices_drop_an_answer_out_of_shape_entry_by_entry(): void {
		Filters\expectApplied( FormAudience::FILTER )->andReturn(
			array(
				'not an entry',
				array( 'id' => 6, 'name' => 'No path' ),
				array( 'id' => 0, 'name' => 'Zero', 'path' => array() ),
				array( 'id' => 7, 'name' => '', 'path' => array() ),
				array( 'id' => 8, 'name' => 'Kept', 'path' => array( 'Top', 3, '', 'Kept' ) ),
				array( 'id' => 8, 'name' => 'Twice', 'path' => array( 'Twice' ) ),
				array( 'id' => '10', 'name' => 'Bare', 'path' => array() ),
			)
		);

		$this->assertSame(
			array(
				$this->choice( 8, 'Kept', array( 'Top', 'Kept' ) ),
				$this->choice( 10, 'Bare', array( 'Bare' ) ),
			),
			FormAudience::choices( self::FORM, array( FormAudience::CONFIG_KEY => array( 3 ) ) )
		);
	}

	public function test_choices_are_empty_when_the_answer_is_not_a_list(): void {
		Filters\expectApplied( FormAudience::FILTER )->andReturn( 'broken' );

		$this->assertSame( array(), FormAudience::choices( self::FORM, array( FormAudience::CONFIG_KEY => array( 3 ) ) ) );
	}

	public function test_data_is_the_name_the_chain_and_the_id(): void {
		$this->assertSame(
			array(
				'audience'      => 'Morning',
				'audience_path' => 'School › Grade 5 › Morning',
				'_audience_id'  => 5,
			),
			FormAudience::data( $this->choice( 5, 'Morning', array( 'School', 'Grade 5', 'Morning' ) ) )
		);
	}

	public function test_join_fires_the_action_with_every_id(): void {
		Actions\expectDone( FormAudience::ACTION )->once()->with( 7, 5, self::FORM, 300 );

		FormAudience::join( 7, 5, self::FORM, 300 );
	}

	public function test_join_without_an_account_or_a_group_fires_nothing(): void {
		Actions\expectDone( FormAudience::ACTION )->never();

		FormAudience::join( 0, 5, self::FORM, 300 );
		FormAudience::join( 7, 0, self::FORM, 300 );
	}

	public function test_guard_does_nothing_when_no_group_is_on_offer(): void {
		Filters\expectApplied( FormAudience::FILTER )->andReturn( array() );
		$ctx = $this->context();

		( new FormAudienceGuard() )->apply( $ctx );

		$this->assertSame( 0, $ctx->audience_id );
		$this->assertSame( array( 'name' => 'Ana Souza' ), $ctx->submission_data );
	}

	public function test_guard_takes_the_only_group_without_asking(): void {
		Filters\expectApplied( FormAudience::FILTER )->andReturn( array( $this->choice( 5, 'Morning', array( 'School', 'Morning' ) ) ) );
		$ctx = $this->context( array( FormAudience::FIELD => '99' ) );

		( new FormAudienceGuard() )->apply( $ctx );

		$this->assertSame( 5, $ctx->audience_id );
		$this->assertSame( 'Morning', $ctx->submission_data['audience'] );
		$this->assertSame( 'School › Morning', $ctx->submission_data['audience_path'] );
		$this->assertSame( 'Ana Souza', $ctx->submission_data['name'] );
	}

	public function test_guard_takes_the_posted_group_among_several(): void {
		Filters\expectApplied( FormAudience::FILTER )->andReturn(
			array(
				$this->choice( 5, 'Morning', array( 'School', 'Morning' ) ),
				$this->choice( 6, 'Evening', array( 'School', 'Evening' ) ),
			)
		);
		$ctx = $this->context( array( FormAudience::FIELD => '6' ) );

		( new FormAudienceGuard() )->apply( $ctx );

		$this->assertSame( 6, $ctx->audience_id );
		$this->assertSame( 'Evening', $ctx->submission_data['audience'] );
		$this->assertSame( 6, $ctx->submission_data['_audience_id'] );
	}

	/**
	 * @dataProvider refused_choices
	 */
	public function test_guard_refuses_a_missing_or_forged_choice( array $input ): void {
		Filters\expectApplied( FormAudience::FILTER )->andReturn(
			array(
				$this->choice( 5, 'Morning', array( 'School', 'Morning' ) ),
				$this->choice( 6, 'Evening', array( 'School', 'Evening' ) ),
			)
		);
		$ctx = $this->context( $input );

		try {
			( new FormAudienceGuard() )->apply( $ctx );
			$this->fail( 'A choice that is not on offer must be refused.' );
		} catch ( SubmissionRejected $e ) {
			$this->assertSame( 'Choose the group you belong to.', $e->get_payload()['message'] );
		}
		$this->assertSame( 0, $ctx->audience_id );
		$this->assertArrayNotHasKey( 'audience', $ctx->submission_data );
	}

	/**
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function refused_choices(): array {
		return array(
			'nothing posted'      => array( array() ),
			'a group not offered' => array( array( FormAudience::FIELD => '3' ) ),
			'not a number'        => array( array( FormAudience::FIELD => array( 5 ) ) ),
		);
	}

	public function test_no_picker_is_drawn_for_fewer_than_two_groups(): void {
		$this->assertSame( '', FormAudience::field_markup( array() ) );
		$this->assertSame( '', FormAudience::field_markup( array( $this->choice( 3, 'Morning', array( 'School', 'Morning' ) ) ) ) );
	}

	public function test_the_picker_groups_the_choices_under_their_chain(): void {
		$this->stub_escaping();
		$html = FormAudience::field_markup(
			array(
				$this->choice( 3, 'Morning', array( 'School', 'Grade 5', 'Morning' ) ),
				$this->choice( 4, 'Evening', array( 'School', 'Grade 5', 'Evening' ) ),
				$this->choice( 7, 'Grade 6', array( 'School', 'Grade 6' ) ),
				$this->choice( 9, 'Visitors', array( 'Visitors' ) ),
			)
		);

		$this->assertStringContainsString( '<select class="ffc-input" name="ffc_audience" id="ffc_audience" required', $html );
		$this->assertSame( 2, substr_count( $html, '<optgroup' ), 'one per chain with a parent' );
		$this->assertSame( substr_count( $html, '<optgroup' ), substr_count( $html, '</optgroup>' ) );
		$this->assertMatchesRegularExpression( '#<optgroup label="School › Grade 5"><option value="3">Morning</option><option value="4">Evening</option></optgroup>#u', $html );
		$this->assertMatchesRegularExpression( '#<optgroup label="School"><option value="7">Grade 6</option></optgroup><option value="9">Visitors</option></select>#u', $html );
	}

	public function test_the_picker_escapes_the_names(): void {
		$this->stub_escaping();
		$html = FormAudience::field_markup(
			array(
				$this->choice( 3, '<b>A</b>', array( 'S"x', '<b>A</b>' ) ),
				$this->choice( 4, 'B', array( 'S"x', 'B' ) ),
			)
		);

		$this->assertStringNotContainsString( '<b>', $html );
		$this->assertStringContainsString( 'label="S&quot;x"', $html );
	}

	/**
	 * The escaping functions, as WordPress answers them for plain text.
	 */
	private function stub_escaping(): void {
		Functions\when( 'esc_attr' )->alias( static fn( $text ): string => htmlspecialchars( (string) $text, ENT_QUOTES ) );
		Functions\when( 'esc_html' )->alias( static fn( $text ): string => htmlspecialchars( (string) $text, ENT_QUOTES ) );
		Functions\when( 'esc_html__' )->alias( static fn( $text ): string => htmlspecialchars( (string) $text, ENT_QUOTES ) );
	}

	public function test_the_group_a_signed_in_person_holds_is_drawn_chosen(): void {
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		$choices = array(
			$this->choice( 3, 'Morning', array( 'School', 'Morning' ) ),
			$this->choice( 4, 'Evening', array( 'School', 'Evening' ) ),
		);
		Filters\expectApplied( FormAudience::MEMBER_OF_FILTER )->once()->with( array(), 9, array( 3, 4 ) )->andReturn( array( '4', 99 ) );

		$selected = FormAudience::current_choice( $choices, 9 );
		$markup   = FormAudience::field_markup( $choices, $selected );

		$this->assertSame( 4, $selected, 'a group the form does not offer is ignored' );
		$this->assertStringContainsString( '<option value="4" selected>Evening</option>', $markup );
		$this->assertStringContainsString( '<option value="3">Morning</option>', $markup );
	}

	public function test_two_held_groups_a_visitor_or_a_broken_answer_choose_nothing(): void {
		$choices = array(
			$this->choice( 3, 'Morning', array( 'School', 'Morning' ) ),
			$this->choice( 4, 'Evening', array( 'School', 'Evening' ) ),
		);
		Filters\expectApplied( FormAudience::MEMBER_OF_FILTER )->twice()->andReturn( array( 3, 4 ), 'broken' );

		$this->assertSame( 0, FormAudience::current_choice( $choices, 9 ), 'the form cannot tell which one this certificate is for' );
		$this->assertSame( 0, FormAudience::current_choice( $choices, 9 ) );
		$this->assertSame( 0, FormAudience::current_choice( $choices, 0 ), 'a visitor is not asked about' );
		$this->assertSame( 0, FormAudience::current_choice( array(), 9 ) );
	}
}
