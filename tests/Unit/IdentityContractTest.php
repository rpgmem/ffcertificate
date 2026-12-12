<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use FreeFormCertificate\Core\IdentityContract;
use FreeFormCertificate\Core\SensitiveFieldRegistry;
use FreeFormCertificate\Tests\Support\Identifiers;
use PHPUnit\Framework\TestCase;

/**
 * Which account an identifier belongs to, as another plugin asks it (#3243).
 *
 * SensitiveFieldRegistry and Encryption are the real classes, with the
 * bootstrap's key constants; the account lookup is the
 * `ffc_resolve_identity_account` filter, which the test answers.
 *
 * @covers \FreeFormCertificate\Core\IdentityContract
 */
class IdentityContractTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'is_email' )->alias( static fn( $v ) => false !== filter_var( $v, FILTER_VALIDATE_EMAIL ) ? $v : false );
		Functions\when( 'wp_cache_get' )->justReturn( array() );
		Functions\when( 'wp_cache_set' )->justReturn( true );
		Functions\when( 'get_option' )->alias( static fn( $key, $fallback = false ) => $fallback );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_init_registers_both_filters(): void {
		IdentityContract::init();

		$this->assertNotFalse( has_filter( 'ffc_identity_api', array( IdentityContract::class, 'api' ) ) );
		$this->assertNotFalse( has_filter( 'ffc_resolve_identity_user', array( IdentityContract::class, 'resolve' ) ) );
	}

	public function test_the_version_is_this_contracts_unless_a_higher_one_answered(): void {
		$this->assertSame( IdentityContract::API, IdentityContract::api( 0 ) );
		$this->assertSame( IdentityContract::API, IdentityContract::api( 'x' ) );
		$this->assertSame( 5, IdentityContract::api( 5 ) );
	}

	public function test_a_cpf_is_hashed_here_and_resolved_by_the_shared_rule(): void {
		$hash = SensitiveFieldRegistry::hash_identifier( 'cpf', Identifiers::CPF_A );
		$this->assertIsString( $hash, 'The bootstrap keys hash identifiers.' );

		Filters\expectApplied( 'ffc_resolve_identity_account' )->once()->with( 0, $hash, '', '' )->andReturn( 7 );

		$this->assertSame( 7, IdentityContract::resolve( 0, 'cpf', '518.178.420-80' ) );
	}

	public function test_an_rf_is_hashed_here(): void {
		$hash = SensitiveFieldRegistry::hash_identifier( 'rf', Identifiers::RF_A );
		Filters\expectApplied( 'ffc_resolve_identity_account' )->once()->with( 0, '', $hash, '' )->andReturn( 9 );

		$this->assertSame( 9, IdentityContract::resolve( 0, 'rf', Identifiers::RF_A ) );
	}

	public function test_an_email_is_normalised_and_passed_plain(): void {
		Filters\expectApplied( 'ffc_resolve_identity_account' )->once()->with( 0, '', '', 'ana@example.org' )->andReturn( 3 );

		$this->assertSame( 3, IdentityContract::resolve( 0, 'email', '  Ana@Example.org ' ) );
	}

	public function test_no_match_answers_zero(): void {
		Filters\expectApplied( 'ffc_resolve_identity_account' )->once()->andReturn( 0 );

		$this->assertSame( 0, IdentityContract::resolve( 0, 'cpf', Identifiers::CPF_A ) );
	}

	/**
	 * @return array<string, array{mixed, mixed}>
	 */
	public static function refused(): array {
		return array(
			'invalid cpf'  => array( 'cpf', '11111111111' ),
			'invalid rf'   => array( 'rf', '123' ),
			'bad email'    => array( 'email', 'not-an-address' ),
			'unknown kind' => array( 'ra', Identifiers::CPF_A ),
			'not a string' => array( 'cpf', 51817842080 ),
			'kind missing' => array( null, Identifiers::CPF_A ),
		);
	}

	/**
	 * @dataProvider refused
	 *
	 * @param mixed $kind  The kind.
	 * @param mixed $value The value.
	 */
	public function test_a_value_it_cannot_read_answers_zero_without_a_lookup( $kind, $value ): void {
		Filters\expectApplied( 'ffc_resolve_identity_account' )->never();

		$this->assertSame( 0, IdentityContract::resolve( 0, $kind, $value ) );
	}

	public function test_an_earlier_answer_is_kept(): void {
		Filters\expectApplied( 'ffc_resolve_identity_account' )->never();

		$this->assertSame( 4, IdentityContract::resolve( 4, 'cpf', Identifiers::CPF_A ) );
	}

	public function test_a_malformed_lookup_answer_reads_as_nobody(): void {
		Filters\expectApplied( 'ffc_resolve_identity_account' )->once()->andReturn( 'abc' );

		$this->assertSame( 0, IdentityContract::resolve( 0, 'email', 'ana@example.org' ) );
	}
}
