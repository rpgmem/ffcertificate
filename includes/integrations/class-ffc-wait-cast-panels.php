<?php
/**
 * WaitCast panel messages.
 *
 * @package FreeFormCertificate\Integrations
 * @since 7.2.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Integrations;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Puts an announcement on WaitCast's panels (#3181), through the two filters
 * WaitCast answers (its `docs/panel-messages.md`). No class of WaitCast is
 * named: without it the filters return the `null` passed in, and the screen
 * offers nothing.
 *
 * A panel is a public screen, so the text carries no personal value: every
 * token but `{{site_name}}` is removed before it leaves, and WaitCast makes
 * it plain text and cuts it to its own lengths.
 */
final class WaitCastPanels {

	/**
	 * The contract version this class speaks.
	 */
	public const API = 1;

	/**
	 * The filter that lists the panels.
	 */
	public const PANELS_FILTER = 'waitcast_panel_message_panels';

	/**
	 * The filter that sends a message.
	 */
	public const SEND_FILTER = 'waitcast_send_panel_message';

	/**
	 * Who sends, as WaitCast stores it.
	 */
	public const SOURCE = 'ffc';

	/**
	 * Minutes on screen when the operator changes nothing.
	 */
	public const DEFAULT_MINUTES = 10;

	/**
	 * The panels the current user may send to, or null when WaitCast is not
	 * active or speaks another version.
	 *
	 * @return list<array{id: int, label: string, location: string}>|null
	 */
	public static function panels(): ?array {
		$answer = apply_filters( self::PANELS_FILTER, null ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- WaitCast's own filter, which it answers; the name is its contract, not ours.
		if ( ! is_array( $answer ) || self::API !== ( $answer['api'] ?? null ) || ! is_array( $answer['panels'] ?? null ) ) {
			return null;
		}
		$panels = array();
		foreach ( $answer['panels'] as $panel ) {
			if ( ! is_array( $panel ) || ! is_int( $panel['id'] ?? null ) ) {
				continue;
			}
			$panels[] = array(
				'id'       => $panel['id'],
				'label'    => is_string( $panel['label'] ?? null ) ? $panel['label'] : '',
				'location' => is_string( $panel['location'] ?? null ) ? $panel['location'] : '',
			);
		}
		return $panels;
	}

	/**
	 * Send an announcement's subject and text to panels.
	 *
	 * @param array<int, int> $panel_ids Panel ids.
	 * @param string          $subject   The e-mail subject, tokens allowed.
	 * @param string          $body      The e-mail body, HTML and tokens allowed.
	 * @param int             $minutes   Minutes on screen.
	 * @return int|\WP_Error How many panels took it.
	 */
	public static function send( array $panel_ids, string $subject, string $body, int $minutes ) {
		$answer = apply_filters(
			self::SEND_FILTER, // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- WaitCast's own filter, which it answers; the name is its contract, not ours.
			null,
			array(
				'panels'  => array_values( array_map( 'intval', $panel_ids ) ),
				'title'   => self::text( $subject ),
				'body'    => self::text( $body ),
				'minutes' => $minutes,
				'source'  => self::SOURCE,
			)
		);
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		if ( ! is_array( $answer ) ) {
			return new \WP_Error( 'ffc_waitcast_missing', __( 'WaitCast did not answer, so nothing went to the panels.', 'ffcertificate' ) );
		}
		return count( $answer );
	}

	/**
	 * A text as a panel may show it: the site's name kept, every other token
	 * removed, no markup, one space for any run of blanks.
	 *
	 * @param string $text The template.
	 * @return string
	 */
	public static function text( string $text ): string {
		$text = str_replace( '{{site_name}}', (string) get_bloginfo( 'name' ), $text );
		$text = (string) preg_replace( '/\{\{\s*[a-z0-9_]+\s*\}\}/i', '', $text );
		$text = wp_strip_all_tags( $text );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}
}
