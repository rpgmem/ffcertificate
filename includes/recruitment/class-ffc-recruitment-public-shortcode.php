<?php
/**
 * Recruitment Public Shortcode
 *
 * Renders `[ffc_recruitment_queue notice="EDITAL-2026-01" adjutancy="..."]`
 * server-side, fully public (no login required, per §8 of the
 * implementation plan).
 *
 * Without `notice=` it renders a selector of the published notices and the
 * listing of the one chosen (`?notice=CODE`); `list="preliminary|definitive"`
 * narrows the selector, and with a fixed notice refuses one whose status does
 * not publish that list (#1646).
 *
 * Notice-status branching:
 *
 *   - `draft`       → error message "Notice not yet published.";
 *   - `preliminary` → warning-only render — "This list is under review";
 *                     no listing exposed (preview rows never render publicly).
 *   - `definitive` → two-section layout (waiting / called) of the
 *                     `list_type='definitive'` rows; no banner.
 *   - `closed`      → same listing + a "Notice closed" banner.
 *
 * Column visibility is per-notice via `notice.public_columns_config`
 * (JSON). `rank` and `name` are mandatory; `status` / `pcd_badge` /
 * `date_to_assume` default on; `score` / `cpf_masked` / `rf_masked` /
 * `email_masked` are opt-in.
 *
 * Abuse protection (§8.3, §15):
 *
 *   - Server-side transient cache keyed by (notice, adjutancy filter, page),
 *     TTL from `RecruitmentSettings::public_cache_seconds` (default 60s).
 *   - Per-IP rate limit from
 *     `RecruitmentSettings::public_rate_limit_per_minute` (default 30).
 *     Implemented as a transient counter keyed by `IP|YYYY-mm-dd-HH-MM`.
 *
 * Sort (both sections): `(rank ASC, candidate_id ASC)` — same tie-break
 * as the §3 convention.
 *
 * This class is the public-facing facade: it owns shortcode registration,
 * the transient cache, per-IP rate limiting, and the top-level
 * orchestration in {@see self::render_uncached()}. All HTML-fragment
 * rendering (sections, rows, filter bar, badges, formatters, message
 * blocks) is delegated to {@see RecruitmentPublicShortcodeRenderer} —
 * a stateless helper class extracted in S7 of #141 to keep this facade
 * focused on caching/abuse-protection concerns.
 *
 * @package FreeFormCertificate\Recruitment
 * @since   6.0.0
 */

declare(strict_types=1);

namespace FreeFormCertificate\Recruitment;

use FreeFormCertificate\Core\RequestInput;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Public-facing shortcode renderer.
 *
 * @phpstan-import-type CandidateRow      from RecruitmentCandidateReader
 * @phpstan-import-type ClassificationRow from RecruitmentClassificationRepository
 * @phpstan-import-type NoticeRow         from RecruitmentNoticeReader
 */
final class RecruitmentPublicShortcode {

	/**
	 * Query arguments that choose a view of the list rather than the page
	 * itself (#3124): a page of either list, a typed name, a subscription or
	 * adjutancy filter, and the notice picked in the selector.
	 */
	public const VIEW_PARAMS = array( 'page_top', 'page_bottom', 'q', 'subscription', 'adjutancy', self::NOTICE_PARAM );

	/** Tag registered with `add_shortcode`. */
	public const SHORTCODE_TAG = 'ffc_recruitment_queue';

	/**
	 * Values the `list=` attribute accepts. Each names the notice status
	 * that publishes that list; `closed` also shows the definitive list
	 * (#1646).
	 */
	public const LIST_TYPES = array( 'preliminary', 'definitive' );

	/**
	 * Query parameter that carries the notice chosen in the selector.
	 */
	public const NOTICE_PARAM = 'notice';

	/** Cache transient key prefix (matches `uninstall.php` cleanup). */
	private const CACHE_PREFIX = 'ffc_recruitment_public_cache_';

	/**
	 * Highest page of either section a render is cached for (#2694).
	 *
	 * The page numbers come from the address, so without a bound every
	 * number a visitor types is cached for the TTL as its own entry.
	 */
	private const MAX_CACHED_PAGE = 20;

