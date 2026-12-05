<?php
/**
 * Plugin Name:        Free Form Certificate
 * Plugin URI:         https://github.com/rpgmem/ffcertificate
 * Update URI:         https://github.com/rpgmem/ffcertificate
 * Description:        Allows creation of dynamic forms, saves submissions, generates a PDF certificate, and enables CSV export.
 * Version:            7.1.3
 * Requires at least:  6.8
 * Requires PHP:       8.3
 * Author:             Alex Meusburger
 * Author URI:         https://github.com/rpgmem
 * License:            AGPLv3 or later
 * License URI:        https://www.gnu.org/licenses/agpl-3.0.html
 * Text Domain:        ffcertificate
 * Domain Path:        /languages
 *
 * @package FreeFormCertificate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Centralized version management
 */
define( 'FFC_VERSION', '7.1.3' );                  // Plugin version (WordPress Plugin Check compliance)
// External libraries versions.
define( 'FFC_HTML2CANVAS_PRO_VERSION', '2.6.6' ); // html2canvas-pro - https://github.com/yorickshan/html2canvas-pro (MIT, vendored at libs/js/).
define( 'FFC_JSPDF_VERSION', '4.2.1' );         // jsPDF - https://github.com/parallax/jsPDF.
define( 'FFC_THUMBMARK_VERSION', '1.13.0' );    // thumbmarkjs - https://github.com/thumbmarkjs/thumbmarkjs (MIT, vendored at libs/js/).
define( 'FFC_QRCODEGEN_VERSION', '1.8.0' );     // Nayuki QR Code generator - https://github.com/nayuki/QR-Code-generator (MIT, compiled from its TypeScript source, at libs/js/).
define( 'FFC_ALTCHA_VERSION', '3.7.0' );        // ALTCHA widget - https://github.com/altcha-org/altcha (MIT, vendored at libs/js/).
define( 'FFC_JSQR_VERSION', '1.4.0' );          // jsQR - https://github.com/cozmo/jsQR (Apache-2.0, vendored at libs/js/; the terminal's camera reader where the browser has none).

define( 'FFC_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'FFC_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

// Load the PSR-4 autoloader for the FreeFormCertificate\* namespace.
require_once FFC_PLUGIN_DIR . 'includes/class-ffc-autoloader.php';

// Register the autoloader.
$ffc_autoloader = new FFC_Autoloader( FFC_PLUGIN_DIR . 'includes' );
$ffc_autoloader->register();

// The hooks were `ffcertificate_*` before 7.0.0; keep the old names firing for
// their listeners, before anything below can fire a hook (#2994).
\FreeFormCertificate\Core\LegacyHookNames::register();

/**
 * Register activation hook
 *
 * ✅ All classes loaded via PSR-4 autoloader (registered above)
 * No manual require_once needed - autoloader handles everything
 */
register_activation_hook( __FILE__, array( '\FreeFormCertificate\Activator', 'activate' ) );

/**
 * Bootstrap the plugin by instantiating the main Loader class.
 *
 * @return void
 */
function ffcertificate_run(): void {
	new \FreeFormCertificate\Loader();
}

ffcertificate_run();
