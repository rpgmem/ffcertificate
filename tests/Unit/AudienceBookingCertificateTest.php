<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Audience\AudienceBookingCertificate;
use PHPUnit\Framework\TestCase;

/**
 * The certificate line of the booking dialog (#3357): what it starts from,
 * and what a new booking stores when it was changed.
 *
 * @covers \FreeFormCertificate\Audience\AudienceBookingCertificate
 */
final class AudienceBookingCertificateTest extends TestCase {

	private const FORM = 40;

	/** @var array<int, array<string, string>> Form id → meta. */
	private array $meta = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->meta = array();
		Functions\when( 'get_option' )->alias(
			static function ( $key, $default = false ) {
				if ( 'ffc_certificate_signers' === $key ) {
					return array(
						array( 'id' => 1, 'user_id' => 7, 'active' => true ),
						array( 'id' => 2, 'user_id' => 8, 'active' => false ),
						array( 'id' => 4, 'user_id' => 9, 'active' => true ),
					);
				}
				return $default;
			}
		);
		Functions\when( 'get_post' )->alias(
			static function ( $id ) {
				if ( self::FORM !== (int) $id ) {
					return null;
				}
				$post              = new \WP_Post();
				$post->ID          = self::FORM;
				$post->post_type   = 'ffc_form';
				$post->post_status = 'publish';
				return $post;
			}
		);
		Functions\when( 'get_post_meta' )->alias( fn( $id, $key ) => $this->meta[ (int) $id ][ $key ] ?? '' );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * A calendar row.
	 *
	 * @param array<string, mixed> $fields Columns.
	 */
	private function calendar( array $fields = array() ): object {
		return (object) ( $fields + array(
			'id'                        => 3,
			'post_event_form_id'        => self::FORM,
			'post_event_window_days'    => 7,
			'post_event_attendees_only' => 1,
			'post_event_auto_issue'     => 1,
		) );
	}

	public function test_a_calendar_without_a_published_form_offers_no_line(): void {
		$this->assertNull( AudienceBookingCertificate::config( $this->calendar( array( 'post_event_form_id' => 0 ) ), 7 ) );
		$this->assertNull( AudienceBookingCertificate::config( $this->calendar( array( 'post_event_form_id' => 41 ) ), 7 ) );
		$this->assertSame( array(), AudienceBookingCertificate::columns( array( 'require_evaluation' => '1' ), $this->calendar( array( 'post_event_form_id' => 41 ) ) ) );
	}

	public function test_the_line_starts_from_the_calendar_settings(): void {
		$config = AudienceBookingCertificate::config(
			$this->calendar(
				array(
					'certificate_signers'    => '4,0,0',
					'post_event_auto_issue'  => 0,
					'post_event_window_days' => 10,
				)
			),
			0
		);

		$this->assertSame(
			array(
				'signers'           => array( 1 => 4, 2 => 0, 3 => 0 ),
				'requireEvaluation' => true,
				'windowDays'        => 10,
				'maxWindowDays'     => 90,
			),
			$config
		);
	}

	public function test_a_calendar_naming_no_signer_starts_from_its_form(): void {
		$this->meta[ self::FORM ] = array( '_ffc_signer_id' => '4' );

		$config = AudienceBookingCertificate::config( $this->calendar(), 0 );

		$this->assertSame( array( 1 => 4, 2 => 0, 3 => 0 ), $config['signers'] );
		$this->assertFalse( $config['requireEvaluation'], 'auto-issue is no evaluation' );
	}

	public function test_the_person_booking_signs_too_when_they_are_an_active_signer(): void {
		$calendar = $this->calendar( array( 'certificate_signers' => '4,0,0' ) );

		$this->assertSame( array( 1 => 4, 2 => 1, 3 => 0 ), AudienceBookingCertificate::config( $calendar, 7 )['signers'], 'first empty position' );
		$this->assertSame( array( 1 => 4, 2 => 0, 3 => 0 ), AudienceBookingCertificate::config( $calendar, 9 )['signers'], 'already named' );
		$this->assertSame( array( 1 => 4, 2 => 0, 3 => 0 ), AudienceBookingCertificate::config( $calendar, 8 )['signers'], 'an inactive signer is not added' );
		$this->assertSame( array( 1 => 4, 2 => 1, 3 => 4 ), AudienceBookingCertificate::with_booker( array( 1 => 4, 2 => 1, 3 => 4 ), 7 ), 'no empty position' );
		$this->assertSame( 0, AudienceBookingCertificate::signer_of( 0 ) );
		$this->assertSame( 0, AudienceBookingCertificate::signer_of( 12 ) );
	}

