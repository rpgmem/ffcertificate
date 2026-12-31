<?php
/**
 * AudienceOperatorAccessMailer
 *
 * Sends whoever booked an event its operator access (#3361).
 *
 * @package FreeFormCertificate\Audience
 * @since 7.10.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Audience;

use FreeFormCertificate\Core\ActivityLog;
use FreeFormCertificate\Core\DateFormatter;
use FreeFormCertificate\Core\EmailSource;
use FreeFormCertificate\Core\EmailTemplates;
use FreeFormCertificate\Core\SettingsReader;
use FreeFormCertificate\Core\TokenResolver;
use FreeFormCertificate\Scheduling\SchedulingMailer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Issues a key and mails its link and code to the event's owner.
 *
 * @since 7.10.0
 */
final class AudienceOperatorAccessMailer {

	/**
	 * Query argument naming the event on the operator page.
	 */
	public const QUERY_EVENT = 'ffc_event';

	/**
	 * Query argument carrying the key.
	 */
	public const QUERY_KEY = 'ffc_event_key';

	/**
	 * Wire the e-mail sent when an event is booked.
	 *
	 * @return void
	 */
	public static function init(): void {
		// After the participants' e-mails (10) and the app push (20): the
		// owner's access is the last thing a new booking announces.
		add_action( 'ffc_audience_booking_created', array( __CLASS__, 'on_created' ), 30 );
	}

	/**
	 * Send the access of an event just booked, once, from its lead booking,
	 * and only for an event that issues certificates.
	 *
	 * @param int $booking_id Booking ID.
	 * @return void
	 */
	public static function on_created( int $booking_id ): void {
		$booking = AudienceBookingReader::get_by_id( $booking_id );
		if ( null === $booking || ! AudienceOperatorAccess::is_lead( $booking ) ) {
			return;
		}
		if ( ! AudiencePostEventForm::is_form( AudiencePostEventForm::settings( $booking )['form_id'] ) ) {
			return;
		}

		self::send( $booking, time() );
	}

	/**
	 * The operator page: the page that holds the Public Operator Access.
	 *
	 * @return string '' when none is set.
	 */
	public static function page_url(): string {
		return (string) SettingsReader::get( 'csv_download_page_url', '' );
	}

	/**
	 * Issue a new key and mail it to the event's owner. Any earlier link
	 * stops working.
	 *
	 * @param object $lead Lead booking.
	 * @param int    $now  Unix time.
	 * @return true|\WP_Error `no_page`, `no_email`, `expired`, `not_saved` or `send_failed`.
	 */
	public static function send( object $lead, int $now ) {
		$page = self::page_url();
		if ( '' === $page ) {
			return new \WP_Error( 'no_page', __( 'No operator page is set: put its address in Settings → General.', 'ffcertificate' ) );
		}

		$owner = get_userdata( (int) ( $lead->created_by ?? 0 ) );
		if ( false === $owner || ! is_email( (string) $owner->user_email ) ) {
			return new \WP_Error( 'no_email', __( 'Whoever booked the event has no valid e-mail address.', 'ffcertificate' ) );
		}

		$expires = AudienceOperatorAccess::expires_at( $lead );
		if ( $expires <= $now ) {
			return new \WP_Error( 'expired', __( 'The event\'s operator access has already ended.', 'ffcertificate' ) );
		}

		$key = AudienceOperatorAccess::issue( $lead );
		if ( '' === $key ) {
			return new \WP_Error( 'not_saved', __( 'The access could not be saved.', 'ffcertificate' ) );
		}

		$lead_id = (int) ( $lead->id ?? 0 );
		$link    = add_query_arg(
			array(
				self::QUERY_EVENT => $lead_id,
				self::QUERY_KEY   => $key,
			),
			$page
		);

		$plain                      = array(
			'{{user_name}}'             => (string) $owner->display_name,
			'{{event_title}}'           => (string) ( $lead->description ?? '' ),
			'{{event_schedule}}'        => AudienceOperatorAccess::schedule( $lead ),
			'{{operator_code}}'         => AudienceOperatorAccess::code( $key ),
			'{{operator_link_expires}}' => DateFormatter::format_datetime( $expires ),
			'{{site_name}}'             => (string) get_bloginfo( 'name' ),
		);
		$html                       = array_map( 'esc_html', $plain );
		$html['{{operator_link}}']  = esc_url( $link );
		$plain['{{operator_link}}'] = $link;

		// A new access also replaces the fixed check-in codes (#3372), so an
		// image that leaked stops working with the link that went with it.
		$spaces                  = AudienceFixedCheckinQr::replace( $lead );
		$html['{{checkin_qr}}']  = AudienceFixedCheckinQr::email_html( $lead, $spaces );
		$plain['{{checkin_qr}}'] = '';
		$files                   = AudienceFixedCheckinQr::files( $spaces );

		$sent = SchedulingMailer::send(
			(string) $owner->user_email,
			TokenResolver::resolve( EmailTemplates::effective_body( 'audience-operator-access', 'subject' ), $plain ),
			TokenResolver::resolve( EmailTemplates::effective_body( 'audience-operator-access' ), $html ),
			$files,
			true,
			EmailSource::AUDIENCE
		);
		AudienceFixedCheckinQr::delete( $files );
		if ( ! $sent ) {
			return new \WP_Error( 'send_failed', __( 'The e-mail could not be sent.', 'ffcertificate' ) );
		}

		ActivityLog::log(
			'event_operator_access',
			ActivityLog::LEVEL_INFO,
			array(
				'booking_id' => $lead_id,
				'step'       => 'sent',
			),
			get_current_user_id()
		);

		return true;
	}
}
