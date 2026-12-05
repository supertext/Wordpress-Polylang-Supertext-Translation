<?php
/**
 * @package Supertext_Polylang
 */

namespace Supertext\Polylang\Human_Translation;

defined( 'ABSPATH' ) || exit;

use PLL_Language;
use Supertext\Polylang\Admin\Settings;
use Supertext\Polylang\Machine_Translation\Client as MT_Client;
use Supertext\Polylang\Sdk\V2\SupertextException as SupertextExceptionV2;
use Supertext\Polylang\Sdk\V2\Webhooks;
use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Reviewed translation: the AI translation checked by a Supertext linguist
 * (Supertext's "fused" service on the platform API, API v2).
 *
 * Offered when Polylang's Supertext machine-translation service uses the platform
 * API (*Classic API* unticked, a workspace key), with the same key. Ordered from the
 * posts list (bulk action *Supertext Reviewed Translation*):
 *
 * 1. quote(): the selected posts' strings ({@see Content::collect()}) go into one
 *    HTML file per source language ({@see Review_File::render()}); Supertext quotes
 *    each (`translate/fused/file/quote`). The files wait in a transient under a token
 *    (1 hour, for the user who asked).
 * 2. place(): one order per file (`translate/fused/file`), one record per order in
 *    the `supertext_polylang_reviews` option, a lock per post and language
 *    (`_supertext_review_<lang>` post meta), then ensure_webhook().
 * 3. Supertext calls the review webhook (`/wp-json/supertext-polylang/v1/review-webhook`,
 *    Standard Webhooks signature checked with the stored secret) when a review is
 *    done; that schedules check() (WP-Cron). Without the webhook (a site Supertext
 *    can't reach), *Update status* on the Orders page runs check().
 * 4. check(): status → on completion the reviewed file is downloaded and written
 *    through {@see Writeback::save_map()}, the same path as human translation
 *    (once per order, overwriting the translation).
 *
 * A briefing orders Optimisation, none Verification; Supertext's API has no other
 * service switch. No polling: reviews take hours.
 *
 * @since 1.1.0
 */
final class Reviews {
	/** Records option (not autoloaded). */
	const OPTION = 'supertext_polylang_reviews';

	/** The webhook registration (id, address, key tag, encrypted secret). */
	const WEBHOOK_OPTION = 'supertext_polylang_review_webhook';

	/** Transient prefix of a quote waiting to be ordered. */
	const QUOTE_PREFIX = 'supertext_polylang_review_quote_';

	/** WP-Cron hook: check one review. */
	const CHECK_HOOK = 'supertext_polylang_check_review';

	/** REST route of the webhook (namespace {@see Callback::NS}). */
	const ROUTE = '/review-webhook';

	/** Post meta prefix: the open review of a post in a language. */
	const LOCK_META = '_supertext_review_';

	/** Who may order (ordering costs money, like human translation). */
	const CAPABILITY = 'edit_posts';

	/** At most this many posts per order. */
	const MAX_ITEMS = 50;

	const STATUS_ORDERING    = 'ordering';
	const STATUS_IN_PROGRESS = 'in_progress';
	const STATUS_COMPLETED   = 'completed';
	const STATUS_FAILED      = 'failed';

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'rest_api_init', array( self::class, 'register_route' ) );
		add_action( self::CHECK_HOOK, array( self::class, 'run_check' ) );
	}

	/**
	 * Registers the webhook route.
	 *
	 * @return void
	 */
	public static function register_route(): void {
		register_rest_route(
			Callback::NS,
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'handle_webhook' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Polylang's Supertext machine-translation options.
	 *
	 * @return array<string, mixed>
	 */
	private static function options(): array {
		if ( ! function_exists( 'PLL' ) || ! isset( PLL()->options ) ) {
			return array();
		}
		$options = PLL()->options['machine_translation_services']['supertext'] ?? array();

		return is_array( $options ) ? $options : array();
	}

	/**
	 * The AI translation client (its key, languages and politeness).
	 *
	 * @return MT_Client
	 */
	private static function client(): MT_Client {
		return new MT_Client( self::options() );
	}

	/**
	 * Whether reviewed translation can be ordered: the Supertext AI service uses the
	 * platform API with a key.
	 *
	 * @return bool
	 */
	public static function available(): bool {
		return function_exists( 'PLL' ) && self::client()->is_platform();
	}

	/**
	 * Gets a price for reviewed translations of posts into one language.
	 *
	 * @param int[]       $post_ids    Posts.
	 * @param string      $target_slug Polylang language slug.
	 * @param string|null $briefing    Briefing (Optimisation) or none (Verification).
	 * @param int         $user_id     Who asks (the token is theirs).
	 * @return array{token: string, price: float, currency: string, words: int, seconds: int, due: string, service: string, items: int, skipped: string[]}|WP_Error
	 */
	public static function quote( array $post_ids, string $target_slug, ?string $briefing, int $user_id ) {
		if ( ! self::available() ) {
			return new WP_Error( 'supertext_review_unavailable', __( 'Reviewed translation needs the Supertext AI service with the platform API: untick Classic API in its settings and enter a workspace key.', 'supertext-polylang' ) );
		}
		$post_ids = array_values( array_unique( array_filter( array_map( 'intval', $post_ids ) ) ) );
		if ( count( $post_ids ) > self::MAX_ITEMS ) {
			/* translators: %d: maximum number of posts */
			return new WP_Error( 'supertext_review_too_many', sprintf( __( 'Select at most %d posts for a reviewed translation.', 'supertext-polylang' ), self::MAX_ITEMS ) );
		}
		$model  = PLL()->model;
		$target = $model->get_language( $target_slug );
		if ( ! $target instanceof PLL_Language ) {
			return new WP_Error( 'supertext_review_language', __( 'Please select a target language.', 'supertext-polylang' ) );
		}
		$briefing = Review_File::briefing( $briefing );

		$groups  = array(); // source slug => [ 'language' => PLL_Language, 'posts' => [ id => entries ], 'items' => [ [post_id, title] ] ].
		$skipped = array();
		foreach ( $post_ids as $post_id ) {
			$post = get_post( $post_id );
			if ( ! $post instanceof WP_Post || ! current_user_can( 'edit_post', $post_id ) ) {
				continue;
			}
			$title  = get_the_title( $post );
			$source = $model->post->get_language( $post_id );
			if ( ! $source instanceof PLL_Language || $source->slug === $target->slug ) {
				/* translators: %s: post title */
				$skipped[] = sprintf( __( '%s: already in this language, skipped.', 'supertext-polylang' ), $title );
				continue;
			}
			if ( self::open_review( $post_id, $target->slug ) ) {
				/* translators: %s: post title */
				$skipped[] = sprintf( __( '%s: a reviewed translation is already on its way.', 'supertext-polylang' ), $title );
				continue;
			}
			$entries = Content::collect( $post, $target, $model );
			if ( array() === $entries ) {
				/* translators: %s: post title */
				$skipped[] = sprintf( __( '%s: nothing to translate.', 'supertext-polylang' ), $title );
				continue;
			}
			$groups[ $source->slug ]['language']        = $source;
			$groups[ $source->slug ]['posts'][ $post_id ] = $entries;
			$groups[ $source->slug ]['items'][]         = array( 'post_id' => $post_id, 'title' => $title );
		}
		if ( array() === $groups ) {
			return new WP_Error( 'supertext_review_nothing', array() !== $skipped ? implode( ' ', $skipped ) : __( 'Nothing to quote.', 'supertext-polylang' ) );
		}

		$client = self::client();
		$sdk    = $client->platform_sdk();
		$files  = array();
		$total  = array( 'price' => 0.0, 'currency' => '', 'words' => 0, 'seconds' => 0, 'service' => '' );
		foreach ( $groups as $source_slug => $group ) {
			$codes = $client->codes( $group['language'], $target );
			if ( is_wp_error( $codes ) ) {
				return $codes;
			}
			$document = Review_File::render( $group['posts'] );
			$filename = 'wordpress-' . $source_slug . '-' . $target->slug . '.html';
			try {
				$quote = $sdk->quoteFusedFile( $document, $filename, $codes['source'], $codes['target'], $codes['politeness'], $briefing );
			} catch ( SupertextExceptionV2 $e ) {
				return MT_Client::to_wp_error_v2( $e );
			}
			$currency = strtoupper( (string) array_key_first( $quote->prices ) );
			$price    = (float) ( array_values( $quote->prices )[0] ?? 0.0 );
			if ( '' !== $total['currency'] && $currency !== $total['currency'] ) {
				return new WP_Error( 'supertext_review_currency', __( 'Supertext quoted different currencies; order the languages separately.', 'supertext-polylang' ) );
			}
			$total['currency'] = $currency;
			$total['price']   += $price;
			$total['words']   += $quote->wordCount;
			$total['seconds']  = max( $total['seconds'], $quote->estimatedDurationSeconds );
			$total['service']  = $quote->serviceLabel;
			$files[]           = array(
				'source'     => $source_slug,
				'codes'      => $codes,
				'document'   => $document,
				'filename'   => $filename,
				'items'      => $group['items'],
				'price'      => $price,
				'currency'   => $currency,
				'words'      => $quote->wordCount,
				'seconds'    => $quote->estimatedDurationSeconds,
				'service'    => $quote->serviceLabel,
			);
		}

		$token = wp_generate_password( 32, false, false );
		set_transient(
			self::QUOTE_PREFIX . $token,
			array(
				'user_id'  => $user_id,
				'target'   => $target->slug,
				'briefing' => $briefing,
				'files'    => $files,
			),
			HOUR_IN_SECONDS
		);

		return array(
			'token'    => $token,
			'price'    => round( $total['price'], 2 ),
			'currency' => $total['currency'],
			'words'    => $total['words'],
			'seconds'  => $total['seconds'],
			'due'      => gmdate( 'c', time() + $total['seconds'] ),
			'service'  => $total['service'],
			'items'    => array_sum( array_map( static fn( $f ) => count( $f['items'] ), $files ) ),
			'skipped'  => $skipped,
		);
	}

	/**
	 * Places the quoted orders (one per source language).
	 *
	 * @param string      $token    The quote's token.
	 * @param int         $user_id  Who orders (must be who asked for the quote).
	 * @param string|null $briefing The final briefing text (only for a quote with a briefing).
	 * @return array{ordered: int, errors: string[]}|WP_Error
	 */
	public static function place( string $token, int $user_id, ?string $briefing = null ) {
		$quote = 1 === preg_match( '/^[A-Za-z0-9]{32}$/', $token ) ? get_transient( self::QUOTE_PREFIX . $token ) : false;
		if ( ! is_array( $quote ) || (int) $quote['user_id'] !== $user_id ) {
			return new WP_Error( 'supertext_review_quote', __( 'The price is no longer valid. Get a new price.', 'supertext-polylang' ) );
		}
		// One order per quote: a second submit must not order again.
		delete_transient( self::QUOTE_PREFIX . $token );

		// The price depends on whether there is a briefing, not on its text.
		$final = Review_File::briefing( $briefing );
		$brief = null !== $quote['briefing'] ? ( $final ?? $quote['briefing'] ) : null;

		$sdk     = self::client()->platform_sdk();
		$ordered = 0;
		$errors  = array();
		foreach ( $quote['files'] as $file ) {
			$id     = wp_generate_uuid4();
			$record = array(
				'id'             => $id,
				'translation_id' => '',
				'source'         => (string) $file['source'],
				'target'         => (string) $quote['target'],
				'posts'          => array_map( static fn( $item ) => array( 'post_id' => (int) $item['post_id'], 'title' => (string) $item['title'], 'written' => false ), $file['items'] ),
				'service'        => (string) $file['service'],
				'briefing'       => $brief,
				'price'          => (float) $file['price'],
				'currency'       => (string) $file['currency'],
				'words'          => (int) $file['words'],
				'status'         => self::STATUS_ORDERING,
				'due'            => '',
				'created_at'     => gmdate( 'c' ),
				'user_id'        => $user_id,
				'error'          => '',
			);
			self::save( $record );
			foreach ( $record['posts'] as $post ) {
				update_post_meta( $post['post_id'], self::LOCK_META . $record['target'], $id );
			}
			try {
				$order = $sdk->orderFusedFile( (string) $file['document'], (string) $file['filename'], $file['codes']['source'], $file['codes']['target'], $file['codes']['politeness'], $brief );
				$record['translation_id'] = $order->translationId;
				$record['service']        = '' !== $order->serviceLabel ? $order->serviceLabel : $record['service'];
				$record['status']         = self::STATUS_IN_PROGRESS;
				$record['due']            = gmdate( 'c', time() + max( 0, (int) $file['seconds'] ) );
				$ordered                 += count( $record['posts'] );
			} catch ( SupertextExceptionV2 $e ) {
				$record['status'] = self::STATUS_FAILED;
				$record['error']  = MT_Client::to_wp_error_v2( $e )->get_error_message();
				$errors[]         = $record['error'];
				self::unlock( $record );
			}
			self::save( $record );
		}
		if ( $ordered > 0 ) {
			self::ensure_webhook();
		}

		return array( 'ordered' => $ordered, 'errors' => $errors );
	}

	/**
	 * Whether a post has a review on its way into a language.
	 *
	 * @param int    $post_id Post.
	 * @param string $slug    Language slug.
	 * @return bool
	 */
	public static function open_review( int $post_id, string $slug ): bool {
		$id     = (string) get_post_meta( $post_id, self::LOCK_META . $slug, true );
		$record = '' !== $id ? self::get( $id ) : null;
		if ( null === $record || in_array( $record['status'], array( self::STATUS_FAILED, self::STATUS_COMPLETED ), true ) && ! empty( $record['written_at'] ) ) {
			if ( '' !== $id ) {
				delete_post_meta( $post_id, self::LOCK_META . $slug );
			}
			return false;
		}

		return self::STATUS_FAILED !== $record['status'];
	}

	/**
	 * The webhook's address.
	 *
	 * @return string
	 */
	public static function webhook_url(): string {
		return rest_url( Callback::NS . self::ROUTE );
	}

	/**
	 * Registers Supertext's webhook for reviewed translations once per site address
	 * and key, so a delivered review is written within seconds. Only for public https
	 * addresses; never fails an order (*Update status* is the fallback).
	 *
	 * @return void
	 */
	public static function ensure_webhook(): void {
		$url    = self::webhook_url();
		$client = self::client();
		if ( ! Review_File::is_public_url( $url ) || ! $client->is_platform() ) {
			return;
		}
		$tag    = Review_File::key_tag( (string) ( self::options()['api_key'] ?? '' ) );
		$stored = get_option( self::WEBHOOK_OPTION, null );
		$stored = is_array( $stored ) ? $stored : null;
		if ( Review_File::is_current( $stored, $url, $tag ) && null !== self::decrypt( (string) $stored['secret'] ) ) {
			return;
		}
		$sdk = $client->platform_sdk();
		try {
			if ( null !== $stored && is_string( $stored['id'] ?? null ) && ( $stored['key'] ?? null ) === $tag ) {
				try {
					$sdk->deleteWebhook( $stored['id'] ); // The old address, same workspace.
				} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- gone already.
				}
			}
			$webhook = $sdk->createWebhook( $url, Review_File::EVENT_TYPES, 'Supertext for Polylang: reviewed translations' );
			if ( null === $webhook->secret || '' === $webhook->secret ) {
				return;
			}
			update_option(
				self::WEBHOOK_OPTION,
				array(
					'id'     => $webhook->id,
					'url'    => $url,
					'key'    => $tag,
					'secret' => self::encrypt( $webhook->secret ),
				),
				false
			);
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
				error_log( 'Supertext: webhook for reviewed translations not registered: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			}
		}
	}

	/**
	 * Supertext's webhook call: verifies the signature and schedules a check of the
	 * review it names. Nothing from the call itself is written.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response
	 */
	public static function handle_webhook( WP_REST_Request $request ): WP_REST_Response {
		$stored = get_option( self::WEBHOOK_OPTION, null );
		$secret = is_array( $stored ) && is_string( $stored['secret'] ?? null ) ? self::decrypt( $stored['secret'] ) : null;
		if ( null === $secret ) {
			return new WP_REST_Response( array( 'ok' => false ), 404 );
		}
		try {
			$event = Webhooks::verify( $secret, Review_File::headers( $request->get_headers() ), $request->get_body() );
		} catch ( \Throwable $e ) {
			return new WP_REST_Response( array( 'ok' => false ), 401 );
		}
		$translation_id = Review_File::translation_id( $event );
		if ( null !== $translation_id ) {
			foreach ( self::all() as $record ) {
				if ( $record['translation_id'] === $translation_id && self::STATUS_IN_PROGRESS === $record['status'] ) {
					wp_schedule_single_event( time(), self::CHECK_HOOK, array( $record['id'] ) );
					if ( function_exists( 'spawn_cron' ) ) {
						spawn_cron();
					}
				}
			}
		}

		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/**
	 * WP-Cron: checks one review.
	 *
	 * @param string $id Record id.
	 * @return void
	 */
	public static function run_check( $id ): void {
		$record = self::get( (string) $id );
		if ( null !== $record ) {
			self::check( $record );
		}
	}

	/**
	 * Asks Supertext where a review has got to and writes a delivered one (once).
	 *
	 * @param array<string, mixed> $record Record.
	 * @return array<string, mixed>|WP_Error The record afterwards.
	 */
	public static function check( array $record ) {
		if ( '' === $record['translation_id'] || ! empty( $record['written_at'] ) || self::STATUS_FAILED === $record['status'] ) {
			return $record;
		}
		$sdk = self::client()->platform_sdk();
		try {
			$status               = $sdk->getFusedFileStatus( (string) $record['translation_id'] );
			$record['checked_at'] = gmdate( 'c' );
			if ( self::STATUS_FAILED === $status->status ) {
				$record['status'] = self::STATUS_FAILED;
				$record['error']  = null !== $status->error && '' !== $status->error ? mb_substr( $status->error, 0, 2000 ) : __( 'Supertext could not complete the review.', 'supertext-polylang' );
				self::unlock( $record );
			} elseif ( self::STATUS_COMPLETED === $status->status ) {
				$file = $sdk->downloadFusedFile( (string) $record['translation_id'] );
				if ( null !== $file ) {
					$record['status'] = self::STATUS_COMPLETED;
					$record           = self::write_back( $record, $file->content );
				}
			}
		} catch ( SupertextExceptionV2 $e ) {
			self::save( $record );
			return MT_Client::to_wp_error_v2( $e );
		}
		self::save( $record );

		return $record;
	}

	/**
	 * Writes a delivered review into the posts' translations.
	 *
	 * @param array<string, mixed> $record  Record.
	 * @param string               $content The reviewed HTML file.
	 * @return array<string, mixed> The record afterwards.
	 */
	public static function write_back( array $record, string $content ): array {
		if ( ! function_exists( 'PLL' ) ) {
			return $record;
		}
		$model  = PLL()->model;
		$target = $model->get_language( (string) $record['target'] );
		$posts  = Review_File::split( Writeback::parse_html( $content ) );
		$errors = array();
		foreach ( $record['posts'] as $i => $item ) {
			$post = get_post( (int) $item['post_id'] );
			if ( ! $post instanceof WP_Post || ! $target ) {
				continue;
			}
			if ( empty( $posts[ $post->ID ] ) ) {
				/* translators: %s: post title */
				$errors[] = sprintf( __( '%s: not in the reviewed file.', 'supertext-polylang' ), (string) $item['title'] );
				continue;
			}
			$saved = Writeback::save_map( $post, $target, $posts[ $post->ID ] );
			if ( array() !== $saved['errors'] ) {
				$errors[] = (string) $item['title'] . ': ' . implode( ' ', $saved['errors'] );
				continue;
			}
			if ( 'publish' === Settings::writeback_status() ) {
				$tr_id = (int) $model->post->get_translation( $post->ID, $target->slug );
				if ( $tr_id ) {
					wp_update_post( array( 'ID' => $tr_id, 'post_status' => 'publish' ) );
				}
			}
			$record['posts'][ $i ]['written'] = true;
		}
		$record['written_at'] = gmdate( 'c' );
		$record['error']      = implode( ' ', $errors );
		self::unlock( $record );

		return $record;
	}

	/**
	 * Removes the posts' locks of a record.
	 *
	 * @param array<string, mixed> $record Record.
	 * @return void
	 */
	private static function unlock( array $record ): void {
		foreach ( $record['posts'] as $post ) {
			if ( (string) get_post_meta( (int) $post['post_id'], self::LOCK_META . $record['target'], true ) === $record['id'] ) {
				delete_post_meta( (int) $post['post_id'], self::LOCK_META . $record['target'] );
			}
		}
	}

	/**
	 * All records, newest first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function all(): array {
		$records = get_option( self::OPTION, array() );
		$records = is_array( $records ) ? array_values( array_filter( $records, 'is_array' ) ) : array();
		usort( $records, static fn( $a, $b ) => strcmp( (string) ( $b['created_at'] ?? '' ), (string) ( $a['created_at'] ?? '' ) ) );

		return $records;
	}

	/**
	 * One record.
	 *
	 * @param string $id Record id.
	 * @return array<string, mixed>|null
	 */
	public static function get( string $id ): ?array {
		$records = get_option( self::OPTION, array() );

		return is_array( $records ) && is_array( $records[ $id ] ?? null ) ? $records[ $id ] : null;
	}

	/**
	 * Saves a record.
	 *
	 * @param array<string, mixed> $record Record.
	 * @return void
	 */
	private static function save( array $record ): void {
		$records                  = get_option( self::OPTION, array() );
		$records                  = is_array( $records ) ? $records : array();
		$records[ $record['id'] ] = $record;
		update_option( self::OPTION, $records, false );
	}

	/**
	 * Encrypts the webhook secret with a key derived from the site's salts.
	 *
	 * @param string $secret Secret.
	 * @return string
	 */
	private static function encrypt( #[\SensitiveParameter] string $secret ): string {
		$iv     = random_bytes( 12 );
		$tag    = '';
		$cipher = openssl_encrypt( $secret, 'aes-256-gcm', self::secret_key(), OPENSSL_RAW_DATA, $iv, $tag );

		return false === $cipher ? '' : base64_encode( $iv . $tag . $cipher );
	}

	/**
	 * Decrypts the webhook secret (null when the salts changed or it's missing).
	 *
	 * @param string $stored Stored value.
	 * @return string|null
	 */
	private static function decrypt( string $stored ): ?string {
		$raw = base64_decode( $stored, true );
		if ( false === $raw || strlen( $raw ) <= 28 ) {
			return null;
		}
		$plain = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', self::secret_key(), OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
		if ( false === $plain ) {
			return null;
		}

		return '' === $plain ? null : $plain;
	}

	/**
	 * The encryption key.
	 *
	 * @return string
	 */
	private static function secret_key(): string {
		return hash( 'sha256', wp_salt( 'auth' ) . 'supertext-review-webhook', true );
	}
}
