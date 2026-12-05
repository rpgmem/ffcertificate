<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use FreeFormCertificate\Tests\Support\FakeCredentials;
use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use FreeFormCertificate\DateMessages\Digest;
use FreeFormCertificate\DateMessages\Rule;
use FreeFormCertificate\DateMessages\Runner;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * Sending a rule's messages in batches (#1538).
 *
 * The runner's collaborators run for real: DeliveryLog, RuleReader,
 * RecipientResolver with the birthday source, OptOut and the audience
 * membership, MessageBuilder, Digest, and SchedulingMailer through
 * EmailService down to a stubbed `wp_mail()`. Storage is a `$wpdb` double
 * that answers each statement by its SQL text from the rows a test sets,
 * records every write, and fails the test on any statement it does not know.
 *
 * @covers \FreeFormCertificate\DateMessages\Runner
 */
class DateMessagesRunnerTest extends TestCase {

	use MockeryPHPUnitIntegration;

	/** @var array<string, mixed>|null The stored run 7; null for none. */
	private ?array $run = null;

	/** @var array<int, array<string, mixed>> Stored rules by id. */
	private array $rules = array();

	/** @var list<array<string, mixed>> What the active-rules query answers. */
	private array $active = array();

	/** @var list<array<string, mixed>> Birthday candidates the source query answers. */
	private array $candidates = array();

	/** @var array<int, string> Stored profile preferences JSON by user id. */
	private array $preferences = array();

	/** @var list<int> Users the delivery log already holds for the occurrence. */
	private array $delivered = array();

	/** @var list<int> The delivered ids that run 7 itself sent, a replay's own (#2692). */
	private array $delivered_here = array();

	/** @var list<string> Members of the rule's audience, as `$wpdb` returns them. */
	private array $members = array();

	/** @var int What the claim's INSERT IGNORE reports. */
	private int $claim_result = 1;

	/** @var bool What `wp_mail()` reports. */
	private bool $mail_result = true;

	/** @var string 'throw' makes `wp_mail()` throw (#2336). */
	private string $mail_mode = '';

	/** @var bool Whether the run INSERT succeeds. */
	private bool $insert_ok = true;

	/** @var array<string, mixed> The stored `ffc_settings` option. */
	private array $settings = array();

	/** @var array<string, int> Counter bumps: counter => total. */
	private array $bumps = array();

	/** @var list<array<int, mixed>> Bound arguments of every claim. */
	private array $claims = array();

	/** @var list<int> Run ids closed. */
	private array $finished = array();

	/** @var list<array<string, mixed>> WHERE of every released claim. */
	private array $released = array();

	/** @var list<array<string, mixed>> Data of every run INSERT. */
	private array $inserts = array();

	/** @var list<array<int, mixed>> Continuations scheduled: list of args. */
	private array $scheduled = array();

	/** @var list<array<int, mixed>> Retries of a batch scheduled: list of args (#2336). */
	private array $retries = array();

	/** @var list<array<int, mixed>> Daily starts queued: rule id and target (#2336). */
	private array $starts = array();

	/** @var list<array<int, mixed>> Retries removed once their batch completed. */
	private array $unscheduled = array();

	/** @var list<array<int, mixed>> Counted-once notes: run, rule, user, occurrence, channel (#2336). */
	private array $notes = array();

	/** @var array<string, true> Notes already in the log, by channel and user. */
	private array $noted = array();

	/** @var list<string> Order in which the observable steps happened. */
	private array $events = array();

	/** @var int How many times the birthday source read its candidates. */
	private int $source_reads = 0;

	/** @var list<array{0: string, 1: string, 2: string, 3: array<int, string>}> Messages handed to `wp_mail()`. */
	private array $mailed = array();

	/** @var mixed The `$wpdb` global an earlier test left, restored afterwards. */
	private $wpdb_backup;

	/** @var bool Whether `$wpdb` was set before this test. */
	private bool $had_wpdb = false;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		// A single site: every account is a member (#2692 restricts a network).
		Functions\when( 'is_multisite' )->justReturn( false );

