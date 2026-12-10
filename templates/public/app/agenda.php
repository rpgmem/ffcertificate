<?php
/**
 * The app's Calendar screen (#2781, #3221).
 *
 * The markup only, in Site PWA's screen components:
 * `assets/js/ffc-app-agenda.js` fills the next booking, the months, the
 * bookings already held and the Book view from the dashboard's routes.
 *
 * @package FreeFormCertificate\Shortcodes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use FreeFormCertificate\Core\Icons;
use FreeFormCertificate\Core\Notice;
?>
<div class="ffc-shortcode ffc-app-agenda" data-ffc-app-agenda>
	<noscript>
		<?php echo Notice::render( 'warning', 'warning', __( 'This screen needs JavaScript. Turn it on in the browser and open it again.', 'ffcertificate' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Notice::render() escapes its own output. ?>
	</noscript>
	<div class="site-pwa-tabs" role="tablist" aria-label="<?php esc_attr_e( 'Calendar', 'ffcertificate' ); ?>">
		<button type="button" role="tab" aria-selected="true" data-ffc-app-view="mine"><?php esc_html_e( 'My bookings', 'ffcertificate' ); ?></button>
		<button type="button" role="tab" aria-selected="false" data-ffc-app-view="book"><?php esc_html_e( 'Book', 'ffcertificate' ); ?> <span class="site-pwa-count" data-ffc-app-part="book-count" hidden></span></button>
	</div>
	<p class="ffc-app-agenda-status" role="status" aria-live="polite" data-ffc-app-part="status"></p>
	<div class="ffc-app-agenda-panel" data-ffc-app-panel="mine">
		<div class="site-pwa-empty" data-ffc-app-part="empty" hidden>
			<span class="site-pwa-empty-icon" aria-hidden="true"><?php echo Icons::svg( 'event', 28 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Icons::svg() prints a drawing from the registry's closed vocabulary. ?></span>
			<h2><?php esc_html_e( 'Nothing booked', 'ffcertificate' ); ?></h2>
			<p><?php esc_html_e( 'Your bookings show here once you book a time.', 'ffcertificate' ); ?></p>
			<button type="button" class="site-pwa-button ffc-icon-plus" data-ffc-app-open="book" data-ffc-app-part="empty-book" hidden><?php esc_html_e( 'Book a time', 'ffcertificate' ); ?></button>
		</div>
		<section class="site-pwa-hero" data-ffc-app-part="next" hidden></section>
		<div class="ffc-app-agenda-months" data-ffc-app-part="list"></div>
		<details class="site-pwa-disclosure" data-ffc-app-part="past" hidden>
			<summary><span><?php esc_html_e( 'Already held', 'ffcertificate' ); ?></span><span class="site-pwa-count" data-ffc-app-part="past-count"></span></summary>
			<div class="ffc-app-agenda-months" data-ffc-app-part="past-list"></div>
		</details>
	</div>
	<div class="ffc-app-agenda-panel" data-ffc-app-panel="book" hidden>
		<p class="ffc-app-agenda-intro"><?php esc_html_e( 'Choose where to book. Each calendar shows its free days and times.', 'ffcertificate' ); ?></p>
		<div class="ffc-app-agenda-months" data-ffc-app-part="book"></div>
	</div>
</div>
