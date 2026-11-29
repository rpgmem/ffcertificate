<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use FreeFormCertificate\Core\DatabaseTransaction;
use PHPUnit\Framework\TestCase;

/**
 * The transaction statements of the shared connection (#3030).
 *
 * @covers \FreeFormCertificate\Core\DatabaseTransaction
 */
class DatabaseTransactionTest extends TestCase {

	/** @var mixed The `$wpdb` global before the test. */
	private $previous_wpdb;

	/** Whether `$wpdb` was set before the test. */
	private bool $had_wpdb = false;

	/** @var object A connection that records every statement and answers with `$answer`. */
	private object $db;

	protected function setUp(): void {
		parent::setUp();
		$this->had_wpdb      = array_key_exists( 'wpdb', $GLOBALS );
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;

		$this->db = new class() {
			/** @var list<string> */
			public array $statements = array();

			/** @var int|bool What every statement answers. */
			public $answer = 0;

			/**
			 * Record a statement.
			 *
			 * @param string $statement SQL.
			 * @return int|bool
			 */
			public function query( string $statement ) {
				$this->statements[] = $statement;
				return $this->answer;
			}
		};
		$GLOBALS['wpdb'] = $this->db;
	}

	protected function tearDown(): void {
		// Close whatever a failed test left open, so the next test's fresh
		// connection is not the only thing standing between them.
		while ( DatabaseTransaction::depth( $this->db ) > 0 ) {
			DatabaseTransaction::rollback( $this->db );
		}
		if ( $this->had_wpdb ) {
			$GLOBALS['wpdb'] = $this->previous_wpdb;
		} else {
			unset( $GLOBALS['wpdb'] );
		}
		parent::tearDown();
	}

	public function test_each_call_sends_its_statement_on_the_shared_connection(): void {
		$this->assertTrue( DatabaseTransaction::begin() );
		$this->assertTrue( DatabaseTransaction::rollback() );
		$this->assertTrue( DatabaseTransaction::begin() );
		$this->assertTrue( DatabaseTransaction::commit() );

		$this->assertSame( array( 'START TRANSACTION', 'ROLLBACK', 'START TRANSACTION', 'COMMIT' ), $this->db->statements );
	}

	/**
	 * `$wpdb->query()` answers 0 for a statement that touched no row, which is
	 * every transaction statement, and false only for a refusal.
	 */
	public function test_only_a_refused_statement_reads_as_failure(): void {
		$this->db->answer = false;

		$this->assertFalse( DatabaseTransaction::begin() );
		$this->assertFalse( DatabaseTransaction::commit() );
		$this->assertFalse( DatabaseTransaction::rollback() );
	}

	public function test_a_nested_pair_sends_one_transaction(): void {
		$this->assertTrue( DatabaseTransaction::begin() );
		$this->assertTrue( DatabaseTransaction::begin() );
		$this->assertSame( 2, DatabaseTransaction::depth() );
		$this->assertTrue( DatabaseTransaction::commit() );
		$this->assertSame( array( 'START TRANSACTION' ), $this->db->statements, 'An inner begin and commit only count.' );
		$this->assertTrue( DatabaseTransaction::commit() );

		$this->assertSame( array( 'START TRANSACTION', 'COMMIT' ), $this->db->statements );
		$this->assertSame( 0, DatabaseTransaction::depth() );
	}

	/**
	 * An inner rollback cannot be undone by the outer commit: the outer level
	 * rolls back and says it did not commit.
	 */
	public function test_an_inner_rollback_turns_the_outer_commit_into_a_rollback(): void {
		DatabaseTransaction::begin();
		DatabaseTransaction::begin();
		$this->assertTrue( DatabaseTransaction::rollback() );

		$this->assertFalse( DatabaseTransaction::commit() );
		$this->assertSame( array( 'START TRANSACTION', 'ROLLBACK' ), $this->db->statements );

		// The mark does not outlive its transaction.
		DatabaseTransaction::begin();
		$this->assertTrue( DatabaseTransaction::commit() );
		$this->assertSame( array( 'START TRANSACTION', 'ROLLBACK', 'START TRANSACTION', 'COMMIT' ), $this->db->statements );
	}

	public function test_a_refused_begin_opens_no_level(): void {
		$this->db->answer = false;

		$this->assertFalse( DatabaseTransaction::begin() );
		$this->assertSame( 0, DatabaseTransaction::depth() );
	}

	/**
	 * Each connection counts its own levels, which is what lets the instance
	 * repositories pass the connection they were built with.
	 */
	public function test_the_depth_is_kept_per_connection(): void {
		$other = clone $this->db;

		DatabaseTransaction::begin();
		DatabaseTransaction::begin( $other );

		$this->assertSame( 1, DatabaseTransaction::depth() );
		$this->assertSame( 1, DatabaseTransaction::depth( $other ) );
		$this->assertSame( array( 'START TRANSACTION' ), $other->statements );

		DatabaseTransaction::rollback( $other );
		DatabaseTransaction::commit();
	}
}
