<?php
/**
 * Documentation partial — Configuration: Captcha.
 *
 * The Settings → Captcha tab: the ALTCHA challenge, which needs HTTPS
 * (#3300, #3304), the widget's own options, and what the proof of work does
 * and does not send (rpgmem/ffcertificate#1053).
 *
 * @package FreeFormCertificate\Settings
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<!-- Configuration: Captcha Section -->
<div class="card">
	<h3 id="config-captcha" class="ffc-icon-robot"><?php esc_html_e( 'Captcha', 'ffcertificate' ); ?></h3>

	<p><?php esc_html_e( 'Settings → Captcha sets up the challenge that guards every public form at once: certificate submissions, certificate verification, appointment booking and the public CSV download. The invisible honeypot field is always on as well.', 'ffcertificate' ); ?></p>

	<h4><?php esc_html_e( 'The challenge', 'ffcertificate' ); ?></h4>
	<p><?php esc_html_e( 'Every visitor solves an ALTCHA proof of work in the browser. It needs HTTPS, JavaScript and a browser from 2022 or later; a visitor without JavaScript or with an older browser is told so on the form and asked to update the browser or use another device.', 'ffcertificate' ); ?></p>
	<p><?php esc_html_e( 'A site that is not served over HTTPS cannot run the challenge, so its public forms refuse every submission and say so, and the plugin\'s screens show an error until the site is on HTTPS. A site opened at localhost or 127.0.0.1 counts as secure, as browsers treat it, so a development copy keeps working forms.', 'ffcertificate' ); ?></p>
	<p class="description"><?php esc_html_e( 'The challenge is signed with a key derived from this site, expires, and is accepted once and only where it was issued: a challenge solved on one form is refused on another, so a captured solution cannot be replayed. While the IP limit of the Rate Limit tab is on, each failed attempt counts against the visitor\'s address there.', 'ffcertificate' ); ?></p>

	<h4><?php esc_html_e( 'ALTCHA widget options', 'ffcertificate' ); ?></h4>
	<ul>
		<li><strong><?php esc_html_e( 'Work factor', 'ffcertificate' ); ?></strong> — <?php esc_html_e( 'the size of the secret number the browser searches for, so it does about half that many hash operations. Bounded on both sides: below the floor the proof means nothing, above the ceiling a slow phone grinds until the widget gives up after 90 seconds.', 'ffcertificate' ); ?></li>
		<li><strong><?php esc_html_e( 'Challenge lifetime', 'ffcertificate' ); ?></strong> — <?php esc_html_e( 'how long an issued challenge stays valid. Long enough to fill in the form without rushing, short enough that a solved challenge is not worth stockpiling.', 'ffcertificate' ); ?></li>
		<li><strong><?php esc_html_e( 'Control', 'ffcertificate' ); ?></strong> — <?php esc_html_e( 'checkbox or switch.', 'ffcertificate' ); ?></li>
		<li><strong><?php esc_html_e( 'When to verify', 'ffcertificate' ); ?></strong> — <?php esc_html_e( 'on activation, on focus, on page load or on submit. Verifying on load spends the work before anyone decides to submit, and a challenge started too early can expire while the form is still being filled in.', 'ffcertificate' ); ?></li>
		<li><strong><?php esc_html_e( 'Display', 'ffcertificate' ); ?></strong> — <?php esc_html_e( 'whether the widget shows the ALTCHA logo and the "Protected by ALTCHA" footer. A new install shows the logo and hides the footer.', 'ffcertificate' ); ?></li>
	</ul>
	<p class="description"><?php esc_html_e( 'How many ALTCHA challenges one IP address may request per window is set on the Rate Limit tab, in the IP group (default 60 per 10 minutes; 0 removes the cap, which suits sites where many people share one address).', 'ffcertificate' ); ?> <a href="#config-rate-limit"><?php esc_html_e( 'See Rate Limit.', 'ffcertificate' ); ?></a></p>
	<p class="description"><?php esc_html_e( 'These options only appear on a site served over HTTPS, where the widget is in use. It follows the site\'s colours and its light/dark mode on its own.', 'ffcertificate' ); ?></p>

	<h4><?php esc_html_e( 'What it does, and does not, send', 'ffcertificate' ); ?></h4>
	<p><?php esc_html_e( 'Nothing leaves this server. The widget file is served from this site rather than a content delivery network, the challenge is issued by this WordPress installation, the computation happens in the visitor\'s browser, and the answer is checked here. Two privacy-relevant widget features are switched off and deliberately not offered as settings: the behavioural signature (pointer and keyboard timings) and the widget\'s own cookie. The proof of work already carries the anti-automation load, and turning either back on would change what the site has to disclose.', 'ffcertificate' ); ?></p>
</div>
