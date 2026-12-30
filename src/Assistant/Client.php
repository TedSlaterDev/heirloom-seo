<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Assistant;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * One question to Claude or ChatGPT, one structured answer (0.7.46). Runs only
 * from the AI tools screen, on the owner's key.
 *
 * A WP_Error's data holds 'fatal' (every other item would fail the same way, so
 * the run stops) and the tokens the provider still billed.
 */
final class Client {

	private const ANTHROPIC = 'https://api.anthropic.com/v1/';
	private const OPENAI    = 'https://api.openai.com/v1/';

	/** Seconds to wait before each new try after a busy or failed server. */
	private const RETRY_AFTER = [ 1, 3 ];

	public function __construct( private string $provider, private string $key, private string $model ) {}

	/**
	 * @param array{system:string,text:string,schema:array<string,mixed>,effort?:string,max?:int,timeout?:int,image?:array{type:string,data:string}} $ask
	 * @return array{data:array<string,mixed>,in:int,out:int}|WP_Error
	 */
	public function ask( array $ask ): array|WP_Error {
		$body = 'openai' === $this->provider ? $this->openAiBody( $ask ) : $this->anthropicBody( $ask );
		$json = self::request(
			$this->provider,
			$this->key,
			'POST',
			'openai' === $this->provider ? self::OPENAI . 'responses' : self::ANTHROPIC . 'messages',
			(int) ( $ask['timeout'] ?? 60 ),
			$body
		);
		if ( is_wp_error( $json ) ) {
			return $json;
		}
		return 'openai' === $this->provider ? $this->readOpenAi( $json ) : $this->readAnthropic( $json );
	}

	/** @return string[]|WP_Error every model ID the key can see. */
	public static function listModels( string $provider, string $key ): array|WP_Error {
		$url  = 'openai' === $provider ? self::OPENAI . 'models' : self::ANTHROPIC . 'models?limit=100';
		$json = self::request( $provider, $key, 'GET', $url, 15 );
		if ( is_wp_error( $json ) ) {
			return $json;
		}
		return array_values( array_filter( array_column( array_filter( (array) ( $json['data'] ?? [] ), 'is_array' ), 'id' ), 'is_string' ) );
	}

	/**
	 * @param array<string,mixed> $ask
	 * @return array<string,mixed>
	 */
	private function anthropicBody( array $ask ): array {
		$content = [];
		if ( isset( $ask['image'] ) ) {
			$content[] = [
				'type'   => 'image',
				'source' => [
					'type'       => 'base64',
					'media_type' => $ask['image']['type'],
					'data'       => $ask['image']['data'],
				],
			];
		}
		$content[] = [ 'type' => 'text', 'text' => $ask['text'] ];
		$output    = [ 'format' => [ 'type' => 'json_schema', 'schema' => $ask['schema'] ] ];
		$effort    = Models::effort( $this->model, (string) ( $ask['effort'] ?? 'low' ) );
		if ( '' !== $effort ) {
			$output['effort'] = $effort;
		}
		return [
			'model'         => $this->model,
			'max_tokens'    => (int) ( $ask['max'] ?? 4000 ),
			'system'        => $ask['system'],
			'messages'      => [ [ 'role' => 'user', 'content' => $content ] ],
			'output_config' => $output,
		];
	}

	/**
	 * @param array<string,mixed> $ask
	 * @return array<string,mixed>
	 */
	private function openAiBody( array $ask ): array {
		$content = [];
		if ( isset( $ask['image'] ) ) {
			$content[] = [ 'type' => 'input_image', 'image_url' => 'data:' . $ask['image']['type'] . ';base64,' . $ask['image']['data'] ];
		}
		$content[] = [ 'type' => 'input_text', 'text' => $ask['text'] ];
		$body      = [
			'model'             => $this->model,
			'instructions'      => $ask['system'],
			'input'             => [ [ 'role' => 'user', 'content' => $content ] ],
			'max_output_tokens' => (int) ( $ask['max'] ?? 4000 ),
			'store'             => false,
			'text'              => [
				'format' => [
					'type'   => 'json_schema',
					'name'   => 'answer',
					'schema' => $ask['schema'],
					'strict' => true,
				],
			],
		];
		$effort    = Models::effort( $this->model, (string) ( $ask['effort'] ?? 'low' ) );
		if ( '' !== $effort ) {
			$body['reasoning'] = [ 'effort' => $effort ];
		}
		return $body;
	}