	/** Rate-limit transient key prefix. */
	private const RATE_PREFIX = 'ffc_recruitment_public_rate_';

	/**
	 * Cache-version domain for this listing, resolved through the shared
	 * {@see \FreeFormCertificate\Core\CacheVersion} helper. The version is
	 * bumped by {@see self::invalidate_public_cache()} on every admin write
	 * that affects the public listing and folded into the cache_key hash, so
	 * a single increment atomically retires every existing transient (the
	 * keys simply no longer match anything looked up after the bump). The
	 * helper maps this domain to the pre-existing `ffc_recruitment_public_cache_version`
	 * option, so behaviour is unchanged.
	 */
	private const CACHE_VERSION_DOMAIN = 'recruitment_public';

	/**
	 * Whether this request already bumped the cache version (#2245).
	 *
	 * @var bool
	 */
	private static bool $bumped_this_request = false;

	/**
	 * Whether a later write in this request still owes a bump at shutdown.
	 *
	 * @var bool
	 */
	private static bool $bump_pending = false;

	/**
	 * Register the shortcode.
	 *
	 * Hooked from {@see RecruitmentLoader::init()} on `init` (priority 10:
	 * canonical hook for `add_shortcode` registration).
	 *
	 * @return void
	 */
	public static function register(): void {
		add_shortcode( self::SHORTCODE_TAG, array( self::class, 'render' ) );
		add_action( self::CACHE_DIRTY_ACTION, array( self::class, 'invalidate_public_cache' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'maybe_enqueue_early' ) );
		// `wp_robots` fires inside `wp_head`, before the shortcode renders, so
		// the decision reads the queried post (default priority: nothing here
		// depends on another filter's answer).
		add_filter( 'wp_robots', array( self::class, 'robots' ) );
	}

	/**
	 * Keep the list's views out of search results (#3124).
	 *
	 * Every page of each list, every filter and every typed name is an
	 * address of its own, so a crawler that follows them loads the notice
	 * page hundreds of times, each render a query, for content the page
	 * without arguments already offers. A request that carries one of
	 * {@see self::VIEW_PARAMS} on a post with the shortcode answers
	 * `noindex, follow`; the page itself stays indexable. The canonical needs
	 * nothing: WordPress's `wp_get_canonical_url()` is the permalink, without
	 * these arguments.
	 *
	 * Like {@see self::maybe_enqueue_early()}, it sees only the queried
	 * post's content, not a shortcode in a widget or a template part.
	 *
	 * @param array<string, bool|string> $robots Directives from `wp_robots`.
	 * @return array<string, bool|string>
	 */
	public static function robots( array $robots ): array {
		$post = get_post();
		if ( ! $post instanceof \WP_Post || ! has_shortcode( (string) $post->post_content, self::SHORTCODE_TAG ) ) {
			return $robots;
		}

		foreach ( self::VIEW_PARAMS as $param ) {
			if ( '' !== RequestInput::get_get_string( $param ) ) {
				$robots['noindex'] = true;
				$robots['follow']  = true;
				unset( $robots['index'] );
				return $robots;
			}
		}

		return $robots;
	}

	/**
	 * Enqueue the public CSS from `wp_enqueue_scripts` when the queried post
	 * carries the shortcode, so the `<link>` lands in `<head>`.
	 *
	 * {@see self::render()} enqueues too, but it runs inside `the_content` —
	 * after `wp_head` has already been printed — so the stylesheet is emitted
	 * in the footer and there is a window in which the badges are painted
	 * without it. That window was invisible while every badge carried its whole
	 * appearance in a `style` attribute; #1193 moved the shape into a class, so
	 * it is not invisible any more.
	 *
	 * This does not replace the late enqueue and must not: `has_shortcode()`
	 * only reads the queried post's content, so a shortcode inside a widget, a
	 * block template or a theme part is invisible here. The two together are
	 * "head when we can see it, footer when we cannot".
	 *
	 * Hooked on `wp_enqueue_scripts` (default priority) — the canonical hook
	 * for frontend assets, and the last one that still runs before `wp_head`
	 * prints the styles.
	 *
	 * @return void
	 */
	public static function maybe_enqueue_early(): void {
		if ( is_admin() ) {
			return;
		}

		$post = get_post();
		if ( ! $post instanceof \WP_Post ) {
			return;
		}

		if ( ! has_shortcode( (string) $post->post_content, self::SHORTCODE_TAG ) ) {
			return;
		}

		self::enqueue_public_css();
	}

