<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Audience\AudienceAdminAttendance;
use FreeFormCertificate\Audience\AudienceFormInviteReader;
use FreeFormCertificate\Audience\AudienceOperatorAccess;
use FreeFormCertificate\Audience\AudienceOperatorAccessMailer;
use FreeFormCertificate\Audience\AudienceOperatorExportSource;
use FreeFormCertificate\Tests\Support\FakeCredentials;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * An event's operator access (#3361): the key and its code, the expiry, the
 * session, the event's people and the e-mail to its owner.
 *
 * The rows come from the object cache, which the readers consult first; the
 * `$wpdb` double records the writes, answers the certificates and the days
 * present, and fails on anything else.
 *
 * @covers \FreeFormCertificate\Audience\AudienceOperatorAccess
 * @covers \FreeFormCertificate\Audience\AudienceOperatorAccessMailer
 * @covers \FreeFormCertificate\Audience\AudienceOperatorExportSource
 * @covers \FreeFormCertificate\Audience\AudienceFormInviteReader::issued_codes
 * @covers \FreeFormCertificate\Audience\AudienceAdminAttendance::operator_action
 */
class AudienceOperatorAccessTest extends TestCase {

	use MockeryPHPUnitIntegration;

	private const FORM = 40;

	/** @var array<string, object> Rows the object cache holds, by key. */
	private array $cache = array();

	/** @var list<array{0: array<string, mixed>, 1: array<string, int>}> Booking writes: data, where. */
	private array $updates = array();

	/** @var array<int, string> Issued certificates, user => code. */
	private array $codes = array();

	/** @var list<array<int, mixed>> Arguments of every certificate read. */
	private array $code_reads = array();

	/** @var array<int, list<string>> Days present, by person. */
	private array $present = array();

	/** @var list<array<int, mixed>> Mails sent. */
	private array $mails = array();

	/** @var mixed The `$wpdb` global an earlier test left. */
	private $wpdb_backup;

	private bool $had_wpdb = false;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		Functions\when( '__' )->returnArg();
		Functions\when( '_n' )->alias( static fn( $single, $plural, $n ) => 1 === (int) $n ? $single : $plural );
		Functions\when( 'wp_date' )->alias( static fn( $format, $ts = null, $tz = null ) => ( new \DateTimeImmutable( '@' . (int) $ts ) )->setTimezone( $tz ?? new \DateTimeZone( 'UTC' ) )->format( $format ) );
		Functions\when( 'wp_salt' )->justReturn( FakeCredentials::WP_SALT );
		Functions\when( 'wp_cache_get' )->alias( fn( $key ) => $this->cache[ $key ] ?? false );
		Functions\when( 'wp_cache_set' )->justReturn( true );
		Functions\when( 'wp_cache_delete' )->justReturn( true );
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
		Functions\when( 'get_userdata' )->alias(
			static function ( $id ) {
				$names = array(
					3 => 'Bruna',
					4 => 'ana',
					9 => 'Carlos',
				);
				if ( ! isset( $names[ (int) $id ] ) ) {
					return false;
				}
				$user               = new \WP_User();
				$user->ID           = (int) $id;
				$user->display_name = $names[ (int) $id ];
				$user->user_email   = 3 === (int) $id ? 'owner@example.com' : '';
				return $user;
			}
		);

		// The calendar holds the form, open three days after the event.
		$this->cache = array(
			'id_2'  => (object) array(
				'id'                     => '2',
				'post_event_form_id'     => (string) self::FORM,
				'post_event_window_days' => '3',
			),
			'id_20' => $this->booking( 20, '2027-03-01', array( 3, 4 ) ),
		);

