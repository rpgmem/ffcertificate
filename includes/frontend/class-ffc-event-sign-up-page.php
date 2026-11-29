<?php
/**
 * EventSignUpPage
 *
 * The page a phone opens from a terminal's on-site sign-up code when the
 * certificate form sits on no page of its own (#3005).
 *
 * @package FreeFormCertificate\Frontend
 * @since 7.0.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Frontend;

use FreeFormCertificate\Core\ManagedPages;
use FreeFormCertificate\Core\NoCache;
use FreeFormCertificate\Core\Notice;
use FreeFormCertificate\Core\RequestInput;
use FreeFormCertificate\Core\ShortcodePage;
use FreeFormCertificate\Core\TerminalJoinPass;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One managed page for every form: `[ffc_event_sign_up]` draws the form the
 * terminal's join pass names, and nothing without one.
 *
 * A form meant to be filled in only at the event usually has no page, and
 * on-site sign-up sent the phone to the page embedding the form, so such a
 * form offered no sign-up. A page of the plugin's own, inside the theme, keeps
 * the form's scripts on WordPress's own path; a form that has a page of its
 * own keeps sending the phone there, since that page may carry the school's
 * text and look.
 */
final class EventSignUpPage {

	/** Shortcode the page hosts. */
	public const TAG = 'ffc_event_sign_up';

	/** Slug the page is created at. */
	public const SLUG = 'event-sign-up';

	/** Option holding the page id. */
	public const OPTION = 'ffc_event_sign_up_page_id';

	/**
	 * Register the shortcode and keep the page out of search and caches.
	 *
	 * `wp_robots` and `wp_sitemaps_posts_query_args` at the default priority:
	 * nothing of the plugin's runs on them later. `template_redirect` at 10:
	 * the queried page is known and nothing has been sent yet.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_shortcode( self::TAG, array( self::class, 'render' ) );
		add_filter( 'wp_robots', array( self::class, 'robots' ) );
		add_filter( 'wp_sitemaps_posts_query_args', array( self::class, 'sitemap_args' ), 10, 2 );
		add_action( 'template_redirect', array( self::class, 'no_cache' ) );
	}

	/**
	 * Where the phone signs up for a form: the published page that embeds it,
	 * otherwise this page, made the first time it is needed and again when
	 * it was deleted or unpublished. '' when no page could be made.
	 *
	 * @param int $form_id Certificate form id.
	 * @return string
	 */
	public static function url_for( int $form_id ): string {
		$own = ShortcodePage::url( 'ffc_form', $form_id );
		return '' !== $own ? $own : self::url();
	}

	/**
	 * The page's address, making the page when it is missing.
	 *
	 * @return string
	 */
	public static function url(): string {
		$page_id = self::page_id();
		if ( 0 === $page_id ) {
			$page_id = ManagedPages::ensure( self::SLUG, __( 'Event Sign-up', 'ffcertificate' ), '[' . self::TAG . ']' );
			if ( $page_id <= 0 ) {
				return '';
			}
			update_option( 'ffc_event_sign_up_page_id', $page_id, false );
		}
		$url = get_permalink( $page_id );
		return is_string( $url ) ? $url : '';
	}

	/**
	 * The page's id while it is published and hosts the shortcode, or 0.
	 *
	 * @return int
	 */
	public static function page_id(): int {
		$page_id = (int) get_option( self::OPTION, 0 );
		if ( $page_id <= 0 || 'publish' !== get_post_status( $page_id ) ) {
			return 0;
		}
		return has_shortcode( (string) get_post_field( 'post_content', $page_id ), self::TAG ) ? $page_id : 0;
	}

	/**
	 * The shortcode: the form the pass names, or a notice.
	 *
	 * @param array<string, mixed>|string $atts Unused.
	 * @return string
	 */
	public static function render( $atts = array() ): string {
		unset( $atts );
		$pass    = RequestInput::get_get_string( TerminalJoinPass::QUERY_VAR );
		$form_id = '' !== $pass ? TerminalJoinPass::form_of( $pass, time() ) : 0;
		if ( $form_id <= 0 ) {
			$message = '' !== $pass
				? __( 'This sign-up link expired. Read the code on the event\'s terminal again.', 'ffcertificate' )
				: __( 'This sign-up opens from the code on the event\'s terminal: read it with your phone\'s camera.', 'ffcertificate' );
			return '<div class="ffc-shortcode">' . Notice::render( 'info', 'qr', $message ) . '</div>';
		}
		return do_shortcode( '[ffc_form id="' . $form_id . '"]' );
	}

	/**
	 * Keep the page out of search indexes.
	 *
	 * @param array<string, mixed> $robots Directives.
	 * @return array<string, mixed>
	 */
	public static function robots( array $robots ): array {
		if ( self::is_current() ) {
			$robots['noindex']  = true;
			$robots['nofollow'] = true;
		}
		return $robots;
	}

	/**
	 * Keep the page out of the WordPress sitemap.
	 *
	 * @param array<string, mixed> $args      Query arguments.
	 * @param string               $post_type Post type of the sitemap.
	 * @return array<string, mixed>
	 */
	public static function sitemap_args( array $args, string $post_type ): array {
		$page_id = 'page' === $post_type ? (int) get_option( self::OPTION, 0 ) : 0;
		if ( $page_id > 0 ) {
			$excluded             = isset( $args['post__not_in'] ) && is_array( $args['post__not_in'] ) ? $args['post__not_in'] : array();
			$excluded[]           = $page_id;
			$args['post__not_in'] = $excluded;
		}
		return $args;
	}

	/**
	 * Never a stored copy: every pass is different, and a cached page would
	 * hand one person's pass to the next.
	 *
	 * @return void
	 */
	public static function no_cache(): void {
		if ( self::is_current() ) {
			NoCache::send( 'event sign-up' );
		}
	}

	/**
	 * Whether the request is for this page.
	 *
	 * @return bool
	 */
	private static function is_current(): bool {
		$page_id = (int) get_option( self::OPTION, 0 );
		return $page_id > 0 && is_page( $page_id );
	}
}
