<?php
/**
 * Notice that the math challenge is going away (#3300).
 *
 * On a site not served over HTTPS the public forms are guarded by the math
 * question, because the ALTCHA widget refuses to run outside a secure context,
 * and the math question is removed in `MathCaptcha::REMOVAL_VERSION`. From
 * then on such a site's public forms refuse every submission, so the notice is
 * not one that can be put away for good: it closes for the page and comes
 * back on the next, until the site is on HTTPS.
 *
 * It shows on the plugin's own screens only, to the people who can change the
 * site's setup, so it is not noise on the rest of the admin.
 *
 * Until #3300 this class nudged a site on HTTPS toward the ALTCHA-only mode;
 * the mode is no longer a choice, so that advice has nothing left to point at.
 *
 * @package FreeFormCertificate\Admin
 * @since   6.23.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Admin;

use FreeFormCertificate\Core\Captcha\CaptchaProvider;
use FreeFormCertificate\Core\Captcha\MathCaptcha;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Warns the administrators of a site without HTTPS that the math challenge goes.
 */
class CaptchaModeNotice {

	/**
	 * Register the render hook.
	 *
	 * `admin_notices` at the default priority, where WordPress prints every
	 * notice above the screen's content.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'admin_notices', array( self::class, 'maybe_render' ) );
	}

	/**
	 * Print the notice when every gate passes.
	 *
	 * @return void
	 */
	public static function maybe_render(): void {
		if ( ! self::should_render() ) {
			return;
		}

		\FreeFormCertificate\Core\AdminNotice::render(
			'warning',
			'<p><strong>' . esc_html__( 'Free Form Certificate — captcha', 'ffcertificate' ) . '</strong> — '
				. esc_html( MathCaptcha::removal_notice() ) . '</p>',
			array(
				'paragraph_wrap'     => false,
				'additional_classes' => array( 'ffc-captcha-mode-notice' ),
			)
		);
	}

	/**
	 * A manager, on one of the plugin's screens, on a site without HTTPS.
	 *
	 * @return bool
	 */
	public static function should_render(): bool {
		if ( CaptchaProvider::secure_site() ) {
			return false;
		}

		if ( ! self::on_plugin_screen() || self::on_captcha_tab() ) {
			return false;
		}

		return current_user_can( 'manage_options' )
			|| \FreeFormCertificate\Core\Capabilities::current_user_can_admin_or( 'ffc_manage_settings' );
	}

	/**
	 * Whether the request is one of the plugin's admin screens.
	 *
	 * The same test the admin assets use: a `page=ffc-*` menu screen or a
	 * certificate form's editor and list.
	 *
	 * @return bool
	 */
	private static function on_plugin_screen(): bool {
		if ( str_starts_with( \FreeFormCertificate\Core\RequestInput::get_get_string( 'page' ), 'ffc-' ) ) {
			return true;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		return null !== $screen && 'ffc_form' === $screen->post_type;
	}

	/**
	 * Whether the request is Settings → Captcha, which shows the same warning
	 * inside the tab, so the page would otherwise say it twice.
	 *
	 * @return bool
	 */
	private static function on_captcha_tab(): bool {
		return 'ffc-settings' === \FreeFormCertificate\Core\RequestInput::get_get_string( 'page' )
			&& 'captcha' === \FreeFormCertificate\Core\RequestInput::get_get_string( 'tab' );
	}
}
