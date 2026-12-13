<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Audience\AudienceCertificateAutoIssue;
use FreeFormCertificate\Frontend\CertificateProfileIssuer;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * The hourly run that issues a booking's certificates from its participants'
 * profiles (#3242): who is issued, who is passed over, and that a second run
 * issues nobody twice.
 *
 * The booking, attendance, invitation and submission reads are the real
 * readers; their tables answer through the `$wpdb` double below, which fails
 * on any statement it does not know. The issuer is a double that records
 * whom it was asked for and answers like a submission that was saved.
 *
 * @covers \FreeFormCertificate\Audience\AudienceCertificateAutoIssue
 */
class AudienceCertificateAutoIssueTest extends TestCase {

	use MockeryPHPUnitIntegration;

	private const FORM = 40;

	private const BOOKING = 5;

	/** @var list<string> People on booking 5. */
	private array $users = array( '7', '8', '9' );

	/** @var array<int, list<string>> Days each person was recorded present. */
	private array $present = array();

	/** @var array<int, string> Submission status naming booking 5, by person. */
	private array $answers = array();

	/** @var list<int> People already invited to booking 5. */
	private array $invited = array();

	/** @var array<string, mixed> Booking 5's columns. */
	private array $row = array();

	/** @var list<int> Whom the issuer was asked for. */
	private array $asked = array();

	/** @var array<int, string> What the issuer answers, by person; ISSUED otherwise. */
	private array $verdicts = array();

	/** @var array<int, mixed> Arguments of the last prepare(). */
	private array $bound = array();

	/** @var mixed */
	private $wpdb_backup;

	private bool $had_wpdb = false;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		Functions\when( '__' )->returnArg();
		Functions\when( 'wp_cache_get' )->justReturn( false );
		Functions\when( 'wp_cache_set' )->justReturn( true );
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'America/Sao_Paulo' ) );
		Functions\when( 'wp_date' )->alias(
			static fn( string $format, ?int $ts = null ) => ( new \DateTimeImmutable( '@' . ( $ts ?? time() ) ) )->setTimezone( new \DateTimeZone( 'America/Sao_Paulo' ) )->format( $format )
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

		$this->row     = array(
			'id'                        => (string) self::BOOKING,
			'schedule_id'               => '2',
			'status'                    => 'active',
			'booking_date'              => '2027-03-01',
			'end_date'                  => '2027-03-02',
			'start_time'                => '09:00:00',
			'end_time'                  => '12:00:00',
			'attendance_mode'           => 'total',
			'attendance_min_percent'    => '100',
			'post_event_custom'         => '1',
			'post_event_form_id'        => (string) self::FORM,
			'post_event_window_days'    => '7',
			'post_event_attendees_only' => '0',
			'post_event_auto_issue'     => '1',
		);
		$this->present = array(
			7 => array( '2027-03-01', '2027-03-02' ),
			8 => array( '2027-03-01' ),
			9 => array( '2027-03-01', '2027-03-02' ),
		);

		$wpdb         = Mockery::mock( 'wpdb' );
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			function ( $sql, ...$args ) {
				$this->bound = is_array( $args[0] ?? null ) ? $args[0] : $args;
				return $sql;
			}
		);
		$wpdb->shouldReceive( 'get_row' )->andReturnUsing( fn( $sql ) => $this->get_row( (string) $sql ) );
		$wpdb->shouldReceive( 'get_col' )->andReturnUsing( fn( $sql ) => $this->get_col( (string) $sql ) );
		$wpdb->shouldReceive( 'get_results' )->andReturnUsing( fn( $sql ) => $this->get_results( (string) $sql ) );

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

	public function test_only_participants_who_met_the_rule_are_issued(): void {
		$result = AudienceCertificateAutoIssue::issue_booking( $this->booking(), $this->after_the_event(), 50, $this->issuer() );

		$this->assertSame( array( 7, 9 ), $this->asked, '8 missed a day of a rule that asks for all of them' );
		$this->assertSame(
			array(
				'tried'  => 2,
				'issued' => 2,
			),
			$result
		);
	}

	public function test_the_rule_applies_even_when_the_form_is_open_to_everyone(): void {
		$this->row['post_event_attendees_only'] = '0';
		$this->present[8]                       = array();

		AudienceCertificateAutoIssue::issue_booking( $this->booking(), $this->after_the_event(), 50, $this->issuer() );

		$this->assertNotContains( 8, $this->asked );
	}

	public function test_someone_outside_the_booking_is_never_issued(): void {
		$this->users = array( '7' );

		AudienceCertificateAutoIssue::issue_booking( $this->booking(), $this->after_the_event(), 50, $this->issuer() );

		$this->assertSame( array( 7 ), $this->asked, '9 attended, but is no longer on the booking' );
	}

	public function test_a_cancelled_booking_issues_nothing(): void {
		$this->row['status'] = 'cancelled';

		$this->assertSame( 0, AudienceCertificateAutoIssue::issue_booking( $this->booking(), $this->after_the_event(), 50, $this->issuer() )['issued'] );
		$this->assertSame( array(), $this->asked );
	}

	public function test_nothing_is_issued_with_the_switch_off_or_outside_the_window(): void {
		$this->row['post_event_auto_issue'] = '0';
		AudienceCertificateAutoIssue::issue_booking( $this->booking(), $this->after_the_event(), 50, $this->issuer() );
		$this->assertSame( array(), $this->asked, 'the switch is off' );

		$this->row['post_event_auto_issue'] = '1';
		AudienceCertificateAutoIssue::issue_booking( $this->booking(), $this->after_the_event() - 2 * HOUR_IN_SECONDS, 50, $this->issuer() );
		$this->assertSame( array(), $this->asked, 'the event has not ended' );

		AudienceCertificateAutoIssue::issue_booking( $this->booking(), $this->after_the_event() + 8 * DAY_IN_SECONDS, 50, $this->issuer() );
		$this->assertSame( array(), $this->asked, 'the window has closed' );
	}

	public function test_a_second_run_issues_nobody_twice(): void {
		AudienceCertificateAutoIssue::issue_booking( $this->booking(), $this->after_the_event(), 50, $this->issuer() );
		$this->asked = array();

		$again = AudienceCertificateAutoIssue::issue_booking( $this->booking(), $this->after_the_event() + HOUR_IN_SECONDS, 50, $this->issuer() );

		$this->assertSame( array(), $this->asked );
		$this->assertSame( 0, $again['issued'] );
	}

	public function test_someone_who_answered_or_was_invited_is_passed_over(): void {
		$this->answers = array( 7 => 'publish' );
		$this->invited = array( 9 );

		AudienceCertificateAutoIssue::issue_booking( $this->booking(), $this->after_the_event(), 50, $this->issuer() );

		$this->assertSame( array(), $this->asked, '7 has a certificate from the booking, 9 completes it through the invitation' );
	}

	public function test_an_answer_saved_while_waiting_for_the_lock_stops_the_issue(): void {
		$issuer = Mockery::mock( CertificateProfileIssuer::class );
		$issuer->shouldReceive( 'issue' )->andReturnUsing(
			function ( int $form_id, int $user_id, int $booking_id, callable $due ) {
				$this->answers[ $user_id ] = 'publish';
				return $due() ? CertificateProfileIssuer::ISSUED : CertificateProfileIssuer::SKIPPED;
			}
		);

		$this->assertSame( 0, AudienceCertificateAutoIssue::issue_booking( $this->booking(), $this->after_the_event(), 50, $issuer )['issued'] );
	}

	public function test_a_profile_that_lacks_a_value_is_tried_but_not_counted_as_issued(): void {
		$this->verdicts = array( 7 => CertificateProfileIssuer::MISSING );

		$this->assertSame(
			array(
				'tried'  => 2,
				'issued' => 1,
			),
			AudienceCertificateAutoIssue::issue_booking( $this->booking(), $this->after_the_event(), 50, $this->issuer() )
		);
	}

	public function test_a_run_stops_at_its_limit_and_the_next_run_goes_on(): void {
		AudienceCertificateAutoIssue::issue_booking( $this->booking(), $this->after_the_event(), 1, $this->issuer() );
		$this->assertSame( array( 7 ), $this->asked );

		AudienceCertificateAutoIssue::issue_booking( $this->booking(), $this->after_the_event(), 1, $this->issuer() );
		$this->assertSame( array( 7, 9 ), $this->asked );
	}

	public function test_the_scan_walks_the_bookings_that_ended_recently(): void {
		$this->assertSame( 2, AudienceCertificateAutoIssue::scan( $this->after_the_event(), $this->issuer() ) );
		$this->assertSame( array( 7, 9 ), $this->asked );
	}

	public function test_pending_counts_who_met_the_rule_and_has_no_certificate(): void {
		$this->assertSame( 2, AudienceCertificateAutoIssue::pending( $this->booking() ) );

		$this->answers = array(
			7 => 'publish',
			9 => 'trash_pending',
		);
		$this->assertSame( 1, AudienceCertificateAutoIssue::pending( $this->booking() ), 'only a published answer is a certificate' );
	}

	private function booking(): object {
		return (object) $this->row;
	}

	/**
	 * An hour after 12:00 on 2027-03-02 in São Paulo (UTC-3).
	 */
	private function after_the_event(): int {
		return ( new \DateTimeImmutable( '2027-03-02 13:00', new \DateTimeZone( 'America/Sao_Paulo' ) ) )->getTimestamp();
	}

	/**
	 * An issuer that records whom it was asked for; an issued person's
	 * submission then names the booking.
	 */
	private function issuer(): CertificateProfileIssuer {
		$issuer = Mockery::mock( CertificateProfileIssuer::class );
		$issuer->shouldReceive( 'issue' )->andReturnUsing(
			function ( int $form_id, int $user_id, int $booking_id, callable $due ) {
				$this->assertSame( self::FORM, $form_id );
				$this->assertSame( self::BOOKING, $booking_id );
				$this->asked[] = $user_id;
				if ( ! $due() ) {
					return CertificateProfileIssuer::SKIPPED;
				}
				$verdict = $this->verdicts[ $user_id ] ?? CertificateProfileIssuer::ISSUED;
				if ( CertificateProfileIssuer::ISSUED === $verdict ) {
					$this->answers[ $user_id ] = 'publish';
				}
				return $verdict;
			}
		);
		return $issuer;
	}

	private function get_row( string $sql ): ?object {
		if ( str_contains( $sql, 'SELECT b.*, e.name as environment_name' ) && self::BOOKING === ( $this->bound[2] ?? null ) ) {
			return $this->booking();
		}

		throw new \RuntimeException( 'Unexpected get_row: ' . $sql . ' ' . json_encode( $this->bound ) );
	}

	/**
	 * @return list<string>
	 */
	private function get_col( string $sql ): array {
		if ( str_starts_with( $sql, 'SELECT id FROM %i WHERE status = \'active\'' ) && 'wp_ffc_audience_bookings' === ( $this->bound[0] ?? null ) ) {
			return 'cancelled' === $this->row['status'] ? array() : array( (string) self::BOOKING );
		}
		if ( str_starts_with( $sql, 'SELECT user_id FROM %i WHERE booking_id = %d' )
			&& array( 'wp_ffc_audience_booking_users', self::BOOKING ) === $this->bound ) {
			return $this->users;
		}
		if ( str_starts_with( $sql, 'SELECT attendance_date FROM %i WHERE booking_id = %d AND user_id = %d' )
			&& 'wp_ffc_audience_attendance' === ( $this->bound[0] ?? null ) && self::BOOKING === ( $this->bound[1] ?? null ) ) {
			return $this->present[ (int) $this->bound[2] ] ?? array();
		}

		throw new \RuntimeException( 'Unexpected get_col: ' . $sql . ' ' . json_encode( $this->bound ) );
	}

	/**
	 * @return array<int, mixed>
	 */
	private function get_results( string $sql ): array {
		if ( str_starts_with( $sql, 'SELECT a.* FROM %i a' ) ) {
			return array();
		}
		if ( str_starts_with( $sql, 'SELECT user_id, status FROM %i WHERE audience_booking_id = %d' )
			&& array( 'wp_ffc_submissions', self::BOOKING ) === $this->bound ) {
			$rows = array();
			foreach ( $this->answers as $user_id => $status ) {
				$rows[] = array(
					'user_id' => (string) $user_id,
					'status'  => $status,
				);
			}
			return $rows;
		}
		if ( str_starts_with( $sql, 'SELECT user_id, sent_at, send_count FROM %i WHERE booking_id = %d' )
			&& array( 'wp_ffc_audience_form_invites', self::BOOKING ) === $this->bound ) {
			return array_map(
				static fn( int $user_id ) => array(
					'user_id'    => (string) $user_id,
					'sent_at'    => '1',
					'send_count' => '1',
				),
				$this->invited
			);
		}

		throw new \RuntimeException( 'Unexpected get_results: ' . $sql . ' ' . json_encode( $this->bound ) );
	}
}
