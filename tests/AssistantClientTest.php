<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Tests;

use OrchardGrove\HeirloomSeo\Assistant\Client;
use WP_Error;

final class AssistantClientTest extends AssistantTestCase {

	private const ASK = [ 'system' => 'Brief', 'text' => 'Article', 'schema' => [ 'type' => 'object' ] ];

	public function testClaudesRequest(): void {
		$this->answers[] = self::claude( [ 'excerpt' => 'Hi' ] );
		$got             = ( new Client( 'anthropic', 'KEY', 'claude-haiku-5-5' ) )->ask( self::ASK + [ 'image' => [ 'type' => 'image/png', 'data' => 'QUJD' ] ] );
		$this->assertSame( [ 'data' => [ 'excerpt' => 'Hi' ], 'in' => 2000, 'out' => 100 ], $got );

		$this->assertSame( 'https://api.anthropic.com/v1/messages', $this->requests[0]['url'] );
		$args = $this->requests[0]['args'];
		$this->assertSame( 'KEY', $args['headers']['x-api-key'] );
		$this->assertSame( '2023-06-01', $args['headers']['anthropic-version'] );
		$this->assertSame( 0, $args['redirection'], 'A key never follows a redirect.' );
		$this->assertStringNotContainsString( 'example.com', $args['user-agent'] );
		$body = $this->sent();
		$this->assertSame( [ 'type' => 'object' ], $body['output_config']['format']['schema'] );
		$this->assertSame( 'low', $body['output_config']['effort'] );
		$this->assertSame( 'QUJD', $body['messages'][0]['content'][0]['source']['data'] );
		$this->assertArrayNotHasKey( 'temperature', $body );
	}

	public function testOpenAisRequest(): void {
		$this->answers[] = [ 200, [ 'output' => [ [ 'type' => 'reasoning' ], [ 'type' => 'message', 'content' => [ [ 'type' => 'output_text', 'text' => '{"alt":"A dog"}' ] ] ] ], 'usage' => [ 'input_tokens' => 9, 'output_tokens' => 4 ] ] ];
		$got             = ( new Client( 'openai', 'KEY', 'gpt-6-luna' ) )->ask( self::ASK + [ 'image' => [ 'type' => 'image/png', 'data' => 'QUJD' ] ] );
		$this->assertSame( [ 'data' => [ 'alt' => 'A dog' ], 'in' => 9, 'out' => 4 ], $got );

		$this->assertSame( 'https://api.openai.com/v1/responses', $this->requests[0]['url'] );
		$this->assertSame( 'Bearer KEY', $this->requests[0]['args']['headers']['Authorization'] );
		$body = $this->sent();
		$this->assertFalse( $body['store'] );
		$this->assertTrue( $body['text']['format']['strict'] );
		$this->assertSame( 'data:image/png;base64,QUJD', $body['input'][0]['content'][0]['image_url'] );
	}

	public function testABusyServerIsTriedAgainAndThenGivenUp(): void {
		$busy          = [ 529, [ 'error' => [ 'type' => 'overloaded_error', 'message' => 'x' ] ] ];
		$this->answers = [ $busy, self::claude( [ 'a' => 1 ] ) ];
		$this->assertSame( [ 'a' => 1 ], $this->claudeAsks()['data'] );
		$this->assertSame( [ 1 ], self::$slept );

		$this->answers = [ $busy, $busy, $busy ];
		$this->assertError( 'server', false, $this->claudeAsks() );
		$this->assertCount( 5, $this->requests );
	}

	public function testATimeoutIsNotPaidForTwice(): void {
		$this->answers = [ new WP_Error( 'http', 'cURL error 28' ), self::claude( [] ) ];
		$this->assertError( 'network', false, $this->claudeAsks() );
		$this->assertCount( 1, $this->requests );
	}

	/** @return array<string,array{0:int,1:array<string,mixed>,2:string}> */
	public static function endOfRun(): array {
		return [
			'wrong key'    => [ 401, [ 'type' => 'authentication_error', 'message' => 'bad sk-ant-api03-abc_DEF' ], 'key' ],
			'no credit'    => [ 400, [ 'type' => 'invalid_request_error', 'message' => 'Your credit balance is too low' ], 'billing' ],
			'openai quota' => [ 429, [ 'code' => 'insufficient_quota', 'message' => 'x' ], 'billing' ],
			'no model'     => [ 404, [ 'type' => 'not_found_error', 'message' => 'x' ], 'model' ],
		];
	}

	/**
	 * @dataProvider endOfRun
	 * @param array<string,mixed> $error
	 */
	public function testWhatWouldFailForEveryItemEndsTheRunAtOnce( int $http, array $error, string $code ): void {
		$this->answers = [ [ $http, [ 'error' => $error ] ] ];
		$this->assertError( $code, true, $this->claudeAsks() );
		$this->assertCount( 1, $this->requests );
	}

	public function testAKeyQuotedBackIsMasked(): void {
		$this->answers = [ [ 400, [ 'error' => [ 'message' => 'Wrong: sk-proj-abc_DEF-123 <b>x</b>' ] ] ] ];
		$message       = $this->claudeAsks()->get_error_message();
		$this->assertStringContainsString( 'sk-…', $message );
		$this->assertStringNotContainsString( 'abc_DEF', $message );
		$this->assertStringNotContainsString( '<b>', $message );
	}

	public function testRefusedCutAndUnreadableAnswersStillCountWhatTheyCost(): void {
		foreach ( [ 'refusal' => 'refused', 'max_tokens' => 'cut' ] as $stop => $code ) {
			$this->answers = [ self::claude( [ 'a' => 1 ], $stop ) ];
			$error         = $this->claudeAsks();
			$this->assertError( $code, false, $error );
			$this->assertSame( 2000, $error->get_error_data()['in'] );
		}
		$this->answers = [ [ 200, [ 'stop_reason' => 'end_turn', 'content' => [ [ 'type' => 'text', 'text' => '{"a":' ] ] ] ] ];
		$this->assertError( 'unreadable', false, $this->claudeAsks() );
	}

	private function claudeAsks(): array|WP_Error {
		return ( new Client( 'anthropic', 'KEY', 'claude-haiku-5-5' ) )->ask( self::ASK );
	}

	private function assertError( string $code, bool $fatal, mixed $got ): void {
		$this->assertInstanceOf( WP_Error::class, $got );
		$this->assertSame( $code, $got->get_error_code() );
		$this->assertSame( $fatal, $got->get_error_data()['fatal'] );
	}
}
