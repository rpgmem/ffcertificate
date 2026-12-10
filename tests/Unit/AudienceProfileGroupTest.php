<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Audience\AudienceProfileGroup;
use FreeFormCertificate\Reregistration\ProfileCompletion;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * The group a person picks before using their dashboard and the app (#3214).
 *
 * AudienceReader, AudienceWriter, AudienceQueryService, AudienceTreeRules
 * and AudienceSelfJoinLimit are the real classes: the `$wpdb` double below
 * answers each query by its SQL text and the values bound to it, as in
 * {@see AudienceFormJoinTest}. Any other query fails the test. The install
 * defines no custom field, so the profile asks for the group alone.
 *
 * The tree every test starts from:
 *
 *     School (1)                 open
 *       Grade 5 (2)              open
 *         Morning (3)            open
 *         Evening (4)            open
 *         Closed (5)             self-join off
 *         Old (6)                inactive
 *       Grade 6 (7)              open, no group under it
 *     Staff (10)                 members only
 *       Teachers (11)            open
 *     Annex (20)                 open
 *       Annex room (21)          self-join off
 *
 * @covers \FreeFormCertificate\Audience\AudienceProfileGroup
 * @covers \FreeFormCertificate\Reregistration\ProfileCompletion
 */
class AudienceProfileGroupTest extends TestCase {

	use MockeryPHPUnitIntegration;

	private const USER = 7;

	/** @var Mockery\MockInterface */
	private $wpdb;

	/** @var mixed The `$wpdb` global an earlier test left, restored afterwards. */
	private $wpdb_backup;

	/** @var bool Whether `$wpdb` was set before this test. */
	private bool $had_wpdb = false;

	/** @var list<array<int, mixed>> Every prepare() call, as its argument list. */
	private array $prepared = array();

	/** @var array<int, array{id: int, parent_id: int|null, name: string, status: string, allow_self_join: int, members_only: int}> */
	private array $audiences = array();

	/** @var list<array{audience_id: int, user_id: int}> */
	private array $memberships = array();

	/** @var list<string> Queries the double did not know. */
	private array $unexpected = array();

	/** @var int The self-join limit stored. */
	private int $limit = 2;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		Functions\when( '__' )->returnArg();
		Functions\when( 'absint' )->alias( static fn( $value ): int => abs( (int) $value ) );
		Functions\when( 'wp_parse_args' )->alias( static fn( $args, $defaults ) => array_merge( $defaults, (array) $args ) );
		Functions\when( 'wp_cache_get' )->justReturn( false );
		Functions\when( 'wp_cache_set' )->justReturn( true );
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'get_userdata' )->alias( static fn( $id ) => self::USER === (int) $id ? new \WP_User( self::USER ) : false );
		Functions\when( 'get_option' )->alias(
			function ( $key, $default = false ) {
				switch ( $key ) {
					case 'ffc_settings':
						return array( 'enable_activity_log' => 0 );
					case 'ffc_aud_max_self_join_groups':
						return $this->limit;
					default:
						return $default;
				}
			}
		);

		$this->audiences = array();
		$this->add_audience( 1, null, 'School' );
		$this->add_audience( 2, 1, 'Grade 5' );
		$this->add_audience( 3, 2, 'Morning' );
		$this->add_audience( 4, 2, 'Evening' );
		$this->add_audience( 5, 2, 'Closed', 'active', 0 );
		$this->add_audience( 6, 2, 'Old', 'inactive' );
		$this->add_audience( 7, 1, 'Grade 6' );
		$this->add_audience( 10, null, 'Staff', 'active', 1, 1 );
		$this->add_audience( 11, 10, 'Teachers' );
		$this->add_audience( 20, null, 'Annex' );
		$this->add_audience( 21, 20, 'Annex room', 'active', 0 );

		$this->memberships = array();
		$this->prepared    = array();
		$this->unexpected  = array();
		$this->limit       = 2;

		$this->install_wpdb();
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

	protected function assertPostConditions(): void {
		$this->assertSame( array(), $this->unexpected, 'The $wpdb double received a query it does not know.' );
	}

	private function add_audience( int $id, ?int $parent, string $name, string $status = 'active', int $self_join = 1, int $members_only = 0 ): void {
		$this->audiences[ $id ] = array(
			'id'              => $id,
			'parent_id'       => $parent,
			'name'            => $name,
			'status'          => $status,
			'allow_self_join' => $self_join,
			'members_only'    => $members_only,
		);
	}

	private function join_group( int $audience_id ): void {
		$this->memberships[] = array(
			'audience_id' => $audience_id,
			'user_id'     => self::USER,
		);
	}

	/**
	 * The groups the user belongs to, sorted.
	 *
	 * @return list<int>
	 */
	private function groups(): array {
		$ids = array_map( static fn( array $m ): int => $m['audience_id'], $this->memberships );
		sort( $ids );
		return $ids;
	}

	/**
	 * The ids on offer.
	 *
	 * @return list<int>
	 */
	private function offered(): array {
		return array_column( AudienceProfileGroup::state( self::USER )['choices'], 'id' );
	}

	private function holds( int $audience_id, int $user_id ): bool {
		foreach ( $this->memberships as $membership ) {
			if ( $membership['audience_id'] === $audience_id && $membership['user_id'] === $user_id ) {
				return true;
			}
		}
		return false;
	}

	private function person(): \WP_User {
		$user        = new \WP_User( self::USER );
		$user->roles = array( 'subscriber' );
		return $user;
	}

	public function test_the_lowest_open_groups_are_offered_with_their_chain(): void {
		$this->assertSame(
			array(
				array(
					'id'   => 20,
					'name' => 'Annex',
					'path' => array( 'Annex' ),
				),
				array(
					'id'   => 4,
					'name' => 'Evening',
					'path' => array( 'School', 'Grade 5', 'Evening' ),
				),
				array(
					'id'   => 3,
					'name' => 'Morning',
					'path' => array( 'School', 'Grade 5', 'Morning' ),
				),
				array(
					'id'   => 7,
					'name' => 'Grade 6',
					'path' => array( 'School', 'Grade 6' ),
				),
			),
			AudienceProfileGroup::state( self::USER )['choices'],
			'a closed or inactive group, a group with an open one under it and a members-only tree are not offered'
		);
		$this->assertTrue( AudienceProfileGroup::required( self::USER ) );
	}

	public function test_a_membership_at_the_lowest_level_is_enough(): void {
		$this->join_group( 3 );
		$this->assertTrue( AudienceProfileGroup::state( self::USER )['satisfied'] );
		$this->assertFalse( AudienceProfileGroup::required( self::USER ) );
	}

	public function test_a_membership_higher_up_does_not_count(): void {
		$this->join_group( 2 );
		$this->assertTrue( AudienceProfileGroup::required( self::USER ) );
	}

	public function test_a_group_whose_children_are_all_closed_is_the_lowest_reachable(): void {
		$this->join_group( 20 );
		$this->assertFalse( AudienceProfileGroup::required( self::USER ) );
	}

	public function test_a_members_only_tree_is_offered_to_its_members(): void {
		$this->assertNotContains( 11, $this->offered() );
		$this->join_group( 11 );
		$this->assertContains( 11, $this->offered() );
		$this->assertFalse( AudienceProfileGroup::required( self::USER ), 'one tree is enough' );
	}

	public function test_nothing_is_asked_when_no_tree_offers_a_group(): void {
		foreach ( $this->audiences as $id => $audience ) {
			$this->audiences[ $id ]['allow_self_join'] = 0;
		}
		$this->assertSame( array(), $this->offered() );
		$this->assertFalse( AudienceProfileGroup::required( self::USER ) );
		$this->assertFalse( AudienceProfileGroup::required( 0 ), 'nobody signed in' );
	}

	public function test_joining_replaces_a_membership_higher_up(): void {
		$this->join_group( 2 );
		$this->assertSame( AudienceProfileGroup::JOINED, AudienceProfileGroup::join( self::USER, 3 ) );
		$this->assertSame( array( 3 ), $this->groups() );
	}

	public function test_a_group_already_held_is_left_alone(): void {
		$this->join_group( 3 );
		$this->assertSame( AudienceProfileGroup::ALREADY, AudienceProfileGroup::join( self::USER, 3 ) );
		$this->assertSame( array( 3 ), $this->groups() );
	}

	public function test_a_group_that_is_not_offered_is_refused(): void {
		foreach ( array( 2, 5, 6, 11, 21, 999 ) as $audience_id ) {
			$this->assertSame( AudienceProfileGroup::REFUSED, AudienceProfileGroup::join( self::USER, $audience_id ), (string) $audience_id );
		}
		$this->assertSame( AudienceProfileGroup::REFUSED, AudienceProfileGroup::join( 0, 3 ), 'nobody signed in' );
		$this->assertSame( array(), $this->groups() );
	}

	public function test_the_limit_keeps_the_groups_held(): void {
		$this->limit = 1;
		$this->join_group( 10 );
		$this->assertSame( AudienceProfileGroup::LIMIT, AudienceProfileGroup::join( self::USER, 3 ) );
		$this->assertSame( array( 10 ), $this->groups() );
	}

	public function test_the_profile_asks_for_the_group_and_saves_it(): void {
		$user = $this->person();
		$this->assertSame( array( ProfileCompletion::MISSING_GROUP ), ProfileCompletion::missing( $user ) );
		$this->assertTrue( ProfileCompletion::required( $user ) );

		$this->assertSame( array( 'Choose your group.' ), ProfileCompletion::save( $user, array() ) );
		$this->assertSame( array(), $this->groups() );

		$this->assertSame( array(), ProfileCompletion::save( $user, array(), 4 ) );
		$this->assertSame( array( 4 ), $this->groups() );
		$this->assertFalse( ProfileCompletion::required( $user ) );
	}

	public function test_the_profile_says_why_a_group_was_not_joined(): void {
		$user = $this->person();
		$this->assertSame( array( 'This group cannot be chosen. Choose another one.' ), ProfileCompletion::save( $user, array(), 2 ) );

		$this->limit = 1;
		$this->join_group( 10 );
		$this->assertSame(
			array( 'You are already in as many groups as you may join. Ask an administrator to move you.' ),
			ProfileCompletion::save( $user, array(), 3 )
		);
		$this->assertSame( array(), ProfileCompletion::group_error( AudienceProfileGroup::JOINED ) );
	}

	private function install_wpdb(): void {
		$this->wpdb            = Mockery::mock( 'wpdb' );
		$this->wpdb->prefix    = 'wp_';
		$this->wpdb->insert_id = 0;

		$this->wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			function ( ...$args ) {
				$flat             = 2 === count( $args ) && is_array( $args[1] ) ? array_merge( array( $args[0] ), $args[1] ) : $args;
				$this->prepared[] = $flat;
				return 'Q' . ( count( $this->prepared ) - 1 ) . ':' . $flat[0];
			}
		);
		$this->wpdb->shouldReceive( 'get_var' )->andReturnUsing( fn( $sql ) => $this->read_var( (string) $sql ) );
		$this->wpdb->shouldReceive( 'get_row' )->andReturnUsing( fn( $sql ) => $this->read_row( (string) $sql ) );
		$this->wpdb->shouldReceive( 'get_results' )->andReturnUsing( fn( $sql ) => $this->read_results( (string) $sql ) );
		$this->wpdb->shouldReceive( 'insert' )->andReturnUsing(
			function ( $table, $data ) {
				if ( 'wp_ffc_audience_members' !== $table ) {
					$this->unexpected[] = 'insert(): ' . $table;
					return false;
				}
				$this->memberships[]   = array(
					'audience_id' => (int) $data['audience_id'],
					'user_id'     => (int) $data['user_id'],
				);
				$this->wpdb->insert_id = count( $this->memberships );
				return 1;
			}
		);
		$this->wpdb->shouldReceive( 'delete' )->andReturnUsing(
			function ( $table, $where ) {
				if ( 'wp_ffc_audience_members' !== $table ) {
					$this->unexpected[] = 'delete(): ' . $table;
					return false;
				}
				$before            = count( $this->memberships );
				$this->memberships = array_values(
					array_filter(
						$this->memberships,
						static fn( array $m ): bool => ! ( $m['audience_id'] === (int) $where['audience_id'] && $m['user_id'] === (int) $where['user_id'] )
					)
				);
				return $before - count( $this->memberships );
			}
		);

		$this->had_wpdb    = array_key_exists( 'wpdb', $GLOBALS );
		$this->wpdb_backup = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']   = $this->wpdb;
	}

	/**
	 * The prepare() argument list behind a prepared query string.
	 *
	 * @return array<int, mixed>
	 */
	private function bound( string $sql ): array {
		if ( preg_match( '/^Q(\d+):/', $sql, $match ) ) {
			return $this->prepared[ (int) $match[1] ] ?? array();
		}
		return array( $sql );
	}

	private function read_var( string $sql ) {
		$bound = $this->bound( $sql );
		if ( false !== strpos( $sql, 'SELECT COUNT(*) FROM %i WHERE audience_id = %d AND user_id = %d' ) ) {
			// AudienceReader::is_member().
			return $this->holds( (int) $bound[2], (int) $bound[3] ) ? '1' : '0';
		}
		if ( false !== strpos( $sql, 'a.allow_self_join = 1' ) && false !== strpos( $sql, 'COUNT(*)' ) ) {
			// AudienceQueryService::count_user_self_join_memberships().
			$user = (int) $bound[3];
			return (string) count(
				array_filter(
					$this->memberships,
					fn( array $m ): bool => $m['user_id'] === $user && 1 === $this->audiences[ $m['audience_id'] ]['allow_self_join']
				)
			);
		}
		$this->unexpected[] = 'get_var(): ' . $sql;
		return null;
	}

	private function read_row( string $sql ) {
		$bound = $this->bound( $sql );
		if ( false !== strpos( $sql, 'SELECT * FROM %i WHERE id = %d' ) ) {
			// AudienceReader::get_by_id().
			$id = (int) $bound[2];
			return isset( $this->audiences[ $id ] ) ? (object) $this->audiences[ $id ] : null;
		}
		$this->unexpected[] = 'get_row(): ' . $sql;
		return null;
	}

	private function read_results( string $sql ) {
		$bound = $this->bound( $sql );
		if ( false !== strpos( $sql, 'SELECT * FROM %i WHERE status = %s' ) ) {
			// AudienceReader::get_all( array( 'status' => 'active' ) ).
			$rows = array();
			foreach ( $this->audiences as $audience ) {
				if ( $audience['status'] === $bound[2] ) {
					$rows[] = (object) $audience;
				}
			}
			return $rows;
		}
		if ( false !== strpos( $sql, 'SELECT * FROM %i WHERE parent_id = %d' ) ) {
			// AudienceReader::get_children(), for the descendants of a restriction (#3210).
			$rows = array();
			foreach ( $this->audiences as $audience ) {
				if ( $audience['parent_id'] === (int) $bound[2] ) {
					$rows[] = (object) $audience;
				}
			}
			return $rows;
		}
		if ( false !== strpos( $sql, 'SELECT audience_id, user_id FROM %i' ) ) {
			// AudienceReader::get_member_ids_by_audience(), for the editor's picker.
			return array_map(
				static fn( array $m ): array => array(
					'audience_id' => (string) $m['audience_id'],
					'user_id'     => (string) $m['user_id'],
				),
				$this->memberships
			);
		}
		if ( false !== strpos( $sql, 'm.id AS membership_id' ) ) {
			// AudienceReader::membership_rows_in().
			$user = (int) $bound[3];
			$ids  = array_map( 'intval', array_slice( $bound, 4 ) );
			$rows = array();
			foreach ( $this->memberships as $index => $membership ) {
				if ( $membership['user_id'] === $user && in_array( $membership['audience_id'], $ids, true ) ) {
					$audience = $this->audiences[ $membership['audience_id'] ];
					$rows[]   = array(
						'id'              => (string) $audience['id'],
						'name'            => $audience['name'],
						'allow_self_join' => (string) $audience['allow_self_join'],
						'membership_id'   => (string) ( $index + 1 ),
					);
				}
			}
			return $rows;
		}
		if ( false !== strpos( $sql, 'CASE WHEN m.id IS NOT NULL THEN 1 ELSE 0 END AS is_member' ) ) {
			// AudienceQueryService::find_user_joinable_audiences().
			$user = (int) $bound[3];
			$rows = array();
			foreach ( $this->audiences as $audience ) {
				if ( 'active' === $audience['status'] ) {
					$rows[] = array(
						'id'              => (string) $audience['id'],
						'name'            => $audience['name'],
						'color'           => '',
						'parent_id'       => null === $audience['parent_id'] ? null : (string) $audience['parent_id'],
						'allow_self_join' => (string) $audience['allow_self_join'],
						'is_member'       => $this->holds( $audience['id'], $user ) ? '1' : '0',
					);
				}
			}
			return $rows;
		}
		if ( false !== strpos( $sql, 'INNER JOIN %i m ON a.id = m.audience_id' ) ) {
			// AudienceReader::get_user_audiences(), for the profile's field definitions.
			$user = (int) $bound[3];
			$rows = array();
			foreach ( $this->audiences as $audience ) {
				if ( 'active' === $audience['status'] && $this->holds( $audience['id'], $user ) ) {
					$rows[] = (object) $audience;
				}
			}
			return $rows;
		}
		if ( false !== strpos( $sql, 'is_active = 1 ORDER BY' ) ) {
			// CustomFieldReader: this install defines no custom field.
			return array();
		}
		if ( false !== strpos( $sql, 'SELECT * FROM %i WHERE id IN (' ) ) {
			// AudienceReader::prime(), for the ancestry of the field definitions.
			$ids  = array_map( 'intval', array_slice( $bound, 2 ) );
			$rows = array();
			foreach ( $ids as $id ) {
				if ( isset( $this->audiences[ $id ] ) ) {
					$rows[] = (object) $this->audiences[ $id ];
				}
			}
			return $rows;
		}
		if ( false !== strpos( $sql, 'WHERE parent_id IN (' ) ) {
			// AudienceReader::get_descendant_ids_of(), one level at a time.
			$parents = array_map( 'intval', array_slice( $bound, 2 ) );
			$rows    = array();
			foreach ( $this->audiences as $audience ) {
				if ( in_array( $audience['parent_id'], $parents, true ) ) {
					$rows[] = (object) $audience;
				}
			}
			return $rows;
		}
		$this->unexpected[] = 'get_results(): ' . $sql;
		return array();
	}
}
