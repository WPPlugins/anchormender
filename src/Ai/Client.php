<?php
/**
 * AI client.
 *
 * @package Anchormender
 */

namespace Anchormender\Ai;

use Anchormender\Services\Crypto;
use Anchormender\Services\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Completion through the WordPress AI Client (WordPress 7.0+), or with the site owner's own key
 * for OpenAI, Anthropic, Gemini or an OpenAI-compatible endpoint.
 */
class Client {

	/**
	 * Provider value meaning "the AI provider connected under Settings → Connectors".
	 */
	const CORE = 'wordpress';

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param Settings|null $settings Settings.
	 */
	public function __construct( ?Settings $settings = null ) {
		$this->settings = $settings ? $settings : new Settings();
	}

	/**
	 * Default model per provider.
	 *
	 * @param string $provider Provider.
	 */
	public static function default_model( string $provider ): string {
		switch ( $provider ) {
			case 'anthropic':
				return 'claude-haiku-4-5';
			case 'gemini':
				return 'gemini-2.0-flash';
			default:
				return 'gpt-4o-mini';
		}
	}

	/**
	 * Whether this WordPress has the core AI Client (7.0+) and allows AI.
	 */
	public static function core_supported(): bool {
		return function_exists( 'wp_ai_client_prompt' ) && function_exists( 'wp_supports_ai' ) && wp_supports_ai();
	}

	/**
	 * Selected provider.
	 */
	public function provider(): string {
		return (string) $this->settings->get( 'ai_provider', 'openai' );
	}

	/**
	 * Whether AI is turned on and has what it needs: the core AI Client, or a saved key.
	 *
	 * For the core AI Client this does not check that a provider is connected, because that
	 * can mean a request to the provider; complete() and connector_ready() check it on demand.
	 */
	public function ready(): bool {
		if ( ! $this->settings->get( 'ai_enabled', false ) ) {
			return false;
		}
		return self::CORE === $this->provider() ? static::core_supported() : '' !== Crypto::ai_key();
	}

	/**
	 * Whether a provider connected under Settings → Connectors can generate text.
	 */
	public function connector_ready(): bool {
		if ( ! static::core_supported() ) {
			return false;
		}
		return true === $this->core_prompt( 'ping' )->is_supported_for_text_generation();
	}

	/**
	 * Rough token estimate.
	 *
	 * @param string $text Text.
	 */
	public static function estimate_tokens( string $text ): int {
		return (int) ceil( strlen( $text ) / 4 );
	}

