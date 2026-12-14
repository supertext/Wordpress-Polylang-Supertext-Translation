<?php
/**
 * @package Supertext_Polylang
 */

namespace Supertext\Polylang\Machine_Translation;

defined( 'ABSPATH' ) || exit;

use PLL_Language;
use PLL_Model;
use Supertext\Polylang\Sdk\V1\SupertextException;
use WP_Syntex\Polylang_Pro\Modules\Machine_Translation\Clients\Client_Interface;
use WP_Syntex\Polylang_Pro\Modules\Machine_Translation\Services\Service_Interface;
use WP_Syntex\Polylang_Pro\Modules\Machine_Translation\Settings\Settings_Interface;

/**
 * Machine translation service: Supertext.
 *
 * Implements Polylang Pro's `Service_Interface` so Supertext appears as a
 * first-class MT service alongside DeepL. The heavy lifting happens in {@see Client}.
 *
 * @since 0.1.0
 */
class Service implements Service_Interface {
	/**
	 * Service's options (api_key, endpoint).
	 *
	 * @var array
	 */
	private $service_options;

	/**
	 * Polylang's model.
	 *
	 * @var PLL_Model
	 */
	private $model;

	/**
	 * Constructor.
	 *
	 * Polylang builds the service with `$options['machine_translation_services']['supertext']`,
	 * which may be missing (and thus `null`) until the option has been saved once — so
	 * we accept any value and coerce to an array rather than type-hinting `array`.
	 *
	 * @param mixed     $options Service's options (array, or null/missing before first save).
	 * @param PLL_Model $model   Polylang's model.
	 */
	public function __construct( $options, PLL_Model $model ) {
		$this->service_options = array_merge(
			array(
				'api_key'     => '',
				'classic_api' => true,
				'endpoint'    => '',
				'languages'  => array(),
				'politeness' => array(),
				'review'     => array(),
			),
			is_array( $options ) ? $options : array()
		);
		$this->model = $model;
	}

	/**
	 * Tells if the service is active (selected & configured).
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		// A key in the settings, or one from the server (SUPERTEXT_API_KEY, SUPERTEXT_API_KEY_V2, …).
		return ! empty( $this->service_options['api_key'] ) || '' !== Client::server_key( $this->service_options )['key'];
	}

	/**
	 * Returns a unique identifier of the service.
	 *
	 * @return string
	 *
	 * @phpstan-return non-falsy-string
	 */
	public static function get_slug(): string {
		return 'supertext';
	}

	/**
	 * Returns the name of the service.
	 *
	 * @return string
	 */
	public function get_name(): string {
		return 'Supertext';
	}

	/**
	 * Returns the svg properties of the service's logo.
	 *
	 * @return string[]
	 */
	public function get_icon_properties(): array {
		// Simple rounded-square "S" mark — replace with the official Supertext logo path.
		return array(
			'width'   => '20',
			'height'  => '20',
			'xmlns'   => 'http://www.w3.org/2000/svg',
			'viewBox' => '0 0 20 20',
			// The block editor renders this as a single monochrome <path>. We tag the
			// <svg> so our editor CSS can paint the real (full-colour) logo over it as a
			// background; the path below is the graceful fallback if that CSS is absent.
			'className' => 'supertext-mt-icon',
			'path_d'  => 'M4 2.5h12A1.5 1.5 0 0 1 17.5 4v12A1.5 1.5 0 0 1 16 17.5H4A1.5 1.5 0 0 1 2.5 16V4A1.5 1.5 0 0 1 4 2.5Zm8.7 4.2c-.7-.5-1.6-.8-2.7-.8-1.9 0-3.2 1-3.2 2.5 0 1.4 1 2 2.7 2.4 1.3.3 1.7.5 1.7 1 0 .5-.5.8-1.3.8-.9 0-1.7-.4-2.3-1l-1.1 1.3c.8.8 2 1.3 3.3 1.3 2 0 3.4-1 3.4-2.6 0-1.5-1.1-2.1-2.8-2.5-1.2-.3-1.6-.4-1.6-.9 0-.4.4-.7 1.1-.7.8 0 1.5.3 2 .8l1.1-1.3Z',
		);
	}

	/**
	 * Returns the service's logo.
	 *
	 * Uses the Supertext PNG logo (rendered raw by Polylang's metabox button and
	 * settings). The block-editor sidebar builds its icon from
	 * {@see get_icon_properties()} instead, where a raster can't be used — it falls
	 * back to the SVG mark there.
	 *
	 * @return string
	 */
	public function get_icon(): string {
		$src = defined( 'SUPERTEXT_POLYLANG_FILE' )
			? plugins_url( 'assets/icon-v2-128.png', SUPERTEXT_POLYLANG_FILE )
			: '';

		if ( '' === $src ) {
			// Fallback to the vector mark if the plugin constant is unavailable.
			$p = $this->get_icon_properties();
			return sprintf(
				'<svg width="%s" height="%s" xmlns="%s" viewBox="%s"><path d="%s"/></svg>',
				$p['width'],
				$p['height'],
				$p['xmlns'],
				$p['viewBox'],
				$p['path_d']
			);
		}

		return sprintf(
			'<img src="%s" width="20" height="20" alt="%s" style="display:inline-block;vertical-align:middle;border-radius:3px;" />',
			esc_url( $src ),
			esc_attr( $this->get_name() )
		);
	}

	/**
	 * Returns the client that performs the translation.
	 *
	 * @return Client_Interface
	 */
	public function get_client(): Client_Interface {
		return new Client( $this->service_options );
	}

