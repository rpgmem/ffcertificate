<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use FreeFormCertificate\Tests\Support\FakeCredentials;
use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Audience\AudienceAdminAttendance;
use FreeFormCertificate\Audience\AudienceFixedCheckinQr;
use FreeFormCertificate\Audience\AudienceAttendanceRoster;
use FreeFormCertificate\Audience\AudienceAttendanceAjax;
use FreeFormCertificate\Audience\AudienceAttendanceExportSource;
use FreeFormCertificate\Audience\AudienceFormInviteScanner;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * The attendance screen's writes, its day choice, its render and the poll
 * it shares with the projected QR (#1947).
 *
 * Everything below the screen runs for real — the booking, check-in window,
 * attendance and invitation readers and writers, the attendance rule and
 * roster, the post-event form's eligibility, the invitation mailer down to a
 * stubbed `wp_mail()`, Capabilities over a stubbed `current_user_can()`,
 * DateFormatter, AdminUI and the geofence registry over `get_option()` —
 * over a `$wpdb` double that answers each read by its SQL text from the rows
 * a test sets, records every write, and fails the test on a query it does
 * not know.
 *
 * @covers \FreeFormCertificate\Audience\AudienceAdminAttendance
 * @covers \FreeFormCertificate\Audience\AudienceAttendanceAjax
 * @covers \FreeFormCertificate\Audience\AudienceAttendanceExportSource
 */
class AudienceAdminAttendanceTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/** 2027-01-15 08:00 UTC. */
	private const NOW = 1800000000;

	private const TODAY = '2027-03-01';

	private const PAGE = 'https://example.org/feedback/';

	/** @var list<string> */
	private array $caps = array( 'ffc_checkin_audiences' );

	/** @var string What `current_time( 'Y-m-d' )` answers. */
	private string $today = self::TODAY;

	/** @var object|null The stored booking 5. */
	private ?object $booking_row = null;

	/** @var list<int> The people on the booking. */
	private array $participants = array( 7, 8 );

	/** @var list<array<string, mixed>> Stored attendance lines. */
	private array $attendance = array();

	/** @var list<array<string, mixed>> Stored check-in windows, oldest first. */
	private array $windows = array();

	/** @var list<array<string, string>> Stored invitation rows. */
	private array $invited = array();

	/**
	 * Terminal rows the double hands back (#2748).
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $terminals = array();

	/** @var list<array<string, string>> Stored submissions answering the form. */
	private array $answers = array();

	/** @var list<array<string, mixed>> Saved geofence locations. */
	private array $locations = array();

	/** @var string The location space 8 names (#3372). */
	private string $space_location = '';

	/** @var list<string> What successive page lookups find: a URL, or '' for no page. */
	private array $pages = array( '' );

	/** @var list<array<int, mixed>> Every write the double received: [op, table, data, where]. */
	private array $writes = array();

	/** @var list<array{0: string, 1: string, 2: string}> Every `wp_mail()` call. */
	private array $mailed = array();

	/** @var list<int> Every user `get_userdata()` was asked for. */
	private array $looked_up = array();

	/** @var array<string, mixed> The `$_POST` an earlier test left. */
	private array $post_backup = array();

	/** @var array<string, mixed> The `$_GET` an earlier test left. */
	private array $get_backup = array();

	/** @var mixed The `$wpdb` global an earlier test left, restored afterwards. */
	private $wpdb_backup;

	/** @var bool Whether `$wpdb` was set before this test. */
	private bool $had_wpdb = false;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		// The page lookup keeps its answers in a transient (#2341): no
		// answer kept, and the search below decides.
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );

		$this->post_backup  = $_POST ?? array();
		$this->get_backup   = $_GET ?? array();
		$_POST              = array();
		$_GET               = array();
		$this->caps         = array( 'ffc_checkin_audiences' );
		$this->today        = self::TODAY;
		$this->booking_row  = $this->booking();
		$this->participants = array( 7, 8 );
		$this->attendance   = array();
		$this->windows      = array();
		$this->invited      = array();
		$this->terminals    = array();
		$this->answers      = array();
		$this->locations    = array();
		$this->space_location = '';
		$this->pages        = array( '' );
		$this->writes       = array();
		$this->mailed       = array();
		$this->looked_up    = array();

		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_attr__' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'esc_html_e' )->alias( static function ( $t ) { echo $t; } );
		Functions\when( '_x' )->returnArg();
		Functions\when( 'number_format_i18n' )->alias( static fn( $n ) => (string) $n );
		Functions\when( '_n' )->alias( static fn( $single, $plural, $n ) => 1 === (int) $n ? $single : $plural );
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'current_time' )->alias( fn() => $this->today );
		Functions\when( 'get_current_user_id' )->justReturn( 3 );
		Functions\when( 'current_user_can' )->alias( fn( $cap ) => in_array( $cap, $this->caps, true ) );
		Functions\when( 'admin_url' )->alias( static fn( $path = '' ) => 'https://example.org/wp-admin/' . $path );
		Functions\when( 'home_url' )->alias( static fn( $p = '' ) => 'https://example.org' . $p );
		Functions\when( 'add_query_arg' )->alias(
			static function ( ...$a ): string {
				return is_array( $a[0] ) ? $a[1] . '?' . http_build_query( $a[0] ) : $a[2] . '?' . $a[0] . '=' . $a[1];
			}
		);
		Functions\when( 'selected' )->justReturn( '' );
		Functions\when( 'checked' )->alias( static fn( $a, $b = true, $echo = true ) => (string) $a === (string) $b ? ' checked' : '' );
		Functions\when( 'disabled' )->justReturn( '' );
		Functions\when( 'wp_nonce_field' )->justReturn( '<input type="hidden" name="_wpnonce" value="n">' );
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'UTC' ) );
		Functions\when( 'wp_date' )->alias( static fn( string $format, int $ts ) => gmdate( $format, $ts ) );
		Functions\when( 'wp_salt' )->justReturn( FakeCredentials::WP_SALT );
		Functions\when( 'wp_cache_get' )->justReturn( false );
		Functions\when( 'wp_cache_set' )->justReturn( true );
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'get_bloginfo' )->justReturn( 'School' );
		Functions\when( 'get_the_title' )->justReturn( 'Evaluation' );
		Functions\when( 'is_email' )->alias( static fn( $e ) => false !== strpos( (string) $e, '@' ) );
		Functions\when( 'get_option' )->alias(
			function ( $key, $default = false ) {
				if ( 'ffc_settings' === $key ) {
					// What DateFormatter reads; e-mails enabled, debug off.
					return array(
						'date_format' => 'Y-m-d',
						'time_format' => 'H:i',
					);
				}
				if ( 'ffc_geofence_locations' === $key ) {
					return $this->locations;
				}
				return $default;
			}
		);
		// Form 40 is published; every other id is a draft form.
		Functions\when( 'get_post' )->alias(
			static function ( $id ) {
				$post              = new \WP_Post();
				$post->post_type   = 'ffc_form';
				$post->post_status = 40 === (int) $id ? 'publish' : 'draft';
				return $post;
			}
		);
		// The form select lists no form; the page lookup finds a page or none.
		Functions\when( 'get_posts' )->alias(
			function ( $args ) {
				if ( 'ffc_form' === ( $args['post_type'] ?? '' ) ) {
					return array();
				}
				$url = count( $this->pages ) > 1 ? array_shift( $this->pages ) : ( $this->pages[0] ?? '' );
				return '' === $url ? array() : array( 11 );
			}
		);
		Functions\when( 'get_post_field' )->justReturn( '<p>[ffc_form id="40"]</p>' );
		Functions\when( 'get_permalink' )->justReturn( self::PAGE );
		Functions\when( 'get_users' )->justReturn(
			array(
				(object) array(
					'ID'           => 7,
					'display_name' => 'Ana',
				),
				(object) array(
					'ID'           => 8,
					'display_name' => 'Bia',
				),
			)
		);
		Functions\when( 'get_userdata' )->alias(
			function ( $id ) {
				$this->looked_up[] = (int) $id;
				return (object) array(
					'display_name' => 'Person ' . $id,
					'user_email'   => 'p' . $id . '@example.org',
				);
			}
		);
		Functions\when( 'wp_mail' )->alias(
			function ( $to, $subject, $body ) {
				$this->mailed[] = array( $to, $subject, $body );
				return true;
			}
		);

		$this->had_wpdb = array_key_exists( 'wpdb', $GLOBALS );
		if ( $this->had_wpdb ) {
			$this->wpdb_backup = $GLOBALS['wpdb'];
		}
		$GLOBALS['wpdb'] = $this->wpdb_double();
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
	 * A `$wpdb` double: `prepare()` binds its arguments into the SQL, reads
	 * are answered by SQL text, writes are recorded and applied.
	 *
	 * @return \Mockery\MockInterface
	 */
	private function wpdb_double() {
		$wpdb            = Mockery::mock( 'wpdb' );
		$wpdb->prefix    = 'wp_';
		$wpdb->insert_id = 0;
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			static function ( $sql, ...$args ) {
				$flat = 1 === count( $args ) && is_array( $args[0] ) ? $args[0] : $args;
				return (string) preg_replace_callback(
					'/%[ids]/',
					static function () use ( &$flat ) {
						return (string) array_shift( $flat );
					},
					$sql
				);
			}
		);
		$wpdb->shouldReceive( 'get_row' )->andReturnUsing(
			function ( $q ) {
				if ( preg_match( '/FROM wp_ffc_audience_bookings b\s.*WHERE b\.id = (\d+)$/s', $q, $m ) ) {
					return 5 === (int) $m[1] && null !== $this->booking_row ? clone $this->booking_row : null;
				}
				if ( 'SELECT * FROM wp_ffc_audience_environments WHERE id = 8' === $q ) {
					return (object) array(
						'id'          => '8',
						'name'        => 'Room 4',
						'location_id' => $this->space_location,
					);
				}
				if ( preg_match( '/^SELECT \* FROM wp_ffc_audience_checkin_windows WHERE booking_id = (\d+) AND window_date = (\S+) ORDER BY id DESC LIMIT 1$/', $q, $m ) ) {
					$found = null;
					foreach ( $this->windows as $row ) {
						if ( (int) $row['booking_id'] === (int) $m[1] && $row['window_date'] === $m[2] ) {
							$found = $row;
						}
					}
					return $found;
				}
				$this->fail( 'Unexpected get_row(): ' . $q );
			}
		);
		$wpdb->shouldReceive( 'get_results' )->andReturnUsing(
			function ( $q ) {
				if ( false !== strpos( $q, 'INNER JOIN wp_ffc_audience_booking_audiences ba' ) ) {
					return array();
				}
				if ( 0 === strpos( $q, 'SELECT user_id, attendance_date FROM wp_ffc_audience_attendance WHERE booking_id = 5 ' ) ) {
					return array_map(
						static fn( $l ) => array(
							'user_id'         => (string) $l['user_id'],
							'attendance_date' => $l['attendance_date'],
						),
						$this->attendance
					);
				}
				if ( preg_match( '/^SELECT id, booking_id, user_id, attendance_date, checked_at, method, marked_by, checkout_due, checked_out_at, checkout_method, checkout_by, mark_reason, entry_environment_id FROM wp_ffc_audience_attendance WHERE booking_id = 5 AND attendance_date = (\S+) ORDER BY/', $q, $m ) ) {
					return array_values( array_filter( $this->attendance, static fn( $l ) => $l['attendance_date'] === $m[1] ) );
				}
				if ( 0 === strpos( $q, 'SELECT user_id, attendance_date, entry_environment_id FROM wp_ffc_audience_attendance WHERE booking_id = 5 ' ) ) {
					return array_map(
						static fn( $l ) => array(
							'user_id'              => (string) $l['user_id'],
							'attendance_date'      => $l['attendance_date'],
							'entry_environment_id' => (string) $l['entry'],
						),
						array_filter( $this->attendance, static fn( $l ) => isset( $l['entry'] ) )
					);
				}
				if ( false !== strpos( $q, 'WHERE b.group_id = 5 AND' ) ) {
					// An event in two spaces (#3348).
					return array(
						(object) array( 'id' => '5', 'environment_id' => '7', 'booking_date' => self::TODAY, 'environment_name' => 'Room 3' ),
						(object) array( 'id' => '6', 'environment_id' => '8', 'booking_date' => self::TODAY, 'environment_name' => 'Room 4' ),
					);
				}
				if ( 0 === strpos( $q, 'SELECT * FROM wp_ffc_audience_terminals WHERE revoked_at IS NULL' ) ) {
					return $this->terminals;
				}
				if ( 'SELECT user_id, sent_at, send_count FROM wp_ffc_audience_form_invites WHERE booking_id = 5' === $q ) {
					return $this->invited;
				}
				if ( 0 === strpos( $q, 'SELECT user_id, status FROM wp_ffc_submissions WHERE audience_booking_id = 5 ' ) ) {
					return $this->answers;
				}
				$this->fail( 'Unexpected get_results(): ' . $q );
			}
		);
		$wpdb->shouldReceive( 'get_col' )->andReturnUsing(
			function ( $q ) {
				if ( 'SELECT user_id FROM wp_ffc_audience_booking_users WHERE booking_id = 5' === $q ) {
					return array_map( 'strval', $this->participants );
				}
				if ( preg_match( '/^SELECT attendance_date FROM wp_ffc_audience_attendance WHERE booking_id = 5 AND user_id = (\d+) AND \(checkout_due = 0 OR checked_out_at IS NOT NULL\) ORDER BY/', $q, $m ) ) {
					$days = array();
					foreach ( $this->attendance as $line ) {
						if ( (int) $line['user_id'] === (int) $m[1] ) {
							$days[] = $line['attendance_date'];
						}
					}
					return $days;
				}
				$this->fail( 'Unexpected get_col(): ' . $q );
			}
		);
		$wpdb->shouldReceive( 'query' )->andReturnUsing(
			function ( $q ) {
				if ( preg_match( '/^UPDATE wp_ffc_audience_checkin_windows SET closed_at = (\d+), closed_by = (\d+) WHERE id = (\d+) AND closed_at IS NULL$/', $q, $m ) ) {
					$this->writes[] = array( 'query', 'wp_ffc_audience_checkin_windows', $q );
					foreach ( $this->windows as $i => $row ) {
						if ( (int) $row['id'] === (int) $m[3] && null === $row['closed_at'] ) {
							$this->windows[ $i ]['closed_at'] = $m[1];
							$this->windows[ $i ]['closed_by'] = $m[2];
							return 1;
						}
					}
					return 0;
				}
				if ( 0 === strpos( $q, 'UPDATE wp_ffc_audience_attendance SET checked_out_at = ' ) ) {
					$this->writes[] = array( 'query', 'wp_ffc_audience_attendance', $q );
					return 1;
				}
				if ( 0 === strpos( $q, 'INSERT IGNORE INTO wp_ffc_audience_attendance ' ) || 0 === strpos( $q, 'INSERT INTO wp_ffc_audience_form_invites ' ) ) {
					$this->writes[] = array( 'query', strtok( substr( $q, strpos( $q, 'INTO ' ) + 5 ), ' ' ), $q );
					return 1;
				}
				$this->fail( 'Unexpected query(): ' . $q );
			}
		);
		$wpdb->shouldReceive( 'insert' )->andReturnUsing(
			function ( $table, $data ) use ( $wpdb ) {
				$this->writes[]  = array( 'insert', $table, $data );
				$wpdb->insert_id = 11;
				return 1;
			}
		);
		$wpdb->shouldReceive( 'update' )->andReturnUsing(
			function ( $table, $data, $where ) {
				$this->writes[] = array( 'update', $table, $data, $where );
				return 1;
			}
		);
		$wpdb->shouldReceive( 'delete' )->andReturnUsing(
			function ( $table, $where ) {
				$this->writes[] = array( 'delete', $table, $where );
				return 1;
			}
		);
		return $wpdb;
	}

	/** A UTC timestamp. */
	private static function utc( string $moment ): int {
		return ( new \DateTimeImmutable( $moment, new \DateTimeZone( 'UTC' ) ) )->getTimestamp();
	}

	private function booking( array $override = array() ): object {
		return (object) array_merge(
			array(
				'id'               => 5,
				'status'           => 'active',
				'booking_date'     => self::TODAY,
				'end_date'         => '2027-03-03',
				'description'      => 'Workshop',
				'environment_name' => 'Room 3',
				'start_time'       => '09:00:00',
				'end_time'         => '12:00:00',
			),
			$override
		);
	}

	private function page(): AudienceAdminAttendance {
		return new AudienceAdminAttendance( 'ffc-scheduling' );
	}

	/**
	 * The labels of the family buttons a render printed.
	 *
	 * @return list<string>
	 */
	private static function button_labels( string $html ): array {
		preg_match_all( '/<(button|a)\b[^>]*\bclass="ffc-btn [^"]*"[^>]*>([^<]*)<\/\1>/', $html, $m );
		return $m[2];
	}

	/**
	 * The writes the double received to one table.
	 *
	 * @return list<array<int, mixed>>
	 */
	private function writes_to( string $table ): array {
		return array_values( array_filter( $this->writes, static fn( $w ) => $table === $w[1] ) );
	}

	public function test_the_day_shown_is_the_one_asked_else_today_else_the_next_else_the_last(): void {
		$days = array( '2027-03-01', '2027-03-03', '2027-03-05' );

		$this->assertSame( '2027-03-05', AudienceAdminAttendance::resolve_day( $days, '2027-03-05', '2027-03-03' ) );
		$this->assertSame( '2027-03-03', AudienceAdminAttendance::resolve_day( $days, 'bogus', '2027-03-03' ) );
		$this->assertSame( '2027-03-03', AudienceAdminAttendance::resolve_day( $days, '', '2027-03-02' ) );
		$this->assertSame( '2027-03-05', AudienceAdminAttendance::resolve_day( $days, '', '2027-04-01' ) );
		$this->assertSame( '', AudienceAdminAttendance::resolve_day( array(), '', '2027-04-01' ) );
	}

	public function test_open_keeps_only_known_locations_and_closes_on_its_own(): void {
		$_POST           = array(
			'rotation_seconds'   => '300',
			'geofence_locations' => array( 'loc_a', 'loc_forged' ),
		);
		$this->locations = array( array( 'id' => 'loc_a' ) );

		// At the booking's 09:00 start, the moment its window opens.
		$at = self::utc( '2027-03-01 09:00' );
		$this->assertSame( 'opened', $this->page()->perform( 'open', $this->booking(), self::TODAY, $at ) );

		$this->assertSame(
			array(
				array(
					'insert',
					'wp_ffc_audience_checkin_windows',
					array(
						'booking_id'         => 5,
						'window_date'        => self::TODAY,
						'rotation_seconds'   => 300,
						'opened_at'          => $at,
						// 30 minutes after the booking's 12:00 end, today.
						'closes_at'          => self::utc( '2027-03-01 12:30' ),
						'opened_by'          => 3,
						'geofence_locations' => 'loc_a',
					),
				),
			),
			$this->writes
		);
	}

	public function test_open_is_refused_with_its_reason_once_the_day_has_closed(): void {
		$after_close = self::utc( '2027-03-01 12:30' ) + 60;

		$this->assertSame( 'ended', $this->page()->perform( 'open', $this->booking(), self::TODAY, $after_close ) );
		$this->assertSame( array(), $this->writes, 'No window is opened.' );
		$this->assertSame( 'warning', AudienceAdminAttendance::messages()['ended'][1] );
	}

	public function test_open_is_refused_on_another_day_and_for_a_cancelled_booking(): void {
		$this->assertSame( 'not_today', $this->page()->perform( 'open', $this->booking(), '2027-03-02', self::NOW ) );
		$this->assertSame( 'not_today', $this->page()->perform( 'open', $this->booking( array( 'status' => 'cancelled' ) ), self::TODAY, self::NOW ) );
		$this->assertSame( array(), $this->writes, 'No window is opened.' );
	}

	public function test_close_closes_the_open_window_and_reports_when_none_was(): void {
		$this->windows = array(
			array(
				'id'               => '11',
				'booking_id'       => '5',
				'window_date'      => self::TODAY,
				'rotation_seconds' => '60',
				'opened_at'        => (string) ( self::NOW - 60 ),
				'opened_by'        => '3',
				'closes_at'        => (string) ( self::NOW + 3600 ),
				'closed_at'        => null,
				'closed_by'        => null,
			),
		);

		$this->assertSame( 'closed', $this->page()->perform( 'close', $this->booking(), self::TODAY, self::NOW ) );
		$this->assertSame( 'not_open', $this->page()->perform( 'close', $this->booking(), self::TODAY, self::NOW ) );

		$this->assertCount( 1, $this->writes, 'The window is closed once.' );
		$this->assertSame( 'UPDATE wp_ffc_audience_checkin_windows SET closed_at = ' . self::NOW . ', closed_by = 3 WHERE id = 11 AND closed_at IS NULL', $this->writes[0][2] );
	}

	public function test_mark_records_by_hand_with_who_marked_it(): void {
		$_POST = array( 'mark_user' => '7' );

		$this->assertSame( 'marked', $this->page()->perform( 'mark', $this->booking(), self::TODAY, self::NOW ) );

		$this->assertCount( 1, $this->writes );
		$this->assertStringEndsWith( 'VALUES (5, 7, ' . self::TODAY . ', ' . self::NOW . ', manual, 3)', $this->writes[0][2] );
	}

	// An event that requires a check-out (#2974).
	private function requiring_check_out( array $more = array() ): object {
		return $this->booking(
			$more + array(
				'checkout_required' => '1',
				'checkout_rule'     => 'stay',
				'checkout_min_stay' => '60',
			)
		);
	}

	public function test_a_check_in_by_hand_waits_on_its_check_out(): void {
		$_POST = array( 'mark_user' => '7' );

		$this->assertSame( 'marked', $this->page()->perform( 'mark', $this->requiring_check_out(), self::TODAY, self::NOW ) );

		$this->assertStringEndsWith( 'VALUES (5, 7, ' . self::TODAY . ', ' . self::NOW . ', manual, 3, 1)', $this->writes[0][2] );
	}

	public function test_a_check_out_by_hand_is_recorded_at_the_time_given_by_the_operator(): void {
		$_POST = array(
			'checkout_user' => '7',
			'checkout_time' => '11:30',
		);

		$this->assertSame( 'checked_out', $this->page()->perform( 'checkout', $this->requiring_check_out(), self::TODAY, self::NOW ) );
		$this->assertCount( 1, $this->writes );
		$this->assertStringContainsString( 'SET checked_out_at = ' . self::utc( self::TODAY . ' 11:30' ) . ', checkout_method = manual, checkout_by = NULLIF(3, 0)', $this->writes[0][2] );

		$_POST['checkout_time'] = '25:00';
		$this->assertSame( 'checkout_time_invalid', $this->page()->perform( 'checkout', $this->requiring_check_out(), self::TODAY, self::NOW ) );
		$this->assertCount( 1, $this->writes, 'a time that is not a time records nothing' );
		$this->assertSame( 'error', AudienceAdminAttendance::messages()['checkout_time_invalid'][1] );
	}

	public function test_closing_records_the_pending_check_outs_that_meet_the_stay(): void {
		$this->windows    = array(
			array(
				'id'               => '11',
				'booking_id'       => '5',
				'window_date'      => self::TODAY,
				'rotation_seconds' => '60',
				'opened_at'        => (string) ( self::NOW - 7200 ),
				'opened_by'        => '3',
				'closes_at'        => (string) ( self::NOW + 3600 ),
				'closed_at'        => null,
				'closed_by'        => null,
			),
		);
		$at               = self::utc( self::TODAY . ' 11:00' );
		$this->attendance = array(
			// In for two hours: the stay is met at 11:00.
			array( 'user_id' => 7, 'attendance_date' => self::TODAY, 'checked_at' => $at - 7200, 'method' => 'terminal', 'checkout_due' => '1', 'checked_out_at' => null ),
			// In ten minutes before: still short.
			array( 'user_id' => 8, 'attendance_date' => self::TODAY, 'checked_at' => $at - 600, 'method' => 'terminal', 'checkout_due' => '1', 'checked_out_at' => null ),
		);
		$_POST = array(
			'checkout_pending' => '1',
			'checkout_time'    => '11:00',
		);

		$this->assertSame( 'closed_checkout_partial', $this->page()->perform( 'close', $this->requiring_check_out(), self::TODAY, self::NOW ) );

		$checkouts = array_values( array_filter( $this->writes, static fn( $w ) => 'wp_ffc_audience_attendance' === $w[1] ) );
		$this->assertCount( 1, $checkouts, 'only the stay that was met' );
		$this->assertStringContainsString( 'user_id = 7', $checkouts[0][2] );
		$this->assertSame( 'warning', AudienceAdminAttendance::messages()['closed_checkout_partial'][1] );
	}

	// Closing another space of an event that keeps one list records the
	// check-outs of the event's list (#3348).
	public function test_closing_another_space_of_an_event_wide_list_checks_out_on_the_event_s_list(): void {
		$this->windows    = array(
			array(
				'id'               => '12',
				'booking_id'       => '6',
				'window_date'      => self::TODAY,
				'rotation_seconds' => '60',
				'opened_at'        => (string) ( self::NOW - 7200 ),
				'opened_by'        => '3',
				'closes_at'        => (string) ( self::NOW + 3600 ),
				'closed_at'        => null,
				'closed_by'        => null,
			),
		);
		$at               = self::utc( self::TODAY . ' 11:00' );
		$this->attendance = array(
			array( 'user_id' => 7, 'attendance_date' => self::TODAY, 'checked_at' => $at - 7200, 'method' => 'terminal', 'checkout_due' => '1', 'checked_out_at' => null ),
		);
		$_POST = array(
			'checkout_pending' => '1',
			'checkout_time'    => '11:00',
		);
		$follower = $this->requiring_check_out(
			array(
				'id'               => 6,
				'group_id'         => '5',
				'attendance_scope' => 'event',
			)
		);

		$this->assertSame( 'closed_checkout', $this->page()->perform( 'close', $follower, self::TODAY, self::NOW ) );

		$checkouts = array_values( array_filter( $this->writes, static fn( $w ) => 'wp_ffc_audience_attendance' === $w[1] ) );
		$this->assertCount( 1, $checkouts );
		$this->assertStringContainsString( 'booking_id = 5', $checkouts[0][2] );
	}

	// Another space of an event that keeps one list counts the event's
	// list in its summary and in the check-outs it closes (#3348).
	public function test_another_space_of_an_event_wide_list_counts_the_event_s_list_on_its_screen(): void {
		$this->caps       = array( 'ffc_checkin_audiences', 'ffc_manage_audiences' );
		$this->attendance = array(
			array( 'user_id' => 7, 'attendance_date' => self::TODAY, 'checked_at' => self::NOW, 'method' => 'terminal', 'checkout_due' => '1', 'checked_out_at' => null ),
		);
		$follower = $this->requiring_check_out(
			array(
				'id'               => 6,
				'group_id'         => '5',
				'attendance_scope' => 'event',
			)
		);
		$page     = $this->page();

		$close = new \ReflectionMethod( AudienceAdminAttendance::class, 'render_close_checkout' );
		$close->setAccessible( true );
		ob_start();
		$close->invoke( $page, $follower, self::TODAY, self::NOW );
		$this->assertStringContainsString( '1 person has the check-out pending.', (string) ob_get_clean() );

		$side = new \ReflectionMethod( AudienceAdminAttendance::class, 'render_checkin_side' );
		$side->setAccessible( true );
		ob_start();
		$side->invoke( $page, $follower, self::TODAY, AudienceAttendanceRoster::for_day( $follower, self::TODAY ), self::NOW );
		$this->assertMatchesRegularExpression( '/Terminal<\/dt><dd class="ffc-facts__value">1</', (string) ob_get_clean() );
	}

	public function test_the_list_shows_a_pending_check_out_and_offers_to_record_it(): void {
		$this->booking_row = $this->requiring_check_out();
		$this->attendance  = array(
			array( 'user_id' => 7, 'attendance_date' => self::TODAY, 'checked_at' => self::NOW, 'method' => 'terminal', 'checkout_due' => '1', 'checked_out_at' => null ),
		);
		$_GET = array( 'booking_id' => '5' );

		ob_start();
		$this->page()->render_page();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Check-out pending', $html );
		$this->assertContains( 'Register check-out', self::button_labels( $html ) );
		$this->assertMatchesRegularExpression( '/<input type="time" id="ffc-checkout-time" name="checkout_time"/', $html );
	}

	public function test_saving_the_check_in_tab_stores_the_check_out_rule(): void {
		$this->caps = array( 'ffc_checkin_audiences', 'ffc_manage_audiences' );
		$_POST      = array(
			'checkin_opens'         => '09:00',
			'checkin_closes'        => '12:30',
			'checkout_required'     => '1',
			'checkout_rule'         => 'window',
			'checkout_min_stay'     => '',
			'checkout_opens_before' => '15',
			'checkout_closes_after' => '9999',
		);

		$this->assertSame( 'checkin_saved', $this->page()->perform( 'checkin', $this->booking(), self::TODAY, self::NOW ) );

		$this->assertSame(
			array(
				'checkout_required'     => 1,
				'checkout_rule'         => 'window',
				'checkout_min_stay'     => 60,
				'checkout_opens_before' => 15,
				'checkout_closes_after' => 1440,
			),
			$this->writes_to( 'wp_ffc_audience_bookings' )[1][2],
			'an emptied number keeps the stored one; a wild one is bounded'
		);
	}

	// Another space of an event that keeps one list marks on the first
	// booking's list, among its people, naming this space (#3348).
	public function test_another_space_of_an_event_wide_list_marks_on_the_event_s_list(): void {
		$_POST = array( 'mark_user' => '7' );

		$follower = $this->booking(
			array(
				'id'               => 6,
				'group_id'         => '5',
				'attendance_scope' => 'event',
				'environment_id'   => '8',
			)
		);
		$this->assertSame( 'marked', $this->page()->perform( 'mark', $follower, self::TODAY, self::NOW ) );

		$this->assertCount( 1, $this->writes );
		$this->assertStringEndsWith( 'VALUES (5, 7, ' . self::TODAY . ', ' . self::NOW . ', manual, 3, 8)', $this->writes[0][2] );
	}

	public function test_the_status_names_the_space_a_person_entered_through(): void {
		$this->assertStringContainsString( 'entered through Room 4', AudienceAdminAttendance::status_html( self::NOW, 'qr', '', 'Room 4' ) );
		$this->assertStringNotContainsString( 'ffc-attendance-entry', AudienceAdminAttendance::status_html( self::NOW, 'qr' ) );
	}

	public function test_every_space_of_an_event_wide_list_says_so_and_the_others_link_to_the_first(): void {
		$notice = new \ReflectionMethod( AudienceAdminAttendance::class, 'event_list_notice' );
		$notice->setAccessible( true );
		Functions\when( 'add_query_arg' )->alias( static fn( array $args ): string => '?booking_id=' . $args['booking_id'] . '&date=' . $args['date'] );
		Functions\when( 'wp_sprintf' )->alias( static fn( string $format, array $items ): string => implode( ' and ', $items ) );
		$event = array(
			'group_id'         => '5',
			'attendance_scope' => 'event',
		);

		$first = (string) $notice->invoke( null, $this->booking( $event ), self::TODAY );
		$other = (string) $notice->invoke( null, $this->booking( array( 'id' => 6 ) + $event ), self::TODAY );

		$this->assertStringContainsString( 'Room 3 and Room 4', $first );
		$this->assertStringNotContainsString( '<a ', $first, 'The first space is where the form lives.' );
		$this->assertStringContainsString( 'href="?booking_id=5&date=' . self::TODAY . '"', $other );
		$this->assertSame( '', $notice->invoke( null, $this->booking( array( 'group_id' => '5' ) ), self::TODAY ), 'Per space, no notice.' );
	}

	public function test_every_date_of_a_series_says_it_issues_once_and_the_others_link_to_the_first(): void {
		$notice = new \ReflectionMethod( AudienceAdminAttendance::class, 'series_notice' );
		$notice->setAccessible( true );
		Functions\when( 'add_query_arg' )->alias( static fn( array $args ): string => '?booking_id=' . $args['booking_id'] . '&date=' . $args['date'] );

		$first = (string) $notice->invoke( null, $this->booking( array( 'series_id' => '5' ) ), self::TODAY );
		$other = (string) $notice->invoke( null, $this->booking( array( 'id' => 6, 'series_id' => '5' ) ), self::TODAY );

		$this->assertStringContainsString( 'One certificate for the series', $first );
		$this->assertStringNotContainsString( '<a ', $first, 'The first date is where the form lives.' );
		$this->assertStringContainsString( 'href="?booking_id=5&date=' . self::TODAY . '"', $other, '#3359' );
		$this->assertSame( '', $notice->invoke( null, $this->booking(), self::TODAY ), 'Outside a series, no notice.' );
	}

	public function test_the_screen_of_a_series_date_shows_the_series_notice(): void {
		$this->booking_row = $this->booking( array( 'series_id' => '5' ) );
		$_GET              = array( 'booking_id' => '5' );

		ob_start();
		$this->page()->render_page();

		$this->assertStringContainsString( 'One certificate for the series', (string) ob_get_clean() );
	}

	public function test_mark_refuses_a_stranger_and_a_future_day(): void {
		$_POST = array( 'mark_user' => '99' );

		$this->assertSame( 'failed', $this->page()->perform( 'mark', $this->booking(), self::TODAY, self::NOW ) );
		$this->assertSame( 'future', $this->page()->perform( 'mark', $this->booking(), '2027-03-03', self::NOW ) );
		$this->assertSame( array(), $this->writes, 'No line is recorded.' );
	}

	public function test_unmark_removes_the_line(): void {
		$_POST = array( 'unmark_user' => '7' );

		$this->assertSame( 'unmarked', $this->page()->perform( 'unmark', $this->booking(), self::TODAY, self::NOW ) );

		$this->assertSame(
			array(
				array(
					'delete',
					'wp_ffc_audience_attendance',
					array(
						'booking_id'      => 5,
						'user_id'         => 7,
						'attendance_date' => self::TODAY,
					),
				),
			),
			$this->writes
		);
	}

	// The evening of the booking's day: check-in closed on its own (#3240).
	private static function late(): int {
		return self::utc( self::TODAY . ' 23:00' );
	}

	public function test_a_presence_marked_after_the_window_closed_needs_the_correction_capability(): void {
		$_POST = array(
			'mark_user'   => '7',
			'mark_reason' => 'Signed the paper list',
		);

		$this->assertSame( 'edit_denied', $this->page()->perform( 'mark', $this->booking(), self::TODAY, self::late() ) );
		$this->assertSame( 'edit_denied', $this->page()->perform( 'mark', $this->booking(), '2027-02-28', self::NOW ), 'a past day is closed whatever the clock' );
		$this->assertSame( array(), $this->writes, 'No line is recorded.' );
		$this->assertSame( 'error', AudienceAdminAttendance::messages()['edit_denied'][1] );
	}

	public function test_a_correction_without_a_reason_is_refused(): void {
		$this->caps = array( 'ffc_checkin_audiences', 'ffc_edit_audiences_attendance' );
		$_POST      = array(
			'mark_user'   => '7',
			'mark_reason' => '   ',
		);

		$this->assertSame( 'reason_required', $this->page()->perform( 'mark', $this->booking(), self::TODAY, self::late() ) );
		$this->assertSame( array(), $this->writes );
		$this->assertSame( 'error', AudienceAdminAttendance::messages()['reason_required'][1] );
	}

	public function test_a_correction_with_a_reason_records_it_on_the_line(): void {
		$this->caps = array( 'ffc_checkin_audiences', 'ffc_edit_audiences_attendance' );
		$_POST      = array(
			'mark_user'   => '7',
			'mark_reason' => ' Signed the paper list ',
		);

		$this->assertSame( 'marked', $this->page()->perform( 'mark', $this->booking(), self::TODAY, self::late() ) );

		$this->assertCount( 1, $this->writes );
		$this->assertStringContainsString( 'mark_reason', $this->writes[0][2] );
		$this->assertStringEndsWith( 'VALUES (5, 7, ' . self::TODAY . ', ' . self::late() . ', manual, 3, Signed the paper list)', $this->writes[0][2] );
	}

	public function test_while_the_window_is_open_no_reason_is_asked(): void {
		$_POST = array( 'mark_user' => '7' );
		$at    = self::utc( self::TODAY . ' 10:00' );

		$this->assertFalse( AudienceAdminAttendance::window_closed( $this->booking(), self::TODAY, self::TODAY, $at ) );
		$this->assertSame( 'marked', $this->page()->perform( 'mark', $this->booking(), self::TODAY, $at ) );
		$this->assertStringNotContainsString( 'mark_reason', $this->writes[0][2] );
	}

	public function test_removing_a_presence_after_the_window_closed_follows_the_same_rule(): void {
		$_POST = array(
			'unmark_user' => '7',
			'mark_reason' => 'Marked the wrong person',
		);

		$this->assertSame( 'edit_denied', $this->page()->perform( 'unmark', $this->booking(), self::TODAY, self::late() ) );
		$this->assertSame( array(), $this->writes );

		$this->caps = array( 'ffc_checkin_audiences', 'ffc_edit_audiences_attendance' );
		$this->assertSame( 'unmarked', $this->page()->perform( 'unmark', $this->booking(), self::TODAY, self::late() ) );
		$this->assertCount( 1, $this->writes_to( 'wp_ffc_audience_attendance' ) );

		$_POST['mark_reason'] = '';
		$this->assertSame( 'reason_required', $this->page()->perform( 'unmark', $this->booking(), self::TODAY, self::late() ) );
	}

	public function test_the_window_is_closed_on_a_past_day_and_open_on_a_future_one(): void {
		$booking = $this->booking();

		$this->assertTrue( AudienceAdminAttendance::window_closed( $booking, '2027-02-28', self::TODAY, self::NOW ) );
		$this->assertFalse( AudienceAdminAttendance::window_closed( $booking, '2027-03-02', self::TODAY, self::late() ) );
		$this->assertTrue( AudienceAdminAttendance::window_closed( $booking, self::TODAY, self::TODAY, self::late() ) );
	}

	public function test_a_window_still_open_late_in_the_day_keeps_marks_free(): void {
		$this->windows = array(
			array(
				'id'               => '11',
				'booking_id'       => '5',
				'window_date'      => self::TODAY,
				'rotation_seconds' => '60',
				'opened_at'        => (string) ( self::late() - 600 ),
				'opened_by'        => '3',
				'closes_at'        => (string) ( self::late() + 3600 ),
				'closed_at'        => null,
				'closed_by'        => null,
			),
		);

		$this->assertFalse( AudienceAdminAttendance::window_closed( $this->booking(), self::TODAY, self::TODAY, self::late() ) );
	}

	public function test_a_closed_day_asks_for_a_reason_only_from_who_may_correct_it(): void {
		$this->today = '2027-03-02';
		$_GET        = array(
			'booking_id' => '5',
			'date'       => self::TODAY,
		);

		ob_start();
		$this->page()->render_page();
		$html = (string) ob_get_clean();

		$this->assertStringNotContainsString( 'name="mark_reason"', $html );
		$this->assertStringContainsString( 'needs the permission to correct attendance', $html );
		$this->assertNotContains( 'Mark present', self::button_labels( $html ), 'nothing can be changed' );

		$this->caps = array( 'ffc_checkin_audiences', 'ffc_edit_audiences_attendance' );
		ob_start();
		$this->page()->render_page();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'name="mark_reason" class="regular-text" maxlength="500"', $html );
		$this->assertContains( 'Mark present', self::button_labels( $html ) );
	}

	public function test_the_status_shows_the_reason_of_a_correction(): void {
		$html = AudienceAdminAttendance::status_html( self::NOW, 'manual', 'Signed the paper list' );

		$this->assertStringContainsString( '<span class="ffc-attendance-reason description">Reason: Signed the paper list</span>', $html );
		$this->assertStringNotContainsString( 'ffc-attendance-reason', AudienceAdminAttendance::status_html( self::NOW, 'manual' ) );
	}

	public function test_the_rule_needs_the_manage_capability_and_is_normalised(): void {
		$_POST = array(
			'attendance_mode'        => 'total',
			'attendance_min_percent' => '250',
		);

		$this->assertSame( 'denied', $this->page()->perform( 'rule', $this->booking(), self::TODAY, self::NOW ) );
		$this->assertSame( array(), $this->writes );

		$this->caps[] = 'ffc_manage_audiences';
		$this->assertSame( 'rule_saved', $this->page()->perform( 'rule', $this->booking(), self::TODAY, self::NOW ) );

		$this->assertSame(
			array(
				array(
					'update',
					'wp_ffc_audience_bookings',
					array(
						'attendance_mode'        => 'total',
						'attendance_min_percent' => 100,
					),
					array( 'id' => 5 ),
				),
			),
			$this->writes
		);
	}

	public function test_the_post_event_form_needs_the_manage_capability_and_a_real_form(): void {
		$_POST = array(
			'post_event_custom'         => '1',
			'post_event_form'           => '40',
			'post_event_window_days'    => '10',
			'post_event_attendees_only' => '1',
			'post_event_auto_issue'     => '1',
		);

		$this->assertSame( 'denied', $this->page()->perform( 'post_event', $this->booking(), self::TODAY, self::NOW ) );

		$this->caps[] = 'ffc_manage_audiences';
		$this->assertSame( 'post_event_saved', $this->page()->perform( 'post_event', $this->booking(), self::TODAY, self::NOW ) );

		$_POST['post_event_form'] = '41';
		$this->assertSame( 'failed', $this->page()->perform( 'post_event', $this->booking(), self::TODAY, self::NOW ), 'A draft or unknown form is refused.' );

		$this->assertSame(
			array(
				array(
					'update',
					'wp_ffc_audience_bookings',
					array(
						'post_event_custom'         => 1,
						'post_event_form_id'        => 40,
						'post_event_window_days'    => 10,
						'post_event_attendees_only' => 1,
						'post_event_auto_issue'     => 1,
					),
					array( 'id' => 5 ),
				),
			),
			$this->writes,
			'Only the allowed save with a published form is written.'
		);
	}

	public function test_the_post_event_save_also_writes_the_event_signers_posted(): void {
		$this->caps[]      = 'ffc_manage_audiences';
		$this->booking_row = $this->booking();
		Functions\when( 'get_option' )->alias(
			static fn( $key, $default = false ) => 'ffc_certificate_signers' === $key
				? array( array( 'id' => 4, 'user_id' => 9, 'active' => true ) )
				: $default
		);
		$_POST = array(
			'post_event_form'        => '0',
			'post_event_window_days' => '7',
			'certificate_signer_1'   => '4',
		);

		$this->assertSame( 'post_event_saved', $this->page()->perform( 'post_event', $this->booking(), self::TODAY, self::NOW ) );

		$this->assertSame(
			array( 'update', 'wp_ffc_audience_bookings', array( 'certificate_signers' => '4,0,0' ), array( 'id' => 5 ) ),
			$this->writes[0],
			'the event signers are written before the post-event settings (#3357)'
		);
		$this->assertCount( 2, $this->writes );
	}

	public function test_turning_the_switch_off_follows_the_calendar_again(): void {
		$this->caps[] = 'ffc_manage_audiences';
		$_POST        = array(
			'post_event_form'        => '0',
			'post_event_window_days' => '7',
		);

		$this->assertSame( 'post_event_saved', $this->page()->perform( 'post_event', $this->booking(), self::TODAY, self::NOW ) );

		$this->assertSame(
			array(
				array(
					'update',
					'wp_ffc_audience_bookings',
					array(
						'post_event_custom'         => 0,
						'post_event_form_id'        => null,
						'post_event_window_days'    => null,
						'post_event_attendees_only' => null,
						'post_event_auto_issue'     => null,
					),
					array( 'id' => 5 ),
				),
			),
			$this->writes
		);
	}

	public function test_the_post_event_status_says_which_form_and_when(): void {
		$applied = array(
			'form_id'        => 40,
			'window_days'    => 2,
			'attendees_only' => false,
			'auto_issue'     => false,
		);
		$status  = AudienceAdminAttendance::post_event_status( $this->booking(), $applied, false );

		$this->assertSame( 'Participants are invited to "Evaluation", open from 2027-03-03 12:00 to 2027-03-05 12:00.', $status );

		$applied['form_id'] = 0;
		$this->assertSame( 'This booking invites nobody to a form.', AudienceAdminAttendance::post_event_status( $this->booking(), $applied, true ) );
		$this->assertSame( 'Its calendar names no form, so this booking invites nobody.', AudienceAdminAttendance::post_event_status( $this->booking(), $applied, false ) );
	}

	/**
	 * A booking that invites to form 40, which no page embeds by default.
	 */
	private function booking_with_form( array $override = array() ): object {
		return $this->booking(
			array_merge(
				array(
					'post_event_custom'         => '1',
					'post_event_form_id'        => '40',
					'post_event_window_days'    => '2',
					'post_event_attendees_only' => '0',
				),
				$override
			)
		);
	}

	public function test_the_fragments_describe_the_booking_as_saved(): void {
		$fragments = AudienceAdminAttendance::fragments( $this->booking_with_form() );

		$this->assertSame(
			array(
				'ffc-attendance-rule-summary'       => 'As saved, 1 of the 3 booked day(s) are required.',
				'ffc-attendance-summary-rule'       => 'As saved, 1 of the 3 booked day(s) are required.',
				'ffc-attendance-post-event-status'  => 'Participants are invited to "Evaluation", open from 2027-03-03 12:00 to 2027-03-05 12:00.',
				'ffc-attendance-summary-post-event' => 'Participants are invited to "Evaluation", open from 2027-03-03 12:00 to 2027-03-05 12:00.',
				'ffc-post-event-no-page'            => 'No published page embeds this form, so no invitation can be sent. Publish a page holding [ffc_form id="40"].',
			),
			$fragments
		);

		$none = AudienceAdminAttendance::fragments( $this->booking() );
		$this->assertSame( '', $none['ffc-post-event-no-page'], 'No form, nothing to warn about: the warning hides.' );
	}

	public function test_the_csv_adds_the_post_event_columns_when_a_form_applies(): void {
		$this->roster_present_for_7();
		$this->invited = array(
			array(
				'user_id'    => '7',
				'sent_at'    => (string) self::NOW,
				'send_count' => '1',
			),
		);
		$this->answers = array(
			array(
				'user_id' => '7',
				'status'  => 'publish',
			),
		);

		$source = new AudienceAttendanceExportSource( $this->booking_with_form() );
		$rows   = iterator_to_array( $source->rows(), false );

		$this->assertSame( array( 'Invited', 'Post-event form' ), array_slice( $source->header(), -2 ) );
		$this->assertSame( array( gmdate( 'Y-m-d H:i', self::NOW ), 'Certificate issued' ), array_slice( $rows[0], -2 ), 'Ana was invited and her certificate was issued.' );
		$this->assertSame( array( '', '' ), array_slice( $rows[1], -2 ), 'Bia was neither invited nor answered.' );
		$this->assertCount( count( $source->header() ), $rows[1] );
	}

	public function test_the_csv_leaves_the_post_event_columns_out_without_a_form_or_an_invitation(): void {
		$this->roster_present_for_7();

		$source = new AudienceAttendanceExportSource( $this->booking() );

		$this->assertSame( 'Attendance rule met', array_slice( $source->header(), -1 )[0] );
		$this->assertCount( count( $source->header() ), iterator_to_array( $source->rows(), false )[0] );
	}

	// An event that keeps one list names, each day, the space a person
	// entered through (#3348); a list of one space keeps "Present".
	public function test_the_csv_of_an_event_wide_list_names_the_space_entered_through(): void {
		$this->roster_present_for_7();
		$this->attendance[0]['entry'] = 8;
		$event                        = array(
			'group_id'         => '5',
			'attendance_scope' => 'event',
		);

		$rows = iterator_to_array( ( new AudienceAttendanceExportSource( $this->booking( $event ) ) )->rows(), false );
		$this->assertSame( 'Room 4', $rows[0][1] );

		$rows = iterator_to_array( ( new AudienceAttendanceExportSource( $this->booking() ) )->rows(), false );
		$this->assertSame( 'Present', $rows[0][1] );
	}

	public function test_export_needs_the_export_capability_and_an_unknown_action_fails(): void {
		$this->assertSame( 'denied', $this->page()->perform( 'export', $this->booking(), self::TODAY, self::NOW ) );
		$this->assertSame( 'failed', $this->page()->perform( 'bogus', $this->booking(), self::TODAY, self::NOW ) );
	}

	public function test_every_redirect_message_exists(): void {
		foreach ( array( 'opened', 'closed', 'marked', 'unmarked', 'rule_saved', 'post_event_saved', 'invite_sent', 'invite_queued', 'invite_none', 'invite_not_eligible', 'invite_no_page', 'invite_failed', 'ended', 'not_today', 'not_open', 'future', 'denied', 'failed' ) as $key ) {
			$this->assertArrayHasKey( $key, AudienceAdminAttendance::messages() );
		}
	}

	/**
	 * A booking whose form opened when it ended (2027-03-03 12:00) and, for
	 * the attendees only, stays open two days; 7 and 9 attended, 8 did not.
	 *
	 * @return array{0: object, 1: int} The booking and a moment the form is open.
	 */
	private function invitations(): array {
		$this->participants = array( 7, 8, 9 );
		$this->attendance   = array(
			array(
				'user_id'         => 7,
				'attendance_date' => self::TODAY,
				'checked_at'      => self::NOW,
				'method'          => 'qr',
			),
			array(
				'user_id'         => 9,
				'attendance_date' => self::TODAY,
				'checked_at'      => self::NOW,
				'method'          => 'qr',
			),
		);

		return array( $this->booking_with_form( array( 'post_event_attendees_only' => '1' ) ), self::utc( '2027-03-04 10:00' ) );
	}

	public function test_a_resend_goes_only_to_an_eligible_person_and_reports_why_not(): void {
		list( $booking, $open ) = $this->invitations();
		// The page lookup finds the page for 7, and none any more for 9.
		$this->pages = array( self::PAGE, '' );

		$_POST = array( 'invite_user' => '7' );
		$this->assertSame( 'invite_sent', $this->page()->perform( 'invite', $booking, self::TODAY, $open ) );

		$_POST = array( 'invite_user' => '8' );
		$this->assertSame( 'invite_not_eligible', $this->page()->perform( 'invite', $booking, self::TODAY, $open ) );

		$_POST = array( 'invite_user' => '9' );
		$this->assertSame( 'invite_no_page', $this->page()->perform( 'invite', $booking, self::TODAY, $open ) );

		$_POST = array( 'invite_user' => '12' );
		$this->assertSame( 'invite_not_eligible', $this->page()->perform( 'invite', $booking, self::TODAY, $open ), 'A forged id is not on the booking.' );

		$this->assertSame( array( 7, 9 ), $this->looked_up, 'The mailer is reached for the two eligible people only.' );
		$this->assertSame( array( 'p7@example.org' ), array_column( $this->mailed, 0 ) );
		$this->assertCount( 1, $this->writes_to( 'wp_ffc_audience_form_invites' ), 'Only the sent invitation is recorded.' );
	}

	public function test_sending_to_everyone_is_queued_for_cron(): void {
		list( $booking, $open ) = $this->invitations();
		Functions\expect( 'wp_next_scheduled' )->once()->andReturn( false );
		Functions\expect( 'wp_schedule_single_event' )->once()->with( Mockery::type( 'int' ), AudienceFormInviteScanner::INVITE_ALL_HOOK, array( 5, 0 ) );

		$this->assertSame( 'invite_queued', $this->page()->perform( 'invite_all', $booking, self::TODAY, $open ) );
		$this->assertSame( array(), $this->mailed, 'Nothing is sent in the operator\'s request (#2691).' );
	}

	public function test_sending_to_everyone_says_when_the_form_takes_no_answers(): void {
		list( $booking ) = $this->invitations();
		Functions\expect( 'wp_schedule_single_event' )->never();

		$this->assertSame( 'invite_none', $this->page()->perform( 'invite_all', $booking, self::TODAY, 0 ) );
	}

	public function test_the_tracking_cells_say_what_was_sent_and_answered(): void {
		$this->assertSame( 'Not yet', AudienceAdminAttendance::invite_cell( null ) );
		$this->assertSame(
			'2027-01-15 08:00',
			AudienceAdminAttendance::invite_cell(
				array(
					'sent_at'    => self::NOW,
					'send_count' => 1,
				)
			)
		);
		$this->assertSame(
			'2027-01-15 08:00 (sent 3 times)',
			AudienceAdminAttendance::invite_cell(
				array(
					'sent_at'    => self::NOW,
					'send_count' => 3,
				)
			)
		);

		$this->assertSame( 'Not yet', AudienceAdminAttendance::answer_label( null ) );
		$this->assertSame( 'Answered', AudienceAdminAttendance::answer_label( 'pending' ) );
		$this->assertSame( 'Certificate issued', AudienceAdminAttendance::answer_label( 'publish' ) );
	}

	public function test_the_screen_lists_invitations_once_a_form_applies(): void {
		// The Check-in tab asks whether the linked form makes an account
		// (#2968): this one has no fields, so its sign-up switch is locked.
		Functions\when( 'get_post_meta' )->justReturn( '' );
		$this->roster_present_for_7();
		$_GET              = array( 'booking_id' => '5' );
		$this->booking_row = $this->booking_with_form( array( 'post_event_window_days' => '7' ) );
		$this->invited     = array(
			array(
				'user_id'    => '7',
				'sent_at'    => (string) self::NOW,
				'send_count' => '2',
			),
		);
		$this->answers     = array(
			array(
				'user_id' => '7',
				'status'  => 'publish',
			),
		);

		ob_start();
		$this->page()->render_page();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'ffc-attendance-invites', $html );
		// The form has no CPF/RF or e-mail field, so on-site sign-up is locked with the reason (#2968).
		$this->assertMatchesRegularExpression( '/id="ffc-checkin-join"[^>]*disabled/', $html );
		$this->assertStringContainsString( 'needs a CPF/RF field and an e-mail field', $html );
		$this->assertStringContainsString( 'id="ffc-attendance-rule-summary"', $html );
		$this->assertStringContainsString( 'id="ffc-attendance-post-event-status"', $html );
		$this->assertStringContainsString( '<div id="ffc-post-event-no-page" class="notice notice-warning inline ffc-post-event-no-page" data-ffc-fragment-hide-empty>', $html, 'No page embeds the form, so the warning shows.' );
		$this->assertStringContainsString( 'name="ffc_attendance_action" value="invite"', $html );
		$this->assertStringContainsString( '(sent 2 times)', $html );
		$this->assertStringContainsString( 'Certificate issued', $html );
		$this->assertStringContainsString( 'Invitations go out on their own once the event ends', $html, 'Before the event ends nothing can be sent.' );
		$this->assertNotContains( 'Send to everyone who has not answered', self::button_labels( $html ) );
	}

	public function test_a_status_cell_says_when_and_how(): void {
		$this->assertStringContainsString( '—', AudienceAdminAttendance::status_html( null, null ) );
		$this->assertStringContainsString( 'by hand', AudienceAdminAttendance::status_html( self::NOW, 'manual' ) );
		$this->assertStringContainsString( '08:00', AudienceAdminAttendance::status_html( self::NOW, 'qr' ) );
	}

	/**
	 * The roster a render or a poll reads: Ana (7) checked in today by QR,
	 * Bia (8) not.
	 */
	private function roster_present_for_7(): void {
		$this->attendance = array(
			array(
				'user_id'         => 7,
				'attendance_date' => self::TODAY,
				'checked_at'      => self::NOW,
				'method'          => 'qr',
			),
		);
	}

	public function test_the_poll_reports_who_is_present_and_the_qr_only_while_open(): void {
		$this->roster_present_for_7();
		$this->windows = array(
			array(
				'id'                 => '11',
				'booking_id'         => '5',
				'window_date'        => self::TODAY,
				'rotation_seconds'   => '60',
				'opened_at'          => (string) ( self::NOW - 60 ),
				'opened_by'          => '3',
				'closes_at'          => (string) ( self::NOW + 3600 ),
				'closed_at'          => null,
				'closed_by'          => null,
				'geofence_locations' => '',
			),
		);

		$open = AudienceAttendanceAjax::state( $this->booking(), self::TODAY, true, self::NOW + 15 );
		// The organiser closes check-in before the next poll.
		$this->windows[0]['closed_at'] = (string) ( self::NOW + 10 );
		$closed                        = AudienceAttendanceAjax::state( $this->booking(), self::TODAY, true, self::NOW + 15 );

		$this->assertSame( 1, $open['present'] );
		$this->assertSame( 2, $open['total'] );
		$this->assertSame( 7, $open['rows'][0]['user_id'] );
		$this->assertTrue( $open['open'] );
		$this->assertStringStartsWith( '<svg', $open['qr'] );
		$this->assertSame( 45, $open['seconds_remaining'] );
		$this->assertSame( 60, $open['rotation'] );
		$this->assertFalse( $open['fixed'] );
		$this->assertFalse( $closed['open'] );
		$this->assertArrayNotHasKey( 'qr', $closed );

		// A fixed code (#3372): the space's code, asked for again only every ten minutes.
		$this->windows[0]['closed_at'] = null;
		$fixed                         = AudienceAttendanceAjax::state( $this->booking( array( 'checkin_qr_fixed' => '1', 'checkin_qr_key' => str_repeat( 'e', 32 ) ) ), self::TODAY, true, self::NOW + 15 );
		$this->assertTrue( $fixed['fixed'] );
		$this->assertSame( 600, $fixed['seconds_remaining'] );
		$this->assertSame( 600, $fixed['rotation'] );
		$this->assertNotSame( $open['qr'], $fixed['qr'], 'not the rotating code' );
		$later = AudienceAttendanceAjax::state( $this->booking( array( 'checkin_qr_fixed' => '1', 'checkin_qr_key' => str_repeat( 'e', 32 ) ) ), self::TODAY, true, self::NOW + 900 );
		$this->assertSame( $fixed['qr'], $later['qr'], 'the same code a quarter of an hour later' );
	}

	/**
	 * The projection draws the count only, so it asks without the list of
	 * who is present, which grows with the booking (#3266).
	 */
	public function test_a_count_only_poll_carries_no_rows(): void {
		$this->roster_present_for_7();

		$counted = AudienceAttendanceAjax::state( $this->booking(), self::TODAY, false, self::NOW, false );
		$listed  = AudienceAttendanceAjax::state( $this->booking(), self::TODAY, false, self::NOW );

		$this->assertSame( 1, $counted['present'] );
		$this->assertSame( 2, $counted['total'] );
		$this->assertArrayNotHasKey( 'rows', $counted );
		$this->assertSame( 7, $listed['rows'][0]['user_id'] );
	}

	public function test_the_screen_draws_the_open_form_today_and_the_roster(): void {
		$this->roster_present_for_7();
		$_GET = array( 'booking_id' => '5' );

		ob_start();
		$this->page()->render_page();
		$html    = (string) ob_get_clean();
		$buttons = self::button_labels( $html );

		$this->assertStringContainsString( 'ffc-page-scheduling-attendance', $html );
		$this->assertStringContainsString( 'name="ffc_attendance_action" value="post_event"', $html );
		$this->assertStringContainsString( 'Its calendar names no form, so this booking invites nobody.', $html );
		$this->assertStringContainsString( 'name="ffc_attendance_action" value="open"', $html );
		$this->assertContains( 'Open check-in', $buttons );
		$this->assertStringContainsString( 'name="rotation_seconds"', $html );
		$this->assertStringNotContainsString( 'ffc-attendance-geofence', $html, 'No saved location, no geofence choice.' );
		$this->assertStringContainsString( '<tr data-user-id="7">', $html );
		$this->assertContains( 'Remove', $buttons );
		$this->assertContains( 'Mark present', $buttons );
		$this->assertStringContainsString( 'id="ffc-attendance-date"', $html, 'A booking over several days has a day picker.' );
		$this->assertMatchesRegularExpression( '/name="attendance_min_percent"[^>]*value="75"/', $html, 'Under "Any day" the share field still holds a value its min accepts, so the rule form can submit.' );
	}

	public function test_a_manager_s_cards_save_as_they_change_and_a_checker_s_do_not(): void {
		$this->roster_present_for_7();
		$_GET = array( 'booking_id' => '5' );

		$this->caps = array( 'ffc_checkin_audiences', 'ffc_manage_audiences' );
		ob_start();
		$this->page()->render_page();
		$html = (string) ob_get_clean();

		foreach ( array( 'attendance_min_percent', 'post_event_form_id', 'post_event_window_days', 'certificate_signer_1', 'certificate_signer_2', 'certificate_signer_3' ) as $key ) {
			$this->assertStringContainsString( 'data-ffc-autosave-record-key="' . $key . '" data-ffc-autosave-record="audience_booking:5"', $html, $key );
		}
		foreach ( array( 'attendance_mode', 'post_event_custom', 'post_event_attendees_only' ) as $name ) {
			$this->assertMatchesRegularExpression( '/<input\b[^>]*name="' . $name . '"[^>]*data-ffc-autosave-record="audience_booking:5"/', $html, $name );
		}
		$this->assertNotContains( 'Save rule', self::button_labels( $html ), 'Nothing is left to save by hand.' );
		$this->assertStringContainsString( 'data-ffc-master="ffc-attendance-mode" data-ffc-master-value="total"', $html, 'The share shows under Share of days only.' );
		$this->assertStringContainsString( 'data-ffc-master="ffc-post-event-custom"', $html, 'The booking\'s own settings show only when it has them.' );

		$this->caps = array( 'ffc_checkin_audiences' );
		ob_start();
		$this->page()->render_page();
		$html = (string) ob_get_clean();

		$this->assertStringNotContainsString( 'data-ffc-autosave-record', $html, 'Without the manage capability the cards are read-only.' );
		$this->assertMatchesRegularExpression( '/<select name="certificate_signer_1"[^>]* disabled>/', $html, 'The event signers are shown, not editable (#3357).' );
		$this->assertMatchesRegularExpression( '/<input type="radio"[^>]*name="attendance_mode"/', $html, 'The rule control is still drawn.' );
	}

	public function test_after_the_day_closes_the_card_says_so_and_offers_no_open(): void {
		$this->roster_present_for_7();
		$_GET = array( 'booking_id' => '5' );
		// A one-day booking whose day has passed: check-in closed at 12:30.
		$this->today       = '2020-03-02';
		$this->booking_row = $this->booking(
			array(
				'booking_date' => '2020-03-02',
				'end_date'     => null,
			)
		);

		ob_start();
		$this->page()->render_page();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Check-in closed on its own at 12:30', $html );
		$this->assertStringNotContainsString( 'value="open"', $html );
		$this->assertNotContains( 'Open check-in', self::button_labels( $html ) );
	}

	public function test_the_screen_on_another_day_offers_no_qr(): void {
		$this->roster_present_for_7();
		$_GET = array(
			'booking_id' => '5',
			'date'       => '2027-03-03',
		);

		ob_start();
		$this->page()->render_page();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( '<tr data-user-id="8">', $html, 'The roster is drawn.' );
		$this->assertStringNotContainsString( 'value="open"', $html );
		$this->assertNotContains( 'Mark present', self::button_labels( $html ), 'A day that has not come yet cannot be marked.' );
	}

	public function test_the_screen_is_four_tabs_with_participants_open_and_a_summary_beside(): void {
		$this->roster_present_for_7();
		$_GET = array( 'booking_id' => '5' );

		ob_start();
		$this->page()->render_page();
		$html = (string) ob_get_clean();

		// The calendar editor's layout (#2360): tabs, then the summary column.
		$this->assertSame( 4, substr_count( $html, '<section id="ffc-tabpanel-' ), 'One panel per tab.' );
		$this->assertMatchesRegularExpression( '/id="ffc-tabnav-participants" class="ffc-vtabs__tab is-active"/', $html, 'Participants opens by default.' );
		$this->assertStringNotContainsString( '<div class="card"><h2', $html, 'No stacked cards left in the main column.' );
		$this->assertLessThan( strpos( $html, 'ffc-attendance-summary' ), strpos( $html, 'ffc-vtabs__panels' ), 'The summary sits after the tabs.' );
		$this->assertStringContainsString( 'id="ffc-attendance-summary-rule"', $html );
		$this->assertStringContainsString( 'id="ffc-attendance-summary-post-event"', $html );
		$this->assertSame( 3, substr_count( $html, 'class="ffc-attendance-present"' ), 'The count shows in the tab, in the Check-in side column and in the summary, so the poll updates all three.' );
		$this->assertMatchesRegularExpression( '/class="card ffc-attendance-summary" data-ffc-vtab-only="participants rule post-event"/', $html, 'The summary belongs to every tab but Check-in.' );

		$_GET['tab'] = AudienceAdminAttendance::TAB_CHECKIN;
		ob_start();
		$this->page()->render_page();
		$html = (string) ob_get_clean();
		$this->assertMatchesRegularExpression( '/id="ffc-tabnav-checkin" class="ffc-vtabs__tab is-active"/', $html, 'A named tab opens.' );
	}

	public function test_a_write_lands_back_on_its_own_tab(): void {
		$this->assertSame( AudienceAdminAttendance::TAB_CHECKIN, AudienceAdminAttendance::tab_for( 'open' ) );
		$this->assertSame( AudienceAdminAttendance::TAB_CHECKIN, AudienceAdminAttendance::tab_for( 'close' ) );
		$this->assertSame( AudienceAdminAttendance::TAB_RULE, AudienceAdminAttendance::tab_for( 'rule' ) );
		$this->assertSame( AudienceAdminAttendance::TAB_POST_EVENT, AudienceAdminAttendance::tab_for( 'invite_all' ) );
		$this->assertSame( AudienceAdminAttendance::TAB_PARTICIPANTS, AudienceAdminAttendance::tab_for( 'mark' ) );
		$this->assertSame( array_column( AudienceAdminAttendance::tabs(), 'key' ), array( 'participants', 'checkin', 'rule', 'post-event' ) );
	}

	public function test_the_summary_names_the_check_in_state(): void {
		$booking = $this->booking( array( 'booking_date' => '2020-03-02', 'end_date' => null ) );

		$this->assertSame( 'Opens only on the day itself', AudienceAdminAttendance::checkin_state( $booking, '2020-03-03', '2020-03-02', null, 0 ) );
		$this->assertSame( 'Open until 12:30', AudienceAdminAttendance::checkin_state( $booking, '2020-03-02', '2020-03-02', array( 'closes_at' => strtotime( '2020-03-02 12:30:00 UTC' ) ), 0 ) );
		$booking->status = 'cancelled';
		$this->assertSame( 'None: the booking is cancelled', AudienceAdminAttendance::checkin_state( $booking, '2020-03-02', '2020-03-02', null, 0 ) );
	}

	/**
	 * One active terminal row as the table stores it (#2748).
	 *
	 * @param array<string, mixed> $override Columns to change.
	 * @return array<string, mixed>
	 */
	private function terminal_row( array $override = array() ): array {
		return array_merge(
			array(
				'id'           => '21',
				'token_hash'   => 'h',
				'device_hash'  => 'd',
				'label'        => 'Entrance A',
				'bookings'     => '[5]',
				'removed'      => '',
				'paired_by'    => '3',
				'paired_at'    => (string) ( self::NOW - 600 ),
				'expires_at'   => (string) ( self::NOW + 3600 ),
				'last_seen_at' => (string) ( self::NOW - 30 ),
				'queued'       => '0',
				'readings'     => '4',
				'revoked_at'   => null,
				'revoked_by'   => null,
			),
			$override
		);
	}

	/**
	 * Render the Check-in tab.
	 *
	 * @return string
	 */
	private function checkin_tab(): string {
		$_GET = array(
			'booking_id' => '5',
			'tab'        => AudienceAdminAttendance::TAB_CHECKIN,
		);
		ob_start();
		$this->page()->render_page();
		return (string) ob_get_clean();
	}

	public function test_the_check_in_tab_holds_who_the_paths_the_terminals_and_the_count_by_path(): void {
		$this->caps       = array( 'ffc_checkin_audiences', 'ffc_manage_audiences' );
		$this->attendance = array(
			array( 'user_id' => 7, 'attendance_date' => self::TODAY, 'checked_at' => self::NOW, 'method' => 'qr' ),
			array( 'user_id' => 8, 'attendance_date' => self::TODAY, 'checked_at' => self::NOW, 'method' => 'terminal' ),
		);
		$this->terminals  = array( $this->terminal_row(), $this->terminal_row( array( 'id' => '22', 'label' => 'Entrance B', 'queued' => '3' ) ) );

		$html = $this->checkin_tab();

		$this->assertMatchesRegularExpression( '/<input\b[^>]*name="checkin_open"[^>]*value="0"[^>]*checked/', $html, 'Enrolled only is the default.' );
		// One form, saved by the side column's button (#2782), not on change.
		$this->assertMatchesRegularExpression( '/<form method="post" id="ffc-checkin-form"[^>]*>.*name="ffc_attendance_action" value="checkin"/s', $html );
		foreach ( array( 'checkin_open', 'checkin_qr', 'checkin_terminal' ) as $name ) {
			$this->assertDoesNotMatchRegularExpression( '/<input\b[^>]*name="' . $name . '"[^>]*data-ffc-autosave-record/', $html, $name . ' waits for Save.' );
		}
		$this->assertMatchesRegularExpression( '/<input type="time" id="ffc-checkin-opens" name="checkin_opens" required form="ffc-checkin-form" value="09:00">/', $html, 'The window opens at the start by default.' );
		$this->assertMatchesRegularExpression( '/<input type="time" id="ffc-checkin-closes" name="checkin_closes" required form="ffc-checkin-form" value="12:30">/', $html, 'And closes 30 minutes after the end.' );
		$this->assertMatchesRegularExpression( '/<div class="card ffc-checkin-save" data-ffc-vtab-only="checkin"><button type="submit"[^>]*form="ffc-checkin-form">Save changes<\/button>/', $html );
		$this->assertStringContainsString( '2 of 3 allowed in this event', $html );
		$this->assertStringContainsString( 'Entrance A', $html );
		$this->assertStringNotContainsString( 'Pair terminal', $html, 'a terminal is paired on the terminal itself (#2900)' );
		$this->assertStringContainsString( '3 waiting to be sent', $html );
		$this->assertStringContainsString( '1 terminal has not sent its readings yet (Entrance B, seen at', $html );
		$this->assertMatchesRegularExpression( '/Projected QR code<\/dt><dd class="ffc-facts__value">1</', $html );
		$this->assertMatchesRegularExpression( '/Terminal<\/dt><dd class="ffc-facts__value">1</', $html );
		$this->assertMatchesRegularExpression( '/By hand<\/dt><dd class="ffc-facts__value">0</', $html );
		$this->assertStringContainsString( 'Room 3 · 2027-03-01 · 09:00–12:00 · 2 expected', $html, 'The line under the name says where, when and how many.' );
		$this->assertStringContainsString( 'name="rotation_seconds"', $html, 'The projected QR code takes its rotation when it opens.' );
		$this->assertStringContainsString( 'Site PWA is not active, so the check-in terminals are paused', $html, 'terminals are active and Site PWA is not (#3173)' );
	}

	public function test_the_site_pwa_warning_needs_both_a_terminal_and_site_pwa_missing(): void {
		$html = $this->checkin_tab();
		$this->assertStringNotContainsString( 'Site PWA is not active', $html, 'no terminal, nothing paused' );

		$this->terminals = array( $this->terminal_row() );
		\Brain\Monkey\Filters\expectApplied( 'site_pwa_device_api' )->andReturn( 1 );
		$html = $this->checkin_tab();
		$this->assertStringNotContainsString( 'Site PWA is not active', $html, 'Site PWA lends its helpers (#3173)' );
	}

	public function test_without_the_projected_code_the_window_opens_for_terminals_only(): void {
		$this->booking_row = $this->booking( array( 'checkin_qr' => '0' ) );

		$html = $this->checkin_tab();

		$this->assertStringNotContainsString( 'name="rotation_seconds"', $html );
		$this->assertStringContainsString( 'The projected QR code is off for this event.', $html );
		$this->assertContains( 'Open check-in', self::button_labels( $html ) );
		$this->assertSame( 'opened_terminal', $this->page()->perform( 'open', $this->booking_row, self::TODAY, self::utc( '2027-03-01 09:00' ) ) );
		$this->assertCount( 1, $this->writes_to( 'wp_ffc_audience_checkin_windows' ), 'The window opens for the terminals.' );
	}

	public function test_the_post_event_tab_offers_to_personalise_the_form_to_whoever_manages_forms(): void {
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'get_edit_post_link' )->alias( static fn( $id ) => 'https://example.org/wp-admin/post.php?post=' . $id . '&action=edit' );
		$_GET              = array( 'booking_id' => '5' );
		$this->booking_row = $this->booking_with_form();
		$render            = function (): string {
			ob_start();
			$this->page()->render_page();
			return (string) ob_get_clean();
		};

		$this->caps = array( 'ffc_checkin_audiences', 'ffc_manage_audiences', 'ffc_manage_forms' );
		$html       = $render();
		$this->assertContains( 'Personalise this event\'s form', self::button_labels( $html ) );
		$this->assertStringContainsString( 'name="ffc_attendance_action" value="personalise"', $html );
		$this->assertStringContainsString( 'This event still rotates its check-in code, so the e-mail goes without a QR code.', $html, 'the send button warns (#3372)' );

		$this->caps = array( 'ffc_checkin_audiences', 'ffc_manage_audiences' );
		$html       = $render();
		$this->assertNotContains( 'Personalise this event\'s form', self::button_labels( $html ) );
		$this->assertStringContainsString( 'Ask someone who manages forms to personalise it.', $html );
		$this->assertSame( 'denied', $this->page()->perform( 'personalise', $this->booking_row, self::TODAY, self::NOW ) );

		// The event already uses a copy made for it.
		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key = '', $single = false ) => '_ffc_audience_booking_id' === $key && 40 === (int) $id ? '5' : '' );
		$this->caps = array( 'ffc_checkin_audiences', 'ffc_manage_audiences', 'ffc_manage_forms' );
		$html       = $render();
		$this->assertContains( 'Edit this event\'s form', self::button_labels( $html ) );
		$this->assertStringContainsString( 'href="https://example.org/wp-admin/post.php?post=40&action=edit"', $html );
		$this->assertNotContains( 'Personalise this event\'s form', self::button_labels( $html ) );
		$this->caps = array( 'ffc_checkin_audiences', 'ffc_manage_audiences' );
		$this->assertNotContains( 'Edit this event\'s form', self::button_labels( $render() ), 'only whoever manages forms edits the copy' );
		$this->caps = array( 'ffc_checkin_audiences', 'ffc_manage_audiences', 'ffc_manage_forms' );
		$this->assertSame( 'personalised', $this->page()->perform( 'personalise', $this->booking_row, self::TODAY, self::NOW ), 'personalising again keeps the copy' );
		$this->assertSame( AudienceAdminAttendance::TAB_POST_EVENT, AudienceAdminAttendance::tab_for( 'personalise' ) );

		$this->booking_row->checkin_qr = '0';
		$this->assertStringNotContainsString( 'still rotates its check-in code', $render(), 'no projected code, no image to miss' );
		$this->booking_row->checkin_qr = '1';

		// No form applies: nothing to personalise.
		$this->booking_row->post_event_form_id = '0';
		$this->assertStringNotContainsString( 'Form of this event', $render() );
		$this->booking_row->post_event_form_id = '40';

		$this->assertSame( array( $this->booking_row ), AudienceFixedCheckinQr::rotating( $this->booking_row ) );
		$this->booking_row->checkin_qr_fixed = '1';
		$this->assertSame( array(), AudienceFixedCheckinQr::rotating( $this->booking_row ), 'a fixed code has its image' );
		$this->booking_row->checkin_qr_fixed = '0';
		$this->booking_row->checkin_qr       = '0';
		$this->assertSame( array(), AudienceFixedCheckinQr::rotating( $this->booking_row ), 'no projected code, no image to miss' );
	}

	public function test_sign_up_at_the_event_stays_on_with_only_the_projected_code(): void {
		Functions\when( 'get_post_meta' )->alias(
			static fn( $id, $key = '', $single = false ) => '_ffc_form_fields' === $key
				? array( array( 'name' => 'cpf_rf', 'type' => 'text' ), array( 'name' => 'email', 'type' => 'email' ) )
				: ''
		);
		$this->booking_row = $this->booking_with_form( array( 'checkin_join' => '1', 'checkin_terminal' => '0' ) );

		$html = $this->checkin_tab();

		$this->assertMatchesRegularExpression( '/<input[^>]*id="ffc-checkin-join"[^>]*checked/', $html, 'the switch serves both paths (#3358)' );
		$this->assertStringContainsString( 'the projected code offers it after the scan', $html );
	}

	public function test_an_event_that_opens_on_its_own_says_so_and_when(): void {
		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'UTC' ) );
		$this->booking_row = $this->booking( array( 'checkin_auto' => '1', 'checkin_opens_before' => '30' ) );

		$this->assertMatchesRegularExpression( '/<input[^>]*id="ffc-checkin-auto"[^>]*checked/', $this->checkin_tab(), 'the switch shows it on (#3358)' );
		$this->assertSame( 'Opens on its own at 08:30', AudienceAdminAttendance::checkin_state( $this->booking_row, self::TODAY, self::TODAY, null, self::utc( '2027-03-01 08:00' ) ) );

		$this->windows[] = array( 'id' => '9', 'booking_id' => '5', 'window_date' => self::TODAY, 'rotation_seconds' => '60', 'opened_at' => (string) self::utc( '2027-03-01 08:30' ), 'opened_by' => '1', 'closes_at' => (string) self::utc( '2027-03-01 09:00' ), 'closed_at' => (string) self::utc( '2027-03-01 08:40' ), 'closed_by' => '1', 'geofence_locations' => null );
		$this->assertSame( 'Not open yet', AudienceAdminAttendance::checkin_state( $this->booking_row, self::TODAY, self::TODAY, null, self::utc( '2027-03-01 08:00' ) ), 'closed by hand: it stays closed that day' );

		$this->booking_row->checkin_auto = '0';
		$this->windows                   = array();
		$this->assertDoesNotMatchRegularExpression( '/<input[^>]*id="ffc-checkin-auto"[^>]*checked/', $this->checkin_tab() );
		$this->assertSame( 'Not open yet', AudienceAdminAttendance::checkin_state( $this->booking_row, self::TODAY, self::TODAY, null, self::utc( '2027-03-01 08:00' ) ) );
	}

	public function test_with_both_paths_off_nothing_opens(): void {
		$this->booking_row = $this->booking(
			array(
				'checkin_qr'       => '0',
				'checkin_terminal' => '0',
			)
		);

		$html = $this->checkin_tab();

		$this->assertStringContainsString( 'This event takes no check-in: both paths are off.', $html );
		$this->assertStringNotContainsString( 'value="open"', $html );
		$this->assertStringNotContainsString( 'allowed in this event', $html, 'No terminal section while the terminal path is off.' );
		$this->assertSame( 'no_path', $this->page()->perform( 'open', $this->booking_row, self::TODAY, self::NOW ) );
		$this->assertSame( array(), $this->writes, 'No window is opened.' );
		$this->assertSame( 'error', AudienceAdminAttendance::messages()['no_path'][1] );
	}

	public function test_a_fixed_code_shows_no_rotation_and_warns_without_a_location(): void {
		$this->caps        = array( 'ffc_checkin_audiences', 'ffc_manage_audiences' );
		$this->booking_row = $this->booking(
			array(
				'environment_id'   => '8',
				'checkin_qr_fixed' => '1',
			)
		);

		$html = $this->checkin_tab();
		$this->assertMatchesRegularExpression( '/<input\b[^>]*name="checkin_qr_rotating"/', $html );
		$this->assertDoesNotMatchRegularExpression( '/<input\b[^>]*name="checkin_qr_rotating"[^>]*checked/', $html, 'a fixed code: the rotating switch is off' );
		$this->assertStringContainsString( 'This space has no location, so the fixed code asks for none', $html );

		$this->locations      = array(
			array(
				'id'   => 'loc_a',
				'name' => 'Hall',
			),
			array(
				'id'   => 'loc_b',
				'name' => 'Yard',
			),
		);
		$this->space_location = 'loc_a';
		$html                 = $this->checkin_tab();
		$this->assertStringNotContainsString( 'This space has no location', $html, 'a space with a location asks for it' );

		$_GET = array( 'booking_id' => '5' );
		ob_start();
		$this->page()->render_page();
		$open = (string) ob_get_clean();
		$this->assertStringNotContainsString( 'name="rotation_seconds"', $open, 'a fixed code has no rotation to pick' );
		$this->assertStringContainsString( 'The code stays the same while check-in is open.', $open );
		$this->assertMatchesRegularExpression( '/value="loc_a" checked/', $open, 'the space\'s location starts ticked' );
		$this->assertDoesNotMatchRegularExpression( '/value="loc_b" checked/', $open );

		$this->booking_row->checkin_qr_fixed = '0';
		$html                                = $this->checkin_tab();
		$this->assertMatchesRegularExpression( '/<input\b[^>]*name="checkin_qr_rotating"[^>]*checked/', $html, 'a booking made before rotates' );
	}

	public function test_the_projection_hides_the_countdown_of_a_fixed_code(): void {
		foreach ( array( 'nocache_headers', 'wp_print_styles', 'wp_print_footer_scripts', 'wp_enqueue_style', 'wp_enqueue_script', 'wp_register_script', 'wp_register_style', 'wp_localize_script', 'wp_add_inline_script', 'wp_script_add_data', 'wp_create_nonce' ) as $fn ) {
			Functions\when( $fn )->justReturn( null );
		}
		Functions\when( 'get_language_attributes' )->justReturn( 'lang="en"' );
		Functions\when( 'wp_kses' )->returnArg();
		$this->windows = array(
			array(
				'id'                 => '11',
				'booking_id'         => '5',
				'window_date'        => self::TODAY,
				'rotation_seconds'   => '60',
				'opened_at'          => (string) ( time() - 60 ),
				'opened_by'          => '3',
				'closes_at'          => (string) ( time() + 3600 ),
				'closed_at'          => null,
				'closed_by'          => null,
				'geofence_locations' => '',
			),
		);
		$project = function ( object $booking ): string {
			$method = new \ReflectionMethod( AudienceAdminAttendance::class, 'render_projection' );
			$method->setAccessible( true );
			ob_start();
			$method->invoke( $this->page(), $booking );
			return (string) ob_get_clean();
		};

		$this->assertMatchesRegularExpression( '/<progress class="ffc-attendance-timer" aria-hidden="true" max=/', $project( $this->booking() ), 'a rotating code shows its countdown' );
		$this->assertMatchesRegularExpression(
			'/<progress class="ffc-attendance-timer" aria-hidden="true" hidden max=/',
			$project( $this->booking( array( 'checkin_qr_fixed' => '1', 'checkin_qr_key' => str_repeat( 'e', 32 ) ) ) ),
			'a fixed code has nothing to count down'
		);
	}

	public function test_save_stores_who_the_paths_and_the_window_as_distances_from_the_hours(): void {
		$this->caps = array( 'ffc_checkin_audiences', 'ffc_manage_audiences' );
		$_POST      = array(
			'checkin_open'   => '1',
			'checkin_qr'     => '1',
			'checkin_opens'  => '08:30',
			'checkin_closes' => '13:00',
		);

		$this->assertSame( 'checkin_saved', $this->page()->perform( 'checkin', $this->booking(), self::TODAY, self::NOW ) );

		$update = $this->writes_to( 'wp_ffc_audience_bookings' );
		$this->assertCount( 2, $update, 'the paths, then the check-out rule (#2974)' );
		$this->assertSame(
			array(
				'checkin_open'         => 1,
				'checkin_qr'           => 1,
				'checkin_terminal'     => 0,
				'checkin_join'         => 0,
				// 30 minutes before the 09:00 start, an hour after the 12:00 end.
				'checkin_opens_before' => 30,
				'checkin_closes_after' => 60,
				// The rotating switch was not posted: the code stays the same (#3372).
				'checkin_qr_fixed'     => 1,
				// Off, as a booking whose calendar opens nothing on its own (#3358).
				'checkin_auto'         => null,
			),
			$update[0][2]
		);

		$_POST['checkin_qr_rotating'] = '1';
		$this->writes                 = array();
		$this->page()->perform( 'checkin', $this->booking(), self::TODAY, self::NOW );
		$this->assertSame( 0, $this->writes_to( 'wp_ffc_audience_bookings' )[0][2]['checkin_qr_fixed'], 'the switch on rotates the code' );
		$this->assertSame(
			array(
				'checkout_required'     => 0,
				'checkout_rule'         => 'stay',
				'checkout_min_stay'     => 60,
				'checkout_opens_before' => 30,
				'checkout_closes_after' => 60,
			),
			$update[1][2],
			'no check-out posted: off, with the stored (default) minutes'
		);
		$this->assertSame( AudienceAdminAttendance::TAB_CHECKIN, AudienceAdminAttendance::tab_for( 'checkin' ) );
	}

	public function test_save_keeps_the_default_window_as_null_so_the_event_follows_it(): void {
		$this->caps = array( 'ffc_checkin_audiences', 'ffc_manage_audiences' );
		$_POST      = array(
			'checkin_open'     => '0',
			'checkin_terminal' => '1',
			'checkin_opens'    => '09:00',
			'checkin_closes'   => '12:30',
		);

		$this->assertSame( 'checkin_saved', $this->page()->perform( 'checkin', $this->booking(), self::TODAY, self::NOW ) );

		$row = $this->writes_to( 'wp_ffc_audience_bookings' )[0][2];
		$this->assertNull( $row['checkin_opens_before'] );
		$this->assertNull( $row['checkin_closes_after'] );
		$this->assertSame( 0, $row['checkin_qr'] );
	}

	public function test_save_refuses_a_window_too_far_from_the_hours_and_needs_the_manage_capability(): void {
		$_POST = array(
			'checkin_opens'  => '08:00',
			'checkin_closes' => '12:30',
		);
		$this->assertSame( 'denied', $this->page()->perform( 'checkin', $this->booking(), self::TODAY, self::NOW ), 'Running check-in is not changing it.' );

		$this->caps = array( 'ffc_checkin_audiences', 'ffc_manage_audiences' );
		foreach ( array( array( '', '12:30' ), array( '9h', '12:30' ), array( '25:00', '12:30' ) ) as $times ) {
			$_POST = array(
				'checkin_opens'  => $times[0],
				'checkin_closes' => $times[1],
			);
			$this->assertSame( 'window_invalid', $this->page()->perform( 'checkin', $this->booking(), self::TODAY, self::NOW ), implode( ' / ', $times ) );
		}
		$this->assertSame( array(), $this->writes, 'Nothing is stored.' );
		$this->assertSame( 'error', AudienceAdminAttendance::messages()['window_invalid'][1] );
	}

	public function test_window_offsets_read_a_closing_time_earlier_than_the_opening_one_as_past_midnight(): void {
		$booking = $this->booking();

		$this->assertSame( array( 'opens_before' => 0, 'closes_after' => 30 ), AudienceAdminAttendance::window_offsets( $booking, self::TODAY, '09:00', '12:30' ) );
		$this->assertSame( array( 'opens_before' => -15, 'closes_after' => -60 ), AudienceAdminAttendance::window_offsets( $booking, self::TODAY, '09:15', '11:00' ), 'Either end may sit inside the hours.' );
		$this->assertNull( AudienceAdminAttendance::window_offsets( $booking, self::TODAY, '09:00', '01:00' ), 'Past midnight, 13 hours after the end, is too far.' );
		$this->assertSame( array( 'opens_before' => -660, 'closes_after' => 540 ), AudienceAdminAttendance::window_offsets( $booking, self::TODAY, '20:00', '21:00' ), 'Eleven hours after the start is still inside the 12-hour bound.' );
	}

	public function test_open_waits_for_the_window_the_event_sets(): void {
		$booking = $this->booking( array( 'checkin_opens_before' => '-30' ) );

		$this->assertSame( 'too_early', $this->page()->perform( 'open', $booking, self::TODAY, self::utc( '2027-03-01 09:10' ) ) );
		$this->assertSame( array(), $this->writes, 'No window is opened before its time.' );
		$this->assertSame( 'opened', $this->page()->perform( 'open', $booking, self::TODAY, self::utc( '2027-03-01 09:30' ) ) );
	}

	public function test_the_poll_carries_no_code_while_the_projected_path_is_off(): void {
		$this->windows = array(
		array(
			'id'                 => '9',
			'booking_id'         => '5',
			'window_date'        => self::TODAY,
			'rotation_seconds'   => '60',
			'opened_at'          => (string) ( self::NOW - 60 ),
			'closes_at'          => (string) ( self::NOW + 600 ),
			'closed_at'          => null,
			'opened_by'          => '3',
			'closed_by'          => null,
			'geofence_locations' => '',
		),
		);

		$state = AudienceAttendanceAjax::state( $this->booking( array( 'checkin_qr' => '0' ) ), self::TODAY, true, self::NOW );

		$this->assertTrue( $state['open'], 'The window is open for the terminals.' );
		$this->assertArrayNotHasKey( 'qr', $state );
	}

	public function test_someone_present_but_not_enrolled_is_listed_and_meets_no_rule(): void {
		$this->attendance = array(
			array( 'user_id' => 9, 'attendance_date' => self::TODAY, 'checked_at' => self::NOW, 'method' => 'terminal' ),
		);

		$roster = AudienceAttendanceRoster::for_day( $this->booking(), self::TODAY );
		$guest  = array_values( array_filter( $roster['rows'], static fn( $r ) => 9 === $r['user_id'] ) )[0];
		$ana    = array_values( array_filter( $roster['rows'], static fn( $r ) => 7 === $r['user_id'] ) )[0];

		$this->assertFalse( $guest['enrolled'] );
		$this->assertFalse( $guest['met'], 'Attendance without enrolment meets no rule.' );
		$this->assertTrue( $ana['enrolled'] );

		$_GET = array( 'booking_id' => '5' );
		ob_start();
		$this->page()->render_page();
		$html = (string) ob_get_clean();
		$this->assertMatchesRegularExpression( '/<tr data-user-id="9"><td>#9 <span class="description">\(not enrolled\)<\/span>/', $html );
	}

	public function test_attendance_by_path_counts_each_line_once(): void {
		$this->attendance = array(
			array( 'user_id' => 7, 'attendance_date' => self::TODAY, 'checked_at' => self::NOW, 'method' => 'manual' ),
			array( 'user_id' => 8, 'attendance_date' => self::TODAY, 'checked_at' => self::NOW, 'method' => 'manual' ),
			array( 'user_id' => 9, 'attendance_date' => '2027-03-03', 'checked_at' => self::NOW, 'method' => 'qr' ),
		);

		$this->assertSame( array( 'manual' => 2 ), AudienceAdminAttendance::attendance_by_path( 5, self::TODAY ) );
	}
}

