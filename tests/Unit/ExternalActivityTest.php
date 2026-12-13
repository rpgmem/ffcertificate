<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use FreeFormCertificate\Core\ActivityLogItems;
use FreeFormCertificate\Core\ExternalActivity;
use FreeFormCertificate\Tests\Support\ActivityLogBuffer;
use FreeFormCertificate\Tests\Support\FakeCredentials;
use PHPUnit\Framework\TestCase;

/**
 * Entries other plugins write into the activity log, and how long they are
 * kept (#3243). ActivityLog is the real class, observed through its buffer.
 *
 * @covers \FreeFormCertificate\Core\ExternalActivity
 */
class ExternalActivityTest extends TestCase {

	/** @var array<string, mixed> What `ffc_settings` answers. */
	private array $settings = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'wp_salt' )->justReturn( FakeCredentials::WP_SALT );
		Functions\when( 'get_current_user_id' )->justReturn( 12 );

		ActivityLogBuffer::reset();
		ActivityLogBuffer::stub_functions();
		$this->settings = ActivityLogBuffer::ENABLED_SETTINGS;
		Functions\when( 'get_option' )->alias(
			fn( $key, $fallback = false ) => 'ffc_settings' === $key ? $this->settings : $fallback
		);
	}

	protected function tearDown(): void {
		ActivityLogBuffer::reset();
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_init_registers_the_action_and_the_retention_filter(): void {
		ExternalActivity::init();

		$this->assertNotFalse( has_action( 'ffc_log_external_activity', array( ExternalActivity::class, 'record' ) ) );
		$this->assertNotFalse( has_filter( 'ffc_external_activity_retention_days', array( ExternalActivity::class, 'retention_days' ) ) );
	}

	public function test_an_entry_is_written_under_its_source_on_the_audit_item(): void {
		$this->assertTrue( ExternalActivity::write( 'waitcast', 'access_viewed', array( 'record' => 5 ), 3 ) );

		$rows = ActivityLogBuffer::contexts();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'external_waitcast_access_viewed', $rows[0]['action'] );
		$this->assertSame( array( 'source' => 'waitcast', 'record' => 5 ), $rows[0]['context'] );
		$this->assertSame( 3, (int) ActivityLogBuffer::entries()[0]['user_id'] );
		$this->assertSame( 'external_audit', ActivityLogItems::for_action( $rows[0]['action'] ) );
		$this->assertTrue( ActivityLogItems::is_audit( 'external_audit' ) );
	}

	public function test_the_listener_writes_through_the_same_rules(): void {
		ExternalActivity::record( 'waitcast', 'access_viewed' );
		ExternalActivity::record( 'Bad Source', 'access_viewed' );

		$this->assertCount( 1, ActivityLogBuffer::entries() );
	}

	public function test_the_signed_in_user_acts_when_none_is_named(): void {
		ExternalActivity::write( 'waitcast', 'access_viewed' );

		$this->assertSame( 12, (int) ActivityLogBuffer::entries()[0]['user_id'] );
	}

	/**
	 * @return array<string, array{mixed, mixed}>
	 */
	public static function malformed(): array {
		return array(
			'upper case source' => array( 'WaitCast', 'viewed' ),
			'spaces'            => array( 'waitcast', 'access viewed' ),
			'empty action'      => array( 'waitcast', '' ),
			'too long'          => array( 'waitcast', str_repeat( 'a', 41 ) ),
			'leading digit'     => array( '1source', 'viewed' ),
			'not a string'      => array( array(), 'viewed' ),
		);
	}

	/**
	 * @dataProvider malformed
	 *
	 * @param mixed $source The source.
	 * @param mixed $action The action.
	 */
	public function test_a_malformed_source_or_action_writes_nothing( $source, $action ): void {
		$this->assertFalse( ExternalActivity::write( $source, $action ) );
		$this->assertSame( array(), ActivityLogBuffer::entries() );
	}

	public function test_a_context_that_is_not_an_array_is_dropped(): void {
		ExternalActivity::write( 'waitcast', 'viewed', 'text' );

		$this->assertSame( array( 'source' => 'waitcast' ), ActivityLogBuffer::contexts()[0]['context'] );
	}

	public function test_retention_follows_the_log(): void {
		$this->settings['activity_log_retention_days'] = 180;
		$this->assertSame( 180, ExternalActivity::retention_days() );
	}

	public function test_a_log_kept_indefinitely_answers_the_longest_retention(): void {
		$this->settings['activity_log_retention_days'] = 0;
		$this->assertSame( \FreeFormCertificate\Core\ActivityLogRetention::DAYS_MAX, ExternalActivity::retention_days() );
	}

	public function test_retention_is_zero_while_the_log_is_off(): void {
		$this->settings['enable_activity_log'] = 0;
		$this->assertSame( 0, ExternalActivity::retention_days() );
	}

	public function test_retention_is_zero_while_the_item_is_off(): void {
		$this->settings['activity_log_item_external_audit'] = 0;
		$this->assertSame( 0, ExternalActivity::retention_days() );
		$this->assertFalse( ExternalActivity::write( 'waitcast', 'viewed' ) );
	}

	public function test_a_source_names_its_action(): void {
		Filters\expectApplied( 'ffc_external_activity_labels' )->andReturn( array( 'external_waitcast_viewed' => 'Access record viewed' ) );

		$this->assertSame( 'Access record viewed', ExternalActivity::label( 'external_waitcast_viewed' ) );
	}

	public function test_an_unnamed_action_reads_in_words_and_others_are_not_its_own(): void {
		$this->assertSame( 'Waitcast Viewed', ExternalActivity::label( 'external_waitcast_viewed' ) );
		$this->assertNull( ExternalActivity::label( 'settings_changed' ) );
	}
}
