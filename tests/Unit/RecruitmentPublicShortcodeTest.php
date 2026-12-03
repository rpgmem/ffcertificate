<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Tests\Support\CallLog;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use FreeFormCertificate\Recruitment\RecruitmentPublicShortcode;

/**
 * Tests for RecruitmentPublicShortcode — pins the §8 status branching
 * (draft = error, preliminary = warning-only, active/closed = listing
 * with optional banner), the missing-attribute / unknown-notice / unknown
 * adjutancy error states, and the cache + rate-limit infrastructure
 * surfaces (without exercising every render permutation — full HTML
 * snapshots land in sprint 13).
 *
 * @covers \FreeFormCertificate\Recruitment\RecruitmentPublicShortcode
 */
class RecruitmentPublicShortcodeTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/** @var Mockery\MockInterface */
	private $wpdb;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		global $wpdb;
		$wpdb         = Mockery::mock( 'wpdb' )->makePartial();
		$wpdb->prefix = 'wp_';
		$this->wpdb   = $wpdb;

		Functions\when( 'wp_enqueue_style' )->justReturn( true );
		// The badge colour block is attached to the sheet's handle (#1193).
		Functions\when( 'wp_add_inline_style' )->justReturn( true );
		Functions\when( '__' )->returnArg();
		Functions\when( '_x' )->returnArg();
		Functions\when( 'esc_html_x' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'wp_cache_get' )->justReturn( false );
		Functions\when( 'wp_cache_set' )->justReturn( true );
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'current_time' )->justReturn( '2026-05-01 10:00:00' );
		Functions\when( 'get_option' )->justReturn( array() );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_key' )->alias( static fn( $k ) => strtolower( (string) $k ) );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'shortcode_atts' )->alias(
			static function ( $defaults, $atts ) {
				return array_merge( $defaults, is_array( $atts ) ? $atts : array() );
			}
		);

		$this->wpdb->shouldReceive( 'prepare' )
			->andReturnUsing( static fn ( $sql ) => $sql )
			->byDefault();
	}

	protected function tearDown(): void {
		$_GET = array();
		Monkey\tearDown();
		parent::tearDown();
	}

	private function notice_stub( string $status, string $code = 'EDITAL-2026-01' ): object {
		return (object) array(
			'id'                    => '5',
			'code'                  => $code,
			'name'                  => 'Test',
			'status'                => $status,
			'opened_at'             => null,
			'closed_at'             => null,
			'was_reopened'          => '0',
			'public_columns_config' => '{"rank":true,"name":true,"status":true,"pcd_badge":false,"date_to_assume":true,"score":false,"cpf_masked":false,"rf_masked":false,"email_masked":false}',
			'created_at'            => '2026-05-01 10:00:00',
			'updated_at'            => '2026-05-01 10:00:00',
		);
	}

	// ==================================================================
	// Selector mode and list= (#1646)
	// ==================================================================

	/**
	 * Stubs the picker template needs, and a clean query string.
	 */
	private function selector_setup( array $get = array() ): void {
		Functions\when( 'esc_html_e' )->alias( static fn( $s ) => print $s );
		Functions\when( 'selected' )->alias(
			static fn( $a, $b = true, $echo = true ) => (string) $a === (string) $b ? ( $echo ? print ' selected="selected"' : ' selected="selected"' ) : ''
		);
		$_GET = $get;
	}

	public function test_render_without_notice_and_nothing_published_says_so(): void {
		$this->selector_setup();
		$this->wpdb->shouldReceive( 'get_results' )->once()->andReturn( array( $this->notice_stub( 'draft' ), $this->notice_stub( 'closed', 'EDITAL-OLD' ) ) );

		$html = RecruitmentPublicShortcode::render( array() );

		$this->assertStringContainsString( 'No notices are published yet.', $html );
		$this->assertStringNotContainsString( '<select', $html );
	}

	public function test_selector_offers_preliminary_and_definitive_only_and_prompts(): void {
		$this->selector_setup();
		$this->wpdb->shouldReceive( 'get_results' )->once()->andReturn(
			array(
				$this->notice_stub( 'definitive', 'EDITAL-02' ),
				$this->notice_stub( 'preliminary', 'EDITAL-01' ),
				$this->notice_stub( 'draft', 'EDITAL-03' ),
				$this->notice_stub( 'closed', 'EDITAL-00' ),
			)
		);
		// Nothing is chosen yet, so no notice is read.
		$this->wpdb->shouldNotReceive( 'get_row' );

		$html = RecruitmentPublicShortcode::render( array() );

		$this->assertStringContainsString( '<select name="notice"', $html );
		$this->assertStringContainsString( 'value="EDITAL-02"', $html );
		$this->assertStringContainsString( 'value="EDITAL-01"', $html );
		$this->assertStringNotContainsString( 'EDITAL-03', $html );
		$this->assertStringNotContainsString( 'EDITAL-00', $html );
		$this->assertStringContainsString( 'Definitive list', $html );
		$this->assertStringContainsString( 'Preliminary list', $html );
		$this->assertStringContainsString( 'Select a notice to see its classification.', $html );
	}

	public function test_selector_renders_the_chosen_notice_below_the_picker(): void {
		$this->selector_setup( array( 'notice' => 'edital-01' ) );
		$this->wpdb->shouldReceive( 'get_results' )->andReturn(
			array( $this->notice_stub( 'definitive', 'EDITAL-02' ), $this->notice_stub( 'preliminary', 'EDITAL-01' ) ),
			array()
		);
		$this->wpdb->shouldReceive( 'get_row' )->once()->andReturn( $this->notice_stub( 'preliminary', 'EDITAL-01' ) );

		$html = RecruitmentPublicShortcode::render( array() );

		$this->assertMatchesRegularExpression( '/value="EDITAL-01" selected="selected"/', $html );
		$this->assertStringContainsString( 'No candidates classified yet.', $html );
		$this->assertStringNotContainsString( 'Select a notice to see', $html );
	}

	public function test_selector_ignores_a_requested_code_it_does_not_offer(): void {
		// A hand-written ?notice= naming a draft must not reach it.
		$this->selector_setup( array( 'notice' => 'EDITAL-03' ) );
		$this->wpdb->shouldReceive( 'get_results' )->once()->andReturn(
			array( $this->notice_stub( 'definitive', 'EDITAL-02' ), $this->notice_stub( 'preliminary', 'EDITAL-01' ) )
		);
		$this->wpdb->shouldNotReceive( 'get_row' );

		$html = RecruitmentPublicShortcode::render( array() );

		$this->assertStringContainsString( 'Select a notice to see its classification.', $html );
	}

	public function test_selector_with_one_notice_opens_it_without_a_picker(): void {
		$this->selector_setup();
		$this->wpdb->shouldReceive( 'get_results' )->andReturn( array( $this->notice_stub( 'definitive', 'EDITAL-02' ) ), array() );
		$this->wpdb->shouldReceive( 'get_row' )->once()->andReturn( $this->notice_stub( 'definitive', 'EDITAL-02' ) );

		$html = RecruitmentPublicShortcode::render( array() );

		$this->assertStringNotContainsString( '<select name="notice"', $html );
		$this->assertStringContainsString( 'No candidates classified yet.', $html );
	}

	public function test_list_attribute_narrows_the_selector(): void {
		$this->selector_setup();
		$this->wpdb->shouldReceive( 'get_results' )->once()->andReturn(
			array(
				$this->notice_stub( 'definitive', 'EDITAL-02' ),
				$this->notice_stub( 'preliminary', 'EDITAL-01' ),
				$this->notice_stub( 'preliminary', 'EDITAL-04' ),
			)
		);

		$html = RecruitmentPublicShortcode::render( array( 'list' => 'preliminary' ) );

		$this->assertStringContainsString( 'value="EDITAL-01"', $html );
		$this->assertStringContainsString( 'value="EDITAL-04"', $html );
		$this->assertStringNotContainsString( 'EDITAL-02', $html );
	}

	public function test_unknown_list_attribute_is_an_error(): void {
		$this->wpdb->shouldNotReceive( 'get_results' );

		$html = RecruitmentPublicShortcode::render( array( 'list' => 'final' ) );

		$this->assertStringContainsString( 'The list attribute must be', $html );
	}

	public function test_fixed_notice_whose_list_is_not_published_says_so(): void {
		$this->wpdb->shouldReceive( 'get_row' )->once()->andReturn( $this->notice_stub( 'preliminary' ) );
		$this->wpdb->shouldNotReceive( 'get_results' );

		$html = RecruitmentPublicShortcode::render_uncached( 'EDITAL-2026-01', '', 1, 1, false, '', '', 'definitive' );

		$this->assertStringContainsString( 'The definitive list for this notice has not been published yet.', $html );
	}

	public function test_fixed_closed_notice_still_matches_the_definitive_list(): void {
		$this->wpdb->shouldReceive( 'get_row' )->once()->andReturn( $this->notice_stub( 'closed' ) );
		$this->wpdb->shouldReceive( 'get_results' )->once()->andReturn( array() );

		$html = RecruitmentPublicShortcode::render_uncached( 'EDITAL-2026-01', '', 1, 1, false, '', '', 'definitive' );

		$this->assertStringContainsString( 'Notice closed.', $html );
	}

	public function test_list_of_maps_every_status(): void {
		$this->assertSame( 'preliminary', RecruitmentPublicShortcode::list_of( 'preliminary' ) );
		$this->assertSame( 'definitive', RecruitmentPublicShortcode::list_of( 'definitive' ) );
		$this->assertSame( 'definitive', RecruitmentPublicShortcode::list_of( 'closed' ) );
		$this->assertSame( '', RecruitmentPublicShortcode::list_of( 'draft' ) );
	}

	public function test_picker_drops_the_listing_filters_and_keeps_other_parameters(): void {
		$this->selector_setup(
			array(
				'page_id'      => '42',
				'notice'       => 'EDITAL-01',
				'adjutancy'    => 'emef',
				'q'            => 'ana',
				'subscription' => 'pcd',
				'page_top'     => '3',
				'page_bottom'  => '2',
			)
		);

		$html = \FreeFormCertificate\Recruitment\RecruitmentPublicShortcodeRenderer::render_notice_picker(
			array( $this->notice_stub( 'preliminary', 'EDITAL-01' ) ),
			'EDITAL-01'
		);

		$this->assertStringContainsString( '<input type="hidden" name="page_id" value="42">', $html );
		foreach ( array( 'adjutancy', 'q', 'subscription', 'page_top', 'page_bottom' ) as $param ) {
			$this->assertStringNotContainsString( 'name="' . $param . '"', $html, $param . ' belongs to the notice being left' );
		}
		$this->assertStringNotContainsString( 'type="hidden" name="notice"', $html );
		// A visible View button instead of submitting on change (#2996).
		$this->assertStringContainsString( '<button type="submit"', $html );
		$this->assertStringNotContainsString( 'onchange', $html );
		$this->assertStringNotContainsString( '<noscript>', $html );
	}

	/**
	 * A view a visitor can vary without bound is rendered fresh and never
	 * stored, so typed values cannot fill the options table (#2694).
	 *
	 * @dataProvider provide_unbounded_views
	 */
	public function test_an_unbounded_view_is_not_cached( array $get ): void {
		$this->selector_setup( $get );
		$this->wpdb->shouldReceive( 'get_row' )->andReturn( null );
		$reads  = CallLog::record( 'get_transient', false );
		$writes = CallLog::record( 'set_transient', true );
		Functions\when( 'get_option' )->justReturn( array( 'public_cache_seconds' => 60 ) );

		RecruitmentPublicShortcode::render( array( 'notice' => 'EDITAL-FAKE' ) );

		$cache = static fn( array $calls ): array => array_values( array_filter( $calls, static fn( array $c ): bool => 0 === strpos( (string) $c[0], 'ffc_recruitment_public_cache_' ) ) );
		$this->assertSame( array(), $cache( $reads->calls() ) );
		$this->assertSame( array(), $cache( $writes->calls() ) );
	}

	/**
	 * @return array<string, array{0: array<string, string>}>
	 */
	public function provide_unbounded_views(): array {
		return array(
			'a typed name'               => array( array( 'q' => 'ana' ) ),
			'an adjutancy from the URL'  => array( array( 'adjutancy' => 'anything' ) ),
			'a page past the bound'      => array( array( 'page_top' => '9999' ) ),
			'a lower page past the bound' => array( array( 'page_bottom' => '21' ) ),
		);
	}

	public function test_the_plain_view_is_cached(): void {
		$this->selector_setup();
		$this->wpdb->shouldReceive( 'get_row' )->andReturn( null );
		$writes = CallLog::record( 'set_transient', true );
		Functions\when( 'get_option' )->justReturn( array( 'public_cache_seconds' => 60 ) );

		RecruitmentPublicShortcode::render( array( 'notice' => 'EDITAL-FAKE' ) );

		$this->assertNotEmpty(
			array_filter( $writes->calls(), static fn( array $c ): bool => 0 === strpos( (string) $c[0], 'ffc_recruitment_public_cache_' ) )
		);
	}

	public function test_render_uncached_returns_error_when_notice_unknown(): void {
		$this->wpdb->shouldReceive( 'get_row' )->once()->andReturn( null );

		$html = RecruitmentPublicShortcode::render_uncached( 'EDITAL-FAKE', '', 1, 1 );

		$this->assertStringContainsString( 'Notice not found.', $html );
	}

	public function test_render_uncached_blocks_draft_notices(): void {
		$this->wpdb->shouldReceive( 'get_row' )->once()->andReturn( $this->notice_stub( 'draft' ) );

		$html = RecruitmentPublicShortcode::render_uncached( 'EDITAL-2026-01', '', 1, 1 );

		$this->assertStringContainsString( 'still being prepared', $html );
	}

	public function test_render_uncached_renders_listing_with_warning_banner_for_preliminary(): void {
		// Preliminary now renders the preview list with a "subject to
		// change" banner at the top (was warning-only pre-6.1.0).
		$this->wpdb->shouldReceive( 'get_row' )->once()->andReturn( $this->notice_stub( 'preliminary' ) );
		$this->wpdb->shouldReceive( 'get_results' )->once()->andReturn( array() );

		$html = RecruitmentPublicShortcode::render_uncached( 'EDITAL-2026-01', '', 1, 1 );

		$this->assertStringContainsString( 'Preliminary list', $html );
		$this->assertStringContainsString( 'EDITAL-2026-01', $html );
	}

	public function test_render_uncached_renders_empty_state_for_active_with_no_rows(): void {
		$this->wpdb->shouldReceive( 'get_row' )->once()->andReturn( $this->notice_stub( 'definitive' ) );
		$this->wpdb->shouldReceive( 'get_results' )->once()->andReturn( array() );

		$html = RecruitmentPublicShortcode::render_uncached( 'EDITAL-2026-01', '', 1, 1 );

		$this->assertStringContainsString( 'No candidates classified yet.', $html );
		// Notice header still rendered (so the user sees they're at the
		// right edital).
		$this->assertStringContainsString( 'EDITAL-2026-01', $html );
	}

	public function test_render_uncached_includes_closed_banner(): void {
		$this->wpdb->shouldReceive( 'get_row' )->once()->andReturn( $this->notice_stub( 'closed' ) );
		$this->wpdb->shouldReceive( 'get_results' )->once()->andReturn( array() );

		$html = RecruitmentPublicShortcode::render_uncached( 'EDITAL-2026-01', '', 1, 1 );

		$this->assertStringContainsString( 'Notice closed.', $html );
	}

	public function test_render_uncached_rejects_unknown_adjutancy_slug(): void {
		$this->wpdb->shouldReceive( 'get_row' )
			->twice()
			->andReturn(
				$this->notice_stub( 'definitive' ),
				null // adjutancy lookup
			);

		$html = RecruitmentPublicShortcode::render_uncached( 'EDITAL-2026-01', 'inexistente', 1, 1 );

		$this->assertStringContainsString( 'Adjutancy not found for this notice.', $html );
	}

	public function test_render_uses_cached_html_when_available(): void {
		Functions\when( 'get_transient' )->justReturn( '<div>cached</div>' );

		// wpdb should never be hit when cache is warm.
		$this->wpdb->shouldNotReceive( 'get_row' );

		$html = RecruitmentPublicShortcode::render( array( 'notice' => 'EDITAL-2026-01' ) );

		$this->assertSame( '<div>cached</div>', $html );
	}

	public function test_render_skips_rate_limit_when_setting_is_zero(): void {
		Functions\when( 'get_option' )->justReturn(
			array(
				'public_rate_limit_per_minute' => 0,
				'public_cache_seconds'         => 0,
			)
		);
		// Notice unknown so the call short-circuits after rate-limit
		// passes — proves the rate-limit didn't block.
		$this->wpdb->shouldReceive( 'get_row' )->once()->andReturn( null );

		$html = RecruitmentPublicShortcode::render( array( 'notice' => 'EDITAL-2026-01' ) );

		$this->assertStringContainsString( 'Notice not found.', $html );
	}

	public function test_render_returns_throttle_message_when_rate_limit_exceeded(): void {
		// Configure rate limit = 5; preload the bucket to 5 already so
		// the next request trips it.
		Functions\when( 'get_option' )->justReturn(
			array(
				'public_rate_limit_per_minute' => 5,
				'public_cache_seconds'         => 0,
			)
		);

		$server_backup           = $_SERVER;
		$_SERVER['REMOTE_ADDR']  = '203.0.113.7';
		Functions\when( 'get_transient' )->alias(
			static function ( $key ) {
				if ( false !== strpos( $key, 'ffc_recruitment_public_rate_' ) ) {
					return 999; // Way past the limit.
				}
				return false;
			}
		);

		$html = RecruitmentPublicShortcode::render( array( 'notice' => 'EDITAL-2026-01' ) );

		$this->assertStringContainsString( 'Too many requests', $html );

		$_SERVER = $server_backup;
	}

	public function test_render_throttles_unidentifiable_caller_fail_closed(): void {
		// #927 D3: with no identifiable client IP, the resolver returns the
		// '0.0.0.0' sentinel — a real bucket — so an unidentifiable caller is
		// now throttled (fail-closed) instead of waved through (former fail-open).
		Functions\when( 'get_option' )->justReturn(
			array(
				'public_rate_limit_per_minute' => 5,
				'public_cache_seconds'         => 0,
			)
		);

		$server_backup = $_SERVER;
		unset( $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_CF_CONNECTING_IP'], $_SERVER['HTTP_X_FORWARDED_FOR'] );
		Functions\when( 'get_transient' )->alias(
			static function ( $key ) {
				return false !== strpos( (string) $key, 'ffc_recruitment_public_rate_' ) ? 999 : false;
			}
		);

		$html = RecruitmentPublicShortcode::render( array( 'notice' => 'EDITAL-2026-01' ) );

		$this->assertStringContainsString( 'Too many requests', $html );

		$_SERVER = $server_backup;
	}
	// ==================================================================
	// Enfileiramento adiantado (#1193)
	// ==================================================================

	/**
	 * The hook itself — without it the method above is unreachable and the
	 * `<link>` goes back to the footer, with nothing red to say so.
	 */
	public function test_register_hooks_the_early_enqueue(): void {
		Functions\when( 'add_shortcode' )->justReturn( true );
		$hooks = array();
		Functions\when( 'add_action' )->alias(
			static function ( $hook, $cb ) use ( &$hooks ) {
				$hooks[ $hook ] = $cb;
				return true;
			}
		);

		$filters = array();
		Functions\when( 'add_filter' )->alias(
			static function ( $hook, $cb ) use ( &$filters ) {
				$filters[ $hook ] = $cb;
				return true;
			}
		);

		RecruitmentPublicShortcode::register();

		$this->assertArrayHasKey( 'wp_enqueue_scripts', $hooks );
		$this->assertSame(
			array( RecruitmentPublicShortcode::class, 'maybe_enqueue_early' ),
			$hooks['wp_enqueue_scripts']
		);
		$this->assertSame( array( RecruitmentPublicShortcode::class, 'robots' ), $filters['wp_robots'] ?? null );
	}

	/**
	 * Each view parameter on a post with the shortcode turns the page into
	 * `noindex, follow` (#3124).
	 *
	 * @dataProvider view_params
	 *
	 * @param string $param A view parameter.
	 */
	public function test_robots_marks_a_list_view_noindex_follow( string $param ): void {
		$post               = new \WP_Post();
		$post->post_content = '[ffc_recruitment_queue]';
		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'has_shortcode' )->justReturn( true );
		$_GET = array( $param => '3' );

		$robots = RecruitmentPublicShortcode::robots( array( 'index' => true, 'max-image-preview' => 'large' ) );

		$this->assertTrue( $robots['noindex'] ?? false );
		$this->assertTrue( $robots['follow'] ?? false );
		$this->assertArrayNotHasKey( 'index', $robots );
		$this->assertSame( 'large', $robots['max-image-preview'] );
	}

	/**
	 * Every view parameter the shortcode reads.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function view_params(): array {
		return array(
			'page_top'     => array( 'page_top' ),
			'page_bottom'  => array( 'page_bottom' ),
			'q'            => array( 'q' ),
			'subscription' => array( 'subscription' ),
			'adjutancy'    => array( 'adjutancy' ),
			'notice'       => array( 'notice' ),
		);
	}

	/**
	 * The page without view parameters stays indexable, and so does an
	 * empty parameter or one the list does not read.
	 */
	public function test_robots_leaves_the_page_itself_indexable(): void {
		$post               = new \WP_Post();
		$post->post_content = '[ffc_recruitment_queue]';
		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'has_shortcode' )->justReturn( true );
		$_GET = array( 'q' => '', 'utm_source' => 'x' );

		$this->assertSame( array( 'index' => true ), RecruitmentPublicShortcode::robots( array( 'index' => true ) ) );
	}

	/**
	 * Another page with the same arguments is not the list's business.
	 */
	public function test_robots_ignores_a_post_without_the_shortcode(): void {
		$post               = new \WP_Post();
		$post->post_content = 'nothing here';
		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'has_shortcode' )->justReturn( false );
		$_GET = array( 'page_top' => '2' );

		$this->assertSame( array(), RecruitmentPublicShortcode::robots( array() ) );
	}

	/**
	 * No queried post (an archive, a 404) reads no content.
	 */
	public function test_robots_ignores_a_request_without_a_post(): void {
		Functions\when( 'get_post' )->justReturn( null );
		$_GET = array( 'page_top' => '2' );

		$this->assertSame( array(), RecruitmentPublicShortcode::robots( array() ) );
	}

	/**
	 * The shortcode enqueues from inside `the_content`, which runs after
	 * `wp_head` — so the `<link>` comes out in the footer and there is a window
	 * in which the badges paint without their shape. This hook closes it for
	 * the case we can see.
	 */
	public function test_early_enqueue_runs_when_the_queried_post_carries_the_shortcode(): void {
		Functions\when( 'is_admin' )->justReturn( false );
		$post               = new \WP_Post();
		$post->post_content = '[ffc_recruitment_queue notice="X"]';
		Functions\when( 'get_post' )->justReturn( $post );
		Functions\expect( 'has_shortcode' )
			->once()
			->with( $post->post_content, 'ffc_recruitment_queue' )
			->andReturn( true );
		// `when()` and not `expect()`: the setUp already stubs this function,
		// and a second Brain\Monkey expectation on the same name never sees the
		// calls — the first stub answers them all.
		$handles = array();
		Functions\when( 'wp_enqueue_style' )->alias(
			static function ( $handle ) use ( &$handles ) {
				$handles[] = $handle;
				return true;
			}
		);

		RecruitmentPublicShortcode::maybe_enqueue_early();

		$this->assertContains( 'ffc-recruitment-public', $handles );
		$this->assertContains( 'ffc-common', $handles, 'A paleta tem que ir junto: sem ela, todo `var(--ffc-*)` invalida a declaração.' );
	}

	/**
	 * A post without the shortcode must not pull the sheets onto every page of
	 * the site — the hook fires on every frontend request.
	 */
	public function test_early_enqueue_is_silent_when_the_post_has_no_shortcode(): void {
		Functions\when( 'is_admin' )->justReturn( false );
		$post               = new \WP_Post();
		$post->post_content = 'nothing here';
		Functions\when( 'get_post' )->justReturn( $post );
		Functions\when( 'has_shortcode' )->justReturn( false );
		$handles = array();
		Functions\when( 'wp_enqueue_style' )->alias(
			static function ( $handle ) use ( &$handles ) {
				$handles[] = $handle;
				return true;
			}
		);

		RecruitmentPublicShortcode::maybe_enqueue_early();

		$this->assertSame( array(), $handles );
	}

	/**
	 * No queried post at all (a 404, an archive) — `get_post()` returns null and
	 * the read of `post_content` would be a fatal.
	 */
	public function test_early_enqueue_is_silent_without_a_queried_post(): void {
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'get_post' )->justReturn( null );
		$handles = array();
		Functions\when( 'wp_enqueue_style' )->alias(
			static function ( $handle ) use ( &$handles ) {
				$handles[] = $handle;
				return true;
			}
		);

		RecruitmentPublicShortcode::maybe_enqueue_early();

		$this->assertSame( array(), $handles );
	}

	public function test_many_writes_in_one_request_bump_the_cache_twice_at_most(): void {
		RecruitmentPublicShortcode::reset_bump_state();
		$bumps   = 0;
		$actions = array();
		Functions\when( 'update_option' )->alias(
			static function () use ( &$bumps ) {
				++$bumps;
				return true;
			}
		);
		Functions\when( 'add_action' )->alias(
			static function ( $hook, $cb ) use ( &$actions ) {
				$actions[] = $hook;
				return true;
			}
		);

		for ( $i = 0; $i < 50; $i++ ) {
			RecruitmentPublicShortcode::invalidate_public_cache();
		}
		$this->assertSame( 1, $bumps, 'The first write bumps at once.' );
		$this->assertSame( array( 'shutdown' ), $actions, 'The rest defer one bump to shutdown, scheduled once.' );

		RecruitmentPublicShortcode::flush_pending_bump();
		RecruitmentPublicShortcode::flush_pending_bump();
		$this->assertSame( 2, $bumps, 'Shutdown bumps once more, and only once.' );
		RecruitmentPublicShortcode::reset_bump_state();
	}

	public function test_a_single_write_bumps_once_and_defers_nothing(): void {
		RecruitmentPublicShortcode::reset_bump_state();
		$bumps = 0;
		Functions\when( 'update_option' )->alias(
			static function () use ( &$bumps ) {
				++$bumps;
				return true;
			}
		);
		$log = \FreeFormCertificate\Tests\Support\CallLog::record( 'add_action', true );

		RecruitmentPublicShortcode::invalidate_public_cache();
		RecruitmentPublicShortcode::flush_pending_bump();

		$this->assertSame( 1, $bumps );
		$this->assertSame( 0, $log->count() );
		RecruitmentPublicShortcode::reset_bump_state();
	}
}
