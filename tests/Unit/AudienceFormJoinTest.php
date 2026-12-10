<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Admin\FormEditorAudienceMetabox;
use FreeFormCertificate\Audience\AudienceFormJoin;
use FreeFormCertificate\Audience\AudienceGroupsReviewMail;
use FreeFormCertificate\Frontend\FormAudience;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * The audience module's side of the group a person declares on a certificate
 * form (#3209): which groups a form offers, and the join once the certificate
 * exists.
 *
 * AudienceReader, AudienceWriter, AudienceQueryService, AudienceTreeRules,
 * AudienceSelfJoinLimit, EmailTemplates and EmailService are the real
 * classes: the `$wpdb` double below answers each query by its SQL text and
 * the values bound to it, from the audiences and memberships a test sets.
 * Any other query fails the test. The activity log is switched off in the
 * settings, so it writes nothing.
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
 *
 * @covers \FreeFormCertificate\Audience\AudienceFormJoin
 * @covers \FreeFormCertificate\Audience\AudienceGroupsReviewMail
 * @covers \FreeFormCertificate\Admin\FormEditorAudienceMetabox
 */
class AudienceFormJoinTest extends TestCase {

	use MockeryPHPUnitIntegration;

	private const USER = 7;

	private const FORM = 40;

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

	/** @var list<array{to: string, subject: string, body: string}> */
	private array $mails = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( 'absint' )->alias( static fn( $value ): int => abs( (int) $value ) );
		Functions\when( 'wp_parse_args' )->alias( static fn( $args, $defaults ) => array_merge( $defaults, (array) $args ) );
		Functions\when( 'sanitize_sql_orderby' )->returnArg();
		Functions\when( 'wp_cache_get' )->justReturn( false );
		Functions\when( 'wp_cache_set' )->justReturn( true );
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'wp_specialchars_decode' )->returnArg();
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		// EmailService derives a text/plain alternative from the HTML body.
		Functions\when( 'wp_strip_all_tags' )->alias( static fn( $s ): string => trim( strip_tags( (string) $s ) ) );
		Functions\when( 'is_email' )->alias( static fn( $email ) => false !== strpos( (string) $email, '@' ) );
		Functions\when( 'get_permalink' )->justReturn( 'https://my.site/dashboard' );
		Functions\when( 'get_bloginfo' )->justReturn( 'My Site' );
		Functions\when( 'home_url' )->justReturn( 'https://my.site' );
		Functions\when( 'wp_date' )->justReturn( '2026' );
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'UTC' ) );
		Functions\when( 'get_option' )->alias(
			function ( $key, $default = false ) {
				switch ( $key ) {
					case 'ffc_settings':
						return array( 'enable_activity_log' => 0 );
					case 'ffc_aud_max_self_join_groups':
						return $this->limit;
					case 'blogname':
						return 'My Site';
					case 'ffc_dashboard_page_id':
						return 5;
					default:
						return $default;
				}
			}
		);
		Functions\when( 'get_userdata' )->alias(
			static function ( $id ) {
				if ( self::USER !== (int) $id ) {
					return false;
				}
				$user               = new \WP_User( self::USER );
				$user->user_email   = 'ana@example.com';
				$user->display_name = 'Ana Souza';
				return $user;
			}
		);
		Functions\when( 'wp_mail' )->alias(
			function ( $to, $subject, $body ) {
				$this->mails[] = compact( 'to', 'subject', 'body' );
				return true;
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

		$this->memberships = array();
		$this->mails       = array();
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

	private function holds( int $audience_id, int $user_id ): bool {
		foreach ( $this->memberships as $membership ) {
			if ( $membership['audience_id'] === $audience_id && $membership['user_id'] === $user_id ) {
				return true;
			}
		}
		return false;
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
		$this->unexpected[] = 'get_results(): ' . $sql;
		return array();
	}

	public function test_the_hook_names_match_the_form_side(): void {
		$this->assertSame( FormAudience::FILTER, AudienceFormJoin::FILTER );
		$this->assertSame( FormAudience::ACTION, AudienceFormJoin::ACTION );
		$this->assertSame( FormAudience::MEMBER_OF_FILTER, AudienceFormJoin::MEMBER_OF_FILTER );
	}

	public function test_the_member_filter_answers_the_offered_groups_the_account_holds(): void {
		$this->join_group( 2 );
		$this->join_group( 4 );

		$this->assertSame( array( 4 ), AudienceFormJoin::filter_member_of( array(), self::USER, array( 3, 4, 7 ) ), 'the ancestor (2) is not among the offered groups' );
		$this->assertSame( array(), AudienceFormJoin::filter_member_of( array(), self::USER, array( 3, 7 ) ) );
		$this->assertSame( 'kept', AudienceFormJoin::filter_member_of( 'kept', 0, array( 3 ) ), 'no account, no answer' );
		$this->assertSame( 'kept', AudienceFormJoin::filter_member_of( 'kept', self::USER, array( 'x' ) ), 'no valid id, no query' );
	}

	public function test_register_hooks_both_names(): void {
		AudienceFormJoin::register();

		$this->assertNotFalse( has_filter( AudienceFormJoin::FILTER, array( AudienceFormJoin::class, 'filter_choices' ) ) );
		$this->assertNotFalse( has_action( AudienceFormJoin::ACTION, array( AudienceFormJoin::class, 'handle_join' ) ) );
		$this->assertNotFalse( has_filter( AudienceFormJoin::MEMBER_FILTER, array( AudienceFormJoin::class, 'filter_member' ) ) );
		$this->assertNotFalse( has_filter( AudienceFormJoin::MEMBER_OF_FILTER, array( AudienceFormJoin::class, 'filter_member_of' ) ) );
		$this->assertSame( FormAudience::MEMBER_FILTER, AudienceFormJoin::MEMBER_FILTER );
	}

	public function test_a_member_of_the_restricted_audience_itself_passes(): void {
		$this->add_audience( 1, null, 'School' );
		$this->join_group( 1 );

		$this->assertTrue( AudienceFormJoin::is_member( self::USER, array( 1 ) ) );
	}

	public function test_a_member_of_a_group_below_the_restricted_audience_passes(): void {
		$this->add_audience( 1, null, 'School' );
		$this->add_audience( 2, 1, 'Grade 5' );
		$this->add_audience( 3, 2, 'Morning' );
		$this->join_group( 3 );

		$this->assertTrue( AudienceFormJoin::is_member( self::USER, array( 1 ) ) );
	}

	public function test_a_member_of_a_parent_does_not_pass_a_restriction_on_its_subgroup(): void {
		$this->add_audience( 1, null, 'School' );
		$this->add_audience( 2, 1, 'Grade 5' );
		$this->join_group( 1 );

		$this->assertFalse( AudienceFormJoin::is_member( self::USER, array( 2 ) ) );
	}

	public function test_a_member_of_another_tree_does_not_pass(): void {
		$this->add_audience( 1, null, 'School' );
		$this->add_audience( 5, null, 'Staff' );
		$this->join_group( 5 );

		$this->assertFalse( AudienceFormJoin::is_member( self::USER, array( 1 ) ) );
	}

	public function test_no_account_or_no_audience_is_never_a_member(): void {
		$this->add_audience( 1, null, 'School' );
		$this->join_group( 1 );

		$this->assertFalse( AudienceFormJoin::is_member( 0, array( 1 ) ) );
		$this->assertFalse( AudienceFormJoin::is_member( self::USER, array() ) );
		$this->assertFalse( AudienceFormJoin::is_member( self::USER, array( 0, -3 ) ) );
	}

	public function test_the_member_filter_keeps_an_earlier_yes_and_refuses_a_malformed_list(): void {
		$this->add_audience( 1, null, 'School' );
		$this->join_group( 1 );

		$this->assertTrue( AudienceFormJoin::filter_member( true, 0, 'x' ), 'An earlier listener that said yes is kept.' );
		$this->assertFalse( AudienceFormJoin::filter_member( false, self::USER, '1' ) );
		$this->assertTrue( AudienceFormJoin::filter_member( false, (string) self::USER, array( '1' ) ) );
	}

	public function test_a_top_level_audience_offers_its_open_groups_at_the_lowest_level(): void {
		$this->assertSame(
			array(
				array(
					'id'   => 3,
					'name' => 'Morning',
					'path' => array( 'School', 'Grade 5', 'Morning' ),
				),
				array(
					'id'   => 4,
					'name' => 'Evening',
					'path' => array( 'School', 'Grade 5', 'Evening' ),
				),
				array(
					'id'   => 7,
					'name' => 'Grade 6',
					'path' => array( 'School', 'Grade 6' ),
				),
			),
			AudienceFormJoin::choices( array( 1 ) )
		);
	}

	public function test_a_group_linked_twice_is_offered_once(): void {
		$ids = array_column( AudienceFormJoin::choices( array( 2, 3, 1 ) ), 'id' );

		$this->assertSame( array( 3, 4, 7 ), $ids );
	}

	public function test_a_members_only_tree_an_unknown_and_an_inactive_audience_offer_nothing(): void {
		$this->assertSame( array(), AudienceFormJoin::choices( array( 10, 99, 6 ) ) );
	}

	public function test_a_group_whose_only_children_are_closed_is_not_offered_in_their_place(): void {
		$this->add_audience( 8, 7, 'Afternoon', 'active', 0 );

		$this->assertSame( array( 3, 4 ), array_column( AudienceFormJoin::choices( array( 1 ) ), 'id' ) );
	}

	public function test_linkable_audiences_are_the_open_groups_and_every_audience_above_one(): void {
		$ids = AudienceFormJoin::linkable_ids();
		sort( $ids );

		// Closed (5), Old (6) and the members-only tree (10, 11) offer nothing.
		$this->assertSame( array( 1, 2, 3, 4, 7 ), $ids );
	}

	public function test_every_linkable_audience_offers_a_choice_and_no_other_does(): void {
		$linkable = AudienceFormJoin::linkable_ids();
		foreach ( array( 1, 2, 3, 4, 5, 6, 7, 10, 11 ) as $id ) {
			$this->assertSame( in_array( $id, $linkable, true ), array() !== AudienceFormJoin::choices( array( $id ) ), 'audience ' . $id );
		}
	}

	public function test_the_editor_stores_only_linkable_audiences(): void {
		$this->assertSame( array( 2, 7 ), FormEditorAudienceMetabox::sanitize( array( 'audiences' => array( '2', 5, 'x', 7, 11, 99 ) ) ) );
		$this->assertSame( array(), FormEditorAudienceMetabox::sanitize( array() ) );
	}

	public function test_the_editor_tab_locks_what_cannot_be_linked_and_names_a_stale_link(): void {
		$this->stub_editor_markup();
		Functions\when( 'get_post_meta' )->justReturn( array( 'audiences' => array( 2, 5 ) ) );

		ob_start();
		( new FormEditorAudienceMetabox() )->render( new \WP_Post( (object) array( 'ID' => 40 ) ) );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'left out of this form when it is saved: Closed.', $html );
		$this->assertMatchesRegularExpression( '/name="ffc_config\[audiences\]\[\]" value="2"/', $html );
		$this->assertDoesNotMatchRegularExpression( '/name="ffc_config\[audiences\]\[\]" value="5"/', $html );

		preg_match( '/data-audiences="([^"]*)"/', $html, $match );
		$flat   = json_decode( html_entity_decode( $match[1], ENT_QUOTES ), true );
		$locked = array_column( array_filter( $flat, static fn( array $node ): bool => ! empty( $node['locked'] ) ), 'id' );
		sort( $locked );
		$this->assertSame( array( 5, 10, 11 ), $locked );
	}

	public function test_the_editor_tab_says_so_when_no_audience_offers_a_group(): void {
		$this->stub_editor_markup();
		Functions\when( 'get_post_meta' )->justReturn( '' );
		foreach ( $this->audiences as $id => $audience ) {
			$this->audiences[ $id ]['allow_self_join'] = 0;
		}

		ob_start();
		( new FormEditorAudienceMetabox() )->render( new \WP_Post( (object) array( 'ID' => 40 ) ) );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'No audience offers a group yet.', $html );
		$this->assertStringNotContainsString( 'ffc-transfer-list', $html );
	}

	/**
	 * What the editor tab and its picker print with.
	 */
	private function stub_editor_markup(): void {
		Functions\when( 'esc_html_e' )->alias( static function ( $text ): void {
			echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- test double.
		} );
		Functions\when( 'esc_attr_e' )->alias( static function ( $text ): void {
			echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- test double.
		} );
		Functions\when( 'esc_attr__' )->returnArg();
		Functions\when( 'esc_attr' )->alias( static fn( $text ): string => htmlspecialchars( (string) $text, ENT_QUOTES ) );
		Functions\when( 'wp_json_encode' )->alias( static fn( $data ) => json_encode( $data ) );
	}

	public function test_the_filter_answers_for_the_ids_it_is_given(): void {
		$answer = AudienceFormJoin::filter_choices( array(), self::FORM, array( '4' ) );

		$this->assertSame( array( 4 ), array_column( $answer, 'id' ) );
		$this->assertSame( 'kept', AudienceFormJoin::filter_choices( 'kept', self::FORM, 'not a list' ) );
	}

	public function test_a_plain_join_adds_the_membership(): void {
		$this->assertSame( AudienceFormJoin::JOINED, AudienceFormJoin::join( self::USER, 3, self::FORM, 300 ) );

		$this->assertSame( array( 3 ), $this->groups() );
		$this->assertSame( array(), $this->mails );
	}

	public function test_the_action_callback_joins_too(): void {
		AudienceFormJoin::handle_join( (string) self::USER, '4', self::FORM, 300 );

		$this->assertSame( array( 4 ), $this->groups() );
	}

	public function test_a_member_already_in_the_group_is_left_alone(): void {
		$this->join_group( 3 );
		$this->limit = 1;

		$this->assertSame( AudienceFormJoin::ALREADY, AudienceFormJoin::join( self::USER, 3, self::FORM, 300 ) );
		$this->assertSame( array( 3 ), $this->groups() );
		$this->assertSame( array(), $this->mails );
	}

	public function test_a_membership_in_an_ancestor_moves_down_to_the_chosen_group(): void {
		$this->join_group( 1 );
		$this->join_group( 2 );
		$this->limit = 2;

		$this->assertSame( AudienceFormJoin::JOINED, AudienceFormJoin::join( self::USER, 3, self::FORM, 300 ) );
		$this->assertSame( array( 3 ), $this->groups() );
	}

	public function test_an_ancestor_placed_by_an_administrator_is_replaced_without_counting(): void {
		$this->audiences[2]['allow_self_join'] = 0;
		$this->join_group( 2 );
		$this->join_group( 7 );
		$this->limit = 2;

		$this->assertSame( AudienceFormJoin::JOINED, AudienceFormJoin::join( self::USER, 3, self::FORM, 300 ) );
		$this->assertSame( array( 3, 7 ), $this->groups() );
	}

	public function test_the_limit_keeps_the_groups_and_sends_the_review_mail(): void {
		$this->join_group( 4 );
		$this->join_group( 7 );
		$this->limit = 2;

		$this->assertSame( AudienceFormJoin::LIMIT, AudienceFormJoin::join( self::USER, 3, self::FORM, 300 ) );

		$this->assertSame( array( 4, 7 ), $this->groups() );
		$this->assertCount( 1, $this->mails );
		$this->assertSame( 'ana@example.com', $this->mails[0]['to'] );
		$this->assertSame( 'Review your groups on My Site', $this->mails[0]['subject'] );
		$this->assertStringContainsString( 'Hello Ana Souza,', $this->mails[0]['body'] );
		$this->assertStringContainsString( AudienceGroupsReviewMail::reason( AudienceGroupsReviewMail::REASON_LIMIT ), $this->mails[0]['body'] );
		$this->assertStringContainsString( 'https://my.site/dashboard', $this->mails[0]['body'] );
		$this->assertStringContainsString( '<!DOCTYPE html>', $this->mails[0]['body'] );
	}

	/**
	 * @dataProvider refused_joins
	 */
	public function test_a_group_that_is_not_on_offer_is_refused( int $user_id, int $audience_id ): void {
		$this->assertSame( AudienceFormJoin::REFUSED, AudienceFormJoin::join( $user_id, $audience_id, self::FORM, 300 ) );
		$this->assertSame( array(), $this->groups() );
		$this->assertSame( array(), $this->mails );
	}

	/**
	 * @return array<string, array{0: int, 1: int}>
	 */
	public static function refused_joins(): array {
		return array(
			'no account'           => array( 0, 3 ),
			'a group with groups'  => array( self::USER, 2 ),
			'self-join off'        => array( self::USER, 5 ),
			'inactive'             => array( self::USER, 6 ),
			'a members-only tree'  => array( self::USER, 11 ),
			'an unknown audience'  => array( self::USER, 99 ),
		);
	}

	public function test_the_review_mail_needs_a_known_reason_and_an_address(): void {
		$this->assertFalse( AudienceGroupsReviewMail::send( self::USER, 'unknown' ) );
		$this->assertFalse( AudienceGroupsReviewMail::send( 99, AudienceGroupsReviewMail::REASON_LIMIT ) );
		$this->assertSame( '', AudienceGroupsReviewMail::reason( 'unknown' ) );
		$this->assertSame( array(), $this->mails );
	}
}