	/**
	 * Shortcode callback. Always returns HTML (never null) — error/empty
	 * states are themselves rendered as user-facing messages.
	 *
	 * @param array<string|int, mixed>|string $atts Raw shortcode attributes.
	 * @return string
	 */
	public static function render( $atts = array() ): string {
		// Always enqueue the CSS — even error short-circuits render
		// styled message blocks and need the scoped rules.
		self::enqueue_public_css();

		$atts = shortcode_atts(
			array(
				'notice'    => '',
				'adjutancy' => '',
				'list'      => '',
			),
			is_array( $atts ) ? $atts : array(),
			self::SHORTCODE_TAG
		);

		$notice_code = trim( (string) $atts['notice'] );
		$attr_filter = trim( (string) $atts['adjutancy'] );
		$wanted_list = sanitize_key( (string) $atts['list'] );

		if ( '' !== $wanted_list && ! in_array( $wanted_list, self::LIST_TYPES, true ) ) {
			return self::wrap_output( RecruitmentPublicShortcodeRenderer::msg( __( 'The list attribute must be "preliminary" or "definitive".', 'ffcertificate' ), 'error' ) );
		}

		// Without `notice=`, the shortcode offers every published notice in a
		// selector and renders the one the visitor picked (#1646). The pick
		// travels in the query string, so the cache and the rate limit below
		// cover it exactly as they cover a fixed notice.
		$selector = '' === $notice_code;
		if ( $selector ) {
			$notice_code = strtoupper( trim( RequestInput::get_get_string( self::NOTICE_PARAM ) ) );
		}
		$slug_filter = $attr_filter;

		// When the shortcode wasn't called with a fixed adjutancy attribute,
		// honor the per-page filter dropdown (`?adjutancy=foo`). Sanitize
		// to a sane slug shape so a hostile URL doesn't bleed into the
		// repository lookup. The filter UI is suppressed only when the
		// shortcode itself pinned an adjutancy via attribute — selecting
		// a value via the dropdown must still leave the dropdown rendered
		// so visitors can switch back to "All" or pick a different one.
		$filter_locked = '' !== $attr_filter;
		if ( '' === $slug_filter ) {
			$get_filter  = RequestInput::get_get_string( 'adjutancy' );
			$slug_filter = trim( $get_filter );
		}

		// Per-IP rate limit BEFORE cache lookup so cache hits don't bypass
		// the throttle (the abuse vector is hammering the URL, regardless
		// of whether each render is cached).
		if ( ! self::check_rate_limit() ) {
			return self::wrap_output( RecruitmentPublicShortcodeRenderer::msg( __( 'Too many requests. Please try again in a few seconds.', 'ffcertificate' ), 'warning' ) );
		}

		$page_top    = max( 1, RequestInput::get_get_int( 'page_top', 1 ) );
		$page_bottom = max( 1, RequestInput::get_get_int( 'page_bottom', 1 ) );

		$name_query = RequestInput::get_get_string( 'q' );
		$name_query = trim( $name_query );

		$subscription_raw = RequestInput::get_get_key( 'subscription' );
		$subscription     = in_array( $subscription_raw, array( 'pcd', 'geral' ), true ) ? $subscription_raw : '';

		// Only the bounded views are cached (#2694): a typed name and an
		// adjutancy from the address take any value a visitor sends, and so
		// does a page number past the bound, so each would be stored as an
		// entry of its own and fill the options table.
		$cacheable = '' === $name_query
			&& ( $filter_locked || '' === $slug_filter )
			&& $page_top <= self::MAX_CACHED_PAGE
			&& $page_bottom <= self::MAX_CACHED_PAGE;

		$cache_key = self::cache_key( $notice_code, $slug_filter, $page_top, $page_bottom, $filter_locked, $name_query, $subscription, $selector, $wanted_list );
		$cached    = $cacheable ? get_transient( $cache_key ) : false;
		if ( is_string( $cached ) ) {
			return $cached;
		}

		$body = $selector
			? self::render_selector_uncached( $notice_code, $wanted_list, $slug_filter, $page_top, $page_bottom, $filter_locked, $name_query, $subscription )
			: self::render_uncached( $notice_code, $slug_filter, $page_top, $page_bottom, $filter_locked, $name_query, $subscription, $wanted_list );
		$html = self::wrap_output( $body );

		$settings = RecruitmentSettings::all();
		$ttl      = (int) $settings['public_cache_seconds'];
		if ( $cacheable && $ttl > 0 ) {
			set_transient( $cache_key, $html, $ttl );
		}

		return $html;
	}

