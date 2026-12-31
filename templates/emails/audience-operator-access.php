<?php
/**
 * Audience event operator access — default subject + body (#3361).
 *
 * Sent to whoever booked an event with a certificate form, and again each
 * time the access is sent from the event screen, with the link to the
 * operator page and the code it asks for. Wrapped by the configurable chrome
 * (layout.php) at send. Tokens are resolved by AudienceOperatorAccessMailer:
 * {{user_name}}, {{event_title}}, {{operator_link}}, {{operator_code}},
 * {{operator_link_expires}} and {{site_name}}.
 *
 * @package FreeFormCertificate\Audience
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	'subject' => __( 'Follow the attendance of {{event_title}}', 'ffcertificate' ),
	'body'    => '<h2 style="margin: 0 0 20px 0; font-size: 24px; color: #2271b1;">' . __( 'Your event\'s operator access', 'ffcertificate' ) . '</h2>'
		. '<p style="margin: 0 0 15px 0;">' . __( 'Hello {{user_name}},', 'ffcertificate' ) . '</p>'
		. '<p style="margin: 0 0 15px 0;">' . __( 'You can follow who attended {{event_title}} and who received a certificate, and download the list, without logging in.', 'ffcertificate' ) . '</p>'
		. '<p style="margin: 25px 0; text-align: center;"><a href="{{operator_link}}" style="display: inline-block; padding: 12px 24px; background: #2271b1; color: #ffffff; text-decoration: none; border-radius: 6px;">' . __( 'Open the operator access', 'ffcertificate' ) . '</a></p>'
		. '<p style="margin: 0 0 15px 0;">' . __( 'The page asks for this code:', 'ffcertificate' ) . ' <strong style="font-size: 20px; letter-spacing: 3px;">{{operator_code}}</strong></p>'
		. '<p style="margin: 0 0 15px 0;">' . __( 'The access is open until {{operator_link_expires}}. Do not forward this e-mail: the link and the code together open the list of participants.', 'ffcertificate' ) . '</p>',
);
