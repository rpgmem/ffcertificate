<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Audience\AudienceOperatorAccess;
use FreeFormCertificate\Audience\AudienceOperatorPage;
use FreeFormCertificate\Core\Captcha\CaptchaContext;
use FreeFormCertificate\Core\Captcha\CaptchaProvider;
use FreeFormCertificate\Tests\Support\ActivityLogBuffer;
use FreeFormCertificate\Tests\Support\CaptchaProof;
use FreeFormCertificate\Tests\Support\CaptchaScheme;
use FreeFormCertificate\Tests\Support\FakeCredentials;
use FreeFormCertificate\Tests\Support\HoneypotStamp;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * The event mode of the operator page (#3361): which requests it answers,
 * and what a typed code must get past.
 *
 * The captcha is the real one, solved the widget's way; the booking comes
 * from the object cache and its key is issued through the real writer.
 *
 * @covers \FreeFormCertificate\Audience\AudienceOperatorPage
 */
class AudienceOperatorPageTest extends TestCase {

	use MockeryPHPUnitIntegration;

	private const FORM = 40;

	/** @var array<string, mixed> Rows the object cache holds, by key. */
	private array $cache = array();

	/** @var array<string, mixed> Transients, by key. */
	private array $transients = array();

	/** @var bool What `wp_verify_nonce()` answers. */
	private bool $nonce_ok = true;

	/** @var array<string, mixed> */
	private array $post_backup = array();

	/** @var array<string, mixed> */
	private array $get_backup = array();

	/** @var mixed */
	private $wpdb_backup;

	private bool $had_wpdb = false;

	private string $key = '';

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		CaptchaScheme::secure();
		CaptchaProvider::reset();
		ActivityLogBuffer::reset();
		ActivityLogBuffer::stub_functions();

		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'wp_salt' )->justReturn( FakeCredentials::WP_SALT );
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'UTC' ) );
		Functions\when( 'wp_date' )->alias( static fn( $format, $ts = null ) => gmdate( $format, (int) $ts ) );
		Functions\when( 'wp_cache_get' )->alias( fn( $key ) => $this->cache[ $key ] ?? ( 'ffc_sensitive_field_keys_dynamic' === $key ? array() : false ) );
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'do_action' )->justReturn( null );
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => $value );
		Functions\when( 'wp_verify_nonce' )->alias( fn() => $this->nonce_ok ? 1 : false );
		Functions\when( 'get_option' )->alias(
			static fn( $key, $default = false ) => 'ffc_settings' === $key ? ActivityLogBuffer::ENABLED_SETTINGS + array( 'captcha_altcha_complexity' => 10000 ) : $default
		);
		Functions\when( 'get_transient' )->alias( fn( $key ) => $this->transients[ $key ] ?? false );
		Functions\when( 'set_transient' )->alias(
			function ( $key, $value ) {
				$this->transients[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_transient' )->alias(
			function ( $key ) {
				unset( $this->transients[ $key ] );
				return true;
			}
		);
		Functions\when( 'get_post' )->alias(
			static function ( $id ) {
				$post              = new \WP_Post();
				$post->ID          = (int) $id;
				$post->post_type   = 'ffc_form';
				$post->post_status = self::FORM === (int) $id ? 'publish' : 'draft';
				return $post;
			}
		);

		$this->cache = array(
			'id_2'  => (object) array(
				'id'                     => '2',
				'post_event_form_id'     => (string) self::FORM,
				'post_event_window_days' => '3',
			),
			'id_20' => (object) array(
				'id'           => '20',
				'schedule_id'  => '2',
				'status'       => 'active',
				'description'  => 'Music training',
				'booking_date' => gmdate( 'Y-m-d', time() + DAY_IN_SECONDS ),
				'start_time'   => '14:00:00',
				'end_time'     => '16:00:00',
			),
		);

		$wpdb         = Mockery::mock( 'wpdb' );
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'get_row' )->andReturn( null );
		$wpdb->shouldReceive( 'update' )->andReturnUsing(
			function ( $table, $data, $where ) {
				foreach ( $data as $column => $value ) {
					$this->cache[ 'id_' . $where['id'] ]->{$column} = $value;
				}
				return 1;
			}
		);
		$this->had_wpdb    = array_key_exists( 'wpdb', $GLOBALS );
		$this->wpdb_backup = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']   = $wpdb;

		$this->post_backup = $_POST;
		$this->get_backup  = $_GET;
		$_POST             = array();
		$_GET              = array();

		$this->key = AudienceOperatorAccess::issue( $this->cache['id_20'] );
	}

	protected function tearDown(): void {
		$_POST = $this->post_backup;
		$_GET  = $this->get_backup;
		if ( $this->had_wpdb ) {
			$GLOBALS['wpdb'] = $this->wpdb_backup;
		} else {
			unset( $GLOBALS['wpdb'] );
		}
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * A post of the code form.
	 *
	 * @param string               $code     Code typed.
	 * @param array<string, string> $security Security fields.
	 */
	private function post_code( string $code, array $security ): void {
		$_POST = array(
			'ffc_event'      => '20',
			'ffc_event_key'  => $this->key,
			'ffc_event_code' => $code,
		) + HoneypotStamp::fields() + $security;
	}

	private function lead(): object {
		return $this->cache['id_20'];
	}

	public function test_only_a_request_naming_an_event_is_taken_over(): void {
		$this->assertFalse( AudienceOperatorPage::takeover( false, 'ffc_csv_download' ), 'a form link keeps the form mode' );

		$_GET['ffc_event'] = '20';
		$this->assertFalse( AudienceOperatorPage::takeover( false, 'ffc_form' ), 'another shortcode' );
		$this->assertSame( 'earlier', AudienceOperatorPage::takeover( 'earlier', 'ffc_csv_download' ), 'an earlier answer stands' );
	}

	public function test_a_link_that_opens_nothing_says_so(): void {
		$_GET = array(
			'ffc_event'     => '20',
			'ffc_event_key' => str_repeat( '0', 32 ),
		);

		$html = (string) AudienceOperatorPage::takeover( false, 'ffc_csv_download' );

		$this->assertStringContainsString( 'This access link is not valid', $html );
		$this->assertStringNotContainsString( 'ffc_event_code', $html );
	}

	public function test_the_right_code_opens_and_the_wrong_ones_run_out(): void {
		$code  = AudienceOperatorAccess::code( $this->key );
		$wrong = '000000' === $code ? '111111' : '000000';

		$this->post_code( $wrong, CaptchaProof::solved( CaptchaContext::EVENT_ACCESS ) );
		$this->assertSame( 'The code is not the one sent with this link.', AudienceOperatorPage::check_code( $this->lead(), $this->key ) );
		$this->assertSame( 1, $this->transients['ffc_event_operator_tries_20'] );

		$this->post_code( $code, CaptchaProof::solved( CaptchaContext::EVENT_ACCESS ) );
		$this->assertSame( '', AudienceOperatorPage::check_code( $this->lead(), $this->key ) );
		$this->assertArrayNotHasKey( 'ffc_event_operator_tries_20', $this->transients, 'a right code clears the count' );
		$this->assertContains( 'event_operator_access', array_column( ActivityLogBuffer::entries(), 'action' ) );

		// Five wrong codes lock the page (a decision, pinned as a literal).
		$this->transients['ffc_event_operator_tries_20'] = 5;
		$this->post_code( $code, CaptchaProof::solved( CaptchaContext::EVENT_ACCESS ) );
		$this->assertSame( 'Too many wrong codes. Wait 15 minutes and try again.', AudienceOperatorPage::check_code( $this->lead(), $this->key ), 'even the right code waits' );

		$this->transients['ffc_event_operator_tries_20'] = 4;
		$this->post_code( $code, CaptchaProof::solved( CaptchaContext::EVENT_ACCESS ) );
		$this->assertSame( '', AudienceOperatorPage::check_code( $this->lead(), $this->key ), 'one try left is still a try' );
	}

	public function test_a_code_needs_the_page_and_the_security_check(): void {
		$code = AudienceOperatorAccess::code( $this->key );

		$this->nonce_ok = false;
		$this->post_code( $code, CaptchaProof::solved( CaptchaContext::EVENT_ACCESS ) );
		$this->assertSame( 'The page expired. Type the code again.', AudienceOperatorPage::check_code( $this->lead(), $this->key ) );

		$this->nonce_ok = true;
		$this->post_code( $code, CaptchaProof::wrong( CaptchaContext::EVENT_ACCESS ) );
		$this->assertNotSame( '', AudienceOperatorPage::check_code( $this->lead(), $this->key ), 'a wrong proof' );

		$this->post_code( $code, CaptchaProof::solved( CaptchaContext::PUBLIC_CSV ) );
		$this->assertNotSame( '', AudienceOperatorPage::check_code( $this->lead(), $this->key ), 'a proof solved for the form mode' );
		$this->assertArrayNotHasKey( 'ffc_event_operator_tries_20', $this->transients, 'a refused check costs no try' );
	}
}
