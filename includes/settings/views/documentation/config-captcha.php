<?php
/**
 * Documentation partial — Configuration: Captcha.
 *
 * The Settings → Captcha tab: which challenge the site's scheme selects
 * (#3300), the ALTCHA widget's own options, and what the proof of work does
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

	<p><?php esc_html_e( 'Settings → Captcha chooses the challenge that guards every public form at once: certificate submissions, certificate verification, appointment booking and the public CSV download. The invisible honeypot field is always on and is not part of this choice.', 'ffcertificate' ); ?></p>

	<h4><?php esc_html_e( 'Which challenge the site uses', 'ffcertificate' ); ?></h4>
	<p><?php esc_html_e( 'The challenge is not a choice: the site uses ALTCHA when it is served over HTTPS and the math question when it is not. The tab shows which one is in force.', 'ffcertificate' ); ?></p>
	<table class="widefat striped">
		<thead>
			<tr>
				<th scope="col"><?php esc_html_e( 'Challenge', 'ffcertificate' ); ?></th>
				<th scope="col"><?php esc_html_e( 'What the visitor does', 'ffcertificate' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Requires', 'ffcertificate' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<tr>
				<td><strong>ALTCHA</strong></td>
				<td><?php esc_html_e( 'Solves a proof of work in the browser.', 'ffcertificate' ); ?></td>
				<td><?php esc_html_e( 'HTTPS, JavaScript and a browser from 2022 or later. A visitor without them is told so on the form and asked to update the browser or use another device.', 'ffcertificate' ); ?></td>
			</tr>
			<tr>
				<td><strong><?php esc_html_e( 'Math', 'ffcertificate' ); ?></strong></td>
				<td><?php esc_html_e( 'Answers an arithmetic question.', 'ffcertificate' ); ?></td>
				<td><?php esc_html_e( 'Nothing. It is deprecated: a script that does arithmetic gets through, and it is removed in a coming release. A site without HTTPS shows a warning on the plugin\'s screens until it is served over HTTPS.', 'ffcertificate' ); ?></td>
			</tr>
		</tbody>
	</table>
	<p class="description"><?php esc_html_e( 'Whichever challenge is in force, the token is signed with a key derived from this site, expires, and is accepted once and only where it was issued: a challenge solved on one form is refused on another, so a captured answer cannot be replayed. A wrong answer to the arithmetic question spends its token, so one question cannot be tried against every answer, and, while the IP limit of the Rate Limit tab is on, each failed attempt counts against the visitor\'s address there.', 'ffcertificate' ); ?></p>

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