	/**
	 * Wrap rendered HTML in the scoped container so the dashboard-style
	 * CSS rules apply without leaking into the host theme's other markup.
	 * Every public-facing render — happy path or error short-circuit —
	 * goes through here.
	 *
	 * @param string $body Inner HTML.
	 * @return string
	 */
	private static function wrap_output( string $body ): string {
		return '<div class="ffc-shortcode ffc-recruitment-queue">' . $body . '</div>';
	}

	/**
	 * Enqueue the public-shortcode CSS. Scoped under
	 * `.ffc-recruitment-queue` so it can't leak.
	 *
	 * @return void
	 */
	private static function enqueue_public_css(): void {
		$path = FFC_PLUGIN_DIR . 'assets/css/ffc-recruitment-public.css';
		$ver  = file_exists( $path ) ? (string) filemtime( $path ) : FFC_VERSION;
		// The palette lives in ffc-common.css; on a public page nothing else
		// puts it there (#1126 defeito B). And without the toggle below,
		// `.ffc-dark-mode` never reaches <html> here, so the tokens stay frozen
		// on the light theme — which is what left the notice list light in the
		// 6.24.0 smoke, with every colour already tokenised.
		\FreeFormCertificate\Core\AssetHelper::enqueue_common_style();
		\FreeFormCertificate\Core\AssetHelper::enqueue_dark_mode();

		wp_enqueue_style(
			'ffc-recruitment-public',
			FFC_PLUGIN_URL . 'assets/css/ffc-recruitment-public.css',
			array( 'ffc-common' ),
			$ver
		);

		// The badge colours are hex values the operator picks, so no static
		// sheet can know them. They come from here as generated rules, printed
		// AFTER this handle's file -- which is what makes the operator's choice
		// win with no specificity trick (#1193).
		RecruitmentBadgePalette::attach( 'ffc-recruitment-public' );
	}

