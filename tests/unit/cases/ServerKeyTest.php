<?php
/**
 * @package Supertext_Polylang
 */

namespace Supertext\Polylang\Tests\Cases;

use Supertext\Polylang\Machine_Translation\Client;
use Supertext\Polylang\Tests\TestCase;

/**
 * The server variables an empty API key field falls back to, per API and environment
 * (same as the Craft CMS plugin), and the platform API's address per environment.
 */
class ServerKeyTest extends TestCase {
	private const VARS = array( 'SUPERTEXT_API_KEY', 'SUPERTEXT_API_KEY_V2', 'SUPERTEXT_API_KEY_V2_STAGING', 'SUPERTEXT_AI_ENVIRONMENT', 'SUPERTEXT_API_V2_URL' );

	protected function tearDown(): void {
		foreach ( self::VARS as $name ) {
			putenv( $name );
		}
		parent::tearDown();
	}

	private function env( array $values ): void {
		foreach ( $values as $name => $value ) {
			putenv( $name . '=' . $value );
		}
	}

	public function test_classic_api_reads_supertext_api_key(): void {
		$this->env( array( 'SUPERTEXT_API_KEY' => 'classic', 'SUPERTEXT_API_KEY_V2' => 'st_live_v2' ) );

		$this->assertSame( array( 'name' => 'SUPERTEXT_API_KEY', 'key' => 'classic' ), Client::server_key( array( 'classic_api' => true ) ) );
	}

	public function test_platform_api_reads_the_v2_key_then_falls_back_to_the_classic_one(): void {
		$this->env( array( 'SUPERTEXT_API_KEY' => 'classic', 'SUPERTEXT_API_KEY_V2' => 'st_live_v2', 'SUPERTEXT_API_KEY_V2_STAGING' => 'st_live_staging' ) );
		$this->assertSame( 'SUPERTEXT_API_KEY_V2', Client::server_key( array( 'classic_api' => false ) )['name'] );

		putenv( 'SUPERTEXT_API_KEY_V2' );
		$this->assertSame( 'SUPERTEXT_API_KEY', Client::server_key( array( 'classic_api' => false ) )['name'] );
	}

	public function test_staging_reads_the_staging_key_first(): void {
		$this->env( array( 'SUPERTEXT_API_KEY_V2' => 'st_live_v2', 'SUPERTEXT_API_KEY_V2_STAGING' => 'st_live_staging' ) );
		$staging = array( 'classic_api' => false, 'endpoint' => Client::ENVIRONMENTS['staging'] );

		$this->assertSame( array( 'name' => 'SUPERTEXT_API_KEY_V2_STAGING', 'key' => 'st_live_staging' ), Client::server_key( $staging ) );
		$this->assertSame( 'https://api-platform.staging.supertext.com/v1/', Client::v2_url( Client::environment_name( $staging ) ) );
	}

	public function test_the_server_environment_wins_over_the_setting(): void {
		$this->env( array( 'SUPERTEXT_AI_ENVIRONMENT' => 'staging', 'SUPERTEXT_API_KEY_V2_STAGING' => 'st_live_staging' ) );

		$this->assertSame( 'staging', Client::environment_name( array( 'endpoint' => Client::ENVIRONMENTS['live'] ) ) );
		$this->assertSame( 'st_live_staging', Client::server_key( array( 'classic_api' => false ) )['key'] );
	}

	public function test_an_explicit_platform_address_wins(): void {
		$this->env( array( 'SUPERTEXT_API_V2_URL' => 'http://stand-in.test/v1' ) );

		$this->assertSame( 'http://stand-in.test/v1/', Client::v2_url( 'staging' ) );
		putenv( 'SUPERTEXT_API_V2_URL' );
		$this->assertSame( 'https://api-platform.supertext.com/v1/', Client::v2_url() );
	}
}
