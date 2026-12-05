<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use FreeFormCertificate\Tests\Support\FakeCredentials;
use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use FreeFormCertificate\Audience\AudienceFormReminder;
use FreeFormCertificate\Core\AppPush;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * The app's reminder before a post-event form closes (#3160): when it is
 * due, who receives it, and that a booking is reminded once.
 *
 * Runs the real AudiencePostEventForm, AudienceBookingReader,
 * AudienceFormInviteReader and AudienceFormInviteMailer::link() over the
 * `$wpdb` double of {@see AudiencePostEventPendingTest}: a one-day booking
 * ending at OPENS with its own seven-day form window. The booking row is
 * served from the object cache, so no row query runs.
 *
 * @covers \FreeFormCertificate\Audience\AudienceFormReminder
 */
class AudienceFormReminderTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/** 2027-01-15 08:00:00 UTC: the booking's last day ends here. */
	private const OPENS = 1800000000;

	private const CLOSES = 1800000000 + 7 * 86400;

	private const FORM = 40;

	private const PAGE = 77;

	private const PAGE_URL = 'https://example.org/form/';

	/** @var bool Whether post 40 is a published certificate form. */
	private bool $form_published = true;

	/** @var list<int> Pages get_posts() answers as holding a form shortcode. */
	private array $pages = array();

	/** @var list<string> User IDs on the booking, as the booking-users query answers. */
	private array $participants = array();

	/** @var list<array<string, string>> Submission rows the answers query returns. */
	private array $answers = array();

	/** @var list<string> Booking IDs the ended-between query answers. */
	private array $ended = array();

	/** @var mixed What the reminders option holds. */
	private $stored = array();

	/** @var list<mixed> Every value written to the reminders option. */
	private array $writes = array();

	/** @var list<string> Every SQL string the double ran. */
	private array $ran = array();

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

		$this->form_published = true;
		$this->pages          = array( self::PAGE );
		$this->participants   = array( '9', '10', '11' );
		$this->ended          = array( '5' );
		$this->stored         = array();
		$this->writes         = array();
		$this->answers        = array();
		$this->ran            = array();

		Functions\when( '__' )->returnArg();
		Functions\when( 'get_the_title' )->justReturn( 'Evaluation' );
		Functions\when( 'wp_salt' )->justReturn( FakeCredentials::WP_SALT );
		Functions\when( 'add_query_arg' )->alias( static fn( $key, $value, $url ) => $url . '?' . $key . '=' . $value );
		Functions\when( 'get_post_field' )->alias(
			static fn( $field, $id ) => self::PAGE === (int) $id ? 'Intro [ffc_form id="' . self::FORM . '"]' : ''
		);
		Functions\when( 'get_permalink' )->alias( static fn( $id ) => self::PAGE === (int) $id ? self::PAGE_URL : false );
		Functions\when( 'get_posts' )->alias( fn() => $this->pages );
		Functions\when( 'get_post' )->alias( fn( $id ) => $this->post( (int) $id ) );
		Functions\when( 'wp_timezone' )->alias( static fn() => new \DateTimeZone( 'UTC' ) );
		Functions\when( 'wp_date' )->alias(
			static fn( $format, $ts = null, $tz = null ) => ( new \DateTimeImmutable( '@' . (int) $ts ) )->setTimezone( $tz ?? new \DateTimeZone( 'UTC' ) )->format( $format )
		);
		Functions\when( 'wp_cache_get' )->alias( fn( $key ) => 'id_5' === $key ? $this->booking() : false );
		Functions\when( 'get_option' )->alias(
			function ( $key, $default = false ) {
				if ( AudienceFormReminder::OPTION === $key ) {
					return $this->stored;
				}
				if ( 'ffc_settings' === $key ) {
					// What DateFormatter reads.
					return array(
						'date_format' => 'Y-m-d',
						'time_format' => 'H:i',
					);
				}
				return $default;
			}
		);

		$wpdb         = Mockery::mock( 'wpdb' );
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			static function ( $sql, ...$args ) {
				$flat = 1 === count( $args ) && is_array( $args[0] ) ? $args[0] : $args;
				return array(
					'sql'  => $sql,
					'args' => $flat,
				);
			}
		);
		$wpdb->shouldReceive( 'get_results' )->andReturnUsing(
			function ( $q ) {
				$this->ran[] = $q['sql'];
				if ( false !== strpos( $q['sql'], 'WHERE ba.booking_id = %d' ) ) {
					// No audience on the booking: its participants are added directly.
					return array();
				}
				if ( false !== strpos( $q['sql'], 'WHERE audience_booking_id = %d' ) ) {
					$this->assertSame( 'wp_ffc_submissions', $q['args'][0] );
					$this->assertSame( 5, $q['args'][1] );
					return $this->answers;
				}
				$this->fail( 'Unexpected get_results(): ' . $q['sql'] );
			}
		);
		$wpdb->shouldReceive( 'get_col' )->andReturnUsing(
			function ( $q ) {
				$this->ran[] = $q['sql'];
				if ( false !== strpos( $q['sql'], 'SELECT user_id FROM %i WHERE booking_id = %d' ) ) {
					return $this->participants;
				}
				if ( false !== strpos( $q['sql'], 'SELECT id FROM %i WHERE status = \'active\' AND ((end_date BETWEEN' ) ) {
					return $this->ended;
				}
				if ( false !== strpos( $q['sql'], 'SELECT attendance_date FROM %i WHERE booking_id = %d AND user_id = %d' ) ) {
					// Nobody was recorded present.
					return array();
				}
				$this->fail( 'Unexpected get_col(): ' . $q['sql'] );
			}
		);
		$wpdb->shouldReceive( 'get_row' )->andReturnUsing(
			function ( $q ) {
				$this->fail( 'Unexpected get_row(): ' . $q['sql'] );
			}
		);
		$wpdb->shouldReceive( 'get_var' )->andReturnUsing(
			function ( $q ) {
				$this->fail( 'Unexpected get_var(): ' . $q['sql'] );
			}
		);
		$wpdb->shouldReceive( 'query' )->andReturnUsing(
			function ( $q ) {
				$this->fail( 'Unexpected query(): ' . ( is_array( $q ) ? $q['sql'] : $q ) );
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
	 * The post get_post() answers: form 40, published unless a test says not.
	 *
	 * @param int $id Post ID.
	 * @return \WP_Post|null
	 */
	private function post( int $id ): ?\WP_Post {
		if ( self::FORM !== $id || ! $this->form_published ) {
			return null;
		}
		$post              = new \WP_Post();
		$post->ID          = $id;
		$post->post_type   = 'ffc_form';
		$post->post_status = 'publish';
		return $post;
	}

	/**
	 * A one-day booking ending at OPENS, carrying its own post-event settings:
	 * form 40, a 7-day window.
	 *
	 * @param string $status         Booking status.
	 * @param bool   $attendees_only Whether only those present may answer.
	 * @return object
	 */
	private function booking( string $status = 'active', bool $attendees_only = false ): object {
		return (object) array(
			'id'                        => 5,
			'status'                    => $status,
			'booking_date'              => '2027-01-15',
			'start_time'                => '07:00:00',
			'end_time'                  => '08:00:00',
			'post_event_custom'         => 1,
			'post_event_form_id'        => self::FORM,
			'post_event_window_days'    => 7,
			'post_event_attendees_only' => $attendees_only ? 1 : 0,
		);
	}

	/**
	 * Whether the double ran a query containing a fragment.
	 *
	 * @param string $fragment SQL fragment.
	 * @return bool
	 */
	private function ran( string $fragment ): bool {
		foreach ( $this->ran as $sql ) {
			if ( false !== strpos( $sql, $fragment ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Make Site PWA listen, capture the option writes and every push.
	 *
	 * @return \ArrayObject<int, array{0: list<int>, 1: array<string, string>, 2: string}>
	 */
	private function listening(): \ArrayObject {
		Functions\when( 'has_action' )->justReturn( 10 );
		Functions\when( 'home_url' )->justReturn( 'https://example.org/' );
		Functions\when( 'update_option' )->alias(
			function ( $key, $value ) {
				$this->assertSame( AudienceFormReminder::OPTION, $key );
				$this->stored   = $value;
				$this->writes[] = $value;
				return true;
			}
		);
		$pushes = new \ArrayObject();
		Functions\when( 'do_action' )->alias(
			static function ( $hook, ...$args ) use ( $pushes ): void {
				if ( 'site_pwa_push' === $hook ) {
					$pushes[] = $args;
				}
			}
		);
		return $pushes;
	}

	public function test_the_reminder_is_due_only_in_the_last_day_of_the_form(): void {
		$day = 86400;

		$this->assertSame( 0, AudienceFormReminder::due( $this->booking(), self::CLOSES - $day - 60 ), 'before the last day' );
		$this->assertSame( self::CLOSES, AudienceFormReminder::due( $this->booking(), self::CLOSES - $day ), 'the last day starts' );
		$this->assertSame( self::CLOSES, AudienceFormReminder::due( $this->booking(), self::CLOSES - 60 ), 'a minute before it closes' );
		$this->assertSame( 0, AudienceFormReminder::due( $this->booking(), self::CLOSES ), 'closed' );
		$this->assertSame( 0, AudienceFormReminder::due( $this->booking( 'cancelled' ), self::CLOSES - 60 ), 'cancelled' );
	}

	public function test_a_form_open_for_less_than_two_days_gets_no_reminder(): void {
		$short                         = $this->booking();
		$short->post_event_window_days = 1;

		$this->assertSame( 0, AudienceFormReminder::due( $short, self::OPENS + 3600 ) );
	}

	public function test_only_the_people_who_have_not_answered_are_reminded(): void {
		$this->answers = array(
			array(
				'user_id' => '10',
				'status'  => 'publish',
			),
		);

		$this->assertSame( array( 9, 11 ), AudienceFormReminder::recipients( $this->booking(), self::CLOSES - 60 ) );
	}

	public function test_nobody_is_reminded_when_no_page_embeds_the_form(): void {
		$this->pages = array();

		$this->assertSame( array(), AudienceFormReminder::recipients( $this->booking(), self::CLOSES - 60 ) );
	}

	public function test_a_due_booking_is_pushed_once_and_stamped_before_the_send(): void {
		$pushes = $this->listening();
		$now    = self::CLOSES - 3600;

		$this->assertSame( 3, AudienceFormReminder::scan( $now ) );
		$this->assertCount( 1, $pushes );
		$this->assertSame( array( 9, 10, 11 ), $pushes[0][0] );
		$this->assertSame( 'ffc_audience_booking-form_closing', $pushes[0][1]['tag'] );
		$this->assertSame( AppPush::AUDIENCE_BOOKING, $pushes[0][2] );
		$this->assertSame( array( array( 5 => self::CLOSES ) ), $this->writes );

		// The next hourly run finds the stamp and sends nothing.
		$this->assertSame( 0, AudienceFormReminder::scan( $now + 3600 ) );
		$this->assertCount( 1, $pushes, 'A booking is reminded once.' );
	}

	public function test_a_stamp_is_dropped_once_its_form_closed(): void {
		$this->listening();
		$this->ended  = array();
		$this->stored = array(
			5 => self::CLOSES,
			6 => self::OPENS,
		);

		$this->assertSame( 0, AudienceFormReminder::scan( self::CLOSES - 60 ) );
		$this->assertSame( array( array( 5 => self::CLOSES ) ), $this->writes );
	}

	public function test_without_site_pwa_nothing_is_read_or_sent(): void {
		Functions\when( 'has_action' )->justReturn( false );
		Actions\expectDone( 'site_pwa_push' )->never();

		$this->assertSame( 0, AudienceFormReminder::scan( self::CLOSES - 60 ) );
		$this->assertSame( array(), $this->ran, 'No query runs.' );
	}
}