	/**
	 * Build the rendered HTML without consulting the transient cache.
	 *
	 * Split out so tests / direct callers can bypass caching without
	 * messing with transients.
	 *
	 * @param string $notice_code   User-supplied notice code.
	 * @param string $slug_filter   User-supplied adjutancy slug filter (may be empty).
	 * @param int    $page_top      1-indexed page for the "Waiting called" section.
	 * @param int    $page_bottom   1-indexed page for the "Called" section.
	 * @param bool   $filter_locked True when the shortcode was called with a fixed
	 *                              `adjutancy=` attribute — the filter UI is then
	 *                              suppressed so callers who pinned the adjutancy
	 *                              cannot be re-routed by URL tampering.
	 * @param string $name_query    Case-insensitive name substring filter (`?q=`);
	 *                              empty means "no name filter".
	 * @param string $subscription  Subscription-type filter (`?subscription=`).
	 *                              Values: '' / 'pcd' / 'geral'. Empty means
	 *                              "no subscription filter".
	 * @param string $wanted_list   `list=` attribute: '' for any, or one of
	 *                              {@see self::LIST_TYPES}. A notice whose
	 *                              status does not publish that list renders
	 *                              a "not published" message instead.
	 * @return string
	 */
	public static function render_uncached( string $notice_code, string $slug_filter, int $page_top, int $page_bottom, bool $filter_locked = false, string $name_query = '', string $subscription = '', string $wanted_list = '' ): string {
		$notice = RecruitmentNoticeReader::get_by_code( $notice_code );
		if ( null === $notice ) {
			return RecruitmentPublicShortcodeRenderer::msg( __( 'Notice not found.', 'ffcertificate' ), 'error' );
		}

		// draft → never expose data publicly.
		if ( 'draft' === $notice->status ) {
			return RecruitmentPublicShortcodeRenderer::msg(
				__( 'This notice is still being prepared. Public data will be available once the preliminary classification is published.', 'ffcertificate' ),
				'info'
			);
		}

		if ( '' !== $wanted_list && self::list_of( (string) $notice->status ) !== $wanted_list ) {
			return RecruitmentPublicShortcodeRenderer::msg(
				'definitive' === $wanted_list
					? __( 'The definitive list for this notice has not been published yet.', 'ffcertificate' )
					: __( 'The preliminary list for this notice is no longer available.', 'ffcertificate' ),
				'info'
			);
		}

		// PCD is health data: a notice that hides the PCD column must not
		// let a visitor list who is PCD through the filter either (#2245).
		if ( ! RecruitmentPublicShortcodeRenderer::parse_columns_config( (string) $notice->public_columns_config )['pcd_badge'] ) {
			$subscription = '';
		}

		// preliminary, definitive, closed → render the listing. The list_type
		// switches between `preview` (preliminary) and `definitive`
		// (definitive/closed); the banner copy at the top differs accordingly.
		$list_type    = 'preliminary' === $notice->status ? 'preview' : 'definitive';
		$adjutancy_id = null;
		if ( '' !== $slug_filter ) {
			$adjutancy = RecruitmentAdjutancyReader::get_by_slug( $slug_filter );
			if ( null === $adjutancy ) {
				return RecruitmentPublicShortcodeRenderer::msg( __( 'Adjutancy not found for this notice.', 'ffcertificate' ), 'error' );
			}
			$attached_ids = RecruitmentNoticeAdjutancyRepository::get_adjutancy_ids_for_notice( (int) $notice->id );
			if ( ! in_array( (int) $adjutancy->id, $attached_ids, true ) ) {
				return RecruitmentPublicShortcodeRenderer::msg( __( 'Adjutancy not found for this notice.', 'ffcertificate' ), 'error' );
			}
			$adjutancy_id = (int) $adjutancy->id;
		}

		$rows = RecruitmentClassificationRepository::get_for_notice(
			(int) $notice->id,
			$list_type,
			$adjutancy_id
		);

		if ( empty( $rows ) ) {
			return RecruitmentPublicShortcodeRenderer::wrap_with_banner(
				$notice,
				RecruitmentPublicShortcodeRenderer::msg( __( 'No candidates classified yet.', 'ffcertificate' ), 'info' )
			);
		}

		// Apply the public name filter (`?q=`) and the subscription
		// filter (`?subscription=`) before splitting into waiting /
		// called sections so pagination counts reflect only the matching
		// subset. Per-row lookups go through the repository's object
		// cache so repeating the candidate fetch in render_row() later
		// is a cache hit rather than a second SELECT. The two filters
		// share a single pass when either is active.
		$has_q   = '' !== $name_query;
		$has_sub = 'pcd' === $subscription || 'geral' === $subscription;
		if ( $has_q || $has_sub ) {
			$needle = $has_q
				? ( function_exists( 'mb_strtolower' ) ? mb_strtolower( $name_query, 'UTF-8' ) : strtolower( $name_query ) )
				: '';
			// Every candidate the filter reads, in one query rather than one
			// per row (#2245).
			$by_id = array();
			foreach ( RecruitmentCandidateReader::get_by_ids( array_map( static fn( $r ) => (int) $r->candidate_id, $rows ) ) as $cand ) {
				$by_id[ (int) $cand->id ] = $cand;
			}
			$rows = array_values(
				array_filter(
					$rows,
					static function ( $row ) use ( $needle, $has_q, $has_sub, $subscription, $by_id ): bool {
						$candidate = $by_id[ (int) $row->candidate_id ] ?? null;
						if ( null === $candidate ) {
							return false;
						}
						if ( $has_q ) {
							$name = (string) ( $candidate->name ?? '' );
							$hay  = function_exists( 'mb_strtolower' )
								? mb_strtolower( $name, 'UTF-8' )
								: strtolower( $name );
							if ( false === strpos( $hay, $needle ) ) {
								return false;
							}
						}
						if ( $has_sub ) {
							// PCD is the row's, per notice (#2245); a hash
							// neither salt recognises falls into GERAL, as
							// on the badge.
							$is_pcd       = RecruitmentPcdHasher::row_is_pcd( $row );
							$row_sub_type = $is_pcd ? 'pcd' : 'geral';
							if ( $row_sub_type !== $subscription ) {
								return false;
							}
						}
						return true;
					}
				)
			);
		}

		if ( empty( $rows ) ) {
			$body = RecruitmentPublicShortcodeRenderer::render_filters_bar( $notice, $filter_locked, $name_query, $subscription )
				. RecruitmentPublicShortcodeRenderer::msg( __( 'No matches for the current search.', 'ffcertificate' ), 'info' );
			return RecruitmentPublicShortcodeRenderer::wrap_with_banner( $notice, $body );
		}

		$columns = RecruitmentPublicShortcodeRenderer::parse_columns_config( $notice->public_columns_config );

		$empty_rows  = array();
		$called_rows = array();
		foreach ( $rows as $row ) {
			if ( 'empty' === $row->status ) {
				$empty_rows[] = $row;
			} else {
				$called_rows[] = $row;
			}
		}

		// "Called" rows render newest-first (highest rank at the top of
		// page 1) so the most recently-called candidates land on the
		// landing page without forcing a paginate-to-end. The repository
		// returns rows in `(rank ASC, candidate_id ASC)` per §3, so a
		// straight reverse is sufficient — no resort needed.
		$called_rows = array_reverse( $called_rows );

		$settings  = RecruitmentSettings::all();
		$page_size = (int) $settings['public_default_page_size'];

		$filters_bar = RecruitmentPublicShortcodeRenderer::render_filters_bar( $notice, $filter_locked, $name_query, $subscription );

		$top_section    = RecruitmentPublicShortcodeRenderer::render_section(
			__( 'Waiting called', 'ffcertificate' ),
			$empty_rows,
			$columns,
			false,
			$page_top,
			$page_size,
			'page_top'
		);
		$bottom_section = RecruitmentPublicShortcodeRenderer::render_section(
			__( 'Called', 'ffcertificate' ),
			$called_rows,
			$columns,
			true,
			$page_bottom,
			$page_size,
			'page_bottom'
		);

		// The card is the outer `.ffc-recruitment-queue` of wrap_output();
		// a second one here drew a box inside the box (#2486).
		$body = '<div class="ffc-recruitment-lists">'
			. $filters_bar
			. $top_section
			. $bottom_section
			. '</div>';

		return RecruitmentPublicShortcodeRenderer::wrap_with_banner( $notice, $body );
	}