	/**
	 * Complete.
	 *
	 * @param string $system System prompt.
	 * @param string $user User prompt.
	 * @param array  $opts max_tokens, temperature.
	 * @return AiResult|\WP_Error
	 */
	public function complete( string $system, string $user, array $opts = array() ) {
		if ( ! $this->ready() ) {
			return new \WP_Error( 'anchormender_ai_disabled', __( 'AI assist is not configured. Turn it on under Anchormender → Settings → AI assist.', 'anchormender' ) );
		}
		$provider = $this->provider();
		$max      = (int) ( $opts['max_tokens'] ?? 700 );
		if ( self::CORE === $provider ) {
			return $this->complete_core( $system, $user, $max );
		}
		$model = (string) $this->settings->get( 'ai_model', '' );
		$model = $model ? $model : self::default_model( $provider );
		$key   = Crypto::ai_key();

		switch ( $provider ) {
			case 'anthropic':
				$url     = 'https://api.anthropic.com/v1/messages';
				$headers = array(
					'x-api-key'         => $key,
					'anthropic-version' => '2023-06-01',
					'content-type'      => 'application/json',
				);
				$body    = array(
					'model'      => $model,
					'max_tokens' => $max,
					'system'     => $system,
					'messages'   => array(
						array(
							'role'    => 'user',
							'content' => $user,
						),
					),
				);
				break;
			case 'gemini':
				$url     = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode( $model ) . ':generateContent';
				$headers = array(
					'x-goog-api-key' => $key,
					'content-type'   => 'application/json',
				);
				$body    = array(
					'systemInstruction' => array( 'parts' => array( array( 'text' => $system ) ) ),
					'contents'          => array(
						array(
							'role'  => 'user',
							'parts' => array( array( 'text' => $user ) ),
						),
					),
					'generationConfig'  => array( 'maxOutputTokens' => $max ),
				);
				break;
			case 'compatible':
				$base    = rtrim( (string) $this->settings->get( 'ai_base_url', '' ), '/' );
				$url     = ( $base ? $base : 'https://api.openai.com/v1' ) . '/chat/completions';
				$headers = array(
					'Authorization' => 'Bearer ' . $key,
					'content-type'  => 'application/json',
				);
				$body    = self::openai_body( $model, $system, $user, $max );
				break;
			default:
				$url     = 'https://api.openai.com/v1/chat/completions';
				$headers = array(
					'Authorization' => 'Bearer ' . $key,
					'content-type'  => 'application/json',
				);
				$body    = self::openai_body( $model, $system, $user, $max );
		}

		$response = wp_remote_post(
			$url,
			array(
				'timeout'            => 45,
				'redirection'        => 2,
				'reject_unsafe_urls' => 'compatible' !== $provider,
				'user-agent'         => 'Anchormender/' . ANCHORMENDER_VERSION,
				'headers'            => $headers,
				'body'               => wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( $code < 200 || $code >= 300 || ! is_array( $data ) ) {
			$msg = is_array( $data ) && isset( $data['error']['message'] ) ? $data['error']['message'] : ( is_array( $data ) && isset( $data['error'] ) && is_string( $data['error'] ) ? $data['error'] : 'HTTP ' . $code );
			return new \WP_Error( 'anchormender_ai_http', sprintf( /* translators: %s: error */ __( 'AI provider error: %s', 'anchormender' ), $msg ) );
		}
		return $this->parse( $provider, $data );
	}

	/**
	 * Complete through the WordPress AI Client, with the provider connected under Settings → Connectors.
	 *
	 * @param string $system System prompt.
	 * @param string $user User prompt.
	 * @param int    $max Max tokens.
	 * @return AiResult|\WP_Error
	 */
	private function complete_core( string $system, string $user, int $max ) {
		$builder = $this->core_prompt( $user )->using_system_instruction( $system )->using_max_tokens( $max );
		if ( true !== $builder->is_supported_for_text_generation() ) {
			return new \WP_Error( 'anchormender_ai_no_connector', __( 'No AI provider that can generate text is connected. Set one up under Settings → Connectors, or choose another provider under Anchormender → Settings → AI assist.', 'anchormender' ) );
		}
		$result = $builder->generate_text_result();
		if ( is_wp_error( $result ) ) {
			return new \WP_Error( 'anchormender_ai_http', sprintf( /* translators: %s: error */ __( 'AI provider error: %s', 'anchormender' ), $result->get_error_message() ) );
		}
		try {
			$text  = trim( (string) $result->toText() );
			$usage = $result->getTokenUsage();
			if ( '' !== $text ) {
				return new AiResult( $text, (int) $usage->getPromptTokens(), (int) $usage->getCompletionTokens() );
			}
		} catch ( \Exception $e ) {
			// A result without a text candidate is reported as empty below.
			unset( $e );
		}
		return new \WP_Error( 'anchormender_ai_empty', __( 'The AI provider returned an empty response.', 'anchormender' ) );
	}

	/**
	 * Start a WordPress AI Client prompt. Kept separate so tests can replace the builder.
	 *
	 * @param string $user User prompt.
	 * @return \WP_AI_Client_Prompt_Builder
	 */
	protected function core_prompt( string $user ) {
		return wp_ai_client_prompt( $user );
	}

	/**
	 * OpenAI-style body.
	 *
	 * @param string $model Model.
	 * @param string $system System.
	 * @param string $user User.
	 * @param int    $max Max tokens.
	 */
	private static function openai_body( string $model, string $system, string $user, int $max ): array {
		return array(
			'model'      => $model,
			'max_tokens' => $max,
			'messages'   => array(
				array(
					'role'    => 'system',
					'content' => $system,
				),
				array(
					'role'    => 'user',
					'content' => $user,
				),
			),
		);
	}

	/**
	 * Parse a provider response.
	 *
	 * @param string $provider Provider.
	 * @param array  $data Data.
	 * @return AiResult|\WP_Error
	 */
	private function parse( string $provider, array $data ) {
		switch ( $provider ) {
			case 'anthropic':
				$text = '';
				foreach ( (array) ( $data['content'] ?? array() ) as $part ) {
					if ( isset( $part['text'] ) ) {
						$text .= $part['text'];
					}
				}
				return new AiResult( trim( $text ), (int) ( $data['usage']['input_tokens'] ?? 0 ), (int) ( $data['usage']['output_tokens'] ?? 0 ) );
			case 'gemini':
				$text = '';
				foreach ( (array) ( $data['candidates'][0]['content']['parts'] ?? array() ) as $part ) {
					if ( isset( $part['text'] ) ) {
						$text .= $part['text'];
					}
				}
				return new AiResult( trim( $text ), (int) ( $data['usageMetadata']['promptTokenCount'] ?? 0 ), (int) ( $data['usageMetadata']['candidatesTokenCount'] ?? 0 ) );
			default:
				$text = (string) ( $data['choices'][0]['message']['content'] ?? '' );
				if ( '' === $text ) {
					return new \WP_Error( 'anchormender_ai_empty', __( 'The AI provider returned an empty response.', 'anchormender' ) );
				}
				return new AiResult( trim( $text ), (int) ( $data['usage']['prompt_tokens'] ?? 0 ), (int) ( $data['usage']['completion_tokens'] ?? 0 ) );
		}
	}

	/**
	 * Log usage to the anchormender_ai_usage table.
	 *
	 * @param string   $feature Feature.
	 * @param AiResult $result Result.
	 */
	public static function log_usage( string $feature, AiResult $result ): void {
		( new \Anchormender\Db\AiUsageRepository() )->log( $feature, $result->tokens_in, $result->tokens_out );
	}

	/**
	 * Rough USD cost estimate for a token count (input side, per provider defaults).
	 *
	 * @param int    $tokens Tokens.
	 * @param string $provider Provider.
	 */
	public static function estimate_cost( int $tokens, string $provider ): float {
		$per_million = array(
			'openai'     => 0.15,
			'anthropic'  => 1.0,
			'gemini'     => 0.10,
			'compatible' => 0.15,
		);
		return round( $tokens / 1000000 * ( $per_million[ $provider ] ?? 0.15 ), 4 );
	}
}
