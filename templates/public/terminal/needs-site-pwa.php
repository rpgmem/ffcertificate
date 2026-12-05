<?php
/**
 * What the check-in terminal shows while Site PWA is not active (#3173).
 *
 * The terminal reads codes and keeps the screen on through Site PWA's
 * device helpers, so without them it cannot work and is not installable:
 * its manifest and worker are not served. A tablet already paired lands
 * here on its next load with a connection; the page asks again on its own
 * (`<meta http-equiv="refresh">`, printed by the page) and opens the
 * terminal the moment Site PWA is back. Its pairing and the readings it
 * kept stay in the browser meanwhile.
 *
 * Public, in the install page's look; no personal data, no credential.
 *
 * @package FreeFormCertificate\Audience
 *
 * @var string $ffc_terminal_logo Site icon URL, or ''.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use FreeFormCertificate\Core\Icons;

$ffc_terminal_logo = isset( $ffc_terminal_logo ) ? (string) $ffc_terminal_logo : '';
$ffc_terminal_site = (string) get_bloginfo( 'name' );
?>
<main class="ffc-terminal-install" data-ffc-terminal-needs="site-pwa">
	<header class="ffc-terminal-install-hero">
		<span class="ffc-terminal-install-logo" aria-hidden="true">
			<?php if ( '' !== $ffc_terminal_logo ) : ?>
				<img src="<?php echo esc_url( $ffc_terminal_logo ); ?>" alt="">
			<?php else : ?>
				<?php echo Icons::svg( 'qr', 72 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Icons::svg() prints the registry's fixed markup. ?>
			<?php endif; ?>
		</span>
		<h1><?php esc_html_e( 'Check-in terminal', 'ffcertificate' ); ?></h1>
		<?php if ( '' !== $ffc_terminal_site ) : ?>
			<p class="ffc-terminal-install-site"><?php echo esc_html( $ffc_terminal_site ); ?></p>
		<?php endif; ?>
	</header>
	<div class="ffc-terminal-install-body">
		<section class="ffc-terminal-install-card" role="alert">
			<p class="ffc-terminal-install-done"><?php echo Icons::svg( 'warning', 24 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Icons::svg() prints the registry's fixed markup. ?><span><?php esc_html_e( 'The terminal is paused', 'ffcertificate' ); ?></span></p>
			<p><?php esc_html_e( 'The terminal needs the Site PWA plugin, which reads the codes with the camera and keeps the screen on, and it is not active on this site. An administrator installs or activates Site PWA in Plugins.', 'ffcertificate' ); ?></p>
			<p><?php esc_html_e( 'This page tries again every minute and opens the terminal as soon as Site PWA is back. The pairing and the readings saved on this tablet are kept.', 'ffcertificate' ); ?></p>
		</section>
	</div>
</main>
