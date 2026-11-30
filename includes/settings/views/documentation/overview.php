<?php
/**
 * Documentation partial — Overview.
 *
 * The landing page of the documentation tab: a short "what this plugin does"
 * introduction plus the headline capabilities, linking into the functional
 * tree. Rewritten for the functional reorganization (rpgmem/ffcertificate#697).
 *
 * @package FreeFormCertificate\Settings
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<!-- Overview Section -->
<div class="card">
	<h3 id="overview" class="ffc-icon-info"><?php esc_html_e( 'Overview', 'ffcertificate' ); ?></h3>

	<p><?php esc_html_e( 'Free Form Certificate turns WordPress into a complete platform for issuing verifiable documents. Build a form, design the certificate once, and let people receive a signed PDF the moment they submit — validated by QR code or a public link, protected against fraud and duplicate issuance, and delivered by email automatically.', 'ffcertificate' ); ?></p>

	<p><?php esc_html_e( 'It is much more than certificates: the same foundation powers appointment scheduling, shared-space booking, reregistration campaigns, public-tender candidate queues and a click-tracking URL shortener — all under one roof, one design system and one email pipeline.', 'ffcertificate' ); ?></p>

	<h4><?php esc_html_e( 'What you can do', 'ffcertificate' ); ?></h4>
	<ul class="ffc-doc-list">
		<li>
			<strong><?php esc_html_e( 'Issue certificates from any form', 'ffcertificate' ); ?></strong><br>
			<?php esc_html_e( 'Drag-build the fields, design the PDF in a full HTML editor with {{tokens}}, and issue automatically on submission — each with a unique authentication code.', 'ffcertificate' ); ?>
		</li>
		<li>
			<strong><?php esc_html_e( 'Prove authenticity instantly', 'ffcertificate' ); ?></strong><br>
			<?php esc_html_e( 'Every certificate carries a QR code and a validation link; anyone can confirm it is genuine, and the holder gets a one-click "magic link" to re-download.', 'ffcertificate' ); ?></li>
		<li>
			<strong><?php esc_html_e( 'Stop fraud and duplicates', 'ffcertificate' ); ?></strong><br>
			<?php esc_html_e( 'Single-use tickets, allow/deny lists, one-certificate-per-person reprints, per-device limits, rate limiting, and geofencing by GPS or IP.', 'ffcertificate' ); ?>
		</li>
		<li>
			<strong><?php esc_html_e( 'Schedule and book', 'ffcertificate' ); ?></strong><br>
			<?php esc_html_e( 'Personal appointment calendars (fixed slots) and audience calendars for shared spaces (free-form bookings), each with confirmations, reminders and ICS invites.', 'ffcertificate' ); ?>
		</li>
		<li>
			<strong><?php esc_html_e( 'Take attendance at the door', 'ffcertificate' ); ?></strong><br>
			<?php esc_html_e( 'Participants show a presence code from their phone to a check-in terminal at the entrance, which records the attendance even offline and can issue a certificate on the spot.', 'ffcertificate' ); ?>
		</li>
		<li>
			<strong><?php esc_html_e( 'Run campaigns and tenders', 'ffcertificate' ); ?></strong><br>
			<?php esc_html_e( 'Collect updated data with reregistration campaigns (and a Record PDF), or manage classified candidate queues with public rankings and call-ups.', 'ffcertificate' ); ?>
		</li>
		<li>
			<strong><?php esc_html_e( 'Design and generate QR codes', 'ffcertificate' ); ?></strong><br>
			<?php esc_html_e( 'Style the QR codes on certificates and short URLs (shapes, colours, logo, frame), and draw standalone codes for a website, Wi-Fi, contact card, event and more with the QR Code Generator.', 'ffcertificate' ); ?>
		</li>
		<li>
			<strong><?php esc_html_e( 'Send date-based messages', 'ffcertificate' ); ?></strong><br>
			<?php esc_html_e( 'E-mail people on a date in their profile, such as a birthday, through the same e-mail pipeline, with one-click unsubscribe.', 'ffcertificate' ); ?>
		</li>
		<li>
			<strong><?php esc_html_e( 'Protect personal data (LGPD)', 'ffcertificate' ); ?></strong><br>
			<?php esc_html_e( 'CPF, RF and email are encrypted at rest and masked on screen unless a viewer holds a PII capability; a granular capability system gates every admin area.', 'ffcertificate' ); ?>
		</li>
		<li>
			<strong><?php esc_html_e( 'Send beautiful, reliable email', 'ffcertificate' ); ?></strong><br>
			<?php esc_html_e( 'One configurable "Email Model" wraps every message, sent through a single SMTP-aware pipeline with a global kill-switch and multipart delivery.', 'ffcertificate' ); ?>
		</li>
		<li>
			<strong><?php esc_html_e( 'Extend it', 'ffcertificate' ); ?></strong><br>
			<?php esc_html_e( 'A REST API, an authenticated Forms API and dozens of action/filter hooks let developers integrate and customize everything.', 'ffcertificate' ); ?>
		</li>
	</ul>

	<h4><?php esc_html_e( 'Recommended plugins', 'ffcertificate' ); ?></h4>
	<p><?php esc_html_e( 'Two free plugins from the same authors complete this one, which works without them. Site PWA turns the user dashboard into an installable phone app, which is where participants show their presence code to the check-in terminal. Total Mail Queue queues every e-mail the plugin sends and labels it with the feature that sent it.', 'ffcertificate' ); ?></p>

	<h4><?php esc_html_e( 'Messages on the admin screens', 'ffcertificate' ); ?></h4>
	<p><?php esc_html_e( 'Three kinds, each with its own look. The result of an action appears at the top of the screen with an icon: a success or a note can be closed, while a warning or an error stays until the problem is gone. A box inside a page, with a coloured bar and an icon, explains or warns about that part of the screen. A short line beside a button or a switch shows its progress: saving, saved or failed.', 'ffcertificate' ); ?></p>

	<?php ob_start(); ?>
		<p>
			<strong><?php esc_html_e( 'Find your way around:', 'ffcertificate' ); ?></strong>
			<?php esc_html_e( 'Use the Quick Navigation beside the topics — it mirrors the plugin\'s own menus. Start with', 'ffcertificate' ); ?>
			<a href="#feature-certificates"><?php esc_html_e( 'Certificates & Forms', 'ffcertificate' ); ?></a>, <?php esc_html_e( 'or jump to any area (Scheduling, Reregistration, Recruitment, Short URLs, Date Messages, Developer).', 'ffcertificate' ); ?>
		</p>
	<?php
	\FreeFormCertificate\Core\AdminNotice::callout(
		'info',
		(string) ob_get_clean()
	);
	?>
</div>
