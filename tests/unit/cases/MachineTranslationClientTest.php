<?php
/**
 * @package Supertext_Polylang
 */

namespace WP_Syntex\Polylang_Pro\Modules\Machine_Translation\Clients {
	if ( ! interface_exists( Client_Interface::class ) ) {
		interface Client_Interface {
		}
	}
}

namespace WP_Syntex\Polylang_Pro\Modules\Machine_Translation\Services {
	if ( ! interface_exists( Service_Interface::class ) ) {
		interface Service_Interface {
		}
	}
}

namespace {
	if ( ! class_exists( 'PLL_Language' ) ) {
		class PLL_Language {
			public $slug;
			public $name;
			public $locale;

			public function __construct( string $slug, string $name, string $locale ) {
				$this->slug   = $slug;
				$this->name   = $name;
				$this->locale = $locale;
			}
		}
	}
}

namespace Supertext\Polylang\Tests\Cases {

	use Brain\Monkey\Functions;
	use Supertext\Polylang\Machine_Translation\Client;
	use Supertext\Polylang\Machine_Translation\Service;
	use Supertext\Polylang\Sdk\V1\SupertextException;
	use Supertext\Polylang\Sdk\V2\SupertextException as SupertextExceptionV2;
	use Supertext\Polylang\Tests\TestCase;

	/**
	 * AI client: languages without a Supertext code are refused before anything is sent.
	 */
	class MachineTranslationClientTest extends TestCase {
		public function test_unmapped_language_is_refused_without_a_request(): void {
			$called = false;
			Functions\when( 'wp_remote_request' )->alias(
				function () use ( &$called ) {
					$called = true;
					return array( 'response' => array( 'code' => 200 ), 'body' => '{}' );
				}
			);

			$client = new Client( array( 'api_key' => 'k' ) );
			$result = $client->translate_strings( array( 'Hello' ), new \PLL_Language( 'gsw', 'Schwiizerdütsch', 'gsw' ), new \PLL_Language( 'en', 'English', 'en_US' ) );

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'supertext_unsupported_language', $result->get_error_code() );
			$this->assertStringContainsString( 'Schwiizerdütsch (gsw)', $result->get_error_message() );
			$this->assertStringContainsString( 'Language mapping', $result->get_error_message() );
			$this->assertFalse( $called, 'nothing is sent to Supertext' );
		}

		public function test_mapping_resolves_the_target(): void {
			$language = new \PLL_Language( 'de', 'Deutsch (Sie)', 'de_DE_formal' );

			$this->assertSame( 'de-AT', Service::resolve_target( $language, array( 'de' => 'de-AT' ) ) );
			$this->assertSame( 'de-DE', Service::resolve_target( $language, array( 'de' => '' ) ), 'unmapped: the default of the locale without its variant' );
			$this->assertSame( 'de-CH', Service::resolve_target( new \PLL_Language( 'ch', 'Schweiz', 'de_CH' ), array() ) );

			$this->expectException( SupertextException::class );
			Service::resolve_target( new \PLL_Language( 'ie', 'English (Ireland)', 'en_IE' ), array( 'ie' => '' ) );
		}

		public function test_saved_options_keep_only_supertext_codes(): void {
			$value = array(
				'default_lang'                 => 'de',
				'machine_translation_services' => array(
					'supertext' => array(
						'api_key'    => 'k',
						'languages'  => array(
							'de' => 'de_ch',
							'en' => 'en-US',
							'es' => 'es-ES',
							'xx' => array( 'nope' ),
							'ie' => '',
						),
						'politeness' => array(
							'de' => 'more',
							'en' => 'more',
							'es' => 'sometimes',
							'ie' => 'less',
						),
						'review'     => array(
							'de' => '1',
							'en' => '0',
							'es' => true,
							'ie' => array( 'x' ),
						),
					),
				),
			);

			$clean    = Service::sanitize_saved_options( $value );
			$supertext = $clean['machine_translation_services']['supertext'];

			$this->assertSame( array( 'de' => 'de-CH', 'en' => 'en-US', 'es' => '', 'xx' => '', 'ie' => '' ), $supertext['languages'] );
			$this->assertSame( array( 'de' => 'more', 'en' => '', 'es' => '', 'ie' => 'less' ), $supertext['politeness'] );
			$this->assertSame( array( 'de' => true, 'en' => false, 'es' => true, 'ie' => false ), $supertext['review'] );
			$this->assertSame( 'k', $supertext['api_key'] );
			$this->assertSame( 'de', $clean['default_lang'] );
			$this->assertSame( 'other', Service::sanitize_saved_options( 'other' ) );
		}

