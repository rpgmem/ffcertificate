<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Audience\AudienceGroupsReviewMail;
use FreeFormCertificate\Recruitment\RecruitmentAudienceJoin;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * A hire joins the audiences linked to the subject it was hired for (#3211).
 *
 * The readers and writers are the real classes: the `$wpdb` double below
 * answers each query by its table and the values bound to it, from the
 * audiences, memberships, candidates and classifications a test sets. Any
 * other query fails the test. The activity log is switched off in the
 * settings, so it writes nothing.
 *
 * @covers \FreeFormCertificate\Recruitment\RecruitmentAudienceJoin
 * @covers \FreeFormCertificate\Audience\AudienceGroupsReviewMail
 */
class RecruitmentAudienceJoinTest extends TestCase {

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

	/** @var array<int, array{id: int, status: string}> */
	private array $audiences = array();

	/** @var list<array{audience_id: int, user_id: int}> */
	private array $memberships = array();

	/** @var array<int, array{id: int, user_id: int|null}> */
	private array $candidates = array();

	/** @var list<array{id: int, candidate_id: int, adjutancy_id: int, status: string}> */
	private array $classifications = array();

	/** @var array<string, mixed> Options written through update_option(). */
	private array $options = array();

	/** @var bool Whether the audiences module is on. */
	private bool $module_on = true;

	/** @var list<string> Queries the double did not know. */
	private array $unexpected = array();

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
						return array(
							'enable_activity_log'      => 0,
							'module_audiences_enabled' => $this->module_on ? 1 : 0,
						);
					case 'blogname':
						return 'My Site';
					case 'ffc_dashboard_page_id':
						return 5;
					default:
						return array_key_exists( $key, $this->options ) ? $this->options[ $key ] : $default;
				}
			}
		);
		Functions\when( 'update_option' )->alias(
			function ( $key, $value ) {
				$this->options[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( $key ) {
				unset( $this->options[ $key ] );
				return true;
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

		foreach ( array( 1, 2, 3 ) as $id ) {
			$this->audiences[ $id ] = array(
				'id'     => $id,
				'status' => 'active',
			);
		}
		$this->audiences[4] = array(
			'id'     => 4,
			'status' => 'inactive',
		);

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

	/**
	 * The audiences the user belongs to, sorted.
	 *
	 * @return list<int>
	 */
	private function groups(): array {
		$ids = array();
		foreach ( $this->memberships as $membership ) {
			if ( self::USER === $membership['user_id'] ) {
				$ids[] = $membership['audience_id'];
			}
		}
		sort( $ids );
		return $ids;
	}

	private function link( int $adjutancy_id, array $audience_ids ): void {
		$map                                         = $this->options[ RecruitmentAudienceJoin::OPTION ] ?? array();
		$map[ $adjutancy_id ]                        = $audience_ids;
		$this->options[ RecruitmentAudienceJoin::OPTION ] = $map;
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
		$this->wpdb->shouldReceive( 'get_var' )->andReturnUsing( fn( $sql ) => $this->read( 'get_var', (string) $sql ) );
		$this->wpdb->shouldReceive( 'get_row' )->andReturnUsing( fn( $sql ) => $this->read( 'get_row', (string) $sql ) );
		$this->wpdb->shouldReceive( 'get_col' )->andReturnUsing( fn( $sql ) => $this->read( 'get_col', (string) $sql ) );
		$this->wpdb->shouldReceive( 'get_results' )->andReturnUsing( fn( $sql ) => $this->read( 'get_results', (string) $sql ) );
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

		$this->had_wpdb    = array_key_exists( 'wpdb', $GLOBALS );
		$this->wpdb_backup = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']   = $this->wpdb;
	}

	/**
	 * Answer a query by its method, SQL and the table bound to it.
	 *
	 * @return mixed
	 */
	private function read( string $method, string $sql ) {
		$bound = preg_match( '/^Q(\d+):/', $sql, $match ) ? ( $this->prepared[ (int) $match[1] ] ?? array() ) : array( $sql );
		$table = (string) ( $bound[1] ?? '' );
		$key   = $method . ' ' . $table . ' ' . preg_replace( '/^Q\d+:/', '', $sql );

		switch ( $key ) {
			case 'get_col wp_ffc_audiences SELECT id FROM %i':
				return array_map( 'strval', array_keys( $this->audiences ) );
			case 'get_row wp_ffc_audiences SELECT * FROM %i WHERE id = %d':
				$id = (int) $bound[2];
				return isset( $this->audiences[ $id ] ) ? (object) $this->audiences[ $id ] : null;
			case 'get_var wp_ffc_audience_members SELECT COUNT(*) FROM %i WHERE audience_id = %d AND user_id = %d':
				foreach ( $this->memberships as $membership ) {
					if ( (int) $bound[2] === $membership['audience_id'] && (int) $bound[3] === $membership['user_id'] ) {
						return '1';
					}
				}
				return '0';
			case 'get_row wp_ffc_recruitment_candidate SELECT * FROM %i WHERE id = %d':
				$id = (int) $bound[2];
				return isset( $this->candidates[ $id ] ) ? (object) $this->candidates[ $id ] : null;
			case 'get_results wp_ffc_recruitment_candidate SELECT * FROM %i WHERE user_id = %d':
				return array_values(
					array_map(
						static fn( array $row ): object => (object) $row,
						array_filter( $this->candidates, static fn( array $row ): bool => (int) $row['user_id'] === (int) $bound[2] )
					)
				);
			case 'get_results wp_ffc_recruitment_classification SELECT * FROM %i WHERE candidate_id = %d ORDER BY notice_id ASC, adjutancy_id ASC':
				return array_values(
					array_map(
						static fn( array $row ): object => (object) $row,
						array_filter( $this->classifications, static fn( array $row ): bool => $row['candidate_id'] === (int) $bound[2] )
					)
				);
		}
		$this->unexpected[] = $key;
		return null;
	}

	public function test_save_keeps_only_audiences_that_exist_and_reads_back(): void {
		$stored = RecruitmentAudienceJoin::save( 9, array( 2, '1', 2, 0, -3, 99 ) );

		$this->assertSame( array( 2, 1 ), $stored );
		$this->assertSame( array( 2, 1 ), RecruitmentAudienceJoin::audience_ids( 9 ) );
		$this->assertSame( array(), RecruitmentAudienceJoin::audience_ids( 8 ) );
	}

	public function test_saving_nothing_removes_the_subject_and_an_empty_map_deletes_the_option(): void {
		RecruitmentAudienceJoin::save( 9, array( 1 ) );
		RecruitmentAudienceJoin::save( 8, array( 2 ) );

		RecruitmentAudienceJoin::save( 9, array() );
		$this->assertSame( array( 8 => array( 2 ) ), $this->options[ RecruitmentAudienceJoin::OPTION ] );

		RecruitmentAudienceJoin::forget( 8 );
		$this->assertArrayNotHasKey( RecruitmentAudienceJoin::OPTION, $this->options );
	}

	public function test_forget_leaves_other_subjects_and_ignores_an_unknown_one(): void {
		$this->link( 9, array( 1 ) );
		$this->link( 8, array( 2 ) );

		RecruitmentAudienceJoin::forget( 5 );
		RecruitmentAudienceJoin::forget( 9 );

		$this->assertSame( array( 8 => array( 2 ) ), $this->options[ RecruitmentAudienceJoin::OPTION ] );
	}

	public function test_a_damaged_option_reads_as_clean(): void {
		$this->options[ RecruitmentAudienceJoin::OPTION ] = array(
			9   => array( '3', 0, 'x' ),
			0   => array( 1 ),
			'a' => array( 1 ),
			8   => 'not a list',
			7   => array( 0 ),
		);

		$this->assertSame( array( 3 ), RecruitmentAudienceJoin::audience_ids( 9 ) );
		$this->assertSame( array(), RecruitmentAudienceJoin::audience_ids( 8 ) );
		$this->assertSame( array(), RecruitmentAudienceJoin::audience_ids( 7 ) );

		$this->options[ RecruitmentAudienceJoin::OPTION ] = 'broken';
		$this->assertSame( array(), RecruitmentAudienceJoin::audience_ids( 9 ) );
	}

	public function test_one_linked_audience_joins_without_a_mail(): void {
		$this->link( 9, array( 2 ) );

		$this->assertSame( 1, RecruitmentAudienceJoin::join( self::USER, 9, 50 ) );
		$this->assertSame( array( 2 ), $this->groups() );
		$this->assertSame( array(), $this->mails );
	}

	public function test_several_linked_audiences_join_and_ask_for_a_review(): void {
		$this->link( 9, array( 1, 2, 3 ) );

		$this->assertSame( 3, RecruitmentAudienceJoin::join( self::USER, 9, 50 ) );
		$this->assertSame( array( 1, 2, 3 ), $this->groups() );
		$this->assertCount( 1, $this->mails );
		$this->assertSame( 'ana@example.com', $this->mails[0]['to'] );
		$this->assertStringContainsString( AudienceGroupsReviewMail::reason( AudienceGroupsReviewMail::REASON_HIRED ), $this->mails[0]['body'] );
	}

	public function test_an_inactive_an_unknown_and_a_held_audience_are_skipped(): void {
		$this->link( 9, array( 1, 4, 99, 2 ) );
		$this->memberships[] = array(
			'audience_id' => 1,
			'user_id'     => self::USER,
		);

		$this->assertSame( 1, RecruitmentAudienceJoin::join( self::USER, 9, 50 ) );
		$this->assertSame( array( 1, 2 ), $this->groups() );
		$this->assertCount( 1, $this->mails, 'Several audiences are linked, so the person is asked to review them.' );
	}

	public function test_nothing_joined_sends_nothing(): void {
		$this->link( 9, array( 1, 2 ) );
		$this->memberships[] = array(
			'audience_id' => 1,
			'user_id'     => self::USER,
		);
		$this->memberships[] = array(
			'audience_id' => 2,
			'user_id'     => self::USER,
		);

		$this->assertSame( 0, RecruitmentAudienceJoin::join( self::USER, 9, 50 ) );
		$this->assertSame( array(), $this->mails );
	}

	public function test_no_account_no_link_or_the_module_off_joins_nothing(): void {
		$this->link( 9, array( 1, 2 ) );

		$this->assertSame( 0, RecruitmentAudienceJoin::join( 0, 9, 50 ) );
		$this->assertSame( 0, RecruitmentAudienceJoin::join( self::USER, 8, 50 ) );

		$this->module_on = false;
		$this->assertSame( 0, RecruitmentAudienceJoin::join( self::USER, 9, 50 ) );

		$this->assertSame( array(), $this->groups() );
		$this->assertSame( array(), $this->mails );
	}

	public function test_a_hire_joins_its_candidates_account(): void {
		$this->link( 9, array( 3 ) );
		$this->candidates[20] = array(
			'id'      => 20,
			'user_id' => self::USER,
		);

		$joined = RecruitmentAudienceJoin::on_hired(
			(object) array(
				'id'           => 50,
				'candidate_id' => 20,
				'adjutancy_id' => 9,
				'status'       => 'hired',
			)
		);

		$this->assertSame( 1, $joined );
		$this->assertSame( array( 3 ), $this->groups() );
	}

	public function test_a_hire_without_an_account_or_candidate_joins_nothing(): void {
		$this->link( 9, array( 3 ) );
		$this->candidates[20] = array(
			'id'      => 20,
			'user_id' => null,
		);

		foreach ( array( 20, 21 ) as $candidate_id ) {
			$this->assertSame(
				0,
				RecruitmentAudienceJoin::on_hired(
					(object) array(
						'id'           => 50,
						'candidate_id' => $candidate_id,
						'adjutancy_id' => 9,
						'status'       => 'hired',
					)
				)
			);
		}
		$this->assertSame( array(), $this->groups() );
	}

	public function test_an_account_linked_later_joins_for_its_hires_only(): void {
		$this->link( 9, array( 1 ) );
		$this->link( 8, array( 2 ) );
		$this->classifications = array(
			array(
				'id'           => 50,
				'candidate_id' => 20,
				'adjutancy_id' => 9,
				'status'       => 'hired',
			),
			array(
				'id'           => 51,
				'candidate_id' => 20,
				'adjutancy_id' => 8,
				'status'       => 'called',
			),
			array(
				'id'           => 52,
				'candidate_id' => 21,
				'adjutancy_id' => 8,
				'status'       => 'hired',
			),
		);

		$this->assertSame( 1, RecruitmentAudienceJoin::on_linked( 20, self::USER ) );
		$this->assertSame( array( 1 ), $this->groups() );
	}

	public function test_an_account_that_claims_candidacies_joins_for_each_of_them(): void {
		$this->link( 9, array( 1 ) );
		$this->link( 8, array( 2 ) );
		$this->candidates      = array(
			20 => array(
				'id'      => 20,
				'user_id' => self::USER,
			),
			21 => array(
				'id'      => 21,
				'user_id' => self::USER,
			),
			22 => array(
				'id'      => 22,
				'user_id' => 99,
			),
		);
		$this->classifications = array(
			array(
				'id'           => 50,
				'candidate_id' => 20,
				'adjutancy_id' => 9,
				'status'       => 'hired',
			),
			array(
				'id'           => 52,
				'candidate_id' => 21,
				'adjutancy_id' => 8,
				'status'       => 'hired',
			),
			array(
				'id'           => 53,
				'candidate_id' => 22,
				'adjutancy_id' => 8,
				'status'       => 'hired',
			),
		);

		$this->assertSame( 2, RecruitmentAudienceJoin::on_user_linked( self::USER ) );
		$this->assertSame( array( 1, 2 ), $this->groups() );
		$this->assertSame( 0, RecruitmentAudienceJoin::on_user_linked( self::USER ), 'A second pass finds every audience already held.' );
	}
}
