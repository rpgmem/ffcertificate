<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use FreeFormCertificate\Settings\SettingsTab;
use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Settings\Tabs\TabCaptcha;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * Tests for TabCaptcha: the captcha settings tab (#1053).
 *
 * Every test shares the process; AssetHelper runs for real (#2091).
 *
 * @covers \FreeFormCertificate\Settings\Tabs\TabCaptcha
 * @preserveGlobalState disabled
 */
class TabCaptchaTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/** @var TabCaptcha */
	private $tab;

	/**
	 * Hooks registered while the tab was built.
	 *
	 * @var array<int, string>
	 */
	private array $hooks = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		// Pre-stub wp_kses_post before the SettingsTab base autoloads (its file
		// guard otherwise require_once's WordPress's formatting.php).
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'esc_html_e' )->alias( static function ( $t ) { echo $t; } );
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'sanitize_key' )->alias( static fn( $key ) => preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ) );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'add_action' )->alias(
			function ( $hook ) {
				$this->hooks[] = $hook;
				return true;
			}
		);

		$this->tab = new TabCaptcha();
	}

	protected function tearDown(): void {
		SettingsTab::set_resolved_active_tab( null );
		unset( $_GET['tab'] );
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_the_tab_sits_in_the_security_group_with_its_own_icon(): void {
		$this->assertSame( 'captcha', $this->tab->get_id() );
		$this->assertSame( 'Captcha', $this->tab->get_title() );
		$this->assertSame( 'ffc-icon-robot', $this->tab->get_icon() );
		$this->assertSame( 35, $this->tab->get_order() );
		// Nothing to switch in the browser since the mode left the form (#3300).
		$this->assertNotContains( 'admin_enqueue_scripts', $this->hooks );
	}

	/**
	 * Render the tab with every WordPress call it makes stubbed.
	 *
	 * @param bool $ssl Whether the request is HTTPS.
	 * @return string
	 */
	private function render_tab( bool $ssl ): string {
		Functions\when( 'get_option' )->justReturn( array( 'captcha_provider' => 'both' ) );
		Functions\when( 'is_ssl' )->justReturn( $ssl );
		Functions\when( 'home_url' )->justReturn( 'http://example.test' );
		Functions\when( 'wp_parse_url' )->alias( static fn( $url, $part = -1 ) => parse_url( $url, $part ) );
		Functions\when( 'esc_attr__' )->returnArg();
		Functions\when( 'selected' )->justReturn( '' );
		Functions\when( 'checked' )->alias( static fn( $a, $b = true ) => print( (string) $a === (string) $b ? ' checked' : '' ) );
		Functions\when( 'disabled' )->alias( static fn( $a, $b = true ) => print( (string) $a === (string) $b ? ' disabled' : '' ) );
		Functions\when( 'wp_nonce_field' )->justReturn( '' );
		Functions\when( 'submit_button' )->justReturn( '' );
		Functions\when( 'admin_url' )->returnArg();
		Functions\when( 'number_format_i18n' )->alias( static fn( $n ) => (string) $n );
		Functions\when( 'wp_kses_post' )->returnArg();

		ob_start();
		$this->tab->render();
		return (string) ob_get_clean();
	}

	/**
	 * Over HTTPS the mode is a status naming ALTCHA, and the widget's own
	 * settings follow; a stored `captcha_provider` is ignored (#3300).
	 */
	public function test_over_https_the_mode_is_altcha_and_the_widget_settings_show(): void {
		$html = $this->render_tab( true );

		$this->assertStringContainsString( 'name="_ffc_tab" value="captcha"', $html );
		$this->assertStringContainsString( '<strong class="ffc-icon-shield">ALTCHA</strong>', $html );
		$this->assertStringNotContainsString( 'ffc-notice-warning', $html, 'no deprecation warning over HTTPS' );
		$this->assertStringNotContainsString( 'captcha_provider', $html, 'the mode is no longer a field' );
		$this->assertStringContainsString( 'id="ffc-captcha-widget-panel"', $html );
		// Display: on means shown, so stored hide_* = 0 renders both on.
		$this->assertStringContainsString( 'name="ffc_settings[captcha_altcha_show_logo]" value="1" checked aria-describedby="captcha_altcha_show_logo-description">', $html );
		$this->assertStringContainsString( 'name="ffc_settings[captcha_altcha_show_footer]" value="1" checked aria-describedby="captcha_altcha_show_footer-description">', $html );
	}

	/**
	 * Without HTTPS the tab warns that the math question is being removed,
	 * names it as the mode, and draws no widget settings, which would have
	 * no effect (#3300).
	 */
	public function test_without_https_the_tab_warns_and_hides_the_widget_settings(): void {
		$html = $this->render_tab( false );

		$this->assertSame( 1, substr_count( $html, 'class="ffc-notice ffc-notice-warning"' ), 'the deprecation warning is shown' );
		$this->assertStringContainsString( 'The math question is removed in version ' . \FreeFormCertificate\Core\Captcha\MathCaptcha::REMOVAL_VERSION, $html );
		$this->assertStringContainsString( '<strong class="ffc-icon-warning">Math</strong>', $html );
		$this->assertStringNotContainsString( 'ffc-captcha-widget-panel', $html );
		$this->assertStringNotContainsString( 'captcha_altcha_complexity', $html );
	}

	/**
	 * The two Display toggles each say what the visitor sees, and sit in the
	 * shared stack rather than behind a `<br />` (#1816).
	 */
	public function test_the_display_toggles_are_stacked_and_described(): void {
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'is_ssl' )->justReturn( true );
		Functions\when( 'esc_attr__' )->returnArg();
		Functions\when( 'selected' )->justReturn( '' );
		Functions\when( 'checked' )->justReturn( '' );
		Functions\when( 'disabled' )->justReturn( '' );
		Functions\when( 'wp_nonce_field' )->justReturn( '' );
		Functions\when( 'submit_button' )->justReturn( '' );
		Functions\when( 'admin_url' )->returnArg();
		Functions\when( 'number_format_i18n' )->alias( static fn( $n ) => (string) $n );
		Functions\when( 'wp_admin_notice' )->justReturn( null );

		ob_start();
		$this->tab->render();
		$html = (string) ob_get_clean();

		$stack = strpos( $html, '<div class="ffc-control-toggle-stack">' );
		$this->assertNotFalse( $stack, 'the Display cell is a toggle stack' );
		$cell = substr( $html, $stack, (int) strpos( $html, '</td>', $stack ) - $stack );

		$this->assertSame( 2, substr_count( $cell, '<div class="ffc-control-toggle-field">' ) );
		$this->assertStringNotContainsString( '<br', $cell, 'the stack spaces the toggles, not a line break' );
		$this->assertStringContainsString(
			'<p class="description" id="captcha_altcha_show_logo-description">On: the widget on the public form shows the ALTCHA logo beside the challenge. Off: the logo is hidden and only the challenge remains.</p>',
			$cell
		);
		$this->assertStringContainsString(
			'<p class="description" id="captcha_altcha_show_footer-description">On: a "Protected by ALTCHA" line linking to altcha.org appears at the bottom of the widget. Off: the line is hidden. The challenge works the same either way.</p>',
			$cell
		);
	}
}