	public function test_no_account_is_a_signer_even_beside_a_signer_kept_without_one(): void {
		Functions\when( 'get_option' )->justReturn( array( array( 'id' => 6, 'user_id' => 0, 'active' => true ) ) );

		$this->assertSame( 0, AudienceBookingCertificate::signer_of( 0 ) );
	}

	public function test_signers_left_as_the_calendar_names_them_are_not_stored(): void {
		$calendar = $this->calendar( array( 'certificate_signers' => '4,0,0' ) );

		$this->assertSame( array(), AudienceBookingCertificate::columns( array( 'certificate_signers' => array( 1 => '4', 2 => '0', 3 => '0' ) ), $calendar ) );
		$this->assertSame( array(), AudienceBookingCertificate::columns( array(), $calendar ), 'nothing sent' );
		$this->assertSame( array(), AudienceBookingCertificate::columns( array( 'certificate_signers' => array( 1 => 0, 2 => 0, 3 => 0 ) ), $calendar ), 'none at all follows the calendar' );
		$this->assertSame( array(), AudienceBookingCertificate::columns( array( 'certificate_signers' => 'x' ), $calendar ), 'not a list' );
	}

	public function test_changed_signers_are_stored_and_an_inactive_one_is_refused(): void {
		$calendar = $this->calendar( array( 'certificate_signers' => '4,0,0' ) );

		$this->assertSame(
			array( 'certificate_signers' => '4,1,0' ),
			AudienceBookingCertificate::columns( array( 'certificate_signers' => array( 1 => 4, 2 => 1, 3 => 0 ) ), $calendar )
		);
		$this->assertSame(
			array( 'certificate_signers' => '1,0,0' ),
			AudienceBookingCertificate::columns( array( 'certificate_signers' => array( '1' => '1', '2' => '2', '3' => '-4' ) ), $this->calendar() ),
			'inactive and unreadable positions stay empty'
		);
	}

	public function test_the_evaluation_is_stored_only_when_it_differs_from_the_calendar(): void {
		$calendar = $this->calendar();

		$this->assertSame( array(), AudienceBookingCertificate::columns( array( 'require_evaluation' => '0' ), $calendar ), 'as the calendar' );
		$this->assertSame( array(), AudienceBookingCertificate::columns( array( 'require_evaluation' => 0, 'evaluation_days' => '7' ), $calendar ) );
		$this->assertSame(
			array(
				'post_event_custom'         => 1,
				'post_event_form_id'        => self::FORM,
				'post_event_window_days'    => 7,
				'post_event_attendees_only' => 1,
				'post_event_auto_issue'     => 0,
			),
			AudienceBookingCertificate::columns( array( 'require_evaluation' => '1' ), $calendar ),
			'the calendar window when none is sent'
		);
		$this->assertSame( 14, AudienceBookingCertificate::columns( array( 'require_evaluation' => 0, 'evaluation_days' => 14 ), $calendar )['post_event_window_days'], 'another window alone' );
		$this->assertSame( 90, AudienceBookingCertificate::columns( array( 'require_evaluation' => 1, 'evaluation_days' => 500 ), $calendar )['post_event_window_days'], 'clamped' );
		$this->assertSame( 0, AudienceBookingCertificate::columns( array( 'require_evaluation' => 1 ), $this->calendar( array( 'post_event_attendees_only' => 0 ) ) )['post_event_attendees_only'] );
	}

	public function test_signers_and_evaluation_are_stored_together(): void {
		$columns = AudienceBookingCertificate::columns(
			array(
				'certificate_signers' => array( 1 => 1 ),
				'require_evaluation'  => true,
				'evaluation_days'     => 3,
			),
			$this->calendar()
		);

		$this->assertSame( '1,0,0', $columns['certificate_signers'] );
		$this->assertSame( 3, $columns['post_event_window_days'] );
	}
}
