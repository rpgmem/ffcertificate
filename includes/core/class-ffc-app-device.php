<?php
/**
 * The phone helpers, through Site PWA.
 *
 * @package FreeFormCertificate\Core
 */

declare(strict_types=1);

namespace FreeFormCertificate\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The one place this plugin asks Site PWA for the device library (#3173).
 *
 * Every page of this plugin that reaches the device itself (keeping the
 * screen on, the full screen, reading a QR code with the camera) uses
 * `window.SitePwa`, which Site PWA lends to a page outside its app through
 * the `site_pwa_device` action (rpgmem/site-pwa#251). This plugin keeps no
 * copy of those helpers and no fallback of its own: without Site PWA the
 * projection stays as it is, and the check-in terminal, which cannot work
 * without the camera reader and the screen kept on, is not installable.
 *
 * The hook names live here and nowhere else, as `AppPush` does for the push
 * notifications. The calls spell them as literals, which the prefix sniff
 * and the naming guard read; the constants name them for callers and tests. Every call is an action or a filter, so nothing here needs
 * Site PWA's classes.
 */
final class AppDevice {

	/**
	 * The action that loads the helpers on the current page.
	 */
	public const ACTION = 'site_pwa_device';

	/**
	 * The filter that answers the helpers' contract version, 0 without Site PWA.
	 */
	public const API_FILTER = 'site_pwa_device_api';

	/**
	 * The filter that answers the helpers' files, for an offline worker.
	 */
	public const ASSETS_FILTER = 'site_pwa_device_assets';

	/**
	 * The contract version this plugin was written for: `window.SitePwa.api`.
	 */
	public const API_VERSION = 1;

	/**
	 * Whether Site PWA lends a version of the helpers this plugin speaks.
	 *
	 * @return bool
	 */
	public static function available(): bool {
		return (int) apply_filters( 'site_pwa_device_api', 0 ) >= self::API_VERSION;
	}

	/**
	 * Load the helpers on this page, before its footer scripts. Without
	 * Site PWA the action is not hooked and nothing happens.
	 *
	 * @return void
	 */
	public static function request(): void {
		do_action( 'site_pwa_device' );
	}

	/**
	 * The same-site addresses the helpers load, for a worker that keeps a
	 * page offline: [] without Site PWA.
	 *
	 * @return list<string>
	 */
	public static function assets(): array {
		$urls = apply_filters( 'site_pwa_device_assets', array() );
		if ( ! is_array( $urls ) ) {
			return array();
		}
		return array_values(
			array_filter(
				array_map( 'esc_url_raw', array_filter( $urls, 'is_string' ) ),
				static function ( string $url ): bool {
					return '' !== $url;
				}
			)
		);
	}
}
