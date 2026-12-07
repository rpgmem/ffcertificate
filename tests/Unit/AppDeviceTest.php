<?php
declare(strict_types=1);

namespace FreeFormCertificate\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use FreeFormCertificate\Core\AppDevice;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * The device helpers borrowed from Site PWA (#3173): whether they are there,
 * the one action that loads them, and the files a worker keeps offline.
 *
 * @covers \FreeFormCertificate\Core\AppDevice
 */
class AppDeviceTest extends TestCase {

	use MockeryPHPUnitIntegration;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'esc_url_raw' )->alias( static fn ( $url ) => str_starts_with( (string) $url, 'https://' ) ? (string) $url : '' );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_without_site_pwa_the_helpers_are_not_available(): void {
		$this->assertFalse( AppDevice::available(), 'nobody answers the filter, so the default 0 stands' );
	}

	public function test_the_helpers_are_available_from_the_version_this_plugin_speaks(): void {
		Filters\expectApplied( 'site_pwa_device_api' )->once()->with( 0 )->andReturn( 1 );
		$this->assertTrue( AppDevice::available() );
	}

	public function test_a_version_below_the_contract_is_not_enough(): void {
		Filters\expectApplied( 'site_pwa_device_api' )->once()->andReturn( '0' );
		$this->assertFalse( AppDevice::available() );
	}

	public function test_request_fires_site_pwas_action(): void {
		Actions\expectDone( 'site_pwa_device' )->once()->withNoArgs();
		AppDevice::request();
	}

	public function test_the_assets_are_addresses_only(): void {
		Filters\expectApplied( 'site_pwa_device_assets' )->once()->with( array() )->andReturn(
			array(
				'css'  => 'https://example.com/device.min.css',
				'bad'  => 'ftp://example.com/device.js',
				'none' => '',
				'int'  => 7,
				'js'   => 'https://example.com/device.min.js',
			)
		);

		$this->assertSame( array( 'https://example.com/device.min.css', 'https://example.com/device.min.js' ), AppDevice::assets() );
	}

	public function test_an_answer_that_is_not_a_list_gives_none(): void {
		Filters\expectApplied( 'site_pwa_device_assets' )->once()->andReturn( 'https://example.com/device.min.js' );
		$this->assertSame( array(), AppDevice::assets() );
	}

	public function test_without_site_pwa_there_are_no_assets(): void {
		Functions\when( 'esc_url_raw' )->returnArg();
		$this->assertSame( array(), AppDevice::assets() );
	}
}
