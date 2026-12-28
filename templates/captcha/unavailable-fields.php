<?php
/**
 * What a public form shows instead of a challenge on a site that is not a
 * secure context (#3304).
 *
 * The ALTCHA widget refuses to run there and the math question that used to
 * stand in was removed, so the form says it cannot be sent rather than offer
 * a check it would then refuse.
 *
 * @package FreeFormCertificate
 * @since 7.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="ffc-security-row">
	<p class="ffc-captcha-unavailable" role="alert">
		<?php echo esc_html( \FreeFormCertificate\Core\Captcha\CaptchaProvider::insecure_site_message() ); ?>
	</p>
</div>