	/**
	 * Selector mode: a picker of the published notices, and the listing of the
	 * one chosen (#1646).
	 *
	 * Only notices in `preliminary` or `definitive` are offered (narrowed by
	 * `list=`); `draft` and `closed` are not. A requested code outside that
	 * set is ignored, so a hand-written `?notice=` cannot reach a draft or a
	 * notice the shortcode filters out. With exactly one notice on offer it
	 * opens directly and the picker is not drawn.
	 *
	 * @param string $requested     Code from `?notice=` ('' when none).
	 * @param string $wanted_list   `list=` attribute ('' for both).
	 * @param string $slug_filter   Adjutancy slug filter.
	 * @param int    $page_top      Page of the "Waiting called" section.
	 * @param int    $page_bottom   Page of the "Called" section.
	 * @param bool   $filter_locked Whether the shortcode pinned the adjutancy.
	 * @param string $name_query    Name filter.
	 * @param string $subscription  Subscription filter.
	 * @return string
	 */
	public static function render_selector_uncached( string $requested, string $wanted_list, string $slug_filter, int $page_top, int $page_bottom, bool $filter_locked = false, string $name_query = '', string $subscription = '' ): string {
		$notices = self::selectable_notices( $wanted_list );
		if ( array() === $notices ) {
			return RecruitmentPublicShortcodeRenderer::msg( __( 'No notices are published yet.', 'ffcertificate' ), 'info' );
		}

		$codes    = array_map( static fn( $notice ): string => strtoupper( (string) $notice->code ), $notices );
		$selected = in_array( $requested, $codes, true ) ? $requested : '';
		if ( '' === $selected && 1 === count( $codes ) ) {
			$selected = $codes[0];
		}

		$picker = count( $codes ) > 1 ? RecruitmentPublicShortcodeRenderer::render_notice_picker( $notices, $selected ) : '';
		if ( '' === $selected ) {
			return $picker . RecruitmentPublicShortcodeRenderer::msg( __( 'Select a notice to see its classification.', 'ffcertificate' ), 'info' );
		}

		return $picker . self::render_uncached( $selected, $slug_filter, $page_top, $page_bottom, $filter_locked, $name_query, $subscription, $wanted_list );
	}

