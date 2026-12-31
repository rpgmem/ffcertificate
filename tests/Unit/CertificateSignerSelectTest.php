<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Core\CertificateSignerSelect;
use PHPUnit\Framework\TestCase;

/**
 * The signer select the form editor and the audience screens share (#3357).
 *
 * @covers \FreeFormCertificate\Core\CertificateSignerSelect
 */
final class CertificateSignerSelectTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_attr' )->alias( static fn( $v ) => htmlspecialchars( (string) $v, ENT_QUOTES ) );
		Functions\when( 'esc_html' )->alias( static fn( $v ) => htmlspecialchars( (string) $v, ENT_QUOTES ) );
		Functions\when( 'selected' )->alias( static fn( $a, $b, $echo = true ) => (string) $a === (string) $b ? ' selected=\'selected\'' : '' );
		Functions\when( 'disabled' )->alias( static fn( $a, $b, $echo = true ) => (string) $a === (string) $b ? ' disabled=\'disabled\'' : '' );
		Functions\when( 'get_user_meta' )->justReturn( '' );
		Functions\when( 'get_option' )->alias(
			static fn( $key, $default = false ) => 'ffc_certificate_signers' === $key
				? array(
					array( 'id' => 1, 'kept_name' => 'Ana', 'role' => 'Coordinator', 'active' => true ),
					array( 'id' => 2, 'kept_name' => 'Bruno', 'active' => false ),
					array( 'id' => 3, 'kept_name' => 'Carla', 'active' => false ),
					array( 'id' => 4, 'user_id' => 9, 'active' => true ),
				)
				: $default
		);
		Functions\when( 'get_userdata' )->justReturn( (object) array( 'display_name' => 'Davi' ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * The markup of one select.
	 *
	 * @param array<string, mixed> $args Select arguments.
	 */
	private function render( array $args ): string {
		ob_start();
		CertificateSignerSelect::render( $args + array( 'name' => 'f', 'id' => 'f', 'chosen' => 0 ) );
		return (string) ob_get_clean();
	}

	public function test_the_active_signers_are_offered_and_an_inactive_one_only_where_it_was_chosen(): void {
		$html = $this->render( array( 'chosen' => 2 ) );

		$this->assertStringContainsString( '<option value="0">— No signer —</option>', $html );
		$this->assertStringContainsString( '<option value="1">Ana — Coordinator</option>', $html );
		$this->assertStringContainsString( '<option value="2" selected=\'selected\'>Bruno (inactive)</option>', $html );
		$this->assertStringNotContainsString( 'Carla', $html, 'an inactive signer nobody chose is not offered' );
	}

	public function test_a_signer_whose_profile_lost_the_rf_is_shown_disabled(): void {
		$html = $this->render( array() );

		$this->assertStringContainsString( '<option value="4" disabled=\'disabled\'>Davi (no RF on the profile)</option>', $html );
	}

	public function test_the_select_carries_its_name_description_data_and_disabled_state(): void {
		$html = $this->render(
			array(
				'name'         => 'certificate_signer_2',
				'id'           => 'sig-2',
				'described_by' => 'help',
				'data'         => array( 'ffc-autosave-record' => 'audience_booking:5' ),
				'disabled'     => true,
			)
		);

		$this->assertStringStartsWith( '<select name="certificate_signer_2" id="sig-2" class="ffc-signer-select" aria-describedby="help" data-ffc-autosave-record="audience_booking:5" disabled>', $html );
		$this->assertStringEndsWith( '</select>', $html );
	}

	public function test_without_a_description_or_data_none_is_printed(): void {
		$html = $this->render( array() );

		$this->assertStringStartsWith( '<select name="f" id="f" class="ffc-signer-select">', $html );
	}
}