	/**
	 * Returns the object that prints the settings form.
	 *
	 * @param string $input_base_name Base of the name attribute used by the inputs.
	 * @return Settings_Interface
	 *
	 * @phpstan-param non-falsy-string $input_base_name
	 */
	public function get_settings( string $input_base_name ): Settings_Interface {
		return new Settings( $input_base_name, $this->service_options, $this, $this->model );
	}

	/**
	 * Returns the schema of the service's stored options.
	 *
	 * @return array
	 */
	public static function get_option_schema(): array {
		return array(
			'api_key'   => array(
				'type' => 'string',
			),
			'classic_api' => array(
				// The Classic API (API v1, default) or, when false, Supertext's platform API (API v2).
				'type' => 'boolean',
			),
			'endpoint'  => array(
				'type' => 'string',
			),
			'languages'  => array(
				'type'                 => 'object',
				// Map of Polylang language slug => Supertext language code ('' = the suggestion: exact match or default).
				'additionalProperties' => array(
					'type' => 'string',
				),
			),
			'politeness' => array(
				'type'                 => 'object',
				// Map of Polylang language slug => `more` (formal), `less` (informal) or '' (automatic).
				'additionalProperties' => array(
					'type' => 'string',
				),
			),
			'review'     => array(
				'type'                 => 'object',
				// Map of Polylang language slug => Translation review on (translations into it go through the review service).
				'additionalProperties' => array(
					'type' => 'boolean',
				),
			),
		);
	}

	/**
	 * The Supertext target code for a Polylang language: the settings' mapping
	 * (`$mapping[ slug ]`, the language's drop-down), else an exact match of the
	 * language's locale (`de_CH` → `de-CH`), else the SDK's default (`de` → `de-DE`,
	 * `es_ES` → `es`), else that of the locale without its formal/informal variant
	 * (`de_DE_formal` → `de-DE`), see {@see Language_Codes}. The
	 * `supertext_polylang_language_code` filter can set or change the code (it wins
	 * over the drop-down); '' means "not supported".
	 *
	 * @param PLL_Language          $language The language.
	 * @param array<string, string> $mapping  The settings' mapping: Polylang slug => Supertext code.
	 * @return string
	 * @throws SupertextException `unsupported_language` (nothing is sent) when there is no code.
	 */
	public static function resolve_target( PLL_Language $language, array $mapping ): string {
		$mapped = (string) ( $mapping[ $language->slug ] ?? '' );
		$code   = Language_Codes::resolve( $language->locale, '' !== trim( $mapped ) ? array( $language->locale => $mapped ) : array() ) ?? '';

		/**
		 * Filters the Supertext target code of a Polylang language.
		 *
		 * @param string       $code     The mapped, matching or default code, '' when the language has none.
		 * @param PLL_Language $language The language.
		 */
		$code = trim( (string) apply_filters( 'supertext_polylang_language_code', $code, $language ) );
		if ( '' === $code ) {
			throw new SupertextException( SupertextException::UNSUPPORTED_LANGUAGE, targetLang: $language->locale );
		}

		return $code;
	}

	/**
	 * Keeps only valid language settings when Polylang saves its options
	 * (`pre_update_option_polylang`): a Supertext language must be one of
	 * Supertext's targets (stored in Supertext's spelling, anything else becomes
	 * '' = the suggestion), formality only `more`/`less` and only for a target
	 * that offers it, Translation review a boolean per language, *Classic API* a boolean.
	 *
	 * @param mixed $value The new value of the `polylang` option.
	 * @return mixed
	 */
	public static function sanitize_saved_options( $value ) {
		if ( ! is_array( $value ) || ! isset( $value['machine_translation_services'][ self::get_slug() ] ) || ! is_array( $value['machine_translation_services'][ self::get_slug() ] ) ) {
			return $value;
		}
		$options    = $value['machine_translation_services'][ self::get_slug() ];
		$languages  = isset( $options['languages'] ) && is_array( $options['languages'] ) ? $options['languages'] : array();
		$politeness = isset( $options['politeness'] ) && is_array( $options['politeness'] ) ? $options['politeness'] : array();

		$clean_languages = array();
		foreach ( $languages as $slug => $code ) {
			$clean_languages[ (string) $slug ] = is_string( $code ) ? ( Language_Codes::known_target( $code ) ?? '' ) : '';
		}
		$clean_politeness = array();
		foreach ( $politeness as $slug => $setting ) {
			$target = $clean_languages[ (string) $slug ] ?? '';
			$ok     = in_array( $setting, array( 'more', 'less' ), true ) && ( '' === $target || Language_Codes::supports_politeness( $target ) );

			$clean_politeness[ (string) $slug ] = $ok ? $setting : '';
		}

		$review       = isset( $options['review'] ) && is_array( $options['review'] ) ? $options['review'] : array();
		$clean_review = array();
		foreach ( $review as $slug => $on ) {
			$clean_review[ (string) $slug ] = true === $on || 1 === $on || ( is_string( $on ) && in_array( strtolower( $on ), array( '1', 'true', 'on', 'yes' ), true ) );
		}

		$options['languages']  = $clean_languages;
		$options['politeness'] = $clean_politeness;
		$options['review']     = $clean_review;
		if ( array_key_exists( 'classic_api', $options ) ) {
			$classic                = $options['classic_api'];
			$options['classic_api'] = true === $classic || 1 === $classic || ( is_string( $classic ) && in_array( strtolower( $classic ), array( '1', 'true', 'on', 'yes' ), true ) );
		}

		$value['machine_translation_services'][ self::get_slug() ] = $options;

		return $value;
	}
}