		$wpdb         = Mockery::mock( 'wpdb' );
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			static fn( $sql, ...$args ) => array(
				'sql'  => $sql,
				'args' => is_array( $args[0] ?? null ) ? $args[0] : $args,
			)
		);
		$wpdb->shouldReceive( 'get_row' )->andReturn( null );
		$wpdb->shouldReceive( 'update' )->andReturnUsing(
			function ( $table, $data, $where ) {
				$this->assertSame( 'wp_ffc_audience_bookings', $table );
				$this->updates[] = array( $data, $where );
				$row             = $this->cache[ 'id_' . $where['id'] ];
				foreach ( $data as $column => $value ) {
					$row->{$column} = $value;
				}
				return 1;
			}
		);
		$wpdb->shouldReceive( 'get_results' )->andReturnUsing(
			function ( $q ) {
				if ( str_contains( $q['sql'], 'WHERE b.group_id = %d' ) ) {
					return array_values(
						array_filter(
							array_map( static fn( $row ) => is_object( $row ) && isset( $row->booking_date ) ? $row : null, $this->cache ),
							static fn( $row ) => null !== $row && (string) end( $q['args'] ) === (string) ( $row->group_id ?? '' )
						)
					);
				}
				if ( str_starts_with( $q['sql'], 'SELECT user_id, auth_code FROM %i WHERE audience_booking_id IN (' ) ) {
					$this->code_reads[] = $q['args'];
					$out                = array();
					foreach ( $this->codes as $user_id => $code ) {
						$out[] = array(
							'user_id'   => (string) $user_id,
							'auth_code' => $code,
						);
					}
					return $out;
				}
				$this->fail( 'Unexpected get_results(): ' . $q['sql'] );
			}
		);
		$wpdb->shouldReceive( 'get_col' )->andReturnUsing(
			function ( $q ) {
				if ( str_starts_with( $q['sql'], 'SELECT attendance_date FROM %i WHERE booking_id = %d AND user_id = %d' ) ) {
					return $this->present[ (int) $q['args'][2] ] ?? array();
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

	/**
	 * A booking row, 14:00 to 16:00 in São Paulo.
	 *
	 * @param int       $id    Booking id.
	 * @param string    $day   Its day.
	 * @param list<int> $users People on it.
	 */
	private function booking( int $id, string $day, array $users ): object {
		return (object) array(
			'id'           => (string) $id,
			'schedule_id'  => '2',
			'status'       => 'active',
			'created_by'   => '3',
			'description'  => 'Music training',
			'booking_date' => $day,
			'end_date'     => null,
			'start_time'   => '14:00:00',
			'end_time'     => '16:00:00',
			'audiences'    => array(),
			'users'        => $users,
		);
	}

	/**
	 * A moment in São Paulo.
	 */
	private function sp( string $moment ): int {
		return ( new \DateTimeImmutable( $moment, new \DateTimeZone( 'America/Sao_Paulo' ) ) )->getTimestamp();
	}

	public function test_an_event_is_reached_through_its_series_and_then_its_group(): void {
		$this->cache['id_7'] = (object) array(
			'id'        => '7',
			'series_id' => '5',
			'group_id'  => '6',
		);
		$this->cache['id_5'] = (object) array(
			'id'        => '5',
			'series_id' => '5',
			'group_id'  => '4',
		);
		$this->cache['id_4'] = (object) array(
			'id'       => '4',
			'group_id' => '4',
		);

		$this->assertSame( '4', AudienceOperatorAccess::lead( $this->cache['id_7'] )->id, 'a later date of another space reaches the event\'s first booking' );
		$this->assertSame( '4', AudienceOperatorAccess::lead( $this->cache['id_5'] )->id );
		$this->assertSame( '20', AudienceOperatorAccess::lead( $this->cache['id_20'] )->id, 'a lone booking is its own event' );
		$this->assertTrue( AudienceOperatorAccess::is_lead( $this->cache['id_4'] ) );
		$this->assertFalse( AudienceOperatorAccess::is_lead( $this->cache['id_5'] ) );
	}

	public function test_the_access_lasts_thirty_days_past_the_form(): void {
		$closes = $this->sp( '2027-03-04 16:00' );

		$this->assertSame( $closes + 30 * DAY_IN_SECONDS, AudienceOperatorAccess::expires_at( $this->cache['id_20'] ) );

		$this->cache['id_2']->post_event_form_id = '0';
		$this->assertSame( $this->sp( '2027-03-01 16:00' ) + 30 * DAY_IN_SECONDS, AudienceOperatorAccess::expires_at( $this->cache['id_20'] ), 'without a form, from the event\'s end' );
	}

	public function test_a_link_opens_its_event_only_while_it_stands(): void {
		$booking = $this->cache['id_20'];
		$key     = AudienceOperatorAccess::issue( $booking );
		$now     = $this->sp( '2027-03-01 10:00' );

		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $key );
		$this->assertSame( array( 'id' => 20 ), $this->updates[0][1] );
		$this->assertNotSame( $key, $booking->operator_key, 'only a hash of the key is stored' );
		$this->assertSame( 64, strlen( $booking->operator_key ) );

		$this->assertSame( $booking, AudienceOperatorAccess::find( 20, $key, $now ) );
		$this->assertNull( AudienceOperatorAccess::find( 20, str_repeat( '0', 32 ), $now ), 'another key' );
		$this->assertNull( AudienceOperatorAccess::find( 20, strtoupper( $key ), $now ), 'a key of another shape' );
		$this->assertNull( AudienceOperatorAccess::find( 0, $key, $now ) );
		$this->assertNull( AudienceOperatorAccess::find( 21, $key, $now ), 'a booking that is gone' );

		$expires = AudienceOperatorAccess::expires_at( $booking );
		$this->assertSame( $booking, AudienceOperatorAccess::find( 20, $key, $expires ), 'open up to its last second' );
		$this->assertNull( AudienceOperatorAccess::find( 20, $key, $expires + 1 ) );

		$booking->status = 'cancelled';
		$this->assertNull( AudienceOperatorAccess::find( 20, $key, $now ), 'a cancelled event' );
		$booking->status = 'active';

		$newer = AudienceOperatorAccess::issue( $booking );
		$this->assertNull( AudienceOperatorAccess::find( 20, $key, $now ), 'a new key replaces the old one' );
		$this->assertSame( $booking, AudienceOperatorAccess::find( 20, $newer, $now ) );

		$this->assertTrue( AudienceOperatorAccess::revoke( $booking ) );
		$this->assertNull( $booking->operator_key );
		$this->assertNull( AudienceOperatorAccess::find( 20, $newer, $now ) );
		$this->assertFalse( AudienceOperatorAccess::active( $booking, $now ) );
	}

	public function test_the_code_goes_with_its_key(): void {
		$key  = str_repeat( 'ab', 16 );
		$code = AudienceOperatorAccess::code( $key );

		$this->assertMatchesRegularExpression( '/^\d{6}$/', $code );
		$this->assertSame( $code, AudienceOperatorAccess::code( $key ), 'the same key, the same code' );
		$this->assertNotSame( $code, AudienceOperatorAccess::code( str_repeat( 'cd', 16 ) ) );
		$this->assertTrue( AudienceOperatorAccess::code_matches( $key, $code ) );
		$this->assertTrue( AudienceOperatorAccess::code_matches( $key, substr( $code, 0, 3 ) . ' ' . substr( $code, 3 ) ), 'typed with a space' );
		$this->assertFalse( AudienceOperatorAccess::code_matches( $key, substr( $code, 0, 5 ) ) );
		$this->assertFalse( AudienceOperatorAccess::code_matches( $key, substr( $code, 0, 5 ) . ( '9' === $code[5] ? '0' : '9' ) ) );
	}

	public function test_a_session_ends_with_its_time_or_its_key(): void {
		$booking = $this->cache['id_20'];
		AudienceOperatorAccess::issue( $booking );
		$now   = $this->sp( '2027-03-01 10:00' );
		$token = AudienceOperatorAccess::session( $booking, $now );

		$this->assertSame( $booking, AudienceOperatorAccess::from_session( 20, $token, $now + 60 ) );
		$this->assertSame( $booking, AudienceOperatorAccess::from_session( 20, $token, $now + AudienceOperatorAccess::SESSION_SECONDS ) );
		$this->assertNull( AudienceOperatorAccess::from_session( 20, $token, $now + AudienceOperatorAccess::SESSION_SECONDS + 1 ), 'expired' );
		$this->assertNull( AudienceOperatorAccess::from_session( 0, $token, $now ) );
		$this->assertNull( AudienceOperatorAccess::from_session( 20, 'garbage', $now ) );

		list( $expires, $signature ) = explode( '.', $token );
		$this->assertNull( AudienceOperatorAccess::from_session( 20, ( (int) $expires + 3600 ) . '.' . $signature, $now ), 'a stretched expiry' );

		AudienceOperatorAccess::issue( $booking );
		$this->assertNull( AudienceOperatorAccess::from_session( 20, $token, $now + 60 ), 'a new key ends the session' );
	}

	public function test_the_roster_lists_every_person_with_days_rule_and_certificate(): void {
		$this->cache['id_20']->users = array( 3, 4, 9 );
		$this->present               = array(
			3 => array( '2027-03-01' ),
			9 => array(),
		);
		$this->codes                 = array(
			3  => 'ABCD-1234',
			12 => 'ZZZZ-0000',
		);

		$rows = AudienceOperatorAccess::roster( $this->cache['id_20'] );

		$this->assertSame( array( array( 20 ) ), array_map( static fn( $args ) => array_slice( $args, 1 ), $this->code_reads ) );
		$this->assertSame(
			array(
				array(
					'name' => '#12',
					'days' => 0,
					'met'  => false,
					'code' => 'ZZZZ-0000',
				),
				array(
					'name' => 'ana',
					'days' => 0,
					'met'  => false,
					'code' => '',
				),
				array(
					'name' => 'Bruna',
					'days' => 1,
					'met'  => true,
					'code' => 'ABCD-1234',
				),
				array(
					'name' => 'Carlos',
					'days' => 0,
					'met'  => false,
					'code' => '',
				),
			),
			$rows,
			'sorted by name, case aside; a certificate holder off the list is still listed'
		);

		$source = new AudienceOperatorExportSource( $this->cache['id_20'], $rows );
		$this->assertSame( array( 'Name', 'Days present', 'Attendance rule met', 'Certificate' ), $source->header() );
		$this->assertSame( array( 'Bruna', '1', 'Yes', 'ABCD-1234' ), iterator_to_array( $source->rows() )[2] );
		$this->assertSame( array( 'ana', '0', 'No', '' ), iterator_to_array( $source->rows() )[1] );
	}

	public function test_a_day_present_in_two_spaces_counts_once(): void {
		$this->cache['id_20']->group_id = '20';
		$this->cache['id_22']           = $this->booking( 22, '2027-03-01', array( 3 ) );
		$this->cache['id_22']->group_id = '20';
		$this->present                  = array( 3 => array( '2027-03-01' ) );

		$rows = AudienceOperatorAccess::roster( $this->cache['id_20'] );

		$this->assertSame( array( array( 20, 22 ) ), array_map( static fn( $args ) => array_slice( $args, 1 ), $this->code_reads ), 'the certificates of every space' );
		$this->assertSame( 1, $rows[1]['days'], 'Bruna was present on one day, in both spaces' );
	}

	public function test_revoking_from_the_screen_closes_the_access(): void {
		\FreeFormCertificate\Tests\Support\ActivityLogBuffer::stub_functions();
		Functions\when( 'wp_cache_get' )->alias( fn( $key ) => $this->cache[ $key ] ?? ( 'ffc_sensitive_field_keys_dynamic' === $key ? array() : false ) );
		Functions\when( 'get_option' )->justReturn( false );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		$key = AudienceOperatorAccess::issue( $this->cache['id_20'] );

		$this->assertSame( 'operator_revoked', AudienceAdminAttendance::operator_action( false, $this->cache['id_20'], $this->sp( '2027-03-01 10:00' ) ) );
		$this->assertNull( AudienceOperatorAccess::find( 20, $key, $this->sp( '2027-03-01 10:00' ) ) );
	}

	public function test_no_booking_reads_no_certificate(): void {
		$this->assertSame( array(), AudienceFormInviteReader::issued_codes( array( 0, -3 ) ) );
		$this->assertSame( array(), $this->code_reads );
	}

	public function test_the_schedule_names_the_days_and_hours(): void {
		Functions\when( 'wp_sprintf' )->alias( static fn( $format, $list ) => implode( ', ', $list ) );
		Functions\when( 'get_option' )->justReturn( false );

		$schedule = AudienceOperatorAccess::schedule( $this->cache['id_20'] );

		$this->assertStringContainsString( '01/03/2027', $schedule );
		$this->assertStringContainsString( '14', $schedule );
		$this->assertStringContainsString( '16', $schedule );
	}

	/**
	 * Stubs the mailer reaches.
	 */
	private function mailer_stubs( string $page ): void {
		Functions\when( 'get_option' )->alias(
			static fn( $key, $default = false ) => 'ffc_settings' === $key ? array( 'csv_download_page_url' => $page ) : $default
		);
		Functions\when( 'is_email' )->alias( static fn( $email ) => false !== filter_var( (string) $email, FILTER_VALIDATE_EMAIL ) );
		Functions\when( 'add_query_arg' )->alias( static fn( $args, $url, $third = null ) => is_array( $args ) ? $url . '?' . http_build_query( $args ) : $third . '?' . $args . '=' . $url );
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'get_bloginfo' )->justReturn( 'Site' );
		Functions\when( 'wp_sprintf' )->alias( static fn( $format, $list ) => implode( ', ', $list ) );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
	}

	/**
	 * Stubs a send reaches, the page configured and `wp_mail()` recorded.
	 */
	private function mail_stubs(): void {
		$this->mailer_stubs( 'https://example.com/operator/' );
		Functions\when( 'apply_filters' )->alias( static fn( $hook, $value ) => $value );
		Functions\when( 'do_action' )->justReturn( null );
		Functions\when( 'wp_mail' )->alias(
			function ( ...$args ) {
				$this->mails[] = $args;
				return true;
			}
		);
		Functions\when( 'is_wp_error' )->alias( static fn( $t ) => $t instanceof \WP_Error );
		Functions\when( 'home_url' )->alias( static fn( $path = '' ) => 'https://example.org' . $path );
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'set_transient' )->justReturn( true );
		\FreeFormCertificate\Tests\Support\ActivityLogBuffer::stub_functions();
		// The log's stubs answer the cache too; the bookings live there.
		Functions\when( 'wp_cache_get' )->alias( fn( $key ) => $this->cache[ $key ] ?? ( 'ffc_sensitive_field_keys_dynamic' === $key ? array() : false ) );
	}

	public function test_sending_refuses_what_it_cannot_send(): void {
		$this->mailer_stubs( '' );
		$this->assertSame( 'no_page', AudienceOperatorAccessMailer::send( $this->cache['id_20'], $this->sp( '2027-03-01 10:00' ) )->get_error_code() );

		$this->mailer_stubs( 'https://example.com/operator/' );
		$this->cache['id_20']->created_by = '4';
		$this->assertSame( 'no_email', AudienceOperatorAccessMailer::send( $this->cache['id_20'], $this->sp( '2027-03-01 10:00' ) )->get_error_code() );

		$this->cache['id_20']->created_by = '3';
		$expired                          = AudienceOperatorAccess::expires_at( $this->cache['id_20'] );
		$this->assertSame( 'expired', AudienceOperatorAccessMailer::send( $this->cache['id_20'], $expired )->get_error_code() );

		$this->assertSame( array(), $this->updates, 'nothing issued' );
		$this->assertSame( 'operator_no_page', ( function () {
			$this->mailer_stubs( '' );
			return AudienceAdminAttendance::operator_action( true, $this->cache['id_20'], $this->sp( '2027-03-01 10:00' ) );
		} )() );
	}

	public function test_the_owner_receives_the_link_and_its_code(): void {
		$this->mail_stubs();

		$result = AudienceOperatorAccessMailer::send( $this->cache['id_20'], $this->sp( '2027-03-01 10:00' ) );

		$this->assertTrue( $result );
		$this->assertCount( 1, $this->mails );
		$this->assertSame( 'owner@example.com', $this->mails[0][0] );
		$this->assertMatchesRegularExpression( '/ffc_event=20&ffc_event_key=([0-9a-f]{32})/', $this->mails[0][2] );
		preg_match( '/ffc_event_key=([0-9a-f]{32})/', $this->mails[0][2], $match );
		$this->assertStringContainsString( AudienceOperatorAccess::code( $match[1] ), $this->mails[0][2], 'the code of that very key' );
		$this->assertSame( $this->cache['id_20'], AudienceOperatorAccess::find( 20, $match[1], $this->sp( '2027-03-01 10:00' ) ) );
		$this->assertStringContainsString( 'Music training', $this->mails[0][1] );
	}

	public function test_a_fixed_code_is_replaced_and_attached_with_its_hours(): void {
		$this->mail_stubs();
		Functions\when( 'trailingslashit' )->alias( static fn( $p ) => rtrim( $p, '/' ) . '/' );
		Functions\when( 'sanitize_file_name' )->returnArg();
		Functions\when( 'wp_delete_file' )->alias( static fn( $f ) => unlink( $f ) );
		Functions\when( 'wp_sprintf' )->alias( static fn( $f, $l ) => implode( ', ', $l ) );
		$attached = array();
		Functions\when( 'wp_mail' )->alias(
			function ( ...$args ) use ( &$attached ) {
				$this->mails[] = $args;
				foreach ( (array) ( $args[4] ?? array() ) as $file ) {
					$attached[ basename( $file ) ] = is_file( $file ) ? (string) file_get_contents( $file ) : '';
				}
				return true;
			}
		);
		$lead                   = $this->cache['id_20'];
		$lead->checkin_qr_fixed = '1';
		$lead->checkin_qr_key   = str_repeat( 'a', 32 );
		$lead->checkin_auto     = '0';
		$lead->environment_name = 'Hall';
		$before                 = \FreeFormCertificate\Audience\AudienceCheckinCode::fixed_code( $lead );

		$this->assertTrue( AudienceOperatorAccessMailer::send( clone $lead, $this->sp( '2027-03-01 10:00' ) ) );

		$this->assertNotSame( str_repeat( 'a', 32 ), $this->cache['id_20']->checkin_qr_key, 'a new access replaces the secret' );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', (string) $this->cache['id_20']->checkin_qr_key );
		$this->assertNotSame( $before, \FreeFormCertificate\Audience\AudienceCheckinCode::fixed_code( $this->cache['id_20'] ) );
		$this->assertSame( array( 'check-in-Hall.png' ), array_keys( $attached ), 'one image, named after its space' );
		$this->assertStringStartsWith( "\x89PNG", $attached['check-in-Hall.png'] );
		$this->assertSame( \FreeFormCertificate\Audience\AudienceFixedCheckinQr::png( $this->cache['id_20'] ), $attached['check-in-Hall.png'], 'the image of the new code, not the one it replaced' );
		$this->assertStringContainsString( 'The check-in QR code is attached.', $this->mails[0][2] );
		$this->assertStringContainsString( 'which an organiser opens on the event screen', $this->mails[0][2] );
		$this->assertStringContainsString( 'No location is set for Hall', $this->mails[0][2] );
		foreach ( $this->mails[0][4] as $file ) {
			$this->assertFileDoesNotExist( $file, 'the image is deleted once sent' );
			$this->assertDirectoryDoesNotExist( dirname( $file ) );
		}

		$this->mails             = array();
		$attached                = array();
		$lead->checkin_qr_fixed  = '0';
		$this->cache['id_20']    = $lead;
		$key                     = $lead->checkin_qr_key;
		AudienceOperatorAccessMailer::send( $lead, $this->sp( '2027-03-01 10:00' ) );
		$this->assertSame( array(), $attached, 'a rotating code attaches nothing' );
		$this->assertSame( $key, $this->cache['id_20']->checkin_qr_key );
		$this->assertStringNotContainsString( 'check-in QR', $this->mails[0][2] );

		$this->mails            = array();
		$lead->checkin_qr_fixed = '1';
		$lead->checkin_qr       = '0';
		AudienceOperatorAccessMailer::send( $lead, $this->sp( '2027-03-01 10:00' ) );
		$this->assertSame( array(), $attached, 'no projected code, nothing to attach' );
	}

	public function test_an_event_that_opens_itself_names_each_date_s_check_in_hours(): void {
		$this->mail_stubs();
		$lead                       = $this->cache['id_20'];
		$lead->checkin_auto         = '1';
		$lead->checkin_opens_before = '30';
		$lead->checkin_closes_after = '15';

		$this->assertSame(
			'It is accepted only while check-in is open: 01/03/2027, 13:30–16:15.',
			\FreeFormCertificate\Audience\AudienceFixedCheckinQr::hours( $lead )
		);

		$lead->checkin_qr       = '0';
		$lead->checkin_terminal = '0';
		$this->assertStringContainsString( 'which an organiser opens', \FreeFormCertificate\Audience\AudienceFixedCheckinQr::hours( $lead ), 'no path, nothing opens itself' );
	}

	public function test_a_new_booking_sends_from_its_lead_and_only_with_a_form(): void {
		$this->mail_stubs();

		$this->cache['id_21']            = $this->booking( 21, '2027-03-08', array( 3 ) );
		$this->cache['id_21']->group_id  = '20';
		AudienceOperatorAccessMailer::on_created( 21 );
		AudienceOperatorAccessMailer::on_created( 99 );
		$this->assertSame( array(), $this->mails, 'another space of the event and a missing booking send nothing' );

		$this->cache['id_2']->post_event_form_id = '0';
		AudienceOperatorAccessMailer::on_created( 20 );
		$this->assertSame( array(), $this->mails, 'an event without a form sends nothing' );

		$this->cache['id_2']->post_event_form_id = (string) self::FORM;
		AudienceOperatorAccessMailer::on_created( 20 );
		$this->assertCount( 1, $this->mails, 'the event\'s first booking with a form sends' );
	}
}
