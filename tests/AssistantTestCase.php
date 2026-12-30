<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Assistant {
	/** The client waits between tries; tests only note for how long. */
	function sleep( int $seconds ): int {
		\OrchardGrove\HeirloomSeo\Tests\AssistantTestCase::$slept[] = $seconds;
		return 0;
	}
}

namespace OrchardGrove\HeirloomSeo\Tests {

	use Brain\Monkey\Functions;
	use WP_Error;

	/** The AI tools' tests (0.7.46): options and meta kept in arrays, and a provider that answers from a list. */
	abstract class AssistantTestCase extends TestCase {

		/** @var int[] */
		public static array $slept = [];

		/** @var array<string,mixed> */
		protected array $options = [];

		/** @var array<string,array<int,array<string,mixed>>> 'post' or 'term' => ID => key => value */
		protected array $meta = [];

		/** @var array<int,array{url:string,args:array<string,mixed>}> */
		protected array $requests = [];

		/** @var array<int,array{0:int,1:array<string,mixed>}|WP_Error> what the provider answers, in turn */
		protected array $answers = [];

		protected function setUp(): void {
			parent::setUp();
			self::$slept = [];
			$this->options = [ 'date_format' => 'F j, Y' ];

			Functions\when( 'is_wp_error' )->alias( static fn( $thing ): bool => $thing instanceof WP_Error );
			Functions\when( '_n' )->alias( static fn( $one, $many, $n ) => 1 === (int) $n ? $one : $many );
			Functions\when( 'get_option' )->alias( fn( $name, $fallback = false ) => $this->options[ $name ] ?? $fallback );
			Functions\when( 'update_option' )->alias(
				function ( $name, $value ): bool {
					$this->options[ $name ] = $value;
					return true;
				}
			);
			Functions\when( 'add_option' )->justReturn( true );
			Functions\when( 'wp_cache_delete' )->justReturn( true );
			Functions\when( 'sanitize_textarea_field' )->alias( static fn( $s ) => trim( strip_tags( (string) $s ) ) );
			Functions\when( 'wp_json_encode' )->alias( static fn( $v ) => json_encode( $v ) );
			Functions\when( 'number_format_i18n' )->alias( static fn( $n, $d = 0 ) => number_format( (float) $n, (int) $d ) );
			Functions\when( 'get_bloginfo' )->justReturn( 'Example' );
			Functions\when( 'wp_slash' )->returnArg( 1 );

			$get    = fn( $type, $id, $key ) => $this->meta[ $type ][ $id ][ $key ] ?? '';
			$update = function ( $type, $id, $key, $value ): bool {
				$this->meta[ $type ][ $id ][ $key ] = $value;
				return true;
			};
			$delete = function ( $type, $id, $key ): bool {
				unset( $this->meta[ $type ][ $id ][ $key ] );
				return true;
			};
			Functions\when( 'get_metadata' )->alias( $get );
			Functions\when( 'update_metadata' )->alias( $update );
			Functions\when( 'delete_metadata' )->alias( $delete );
			foreach ( [ 'post', 'term' ] as $type ) {
				Functions\when( "get_{$type}_meta" )->alias( static fn( $id, $key = '' ) => $get( $type, $id, $key ) );
				Functions\when( "update_{$type}_meta" )->alias( static fn( $id, $key, $value ) => $update( $type, $id, $key, $value ) );
				Functions\when( "delete_{$type}_meta" )->alias( static fn( $id, $key ) => $delete( $type, $id, $key ) );
			}

			Functions\when( 'wp_remote_request' )->alias(
				function ( $url, $args ) {
					$this->requests[] = [ 'url' => $url, 'args' => $args ];
					return array_shift( $this->answers ) ?? new WP_Error( 'http', 'no answer left' );
				}
			);
			Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( $r ) => $r[0] );
			Functions\when( 'wp_remote_retrieve_body' )->alias( static fn( $r ) => json_encode( $r[1] ) );
		}

		/** @param array<string,mixed> $more */
		protected function setUpKeys( array $more = [] ): void {
			$this->options['heirloom_seo_ai'] = $more + [ 'keys' => [ 'anthropic' => 'sk-ant-secret-ABCD' ] ];
		}

		/**
		 * @param array<string,mixed> $data
		 * @return array{0:int,1:array<string,mixed>}
		 */
		protected static function claude( array $data, string $stop = 'end_turn' ): array {
			return [ 200, [ 'stop_reason' => $stop, 'content' => [ [ 'type' => 'thinking', 'thinking' => '' ], [ 'type' => 'text', 'text' => json_encode( $data ) ] ], 'usage' => [ 'input_tokens' => 2000, 'output_tokens' => 100 ] ] ];
		}

		/** @return array<string,mixed> the body of a request that was sent. */
		protected function sent( int $i = 0 ): array {
			return json_decode( (string) $this->requests[ $i ]['args']['body'], true );
		}
	}
}
