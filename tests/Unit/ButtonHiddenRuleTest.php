<?php
/**
 * A hidden button stays hidden.
 *
 * `.ffc-btn` sets `display`, which outranks the browser's own `[hidden]`
 * rule, so every family button a script hides through the attribute stayed
 * on screen: the terminal showed "I don't have the app" for an event that
 * offers no sign-up, and a tap on it did nothing.
 *
 * @package FreeFormCertificate\Tests\Unit
 */

declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * @coversNothing
 */
class ButtonHiddenRuleTest extends TestCase {

	/**
	 * Every declaration of a selector in a sheet, across its rules, comments stripped.
	 *
	 * @param string $file Sheet path.
	 * @return array<string, string>
	 */
	private static function rules( string $file ): array {
		$css = (string) preg_replace( '#/\*.*?\*/#s', '', (string) file_get_contents( $file ) );
		preg_match_all( '/([^{}]+)\{([^{}]*)\}/', $css, $found, PREG_SET_ORDER );
		$rules = array();
		foreach ( $found as $rule ) {
			$key           = trim( $rule[1] );
			$rules[ $key ] = ( $rules[ $key ] ?? '' ) . $rule[2];
		}
		return $rules;
	}

	public function test_the_family_sets_display_and_the_hidden_rule_takes_it_back(): void {
		$rules = self::rules( dirname( __DIR__, 2 ) . '/assets/css/ffc-common.css' );

		$this->assertArrayHasKey( '.ffc-btn', $rules );
		$this->assertMatchesRegularExpression( '/display:\s*inline-flex/', $rules['.ffc-btn'], 'The family sets display, which is what makes the hidden rule necessary.' );
		$this->assertArrayHasKey( '.ffc-btn[hidden]', $rules, 'A family button hidden by the attribute must not stay on screen.' );
		$this->assertMatchesRegularExpression( '/display:\s*none/', $rules['.ffc-btn[hidden]'] );
	}

	public function test_the_minified_sheet_carries_it(): void {
		$min = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/css/ffc-common.min.css' );

		$this->assertStringContainsString( '.ffc-btn[hidden]{display:none}', $min );
	}
}
