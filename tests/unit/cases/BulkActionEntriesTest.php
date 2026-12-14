<?php
/**
 * @package Supertext_Polylang
 */

namespace Supertext\Polylang\Tests\Cases;

use Brain\Monkey\Functions;
use Supertext\Polylang\Admin\Bulk_Actions;
use Supertext\Polylang\Admin\Settings;
use Supertext\Polylang\Tests\TestCase;

/**
 * The Supertext bulk actions appear only when their key is set.
 */
class BulkActionEntriesTest extends TestCase {
	/**
	 * The bulk actions for the given stored settings.
	 *
	 * Polylang's options carry the Supertext service (AI key, Classic API) as $service.
	 *
	 * @param array<string, mixed> $human   Professional-order settings.
	 * @param array<string, mixed> $service Polylang's Supertext service options.
	 * @return string[]
	 */
	private function entries( array $human, array $service = array() ): array {
		Functions\when( 'get_option' )->alias(
			static function ( $name, $fallback = false ) use ( $human, $service ) {
				if ( 'polylang' === $name ) {
					return array( 'machine_translation_services' => array( 'supertext' => $service ) );
				}
				return Settings::OPTION === $name ? $human : $fallback;
			}
		);
		Functions\when( 'current_user_can' )->justReturn( true );

		return array_keys( Bulk_Actions::add_bulk_actions( array( 'edit' => 'Edit' ) ) );
	}

	public function test_no_keys_no_supertext_entries(): void {
		$this->assertSame( array( 'edit' ), $this->entries( array() ) );
	}

	public function test_order_credentials_add_only_human_translation(): void {
		$this->assertSame(
			array( 'edit', Bulk_Actions::ACTION_HUMAN ),
			$this->entries( array( 'human_email' => 'me@example.com', 'human_api_key' => 'order-key' ) )
		);
	}

	public function test_platform_api_hides_human_translation(): void {
		$this->assertSame(
			array( 'edit', Bulk_Actions::ACTION_AI ),
			$this->entries( array( 'human_email' => 'me@example.com', 'human_api_key' => 'order-key' ), array( 'api_key' => 'st_live_k', 'classic_api' => false ) )
		);
	}
}
