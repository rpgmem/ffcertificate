<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use FreeFormCertificate\Audience\AudienceEventForm;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * A copy of the certificate form for one audience event (#3362).
 *
 * @covers \FreeFormCertificate\Audience\AudienceEventForm
 */
class AudienceEventFormTest extends TestCase {

	use MockeryPHPUnitIntegration;

	private const FORM = 40;

	/** @var array<int, \WP_Post> Posts get_post() answers. */
	private array $posts = array();

	/** @var array<int, array<string, list<mixed>>> Post meta, by post. */
	private array $meta = array();

	/** @var list<array<string, mixed>> Every wp_insert_post() call. */
	private array $inserted = array();

	/** @var list<array<int, mixed>> Every booking UPDATE: data, where. */
	private array $updates = array();

	/** @var list<string> Capabilities the current user holds. */
	private array $caps = array( 'ffc_manage_forms' );

	/** @var mixed */
	private $wpdb_backup;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->wpdb_backup = $GLOBALS['wpdb'] ?? null;

		$this->posts    = array( self::FORM => $this->post( self::FORM, 'ffc_form', 'Workshop certificate' ) );
		$this->meta     = array(
			self::FORM => array(
				'_ffc_form_config'          => array( serialize( array( 'title' => 'x' ) ) ),
				'_ffc_form_fields'          => array( serialize( array( array( 'name' => 'cpf_rf' ) ) ) ),
				'_ffc_csv_public_hash'      => array( 'fake-hash' ),
				'_ffc_csv_public_count'     => array( '3' ),
				'_ffc_short_url_paused'     => array( '1' ),
				'_edit_lock'                => array( '1:1' ),
				'_wp_old_slug'              => array( 'old' ),
				'_ffc_audience_booking_id'  => array( '5' ),
				'_ffc_csv_public_enabled'   => array( '1' ),
			),
		);
		$this->inserted = array();
		$this->updates  = array();
		$this->caps     = array( 'ffc_manage_forms' );

		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'is_wp_error' )->alias( static fn( $v ) => $v instanceof \WP_Error );
		Functions\when( 'maybe_unserialize' )->alias( static fn( $v ) => is_string( $v ) && false !== @unserialize( $v ) ? unserialize( $v ) : $v ); // phpcs:ignore
		Functions\when( 'get_current_user_id' )->justReturn( 3 );
		Functions\when( 'current_user_can' )->alias( fn( $cap ) => in_array( $cap, $this->caps, true ) );
		Functions\when( 'get_post' )->alias( fn( $id ) => $this->posts[ (int) $id ] ?? null );
		Functions\when( 'get_post_meta' )->alias(
			function ( $id, $key = '', $single = false ) {
				$all = $this->meta[ (int) $id ] ?? array();
				if ( '' === $key ) {
					return $all;
				}
				$values = $all[ $key ] ?? array();
				return $single ? ( $values[0] ?? '' ) : $values;
			}
		);
		Functions\when( 'add_post_meta' )->alias(
			function ( $id, $key, $value ) {
				$this->meta[ (int) $id ][ $key ][] = $value;
				return true;
			}
		);
		Functions\when( 'update_post_meta' )->alias(
			function ( $id, $key, $value ) {
				$this->meta[ (int) $id ][ $key ] = array( $value );
				return true;
			}
		);
		Functions\when( 'wp_insert_post' )->alias(
			function ( $args ) {
				$this->inserted[]          = $args;
				$id                        = 100 + count( $this->inserted );
				$this->posts[ $id ]        = $this->post( $id, $args['post_type'], $args['post_title'] );
				return $id;
			}
		);
		Functions\when( 'wp_cache_get' )->justReturn( false );
		Functions\when( 'wp_cache_set' )->justReturn( true );
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'selected' )->alias( static fn( $a, $b, $echo = true ) => (string) $a === (string) $b ? ' selected' : '' );
		Functions\when( 'is_admin' )->justReturn( true );

		$wpdb         = Mockery::mock( 'wpdb' );
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'update' )->andReturnUsing(
			function ( $table, $data, $where ) {
				$this->updates[] = array( $table, $data, $where );
				return 1;
			}
		);
		$GLOBALS['wpdb'] = $wpdb;
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->wpdb_backup;
		$_GET            = array();
		Monkey\tearDown();
		parent::tearDown();
	}

	private function post( int $id, string $type, string $title ): \WP_Post {
		$post               = new \WP_Post();
		$post->ID           = $id;
		$post->post_type    = $type;
		$post->post_status  = 'publish';
		$post->post_title   = $title;
		$post->post_content = 'Body of ' . $title;
		return $post;
	}

	/**
	 * A booking with its own post-event settings.
	 *
	 * @param array<string, mixed> $override Fields to change.
	 */
	private function booking( array $override = array() ): object {
		return (object) array_merge(
			array(
				'id'                        => '9',
				'description'               => 'Music training',
				'post_event_custom'         => '1',
				'post_event_form_id'        => (string) self::FORM,
				'post_event_window_days'    => '5',
				'post_event_attendees_only' => '1',
				'post_event_auto_issue'     => '0',
			),
			$override
		);
	}

	public function test_personalising_copies_the_form_its_settings_and_a_page_and_switches_the_event(): void {
		$copy = AudienceEventForm::personalise( $this->booking() );

		$this->assertSame( 101, $copy );
		$this->assertSame( 'ffc_form', $this->inserted[0]['post_type'] );
		$this->assertSame( 'publish', $this->inserted[0]['post_status'] );
		$this->assertSame( 'Workshop certificate — Music training', $this->inserted[0]['post_title'] );
		$this->assertSame( 'Body of Workshop certificate', $this->inserted[0]['post_content'] );
		$this->assertSame( 3, $this->inserted[0]['post_author'] );

		$this->assertSame( array( array( 'title' => 'x' ) ), $this->meta[101]['_ffc_form_config'], 'settings copied, unserialized' );
		$this->assertSame( array( array( array( 'name' => 'cpf_rf' ) ) ), $this->meta[101]['_ffc_form_fields'] );
		$this->assertSame( array( '1' ), $this->meta[101]['_ffc_csv_public_enabled'] );
		foreach ( array( '_ffc_csv_public_hash', '_ffc_csv_public_count', '_ffc_short_url_paused', '_edit_lock', '_wp_old_slug' ) as $key ) {
			$this->assertArrayNotHasKey( $key, $this->meta[101], $key . ' belongs to the form it was made for' );
		}
		$this->assertSame( array( 9 ), $this->meta[101][ AudienceEventForm::META ], 'the copy names its event, not the source\'s' );

		$this->assertSame( 'page', $this->inserted[1]['post_type'] );
		$this->assertSame( '[ffc_form id="101"]', $this->inserted[1]['post_content'] );
		$this->assertSame( array( 9 ), $this->meta[102][ AudienceEventForm::META ] );

		$this->assertSame( 'wp_ffc_audience_bookings', $this->updates[0][0] );
		$this->assertSame(
			array(
				'post_event_custom'         => 1,
				'post_event_form_id'        => 101,
				'post_event_window_days'    => 5,
				'post_event_attendees_only' => 1,
				'post_event_auto_issue'     => 0,
			),
			array_intersect_key( $this->updates[0][1], array_flip( array( 'post_event_custom', 'post_event_form_id', 'post_event_window_days', 'post_event_attendees_only', 'post_event_auto_issue' ) ) ),
			'the event keeps its settings, with the copy'
		);
		$this->assertSame( array( 'id' => 9 ), $this->updates[0][2] );
	}

	public function test_an_event_with_its_copy_keeps_it_and_one_without_a_form_is_refused(): void {
		$this->meta[ self::FORM ][ AudienceEventForm::META ] = array( '9' );
		$this->assertSame( self::FORM, AudienceEventForm::own_copy( $this->booking() ) );
		$this->assertSame( self::FORM, AudienceEventForm::personalise( $this->booking() ) );
		$this->assertSame( array(), $this->inserted, 'no second copy' );

		$this->assertSame( 0, AudienceEventForm::own_copy( $this->booking( array( 'id' => '10' ) ) ), 'another event\'s copy is not this one\'s' );
		// A calendar whose form is that copy: the event follows the calendar, so it has no copy of its own.
		Functions\when( 'wp_cache_get' )->alias( static fn( $key ) => 'id_3' === $key ? (object) array( 'id' => '3', 'post_event_form_id' => (string) self::FORM ) : false );
		$this->assertSame( 0, AudienceEventForm::own_copy( $this->booking( array( 'post_event_custom' => '0', 'schedule_id' => '3' ) ) ), 'an event following its calendar uses no copy' );

		$error = AudienceEventForm::personalise( $this->booking( array( 'post_event_form_id' => '0' ) ) );
		$this->assertSame( 'no_form', $error->get_error_code() );
		$this->posts[ self::FORM ]->post_status = 'draft';
		$this->assertSame( 'no_form', AudienceEventForm::personalise( $this->booking( array( 'id' => '10' ) ) )->get_error_code(), 'an unpublished form is no form' );
	}

	public function test_a_copy_that_cannot_be_saved_is_reported(): void {
		Functions\when( 'wp_insert_post' )->justReturn( new \WP_Error( 'db', 'x' ) );
		$this->assertSame( 'not_saved', AudienceEventForm::personalise( $this->booking() )->get_error_code() );
		$this->assertSame( array(), $this->updates, 'the event is not switched' );
	}

	public function test_only_whoever_manages_forms_personalises(): void {
		$this->assertTrue( AudienceEventForm::can_personalise() );
		$this->caps = array( 'ffc_manage_audiences' );
		$this->assertFalse( AudienceEventForm::can_personalise() );
		$this->caps = array( 'manage_options' );
		$this->assertTrue( AudienceEventForm::can_personalise() );
	}

	public function test_the_forms_list_marks_and_filters_the_copies(): void {
		$this->meta[ self::FORM ][ AudienceEventForm::META ] = array( '9' );
		$this->assertSame( array( 'ffc_audience_event' => 'Audience event #9' ), AudienceEventForm::post_states( array(), $this->posts[ self::FORM ] ) );
		$this->meta[ self::FORM ][ AudienceEventForm::META ] = array();
		$this->assertSame( array( 'draft' => 'Draft' ), AudienceEventForm::post_states( array( 'draft' => 'Draft' ), $this->posts[ self::FORM ] ), 'a calendar form carries no mark' );
		$page                                               = $this->post( 7, 'page', 'P' );
		$this->meta[7][ AudienceEventForm::META ]           = array( '9' );
		$this->assertSame( array(), AudienceEventForm::post_states( array(), $page ), 'the list of pages is not marked' );

		Functions\when( 'sanitize_key' )->alias( static fn( $v ) => strtolower( (string) $v ) );
		Functions\when( 'wp_unslash' )->returnArg();
		$_GET = array( AudienceEventForm::FILTER => 'only' );
		ob_start();
		AudienceEventForm::render_filter( 'ffc_form' );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'name="ffc_audience_event"', $html );
		$this->assertStringContainsString( '<option value="only" selected>', $html );
		ob_start();
		AudienceEventForm::render_filter( 'page' );
		$this->assertSame( '', ob_get_clean() );

		$query = $this->query( 'ffc_form' );
		AudienceEventForm::apply_filter( $query );
		$this->assertSame( array( array( 'key' => AudienceEventForm::META, 'compare' => 'EXISTS' ) ), $query->vars['meta_query'] );

		$_GET  = array( AudienceEventForm::FILTER => 'none' );
		$query = $this->query( 'ffc_form' );
		AudienceEventForm::apply_filter( $query );
		$this->assertSame( 'NOT EXISTS', $query->vars['meta_query'][0]['compare'] );

		$_GET  = array( AudienceEventForm::FILTER => 'forged' );
		$query = $this->query( 'ffc_form' );
		AudienceEventForm::apply_filter( $query );
		$this->assertArrayNotHasKey( 'meta_query', $query->vars, 'an unknown value filters nothing' );

		$_GET = array( AudienceEventForm::FILTER => 'only' );
		foreach ( array( $this->query( 'page' ), $this->query( 'ffc_form', false ) ) as $query ) {
			AudienceEventForm::apply_filter( $query );
			$this->assertArrayNotHasKey( 'meta_query', $query->vars, 'another list, or a query that is not the list' );
		}
		Functions\when( 'is_admin' )->justReturn( false );
		$query = $this->query( 'ffc_form' );
		AudienceEventForm::apply_filter( $query );
		$this->assertArrayNotHasKey( 'meta_query', $query->vars, 'not on the public site' );
	}

	/**
	 * A main or secondary query of a post type.
	 */
	private function query( string $type, bool $main = true ): \WP_Query {
		return new class( $type, $main ) extends \WP_Query {
			/** @var array<string, mixed> */
			public $vars;
			public bool $main;
			public function __construct( string $type, bool $main ) {
				$this->vars = array( 'post_type' => $type );
				$this->main = $main;
			}
			public function get( $key ) {
				return $this->vars[ $key ] ?? '';
			}
			public function set( $key, $value ): void {
				$this->vars[ $key ] = $value;
			}
			public function is_main_query(): bool {
				return $this->main;
			}
		};
	}
}
