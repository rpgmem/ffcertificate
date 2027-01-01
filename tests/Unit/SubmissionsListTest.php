<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use FreeFormCertificate\Admin\SubmissionsList;
use FreeFormCertificate\Tests\Support\CallLog;

/**
 * The list runs over its real collaborators: DocumentFormatter masks the
 * address, Utils truncates, DateFormatter formats through a stubbed
 * `wp_date()`, Capabilities answers from `current_user_can()`, RequestInput
 * reads `$_GET`, and MagicLinkHelper builds the PDF link from the
 * verification page URL and the handler's token. Only the repository that
 * prepare_items() and get_views() query is a mock injected into the list.
 *
 * @covers \FreeFormCertificate\Admin\SubmissionsList
 * @preserveGlobalState disabled
 */
class SubmissionsListTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/** A valid magic token (32 hex characters). */
	private const TOKEN = '0123456789abcdef0123456789abcdef';

	/** The verification page URL MagicLinkHelper falls back to. */
	private const VALID_URL = 'https://example.com/valid/';

	/** @var mixed The `$wpdb` global an earlier test left, restored afterwards. */
	private $wpdb_backup;

	/** @var bool Whether `$wpdb` was set before this test. */
	private bool $had_wpdb = false;

	/** @var array<string, mixed> */
	private array $get_backup = array();

	/** @var array<string, mixed> */
	private array $request_backup = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		$this->had_wpdb       = array_key_exists( 'wpdb', $GLOBALS );
		$this->wpdb_backup    = $GLOBALS['wpdb'] ?? null;
		$this->get_backup     = $_GET ?? array();
		$this->request_backup = $_REQUEST ?? array();
		// Start from an empty request, whatever an earlier test left behind.
		$_GET     = array();
		$_REQUEST = array();

		class_exists( '\FreeFormCertificate\Admin\SubmissionsList' );

		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'esc_attr__' )->returnArg();
		Functions\when( 'esc_attr_e' )->alias( function ( $text ) { echo $text; } );
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'esc_html_e' )->alias( function ( $text ) { echo $text; } );
		Functions\when( 'absint' )->alias( function ( $v ) { return abs( (int) $v ); } );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'get_posts' )->justReturn( array() );
		Functions\when( 'admin_url' )->alias( fn( $p = '' ) => 'https://example.com/wp-admin/' . $p );
		Functions\when( 'home_url' )->alias( fn( $p = '' ) => 'https://example.com' . $p );
		Functions\when( 'add_query_arg' )->alias( fn( $args, $url = '' ) => ( is_string( $url ) ? $url : '/' ) . '?' . http_build_query( is_array( $args ) ? $args : array() ) );
		Functions\when( 'remove_query_arg' )->justReturn( '/' );
		Functions\when( 'wp_nonce_url' )->alias( fn( $url, $action = -1 ) => $url . '&_wpnonce=test' );
		Functions\when( 'wp_create_nonce' )->justReturn( 'test_nonce' );
		Functions\when( 'is_email' )->alias( static fn( $email ) => false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) );
		Functions\when( 'wp_timezone' )->alias( static fn() => new \DateTimeZone( 'UTC' ) );
		Functions\when( 'wp_date' )->alias( static fn( $format, $ts = null, $tz = null ) => gmdate( $format, (int) $ts ) );
		// The plugin settings carry the date and time formats DateFormatter
		// reads; every other option (the verification page id, the debug
		// toggles) is unset.
		Functions\when( 'get_option' )->alias(
			static function ( $key, $default = false ) {
				if ( 'ffc_settings' === $key ) {
					return array(
						'date_format' => 'Y-m-d',
						'time_format' => 'H:i',
					);
				}
				return $default;
			}
		);
		Functions\when( 'current_user_can' )->justReturn( false );

		// SubmissionsList extends WP_List_Table which needs $wpdb.
		global $wpdb;
		$wpdb         = Mockery::mock( 'wpdb' )->makePartial();
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( function () { return func_get_arg( 0 ); } )->byDefault();
		$wpdb->shouldReceive( 'get_results' )->andReturn( array() )->byDefault();
		$wpdb->shouldReceive( 'get_var' )->andReturn( '0' )->byDefault();
		$wpdb->shouldReceive( 'get_row' )->andReturn( null )->byDefault();
	}

	protected function tearDown(): void {
		$_GET     = $this->get_backup;
		$_REQUEST = $this->request_backup;
		if ( $this->had_wpdb ) {
			$GLOBALS['wpdb'] = $this->wpdb_backup;
		} else {
			unset( $GLOBALS['wpdb'] );
		}
		Monkey\tearDown();
		parent::tearDown();
	}

	// ------------------------------------------------------------------
	// Collaborator inputs + helpers
	// ------------------------------------------------------------------

	/**
	 * Drive the real static collaborators: the certificate capabilities the
	 * real Capabilities class reads through `current_user_can()` (the viewer
	 * is not a site administrator), and the PII tier.
	 */
	private function stubStaticCollaborators( bool $can_manage = true, bool $can_edit = true, string $pii_tier = 'unmasked' ): void {
		$this->driveTier( $pii_tier );

		Functions\when( 'current_user_can' )->alias(
			static function ( $cap ) use ( $can_manage, $can_edit ) {
				if ( 'ffc_manage_certificates' === $cap ) {
					return $can_manage;
				}
				if ( 'ffc_edit_certificates' === $cap ) {
					return $can_edit;
				}
				return false;
			}
		);
	}

	/**
	 * Put the current user (id 7) in one tier of the real PiiAccessPolicy for
	 * the certificates domain, through the WordPress functions it reads.
	 *
	 * @param string $tier unmasked (manage_options) | admin_role
	 *                     (ffc_certificates_admin) | reveal (the PII cap) | masked.
	 */
	private function driveTier( string $tier ): void {
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'get_user_by' )->justReturn(
			(object) array( 'roles' => 'admin_role' === $tier ? array( 'ffc_certificates_admin' ) : array( 'ffc_certificates_viewer' ) )
		);
		Functions\when( 'user_can' )->alias(
			static function ( $uid, $cap ) use ( $tier ) {
				if ( 'manage_options' === $cap ) {
					return 'unmasked' === $tier;
				}
				return 'ffc_view_certificates_pii' === $cap && 'reveal' === $tier;
			}
		);
	}

	private function makeList( $handler = null ): SubmissionsList {
		if ( null === $handler ) {
			$handler = Mockery::mock( 'FreeFormCertificate\Submissions\SubmissionHandler' );
		}
		return new SubmissionsList( $handler );
	}

	/** Replace the private repository property with a controllable mock. */
	private function injectRepository( SubmissionsList $list, $repo ): void {
		$ref = new \ReflectionProperty( $list, 'repository' );
		$ref->setAccessible( true );
		$ref->setValue( $list, $repo );
	}

	private function call_protected( SubmissionsList $list, string $method, array $args = array() ) {
		$ref = new \ReflectionMethod( $list, $method );
		$ref->setAccessible( true );
		return $ref->invokeArgs( $list, $args );
	}

	private function get_prop( SubmissionsList $list, string $prop ) {
		$ref = new \ReflectionProperty( $list, $prop );
		$ref->setAccessible( true );
		return $ref->getValue( $list );
	}

	private function set_prop( SubmissionsList $list, string $prop, $value ): void {
		$ref = new \ReflectionProperty( $list, $prop );
		$ref->setAccessible( true );
		$ref->setValue( $list, $value );
	}

	// ==================================================================
	// Constructor / columns / sortable
	// ==================================================================

	public function test_constructor_creates_instance(): void {
		$this->assertInstanceOf( SubmissionsList::class, $this->makeList() );
	}

	public function test_get_columns_returns_expected_keys(): void {
		$cols = $this->makeList()->get_columns();
		$this->assertSame(
			array( 'cb', 'id', 'form', 'email', 'data', 'status', 'submission_date', 'actions' ),
			array_keys( $cols )
		);
	}

	public function test_get_sortable_columns(): void {
		$list     = $this->makeList();
		$sortable = $this->call_protected( $list, 'get_sortable_columns' );
		$this->assertSame( array( 'id', 'form', 'submission_date' ), array_keys( $sortable ) );
		$this->assertSame( array( 'id', true ), $sortable['id'] );
	}

	// ==================================================================
	// column_cb / column_default basics
	// ==================================================================

	public function test_column_cb_emits_checkbox(): void {
		$list = $this->makeList();
		$html = $this->call_protected( $list, 'column_cb', array( array( 'id' => 9 ) ) );
		$this->assertStringContainsString( 'name="submission[]"', $html );
		$this->assertStringContainsString( 'value="9"', $html );
	}

	public function test_column_default_id(): void {
		$this->stubStaticCollaborators();
		$list = $this->makeList();
		$out  = $this->call_protected( $list, 'column_default', array( array( 'id' => 12 ), 'id' ) );
		$this->assertSame( '12', $out );
	}

	/**
	 * The email cell as rendered for one tier, for submission 42 owned by
	 * user 99 (not the viewer, so the owner clause stays out of it).
	 */
	private function emailCellFor( string $tier ): string {
		$this->stubStaticCollaborators( true, true, $tier );
		$list = $this->makeList();
		return $this->call_protected( $list, 'column_default', array( array( 'id' => 42, 'user_id' => 99, 'email' => 'a@b.com' ), 'email' ) );
	}

	private function assertMaskedWithReveal( string $out ): void {
		$this->assertStringNotContainsString( 'a@b.com', $out, 'The clear address must not reach the list HTML.' );
		$this->assertStringContainsString( '<span class="ffc-pii-value" data-field="email">a***@b.com</span>', $out );
		$this->assertStringContainsString( 'class="ffc-btn ffc-btn-neutral ffc-icon-eye ffc-reveal-pii"', $out );
		$this->assertStringContainsString( 'data-type="submission"', $out );
		$this->assertStringContainsString( 'data-field="email" data-submission-id="42" data-nonce="test_nonce"', $out );
	}

	public function test_column_default_email_unmasked_tier_is_masked_with_reveal_button(): void {
		$this->assertMaskedWithReveal( $this->emailCellFor( 'unmasked' ) );
	}

	public function test_column_email_certificates_admin_role_without_the_pii_cap_gets_no_reveal_button(): void {
		// The role alone unmasks nothing since #1863: its PII cap is what
		// reveals, and this user holds the role without it.
		$out = $this->emailCellFor( 'admin_role' );
		$this->assertStringContainsString( '<span class="ffc-pii-value" data-field="email">a***@b.com</span>', $out );
		$this->assertStringNotContainsString( 'ffc-reveal-pii', $out );
	}

	public function test_column_default_email_reveal_tier_is_masked_with_reveal_button(): void {
		$this->assertMaskedWithReveal( $this->emailCellFor( 'reveal' ) );
	}

	public function test_column_default_email_masked_tier_masks_without_button(): void {
		$out = $this->emailCellFor( 'masked' );
		$this->assertSame( '<span class="ffc-pii-value" data-field="email">a***@b.com</span>', $out );
		$this->assertStringNotContainsString( 'ffc-reveal-pii', $out );
	}

	public function test_column_default_email_owner_gets_reveal_button(): void {
		$this->stubStaticCollaborators( true, true, 'masked' );
		$list = $this->makeList();
		$out  = $this->call_protected( $list, 'column_default', array( array( 'id' => 42, 'user_id' => 7, 'email' => 'a@b.com' ), 'email' ) );
		$this->assertMaskedWithReveal( $out );
	}

	public function test_column_default_email_empty_returns_empty_without_button(): void {
		$this->stubStaticCollaborators();
		$list = $this->makeList();
		$out  = $this->call_protected( $list, 'column_default', array( array( 'id' => 42, 'email' => '' ), 'email' ) );
		$this->assertSame( '', $out );
	}

	public function test_reveal_nonce_is_created_once_per_render(): void {
		$this->stubStaticCollaborators();
		$nonces = CallLog::record( 'wp_create_nonce', 'test_nonce' );
		$list   = $this->makeList();

		$this->call_protected( $list, 'column_default', array( array( 'id' => 1, 'email' => 'a@b.com' ), 'email' ) );
		$this->call_protected( $list, 'column_default', array( array( 'id' => 2, 'email' => 'c@d.com' ), 'email' ) );

		$this->assertSame( 1, $nonces->count() );
	}

	public function test_column_default_unknown_returns_empty(): void {
		$this->stubStaticCollaborators();
		$list = $this->makeList();
		$out  = $this->call_protected( $list, 'column_default', array( array(), 'nope' ) );
		$this->assertSame( '', $out );
	}

	public function test_column_default_submission_date_uses_formatter(): void {
		$this->stubStaticCollaborators();
		$list = $this->makeList();
		$out  = $this->call_protected( $list, 'column_default', array( array( 'submission_date' => 123 ), 'submission_date' ) );
		// The configured formats (Y-m-d, H:i) applied to the stored instant.
		$this->assertSame( '1970-01-01 00:02', $out );
	}

	public function test_column_default_form_with_cached_title(): void {
		$this->stubStaticCollaborators();
		$list = $this->makeList();
		$this->set_prop( $list, 'form_titles_cache', array( 5 => 'My Form' ) );
		$out = $this->call_protected( $list, 'column_default', array( array( 'form_id' => 5 ), 'form' ) );
		$this->assertStringContainsString( 'My Form', $out );
	}

	public function test_column_default_form_deleted_when_no_title(): void {
		$this->stubStaticCollaborators();
		$list = $this->makeList();
		$out  = $this->call_protected( $list, 'column_default', array( array( 'form_id' => 99 ), 'form' ) );
		$this->assertSame( '(Deleted)', $out );
	}

	// ==================================================================
	// format_data_preview (via column_default 'data')
	// ==================================================================

	public function test_format_data_preview_null_returns_mandatory(): void {
		$this->stubStaticCollaborators();
		$list = $this->makeList();
		$out  = $this->call_protected( $list, 'column_default', array( array( 'data' => null ), 'data' ) );
		$this->assertStringContainsString( 'Only mandatory fields', $out );
	}

	public function test_format_data_preview_literal_null_string(): void {
		$this->stubStaticCollaborators();
		$list = $this->makeList();
		$out  = $this->call_protected( $list, 'column_default', array( array( 'data' => 'null' ), 'data' ) );
		$this->assertStringContainsString( 'Only mandatory fields', $out );
	}

	public function test_format_data_preview_skips_sensitive_and_limits_to_three(): void {
		$this->stubStaticCollaborators();
		$list = $this->makeList();
		$json = json_encode(
			array(
				'email' => 'skip@me.com', // skipped
				'cpf'   => '123',          // skipped
				'name'  => 'Carol',
				'city'  => 'SP',
				'role'  => 'Teacher',
				'extra' => 'overflow',     // beyond 3 → dropped
			)
		);
		$out = $this->call_protected( $list, 'column_default', array( array( 'data' => $json ), 'data' ) );
		$this->assertStringContainsString( 'ffc-data-preview', $out );
		$this->assertStringContainsString( 'Carol', $out );
		$this->assertStringNotContainsString( 'skip@me.com', $out );
		$this->assertStringNotContainsString( 'overflow', $out );
	}

	public function test_format_data_preview_array_value_imploded(): void {
		$this->stubStaticCollaborators();
		$list = $this->makeList();
		$json = json_encode( array( 'tags' => array( 'a', 'b' ) ) );
		$out  = $this->call_protected( $list, 'column_default', array( array( 'data' => $json ), 'data' ) );
		$this->assertStringContainsString( 'a, b', $out );
	}

	public function test_format_data_preview_only_skipped_fields_returns_mandatory(): void {
		$this->stubStaticCollaborators();
		$list = $this->makeList();
		$json = json_encode( array( 'email' => 'x@y.com', 'cpf' => '1' ) );
		$out  = $this->call_protected( $list, 'column_default', array( array( 'data' => $json ), 'data' ) );
		$this->assertStringContainsString( 'Only mandatory fields', $out );
	}

	public function test_format_data_preview_invalid_json_returns_mandatory(): void {
		$this->stubStaticCollaborators();
		Functions\when( 'wp_unslash' )->returnArg();
		$list = $this->makeList();
		$out  = $this->call_protected( $list, 'column_default', array( array( 'data' => 'not-json{' ), 'data' ) );
		$this->assertStringContainsString( 'Only mandatory fields', $out );
	}

	// ==================================================================
	// render_status_badge (via column_default 'status')
	// ==================================================================

	public function test_origin_badges_mark_terminal_and_audience_event_submissions(): void {
		$list = $this->makeList();
		$this->set_prop( $list, 'terminal_ids', array( 3 ) );

		$this->assertSame( '', $this->call_protected( $list, 'render_origin_badge', array( array( 'id' => 1, 'audience_booking_id' => null ) ) ) );
		$this->assertSame( ' <span class="ffc-badge ffc-badge-info">Terminal</span>', $this->call_protected( $list, 'render_origin_badge', array( array( 'id' => 3 ) ) ) );
		$this->assertSame( ' <span class="ffc-badge ffc-badge-info">Audience event</span>', $this->call_protected( $list, 'render_origin_badge', array( array( 'id' => 1, 'audience_booking_id' => '9' ) ) ), 'made for an audience event (#3362)' );
		$this->assertSame(
			' <span class="ffc-badge ffc-badge-info">Terminal</span> <span class="ffc-badge ffc-badge-info">Audience event</span>',
			$this->call_protected( $list, 'render_origin_badge', array( array( 'id' => 3, 'audience_booking_id' => '9' ) ) )
		);
	}

	public function test_status_badge_publish(): void {
		$this->stubStaticCollaborators();
		$list = $this->makeList();
		$out  = $this->call_protected( $list, 'column_default', array( array( 'status' => 'publish' ), 'status' ) );
		$this->assertStringContainsString( 'ffc-badge-success', $out );
		$this->assertStringContainsString( 'Published', $out );
	}

	public function test_status_badge_publish_with_quiz_score(): void {
		$this->stubStaticCollaborators();
		$list = $this->makeList();
		$json = json_encode( array( '_quiz_percent' => 85 ) );
		$out  = $this->call_protected( $list, 'column_default', array( array( 'status' => 'publish', 'data' => $json ), 'status' ) );
		$this->assertStringContainsString( '85%', $out );
	}

	public function test_status_badge_trash(): void {
		$this->stubStaticCollaborators();
		$list = $this->makeList();
		$out  = $this->call_protected( $list, 'column_default', array( array( 'status' => 'trash' ), 'status' ) );
		$this->assertStringContainsString( 'ffc-badge-muted', $out );
	}

	public function test_status_badge_quiz_in_progress(): void {
		$this->stubStaticCollaborators();
		$list = $this->makeList();
		$out  = $this->call_protected( $list, 'column_default', array( array( 'status' => 'quiz_in_progress' ), 'status' ) );
		$this->assertStringContainsString( 'ffc-badge-warning', $out );
	}

	public function test_status_badge_quiz_failed(): void {
		$this->stubStaticCollaborators();
		$list = $this->makeList();
		$out  = $this->call_protected( $list, 'column_default', array( array( 'status' => 'quiz_failed' ), 'status' ) );
		$this->assertStringContainsString( 'ffc-badge-danger', $out );
	}

	public function test_status_badge_unknown_default(): void {
		$this->stubStaticCollaborators();
		$list = $this->makeList();
		$out  = $this->call_protected( $list, 'column_default', array( array( 'status' => 'weird' ), 'status' ) );
		$this->assertStringContainsString( 'ffc-badge', $out );
		$this->assertStringContainsString( 'weird', $out );
	}

	// ==================================================================
	// render_actions / render_pdf_button (via column_default 'actions')
	// ==================================================================

	public function test_actions_manage_publish_shows_edit_pdf_trash(): void {
		$this->stubStaticCollaborators( true, true );
		$list = $this->makeList();
		$item = array( 'id' => 3, 'status' => 'publish', 'magic_token' => self::TOKEN );
		$out  = $this->call_protected( $list, 'column_default', array( $item, 'actions' ) );
		$this->assertStringContainsString( 'Edit', $out );
		$this->assertStringContainsString( 'PDF', $out );
		$this->assertStringContainsString( 'Trash', $out );
		$this->assertStringNotContainsString( 'Restore', $out );
		// One flex container holds the buttons, so they keep one line and an
		// even gap where the column fits them.
		$this->assertMatchesRegularExpression( '#^<div class="ffc-row-buttons">.*</div>$#s', $out );
	}

	public function test_actions_manage_trash_shows_restore_delete(): void {
		$this->stubStaticCollaborators( true, true );
		$list = $this->makeList();
		$item = array( 'id' => 4, 'status' => 'trash', 'magic_token' => self::TOKEN );
		$out  = $this->call_protected( $list, 'column_default', array( $item, 'actions' ) );
		$this->assertStringContainsString( 'Restore', $out );
		$this->assertStringContainsString( 'Delete', $out );
		$this->assertStringNotContainsString( '>Trash<', $out );
	}

	public function test_actions_view_only_no_edit_no_write(): void {
		// Neither manage nor edit → only PDF button.
		$this->stubStaticCollaborators( false, false );
		$list = $this->makeList();
		$item = array( 'id' => 5, 'status' => 'publish', 'magic_token' => self::TOKEN );
		$out  = $this->call_protected( $list, 'column_default', array( $item, 'actions' ) );
		$this->assertStringContainsString( 'PDF', $out );
		$this->assertStringNotContainsString( 'Edit', $out );
		$this->assertStringNotContainsString( 'Trash', $out );
		$this->assertStringNotContainsString( 'Restore', $out );
	}

	public function test_actions_edit_only_shows_edit_pdf_no_write(): void {
		// edit but not manage → Edit + PDF, no trash/restore.
		$this->stubStaticCollaborators( false, true );
		$list = $this->makeList();
		$item = array( 'id' => 6, 'status' => 'publish', 'magic_token' => self::TOKEN );
		$out  = $this->call_protected( $list, 'column_default', array( $item, 'actions' ) );
		$this->assertStringContainsString( 'Edit', $out );
		$this->assertStringContainsString( 'PDF', $out );
		$this->assertStringNotContainsString( 'Trash', $out );
	}

	/**
	 * #2241 — the certificate prints the holder's data and its magic link
	 * opens it, so the button opens it through the audited route and never
	 * carries the link in the page.
	 *
	 * @dataProvider provider_revealing_tiers
	 */
	public function test_pdf_button_opens_the_audited_route_for_a_revealing_tier( string $tier ): void {
		$this->stubStaticCollaborators( false, false, $tier );
		$list = $this->makeList();
		$item = array( 'id' => 5, 'status' => 'publish', 'magic_token' => self::TOKEN );
		$out  = $this->call_protected( $list, 'render_pdf_button', array( $item ) );
		$this->assertStringContainsString( 'href="https://example.com/wp-admin/admin-post.php?action=ffc_open_certificate&submission_id=5&_wpnonce=test"', $out );
		$this->assertStringNotContainsString( '#token=', $out );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function provider_revealing_tiers(): array {
		return array(
			'site administrator' => array( 'unmasked' ),
			'PII capability'     => array( 'reveal' ),
		);
	}

	public function test_pdf_button_is_absent_for_a_tier_that_cannot_reveal(): void {
		$this->stubStaticCollaborators( true, true, 'masked' );
		$list = $this->makeList();
		$item = array( 'id' => 5, 'status' => 'publish', 'magic_token' => self::TOKEN );

		$this->assertSame( '', $this->call_protected( $list, 'render_pdf_button', array( $item ) ) );
		$actions = $this->call_protected( $list, 'column_default', array( $item, 'actions' ) );
		$this->assertStringNotContainsString( 'PDF', $actions );
		$this->assertStringNotContainsString( '#token=', $actions );
		$this->assertStringContainsString( 'Edit', $actions, 'The other actions stay.' );
	}

	public function test_pdf_button_opens_the_owners_own_certificate(): void {
		$this->stubStaticCollaborators( false, false, 'masked' );
		$list = $this->makeList();
		$item = array( 'id' => 5, 'status' => 'publish', 'user_id' => 7, 'magic_token' => self::TOKEN );
		$this->assertStringContainsString( 'action=ffc_open_certificate', $this->call_protected( $list, 'render_pdf_button', array( $item ) ) );
	}

	/**
	 * #2241 — the preview masks a personal value by its key; a non-personal
	 * one reads as typed.
	 */
	public function test_format_data_preview_masks_personal_keys(): void {
		$this->stubStaticCollaborators();
		$list = $this->makeList();
		$json = json_encode(
			array(
				'telefone'        => '11987654321',
				'data_nascimento' => '1990-05-20',
				'curso'           => 'Matemática',
			)
		);
		$out = $this->call_protected( $list, 'column_default', array( array( 'data' => $json ), 'data' ) );
		$this->assertStringNotContainsString( '11987654321', $out );
		$this->assertStringNotContainsString( '1990-05-20', $out );
		$this->assertStringContainsString( 'Matemática', $out );
	}

	// ==================================================================
	// get_bulk_actions (capability gate + status branches)
	// ==================================================================

	public function test_bulk_actions_empty_without_manage(): void {
		$this->stubStaticCollaborators( false, false );
		$list = $this->makeList();
		$this->assertSame( array(), $this->call_protected( $list, 'get_bulk_actions' ) );
	}

	public function test_bulk_actions_publish_default(): void {
		$this->stubStaticCollaborators( true, true );
		$list = $this->makeList();
		$actions = $this->call_protected( $list, 'get_bulk_actions' );
		$this->assertArrayHasKey( 'bulk_trash', $actions );
		$this->assertArrayNotHasKey( 'bulk_restore', $actions );
	}

	public function test_bulk_actions_trash_status(): void {
		$this->stubStaticCollaborators( true, true );
		$_GET['status'] = 'trash';
		$list = $this->makeList();
		$actions = $this->call_protected( $list, 'get_bulk_actions' );
		$this->assertArrayHasKey( 'bulk_restore', $actions );
		$this->assertArrayHasKey( 'bulk_delete', $actions );
	}

	public function test_bulk_actions_move_to_form_when_single_form_filter_string(): void {
		$this->stubStaticCollaborators( true, true );
		$_GET['filter_form_id'] = '15';
		$list = $this->makeList();
		$actions = $this->call_protected( $list, 'get_bulk_actions' );
		$this->assertArrayHasKey( 'move_to_form', $actions );
	}

	public function test_bulk_actions_move_to_form_when_single_form_filter_array(): void {
		$this->stubStaticCollaborators( true, true );
		$_GET['filter_form_id'] = array( '22' );
		$list = $this->makeList();
		$actions = $this->call_protected( $list, 'get_bulk_actions' );
		$this->assertArrayHasKey( 'move_to_form', $actions );
	}

	public function test_bulk_actions_no_move_when_multiple_forms(): void {
		$this->stubStaticCollaborators( true, true );
		$_GET['filter_form_id'] = array( '1', '2' );
		$list = $this->makeList();
		$actions = $this->call_protected( $list, 'get_bulk_actions' );
		$this->assertArrayNotHasKey( 'move_to_form', $actions );
	}

	// ==================================================================
	// process_bulk_action (intentionally empty)
	// ==================================================================

	public function test_process_bulk_action_is_noop(): void {
		$list = $this->makeList();
		$this->assertNull( $list->process_bulk_action() );
	}

	// ==================================================================
	// prepare_items
	// ==================================================================

	public function test_prepare_items_populates_items_and_pagination(): void {
		$this->stubStaticCollaborators( true, true );

		$handler = Mockery::mock( 'FreeFormCertificate\Submissions\SubmissionHandler' );
		$handler->shouldReceive( 'decrypt_submission_data' )
			->andReturnUsing( fn( $item ) => $item );

		$list = $this->makeList( $handler );

		$repo = Mockery::mock( 'FreeFormCertificate\Repositories\SubmissionRepository' );
		$repo->shouldReceive( 'findPaginated' )->once()->andReturn(
			array(
				'items' => array(
					array( 'id' => 1, 'form_id' => 10, 'email' => 'a@b.com' ),
					array( 'id' => 2, 'form_id' => 0, 'email' => 'c@d.com' ),
				),
				'total' => 2,
				'pages' => 1,
			)
		);
		$this->injectRepository( $list, $repo );

		$list->prepare_items();

		$items = $this->get_prop( $list, 'items' );
		$this->assertCount( 2, $items );
		$this->assertSame( 1, $items[0]['id'] );
	}

	public function test_prepare_items_empty_result(): void {
		$this->stubStaticCollaborators( true, true );

		$handler = Mockery::mock( 'FreeFormCertificate\Submissions\SubmissionHandler' );
		$list    = $this->makeList( $handler );

		$repo = Mockery::mock( 'FreeFormCertificate\Repositories\SubmissionRepository' );
		$repo->shouldReceive( 'findPaginated' )->once()->andReturn(
			array( 'items' => array(), 'total' => 0, 'pages' => 0 )
		);
		$this->injectRepository( $list, $repo );

		$list->prepare_items();

		$this->assertSame( array(), $this->get_prop( $list, 'items' ) );
	}

	public function test_prepare_items_with_filters_from_request(): void {
		$this->stubStaticCollaborators( true, true );
		$_GET['status']         = 'trash';
		$_GET['orderby']        = 'form_id';
		$_GET['order']          = 'asc';
		$_GET['filter_form_id'] = array( '3', '4' );
		$_REQUEST['s']          = 'search-term';

		$handler = Mockery::mock( 'FreeFormCertificate\Submissions\SubmissionHandler' );
		$handler->shouldReceive( 'decrypt_submission_data' )->andReturnUsing( fn( $i ) => $i );
		$list = $this->makeList( $handler );

		$repo = Mockery::mock( 'FreeFormCertificate\Repositories\SubmissionRepository' );
		$repo->shouldReceive( 'findPaginated' )
			->once()
			->with(
				Mockery::on(
					function ( $args ) {
						return 'trash' === $args['status']
							&& 'search-term' === $args['search']
							&& 'form_id' === $args['orderby']
							&& 'ASC' === $args['order']
							&& array( 3, 4 ) === $args['form_ids'];
					}
				)
			)
			->andReturn( array( 'items' => array(), 'total' => 0, 'pages' => 0 ) );
		$this->injectRepository( $list, $repo );

		$list->prepare_items();
		$this->assertTrue( true );
	}

	public function test_prepare_items_single_form_filter_string(): void {
		$this->stubStaticCollaborators( true, true );
		$_GET['filter_form_id'] = '7';

		$handler = Mockery::mock( 'FreeFormCertificate\Submissions\SubmissionHandler' );
		$handler->shouldReceive( 'decrypt_submission_data' )->andReturnUsing( fn( $i ) => $i );
		$list = $this->makeList( $handler );

		$repo = Mockery::mock( 'FreeFormCertificate\Repositories\SubmissionRepository' );
		$repo->shouldReceive( 'findPaginated' )
			->once()
			->with(
				Mockery::on( fn( $args ) => array( 7 ) === $args['form_ids'] )
			)
			->andReturn( array( 'items' => array(), 'total' => 0, 'pages' => 0 ) );
		$this->injectRepository( $list, $repo );

		$list->prepare_items();
		$this->assertTrue( true );
	}

	// ==================================================================
	// preload_form_titles
	// ==================================================================

	public function test_preload_form_titles_empty_items_returns_early(): void {
		$list = $this->makeList();
		$this->set_prop( $list, 'items', array() );
		$this->call_protected( $list, 'preload_form_titles' );
		$this->assertSame( array(), $this->get_prop( $list, 'form_titles_cache' ) );
	}

	public function test_preload_form_titles_no_form_ids_returns_early(): void {
		$list = $this->makeList();
		$this->set_prop( $list, 'items', array( array( 'form_id' => 0 ) ) );
		$this->call_protected( $list, 'preload_form_titles' );
		$this->assertSame( array(), $this->get_prop( $list, 'form_titles_cache' ) );
	}

	public function test_preload_form_titles_caches_post_titles(): void {
		$post1 = (object) array( 'ID' => 10, 'post_title' => 'Form Ten' );
		$post2 = (object) array( 'ID' => 11, 'post_title' => 'Form Eleven' );
		Functions\when( 'get_posts' )->justReturn( array( $post1, $post2 ) );

		$list = $this->makeList();
		$this->set_prop( $list, 'items', array(
			array( 'form_id' => 10 ),
			array( 'form_id' => 11 ),
			array( 'form_id' => 10 ),
		) );
		$this->call_protected( $list, 'preload_form_titles' );

		$cache = $this->get_prop( $list, 'form_titles_cache' );
		$this->assertSame( 'Form Ten', $cache[10] );
		$this->assertSame( 'Form Eleven', $cache[11] );
	}

	// ==================================================================
	// get_views
	// ==================================================================

	public function test_get_views_renders_all_tabs_with_counts(): void {
		$list = $this->makeList();

		$repo = Mockery::mock( 'FreeFormCertificate\Repositories\SubmissionRepository' );
		$repo->shouldReceive( 'countByStatus' )->once()->andReturn(
			array(
				'publish'          => 5,
				'trash'            => 2,
				'quiz_in_progress' => 1,
				'quiz_failed'      => 3,
			)
		);
		$this->injectRepository( $list, $repo );

		$views = $this->call_protected( $list, 'get_views' );
		$this->assertArrayHasKey( 'all', $views );
		$this->assertArrayHasKey( 'trash', $views );
		$this->assertStringContainsString( '(5)', $views['all'] );
		$this->assertStringContainsString( 'current', $views['all'] ); // default status=publish
	}

	public function test_get_views_marks_trash_current(): void {
		$_GET['status'] = 'trash';
		$list = $this->makeList();

		$repo = Mockery::mock( 'FreeFormCertificate\Repositories\SubmissionRepository' );
		$repo->shouldReceive( 'countByStatus' )->andReturn(
			array( 'publish' => 0, 'trash' => 0, 'quiz_in_progress' => 0, 'quiz_failed' => 0 )
		);
		$this->injectRepository( $list, $repo );

		$views = $this->call_protected( $list, 'get_views' );
		$this->assertStringContainsString( 'current', $views['trash'] );
	}

	// ==================================================================
	// no_items
	// ==================================================================

	public function test_no_items_prints_the_empty_state(): void {
		$list = $this->makeList();
		ob_start();
		$list->no_items();
		$out = (string) ob_get_clean();
		$this->assertStringContainsString( '<div class="ffc-empty-state">', $out );
		$this->assertStringContainsString( 'No submissions yet', $out );
	}

	/**
	 * Run prepare_items() against an empty result, so the list records the
	 * view and filters the empty state reads.
	 */
	private function emptyListFromRequest(): SubmissionsList {
		$this->stubStaticCollaborators( true, true );
		$handler = Mockery::mock( 'FreeFormCertificate\Submissions\SubmissionHandler' );
		$list    = $this->makeList( $handler );
		$repo    = Mockery::mock( 'FreeFormCertificate\Repositories\SubmissionRepository' );
		$repo->shouldReceive( 'findPaginated' )->once()->andReturn( array( 'items' => array(), 'total' => 0, 'pages' => 0 ) );
		$this->injectRepository( $list, $repo );
		$list->prepare_items();
		return $list;
	}

	public function test_empty_state_names_each_view_without_offering_to_clear(): void {
		$cases = array(
			'publish'          => array( 'ffc-icon-inbox', 'No submissions yet' ),
			'trash'            => array( 'ffc-icon-delete', 'Trash is empty' ),
			'quiz_in_progress' => array( 'ffc-icon-sync', 'No quiz retries' ),
			'quiz_failed'      => array( 'ffc-icon-error', 'No failed quiz attempts' ),
		);
		foreach ( $cases as $status => $expected ) {
			$list = $this->makeList();
			$this->set_prop( $list, 'query_state', array( 'status' => $status, 'search' => '', 'form_ids' => array() ) );
			$html = $list->get_empty_state();
			$this->assertStringContainsString( $expected[0], $html, $status );
			$this->assertStringContainsString( $expected[1], $html, $status );
			$this->assertStringNotContainsString( 'Clear Filter', $html, $status . ': an empty view is not a filter to clear' );
		}
	}

	public function test_empty_state_falls_back_to_published_for_an_unknown_view(): void {
		$list = $this->makeList();
		$this->set_prop( $list, 'query_state', array( 'status' => 'bogus', 'search' => '', 'form_ids' => array() ) );
		$this->assertStringContainsString( 'No submissions yet', $list->get_empty_state() );
	}

	public function test_empty_state_after_a_search_names_the_view_and_clears_the_filter(): void {
		$_GET['status'] = 'trash';
		$_REQUEST['s']  = 'maria';
		$cleared        = null;
		Functions\when( 'remove_query_arg' )->alias(
			static function ( $keys ) use ( &$cleared ) {
				$cleared = $keys;
				return '/cleared';
			}
		);

		$html = $this->emptyListFromRequest()->get_empty_state();

		$this->assertStringContainsString( 'ffc-icon-filter', $html );
		$this->assertStringContainsString( 'No submissions match', $html );
		$this->assertStringContainsString( 'Nothing in "Trash" matches', $html );
		$this->assertStringContainsString( '<a href="/cleared" class="ffc-btn ffc-btn-neutral ffc-icon-eraser">Clear Filter</a>', $html );
		$this->assertSame( array( 's', 'filter_form_id', 'paged' ), $cleared, 'the view is kept; only the search, the form filter and the page go' );
	}

	public function test_empty_state_after_a_form_filter_offers_to_clear_it(): void {
		$_GET['filter_form_id'] = '7';

		$html = $this->emptyListFromRequest()->get_empty_state();

		$this->assertStringContainsString( 'No submissions match', $html );
		$this->assertStringContainsString( 'Nothing in "Published" matches', $html );
		$this->assertStringContainsString( 'Clear Filter', $html );
	}

	// ==================================================================
	// extra_tablenav
	// ==================================================================

	public function test_extra_tablenav_bottom_returns_early(): void {
		$list = $this->makeList();
		ob_start();
		$this->call_protected( $list, 'extra_tablenav', array( 'bottom' ) );
		$this->assertSame( '', ob_get_clean() );
	}

	public function test_extra_tablenav_top_holds_the_page_reveal_only(): void {
		// The filters left the bulk bar for their own card (#2486); without
		// the reveal capability the bar has nothing extra to draw.
		Functions\when( 'get_posts' )->justReturn( array( (object) array( 'ID' => 10, 'post_title' => 'Form Ten' ) ) );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		$list = $this->makeList();
		ob_start();
		$this->call_protected( $list, 'extra_tablenav', array( 'top' ) );
		$this->assertSame( '', ob_get_clean() );
	}

	public function test_filters_without_forms_keep_the_search(): void {
		Functions\when( 'get_posts' )->justReturn( array() );
		$list = $this->makeList();
		ob_start();
		$list->render_filters();
		$out = (string) ob_get_clean();

		$this->assertStringStartsWith( '<div class="ffc-list-filters">', trim( $out ) );
		$this->assertStringNotContainsString( 'ffc-filter-overlay', $out );
		$this->assertStringContainsString( '<label class="ffc-list-filters__label" for="ffc-submissions-search">Search</label>', $out );
		$this->assertStringContainsString( 'name="s"', $out );
		$this->assertStringNotContainsString( 'Clear', $out, 'nothing to clear' );
	}

	public function test_filters_render_the_form_picker_with_its_label(): void {
		$form1 = (object) array( 'ID' => 10, 'post_title' => 'Form Ten' );
		$form2 = (object) array( 'ID' => 11, 'post_title' => 'Form Eleven' );
		Functions\when( 'get_posts' )->justReturn( array( $form1, $form2 ) );

		$list = $this->makeList();
		ob_start();
		$list->render_filters();
		$out = (string) ob_get_clean();

		$this->assertStringContainsString( 'id="ffc-filter-forms-label">Forms</span>', $out );
		$this->assertMatchesRegularExpression( '#<button[^>]*id="ffc-open-filter-overlay"[^>]*>All forms</button>#', $out );
		$this->assertStringContainsString( 'ffc-filter-overlay', $out );
		$this->assertStringContainsString( 'name="filter_form_id[]"', $out );
		$this->assertStringContainsString( 'Form Ten', $out );
		$this->assertMatchesRegularExpression( '#<div class="ffc-list-filters__actions">\s*<button type="submit"[^>]*>Filter</button>#', $out );
	}

	// The Origin filter (#2968): Any by default, Terminal kept when chosen,
	// and a chosen origin offers Clear.
	public function test_filters_offer_the_terminal_origin(): void {
		Functions\when( 'get_posts' )->justReturn( array() );
		Functions\when( 'remove_query_arg' )->justReturn( 'admin.php?page=ffc-submissions' );

		ob_start();
		$this->makeList()->render_filters();
		$out = (string) ob_get_clean();
		$this->assertStringContainsString( '<select id="ffc-submissions-origin" name="filter_origin">', $out );
		$this->assertDoesNotMatchRegularExpression( '#value="terminal" selected#', $out );
		$this->assertStringNotContainsString( '>Clear<', $out );

		$_GET['filter_origin'] = 'terminal';
		ob_start();
		$this->makeList()->render_filters();
		$out = (string) ob_get_clean();
		$this->assertMatchesRegularExpression( '#value="terminal" selected#', $out );
		$this->assertStringContainsString( '>Clear<', $out );
	}

	public function test_filters_with_a_picked_form_show_the_count_clear_and_checked(): void {
		Functions\when( '_n' )->alias( static fn( $one, $many, $n ) => 1 === $n ? $one : $many );
		$form1 = (object) array( 'ID' => 10, 'post_title' => 'Form Ten' );
		Functions\when( 'get_posts' )->justReturn( array( $form1 ) );
		Functions\when( 'remove_query_arg' )->justReturn( 'admin.php?page=ffc-submissions' );
		$_GET['filter_form_id'] = array( '10' );

		$list = $this->makeList();
		ob_start();
		$list->render_filters();
		$out = (string) ob_get_clean();

		$this->assertStringContainsString( '>1 form</button>', $out );
		$this->assertStringContainsString( 'checked', $out );
		$this->assertStringContainsString( '>Clear</a>', $out );
	}

	public function test_filters_read_a_scalar_form_id_and_keep_the_view_and_sort(): void {
		Functions\when( '_n' )->alias( static fn( $one, $many, $n ) => 1 === $n ? $one : $many );
		$form1 = (object) array( 'ID' => 10, 'post_title' => 'Form Ten' );
		Functions\when( 'get_posts' )->justReturn( array( $form1 ) );
		Functions\when( 'remove_query_arg' )->justReturn( 'admin.php?page=ffc-submissions' );
		$_GET['filter_form_id'] = '10';
		$_GET['status']         = 'trash';
		$_GET['orderby']        = 'id';
		$_GET['order']          = 'asc';

		$list = $this->makeList();
		ob_start();
		$list->render_filters();
		$out = (string) ob_get_clean();

		$this->assertStringContainsString( '>1 form</button>', $out );
		// Filtering from a view keeps the view and the sort.
		$this->assertStringContainsString( '<input type="hidden" name="status" value="trash">', $out );
		$this->assertStringContainsString( '<input type="hidden" name="orderby" value="id">', $out );
		$this->assertStringContainsString( '<input type="hidden" name="order" value="asc">', $out );
		unset( $_GET['status'], $_GET['orderby'], $_GET['order'] );
	}
}