	/**
	 * @param array<string,mixed> $json
	 * @return array{data:array<string,mixed>,in:int,out:int}|WP_Error
	 */
	private function readAnthropic( array $json ): array|WP_Error {
		$in   = (int) ( $json['usage']['input_tokens'] ?? 0 );
		$out  = (int) ( $json['usage']['output_tokens'] ?? 0 );
		$stop = (string) ( $json['stop_reason'] ?? '' );
		$text = '';
		foreach ( (array) ( $json['content'] ?? [] ) as $block ) {
			if ( is_array( $block ) && 'text' === ( $block['type'] ?? '' ) ) {
				$text .= (string) ( $block['text'] ?? '' );
			}
		}
		return $this->read( $text, 'refusal' === $stop, 'max_tokens' === $stop, $in, $out );
	}

	/**
	 * @param array<string,mixed> $json
	 * @return array{data:array<string,mixed>,in:int,out:int}|WP_Error
	 */
	private function readOpenAi( array $json ): array|WP_Error {
		$in      = (int) ( $json['usage']['input_tokens'] ?? 0 );
		$out     = (int) ( $json['usage']['output_tokens'] ?? 0 );
		$why     = (string) ( $json['incomplete_details']['reason'] ?? '' );
		$refused = 'content_filter' === $why;
		$text    = '';
		foreach ( (array) ( $json['output'] ?? [] ) as $item ) {
			foreach ( is_array( $item ) && 'message' === ( $item['type'] ?? '' ) ? (array) ( $item['content'] ?? [] ) : [] as $part ) {
				$refused = $refused || 'refusal' === ( $part['type'] ?? '' );
				$text   .= 'output_text' === ( $part['type'] ?? '' ) ? (string) ( $part['text'] ?? '' ) : '';
			}
		}
		return $this->read( $text, $refused, 'max_output_tokens' === $why, $in, $out );
	}