		/**
		 * A fake Supertext API on wp_remote_request: records every call, echoes the uploaded
		 * document as its translation.
		 *
		 * @return array<int, array{method: string, url: string, agent: string}> The calls (by reference).
		 */
		private function fake_api(): array {
			$this->calls = array();
			$uploaded    = '';
			Functions\when( 'wp_remote_retrieve_headers' )->justReturn( array() );
			Functions\when( 'wp_remote_request' )->alias(
				function ( $url, $args ) use ( &$uploaded ) {
					$this->calls[] = array(
						'method' => (string) $args['method'],
						'url'    => (string) $url,
						'agent'  => (string) ( $args['headers']['User-Agent'] ?? '' ),
					);
					$body = '{}';
					if ( 'POST' === $args['method'] ) {
						preg_match( '#<!DOCTYPE.*</html>#si', (string) $args['body'], $m );
						$uploaded = $m[0] ?? '';
						$body     = '{"file_id":"f1"}';
					} elseif ( str_ends_with( (string) $url, '/status' ) ) {
						$body = '{"status":"done"}';
					} elseif ( str_ends_with( (string) $url, '/translation' ) ) {
						$body = $uploaded;
					}
					return array( 'response' => array( 'code' => 200 ), 'body' => $body );
				}
			);
			return $this->calls;
		}

		/** @var array<int, array{method: string, url: string, agent: string}> */
		private $calls = array();

		/**
		 * @param array<int, array{method: string, url: string, agent: string}> $calls
		 * @return array<string, list<string>> host => methods
		 */
		private static function by_host( array $calls ): array {
			$hosts = array();
			foreach ( $calls as $call ) {
				$hosts[ (string) parse_url( $call['url'], PHP_URL_HOST ) ][] = $call['method'];
			}
			return $hosts;
		}

		public function test_review_languages_go_through_the_review_service(): void {
			$this->fake_api();
			$client = new Client(
				array(
					'api_key'    => 'k',
					'endpoint'   => 'https://api.test/v1/',
					'review'     => array( 'de' => true, 'fr' => false ),
					'review_url' => 'https://review.test/v1/',
				)
			);
			$en = new \PLL_Language( 'en', 'English', 'en_US' );

			$de = $client->translate_strings( array( 'Hello' ), new \PLL_Language( 'de', 'Deutsch', 'de_CH' ), $en );
			$fr = $client->translate_strings( array( 'Hello' ), new \PLL_Language( 'fr', 'Français', 'fr_CH' ), $en );
			$it = $client->translate_strings( array( 'Hello' ), new \PLL_Language( 'it', 'Italiano', 'it_CH' ), $en );

			$this->assertSame( array( 'Hello' ), $de );
			$this->assertSame( array( 'Hello' ), $fr );
			$this->assertSame( array( 'Hello' ), $it );
			$hosts = self::by_host( $this->calls );
			$this->assertSame( array( 'POST', 'GET', 'GET', 'DELETE' ), $hosts['review.test'] ?? null, 'German: upload, status, download and delete through the review service' );
			$this->assertSame( array( 'POST', 'GET', 'GET', 'DELETE', 'POST', 'GET', 'GET', 'DELETE' ), $hosts['api.test'] ?? null, 'French (review off) and Italian (not set): directly to Supertext' );
			$this->assertStringStartsWith( 'https://review.test/v1/translate/ai/file', $this->calls[0]['url'] );
			$this->assertStringContainsString( 'supertext-wordpress-polylang/', $this->calls[0]['agent'], 'the plugin and its version in the User-Agent' );

			// The key check always goes directly to Supertext.
			$this->calls = array();
			$client->is_api_key_valid();
			$this->assertSame( array( 'api.test' ), array_keys( self::by_host( $this->calls ) ) );
		}

