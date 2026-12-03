<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Tests\Migration;

use Brain\Monkey\Functions;
use OrchardGrove\HeirloomSeo\Cli\Commands;
use OrchardGrove\HeirloomSeo\Tests\TestCase;

require_once dirname( __DIR__ ) . '/Support/WpCli.php';

/**
 * `wp heirloom-seo import` walks every post in one process. WordPress keeps
 * each post's meta (and, through has_term(), its whole row) in the runtime
 * object cache, so a large site's import grew until it hit the memory limit
 * (0.7.33). The runtime cache is now emptied after every batch.
 */
final class ImportCliTest extends TestCase {

	/** @var string[] what happened, in order */
	private array $events = [];

	protected function setUp(): void {
		parent::setUp();
		$this->events      = [];
		\WP_CLI::$messages = [];
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'update_meta_cache' )->justReturn( [] );
		// Where a run stands (0.7.34): kept in an option between batches.
		$options = [];
		Functions\when( 'get_option' )->alias( static function ( $name, $fallback = false ) use ( &$options ) {
			return $options[ $name ] ?? $fallback;
		} );
		Functions\when( 'update_option' )->alias( static function ( $name, $value ) use ( &$options ) {
			$options[ $name ] = $value;
			return true;
		} );
		Functions\when( 'delete_option' )->alias( static function ( $name ) use ( &$options ) {
			unset( $options[ $name ] );
			return true;
		} );

		$events          = &$this->events;
		$GLOBALS['wpdb'] = new class( $events ) {
			public string $postmeta = 'wp_postmeta';

			private int $batch = 0;

			/** @param string[] $events */
			public function __construct( private array &$events ) {}

			public function prepare( string $query ): string {
				return $query;
			}

			public function get_var(): string {
				return '203';
			}

			/** @return string[] 200 post IDs, then 3: two batches. */
			public function get_col(): array {
				$this->events[] = 'batch';
				return array_map( 'strval', range( 1, 0 === $this->batch++ ? 200 : 3 ) );
			}
		};
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	public function testTheRuntimeCacheIsEmptiedAfterEveryBatch(): void {
		Functions\when( 'wp_cache_supports' )->alias( static fn( $feature ) => 'flush_runtime' === $feature );
		Functions\when( 'wp_cache_flush_runtime' )->alias(
			function (): bool {
				$this->events[] = 'flush';
				return true;
			}
		);

		( new Commands() )->import( [ 'rankmath' ], [] );

		self::assertSame( [ 'batch', 'flush', 'batch', 'flush' ], $this->events );
	}

	public function testAnObjectCacheWithoutRuntimeFlushIsClearedTheWayWpCliDoes(): void {
		Functions\when( 'wp_cache_supports' )->justReturn( false );
		Functions\when( 'WP_CLI\Utils\wp_clear_object_cache' )->alias(
			function (): void {
				$this->events[] = 'clear';
			}
		);

		( new Commands() )->import( [ 'rankmath' ], [] );

		self::assertSame( [ 'batch', 'clear', 'batch', 'clear' ], $this->events );
	}
}
