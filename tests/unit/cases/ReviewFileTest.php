<?php
/**
 * @package Supertext_Polylang
 */

namespace Supertext\Polylang\Tests\Cases;

use Supertext\Polylang\Human_Translation\Review_File;
use Supertext\Polylang\Human_Translation\Writeback;
use Supertext\Polylang\Sdk\V2\WebhookEvent;
use Supertext\Polylang\Tests\TestCase;

class ReviewFileTest extends TestCase {
	public function test_file_round_trips_per_post(): void {
		$html = Review_File::render(
			array(
				12 => array(
					array( 'context' => 'post_title', 'singular' => 'Winter collection' ),
					array( 'context' => 'post_content:0', 'singular' => '<b>Warm</b> & cosy' ),
				),
				7  => array( array( 'context' => 'post_title', 'singular' => 'Gift boxes' ) ),
			)
		);
		// Supertext returns the same file with the texts translated.
		$translated = str_replace( array( 'Winter collection', 'Warm', 'Gift boxes' ), array( 'Winterkollektion', 'Warm und', 'Geschenkboxen' ), $html );

		$posts = Review_File::split( Writeback::parse_html( $translated ) );

		$this->assertSame( array( 12, 7 ), array_keys( $posts ) );
		$this->assertSame( 'Winterkollektion', $posts[12]['post_title'] );
		$this->assertStringContainsString( '<b>Warm und</b>', $posts[12]['post_content:0'] );
		$this->assertSame( 'Geschenkboxen', $posts[7]['post_title'] );
	}

	public function test_split_drops_ids_without_a_post(): void {
		$this->assertSame(
			array( 3 => array( 'title' => 'x' ) ),
			Review_File::split( array( "3\ntitle" => 'x', 'title' => 'y', "a\ntitle" => 'z', "4\n" => 'w' ) )
		);
	}

	public function test_briefing(): void {
		$this->assertNull( Review_File::briefing( null ) );
		$this->assertNull( Review_File::briefing( "  \n " ) );
		$this->assertSame( 'Keep it short', Review_File::briefing( ' Keep it short ' ) );
		$this->assertSame( Review_File::MAX_BRIEFING, mb_strlen( (string) Review_File::briefing( str_repeat( 'ä', 3000 ) ) ) );
	}

	public function test_public_urls_only(): void {
		$this->assertTrue( Review_File::is_public_url( 'https://shop.example.com/wp-json/supertext/v1/review-webhook' ) );
		$this->assertFalse( Review_File::is_public_url( 'https://10.0.0.8/hook' ) );
		$this->assertFalse( Review_File::is_public_url( 'http://shop.example.com/hook' ) );
		$this->assertFalse( Review_File::is_public_url( 'https://localhost/hook' ) );
		$this->assertFalse( Review_File::is_public_url( 'https://192.168.1.4/hook' ) );
		$this->assertFalse( Review_File::is_public_url( 'https://wp.test/hook' ) );
		$this->assertFalse( Review_File::is_public_url( 'https://intranet/hook' ) );
	}

	public function test_registration_is_current(): void {
		$tag    = Review_File::key_tag( 'st_live_abc' );
		$stored = array( 'id' => 'wh_1', 'url' => 'https://a.example.com/h', 'key' => $tag, 'secret' => 'enc' );

		$this->assertSame( 16, strlen( $tag ) );
		$this->assertStringNotContainsString( 'abc', $tag );
		$this->assertTrue( Review_File::is_current( $stored, 'https://a.example.com/h', $tag ) );
		$this->assertFalse( Review_File::is_current( $stored, 'https://b.example.com/h', $tag ) );
		$this->assertFalse( Review_File::is_current( $stored, 'https://a.example.com/h', Review_File::key_tag( 'st_live_other' ) ) );
		$this->assertFalse( Review_File::is_current( null, 'https://a.example.com/h', $tag ) );
	}

	public function test_translation_id_of_an_event(): void {
		$done = new WebhookEvent( 'msg_1', 'translation.fused_file.completed', '1', array( 'translation_id' => 'tr_42' ) );
		$test = new WebhookEvent( 'msg_2', 'webhook.test', '1', array( 'translation_id' => 'tr_42' ) );
		$bad  = new WebhookEvent( 'msg_3', 'translation.fused_file.failed', '1', array( 'translation_id' => '../x' ) );

		$this->assertSame( 'tr_42', Review_File::translation_id( $done ) );
		$this->assertNull( Review_File::translation_id( $test ) );
		$this->assertNull( Review_File::translation_id( $bad ) );
	}

	public function test_headers_as_supertext_sent_them(): void {
		$this->assertSame(
			array( 'webhook-id' => 'msg_1', 'webhook-signature' => 'v1,abc', 'content-type' => 'application/json' ),
			Review_File::headers( array( 'webhook_id' => array( 'msg_1' ), 'WEBHOOK_SIGNATURE' => array( 'v1,abc' ), 'content_type' => 'application/json' ) )
		);
	}
}
