<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Tests\Migration;

use Brain\Monkey\Functions;
use OrchardGrove\HeirloomSeo\Cli\Commands;
use OrchardGrove\HeirloomSeo\Migration\Ajax;
use OrchardGrove\HeirloomSeo\Migration\Importer;
use OrchardGrove\HeirloomSeo\Migration\SourceInterface;
use OrchardGrove\HeirloomSeo\Migration\Yoast;
use OrchardGrove\HeirloomSeo\Tests\TestCase;

require_once dirname( __DIR__ ) . '/Support/WpCli.php';

/**
 * The import pages by post ID (post_id > the last one seen) instead of by
 * OFFSET, so a batch costs the same at post 190,000 as at post 1, and records
 * where it stands after every batch, so a run cut short by a timeout, a
 * closed tab or a killed WP-CLI process resumes there (0.7.34). A post whose
 * write the database refused is counted as failed, not imported.
 */
final class ImportResumeTest extends TestCase {

	/** @var array<string,mixed> */
	private array $store = [];

	/** @var array<int,array<string,mixed>> post ID => meta */
	private array $meta = [];

	/** @var array<int,array{0:int,1:string}> refused writes: [post ID, meta key] */
	private array $refuse = [];

	protected function setUp(): void {
		parent::setUp();
		$this->store       = [];
		$this->meta        = [];
		$this->refuse      = [];
		\WP_CLI::$messages = [];

		Functions\when( 'get_option' )->alias( fn( $name, $fallback = false ) => $this->store[ $name ] ?? $fallback );
		Functions\when( 'update_option' )->alias(
			function ( $name, $value ) {
				$this->store[ $name ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( $name ) {
				unset( $this->store[ $name ] );
				return true;
			}
		);
		Functions\when( 'update_meta_cache' )->justReturn( [] );
		Functions\when( 'get_post_meta' )->alias( fn( $id, $key ) => $this->meta[ $id ][ $key ] ?? '' );
		Functions\when( 'update_post_meta' )->alias(
			function ( $id, $key, $value ) {
				if ( in_array( [ $id, $key ], $this->refuse, true ) ) {
					return false; // wpdb refused it (an emoji on a utf8mb3 table).
				}
				if ( ( $this->meta[ $id ][ $key ] ?? null ) === (string) $value ) {
					return false; // Already stored: core's false too.
				}
				$this->meta[ $id ][ $key ] = (string) $value;
				return true;
			}
		);
		Functions\when( 'sanitize_meta' )->returnArg( 2 );
		Functions\when( 'wp_cache_supports' )->justReturn( true );
		Functions\when( 'wp_cache_flush_runtime' )->justReturn( true );
	}

	protected function tearDown(): void {
		unset( $_POST['op'], $_POST['source'], $_POST['after'], $_POST['overwrite'] );
		parent::tearDown();
	}

	/**
	 * A source with posts 10, 20, … $count × 10, each with an SEO title.
	 * Records each postIdsAfter() call.
	 */
	private function source( int $count, string $key = 'rankmath' ): SourceInterface {
		return new class( $count, $key ) implements SourceInterface {
			/** @var array<int,array{0:int,1:int}> [after, limit] per call */
			public array $calls = [];

			public function __construct( private int $count, private string $key ) {}

			public function key(): string {
				return $this->key;
			}

			public function label(): string {
				return 'Test';
			}

			public function total(): int {
				return $this->count;
			}

			public function postIdsAfter( int $after_id, int $limit ): array {
				$this->calls[] = [ $after_id, $limit ];
				$ids           = array_filter( range( 10, $this->count * 10, 10 ), static fn( int $id ): bool => $id > $after_id );
				return array_slice( array_values( $ids ), 0, $limit );
			}

			public function mapPost( int $post_id ): array {
				return [ '_heirloom_seo_title' => "Title {$post_id}" ];
			}
		};
	}

	public function testEachBatchStartsAfterTheLastPostSeen(): void {
		$source   = $this->source( 5 );
		$importer = new Importer();

		$first = $importer->importBatch( $source, 0, 2, false, false );
		self::assertSame( 20, $first['cursor'] );
		$second = $importer->importBatch( $source, $first['cursor'], 2, false, false );
		self::assertSame( 40, $second['cursor'] );
		$last = $importer->importBatch( $source, $second['cursor'], 2, false, false );

		self::assertSame( [ [ 0, 2 ], [ 20, 2 ], [ 40, 2 ] ], $source->calls );
		self::assertSame( [ 1, 50 ], [ $last['ids'], $last['cursor'] ] );
		self::assertSame( 0, $importer->importBatch( $source, 50, 2, false, false )['ids'] );
		self::assertSame( 50, $importer->importBatch( $source, 50, 2, false, false )['cursor'], 'nothing left: the cursor stays' );
	}

	public function testTheMetaSourcesPageByPostIdNotOffset(): void {
		$wpdb            = new class() {
			public string $postmeta = 'wp_postmeta';

			/** @var array<int,mixed> */
			public array $args = [];

			public string $query = '';

			public function prepare( string $query, ...$args ): string {
				$this->query = $query;
				$this->args  = $args;
				return $query;
			}

			/** @return string[] */
			public function get_col(): array {
				return [ '41', '42' ];
			}
		};
		$GLOBALS['wpdb'] = $wpdb;

		self::assertSame( [ 41, 42 ], ( new Yoast() )->postIdsAfter( 40, 100 ) );
		self::assertStringContainsString( 'WHERE post_id > %d AND meta_key IN (', $wpdb->query );
		self::assertStringContainsString( 'ORDER BY post_id ASC LIMIT %d', $wpdb->query );
		self::assertStringNotContainsString( 'OFFSET', $wpdb->query );
		self::assertSame( 40, $wpdb->args[0], 'the cursor first' );
		self::assertSame( 100, end( $wpdb->args ), 'the limit last' );
		self::assertContains( '_yoast_wpseo_title', $wpdb->args );
		unset( $GLOBALS['wpdb'] );
	}

	public function testARunRecordsWhereItStandsAndForgetsItWhenDone(): void {
		$source   = $this->source( 5 );
		$importer = new Importer();

		$step = $importer->step( $source, 0, 2, false );
		self::assertFalse( $step['done'] );
		self::assertSame( [ 'after' => 20, 'seen' => 2, 'imported' => 2, 'failed' => 0, 'overwrite' => false ], array_diff_key( Importer::resumePoint( 'rankmath' ), [ 'time' => 0 ] ) );

		$step = $importer->step( $source, 20, 2, false );
		self::assertSame( [ 4, 4 ], [ $step['seen'], $step['imported_total'] ], 'totals add up across the run' );
		self::assertSame( 40, Importer::resumePoint( 'rankmath' )['after'] );

		$step = $importer->step( $source, 40, 2, false );
		self::assertTrue( $step['done'] );
		self::assertSame( 5, $step['seen'] );
		self::assertNull( Importer::resumePoint( 'rankmath' ) );
		self::assertArrayNotHasKey( Importer::STATE_OPTION, $this->store, 'no empty option left behind' );
	}

	public function testOtherSourcesKeepTheirPlace(): void {
		$this->store[ Importer::STATE_OPTION ] = [ 'yoast' => [ 'after' => 900, 'seen' => 90, 'imported' => 80, 'failed' => 1, 'time' => 1 ] ];

		( new Importer() )->step( $this->source( 1 ), 0, 2, false );

		self::assertSame( 900, Importer::resumePoint( 'yoast' )['after'] );
		self::assertNull( Importer::resumePoint( 'rankmath' ) );
	}

	public function testAStepFromSomewhereElseStartsItsTotalsAfresh(): void {
		$this->store[ Importer::STATE_OPTION ] = [ 'rankmath' => [ 'after' => 20, 'seen' => 2, 'imported' => 2, 'failed' => 0, 'time' => 1 ] ];

		$step = ( new Importer() )->step( $this->source( 5 ), 0, 2, false );

		self::assertSame( 2, $step['seen'], 'a run from the start does not add to a stopped run' );
	}

	public function testNoResumePointBeforeTheFirstBatch(): void {
		self::assertNull( Importer::resumePoint( 'rankmath' ) );
		$this->store[ Importer::STATE_OPTION ] = 'garbage';
		self::assertNull( Importer::resumePoint( 'rankmath' ) );
		$this->store[ Importer::STATE_OPTION ] = [ 'rankmath' => [ 'after' => 0 ] ];
		self::assertNull( Importer::resumePoint( 'rankmath' ) );
	}

	public function testAWriteTheDatabaseRefusesIsAFailureNotAnImport(): void {
		$this->refuse[] = [ 20, '_heirloom_seo_title' ];

		$batch = ( new Importer() )->importBatch( $this->source( 3 ), 0, 10, false, false );

		self::assertSame( 2, $batch['imported'] );
		self::assertSame( 1, $batch['failed'] );
		self::assertSame( [ 20 ], $batch['failed_ids'] );
	}

	public function testAValueAlreadyStoredCountsAsWritten(): void {
		$this->meta[10]['_heirloom_seo_title'] = 'Title 10';

		$batch = ( new Importer() )->importBatch( $this->source( 1 ), 0, 10, true, false );

		self::assertSame( [ 1, 0 ], [ $batch['imported'], $batch['failed'] ], 'update_post_meta() is false for an unchanged value: not a failure' );
	}

	// --- WP-CLI ------------------------------------------------------------------

	/** Runs `wp heirloom-seo import rankmath` against a fake postmeta table. */
	private function cli( array $assoc, int $count = 450 ): object {
		$wpdb            = new class( $count ) {
			public string $postmeta = 'wp_postmeta';

			/** @var int[] the cursor each batch started from */
			public array $afters = [];

			private int $after = 0;

			public function __construct( private int $count ) {}

			public function prepare( string $query, ...$args ): string {
				$this->after = (int) $args[0];
				return $query;
			}

			public function get_var(): string {
				return (string) $this->count;
			}

			/** @return string[] post IDs 1 … $count, 200 at a time. */
			public function get_col(): array {
				$this->afters[] = $this->after;
				return array_map( 'strval', array_slice( range( $this->after + 1, max( $this->after + 1, $this->count ) ), 0, $this->after >= $this->count ? 0 : 200 ) );
			}
		};
		$GLOBALS['wpdb'] = $wpdb;
		( new Commands() )->import( [ 'rankmath' ], $assoc );
		return $wpdb;
	}

	/** @return string[] */
	private static function said( string $level ): array {
		return array_column( array_filter( \WP_CLI::$messages, static fn( array $m ): bool => $level === $m[0] ), 1 );
	}

	public function testTheCliResumesAStoppedRun(): void {
		$this->store[ Importer::STATE_OPTION ] = [ 'rankmath' => [ 'after' => 200, 'seen' => 200, 'imported' => 0, 'failed' => 0, 'time' => 1 ] ];

		$wpdb = $this->cli( [] );

		self::assertSame( [ 200, 400 ], $wpdb->afters );
		self::assertStringStartsWith( 'Resuming an unfinished import after post 200 (200 posts done)', self::said( 'log' )[0] );
		self::assertNull( Importer::resumePoint( 'rankmath' ), 'finished: forgotten' );
		unset( $GLOBALS['wpdb'] );
	}

	public function testRestartAndAfterChooseWhereToStart(): void {
		$this->store[ Importer::STATE_OPTION ] = [ 'rankmath' => [ 'after' => 200, 'seen' => 200, 'imported' => 0, 'failed' => 0, 'time' => 1 ] ];
		self::assertSame( [ 0, 200, 400 ], $this->cli( [ 'restart' => true ] )->afters );

		self::assertSame( [ 300 ], $this->cli( [ 'after' => '300' ] )->afters );

		try {
			$this->cli( [ 'after' => '5', 'restart' => true ] );
			self::fail( 'expected an error' );
		} catch ( \RuntimeException $e ) {
			self::assertStringContainsString( "--after and --restart don't go together", $e->getMessage() );
		}
		unset( $GLOBALS['wpdb'] );
	}

	public function testAResumeKeepsTheStoppedRunsOverwriteMode(): void {
		// An overwrite run (redoing titles imported before a fix) stopped at
		// post 200. Resuming in skip mode would leave every later post as it
		// was and still say done.
		$this->store[ Importer::STATE_OPTION ] = [ 'rankmath' => [ 'after' => 200, 'seen' => 200, 'imported' => 200, 'failed' => 0, 'overwrite' => true, 'time' => 1 ] ];
		self::assertTrue( Importer::resumePoint( 'rankmath' )['overwrite'] );

		try {
			$this->cli( [] );
			self::fail( 'expected an error' );
		} catch ( \RuntimeException $e ) {
			self::assertStringContainsString( 'was overwriting existing Heirloom values. Add --overwrite to resume it', $e->getMessage() );
		}
		self::assertSame( [ 200, 400 ], $this->cli( [ 'overwrite' => true ] )->afters, 'with the same mode: resumes' );

		$this->store[ Importer::STATE_OPTION ] = [ 'rankmath' => [ 'after' => 200, 'seen' => 200, 'imported' => 0, 'failed' => 0, 'time' => 1 ] ];
		try {
			$this->cli( [ 'overwrite' => true ] );
			self::fail( 'expected an error' );
		} catch ( \RuntimeException $e ) {
			self::assertStringContainsString( 'left existing Heirloom values alone. Run it without --overwrite to resume it', $e->getMessage() );
		}
		self::assertSame( [ 0, 200, 400 ], $this->cli( [ 'overwrite' => true, 'restart' => true ] )->afters, 'or start over in the new mode' );
		unset( $GLOBALS['wpdb'] );
	}

	public function testAStepInTheOtherModeStartsItsTotalsAfresh(): void {
		$source = $this->source( 5 );
		( new Importer() )->step( $source, 0, 2, true );
		self::assertTrue( Importer::resumePoint( 'rankmath' )['overwrite'] );

		$step = ( new Importer() )->step( $source, 20, 2, false );
		self::assertSame( 2, $step['seen'], 'not 4: a different run' );
		self::assertFalse( Importer::resumePoint( 'rankmath' )['overwrite'] );
	}

	public function testADryRunNeitherResumesNorRecords(): void {
		$this->store[ Importer::STATE_OPTION ] = [ 'rankmath' => [ 'after' => 200, 'seen' => 200, 'imported' => 0, 'failed' => 0, 'time' => 1 ] ];

		self::assertSame( [ 0, 200, 400 ], $this->cli( [ 'dry-run' => true ] )->afters );
		self::assertSame( 200, Importer::resumePoint( 'rankmath' )['after'], 'the stopped run is still there to resume' );
		unset( $GLOBALS['wpdb'] );
	}

	public function testTheCliSaysWhichPostsTheDatabaseRefused(): void {
		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key ) => '_heirloom_seo_title' === $key || 'rank_math_title' === $key ? ( 'rank_math_title' === $key ? "T {$id}" : '' ) : '' );
		$this->refuse[] = [ 7, '_heirloom_seo_title' ];

		$this->cli( [], 10 );

		self::assertCount( 1, self::said( 'warning' ) );
		self::assertStringStartsWith( 'The database refused a value for 1 post (7).', self::said( 'warning' )[0] );
		self::assertSame( 'Heirloom SEO imported data for 9 posts from Rank Math.', self::said( 'success' )[0] );
		unset( $GLOBALS['wpdb'] );
	}

