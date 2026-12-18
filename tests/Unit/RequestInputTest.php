<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use FreeFormCertificate\Core\RequestInput;

/**
 * #563 Sprint 5 phase 2 (B1) — unit tests for RequestInput::get_user_ip(),
 * the client-IP resolver relocated from Core\Utils. The other RequestInput
 * accessors ($_POST/$_GET readers) are exercised through their many callers;
 * get_user_ip had no direct coverage before the move, so we pin its header
 * walk + private/reserved filtering + fallback here.
 *
 * The wp_unslash / sanitize_text_field stubs live in each test (not setUp) to
 * match the proven RateLimiterTest get_user_ip pattern, which is also what
 * lets the class run in the shared process (#2091).
 *
 */
class RequestInputTest extends TestCase {

	/** @var array<string, mixed> */
	private array $server_backup = array();

	/** @var array<string, mixed> */
	private array $get_backup = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->server_backup = $_SERVER;
		$this->get_backup    = $_GET ?? array();
		// Start from a clean slate for the headers get_user_ip inspects.
		foreach ( array( 'HTTP_CLIENT_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_FORWARDED', 'HTTP_X_CLUSTER_CLIENT_IP', 'HTTP_FORWARDED_FOR', 'HTTP_FORWARDED', 'REMOTE_ADDR' ) as $k ) {
			unset( $_SERVER[ $k ] );
		}
	}

	protected function tearDown(): void {
		$_SERVER = $this->server_backup;
		$_GET    = $this->get_backup;
		Monkey\tearDown();
		parent::tearDown();
	}

	private function stub_request_funcs(): void {
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
	}

	public function test_returns_remote_addr_when_only_header_present(): void {
		$this->stub_request_funcs();
		$_SERVER['REMOTE_ADDR'] = '198.51.100.7';
		$this->assertSame( '198.51.100.7', RequestInput::get_user_ip() );
	}

	public function test_prefers_forwarded_for_over_remote_addr(): void {
		$this->stub_request_funcs();
		// HTTP_X_FORWARDED_FOR is earlier in the precedence chain.
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9';
		$_SERVER['REMOTE_ADDR']          = '198.51.100.7';
		$this->assertSame( '203.0.113.9', RequestInput::get_user_ip() );
	}

	public function test_skips_private_and_reserved_ips(): void {
		$this->stub_request_funcs();
		// Private (10.x) + loopback are reserved → skipped; falls through.
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '10.0.0.5';
		$_SERVER['REMOTE_ADDR']          = '127.0.0.1';
		$this->assertSame( '0.0.0.0', RequestInput::get_user_ip() );
	}

	public function test_returns_first_public_ip_from_comma_list(): void {
		$this->stub_request_funcs();
		// Proxy chains stack IPs; the first public one wins.
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '10.0.0.5, 203.0.113.42, 8.8.8.8';
		$this->assertSame( '203.0.113.42', RequestInput::get_user_ip() );
	}

	public function test_falls_back_to_zero_when_nothing_present(): void {
		$this->stub_request_funcs();
		$this->assertSame( '0.0.0.0', RequestInput::get_user_ip() );
	}

	/**
	 * @dataProvider truthy_provider
	 * @param mixed $raw      Input value.
	 * @param bool  $expected Expected coercion.
	 */
	public function test_is_truthy_coerces_via_allowlist( $raw, bool $expected ): void {
		$this->assertSame( $expected, RequestInput::is_truthy( $raw ) );
	}

	/**
	 * @return array<string, array{0: mixed, 1: bool}>
	 */
	public function truthy_provider(): array {
		return array(
			'string 1'       => array( '1', true ),
			'true'           => array( 'true', true ),
			'on'             => array( 'on', true ),
			'yes'            => array( 'yes', true ),
			'uppercase TRUE' => array( 'TRUE', true ),
			'mixed On'       => array( 'On', true ),
			'string 0'       => array( '0', false ),
			'false'          => array( 'false', false ),
			'off'            => array( 'off', false ),
			'empty string'   => array( '', false ),
			'other'          => array( 'banana', false ),
			'array rejected' => array( array( '1' ), false ),
		);
	}

	/**
	 * Stub the WordPress sanitisers the $_GET readers delegate to. `sanitize_key`
	 * is stubbed with its real behaviour, not returnArg, because the whole point
	 * of get_get_key over get_get_string is *which* characters survive.
	 */
	private function stub_get_readers(): void {
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_key' )->alias(
			static fn( $v ): string => (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) )
		);
		Functions\when( 'absint' )->alias( static fn( $v ): int => abs( (int) $v ) );
	}

	public function test_get_get_key_lowercases_and_strips_disallowed_characters(): void {
		$this->stub_get_readers();
		$_GET['tab'] = 'Ffc<script>_Tab-1';
		$this->assertSame( 'ffcscript_tab-1', RequestInput::get_get_key( 'tab' ) );
	}

	public function test_get_get_key_returns_default_when_absent(): void {
		$this->stub_get_readers();
		unset( $_GET['tab'] );
		$this->assertSame( 'general', RequestInput::get_get_key( 'tab', 'general' ) );
	}

	public function test_get_get_key_returns_default_for_an_array_value(): void {
		$this->stub_get_readers();
		$_GET['tab'] = array( 'a', 'b' );
		$this->assertSame( 'general', RequestInput::get_get_key( 'tab', 'general' ) );
	}

	public function test_get_get_int_casts_through_absint(): void {
		$this->stub_get_readers();
		$_GET['id'] = '-42abc';
		$this->assertSame( 42, RequestInput::get_get_int( 'id' ) );
	}

	public function test_get_get_int_returns_default_when_absent(): void {
		$this->stub_get_readers();
		unset( $_GET['id'] );
		$this->assertSame( 7, RequestInput::get_get_int( 'id', 7 ) );
	}

	/**
	 * The two int accessors used to cast blind while their string siblings
	 * type-checked (#1087). `absint( array( '45' ) )` is 1 and
	 * `absint( array() )` is 0 — both silent, and 1 is a plausible id, count
	 * and ceiling. Asserted against those two values, not merely against the
	 * default, so the test discriminates: it fails on the old code.
	 */
	public function test_get_get_int_returns_default_for_an_array_value(): void {
		$this->stub_get_readers();
		$_GET['id'] = array( '45' );
		$this->assertSame( 7, RequestInput::get_get_int( 'id', 7 ) );

		$_GET['id'] = array();
		$this->assertSame( 7, RequestInput::get_get_int( 'id', 7 ) );
		unset( $_GET['id'] );
	}

	public function test_get_post_int_casts_through_absint(): void {
		$this->stub_get_readers();
		$_POST['qty'] = '-42abc';
		$this->assertSame( 42, RequestInput::get_post_int( 'qty' ) );
		unset( $_POST['qty'] );
	}

	public function test_get_post_int_returns_default_for_an_array_value(): void {
		$this->stub_get_readers();
		$_POST['qty'] = array( '45' );
		$this->assertSame( 90, RequestInput::get_post_int( 'qty', 90 ) );

		$_POST['qty'] = array();
		$this->assertSame( 90, RequestInput::get_post_int( 'qty', 90 ) );
		unset( $_POST['qty'] );
	}

	public function test_get_post_int_returns_default_when_absent(): void {
		$this->stub_get_readers();
		unset( $_POST['qty'] );
		$this->assertSame( 90, RequestInput::get_post_int( 'qty', 90 ) );
	}

	public function test_has_get_is_presence_not_truthiness(): void {
		$_GET['ffc_saved'] = '';
		$this->assertTrue( RequestInput::has_get( 'ffc_saved' ) );

		unset( $_GET['ffc_saved'] );
		$this->assertFalse( RequestInput::has_get( 'ffc_saved' ) );
	}

	public function test_has_post_is_presence_not_truthiness(): void {
		$_POST['ffc_config'] = '';
		$this->assertTrue( RequestInput::has_post( 'ffc_config' ) );

		unset( $_POST['ffc_config'] );
		$this->assertFalse( RequestInput::has_post( 'ffc_config' ) );
	}

	/**
	 * #1075 — the point of this accessor. `get_post_array()` puts every
	 * element through `sanitize_text_field()`, which flattens a nested row
	 * to `''` and strips the markup a `wp_kses_post()` body needs. This one
	 * returns the container untouched, and the caller sanitises per field.
	 */
	public function test_get_post_raw_array_leaves_values_untouched(): void {
		Functions\when( 'wp_unslash' )->returnArg();
		$_POST['payload'] = array(
			'body' => '<strong>keep</strong>',
			'rows' => array( array( 'day' => '1' ) ),
			'text' => "line one\nline two",
		);

		$out = RequestInput::get_post_raw_array( 'payload' );

		unset( $_POST['payload'] );

		$this->assertSame( '<strong>keep</strong>', $out['body'] );
		$this->assertSame( array( array( 'day' => '1' ) ), $out['rows'] );
		$this->assertSame( "line one\nline two", $out['text'] );
	}

	public function test_get_post_raw_array_returns_empty_for_absent_or_non_array(): void {
		Functions\when( 'wp_unslash' )->returnArg();

		unset( $_POST['payload'] );
		$this->assertSame( array(), RequestInput::get_post_raw_array( 'payload' ) );

		$_POST['payload'] = 'a string';
		$this->assertSame( array(), RequestInput::get_post_raw_array( 'payload' ) );
		unset( $_POST['payload'] );
	}

	public function test_text_array_sanitises_a_non_post_value_like_get_post_array(): void {
		// #1861: the REST booking route's `custom_data` goes through here.
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => is_scalar( $v ) ? trim( strip_tags( (string) $v ) ) : '' );
		$this->assertSame( array(), RequestInput::text_array( 'not an array' ) );
		$this->assertSame( array(), RequestInput::text_array( null ) );

		$clean = RequestInput::text_array( array( 'school' => '<b>EMEF</b> ', 'n' => 3 ) );
		$this->assertSame( array( 'school', 'n' ), array_keys( $clean ) );
		$this->assertStringNotContainsString( '<b>', $clean['school'] );
	}

	// ==================================================================
	// Moved from UtilsTest (#2092)
	// ==================================================================

	public function test_get_post_array_returns_default_when_key_absent(): void {
		$_POST = array();

		$this->assertSame( array(), RequestInput::get_post_array( 'missing' ) );
		$this->assertSame( array( 'fallback' ), RequestInput::get_post_array( 'missing', array( 'fallback' ) ) );
	}

	public function test_get_post_array_returns_default_when_value_not_array(): void {
		Functions\when( 'wp_unslash' )->returnArg();
		$_POST = array( 'key' => 'not-an-array' );

		$this->assertSame( array(), RequestInput::get_post_array( 'key' ) );
	}

	public function test_get_post_array_sanitizes_string_values(): void {
		Functions\when( 'sanitize_text_field' )->alias( static function ( string $value ): string {
			return trim( strip_tags( $value ) );
		} );
		Functions\when( 'wp_unslash' )->returnArg();

		$_POST = array(
			'roles' => array( '  admin  ', '<b>editor</b>' ),
		);

		$this->assertSame( array( 'admin', 'editor' ), RequestInput::get_post_array( 'roles' ) );
	}

	public function test_get_post_array_strips_slashes_via_wp_unslash(): void {
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_unslash' )->alias( static function ( $value ) {
			return is_array( $value ) ? array_map( 'stripslashes', $value ) : stripslashes( $value );
		} );

		$_POST = array( 'list' => array( 'foo\\bar' ) );

		$this->assertSame( array( 'foobar' ), RequestInput::get_post_array( 'list' ) );
	}

	public function test_get_post_string_returns_default_when_key_absent(): void {
		$_POST = array();

		$this->assertSame( '', RequestInput::get_post_string( 'missing' ) );
		$this->assertSame( 'fallback', RequestInput::get_post_string( 'missing', 'fallback' ) );
	}

	public function test_get_post_string_returns_default_when_value_not_string(): void {
		Functions\when( 'wp_unslash' )->returnArg();
		$_POST = array( 'key' => array( 'array', 'not', 'string' ) );

		$this->assertSame( 'def', RequestInput::get_post_string( 'key', 'def' ) );
	}

	public function test_get_post_string_sanitizes_and_unslashes(): void {
		Functions\when( 'sanitize_text_field' )->alias( static function ( string $v ): string {
			return trim( strip_tags( $v ) );
		} );
		Functions\when( 'wp_unslash' )->alias( static function ( $v ) {
			return is_string( $v ) ? stripslashes( $v ) : $v;
		} );

		$_POST = array( 'name' => '  <b>John\\\'s</b>  ' );

		$this->assertSame( "John's", RequestInput::get_post_string( 'name' ) );
	}

	public function test_get_get_string_returns_default_when_key_absent(): void {
		$_GET = array();

		$this->assertSame( '', RequestInput::get_get_string( 'missing' ) );
		$this->assertSame( 'def', RequestInput::get_get_string( 'missing', 'def' ) );
	}

	public function test_get_get_string_reads_get_not_post(): void {
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();

		$_GET  = array( 'k' => 'from-get' );
		$_POST = array( 'k' => 'from-post' );

		$this->assertSame( 'from-get', RequestInput::get_get_string( 'k' ) );
	}

	public function test_get_get_string_returns_default_when_value_not_string(): void {
		Functions\when( 'wp_unslash' )->returnArg();
		$_GET = array( 'k' => array( 'arr' ) );

		$this->assertSame( '', RequestInput::get_get_string( 'k' ) );
	}

	public function test_get_post_int_casts_string_to_int(): void {
		Functions\when( 'absint' )->alias( static function ( $v ): int {
			return abs( (int) $v );
		} );
		Functions\when( 'wp_unslash' )->returnArg();

		$_POST = array( 'limit' => '42' );

		$this->assertSame( 42, RequestInput::get_post_int( 'limit' ) );
	}

	public function test_get_post_bool_returns_default_when_absent(): void {
		$_POST = array();

		$this->assertFalse( RequestInput::get_post_bool( 'missing' ) );
		$this->assertTrue( RequestInput::get_post_bool( 'missing', true ) );
	}

	public function test_get_post_bool_truthy_values(): void {
		$_POST = array(
			'a' => '1',
			'b' => 'on',
			'c' => 'yes',
			'd' => 1,
		);

		$this->assertTrue( RequestInput::get_post_bool( 'a' ) );
		$this->assertTrue( RequestInput::get_post_bool( 'b' ) );
		$this->assertTrue( RequestInput::get_post_bool( 'c' ) );
		$this->assertTrue( RequestInput::get_post_bool( 'd' ) );
	}

	public function test_get_post_bool_falsy_values(): void {
		$_POST = array(
			'a' => '',
			'b' => '0',
			'c' => 0,
		);

		$this->assertFalse( RequestInput::get_post_bool( 'a' ) );
		$this->assertFalse( RequestInput::get_post_bool( 'b' ) );
		$this->assertFalse( RequestInput::get_post_bool( 'c' ) );
	}

	/**
	 * A cleared number field is "not supplied", never 0 (#2338).
	 */
	public function test_optional_int_answers_null_for_empty_or_non_numeric(): void {
		$this->assertNull( \FreeFormCertificate\Core\RequestInput::optional_int( '' ) );
		$this->assertNull( \FreeFormCertificate\Core\RequestInput::optional_int( '  ' ) );
		$this->assertNull( \FreeFormCertificate\Core\RequestInput::optional_int( 'abc' ) );
		$this->assertNull( \FreeFormCertificate\Core\RequestInput::optional_int( '-5' ) );
		$this->assertNull( \FreeFormCertificate\Core\RequestInput::optional_int( array( '1' ) ) );
		$this->assertNull( \FreeFormCertificate\Core\RequestInput::optional_int( null ) );
		$this->assertSame( 0, \FreeFormCertificate\Core\RequestInput::optional_int( '0' ) );
		$this->assertSame( 42, \FreeFormCertificate\Core\RequestInput::optional_int( ' 42 ' ) );
		$this->assertSame( 7, \FreeFormCertificate\Core\RequestInput::optional_int( 7 ) );
	}

	public function test_get_post_optional_int_reads_the_post(): void {
		Functions\when( 'wp_unslash' )->returnArg();
		unset( $_POST['ffc_probe_days'] );
		$this->assertNull( \FreeFormCertificate\Core\RequestInput::get_post_optional_int( 'ffc_probe_days' ) );
		$_POST['ffc_probe_days'] = '';
		$this->assertNull( \FreeFormCertificate\Core\RequestInput::get_post_optional_int( 'ffc_probe_days' ) );
		$_POST['ffc_probe_days'] = '30';
		$this->assertSame( 30, \FreeFormCertificate\Core\RequestInput::get_post_optional_int( 'ffc_probe_days' ) );
		unset( $_POST['ffc_probe_days'] );
	}

	public function test_is_autosave_passes_the_constant_through_the_filter(): void {
		$this->assertFalse( defined( 'DOING_AUTOSAVE' ), 'no test may define DOING_AUTOSAVE: it would hold for the rest of the process' );
		Filters\expectApplied( 'ffc_is_autosave' )->once()->with( false )->andReturnFirstArg();

		$this->assertFalse( RequestInput::is_autosave() );
	}

	public function test_is_autosave_follows_the_filter(): void {
		Filters\expectApplied( 'ffc_is_autosave' )->once()->andReturn( 1 );

		$this->assertTrue( RequestInput::is_autosave() );
	}
}
