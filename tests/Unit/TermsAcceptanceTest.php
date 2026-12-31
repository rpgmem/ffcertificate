<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Core\TermsAcceptance;
use FreeFormCertificate\Reregistration\ProfileCompletion;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * The site's terms of use and who accepted which version (#3360).
 *
 * @covers \FreeFormCertificate\Core\TermsAcceptance
 * @covers \FreeFormCertificate\Reregistration\ProfileCompletion
 */
class TermsAcceptanceTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/** @var array<string, mixed> The plugin settings. */
	private array $settings = array();

	/** @var array<int, mixed> The stored acceptance, by user. */
	private array $meta = array();

	/** @var list<array<int, mixed>> Activity log entries written. */
	private array $logged = array();

	/** @var mixed The $wpdb the test replaced. */
	private $wpdb_backup = null;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->settings = array(
			'terms_text'    => ' Be kind. ',
			'terms_version' => 2,
		);
		$this->meta     = array();
		$this->logged   = array();
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_option' )->alias( fn( $key, $default = false ) => 'ffc_settings' === $key ? $this->settings : $default );
		Functions\when( 'get_user_meta' )->alias(
			function ( $user_id, $key ) {
				$this->assertSame( TermsAcceptance::META, $key );
				return $this->meta[ $user_id ] ?? '';
			}
		);
		Functions\when( 'update_user_meta' )->alias(
			function ( $user_id, $key, $value ) {
				$this->assertSame( TermsAcceptance::META, $key );
				$this->meta[ $user_id ] = $value;
				return true;
			}
		);
		Functions\when( 'wp_cache_get' )->justReturn( false );
		Functions\when( 'wp_cache_set' )->justReturn( true );

		$this->wpdb_backup = $GLOBALS['wpdb'] ?? null;
		global $wpdb;
		$wpdb         = Mockery::mock( 'wpdb' );
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( static fn( string $sql, ...$args ): string => $sql );
		$wpdb->shouldReceive( 'get_results' )->andReturn( array() );
		$wpdb->shouldReceive( 'get_col' )->andReturn( array() );
		$wpdb->shouldReceive( 'get_var' )->andReturn( null );
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->wpdb_backup;
		Monkey\tearDown();
		parent::tearDown();
	}

	private function user( int $id ): \WP_User {
		$user        = new \WP_User();
		$user->ID    = $id;
		$user->roles = array( 'subscriber' );
		return $user;
	}

	public function test_terms_are_asked_until_the_current_version_is_accepted(): void {
		$this->assertTrue( TermsAcceptance::active() );
		$this->assertSame( 'Be kind.', TermsAcceptance::text() );
		$this->assertTrue( TermsAcceptance::pending( 7 ) );
		$this->assertSame( array( ProfileCompletion::MISSING_TERMS ), ProfileCompletion::missing( $this->user( 7 ) ) );
		$this->assertTrue( ProfileCompletion::required( $this->user( 7 ) ), 'the app and the dashboard lead to the screen' );

		$this->meta[7] = array(
			'version' => 1,
			'at'      => 1700000000,
		);
		$this->assertFalse( TermsAcceptance::accepted( 7 ), 'an older version is not the current one' );

		$this->meta[7]['version'] = 2;
		$this->assertTrue( TermsAcceptance::accepted( 7 ) );
		$this->assertFalse( TermsAcceptance::pending( 7 ) );
		$this->assertSame( array(), ProfileCompletion::missing( $this->user( 7 ) ) );
	}

	public function test_no_terms_ask_nothing_and_accept_nothing(): void {
		$this->settings['terms_text'] = "  \n ";
		$this->meta[7]                = array(
			'version' => 2,
			'at'      => 1700000000,
		);

		$this->assertFalse( TermsAcceptance::active() );
		$this->assertFalse( TermsAcceptance::pending( 7 ) );
		$this->assertFalse( TermsAcceptance::accepted( 7 ), 'nothing to take as consent' );

		TermsAcceptance::accept( 8, 1700000000 );
		$this->assertArrayNotHasKey( 8, $this->meta );
	}

	public function test_a_version_below_one_reads_as_one(): void {
		$this->settings['terms_version'] = 0;
		$this->assertSame( 1, TermsAcceptance::version() );
	}

	public function test_a_record_that_is_not_one_is_ignored(): void {
		$this->meta[7] = 'yes';
		$this->meta[8] = array( 'version' => 2 );
		$this->assertNull( TermsAcceptance::record( 7 ) );
		$this->assertNull( TermsAcceptance::record( 8 ) );
		$this->assertNull( TermsAcceptance::record( 0 ) );
	}

	public function test_saving_the_screen_without_the_box_ticked_is_refused(): void {
		$errors = ProfileCompletion::save( $this->user( 7 ), array(), 0, false );

		$this->assertSame( array( 'Accept the terms of use to continue.' ), $errors );
		$this->assertArrayNotHasKey( 7, $this->meta );
	}

	public function test_saving_the_screen_with_the_box_ticked_records_the_version_and_the_time(): void {
		$before = time();
		$this->assertSame( array(), ProfileCompletion::save( $this->user( 7 ), array(), 0, true ) );
		$after = time();

		$this->assertSame( 2, $this->meta[7]['version'] );
		$this->assertGreaterThanOrEqual( $before, $this->meta[7]['at'] );
		$this->assertLessThanOrEqual( $after, $this->meta[7]['at'] );
		$this->assertTrue( TermsAcceptance::accepted( 7 ) );
	}

	public function test_an_ffc_administrator_is_never_asked(): void {
		$admin        = $this->user( 9 );
		$admin->roles = array( ProfileCompletion::EXEMPT_ROLE );

		$this->assertFalse( ProfileCompletion::required( $admin ) );
		$this->assertSame( array(), ProfileCompletion::save( $admin, array(), 0, false ) );
		$this->assertArrayNotHasKey( 9, $this->meta );
	}
}
