<?php
/**
 * The app's "Verify a certificate" screen (#3156).
 *
 * The markup only: `assets/js/ffc-app-verify.js` opens the camera, reads
 * the QR code and follows it, or shows the typed-code fallback.
 *
 * @package FreeFormCertificate\Shortcodes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use FreeFormCertificate\Core\Button;
use FreeFormCertificate\Core\Notice;

/**
 * The verification page inside the app, where a code is typed.
 *
 * @var string $type_url
 */
$type_url = isset( $type_url ) && is_string( $type_url ) ? $type_url : '';
?>
<div class="ffc-shortcode ffc-app-verify" data-ffc-app-verify>
	<noscript>
		<?php echo Notice::render( 'warning', 'warning', __( 'This screen needs JavaScript. Turn it on in the browser and open it again.', 'ffcertificate' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Notice::render() escapes its own output. ?>
	</noscript>
	<div class="ffc-app-verify-camera" data-ffc-app-part="camera" hidden>
		<video class="ffc-app-verify-video" data-ffc-app-part="video" muted playsinline></video>
		<span class="ffc-app-verify-frame" aria-hidden="true"></span>
	</div>
	<p class="ffc-app-verify-status" role="status" aria-live="polite" data-ffc-app-part="status"></p>
	<?php
	Button::render(
		array(
			'label'    => __( 'Scan again', 'ffcertificate' ),
			'category' => 'primary',
			'icon'     => 'scan',
			'class'    => 'ffc-app-verify-retry',
			'attrs'    => array(
				'data-ffc-app-part' => 'retry',
				'hidden'            => true,
			),
		)
	);
	if ( '' !== $type_url ) {
		Button::render(
			array(
				'label'    => __( 'Type the code', 'ffcertificate' ),
				'category' => 'neutral',
				'icon'     => 'edit',
				'href'     => $type_url,
			)
		);
	}
	?>
</div>
