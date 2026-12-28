<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Admin\CaptchaModeNotice;
use FreeFormCertificate\Core\Captcha\CaptchaProvider;
use FreeFormCertificate\Tests\Support\CaptchaScheme;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * The notice that a site without HTTPS has its public forms closed (#3300, #3304).
 *
 * It shows on a site without HTTPS, on the plugin's own screens, to the
 * people who can change the site's setup, and it cannot be put away for good:
 * from the removal release on such a site's public forms refuse every
 * submission.
 *
 * @covers \FreeFormCertificate\Admin\CaptchaModeNotice
 */
class CaptchaModeNoticeTest extends TestCase {

	use MockeryPHPUnitIntegration;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		CaptchaScheme::insecure();

		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'get_current_screen' )->justReturn( null );
		$_GET['page'] = 'ffc-settings';

		// wp_admin_notice() reproduced closely enough for the class list and
		// the message.
		Functions\when( 'wp_admin_notice' )->alias(
			static function ( $message, $args ) {
				$classes = 'notice notice-' . ( $args['type'] ?? 'info' )
					. ( ! empty( $args['dismissible'] ) ? ' is-dismissible' : '' )
					. ' ' . implode( ' ', $args['additional_classes'] ?? array() );
				echo '<div class="' . $classes . '">' . $message . '</div>';
			}
		);
	}

	protected function tearDown(): void {
		unset( $_GET['page'], $_GET['tab'] );
		CaptchaProvider::reset();
		Monkey\tearDown();
		parent::tearDown();
	}

	private function rendered(): string {
		ob_start();
		CaptchaModeNotice::maybe_render();
		return (string) ob_get_clean();
	}

	public function test_init_hooks_the_render_onto_admin_notices(): void {
		Functions\expect( 'add_action' )->once()->with( 'admin_notices', array( CaptchaModeNotice::class, 'maybe_render' ) );

		CaptchaModeNotice::init();
	}

	public function test_a_site_without_https_is_told_its_forms_are_closed(): void {
		$html = $this->rendered();

		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringContainsString( 'ffc-captcha-mode-notice', $html );
		$this->assertStringContainsString( CaptchaModeNotice::message(), $html );
		$this->assertStringContainsString( 'every form refuses submissions', CaptchaModeNotice::message() );
	}

	public function test_a_site_on_https_is_not_warned(): void {
		CaptchaScheme::secure();

		$this->assertSame( '', $this->rendered() );
	}

	public function test_it_stays_off_screens_that_are_not_the_plugins(): void {
		$_GET['page'] = 'options-general';

		$this->assertSame( '', $this->rendered() );
	}

	public function test_it_stays_off_the_captcha_tab_which_shows_the_warning_itself(): void {
		$_GET['tab'] = 'captcha';

		$this->assertSame( '', $this->rendered() );
	}

	public function test_it_shows_on_the_other_settings_tabs(): void {
		$_GET['tab'] = 'general';

		$this->assertStringContainsString( 'ffc-captcha-mode-notice', $this->rendered() );
	}

	public function test_it_shows_on_the_certificate_forms_screen(): void {
		unset( $_GET['page'] );
		Functions\when( 'get_current_screen' )->justReturn( (object) array( 'post_type' => 'ffc_form' ) );

		$this->assertStringContainsString( 'ffc-captcha-mode-notice', $this->rendered() );
	}

	public function test_it_is_not_shown_to_someone_who_cannot_change_the_setup(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'wp_get_current_user' )->justReturn( (object) array( 'ID' => 2 ) );

		$this->assertSame( '', $this->rendered() );
	}
}
