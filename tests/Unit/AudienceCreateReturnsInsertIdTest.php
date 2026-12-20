<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use FreeFormCertificate\Audience\AudienceEnvironmentRepository;
use FreeFormCertificate\Audience\AudienceWriter;

/**
 * Every audience insert returns the id of the row IT inserted, even when
 * something that runs after the insert writes to the database and moves
 * `$wpdb->insert_id` (#3293).
 *
 * The writer that does this is real: the cache version is an option, and the
 * first bump of a domain on a fresh site INSERTs it. A space created first on
 * a new install was reported under that option's id (215 against the real 3).
 * `RecruitmentCreateReturnsInsertIdTest` is the same lesson in the recruitment
 * module (#2245).
 *
 * @covers \FreeFormCertificate\Audience\AudienceEnvironmentRepository::create
 * @covers \FreeFormCertificate\Audience\AudienceEnvironmentRepository::add_holiday
 * @covers \FreeFormCertificate\Audience\AudienceWriter::add_member
 */
class AudienceCreateReturnsInsertIdTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/** The id the insert under test produced. */
	private const OWN_ID = 3;

	/** The id of the row a later write inserted. */
	private const OTHER_ID = 215;

	/** @var Mockery\MockInterface */
	private $wpdb;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		// The grant is audited by default (#2340); the test stands in for that
		// row itself, below, so the real log writes nothing.
		\FreeFormCertificate\Core\ActivityLog::disable_logging();

		global $wpdb;
		$wpdb             = Mockery::mock( 'wpdb' );
		$wpdb->prefix     = 'wp_';
		$wpdb->insert_id  = 0;
		$wpdb->last_error = '';
		$this->wpdb       = $wpdb;

		// A fresh site: no cache-version option exists yet, so the bump adds
		// one, and adding an option is an INSERT that moves insert_id.
		Functions\when( 'get_option' )->alias( static fn( $key, $fallback = false ) => 'ffc_settings' === $key ? array() : $fallback );
		Functions\when( 'update_option' )->alias(
			static function () use ( $wpdb ) {
				$wpdb->insert_id = self::OTHER_ID;
				return true;
			}
		);

		Functions\when( 'wp_cache_get' )->justReturn( false );
		Functions\when( 'wp_cache_set' )->justReturn( true );
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'wp_parse_args' )->alias(
			static function ( $args, $defaults = array() ) {
				return array_merge( $defaults, $args );
			}
		);
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'absint' )->alias(
			static function ( $value ) {
				return abs( (int) $value );
			}
		);

		$this->wpdb->shouldReceive( 'prepare' )->andReturn( 'QUERY' )->byDefault();
		$this->wpdb->shouldReceive( 'insert' )->once()->andReturnUsing(
			static function () use ( $wpdb ) {
				$wpdb->insert_id = self::OWN_ID;
				return 1;
			}
		);
	}

	protected function tearDown(): void {
		\FreeFormCertificate\Core\ActivityLog::enable_logging();
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_create_returns_the_space_id_when_the_first_bump_adds_the_option(): void {
		$this->assertSame(
			self::OWN_ID,
			AudienceEnvironmentRepository::create(
				array(
					'name'        => 'Room',
					'schedule_id' => 10,
				)
			)
		);
	}

	public function test_add_holiday_returns_the_holiday_id_when_the_first_bump_adds_the_option(): void {
		$this->assertSame( self::OWN_ID, AudienceEnvironmentRepository::add_holiday( 10, '2026-12-25', 'Christmas' ) );
	}

	/**
	 * A new member is granted the audience capability, and a grant writes an
	 * activity-log row. The user below stands in for that row: granting moves
	 * insert_id the way the log's INSERT does.
	 */
	public function test_add_member_returns_the_member_id_when_the_grant_writes(): void {
		$wpdb = $this->wpdb;
		$wpdb->shouldReceive( 'get_var' )->andReturn( '0' );

		$user = new class( 42 ) extends \WP_User {
			public function add_cap( $cap, $grant = true ) {
				global $wpdb;
				$wpdb->insert_id = 216;
				parent::add_cap( $cap, $grant );
			}
		};
		Functions\when( 'get_userdata' )->justReturn( $user );

		$this->assertSame( self::OWN_ID, AudienceWriter::add_member( 7, 42 ) );
		$this->assertTrue( $user->has_cap( 'ffc_view_own_audience_bookings' ), 'The grant ran, so the write it stands for happened after the insert.' );
	}
}
