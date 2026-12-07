<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use FreeFormCertificate\Integrations\WaitCastPanels;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * The announcement side of WaitCast's panel messages (#3181): the panels are
 * read and the message sent through WaitCast's two filters only, so without
 * WaitCast nothing is offered and nothing is sent.
 *
 * @covers \FreeFormCertificate\Integrations\WaitCastPanels
 */
class WaitCastPanelsTest extends TestCase {

	use MockeryPHPUnitIntegration;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'is_wp_error' )->alias( static fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'get_bloginfo' )->justReturn( 'School & Co' );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn( $v ) => strip_tags( (string) $v ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_no_panels_without_waitcast(): void {
		$this->assertNull( WaitCastPanels::panels() );
	}

	public function test_no_panels_when_waitcast_speaks_another_version(): void {
		Filters\expectApplied( WaitCastPanels::PANELS_FILTER )->once()->andReturn(
			array(
				'api'    => 2,
				'panels' => array( array( 'id' => 1, 'label' => 'Hall', 'location' => 'Main' ) ),
			)
		);

		$this->assertNull( WaitCastPanels::panels() );
	}

	public function test_panels_are_normalised_and_a_malformed_one_is_left_out(): void {
		Filters\expectApplied( WaitCastPanels::PANELS_FILTER )->once()->andReturn(
			array(
				'api'    => 1,
				'panels' => array(
					array( 'id' => 4, 'label' => 'Hall', 'location' => 'Main' ),
					array( 'id' => '5', 'label' => 'Not an int id' ),
					'junk',
					array( 'id' => 6 ),
				),
			)
		);

		$this->assertSame(
			array(
				array( 'id' => 4, 'label' => 'Hall', 'location' => 'Main' ),
				array( 'id' => 6, 'label' => '', 'location' => '' ),
			),
			WaitCastPanels::panels()
		);
	}

	public function test_an_empty_list_means_waitcast_is_there_but_the_user_may_send_nowhere(): void {
		Filters\expectApplied( WaitCastPanels::PANELS_FILTER )->once()->andReturn( array( 'api' => 1, 'panels' => array() ) );

		$this->assertSame( array(), WaitCastPanels::panels() );
	}

	public function test_send_passes_a_plain_message_without_personal_tokens_and_counts_the_panels(): void {
		Filters\expectApplied( WaitCastPanels::SEND_FILTER )
			->once()
			->with(
				null,
				array(
					'panels'  => array( 4, 6 ),
					'title'   => 'Hello from School & Co',
					'body'    => 'Dear , the meeting is today.',
					'minutes' => 15,
					'source'  => 'ffc',
				)
			)
			->andReturn( array( 4, 6 ) );

		$this->assertSame(
			2,
			WaitCastPanels::send( array( '4', 6 ), 'Hello from {{site_name}}', "<p>Dear {{ first_name }},</p>\n<p>the meeting is&nbsp;today.</p>", 15 )
		);
	}

	public function test_send_hands_back_waitcasts_refusal(): void {
		$refusal = new \WP_Error( 'waitcast_message_minutes', 'A message shows for 1 to 240 minutes.' );
		Filters\expectApplied( WaitCastPanels::SEND_FILTER )->once()->andReturn( $refusal );

		$this->assertSame( $refusal, WaitCastPanels::send( array( 4 ), 'Hi', '', 0 ) );
	}

	public function test_send_without_waitcast_is_an_error_not_a_silent_success(): void {
		$sent = WaitCastPanels::send( array( 4 ), 'Hi', '', 10 );

		$this->assertInstanceOf( \WP_Error::class, $sent );
		$this->assertSame( 'ffc_waitcast_missing', $sent->get_error_code() );
	}

	public function test_text_keeps_only_the_site_name(): void {
		$this->assertSame( 'Welcome to School & Co. days.', WaitCastPanels::text( 'Welcome to {{site_name}}. {{days_until}} days. {{unsubscribe_url}}' ) );
	}
}