		public function test_empty_review_url_turns_review_off(): void {
			$this->fake_api();
			$de = new \PLL_Language( 'de', 'Deutsch', 'de_CH' );
			foreach ( array( '', 'https://api.test/v1' ) as $review_url ) {
				$client = new Client(
					array(
						'api_key'    => 'k',
						'endpoint'   => 'https://api.test/v1/',
						'review'     => array( 'de' => true ),
						'review_url' => $review_url,
					)
				);
				$this->assertSame( 'https://api.test/v1/', $client->route_for( $de ), var_export( $review_url, true ) );
			}
			$client->translate_strings( array( 'Hello' ), $de );
			$this->assertSame( array( 'api.test' ), array_keys( self::by_host( $this->calls ) ) );
		}

		public function test_the_default_is_supertexts_review_service(): void {
			putenv( 'SUPERTEXT_REVIEW_URL' );
			$this->assertSame( Client::REVIEW_URL, Client::review_url() );
			$this->assertSame( 'https://localizationreview-production.up.railway.app/v1/', Client::REVIEW_URL );
			$client = new Client( array( 'api_key' => 'k', 'review' => array( 'de' => true ) ) );
			$this->assertSame( Client::REVIEW_URL, $client->route_for( new \PLL_Language( 'de', 'Deutsch', 'de_CH' ) ) );
			$this->assertSame( Client::DEFAULT_ROUTE, $client->route_for( new \PLL_Language( 'fr', 'Français', 'fr_CH' ) ), 'review off by default' );

			putenv( 'SUPERTEXT_REVIEW_URL=' );
			try {
				$this->assertSame( '', Client::review_url(), 'SUPERTEXT_REVIEW_URL="" turns review off' );
				putenv( 'SUPERTEXT_REVIEW_URL=http://localhost:3000/v1/' );
				$this->assertSame( 'http://localhost:3000/v1/', Client::review_url() );
			} finally {
				putenv( 'SUPERTEXT_REVIEW_URL' );
			}
		}

		public function test_new_sdk_errors_have_messages(): void {
			$feature = Client::to_wp_error( new SupertextException( SupertextException::UNSUPPORTED_FEATURE, feature: 'politeness' ) );
			$this->assertSame( 'supertext_unsupported_feature', $feature->get_error_code() );
			$this->assertStringContainsString( 'politeness', $feature->get_error_message() );

			$auth = Client::to_wp_error( new SupertextException( SupertextException::AUTHENTICATION_FAILURE, status: 401 ) );
			$this->assertStringContainsString( 'https://www.supertext.com/person/en/account/signin', $auth->get_error_message() );
			$this->assertStringContainsString( 'https://www.supertext.com/en/integrations/api', $auth->get_error_message() );
		}

		public function test_classic_api_is_the_default(): void {
			$this->assertTrue( Client::is_classic( array() ), 'not saved yet: the Classic API' );
			$this->assertTrue( Client::is_classic( array( 'classic_api' => true ) ) );
			$this->assertTrue( Client::is_classic( array( 'classic_api' => '1' ) ) );
			$this->assertFalse( Client::is_classic( array( 'classic_api' => false ) ) );
			$this->assertFalse( Client::is_classic( array( 'classic_api' => '0' ) ) );
			$this->assertTrue( ( new Client( array( 'api_key' => 'k' ) ) )->uses_classic_api() );

			$value = array( 'machine_translation_services' => array( 'supertext' => array( 'classic_api' => '0' ) ) );
			$this->assertFalse( Service::sanitize_saved_options( $value )['machine_translation_services']['supertext']['classic_api'] );
			$value = array( 'machine_translation_services' => array( 'supertext' => array( 'classic_api' => '1' ) ) );
			$this->assertTrue( Service::sanitize_saved_options( $value )['machine_translation_services']['supertext']['classic_api'] );
		}