	// --- admin-ajax --------------------------------------------------------------

	public function testTheAdminScreenSendsTheCursorBackAndForth(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_ajax_referer' )->justReturn( 1 );
		Functions\when( 'sanitize_key' )->returnArg( 1 );
		Functions\when( 'wp_unslash' )->returnArg( 1 );
		$sent = null;
		Functions\when( 'wp_send_json_success' )->alias(
			static function ( $data ) use ( &$sent ) {
				$sent = $data;
				throw new \RuntimeException( 'sent' );
			}
		);
		$GLOBALS['wpdb'] = new class() {
			public string $postmeta = 'wp_postmeta';
			public string $prefix   = 'wp_';

			public int $after = -1;

			public function prepare( string $query, ...$args ): string {
				$this->after = (int) $args[0];
				return $query;
			}

			public function get_var(): string {
				return '150';
			}

			/** @return string[] */
			public function get_col(): array {
				return $this->after < 100 ? array_map( 'strval', range( $this->after + 1, $this->after + 100 ) ) : [ '101', '150' ];
			}
		};

		$_POST = [ 'op' => 'import', 'source' => 'rankmath', 'after' => '0' ];
		try {
			( new Ajax() )->handle();
		} catch ( \RuntimeException $e ) {
			self::assertSame( 'sent', $e->getMessage() );
		}
		self::assertSame( [ 100, 100, false ], [ $sent['ids'], $sent['after'], $sent['done'] ] );

		$_POST['after'] = '100';
		try {
			( new Ajax() )->handle();
		} catch ( \RuntimeException $e ) {
			self::assertSame( 'sent', $e->getMessage() );
		}
		self::assertSame( 100, $GLOBALS['wpdb']->after, 'the next batch starts after the cursor it was sent' );
		self::assertSame( [ 2, 150, true ], [ $sent['ids'], $sent['after'], $sent['done'] ] );

		// A stopped run shows up in the scan, to resume.
		$this->store[ Importer::STATE_OPTION ] = [ 'rankmath' => [ 'after' => 100, 'seen' => 100, 'imported' => 3, 'failed' => 0, 'time' => 1 ] ];
		$_POST = [ 'op' => 'detect' ];
		try {
			( new Ajax() )->handle();
		} catch ( \RuntimeException $e ) {
			self::assertSame( 'sent', $e->getMessage() );
		}
		$rankmath = array_values( array_filter( $sent['sources'], static fn( array $s ): bool => 'rankmath' === $s['key'] ) )[0];
		self::assertSame( 100, $rankmath['resume']['after'] );
		self::assertFalse( $rankmath['resume']['overwrite'] );

		// Resume after a rescan, which resets the Overwrite box: the run on
		// record was overwriting, and goes on doing so.
		$this->meta[101] = [ 'rank_math_title' => 'Fixed 101', '_heirloom_seo_title' => 'Broken %sitedesc%' ];
		$this->meta[150] = [ 'rank_math_title' => 'Fixed 150', '_heirloom_seo_title' => 'Broken %sitedesc%' ];
		$this->store[ Importer::STATE_OPTION ]['rankmath']['overwrite'] = true;
		$_POST = [ 'op' => 'import', 'source' => 'rankmath', 'after' => '100' ]; // No overwrite: the box after a rescan.
		try {
			( new Ajax() )->handle();
		} catch ( \RuntimeException $e ) {
			self::assertSame( 'sent', $e->getMessage() );
		}
		self::assertSame( [ 2, 2, true ], [ $sent['ids'], $sent['imported'], $sent['done'] ] );
		self::assertSame( [ 'Fixed 101', 'Fixed 150' ], [ $this->meta[101]['_heirloom_seo_title'], $this->meta[150]['_heirloom_seo_title'] ] );

		// A batch that isn't the run on record (another `after`) goes by the box.
		$this->meta[101]['_heirloom_seo_title'] = 'Mine';
		$this->store[ Importer::STATE_OPTION ]  = [ 'rankmath' => [ 'after' => 60, 'seen' => 60, 'imported' => 0, 'failed' => 0, 'overwrite' => true, 'time' => 1 ] ];
		try {
			( new Ajax() )->handle();
		} catch ( \RuntimeException $e ) {
			self::assertSame( 'sent', $e->getMessage() );
		}
		self::assertSame( 'Mine', $this->meta[101]['_heirloom_seo_title'] );
		unset( $GLOBALS['wpdb'] );
	}
}
