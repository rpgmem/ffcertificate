<?php
/**
 * "Review your groups" email — default subject + body (editable via the hub).
 *
 * Wrapped by the configurable chrome (layout.php) at send. Rendered by
 * AudienceGroupsReviewMail (#3209); the reason it was sent is a sentence the
 * sender passes as a token, so one template serves every reason.
 *
 * Tokens: {{user_name}}, {{reason}}, {{site_name}}, and the pre-rendered
 * {{dashboard_button}} (empty when no dashboard page is configured).
 *
 * @package FreeFormCertificate\Audience
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	'subject' => __( 'Review your groups on {{site_name}}', 'ffcertificate' ),
	'body'    => '<h2 style="margin: 0 0 20px 0; font-size: 24px; color: #2271b1;">' . __( 'Review your groups', 'ffcertificate' ) . '</h2>'
		. '<p style="margin: 0 0 15px 0;">' . sprintf( /* translators: %s: user display name */ __( 'Hello %s,', 'ffcertificate' ), '{{user_name}}' ) . '</p>'
		. '<div style="background: #eaf2fa; padding: 20px; border-radius: 8px; margin: 20px 0; border-left: 4px solid #2271b1;">'
		. '<p style="margin: 0;">{{reason}}</p>'
		. '</div>'
		. '<p style="margin: 0 0 15px 0;">' . __( 'Please check the groups you belong to on your dashboard, and leave or join groups so they match the ones you take part in.', 'ffcertificate' ) . '</p>'
		. '{{dashboard_button}}',
);
