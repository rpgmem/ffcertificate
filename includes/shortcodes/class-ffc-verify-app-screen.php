<?php
/**
 * VerifyAppScreen
 *
 * The app's "Verify a certificate" screen (#3156): the rear camera reads a
 * certificate's QR code with the browser's own BarcodeDetector, and a code
 * that points at this site's verification page opens there, inside the app.
 * No library ships for it; a browser without the detector (iPhone today)
 * is offered the verification page to type the code instead.
 *
 * @package FreeFormCertificate\Shortcodes
 * @since   7.2.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Shortcodes;

use FreeFormCertificate\Core\AssetHelper;
use FreeFormCertificate\Frontend\VerificationHandler;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Draws the scanner; reading and following the code is the script's.
 */
final class VerifyAppScreen {

	/**
	 * The screen's markup, with its sheet and script enqueued.
	 *
	 * The script receives the verification page and its address inside the
	 * app, the same pair the Certificates screen opens a certificate with,
	 * so a scanned code lands where a tapped one does.
	 *
	 * @return string
	 */
	public static function render(): string {
		AssetHelper::enqueue_common_style();
		AssetHelper::enqueue_dark_mode();

		$addresses = VerificationHandler::page_addresses();
		$type_url  = $addresses['app'];

		$suffix = AssetHelper::asset_suffix();
		wp_enqueue_style(
			'ffc-app-verify-css',
			FFC_PLUGIN_URL . "assets/css/ffc-app-verify{$suffix}.css",
			array( 'ffc-common' ),
			FFC_VERSION
		);
		wp_enqueue_script(
			'ffc-app-verify',
			FFC_PLUGIN_URL . "assets/js/ffc-app-verify{$suffix}.js",
			array(),
			FFC_VERSION,
			true
		);
		wp_localize_script(
			'ffc-app-verify',
			'ffcAppVerify',
			array(
				'verify'  => $addresses,
				'strings' => array(
					'starting'    => __( 'Starting the camera…', 'ffcertificate' ),
					'scanning'    => __( 'Point the camera at the certificate\'s QR code.', 'ffcertificate' ),
					'opening'     => __( 'Certificate found. Opening it…', 'ffcertificate' ),
					'foreign'     => __( 'This QR code is not a certificate of this site.', 'ffcertificate' ),
					'unsupported' => __( 'This phone cannot read QR codes inside the app. Use the phone\'s camera, or type the code.', 'ffcertificate' ),
					'denied'      => __( 'The camera could not be opened. Allow it in the browser\'s settings, or type the code.', 'ffcertificate' ),
				),
			)
		);

		ob_start();
		include FFC_PLUGIN_DIR . 'templates/public/app/verify.php';
		return (string) ob_get_clean();
	}
}