		$this->run          = array(
			'id'        => '7',
			'rule_id'   => '3',
			'target_to' => '2026-10-10',
		);
		$this->rules        = array();
		$this->active       = array();
		$this->candidates   = array();
		$this->preferences  = array();
		$this->delivered    = array();
		$this->delivered_here = array();
		$this->members      = array();
		$this->claim_result = 1;
		$this->mail_result  = true;
		$this->mail_mode    = '';
		$this->insert_ok    = true;
		$this->settings     = array();
		$this->bumps        = array();
		$this->claims       = array();
		$this->finished     = array();
		$this->released     = array();
		$this->inserts      = array();
		$this->scheduled    = array();
		$this->retries      = array();
		$this->starts       = array();
		$this->unscheduled  = array();
		$this->notes        = array();
		$this->noted        = array();
		$this->events       = array();
		$this->source_reads = 0;
		$this->mailed       = array();

		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( 'sanitize_hex_color' )->returnArg();
		Functions\when( 'sanitize_key' )->alias( static fn( $v ) => strtolower( (string) $v ) );
		Functions\when( 'sanitize_sql_orderby' )->returnArg();
		Functions\when( 'wp_strip_all_tags' )->alias( static fn( $v ) => strip_tags( (string) $v ) );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $v ) => trim( (string) $v ) );
		Functions\when( 'wp_parse_args' )->alias( static fn( $args, $defaults ) => array_merge( $defaults, $args ) );
		Functions\when( 'is_email' )->alias( static fn( $v ) => false !== filter_var( (string) $v, FILTER_VALIDATE_EMAIL ) );
		Functions\when( 'wp_timezone' )->alias( static fn() => new \DateTimeZone( 'America/Sao_Paulo' ) );
		Functions\when( 'wp_date' )->alias(
			static fn( $format, $ts = null, $tz = null ) => ( new \DateTimeImmutable( '@' . (int) $ts ) )->setTimezone( $tz ?? new \DateTimeZone( 'UTC' ) )->format( $format )
		);
		Functions\when( 'get_option' )->alias(
			fn( $key, $default = false ) => 'ffc_settings' === $key ? $this->settings : $default
		);
		Functions\when( 'get_bloginfo' )->justReturn( 'SME' );
		Functions\when( 'home_url' )->alias( static fn( $p = '' ) => 'https://example.org' . $p );
		Functions\when( 'admin_url' )->alias( static fn( $p = '' ) => 'https://example.org/wp-admin/' . $p );
		Functions\when( 'add_query_arg' )->alias( static fn( $args, $url ) => $url . '?' . http_build_query( $args ) );
		Functions\when( 'wp_salt' )->justReturn( FakeCredentials::WP_SALT );
		Functions\when( 'get_user_meta' )->justReturn( '' );
		Functions\when( 'get_userdata' )->alias(
			static fn( $id ) => (object) array(
				'ID'              => (int) $id,
				'display_name'    => 'User ' . (int) $id,
				'first_name'      => '',
				'last_name'       => '',
				'user_registered' => '2020-01-01 00:00:00',
			)
		);
		Functions\when( 'wp_mail' )->alias(
			function ( $to, $subject, $body, $headers = array() ) {
				$this->mailed[] = array( $to, $subject, $body, $headers );
				$this->events[] = 'mail';
				if ( 'throw' === $this->mail_mode ) {
					throw new \RuntimeException( 'mailer failed' );
				}
				return $this->mail_result;
			}
		);
		Functions\when( 'wp_schedule_single_event' )->alias(
			function ( $ts, $hook, $args ) {
				$this->events[] = 'schedule:' . $hook;
				if ( Runner::BATCH_HOOK === $hook && 4 === count( $args ) ) {
					// A retry of the batch itself, queued before it sends (#2336).
					$this->retries[] = $args;
				} elseif ( Runner::BATCH_HOOK === $hook ) {
					$this->scheduled[] = $args;
				} elseif ( Runner::START_HOOK === $hook ) {
					$this->starts[] = $args;
				}
				return true;
			}
		);
		Functions\when( 'wp_next_scheduled' )->alias(
			fn( $hook, $args = array() ) => Runner::BATCH_HOOK === $hook && in_array( $args, $this->retries, true ) ? 1234 : false
		);
		Functions\when( 'wp_unschedule_event' )->alias(
			function ( $ts, $hook, $args ) {
				$this->unscheduled[] = $args;
				return true;
			}
		);
		Functions\when( 'cache_users' )->justReturn( null );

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

	/**
	 * The `$wpdb` double: statements are answered from the test's rows by
	 * their SQL text and bound arguments, and writes are recorded.
	 */
	private function install_wpdb(): void {
		$wpdb           = Mockery::mock( 'wpdb' );
		$wpdb->prefix   = 'wp_';
		$wpdb->users    = 'wp_users';
		$wpdb->usermeta = 'wp_usermeta';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			static function ( $sql, ...$args ) {
				$flat = 1 === count( $args ) && is_array( $args[0] ) ? $args[0] : $args;
				return array(
					'sql'  => $sql,
					'args' => $flat,
				);
			}
		);
		$wpdb->shouldReceive( 'get_row' )->andReturnUsing(
			function ( $q ) {
				if ( 'SELECT * FROM %i WHERE id = %d' === $q['sql'] && 'wp_ffc_date_message_runs' === $q['args'][0] ) {
					$this->events[] = 'get_run';
					return 7 === $q['args'][1] ? $this->run : null;
				}
				if ( 'SELECT * FROM %i WHERE id = %d' === $q['sql'] && 'wp_ffc_date_message_rules' === $q['args'][0] ) {
					return $this->rules[ $q['args'][1] ] ?? null;
				}
				if ( 'SELECT * FROM %i WHERE user_id = %d' === $q['sql'] && 'wp_ffc_user_profiles' === $q['args'][0] ) {
					// No profile row: the profile falls back to the account (#3129).
					return null;
				}
				$this->fail( 'Unexpected get_row(): ' . $q['sql'] );
			}
		);
		$wpdb->shouldReceive( 'get_results' )->andReturnUsing(
			function ( $q ) {
				if ( false !== strpos( $q['sql'], 'FROM wp_users u INNER JOIN wp_usermeta m' ) || false !== strpos( $q['sql'], 'FROM wp_users WHERE ID > %d' ) ) {
					++$this->source_reads;
					return $this->candidates;
				}
				if ( 0 === strpos( $q['sql'], 'SELECT user_id, preferences FROM %i WHERE user_id IN' ) ) {
					$rows = array();
					foreach ( array_slice( $q['args'], 1 ) as $id ) {
						if ( isset( $this->preferences[ $id ] ) ) {
							$rows[] = array(
								'user_id'     => (string) $id,
								'preferences' => $this->preferences[ $id ],
							);
						}
					}
					return $rows;
				}
				if ( 'SELECT * FROM %i WHERE is_active = 1 ORDER BY id ASC' === $q['sql'] ) {
					return $this->active;
				}
				if ( 0 === strpos( $q['sql'], 'SELECT * FROM %i WHERE parent_id = %d' ) ) {
					// The audience has no sub-audiences.
					return array();
				}
				$this->fail( 'Unexpected get_results(): ' . $q['sql'] );
			}
		);
		$wpdb->shouldReceive( 'get_col' )->andReturnUsing(
			function ( $q ) {
				if ( 0 === strpos( $q['sql'], 'SELECT user_id FROM %i WHERE rule_id = %d AND occurrence_key = %s AND channel = %s AND run_id = %d' ) ) {
					// This run's own deliveries only (#2692).
					return 7 === $q['args'][4] ? array_map( 'strval', array_values( array_intersect( $this->delivered_here, array_slice( $q['args'], 5 ) ) ) ) : array();
				}
				if ( 0 === strpos( $q['sql'], 'SELECT user_id FROM %i WHERE rule_id = %d AND occurrence_key = %s' ) ) {
					return array_map( 'strval', array_values( array_intersect( $this->delivered, array_slice( $q['args'], 4 ) ) ) );
				}
				if ( 0 === strpos( $q['sql'], 'SELECT DISTINCT user_id FROM %i WHERE audience_id IN' ) ) {
					// One audience bound, then the candidates (members_among)
					// or the cursor and the page size (member_page).
					$rest = array_map( 'intval', array_slice( $q['args'], 2 ) );
					if ( false !== strpos( $q['sql'], 'user_id > %d' ) ) {
						return array_slice( array_values( array_filter( $this->members, static fn( $m ): bool => (int) $m > $rest[0] ) ), 0, $rest[1] );
					}
					return array_values( array_filter( $this->members, static fn( $m ): bool => in_array( (int) $m, $rest, true ) ) );
				}
				if ( 0 === strpos( $q['sql'], 'SELECT id FROM %i WHERE started_at < %d' ) ) {
					$this->events[] = 'purge';
					return array();
				}
				$this->fail( 'Unexpected get_col(): ' . $q['sql'] );
			}
		);
		$wpdb->shouldReceive( 'get_var' )->andReturnUsing(
			function ( $q ) {
				$this->fail( 'Unexpected get_var(): ' . $q['sql'] );
			}
		);
		$wpdb->shouldReceive( 'query' )->andReturnUsing(
			function ( $q ) {
				if ( 'UPDATE %i SET %i = GREATEST(%i - 1, 0) WHERE id = %d' === $q['sql'] ) {
					$this->bumps[ $q['args'][1] ] = max( 0, ( $this->bumps[ $q['args'][1] ] ?? 0 ) - 1 );
					return 1;
				}
				if ( 'UPDATE %i SET %i = %i + %d WHERE id = %d' === $q['sql'] ) {
					$this->bumps[ $q['args'][1] ] = ( $this->bumps[ $q['args'][1] ] ?? 0 ) + $q['args'][3];
					return 1;
				}
				if ( 0 === strpos( $q['sql'], 'INSERT IGNORE INTO %i (run_id, rule_id, user_id, occurrence_key, channel, sent_at)' ) ) {
					if ( 'user' !== $q['args'][5] ) {
						// A decision counted once per run (#2336).
						$this->notes[] = array_slice( $q['args'], 1, 5 );
						$key           = $q['args'][5] . ':' . $q['args'][3];
						if ( isset( $this->noted[ $key ] ) ) {
							return 0;
						}
						$this->noted[ $key ] = true;
						return 1;
					}
					$this->claims[] = array_slice( $q['args'], 0, 6 );
					return $this->claim_result;
				}
				$this->fail( 'Unexpected query(): ' . $q['sql'] );
			}
		);
		$wpdb->shouldReceive( 'update' )->andReturnUsing(
			function ( $table, $data, $where ) {
				if ( 'wp_ffc_date_message_runs' === $table && isset( $data['finished_at'] ) ) {
					$this->finished[] = $where['id'];
					return 1;
				}
				$this->fail( 'Unexpected update() on ' . $table );
			}
		);
		$wpdb->shouldReceive( 'delete' )->andReturnUsing(
			function ( $table, $where ) {
				if ( 'wp_ffc_date_message_log' === $table && 'x' === substr( (string) $where['channel'], 0, 1 ) ) {
					// A counted decision taken back (#2692): only one that was counted.
					$key = $where['channel'] . ':' . $where['user_id'];
					if ( ! isset( $this->noted[ $key ] ) ) {
						return 0;
					}
					unset( $this->noted[ $key ] );
					return 1;
				}
				if ( 'wp_ffc_date_message_log' === $table ) {
					$this->released[] = $where;
					return 1;
				}
				$this->fail( 'Unexpected delete() on ' . $table );
			}
		);
		$wpdb->shouldReceive( 'insert' )->andReturnUsing(
			function ( $table, $data ) use ( $wpdb ) {
				if ( 'wp_ffc_date_message_runs' === $table ) {
					$this->events[]  = 'start_run';
					$this->inserts[] = $data;
					if ( ! $this->insert_ok ) {
						return false;
					}
					$wpdb->insert_id = 7;
					return 1;
				}
				$this->fail( 'Unexpected insert() on ' . $table );
			}
		);

		$this->had_wpdb    = array_key_exists( 'wpdb', $GLOBALS );
		$this->wpdb_backup = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']   = $wpdb;
	}

	/**
	 * A stored rule row, as `$wpdb` returns it.
	 *
	 * @param array<string, mixed> $over Overrides.
	 * @return array<string, mixed>
	 */
	private function rule_row( array $over = array() ): array {
		return array_merge(
			array(
				'id'              => '3',
				'name'            => 'r',
				'source'          => 'birthday',
				'offset_days'     => '0',
				'audience_ids'    => '[]',
				'subject'         => 'Happy birthday {{first_name}}',
				'body'            => '<p>Hi {{name}}</p>',
				'send_to_user'    => '1',
				'digest_enabled'  => '0',
				'digest_mode'     => 'summary',
				'digest_user_ids' => '[]',
				'is_active'       => '1',
				'appearance'      => '',
				'kind'            => 'dated',
				'send_at'         => '0',
				'respect_opt_out' => '1',
			),
			$over
		);
	}

	/**
	 * Store rule 3.
	 *
	 * @param array<string, mixed> $over Overrides.
	 */
	private function store_rule( array $over = array() ): void {
		$this->rules[3] = $this->rule_row( $over );
	}

	/**
	 * @param array<string, mixed> $over Overrides.
	 * @return Rule
	 */
	private function rule( array $over = array() ): Rule {
		$rule = Rule::from_array( $this->rule_row( $over ) );
		$this->assertInstanceOf( Rule::class, $rule );
		return $rule;
	}

	/**
	 * A birthday candidate row, as the source query returns it.
	 *
	 * @param int    $id    User id.
	 * @param string $email Address; the default is a valid one.
	 * @return array<string, string>
	 */
	private function candidate( int $id, ?string $email = null ): array {
		return array(
			'user_id' => (string) $id,
			'email'   => $email ?? "u{$id}@example.org",
			'name'    => "User {$id}",
		);
	}

	/**
	 * One candidate that will be sent to.
	 */
	private function one_sendable_candidate(): void {
		$this->store_rule();
		$this->candidates = array( $this->candidate( 1 ) );
	}

	public function test_each_decision_is_counted_and_only_will_send_is_sent(): void {
		$this->store_rule( array( 'audience_ids' => '[11]' ) );
		$this->candidates  = array(
			$this->candidate( 1 ),
			$this->candidate( 2 ),
			$this->candidate( 3, '' ),
			$this->candidate( 4 ),
			$this->candidate( 5 ),
		);
		$this->members     = array( '1', '2', '3', '5' );
		$this->preferences = array( 2 => '{"notify_date_messages":false}' );
		$this->delivered   = array( 5 );
		// Stamp the mail-queue source headers, so the declared source is visible.
		Filters\expectApplied( 'ffc_emit_source_headers' )->once()->andReturn( true );

		Runner::process( 7, '2026-10-10', 0 );

		$this->assertSame( array( array( 'wp_ffc_date_message_log', 7, 3, 1, '2026-10-10', 'user' ) ), $this->claims );
		$this->assertCount( 1, $this->mailed, 'Only the will-send person is mailed.' );
		$this->assertSame( 'u1@example.org', $this->mailed[0][0] );
		$this->assertSame( 'Happy birthday User', $this->mailed[0][1] );
		$this->assertStringContainsString( '<p>Hi User 1</p>', $this->mailed[0][2] );
		$this->assertContains( 'Content-Type: text/html; charset=UTF-8', $this->mailed[0][3] );
		$this->assertContains( 'X-TMQ-Source-Key: plugin:ffcertificate_date_messages', $this->mailed[0][3] );
		// One-click unsubscribe, RFC 8058 (#2336).
		$this->assertContains( 'List-Unsubscribe-Post: List-Unsubscribe=One-Click', $this->mailed[0][3] );
		$this->assertCount( 1, preg_grep( '/^List-Unsubscribe: <https:\/\/example\.org\/wp-admin\/admin-post\.php\?/', $this->mailed[0][3] ) );
		$this->assertSame( array( 7 ), $this->finished );
		$this->assertSame(
			array(
				'sent'            => 1,
				'opted_out'       => 1,
				'no_email'        => 1,
				'out_of_audience' => 1,
				'already_sent'    => 1,
			),
			$this->bumps,
			'A person an earlier run reached is not sent again, and is counted as already sent (#2692).'
		);
	}

	public function test_a_lost_claim_sends_nothing(): void {
		$this->one_sendable_candidate();
		$this->claim_result = 0;

		Runner::process( 7, '2026-10-10', 0 );

		$this->assertCount( 1, $this->claims );
		$this->assertSame( array(), $this->mailed );
		$this->assertSame( array( 7 ), $this->finished );
		$this->assertSame( array(), $this->bumps );
	}

	public function test_a_refused_send_releases_its_claim_and_counts_a_failure(): void {
		$this->one_sendable_candidate();
		$this->mail_result = false;

		Runner::process( 7, '2026-10-10', 0 );

		$this->assertCount( 1, $this->mailed );
		$this->assertSame(
			array(
				array(
					'rule_id'        => 3,
					'user_id'        => 1,
					'occurrence_key' => '2026-10-10',
					'channel'        => 'user',
				),
			),
			$this->released
		);
		$this->assertSame( array( 7 ), $this->finished );
		$this->assertSame( array( 'failed' => 1 ), $this->bumps );
	}

	/**
	 * What follows a batch is queued before it sends anything, and so is a
	 * retry of the batch, removed once the batch completes (#2336).
	 */
	public function test_the_next_batch_and_a_retry_are_queued_before_the_first_send(): void {
		$this->one_sendable_candidate();
		$this->run['target_to'] = '2026-10-11';

		Runner::process( 7, '2026-10-10', 0 );

		$order = array_values( array_filter( $this->events, static fn( string $e ): bool => 'mail' === $e || 0 === strpos( $e, 'schedule:' ) ) );
		$this->assertSame( array( 'schedule:' . Runner::BATCH_HOOK, 'schedule:' . Runner::BATCH_HOOK, 'mail' ), $order );
		$this->assertSame( array( array( 7, '2026-10-11', 0 ) ), $this->scheduled );
		$this->assertSame( array( array( 7, '2026-10-10', 0, 1 ) ), $this->retries );
		$this->assertSame( array( array( 7, '2026-10-10', 0, 1 ) ), $this->unscheduled, 'A completed batch removes its retry.' );
	}

	public function test_a_batch_that_runs_twice_counts_each_decision_once(): void {
		$this->store_rule();
		$this->candidates  = array( $this->candidate( 1 ), $this->candidate( 2, '' ) );
		$this->preferences = array( 1 => '{"notify_date_messages":false}' );

		Runner::process( 7, '2026-10-10', 0 );
		// The retry of a request that died after counting: the same page again.
		Runner::process( 7, '2026-10-10', 0, 1 );

		$this->assertSame(
			array(
				'opted_out' => 1,
				'no_email'  => 1,
			),
			$this->bumps
		);
		$this->assertSame( array( 7, 3, 1, '2026-10-10', 'xo7' ), $this->notes[0] );
		$this->assertSame( array( 7, 3, 2, '2026-10-10', 'xn7' ), $this->notes[1] );
	}

	/**
	 * A batch killed mid-way is replayed by its retry after the next batch has
	 * already run (#2692). The replay must not queue that next batch again, or
	 * the rest of the run is resolved a second time.
	 */
	public function test_a_replayed_batch_does_not_queue_its_follow_up_again(): void {
		$this->one_sendable_candidate();
		$this->run['target_to'] = '2026-10-11';

		// The first attempt queues the next day, then (in the test) dies.
		Runner::process( 7, '2026-10-10', 0 );
		$this->assertSame( array( array( 7, '2026-10-11', 0 ) ), $this->scheduled );

		// The next day ran and left the queue; now the retry fires.
		$this->scheduled = array();
		Runner::process( 7, '2026-10-10', 0, 1 );

		$this->assertSame( array(), $this->scheduled, 'The retry queues no second follow-up.' );
	}

	/**
	 * A send refused on the first attempt and accepted on the retry is one
	 * person reached, not a failure and a delivery (#2692).
	 */
	public function test_a_send_that_fails_then_goes_out_on_the_retry_is_counted_once(): void {
		$this->one_sendable_candidate();
		$this->mail_result = false;
		Runner::process( 7, '2026-10-10', 0 );

		$this->mail_result = true;
		Runner::process( 7, '2026-10-10', 0, 1 );

		$this->assertSame(
			array(
				'failed' => 0,
				'sent'   => 1,
			),
			$this->bumps
		);
	}

	/**
	 * A replay of this batch meets the people it already sent; they are
	 * counted as sent once, not also as already sent (#2692).
	 */
	public function test_a_replay_does_not_count_its_own_deliveries_as_already_sent(): void {
		$this->one_sendable_candidate();
		Runner::process( 7, '2026-10-10', 0 );

		// The send is now in the log, under this run.
		$this->delivered      = array( 1 );
		$this->delivered_here = array( 1 );
		Runner::process( 7, '2026-10-10', 0, 1 );

		$this->assertSame( array( 'sent' => 1 ), $this->bumps );
	}

	public function test_a_message_that_throws_is_one_failure_and_the_batch_goes_on(): void {
		$this->store_rule();
		$this->candidates = array( $this->candidate( 1 ), $this->candidate( 2 ) );
		$this->mail_mode  = 'throw';

		Runner::process( 7, '2026-10-10', 0 );

		$this->assertCount( 2, $this->mailed, 'The second person is still reached after the first throws.' );
		$this->assertCount( 2, $this->released, 'Each claim is released.' );
		$this->assertSame( array( 'failed' => 2 ), $this->bumps );
		$this->assertSame( array( 7 ), $this->finished );
	}

	public function test_a_batch_retried_too_often_queues_no_further_retry(): void {
		$this->one_sendable_candidate();

		Runner::process( 7, '2026-10-10', 0, 3 );

		$this->assertSame( array(), $this->retries );
		$this->assertCount( 1, $this->mailed );
		$this->assertSame( array( 7 ), $this->finished );
	}

	/**
	 * An announcement reaches a person once per rule, whatever day it is sent
	 * again (#2336): its claim carries the rule's one fixed key, not the day.
	 */
	public function test_an_announcement_claims_its_one_fixed_occurrence(): void {
		$this->store_rule(
			array(
				'kind'   => 'announcement',
				'source' => 'announcement',
			)
		);
		$this->candidates = array( $this->candidate( 1 ) );

		Runner::process( 7, '2026-10-10', 0 );

		$this->assertSame( array( array( 'wp_ffc_date_message_log', 7, 3, 1, 'once', 'user' ) ), $this->claims );
	}

	/**
	 * The people an announcement reached are told in the app with one push
	 * per batch, and only those the e-mail reached (#3152).
	 */
	public function test_an_announcement_tells_the_app_once_for_the_people_it_reached(): void {
		$this->store_rule(
			array(
				'kind'   => 'announcement',
				'source' => 'announcement',
			)
		);
		$this->candidates = array( $this->candidate( 1 ), $this->candidate( 4 ) );
		Functions\when( 'has_action' )->justReturn( 10 );
		Actions\expectDone( 'site_pwa_push' )
			->once()
			->with( array( 1, 4 ), Mockery::type( 'array' ), \FreeFormCertificate\Core\AppPush::ANNOUNCEMENT );

		Runner::process( 7, '2026-10-10', 0 );

		$this->assertCount( 2, $this->mailed );
	}

	/**
	 * A dated message (a birthday) is personal by nature and stays in the
	 * e-mail: the app is told only of announcements.
	 */
	public function test_a_dated_message_tells_the_app_nothing(): void {
		$this->one_sendable_candidate();
		Functions\when( 'has_action' )->justReturn( 10 );
		Actions\expectDone( 'site_pwa_push' )->never();

		Runner::process( 7, '2026-10-10', 0 );

		$this->assertCount( 1, $this->mailed );
	}

	/**
	 * With personal e-mails off a rule sends nobody anything and lists, once
	 * per person and run, whose date it is, for its summary (#2336).
	 */
	public function test_a_rule_with_personal_emails_off_lists_without_sending(): void {
		$this->store_rule( array( 'send_to_user' => '0' ) );
		$this->candidates = array( $this->candidate( 1 ) );

		Runner::process( 7, '2026-10-10', 0 );
		Runner::process( 7, '2026-10-10', 0, 1 );

		$this->assertSame( array(), $this->mailed );
		$this->assertSame( array(), $this->claims, 'Nothing is claimed as a delivery.' );
		$this->assertSame( array( 'listed' => 1 ), $this->bumps );
		$this->assertSame( array( 7, 3, 1, '2026-10-10', 'xl7' ), $this->notes[0] );
	}

	public function test_an_unfinished_day_continues_from_the_cursor(): void {
		$this->store_rule();
		// A full page (BATCH_SIZE people, ids 213 to 412), every one already
		// sent, so the day is not complete and nothing is mailed.
		$ids              = range( 412 - Runner::BATCH_SIZE + 1, 412 );
		$this->candidates = array_map( fn( int $id ) => $this->candidate( $id ), $ids );
		$this->delivered  = $ids;

		Runner::process( 7, '2026-10-09', 0 );

		$this->assertSame( array( array( 7, '2026-10-09', 412 ) ), $this->scheduled );
		$this->assertSame( array(), $this->finished );
		$this->assertSame( array(), $this->mailed );
	}

	public function test_a_finished_day_moves_to_the_next_one_inside_the_range(): void {
		$this->store_rule();

		Runner::process( 7, '2026-10-09', 0 );

		$this->assertSame( array( array( 7, '2026-10-10', 0 ) ), $this->scheduled );
		$this->assertSame( array(), $this->finished );
	}

	public function test_a_deleted_rule_finishes_the_run_without_claiming(): void {
		// No rule 3 is stored.
		Runner::process( 7, '2026-10-10', 0 );

		$this->assertSame( array(), $this->claims );
		$this->assertSame( array( 7 ), $this->finished );
	}

	public function test_a_rule_deactivated_mid_run_finishes_it_without_claiming(): void {
		$this->store_rule( array( 'is_active' => '0' ) );
		$this->candidates = array( $this->candidate( 1 ) );

		Runner::process( 7, '2026-10-10', 0 );

		$this->assertSame( 0, $this->source_reads, 'No recipient is resolved.' );
		$this->assertSame( array(), $this->claims );
		$this->assertSame( array( 7 ), $this->finished );
		$this->assertSame( array(), $this->scheduled, 'No later batch is queued.' );
	}

	public function test_start_refuses_an_inactive_rule(): void {
		$result = Runner::start( $this->rule( array( 'is_active' => '0' ) ), new \DateTimeImmutable( '2026-10-06' ), new \DateTimeImmutable( '2026-10-06' ), 'manual', 1 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'ffc_date_messages_inactive', $result->get_error_code() );
		$this->assertSame( array(), $this->inserts, 'No run is opened.' );
	}

	public function test_disabled_emails_stop_the_run_before_any_claim(): void {
		$this->one_sendable_candidate();
		$this->settings = array( 'disable_all_emails' => 1 );

		Runner::process( 7, '2026-10-10', 0 );

		$this->assertSame( array(), $this->claims );
		$this->assertSame( array(), $this->mailed );
		$this->assertSame( array( 7 ), $this->finished );
	}

	/**
	 * @dataProvider bad_ranges
	 *
	 * @param string $from From.
	 * @param string $to   To.
	 */
	public function test_start_refuses_a_range_that_is_reversed_or_too_wide( string $from, string $to ): void {
		$result = Runner::start( $this->rule(), new \DateTimeImmutable( $from ), new \DateTimeImmutable( $to ), 'manual', 1 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'ffc_date_messages_range', $result->get_error_code() );
		$this->assertSame( array(), $this->inserts, 'No run is opened.' );
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function bad_ranges(): array {
		return array(
			'reversed' => array( '2026-10-10', '2026-10-09' ),
			'32 days'  => array( '2026-10-01', '2026-11-01' ),
		);
	}

	public function test_the_daily_job_targets_only_the_date_the_offset_points_at(): void {
		$this->active = array(
			$this->rule_row( array( 'offset_days' => '-7' ) ),
			$this->rule_row( array( 'id' => '4' ) ),
			$this->rule_row(
				array(
					'id'           => '5',
					'send_to_user' => '0',
				)
			),
		);
		// The run INSERT fails, so each start stops before processing.
		$this->insert_ok = false;

		// The clock is read on both sides of the call: a run that crosses
		// midnight targets either day, never a third (CLAUDE.md clock rule).
		$before = Runner::today()->format( 'Y-m-d' );
		Runner::run_daily();
		$after = Runner::today()->format( 'Y-m-d' );
		$today = isset( $this->starts[1][1] ) && $after === $this->starts[1][1] ? $after : $before;

		// One start event per rule, not every first batch in this request
		// (#2336): one rule that fails cannot stop the next.
		$week = gmdate( 'Y-m-d', strtotime( $today . ' +7 days' ) );
		$this->assertContains( $today, array( $before, $after ) );
		// Rule 5 has personal e-mails off and still starts: it runs for its
		// managers' summary only (#2336).
		$this->assertSame( array( array( 3, $week ), array( 4, $today ), array( 5, $today ) ), $this->starts );
		$this->assertSame( array(), $this->inserts, 'Nothing is opened before its own event fires.' );
		foreach ( $this->rules_by_start() as $rule_id => $target ) {
			Runner::process_start( $rule_id, $target );
		}

		$runs = array();
		foreach ( $this->inserts as $data ) {
			$runs[ $data['rule_id'] ] = array( $data['trigger_kind'], $data['target_from'], $data['target_to'] );
		}
		$this->assertSame(
			array(
				// Today's target only: no catch-up of yesterday, which would reach
				// people a day late (#1598).
				3 => array( 'cron', gmdate( 'Y-m-d', strtotime( $today . ' +7 days' ) ), gmdate( 'Y-m-d', strtotime( $today . ' +7 days' ) ) ),
				4 => array( 'cron', $today, $today ),
				5 => array( 'cron', $today, $today ),
			),
			$runs,
			'A rule that does not e-mail the person still opens a run, for its summary.'
		);
		$this->assertSame( 1, count( array_keys( $this->events, 'purge', true ) ), 'The history is pruned once.' );
	}

	/**
	 * The queued starts, with the rule rows they will read.
	 *
	 * @return array<int, string> Rule id => target day.
	 */
	private function rules_by_start(): array {
		$out = array();
		foreach ( $this->active as $row ) {
			$this->rules[ (int) $row['id'] ] = $row;
		}
		foreach ( $this->starts as $args ) {
			$out[ (int) $args[0] ] = (string) $args[1];
		}
		return $out;
	}

	public function test_a_start_judges_the_rule_as_it_is_when_it_fires(): void {
		// Deactivated after the daily job queued it: nothing opens.
		$this->rules[3] = $this->rule_row( array( 'is_active' => '0' ) );
		Runner::process_start( 3, '2026-10-10' );
		$this->rules[4] = $this->rule_row(
			array(
				'id'   => '4',
				'kind' => 'announcement',
			)
		);
		Runner::process_start( 4, '2026-10-10' );
		Runner::process_start( 99, '2026-10-10' );

		$this->assertSame( array(), $this->inserts );
	}

	public function test_the_daily_job_sends_nothing_while_emails_are_disabled_but_still_prunes(): void {
		$this->settings = array( 'disable_all_emails' => 1 );
		// An active rule that would open a run if the job reached it.
		$this->active = array( $this->rule_row() );

		Runner::run_daily();

		$this->assertSame( array(), $this->inserts, 'No active rule is started.' );
		// The kill-switch stops sending, not the one-year history (#1647).
		$this->assertSame( array( 'purge' ), $this->events );
	}

	public function test_start_schedules_the_digest_before_the_first_batch(): void {
		$rule      = $this->rule(
			array(
				'digest_enabled'  => '1',
				'digest_user_ids' => '[9]',
			)
		);
		$this->run = null;

		$result = Runner::start( $rule, new \DateTimeImmutable( '2026-10-01' ), new \DateTimeImmutable( '2026-10-02' ), 'manual', 5 );

		$this->assertSame( 7, $result );
		$this->assertCount( 1, $this->inserts );
		$this->assertSame( 3, $this->inserts[0]['rule_id'] );
		$this->assertSame( 'manual', $this->inserts[0]['trigger_kind'] );
		$this->assertSame( '2026-10-01', $this->inserts[0]['target_from'] );
		$this->assertSame( '2026-10-02', $this->inserts[0]['target_to'] );
		$this->assertSame( 5, $this->inserts[0]['created_by'] );
		$this->assertSame( array( 'start_run', 'schedule:' . Digest::HOOK, 'get_run' ), $this->events );
	}
}
