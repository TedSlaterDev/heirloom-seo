<?php
// phpcs:ignoreFile -- dev-only E2E helper, never shipped (build.php leaves tests/ out).
/**
 * Plugin Name: Heirloom SEO E2E: fake AI providers
 * Description: Copy to the throwaway site's wp-content/mu-plugins. Answers the AI
 * tools' Claude and OpenAI requests locally (pre_http_request runs before
 * WP_HTTP_BLOCK_EXTERNAL), so nothing leaves the machine and nothing is billed.
 * It refuses what the real ones would refuse: a wrong key, a schema that strict
 * mode doesn't take. Each request is a JSON line in wp-content/fake-ai.jsonl.
 *
 * Option fake_ai_mode: '' (good answers) | refuse | broken | busy | credit | down.
 * Option fake_ai_delay: seconds per answer.
 */
defined( 'ABSPATH' ) || exit;

add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		$claude = str_starts_with( $url, 'https://api.anthropic.com/v1/' );
		if ( ! $claude && ! str_starts_with( $url, 'https://api.openai.com/v1/' ) ) {
			return $pre;
		}
		$reply = static fn( int $code, array $json ): array => [ 'headers' => [], 'body' => wp_json_encode( $json ), 'response' => [ 'code' => $code, 'message' => '' ], 'cookies' => [], 'filename' => null ];
		$key   = $claude ? ( $args['headers']['x-api-key'] ?? '' ) : substr( $args['headers']['Authorization'] ?? '', 7 );
		if ( ! str_starts_with( $key, 'sk-test-' ) ) {
			return $reply( 401, [ 'error' => [ 'type' => 'authentication_error', 'message' => "Incorrect API key provided: $key" ] ] );
		}
		if ( str_contains( $url, '/models' ) ) {
			$ids = $claude
				? [ 'claude-opus-5-6', 'claude-sonnet-5-6', 'claude-haiku-5-5', 'claude-fable-5-2', 'claude-opus-5-5', 'claude-haiku-4-5-20251001', 'claude-haiku-6' ]
				: [ 'gpt-6.3-astra', 'gpt-6.2-sol', 'gpt-6.1-terra', 'gpt-6-luna', 'gpt-4o', 'gpt-audio-2', 'gpt-6.2-sol-2026-11-02', 'whisper-1' ];
			return $reply( 200, [ 'data' => array_map( static fn( $id ) => [ 'id' => $id ], $ids ) ] );
		}

		$body   = json_decode( $args['body'], true );
		$schema = $claude ? $body['output_config']['format']['schema'] : $body['text']['format']['schema'];
		$parts  = $claude ? $body['messages'][0]['content'] : $body['input'][0]['content'];
		$text   = '';
		$image  = 0;
		foreach ( $parts as $part ) {
			$text .= $part['text'] ?? '';
			$data  = $part['source']['data'] ?? substr( (string) strrchr( $part['image_url'] ?? '', ',' ), 1 );
			if ( '' !== $data ) {
				$size  = getimagesizefromstring( (string) base64_decode( $data ) );
				$image = $size ? max( $size[0], $size[1] ) : -1;
			}
		}
		$task = array_key_first( $schema['properties'] );
		file_put_contents( WP_CONTENT_DIR . '/fake-ai.jsonl', wp_json_encode( [ 'claude' => $claude, 'task' => $task, 'model' => $body['model'], 'image' => $image, 'agent' => $args['user-agent'], 'system' => $body['system'] ?? $body['instructions'], 'text' => $text ] ) . "\n", FILE_APPEND | LOCK_EX );

		$strict = static function ( array $s ) use ( &$strict ): bool {
			if ( 'object' === $s['type'] ) {
				return false === ( $s['additionalProperties'] ?? null ) && array_keys( $s['properties'] ) === ( $s['required'] ?? null ) && ! in_array( false, array_map( $strict, array_values( $s['properties'] ) ), true );
			}
			return 'array' !== $s['type'] || $strict( $s['items'] );
		};
		if ( ! $strict( $schema ) ) {
			return $reply( 400, [ 'error' => [ 'message' => 'Invalid schema' ] ] );
		}
		usleep( (int) ( 1000000 * (float) get_option( 'fake_ai_delay', 0 ) ) );

		$mode = get_option( 'fake_ai_mode', '' );
		if ( 'down' === $mode ) {
			return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		}
		if ( 'busy' === $mode ) {
			return $reply( 503, [] );
		}
		if ( 'credit' === $mode ) {
			return $reply( 400, [ 'error' => [ 'message' => 'Your credit balance is too low to access the API.' ] ] );
		}

		$first = static fn( string $pattern ): string => preg_match( $pattern, $text, $m ) ? $m[1] : '';
		$data  = match ( $task ) {
			'excerpt'     => [ 'excerpt' => '“' . mb_substr( $first( '~<article>\n(.*?[.!?])~s' ), 0, 200 ) . '”' ],
			'alt'         => [ 'alt' => 'A picture for ' . $first( '~illustrates: (.*)~' ) ],
			'description' => [ 'description' => 'Reporting on ' . $first( '~Category: (.*)~' ) . ': council votes, storms and what they cost the town.' ],
			'links'       => ( static function () use ( $text ): array {
				preg_match_all( '~^(\d+) \| [\d-]+ \| (.*)$~m', $text, $m, PREG_SET_ORDER );
				$article = strstr( $text, '</article>', true );
				$out     = [ [ 'id' => 999999, 'words' => 'the', 'why' => 'Invented.' ] ];
				foreach ( $m as $row ) {
					foreach ( [ 'storm damage', 'bridge repairs', 'council’s budget' ] as $words ) {
						if ( str_contains( $article, $words ) && false !== stripos( $row[2], explode( ' ', $words )[0] ) ) {
							$out[] = [ 'id' => (int) $row[1], 'words' => $words, 'why' => 'The same story, earlier.' ];
						}
					}
				}
				return [ 'links' => $out ];
			} )(),
			'groups'      => ( static function () use ( $text ): array {
				preg_match_all( '~^(\d+) \| (.*?) \| (\d+)~m', $text, $m, PREG_SET_ORDER );
				$by = array_column( $m, 1, 2 );
				return [ 'groups' => [ [ 'keep' => (int) ( $by['Storms'] ?? 0 ), 'merge' => [ (int) ( $by['Storm'] ?? 0 ), 424242 ], 'why' => 'Singular and plural of one subject.' ] ] ];
			} )(),
		};
		$json = 'broken' === $mode ? '{"x":' : wp_json_encode( $data );
		$no   = 'refuse' === $mode;
		return $reply(
			200,
			$claude
				? [ 'stop_reason' => $no ? 'refusal' : 'end_turn', 'content' => $no ? [] : [ [ 'type' => 'text', 'text' => $json ] ], 'usage' => [ 'input_tokens' => 1800, 'output_tokens' => 220 ] ]
				: [ 'status' => 'completed', 'output' => [ [ 'type' => 'message', 'content' => [ $no ? [ 'type' => 'refusal', 'refusal' => 'No.' ] : [ 'type' => 'output_text', 'text' => $json ] ] ] ], 'usage' => [ 'input_tokens' => 1800, 'output_tokens' => 220 ] ]
		);
	},
	10,
	3
);