	/**
	 * Notices the selector offers, newest first.
	 *
	 * @param string $wanted_list `list=` attribute ('' for both lists).
	 * @return list<NoticeRow>
	 */
	public static function selectable_notices( string $wanted_list ): array {
		$statuses = '' === $wanted_list ? self::LIST_TYPES : array( $wanted_list );

		return array_values(
			array_filter(
				RecruitmentNoticeReader::get_all(),
				static fn( $notice ): bool => in_array( (string) $notice->status, $statuses, true )
			)
		);
	}

	/**
	 * Which public list a notice status shows: `preliminary` shows the
	 * preliminary list, `definitive` and `closed` the definitive one.
	 *
	 * @param string $status Notice status.
	 * @return string One of {@see self::LIST_TYPES}, or '' for `draft`.
	 */
	public static function list_of( string $status ): string {
		if ( 'preliminary' === $status ) {
			return 'preliminary';
		}
		return in_array( $status, array( 'definitive', 'closed' ), true ) ? 'definitive' : '';
	}

	/**
	 * Build the cache-key for a given (notice, adjutancy filter, page) tuple.
	 *
	 * @param string $notice_code   Notice code (case-preserved input).
	 * @param string $slug_filter   Adjutancy slug filter ('' when no filter).
	 * @param int    $page_top      1-indexed page for the "Waiting called" section.
	 * @param int    $page_bottom   1-indexed page for the "Called" section.
	 * @param bool   $filter_locked Whether the shortcode pinned the adjutancy
	 *                              via attribute (filter UI is suppressed).
	 * @param string $name_query    Lowercased name-search filter ('' when none).
	 * @param string $subscription  Subscription-type filter ('' / 'pcd' / 'geral').
	 * @param bool   $selector      Whether the shortcode runs in selector mode.
	 * @param string $wanted_list   `list=` attribute ('' for both).
	 * @return string Transient key (under WP's 172-char limit).
	 */
	private static function cache_key( string $notice_code, string $slug_filter, int $page_top, int $page_bottom, bool $filter_locked = false, string $name_query = '', string $subscription = '', bool $selector = false, string $wanted_list = '' ): string {
		$version = \FreeFormCertificate\Core\CacheVersion::current( self::CACHE_VERSION_DOMAIN );
		return self::CACHE_PREFIX . md5(
			strtoupper( $notice_code ) . '|' . $slug_filter . '|' . $page_top . '|' . $page_bottom . '|' . ( $filter_locked ? '1' : '0' ) . '|' . strtolower( $name_query ) . '|s:' . $subscription . '|m:' . ( $selector ? 'sel' : 'fix' ) . '|l:' . $wanted_list . '|v' . $version
		);
	}

