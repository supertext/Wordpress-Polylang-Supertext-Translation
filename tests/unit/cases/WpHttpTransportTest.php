<?php
/**
 * @package Supertext_Polylang
 */

namespace Supertext\Polylang\Tests\Cases;

use Brain\Monkey\Functions;
use Supertext\Polylang\Machine_Translation\Wp_Http_Transport;
use Supertext\Polylang\Sdk\Http\HttpRequest;
use Supertext\Polylang\Tests\TestCase;

/**
 * Response headers come from WordPress' header dictionary, not from an (array) cast of it.
 */
class WpHttpTransportTest extends TestCase {
	public function test_headers_are_read_from_the_dictionary(): void {
		// Like WordPress' CaseInsensitiveDictionary: the headers sit in a protected property.
		$dictionary = new class() {
			protected $data = array(
				'retry-after'  => '2',
				'content-type' => 'application/json',
				'set-cookie'   => array( 'a=1', 'b=2' ),
			);
			public function getAll() {
				return $this->data;
			}
		};
		Functions\when( 'wp_remote_request' )->justReturn( array( 'response' => array( 'code' => 429 ) ) );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 429 );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( '{}' );
		Functions\when( 'wp_remote_retrieve_headers' )->justReturn( $dictionary );

		$response = ( new Wp_Http_Transport( 'key' ) )->send( new HttpRequest( 'GET', 'https://api.supertext.com/v1/features', array(), null, 10.0 ) );

		$this->assertSame( 429, $response->status );
		$this->assertSame( '2', $response->header( 'Retry-After' ) );
		$this->assertSame( 'a=1, b=2', $response->header( 'set-cookie' ) );
	}
}
