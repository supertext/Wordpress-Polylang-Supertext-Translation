<?php
/**
 * @package Supertext_Polylang
 */

namespace Supertext\Polylang\Human_Translation;

defined( 'ABSPATH' ) || exit;

use Supertext\Polylang\Sdk\V2\WebhookEvent;
use Supertext\Polylang\Sdk\V2\WebhookEventTypes;

/**
 * Reviewed translation without WordPress: the file Supertext reviews, the webhook it
 * calls, and what an event means. Unit-tested on its own ({@see Reviews} does the rest).
 *
 * The file is the same HTML as a human-translation order ({@see Content}): one
 * `<div data-pll-id="…">` per translatable string. For reviewed translation several
 * posts go into one file (Supertext charges a minimum per order), so the id is the
 * base64 of `<post id>` + newline + the string's translation context.
 *
 * @since 1.1.0
 */
final class Review_File {
	/**
	 * The events the review webhook subscribes to.
	 *
	 * @var string[]
	 */
	const EVENT_TYPES = array( WebhookEventTypes::FUSED_FILE_COMPLETED, WebhookEventTypes::FUSED_FILE_FAILED );

	/**
	 * Longest briefing sent to Supertext.
	 *
	 * @var int
	 */
	const MAX_BRIEFING = 2000;

	/**
	 * The briefing of a quote with *Optimise your review* ticked, and of an order whose briefing
	 * field was left empty. A briefing is what orders Optimisation, and its price doesn't depend
	 * on the text, so the quote never sends what the user is typing.
	 */
	const OPTIMISE_BRIEFING = 'Please optimise the translation (style and fluency).';

	/**
	 * Renders the review file for several posts.
	 *
	 * @param array<int, array<int, array{context: string, singular: string}>> $posts Post id => entries ({@see Content::collect()}).
	 * @return string
	 */
	public static function render( array $posts ): string {
		$html = "<!DOCTYPE html>\n<html><head><meta charset=\"utf-8\"></head><body>\n";
		foreach ( $posts as $post_id => $entries ) {
			foreach ( $entries as $entry ) {
				$marker = base64_encode( (int) $post_id . "\n" . $entry['context'] );
				$html  .= '<div data-pll-id="' . htmlspecialchars( $marker, ENT_QUOTES, 'UTF-8' ) . '">' . $entry['singular'] . "</div>\n";
			}
		}

		return $html . '</body></html>';
	}

	/**
	 * Splits the parsed file (decoded id => translation, {@see Writeback::parse_html()})
	 * into one map per post; ids without a post are dropped.
	 *
	 * @param array<string, string> $map Decoded id => translated HTML.
	 * @return array<int, array<string, string>> Post id => (translation context => text).
	 */
	public static function split( array $map ): array {
		$posts = array();
		foreach ( $map as $id => $text ) {
			$parts = explode( "\n", (string) $id, 2 );
			if ( 2 !== count( $parts ) || ! ctype_digit( $parts[0] ) || '' === $parts[1] ) {
				continue;
			}
			$posts[ (int) $parts[0] ][ $parts[1] ] = (string) $text;
		}

		return $posts;
	}

	/**
	 * The briefing as Supertext takes it: trimmed, at most MAX_BRIEFING characters,
	 * null when empty (a briefing orders Optimisation, none Verification).
	 *
	 * @param string|null $briefing As entered.
	 * @return string|null
	 */
	public static function briefing( ?string $briefing ): ?string {
		$briefing = trim( (string) $briefing );

		return '' === $briefing ? null : mb_substr( $briefing, 0, self::MAX_BRIEFING );
	}

	/**
	 * Whether Supertext can call an address: https, a public host name or address
	 * (no localhost, private or reserved ranges, local-only top-level domains).
	 *
	 * @param string $url Address.
	 * @return bool
	 */
	public static function is_public_url( string $url ): bool {
		$parts = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- no WordPress needed here.
		if ( ! is_array( $parts ) || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) || empty( $parts['host'] ) ) {
			return false;
		}
		$host = strtolower( trim( (string) $parts['host'], '[]' ) );
		if ( '' === $host || 'localhost' === $host ) {
			return false;
		}
		if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
		}
		if ( ! str_contains( $host, '.' ) ) {
			return false;
		}
		foreach ( array( '.localhost', '.local', '.test', '.internal', '.lan', '.home.arpa', '.example', '.invalid' ) as $suffix ) {
			if ( str_ends_with( $host, $suffix ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * A short, non-reversible tag of the key a webhook was registered with.
	 *
	 * @param string $api_key The workspace key.
	 * @return string
	 */
	public static function key_tag( #[\SensitiveParameter] string $api_key ): string {
		return substr( hash( 'sha256', $api_key ), 0, 16 );
	}

	/**
	 * Whether the stored webhook registration still fits the address and key.
	 *
	 * @param array<string, mixed>|null $stored  Stored registration.
	 * @param string                    $url     Webhook address now.
	 * @param string                    $key_tag {@see key_tag()} of the key now.
	 * @return bool
	 */
	public static function is_current( ?array $stored, string $url, string $key_tag ): bool {
		return null !== $stored
			&& ( $stored['url'] ?? null ) === $url
			&& ( $stored['key'] ?? null ) === $key_tag
			&& is_string( $stored['id'] ?? null ) && '' !== $stored['id']
			&& is_string( $stored['secret'] ?? null ) && '' !== $stored['secret'];
	}

	/**
	 * The reviewed translation an event is about, or null (a test or another event).
	 *
	 * @param WebhookEvent $event Verified event.
	 * @return string|null
	 */
	public static function translation_id( WebhookEvent $event ): ?string {
		if ( ! in_array( $event->type, self::EVENT_TYPES, true ) ) {
			return null;
		}
		$id = $event->data['translation_id'] ?? null;

		return is_string( $id ) && 1 === preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $id ) ? $id : null;
	}

	/**
	 * Header names as Supertext sent them: WordPress's REST requests turn `webhook-id`
	 * into `webhook_id`.
	 *
	 * @param array<string, mixed> $headers Headers from WP_REST_Request::get_headers().
	 * @return array<string, string>
	 */
	public static function headers( array $headers ): array {
		$out = array();
		foreach ( $headers as $name => $value ) {
			$out[ str_replace( '_', '-', strtolower( (string) $name ) ) ] = is_array( $value ) ? (string) ( $value[0] ?? '' ) : (string) $value;
		}

		return $out;
	}
}
