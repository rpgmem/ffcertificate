<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use FreeFormCertificate\Audience\AudienceCheckoutPolicy;
use FreeFormCertificate\Core\CheckoutRule;
use PHPUnit\Framework\TestCase;

/**
 * When an event that requires a check-out accepts one (#2974).
 *
 * @covers \FreeFormCertificate\Core\CheckoutRule
 * @covers \FreeFormCertificate\Audience\AudienceCheckoutPolicy::settings
 * @covers \FreeFormCertificate\Audience\AudienceCheckoutPolicy::required
 */
class CheckoutRuleTest extends TestCase {

	private const IN = 1800000000;

	private const END = self::IN + 4 * 3600;

	private const LAST = self::END + 1800;

	public function test_nothing_stored_reads_as_no_check_out_with_the_stay_rule_and_its_defaults(): void {
		$this->assertSame(
			array(
				'required'     => false,
				'rule'         => CheckoutRule::STAY,
				'min_stay'     => CheckoutRule::DEFAULT_MIN_STAY,
				'opens_before' => CheckoutRule::DEFAULT_OPENS_BEFORE,
				'closes_after' => CheckoutRule::DEFAULT_CLOSES_AFTER,
			),
			CheckoutRule::normalize( null, null, null, null, null )
		);
	}

	public function test_stored_values_are_bounded_and_an_unknown_rule_is_the_stay_rule(): void {
		$settings = CheckoutRule::normalize( '1', 'whatever', '99999', '-5', 'abc' );

		$this->assertTrue( $settings['required'] );
		$this->assertSame( CheckoutRule::STAY, $settings['rule'] );
		$this->assertSame( CheckoutRule::MINUTES_MAX, $settings['min_stay'] );
		$this->assertSame( 0, $settings['opens_before'] );
		$this->assertSame( CheckoutRule::DEFAULT_CLOSES_AFTER, $settings['closes_after'] );
		$this->assertTrue( CheckoutRule::normalize( true, 'window', 0, 0, 0 )['required'] );
		$this->assertSame( CheckoutRule::WINDOW, CheckoutRule::normalize( 1, 'window', 0, 0, 0 )['rule'] );
	}

	public function test_the_stay_rule_opens_after_the_persons_own_stay_and_closes_with_the_day(): void {
		$settings = CheckoutRule::normalize( 1, 'stay', 120, null, null );

		$this->assertSame( self::IN + 7200, CheckoutRule::opens_at( $settings, self::IN, self::END ) );
		$this->assertSame( CheckoutRule::EARLY, CheckoutRule::verdict( $settings, self::IN, self::END, self::LAST, self::IN + 7199 ) );
		$this->assertSame( CheckoutRule::OPEN, CheckoutRule::verdict( $settings, self::IN, self::END, self::LAST, self::IN + 7200 ) );
		$this->assertSame( CheckoutRule::OPEN, CheckoutRule::verdict( $settings, self::IN, self::END, self::LAST, self::LAST ) );
		$this->assertSame( CheckoutRule::LATE, CheckoutRule::verdict( $settings, self::IN, self::END, self::LAST, self::LAST + 1 ) );
	}

	public function test_the_window_rule_opens_before_the_end_and_never_closes_after_the_last_moment(): void {
		$settings = CheckoutRule::normalize( 1, 'window', null, 30, 60 );

		$this->assertSame( self::END - 1800, CheckoutRule::opens_at( $settings, self::IN, self::END ) );
		$this->assertSame( CheckoutRule::EARLY, CheckoutRule::verdict( $settings, self::IN, self::END, self::LAST, self::END - 1801 ) );
		$this->assertSame( CheckoutRule::OPEN, CheckoutRule::verdict( $settings, self::IN, self::END, self::LAST, self::END - 1800 ) );
		$this->assertSame( self::LAST, CheckoutRule::closes_at( $settings, self::END, self::LAST ), 'An hour after the end would pass the check-in window\'s close.' );
		$this->assertSame( self::END + 600, CheckoutRule::closes_at( CheckoutRule::normalize( 1, 'window', null, 30, 10 ), self::END, self::LAST ) );
		$this->assertSame( CheckoutRule::LATE, CheckoutRule::verdict( $settings, self::IN, self::END, self::LAST, self::LAST + 1 ) );
	}

	public function test_a_booking_reads_its_rule_from_its_columns(): void {
		$booking = (object) array(
			'checkout_required'     => '1',
			'checkout_rule'         => 'window',
			'checkout_min_stay'     => null,
			'checkout_opens_before' => '15',
			'checkout_closes_after' => '45',
		);

		$this->assertTrue( AudienceCheckoutPolicy::required( $booking ) );
		$this->assertSame( 15, AudienceCheckoutPolicy::settings( $booking )['opens_before'] );
		$this->assertFalse( AudienceCheckoutPolicy::required( (object) array() ), 'A booking from before the columns requires none.' );
	}

	/**
	 * A check-out time typed by hand, for a booking and a form alike (#2981):
	 * on the day given, in the site's timezone, and nothing that is not a time.
	 */
	public function test_a_typed_time_is_a_moment_on_its_day_in_the_site_timezone(): void {
		\Brain\Monkey\setUp();
		try {
			\Brain\Monkey\Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'America/Sao_Paulo' ) );

			$this->assertSame( gmmktime( 14, 40, 0, 1, 15, 2027 ), CheckoutRule::moment( '2027-01-15', '11:40' ) );
			$this->assertNull( CheckoutRule::moment( '2027-01-15', '24:00' ) );
			$this->assertNull( CheckoutRule::moment( '2027-01-15', '9:40' ) );
			$this->assertNull( CheckoutRule::moment( '15/01/2027', '11:40' ) );
			$this->assertNull( CheckoutRule::moment( '2027-01-15', '' ) );
		} finally {
			\Brain\Monkey\tearDown();
		}
	}
}
