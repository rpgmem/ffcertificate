<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Audience\AudienceNoticeSegments;
use Mockery;
use PHPUnit\Framework\TestCase;

/**
 * The audiences offered to Site PWA's App notice as groups (#3107).
 *
 * @covers \FreeFormCertificate\Audience\AudienceNoticeSegments
 */
final class AudienceNoticeSegmentsTest extends TestCase {

	use \Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;

	/**
	 * The audiences: id => [ name, parent id or 0, status, colour (optional) ].
	 *
	 * @var array<int, array{0: string, 1: int, 2: string, 3?: string}>
	 */
	private array $audiences = array();

	/**
	 * The members: audience id => user ids.
	 *
	 * @var array<int, list<int>>
	 */
	private array $members = array();

	/**
	 * The arguments the last prepare() bound.
	 *
	 * @var list<mixed>
	 */
	private array $bound = array();

	/**
	 * The cursor and size of each member page read.
	 *
	 * @var list<array{0: int, 1: int}>
	 */
	private array $pages = array();

	/** @var mixed The `$wpdb` global an earlier test left, restored afterwards. */
	private $wpdb_backup;

	/** @var bool Whether `$wpdb` was set before this test. */
	private bool $had_wpdb = false;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'wp_parse_args' )->alias( static fn( $args, $defaults ) => array_merge( $defaults, $args ) );
		Functions\when( 'sanitize_sql_orderby' )->returnArg();

		$wpdb         = Mockery::mock( 'wpdb' );
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			function ( $sql, ...$args ) {
				$this->bound = is_array( $args[0] ?? null ) ? array_values( $args[0] ) : $args;
				return $sql;
			}
		);
		$wpdb->shouldReceive( 'get_results' )->andReturnUsing( fn( $sql ) => $this->answer_results( (string) $sql ) );
		$wpdb->shouldReceive( 'get_col' )->andReturnUsing( fn( $sql ) => $this->answer_col( (string) $sql ) );

		$this->had_wpdb    = array_key_exists( 'wpdb', $GLOBALS );
		$this->wpdb_backup = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']   = $wpdb;
	}

	protected function tearDown(): void {
		if ( $this->had_wpdb ) {
			$GLOBALS['wpdb'] = $this->wpdb_backup;
		} else {
			unset( $GLOBALS['wpdb'] );
		}
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Answer AudienceReader::get_all(): by status, or the children of one parent.
	 *
	 * @param string $sql Prepared SQL (the double returns it unchanged).
	 * @return list<object>
	 */
	private function answer_results( string $sql ): array {
		if ( str_contains( $sql, 'SELECT audience_id, user_id' ) ) {
			$rows = array();
			foreach ( $this->members as $audience => $users ) {
				foreach ( $users as $user ) {
					$rows[] = array(
						'audience_id' => (string) $audience,
						'user_id'     => (string) $user,
					);
				}
			}
			return $rows;
		}
		$rows = array();
		foreach ( $this->audiences as $id => $audience ) {
			list( $name, $parent, $status ) = $audience;
			if ( str_contains( $sql, 'parent_id = %d' ) && (int) $this->bound[1] !== $parent ) {
				continue;
			}
			if ( str_contains( $sql, 'status = %s' ) && end( $this->bound ) !== $status ) {
				continue;
			}
			$rows[ $name . "\0" . $id ] = (object) array(
				'id'        => (string) $id,
				'name'      => $name,
				'parent_id' => $parent > 0 ? (string) $parent : null,
				'status'    => $status,
				'color'     => $audience[3] ?? '#ccc',
			);
		}
		ksort( $rows );
		return array_values( $rows );
	}

	/**
	 * Answer AudienceReader::member_page(): the members after the cursor, ascending.
	 *
	 * @param string $sql Prepared SQL (the double returns it unchanged).
	 * @return list<string>
	 */
	private function answer_col( string $sql ): array {
		$this->assertStringContainsString( 'user_id > %d', $sql );
		$after     = (int) $this->bound[ count( $this->bound ) - 2 ];
		$limit     = (int) end( $this->bound );
		$audiences = array_map( 'intval', array_slice( $this->bound, 1, -2 ) );
		$this->pages[] = array( $after, $limit );
		$users     = array();
		foreach ( $audiences as $audience ) {
			foreach ( $this->members[ $audience ] ?? array() as $user ) {
				$users[ $user ] = $user;
			}
		}
		ksort( $users );
		$users = array_slice( array_filter( $users, static fn( int $u ): bool => $u > $after ), 0, $limit );
		return array_map( 'strval', array_values( $users ) );
	}

	public function test_init_hooks_the_one_argument_filter(): void {
		$hooked = array();
		Functions\when( 'add_filter' )->alias(
			static function ( $hook, $callback, $priority = 10, $args = 1 ) use ( &$hooked ) {
				$hooked[ $hook ] = array( $callback, $priority, $args );
				return true;
			}
		);

		AudienceNoticeSegments::init();

		$this->assertSame(
			array( 'site_pwa_notice_segments' => array( array( AudienceNoticeSegments::class, 'sources' ), 10, 1 ) ),
			$hooked
		);
	}

	public function test_options_label_a_child_under_its_parent_and_leave_inactive_ones_out(): void {
		$this->audiences = array(
			3 => array( 'Teachers', 0, 'active' ),
			7 => array( 'Primary', 3, 'active' ),
			9 => array( 'Year 1', 7, 'active' ),
			2 => array( 'Principals', 0, 'active' ),
			5 => array( 'Archived', 0, 'inactive' ),
			6 => array( 'Old branch', 3, 'inactive' ),
		);

		$this->assertSame(
			array(
				2 => 'Principals',
				3 => 'Teachers',
				7 => 'Teachers › Primary',
				9 => 'Teachers › Primary › Year 1',
			),
			AudienceNoticeSegments::options()
		);
	}

	public function test_the_source_joins_the_others_with_the_reader_as_callable(): void {
		$this->audiences = array( 4 => array( 'Staff', 0, 'active' ) );
		$other           = array( 'label' => 'Other', 'options' => array( 'a' => 'A' ), 'users' => 'strlen' );

		$sources = AudienceNoticeSegments::sources( array( 'other' => $other ) );

		$this->assertSame( array( 'other', 'ffc_audiences' ), array_keys( $sources ) );
		$this->assertSame( 'Free Form Certificate: audiences', $sources['ffc_audiences']['label'] );
		$this->assertSame( array( 4 => 'Staff' ), $sources['ffc_audiences']['options'] );
		$this->assertSame( array( AudienceNoticeSegments::class, 'users' ), $sources['ffc_audiences']['users'] );
		$this->assertSame( array( 4 => array( 'name' => 'Staff', 'count' => 0 ) ), $sources['ffc_audiences']['details'], 'No members, and the palette\'s short default colour is not sent.' );
	}

	/**
	 * The details the app's picker draws (#3114): the own name under the
	 * parent, the colour, the people reached with the sub-audiences each
	 * once, and the parent while it is offered.
	 */
	public function test_details_carry_name_colour_reach_and_parent(): void {
		Functions\when( 'get_users' )->alias( static fn( array $args ): array => array_values( array_diff( $args['include'], array( 99 ) ) ) );
		$this->audiences = array(
			3 => array( 'Teachers', 0, 'active', '#D97706' ),
			7 => array( ' Primary ', 3, 'active', '#2563eb' ),
			9 => array( 'Year 1', 7, 'active', 'red' ),
			6 => array( 'Old branch', 3, 'inactive', '#000000' ),
		);
		$this->members   = array(
			3 => array( 10, 11 ),
			7 => array( 11, 12 ),
			9 => array( 13, 99 ),
			6 => array( 14 ),
		);

		$source = AudienceNoticeSegments::sources( array() )['ffc_audiences'];

		$this->assertSame(
			array(
				3 => 'Teachers',
				7 => 'Teachers › Primary',
				9 => 'Teachers › Primary › Year 1',
			),
			$source['options'],
			'The labels keep the whole path, which the notice record keeps.'
		);
		$this->assertSame(
			array(
				3 => array(
					'name'  => 'Teachers',
					'count' => 4,
					'color' => '#d97706',
				),
				7 => array(
					'name'   => 'Primary',
					'count'  => 3,
					'color'  => '#2563eb',
					'parent' => '3',
				),
				9 => array(
					'name'   => 'Year 1',
					'count'  => 1,
					'parent' => '7',
				),
			),
			$source['details'],
			'A deleted account (99) and an inactive branch count for nobody; a colour that is not #rrggbb is left out.'
		);
	}

	public function test_no_active_audience_offers_no_source(): void {
		$this->audiences = array( 5 => array( 'Archived', 0, 'inactive' ) );

		$this->assertSame( array(), AudienceNoticeSegments::sources( array() ) );
	}

	public function test_a_filter_value_that_is_not_an_array_passes_through(): void {
		$this->assertSame( 'broken', AudienceNoticeSegments::sources( 'broken' ) );
		$this->assertNull( AudienceNoticeSegments::sources( null ) );
	}

	public function test_users_include_the_audiences_below_each_once_ascending(): void {
		$this->audiences = array(
			3 => array( 'Teachers', 0, 'active' ),
			7 => array( 'Primary', 3, 'active' ),
			2 => array( 'Principals', 0, 'active' ),
			8 => array( 'Others', 0, 'active' ),
		);
		$this->members   = array(
			3 => array( 40, 10 ),
			7 => array( 20, 10 ),
			2 => array( 30 ),
			8 => array( 99 ),
		);

		$this->assertSame( array( 10, 20, 30, 40 ), AudienceNoticeSegments::users( array( '3', '2' ) ) );
	}

	public function test_users_read_page_by_page_until_a_short_page(): void {
		$this->audiences = array( 3 => array( 'Teachers', 0, 'active' ) );
		$this->members   = array( 3 => range( 1, AudienceNoticeSegments::PAGE + 2 ) );

		$users = AudienceNoticeSegments::users( array( '3' ) );

		$this->assertSame( range( 1, AudienceNoticeSegments::PAGE + 2 ), $users );
		$this->assertSame(
			array( array( 0, AudienceNoticeSegments::PAGE ), array( AudienceNoticeSegments::PAGE, AudienceNoticeSegments::PAGE ) ),
			$this->pages
		);
	}

	public function test_users_ignore_what_is_not_an_audience_id(): void {
		$this->assertSame( array(), AudienceNoticeSegments::users( array( 'x', '-1', '0', array( 1 ), '1.5' ) ) );
		$this->assertSame( array(), AudienceNoticeSegments::users( 'not a list' ) );
		$this->assertSame( array(), $this->pages );
	}
}
