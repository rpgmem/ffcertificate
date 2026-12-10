<?php
/**
 * AudienceGroupsReviewMail
 *
 * Asks a person to review their audience groups on the dashboard (#3209).
 *
 * @package FreeFormCertificate\Audience
 * @since   7.4.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

use FreeFormCertificate\Core\EmailSource;
use FreeFormCertificate\Core\EmailTemplates;
use FreeFormCertificate\Core\TokenResolver;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One e-mail, one template, several reasons: the reason is a sentence the
 * body carries as the `{{reason}}` token, so a new caller adds a reason
 * rather than a second template.
 */
final class AudienceGroupsReviewMail {

	use \FreeFormCertificate\Core\EmailHelperTrait;

	/**
	 * Template name in the e-mail allowlist.
	 *
	 * @var string
	 */
	public const TEMPLATE = 'audience-groups-review';

	/**
	 * A form offered a group the self-join limit kept the person out of.
	 *
	 * @var string
	 */
	public const REASON_LIMIT = 'limit';

	/**
	 * A hire joined the person to the several groups its subject names (#3211).
	 *
	 * @var string
	 */
	public const REASON_HIRED = 'hired';

	/**
	 * Send the e-mail.
	 *
	 * @param int    $user_id Account.
	 * @param string $reason  One of the REASON_* constants.
	 * @return bool Whether the mail was handed to the transport.
	 */
	public static function send( int $user_id, string $reason ): bool {
		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User || ! is_email( (string) $user->user_email ) ) {
			return false;
		}
		$sentence = self::reason( $reason );
		if ( '' === $sentence ) {
			return false;
		}

		$site_name     = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
		$dashboard_url = get_permalink( (int) get_option( 'ffc_dashboard_page_id' ) );
		$button        = self::ffc_email_button(
			is_string( $dashboard_url ) ? $dashboard_url : '',
			__( 'Review my groups', 'ffcertificate' ),
			array(
				'bg'      => '#2271b1',
				'padding' => '12px 24px',
				'bold'    => true,
			)
		);

		$subject = TokenResolver::resolve(
			EmailTemplates::effective_body( self::TEMPLATE, 'subject' ),
			array( '{{site_name}}' => $site_name )
		);
		$body    = TokenResolver::resolve(
			EmailTemplates::effective_body( self::TEMPLATE, 'body' ),
			array(
				'{{user_name}}'        => esc_html( (string) $user->display_name ),
				'{{reason}}'           => esc_html( $sentence ),
				'{{site_name}}'        => esc_html( $site_name ),
				'{{dashboard_button}}' => $button,
			)
		);

		return self::ffc_send_mail(
			(string) $user->user_email,
			$subject,
			self::ffc_email_document( $body, array( 'recipient' => (string) $user->user_email ) ),
			array(),
			EmailSource::ACCOUNT
		);
	}

	/**
	 * The sentence that says why the person is asked.
	 *
	 * @param string $reason One of the REASON_* constants.
	 * @return string Empty for an unknown reason.
	 */
	public static function reason( string $reason ): string {
		if ( self::REASON_LIMIT === $reason ) {
			return __( 'You chose a group on a form, but you already belong to as many groups as you may join on your own, so you were not added to it.', 'ffcertificate' );
		}
		if ( self::REASON_HIRED === $reason ) {
			return __( 'You were hired, and you were added to every group linked to the position, so some of them may not be yours.', 'ffcertificate' );
		}
		return '';
	}
}