		public function test_unticked_classic_api_uses_the_platform_api(): void {
			$this->calls = array();
			$headers     = array();
			Functions\when( 'wp_remote_retrieve_headers' )->justReturn( array() );
			Functions\when( 'wp_remote_request' )->alias(
				function ( $url, $args ) use ( &$headers ) {
					$this->calls[] = array(
						'method' => (string) $args['method'],
						'url'    => (string) $url,
						'agent'  => (string) ( $args['headers']['User-Agent'] ?? '' ),
					);
					$headers = $args['headers'];
					$body    = '{}';
					if ( str_ends_with( (string) $url, 'translate/ai/text' ) ) {
						$sent = json_decode( (string) $args['body'], true );
						$body = (string) json_encode( array( 'translated_text' => array_map( static fn( $t ) => 'DE ' . $t, $sent['text'] ) ) );
					}
					return array( 'response' => array( 'code' => 200 ), 'body' => $body );
				}
			);
			putenv( 'SUPERTEXT_API_V2_URL' );
			$client = new Client(
				array(
					'api_key'     => 'Bearer st_live_k',
					'endpoint'    => 'https://api.staging.supertext.com/v1/',
					'classic_api' => false,
					'review'      => array( 'de' => true ),
					'review_url'  => 'https://review.test/v1/',
				)
			);
			$de = new \PLL_Language( 'de', 'Deutsch', 'de_CH' );

			$this->assertSame( Client::ENVIRONMENTS_V2['staging'], $client->route_for( $de ), 'no review service with the platform API; Staging has its own address' );
			$this->assertSame( array( 'DE Hello' ), $client->translate_strings( array( 'Hello' ), $de, new \PLL_Language( 'en', 'English', 'en_US' ) ) );
			$this->assertSame( array( 'POST' ), self::by_host( $this->calls )['api-platform.staging.supertext.com'] ?? null );
			$this->assertSame( 'https://api-platform.staging.supertext.com/v1/translate/ai/text', $this->calls[0]['url'] );
			$this->assertSame( 'Bearer st_live_k', $headers['Authorization'] ?? null, 'a pasted Bearer prefix is sent once' );

			$this->calls = array();
			$this->assertFalse( $client->is_api_key_valid()->has_errors() );
			$this->assertSame( 'GET', $this->calls[0]['method'] );
			$this->assertSame( 'https://api-platform.staging.supertext.com/v1/account', $this->calls[0]['url'] );
		}

		public function test_platform_api_errors_have_messages(): void {
			$credit = Client::to_wp_error_v2( new SupertextExceptionV2( SupertextExceptionV2::INSUFFICIENT_CREDIT, status: 402 ) );
			$this->assertSame( 'supertext_insufficient_credit', $credit->get_error_code() );

			$invalid = Client::to_wp_error_v2( new SupertextExceptionV2( SupertextExceptionV2::INVALID_REQUEST, status: 422, detail: 'bad target' ) );
			$this->assertSame( 'supertext_invalid_request', $invalid->get_error_code() );
			$this->assertStringEndsWith( ' — bad target', $invalid->get_error_message() );

			$auth = Client::to_wp_error_v2( new SupertextExceptionV2( SupertextExceptionV2::AUTHENTICATION_FAILURE, status: 401 ) );
			$this->assertSame( 'supertext_authentication_failure', $auth->get_error_code() );
			$this->assertStringContainsString( 'https://platform.supertext.com/en/settings/integrations', $auth->get_error_message(), 'platform API keys come from platform.supertext.com' );
			$this->assertStringContainsString( 'https://platform.supertext.com/en/signup', $auth->get_error_message() );
			$this->assertStringNotContainsString( 'supertext.com/en/integrations/api', $auth->get_error_message() );

			$this->assertSame( 'supertext_unexpected_status_code', Client::to_wp_error_v2( new SupertextExceptionV2( SupertextExceptionV2::CONFLICT, status: 409 ) )->get_error_code() );
		}
	}
}