	/**
	 * Action hook fired by repositories whenever data the public listing
	 * renders is mutated (notices, classifications, candidates,
	 * adjutancies, calls, notice↔adjutancy attachments). The shortcode
	 * subscribes via {@see self::register()} so a single hook firing
	 * invalidates every cached render without each repository having
	 * to reach into the shortcode class directly.
	 */
	public const CACHE_DIRTY_ACTION = 'ffc_recruitment_public_cache_dirty';

	/**
	 * Invalidate every cached public-shortcode render in one shot.
	 *
	 * Bumps a monotonic version counter folded into {@see self::cache_key()};
	 * every transient written under the previous version is implicitly
	 * orphaned (lookups under the new version miss and re-render fresh).
	 * The orphaned transients still expire under their own TTL — no
	 * sweep needed.
	 *
	 * Wired to {@see self::CACHE_DIRTY_ACTION} from {@see self::register()}.
	 *
	 * @return void
	 */
	public static function invalidate_public_cache(): void {
		// An import or a bulk call fires this once per row (#2245). The first
		// write bumps at once, so a render later in the same request misses;
		// the rest only mark the request dirty, and one more bump at shutdown
		// retires whatever was cached in between. Two bumps per request, not
		// one per row.
		if ( ! self::$bumped_this_request ) {
			self::$bumped_this_request = true;
			\FreeFormCertificate\Core\CacheVersion::bump( self::CACHE_VERSION_DOMAIN );
			return;
		}
		if ( ! self::$bump_pending ) {
			self::$bump_pending = true;
			add_action( 'shutdown', array( self::class, 'flush_pending_bump' ), 10 );
		}
	}

	/**
	 * The deferred bump of a request that wrote more than once.
	 *
	 * @return void
	 */
	public static function flush_pending_bump(): void {
		if ( self::$bump_pending ) {
			self::$bump_pending = false;
			\FreeFormCertificate\Core\CacheVersion::bump( self::CACHE_VERSION_DOMAIN );
		}
	}

	/**
	 * Forget this request's bumps. For tests, which run many "requests" in
	 * one process.
	 *
	 * @return void
	 */
	public static function reset_bump_state(): void {
		self::$bumped_this_request = false;
		self::$bump_pending        = false;
	}

	/**
	 * Per-IP rate limit. Returns true when the request should be served.
	 *
	 * Uses a per-minute transient counter keyed by the client IP. Falls
	 * open (returns true) when the IP can't be determined or the rate
	 * limit setting is 0 (disabled).
	 *
	 * @return bool
	 */
	private static function check_rate_limit(): bool {
		$settings = RecruitmentSettings::all();
		$limit    = (int) $settings['public_rate_limit_per_minute'];
		if ( $limit <= 0 ) {
			return true;
		}

		// Consolidated onto the shared resolver (#927 / #931). Resolves through
		// `RequestInput::get_user_ip()` so this throttle follows the one global
		// IP-resolution policy (the `legacy`/`secure` admin toggle, secure
		// recommended) exactly like every other public entry point — no bespoke
		// per-module IP handling. The resolver never returns '' (its sentinel is
		// `'0.0.0.0'`), so an unidentifiable caller shares one bucket
		// (fail-closed) instead of being waved through (the former fail-open,
		// #927 D3).
		$ip = \FreeFormCertificate\Core\RequestInput::get_user_ip();

		$bucket = gmdate( 'Y-m-d-H-i' );
		$key    = self::RATE_PREFIX . md5( \FreeFormCertificate\Core\IpAddress::fingerprint( $ip ) . '|' . $bucket );

		$count = get_transient( $key );
		$count = is_int( $count ) ? $count : 0;

		if ( $count >= $limit ) {
			return false;
		}

		set_transient( $key, $count + 1, MINUTE_IN_SECONDS );
		return true;
	}
}
