<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Audience\AudienceCheckinPolicy;
use FreeFormCertificate\Audience\AudiencePostEventForm;
use FreeFormCertificate\Audience\AudienceSeriesCertificate;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * One certificate for a weekly series, after its last date (#3359).
 *
 * The rows come from the object cache, which the readers consult first; the
 * `$wpdb` double answers the series' active dates and the days a person was
 * present, per date, and fails on anything else.
 *
 * @covers \FreeFormCertificate\Audience\AudienceSeriesCertificate
 * @covers \FreeFormCertificate\Audience\AudiencePostEventForm
 * @covers \FreeFormCertificate\Audience\AudienceCheckinPolicy::join_form
 * @covers \FreeFormCertificate\Audience\AudienceAttendanceTarget::terminal_join_completes_attendance
 * @covers \FreeFormCertificate\Audience\AudienceCertificateAutoIssue
 */
class AudienceSeriesCertificateTest extends TestCase {

	use MockeryPHPUnitIntegration;

	private const FORM = 40;

	/** @var array<string, object> Rows the object cache holds, by key. */
	private array $cache = array();

	/** @var list<int> The series' active dates, as `get_series()` reads them. */
	private array $active = array();

	/** @var array<int, array<int, list<string>>> Days present, by date's list and person. */
	private array $present = array();

	/** @var mixed The `$wpdb` global an earlier test left, restored afterwards. */
	private $wpdb_backup;

	/** @var bool Whether `$wpdb` was set before this test. */
	private bool $had_wpdb = false;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		Functions\when( '__' )->returnArg();
		Functions\when( 'wp_cache_get' )->alias( fn( $key ) => $this->cache[ $key ] ?? false );
		Functions\when( 'wp_cache_set' )->justReturn( true );
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'America/Sao_Paulo' ) );
		Functions\when( 'get_post' )->alias(
			static function ( $id ) {
				$post              = new \WP_Post();
				$post->ID          = (int) $id;
				$post->post_type   = 'ffc_form';
				$post->post_status = self::FORM === (int) $id ? 'publish' : 'draft';
				return $post;
			}
		);

		// Three Mondays, 14:00 to 16:00; the first holds the form, its rule
		// asks for two dates out of three, and 9 is only on the last date.
		$this->cache = array(
			'id_2' => (object) array(
				'id'                        => '2',
				'post_event_form_id'        => (string) self::FORM,
				'post_event_window_days'    => '3',
				'post_event_attendees_only' => '1',
			),
		);
		foreach ( array( 5 => '2027-03-01', 6 => '2027-03-08', 7 => '2027-03-15' ) as $id => $day ) {
			$this->cache[ 'id_' . $id ] = (object) array(
				'id'                     => (string) $id,
				'series_id'              => '5',
				'schedule_id'            => '2',
				'status'                 => 'active',
				'booking_date'           => $day,
				'end_date'               => null,
				'start_time'             => '14:00:00',
				'end_time'               => '16:00:00',
				'attendance_mode'        => 'total',
				'attendance_min_percent' => '60',
				'audiences'              => array(),
				'users'                  => 7 === $id ? array( 3, 9 ) : array( 3 ),
			);
		}
		$this->active  = array( 5, 6, 7 );
		$this->present = array();

		$wpdb         = Mockery::mock( 'wpdb' );
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			static fn( $sql, ...$args ) => array(
				'sql'  => $sql,
				'args' => $args,
			)
		);
		// A booking not in the cache is gone.
		$wpdb->shouldReceive( 'get_row' )->andReturn( null );
		$wpdb->shouldReceive( 'get_results' )->andReturnUsing(
			function ( $q ) {
				if ( str_starts_with( $q['sql'], 'SELECT user_id, status FROM %i WHERE audience_booking_id = %d' ) || str_starts_with( $q['sql'], 'SELECT user_id, sent_at, send_count FROM %i WHERE booking_id = %d' ) ) {
					$this->assertSame( 5, $q['args'][1], 'answers and invitations are the first date\'s' );
					return array();
				}
				if ( str_contains( $q['sql'], 'WHERE series_id = %d' ) && 5 === $q['args'][1] ) {
					return array_map(
						fn( int $id ) => (object) array(
							'id'           => (string) $id,
							'booking_date' => $this->cache[ 'id_' . $id ]->booking_date,
						),
						$this->active
					);
				}
				$this->fail( 'Unexpected get_results(): ' . $q['sql'] );
			}
		);
		$wpdb->shouldReceive( 'get_col' )->andReturnUsing(
			function ( $q ) {
				if ( str_starts_with( $q['sql'], "SELECT id FROM %i WHERE status = 'active'" ) ) {
					// Only the last date ended inside the run's reach.
					return array( '7' );
				}
				if ( str_starts_with( $q['sql'], 'SELECT attendance_date FROM %i WHERE booking_id = %d AND user_id = %d' ) ) {
					$this->assertGreaterThan( 0, $q['args'][2], 'nobody without an account is looked up' );
					return $this->present[ (int) $q['args'][1] ][ (int) $q['args'][2] ] ?? array();
				}
				$this->fail( 'Unexpected get_col(): ' . $q['sql'] );
			}
		);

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

	private function date( int $id ): object {
		return $this->cache[ 'id_' . $id ];
	}

	/**
	 * When a date ends, in São Paulo.
	 */
	private function end_of( string $day ): int {
		return ( new \DateTimeImmutable( $day . ' 16:00', new \DateTimeZone( 'America/Sao_Paulo' ) ) )->getTimestamp();
	}

	public function test_the_first_date_carries_the_certificate(): void {
		$this->assertFalse( AudienceSeriesCertificate::is_member( $this->date( 5 ) ) );
		$this->assertTrue( AudienceSeriesCertificate::is_member( $this->date( 6 ) ) );
		$this->assertSame( 5, AudienceSeriesCertificate::owner_id( $this->date( 7 ) ) );
		$this->assertFalse( AudienceSeriesCertificate::is_member( (object) array( 'id' => '8' ) ), 'a booking outside a series' );
		$this->assertSame( 8, AudienceSeriesCertificate::owner_id( (object) array( 'id' => '8' ) ) );

		$this->assertSame( self::FORM, AudiencePostEventForm::settings( $this->date( 5 ) )['form_id'] );
		$this->assertSame( 0, AudiencePostEventForm::settings( $this->date( 6 ) )['form_id'], 'a later date invites and issues nothing' );
		$this->assertSame( self::FORM, AudienceCheckinPolicy::join_form( $this->date( 6 ) ), 'but signs people up on the series\' form' );
	}

	public function test_the_form_opens_when_the_last_date_that_stands_ends(): void {
		$this->assertSame( $this->end_of( '2027-03-15' ), AudiencePostEventForm::opens_at( $this->date( 5 ) ) );

		// The last date cancelled before it happened: the one before is the last held.
		$this->active = array( 5, 6 );
		$this->assertSame( $this->end_of( '2027-03-08' ), AudiencePostEventForm::opens_at( $this->date( 5 ) ) );

		$this->assertSame( $this->end_of( '2027-03-01' ), AudiencePostEventForm::opens_at( (object) ( array( 'series_id' => null ) + (array) $this->date( 5 ) ) ), 'outside a series, the booking itself' );
	}

	public function test_the_series_stands_until_every_date_is_cancelled(): void {
		$first         = $this->date( 5 );
		$first->status = 'cancelled';
		$this->active  = array( 6, 7 );
		$now           = $this->end_of( '2027-03-15' ) + 60;
		$this->present = array(
			6 => array( 3 => array( '2027-03-08' ) ),
			7 => array( 3 => array( '2027-03-15' ) ),
		);

		$this->assertTrue( AudiencePostEventForm::eligibility( $first, 3, $now ), 'a cancelled first date still carries the series' );
		$this->assertTrue( AudiencePostEventForm::is_open( $first, $now ) );

		$this->active = array();
		$this->assertSame( 'cancelled', AudiencePostEventForm::eligibility( $first, 3, $now )->get_error_code() );
		$this->assertFalse( AudiencePostEventForm::is_open( $first, $now ) );
		$this->assertTrue( AudienceSeriesCertificate::cancelled( (object) array( 'status' => 'cancelled' ) ) );
		$this->assertFalse( AudienceSeriesCertificate::cancelled( (object) array( 'status' => 'active' ) ) );
	}

	public function test_the_rule_counts_every_date_and_a_cancelled_one_leaves_it(): void {
		$this->present = array(
			5 => array( 3 => array( '2027-03-01' ) ),
			7 => array( 3 => array( '2027-03-15', '2027-03-16' ) ),
		);

		// 60% of three dates is two: present on the first and the last.
		$this->assertSame( 2, AudienceSeriesCertificate::required( $this->date( 5 ) ) );
		$this->assertTrue( AudienceSeriesCertificate::met( $this->date( 5 ), 3 ) );
		$this->assertSame(
			array(
				5 => array( '2027-03-01' ),
				7 => array( '2027-03-15' ),
			),
			AudienceSeriesCertificate::present( $this->date( 5 ), 3 ),
			'a stray day outside a date is not counted'
		);

		$this->present = array( 5 => array( 3 => array( '2027-03-01' ) ) );
		$this->assertFalse( AudienceSeriesCertificate::met( $this->date( 5 ), 3 ), 'one date of three misses 60%' );

		// The second date cancelled: 60% of two is still two.
		$this->active = array( 5, 7 );
		$this->assertSame( 2, AudienceSeriesCertificate::required( $this->date( 5 ) ) );
		$this->present[7] = array( 3 => array( '2027-03-15' ) );
		$this->assertTrue( AudienceSeriesCertificate::met( $this->date( 5 ), 3 ) );
	}

	public function test_a_single_rule_needs_one_day_anywhere_in_the_series(): void {
		$this->date( 5 )->attendance_mode = 'single';
		$this->assertFalse( AudienceSeriesCertificate::met( $this->date( 5 ), 3 ), 'never present' );
		$this->assertSame( 1, AudienceSeriesCertificate::required( $this->date( 5 ) ) );

		$this->present = array( 6 => array( 3 => array( '2027-03-08' ) ) );
		$this->assertTrue( AudienceSeriesCertificate::met( $this->date( 5 ), 3 ) );
		$this->assertSame( array(), AudienceSeriesCertificate::present( $this->date( 5 ), 0 ), 'no account, no presence' );
	}

	public function test_an_event_wide_date_reads_the_list_of_its_first_space(): void {
		$this->date( 6 )->group_id         = '60';
		$this->date( 6 )->attendance_scope = 'event';
		$this->present                     = array( 60 => array( 3 => array( '2027-03-08' ) ) );

		$this->assertSame( array( 6 => array( '2027-03-08' ) ), AudienceSeriesCertificate::present( $this->date( 5 ), 3 ) );
	}

	public function test_everyone_on_any_date_is_a_participant(): void {
		$this->assertSame( array( 3, 9 ), AudienceSeriesCertificate::people( $this->date( 5 ) ) );

		$now           = $this->end_of( '2027-03-15' ) + 60;
		$this->present = array(
			6 => array( 9 => array( '2027-03-08' ) ),
			7 => array( 9 => array( '2027-03-15' ) ),
		);
		$this->assertTrue( AudiencePostEventForm::eligibility( $this->date( 5 ), 9, $now ), 'admitted to a later date only, and present enough' );
		$this->assertSame( 'absent', AudiencePostEventForm::eligibility( $this->date( 5 ), 3, $now )->get_error_code() );
		$this->assertSame( 'not_participant', AudiencePostEventForm::eligibility( $this->date( 5 ), 4, $now )->get_error_code() );
		$this->assertSame( 'not_open', AudiencePostEventForm::eligibility( $this->date( 5 ), 9, $this->end_of( '2027-03-08' ) + 60 )->get_error_code(), 'not before the last date' );
	}

	public function test_the_hourly_runs_visit_each_series_once_through_its_first_date(): void {
		$this->cache['id_8'] = (object) array( 'id' => '8' );

		$owners = AudienceSeriesCertificate::owners( array( 7, '6', 8, 99 ) );

		$this->assertSame( array( '5', '8' ), array_map( static fn( object $row ): string => (string) $row->id, $owners ) );
	}

	public function test_the_hourly_run_issues_the_series_once_from_its_first_date(): void {
		$first                        = $this->date( 5 );
		$first->post_event_custom     = '1';
		$first->post_event_form_id    = (string) self::FORM;
		$first->post_event_auto_issue = '1';
		$this->present                = array(
			5 => array( 3 => array( '2027-03-01' ) ),
			6 => array( 9 => array( '2027-03-08' ) ),
			7 => array(
				3 => array( '2027-03-15' ),
				9 => array( '2027-03-15' ),
			),
		);
		Functions\when( 'wp_date' )->alias( static fn( $format, $ts = null ) => ( new \DateTimeImmutable( '@' . (int) $ts ) )->setTimezone( new \DateTimeZone( 'America/Sao_Paulo' ) )->format( $format ) );
		$asked  = array();
		$issuer = Mockery::mock( \FreeFormCertificate\Frontend\CertificateProfileIssuer::class );
		$issuer->shouldReceive( 'issue' )->andReturnUsing(
			static function ( int $form_id, int $user_id, int $booking_id ) use ( &$asked ) {
				$asked[] = array( $form_id, $user_id, $booking_id );
				return \FreeFormCertificate\Frontend\CertificateProfileIssuer::ISSUED;
			}
		);

		$issued = \FreeFormCertificate\Audience\AudienceCertificateAutoIssue::scan( $this->end_of( '2027-03-15' ) + 60, $issuer );

		$this->assertSame( 2, $issued );
		$this->assertSame( array( array( self::FORM, 3, 5 ), array( self::FORM, 9, 5 ) ), $asked, 'everyone who met the rule over the series, on its first date' );
		$this->assertSame( 2, \FreeFormCertificate\Audience\AudienceCertificateAutoIssue::pending( $first ) );
	}

	public function test_a_sign_up_at_a_series_date_is_a_check_in(): void {
		$target = new \FreeFormCertificate\Audience\AudienceAttendanceTarget();

		$this->assertFalse( $target->terminal_join_completes_attendance( 7, 3, $this->end_of( '2027-03-15' ) - 600 ), 'the certificate comes after the last date' );
	}
}
