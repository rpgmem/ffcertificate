<?php
/**
 * The Event Sign-up page (#3005): the page a terminal's sign-up code opens
 * for a certificate form that sits on no page of its own.
 *
 * @package FreeFormCertificate\Tests\Unit
 */

declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Core\TerminalJoinPass;
use FreeFormCertificate\Frontend\EventSignUpPage;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * @covers \FreeFormCertificate\Frontend\EventSignUpPage
 * @covers \FreeFormCertificate\Core\TerminalJoinPass::form_of
 */
class EventSignUpPageTest extends TestCase {

	use MockeryPHPUnitIntegration;

	private const NOW = 1800000000;

	/**
	 * Stored options.
	 *
	 * @var array<string, mixed>
	 */
	private array $options = array();

	/**
	 * Pages by id: status and content.
	 *
	 * @var array<int, array{status: string, content: string}>
	 */
	private array $pages = array();

	/**
	 * Pages wp_insert_post() was asked to create.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $inserted = array();

	/**
	 * The page the request is for.
	 *
	 * @var int
	 */
	private int $current = 0;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$_GET = array();

		$this->options  = array();
		$this->pages    = array();
		$this->inserted = array();
		$this->current  = 0;

		Functions\when( '__' )->returnArg();
		Functions\when( 'wp_salt' )->justReturn( 'fake-salt-for-the-join-pass' );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'get_option' )->alias( fn( $key, $default = false ) => $this->options[ $key ] ?? $default );
		Functions\when( 'update_option' )->alias(
			function ( $key, $value ) {
				$this->options[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'get_post_status' )->alias( fn( $id ) => $this->pages[ (int) $id ]['status'] ?? false );
		Functions\when( 'get_post_field' )->alias( fn( $field, $id ) => $this->pages[ (int) $id ]['content'] ?? '' );
		Functions\when( 'has_shortcode' )->alias( static fn( $content, $tag ) => false !== strpos( (string) $content, '[' . $tag ) );
		Functions\when( 'get_permalink' )->alias( static fn( $id ) => 'https://example.com/?page_id=' . $id );
		Functions\when( 'is_page' )->alias( fn( $id ) => (int) $id === $this->current );
		// No form embeds a page of its own: ShortcodePage's kept answer.
		Functions\when( 'get_transient' )->justReturn( array( 'ffc_form:12' => 0 ) );
		Functions\when( 'get_page_by_path' )->justReturn( null );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'update_post_meta' )->justReturn( true );
		Functions\when( 'wp_insert_post' )->alias(
			function ( $page ) {
				$this->inserted[]  = $page;
				$id                = 500 + count( $this->inserted );
				$this->pages[ $id ] = array(
					'status'  => 'publish',
					'content' => (string) $page['post_content'],
				);
				return $id;
			}
		);
	}

	protected function tearDown(): void {
		$_GET = array();
		Monkey\tearDown();
		parent::tearDown();
	}

	// A form on no page is sent to the managed page, made the first time
	// it is needed, and the same page answers from then on.
	public function test_a_form_on_no_page_is_sent_to_the_page_made_on_demand(): void {
		$url = EventSignUpPage::url_for( 12 );

		$this->assertSame( 'https://example.com/?page_id=501', $url );
		$this->assertCount( 1, $this->inserted );
		$this->assertSame( 'event-sign-up', $this->inserted[0]['post_name'] );
		$this->assertSame( 'Event Sign-up', $this->inserted[0]['post_title'] );
		$this->assertSame( '[ffc_event_sign_up]', $this->inserted[0]['post_content'] );
		$this->assertSame( 501, $this->options['ffc_event_sign_up_page_id'] );

		$this->assertSame( $url, EventSignUpPage::url_for( 12 ) );
		$this->assertCount( 1, $this->inserted, 'the page is made once' );
	}

	// A page that was trashed, unpublished or rewritten is made again.
	public function test_a_page_that_went_away_is_made_again(): void {
		$this->options['ffc_event_sign_up_page_id'] = 90;

		$this->pages[90] = array(
			'status'  => 'trash',
			'content' => '[ffc_event_sign_up]',
		);
		$this->assertSame( 0, EventSignUpPage::page_id() );
		$this->assertSame( 'https://example.com/?page_id=501', EventSignUpPage::url() );

		$this->pages[501]['content'] = 'Something else';
		$this->assertSame( 0, EventSignUpPage::page_id(), 'a page that no longer hosts the shortcode' );
		$this->assertSame( 'https://example.com/?page_id=502', EventSignUpPage::url() );
	}

	// A form with a published page of its own keeps sending the phone there.
	public function test_a_form_with_its_own_page_keeps_it(): void {
		Functions\when( 'get_transient' )->justReturn( array( 'ffc_form:12' => 40 ) );
		$this->pages[40] = array(
			'status'  => 'publish',
			'content' => '[ffc_form id="12"]',
		);

		$this->assertSame( 'https://example.com/?page_id=40', EventSignUpPage::url_for( 12 ) );
		$this->assertSame( array(), $this->inserted );
	}

	// With a valid pass the page draws the form the pass names, and only that.
	public function test_a_valid_pass_draws_the_form_it_names(): void {
		$drawn = array();
		Functions\when( 'do_shortcode' )->alias(
			static function ( $text ) use ( &$drawn ) {
				$drawn[] = $text;
				return '<form>' . $text . '</form>';
			}
		);
		$_GET[ TerminalJoinPass::QUERY_VAR ] = TerminalJoinPass::issue( 7, 'certificate_form', 12, 12, time() );

		$html = EventSignUpPage::render();

		$this->assertSame( array( '[ffc_form id="12"]' ), $drawn );
		$this->assertSame( '<form>[ffc_form id="12"]</form>', $html );
	}

	// Without a pass, or with one that expired or was forged, the page shows
	// a notice and no form.
	public function test_without_a_valid_pass_the_page_shows_a_notice_and_no_form(): void {
		Functions\expect( 'do_shortcode' )->never();

		$html = EventSignUpPage::render();
		$this->assertStringContainsString( 'This sign-up opens from the code on the event\'s terminal', $html );

		$_GET[ TerminalJoinPass::QUERY_VAR ] = TerminalJoinPass::issue( 7, 'certificate_form', 12, 12, time() - TerminalJoinPass::TTL );
		$this->assertStringContainsString( 'This sign-up link expired', EventSignUpPage::render() );

		$forged                              = TerminalJoinPass::issue( 7, 'certificate_form', 12, 12, time() );
		$_GET[ TerminalJoinPass::QUERY_VAR ] = substr( $forged, 0, -1 ) . ( '0' === substr( $forged, -1 ) ? '1' : '0' );
		$this->assertStringContainsString( 'This sign-up link expired', EventSignUpPage::render() );
	}

	public function test_a_pass_names_its_form_only_while_it_is_authentic_and_fresh(): void {
		$pass = TerminalJoinPass::issue( 7, 'certificate_form', 30, 12, self::NOW );

		$this->assertSame( 12, TerminalJoinPass::form_of( $pass, self::NOW ) );
		$this->assertSame( 0, TerminalJoinPass::form_of( $pass, self::NOW + TerminalJoinPass::TTL ), 'expired' );
		$this->assertSame( 0, TerminalJoinPass::form_of( 'not-a-pass', self::NOW ) );
		$this->assertNull( TerminalJoinPass::read( $pass, 13, self::NOW ), 'read still checks the form' );
	}

	// Out of search: noindex on the page, nothing on any other.
	public function test_the_page_is_kept_out_of_search(): void {
		$this->options['ffc_event_sign_up_page_id'] = 501;

		$this->assertSame( array( 'max-image-preview' => 'large' ), EventSignUpPage::robots( array( 'max-image-preview' => 'large' ) ) );

		$this->current = 501;
		$robots        = EventSignUpPage::robots( array() );
		$this->assertTrue( $robots['noindex'] );
		$this->assertTrue( $robots['nofollow'] );
	}

	// Out of the sitemap: the page sitemap skips it, other types are left alone.
	public function test_the_page_is_kept_out_of_the_sitemap(): void {
		$this->options['ffc_event_sign_up_page_id'] = 501;

		$this->assertSame( array( 'post__not_in' => array( 3, 501 ) ), EventSignUpPage::sitemap_args( array( 'post__not_in' => array( 3 ) ), 'page' ) );
		$this->assertSame( array(), EventSignUpPage::sitemap_args( array(), 'post' ) );
	}

	public function test_another_page_is_left_cacheable(): void {
		$this->options['ffc_event_sign_up_page_id'] = 501;
		Functions\expect( 'nocache_headers' )->never();

		EventSignUpPage::no_cache();
	}

	/**
	 * Shares the process: DONOTCACHEPAGE, once defined, stays defined, and no
	 * plugin code reads it, so the LiteSpeed reason is what proves the page
	 * was marked; the constant is checked for presence only.
	 */
	public function test_the_page_is_never_cached(): void {
		$this->options['ffc_event_sign_up_page_id'] = 501;
		$this->current                              = 501;
		Functions\when( 'headers_sent' )->justReturn( true );
		$reasons = array();
		Functions\when( 'do_action' )->alias(
			function ( $hook, $reason = '' ) use ( &$reasons ) {
				if ( 'litespeed_control_set_nocache' === $hook ) {
					$reasons[] = $reason;
				}
			}
		);

		EventSignUpPage::no_cache();

		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE );
		$this->assertSame( array( 'FFC event sign-up' ), $reasons );
	}

	public function test_init_registers_the_shortcode_and_the_filters(): void {
		Functions\expect( 'add_shortcode' )->once()->with( 'ffc_event_sign_up', array( EventSignUpPage::class, 'render' ) );
		Functions\expect( 'add_filter' )->once()->with( 'wp_robots', array( EventSignUpPage::class, 'robots' ) );
		Functions\expect( 'add_filter' )->once()->with( 'wp_sitemaps_posts_query_args', array( EventSignUpPage::class, 'sitemap_args' ), 10, 2 );
		Functions\expect( 'add_action' )->once()->with( 'template_redirect', array( EventSignUpPage::class, 'no_cache' ) );

		EventSignUpPage::init();
	}
}