	/** @return array{data:array<string,mixed>,in:int,out:int}|WP_Error */
	private function read( string $text, bool $refused, bool $cut, int $in, int $out ): array|WP_Error {
		$billed = [ 'fatal' => false, 'in' => $in, 'out' => $out ];
		if ( $refused ) {
			return new WP_Error( 'refused', __( 'The model declined this one.', 'heirloom-seo' ), $billed );
		}
		if ( $cut ) {
			return new WP_Error( 'cut', __( 'The answer was cut off before it was finished.', 'heirloom-seo' ), $billed );
		}
		$data = json_decode( $text, true );
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'unreadable', __( 'The answer couldn’t be read.', 'heirloom-seo' ), $billed );
		}
		return [ 'data' => $data, 'in' => $in, 'out' => $out ];
	}

	/**
	 * @param array<string,mixed>|null $body
	 * @return array<string,mixed>|WP_Error
	 */
	private static function request( string $provider, string $key, string $method, string $url, int $timeout, ?array $body = null ): array|WP_Error {
		$args = [
			'method'      => $method,
			'timeout'     => $timeout,
			'redirection' => 0,
			// WordPress's own user agent carries the site's address; the providers don't need it.
			'user-agent'  => 'Heirloom SEO/' . HEIRLOOM_SEO_VERSION,
			'headers'     => 'openai' === $provider
				? [ 'Authorization' => 'Bearer ' . $key, 'Content-Type' => 'application/json' ]
				: [ 'x-api-key' => $key, 'anthropic-version' => '2023-06-01', 'Content-Type' => 'application/json' ],
		];
		if ( null !== $body ) {
			$args['body'] = (string) wp_json_encode( $body );
		}
		for ( $try = 0; ; $try++ ) {
			$response = wp_remote_request( $url, $args );
			$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			$json     = is_wp_error( $response ) ? null : json_decode( (string) wp_remote_retrieve_body( $response ), true );
			if ( 200 === $code && is_array( $json ) ) {
				return $json;
			}
			$error = self::explain( $provider, $code, is_array( $json ) ? $json : [], $response );
			// Not after a timeout: the provider may have done, and billed, the work.
			$again = in_array( $code, [ 429, 500, 502, 503, 529 ], true ) && ! ( $error->get_error_data()['fatal'] ?? false );
			if ( ! $again || ! isset( self::RETRY_AFTER[ $try ] ) ) {
				return $error;
			}
			sleep( self::RETRY_AFTER[ $try ] );
		}
	}

	/**
	 * What went wrong, for the site's owner. The provider's own message is shown
	 * only for a refused request, where it says what to change.
	 *
	 * @param array<string,mixed> $json
	 */
	private static function explain( string $provider, int $code, array $json, mixed $response ): WP_Error {
		$name = Settings::providerName( $provider );
		$said = is_array( $json['error'] ?? null ) ? (string) ( $json['error']['message'] ?? '' ) : '';
		$type = is_array( $json['error'] ?? null ) ? (string) ( $json['error']['code'] ?? $json['error']['type'] ?? '' ) : '';
		if ( is_wp_error( $response ) ) {
			/* translators: 1: Claude (Anthropic) or ChatGPT (OpenAI), 2: the error. */
			return new WP_Error( 'network', sprintf( __( 'Your server couldn’t reach %1$s: %2$s', 'heirloom-seo' ), $name, $response->get_error_message() ), [ 'fatal' => false ] );
		}
		if ( 'insufficient_quota' === $type || 'billing_error' === $type || str_contains( $said, 'credit balance' ) ) {
			/* translators: %s: Claude (Anthropic) or ChatGPT (OpenAI). */
			return new WP_Error( 'billing', sprintf( __( '%s says the account has no credit left. Add some on its billing page, then carry on here.', 'heirloom-seo' ), $name ), [ 'fatal' => true ] );
		}
		if ( 401 === $code || 403 === $code ) {
			/* translators: %s: Claude (Anthropic) or ChatGPT (OpenAI). */
			return new WP_Error( 'key', sprintf( __( '%s refused the API key. Check it on the Setup tab.', 'heirloom-seo' ), $name ), [ 'fatal' => true ] );
		}
		if ( 404 === $code ) {
			/* translators: %s: Claude (Anthropic) or ChatGPT (OpenAI). */
			return new WP_Error( 'model', sprintf( __( '%s doesn’t offer this model to your key. Refresh the models on the Setup tab and pick another.', 'heirloom-seo' ), $name ), [ 'fatal' => true ] );
		}
		if ( 429 === $code ) {
			/* translators: %s: Claude (Anthropic) or ChatGPT (OpenAI). */
			return new WP_Error( 'busy', sprintf( __( '%s says you’ve reached its rate limit. Wait a minute, then carry on.', 'heirloom-seo' ), $name ), [ 'fatal' => true ] );
		}
		if ( $code >= 400 && $code < 500 ) {
			$said = mb_substr( wp_strip_all_tags( self::withoutKeys( $said ) ), 0, 300 );
			/* translators: 1: Claude (Anthropic) or ChatGPT (OpenAI), 2: HTTP code, 3: its message. */
			return new WP_Error( 'request', sprintf( __( '%1$s didn’t accept the request (HTTP %2$d). %3$s', 'heirloom-seo' ), $name, $code, $said ), [ 'fatal' => false ] );
		}
		/* translators: 1: Claude (Anthropic) or ChatGPT (OpenAI), 2: HTTP code. */
		return new WP_Error( 'server', sprintf( __( '%1$s had a problem (HTTP %2$d). Try again in a few minutes.', 'heirloom-seo' ), $name, $code ), [ 'fatal' => false ] );
	}

	/** Providers quote part of a wrong key back. */
	private static function withoutKeys( string $text ): string {
		return (string) preg_replace( '/\bsk-[A-Za-z0-9_*-]+/', 'sk-…', $text );
	}
}
