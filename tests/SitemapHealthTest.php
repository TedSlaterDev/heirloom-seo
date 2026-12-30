<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\HeirloomSeo\Audit\Audit;
use OrchardGrove\HeirloomSeo\Cli\Commands;
use OrchardGrove\HeirloomSeo\Settings\Options;
use WP_Query;

require_once __DIR__ . '/Support/WpCli.php';

/**
 * SEO Health rows for what makes sitemaps fail quietly (0.7.34): a cache
 * folder WordPress can't write (every request rebuilds, and busy build slots
 * answer 503), pages marked stale and waiting to rebuild, and a Google News
 * sitemap whose rule matches no category or tag (empty for good). And
 * `wp heirloom-seo audit` exits 1 on an error (with --strict, a warning too).
 */
final class SitemapHealthTest extends TestCase {

	/** @var array<string,mixed> */
	private array $store = [];

	private string $uploads = '';

	protected function setUp(): void {
		parent::setUp();
		$this->uploads     = sys_get_temp_dir() . '/hseo-health-' . bin2hex( random_bytes( 4 ) );
		$this->store       = [ 'blog_public' => '1' ];
		\WP_CLI::$messages = [];
		WP_Query::$built   = [];
		mkdir( $this->uploads . '/heirloom-seo-cache', 0777, true );

		Functions\when( 'get_option' )->alias( fn( $name, $fallback = false ) => $this->store[ $name ] ?? $fallback );
		Functions\when( 'wp_upload_dir' )->alias( fn() => [ 'basedir' => $this->uploads ] );
		Functions\when( 'trailingslashit' )->alias( static fn( $p ) => rtrim( (string) $p, '/' ) . '/' );
		Functions\when( 'wp_is_writable' )->alias( static fn( $path ) => is_writable( $path ) );
		Functions\when( 'get_term_by' )->justReturn( false );
		Functions\when( '_n' )->alias( static fn( $one, $many, $n ) => 1 === $n ? $one : $many );
		Functions\when( 'wp_get_environment_type' )->justReturn( 'production' );
		Functions\when( 'wp_json_encode' )->alias( static fn( $data, $flags = 0 ) => json_encode( $data, $flags ) );
	}

	protected function tearDown(): void {
		$dir = $this->uploads . '/heirloom-seo-cache';
		if ( is_dir( $dir ) ) {
			chmod( $dir, 0777 );
			foreach ( (array) glob( $dir . '/*' ) as $file ) {
				unlink( (string) $file );
			}
			rmdir( $dir );
		}
		if ( is_dir( $this->uploads ) ) {
			chmod( $this->uploads, 0777 );
			rmdir( $this->uploads );
		}
		parent::tearDown();
	}

	/** @return array<string,array{status:string,label:string,detail:string}> by label */
	private function rows(): array {
		clearstatcache(); // chmod() through Patchwork's file wrapper leaves PHP's cached permissions stale.
		$out = [];
		foreach ( ( new Audit( new Options() ) )->sitemapChecks() as $row ) {
			$out[ $row['label'] ] = $row;
		}
		return $out;
	}

	public function testACacheFolderWordPressCantWriteIsAnError(): void {
		self::assertSame( 'ok', $this->rows()['Sitemap cache']['status'] );

		chmod( $this->uploads . '/heirloom-seo-cache', 0555 );
		$row = $this->rows()['Sitemap cache'];
		self::assertSame( 'error', $row['status'] );
		self::assertStringContainsString( $this->uploads . '/heirloom-seo-cache', $row['detail'] );

		rmdir( $this->uploads . '/heirloom-seo-cache' );
		self::assertSame( 'ok', $this->rows()['Sitemap cache']['status'], 'not made yet, in a writable uploads folder' );
		chmod( $this->uploads, 0555 );
		self::assertSame( 'error', $this->rows()['Sitemap cache']['status'], 'and an uploads folder it can\'t be made in' );
	}

	public function testPagesWaitingToRebuildAreCounted(): void {
		$dir = $this->uploads . '/heirloom-seo-cache/';
		self::assertArrayNotHasKey( 'Sitemap pages to rebuild', $this->rows() );

		touch( $dir . 'sub_pt_post_1.stale' );
		touch( $dir . 'sub_pt_post_2.stale' );
		touch( $dir . 'sub_pt_post_2.cache' ); // Rebuilt since: not waiting.
		touch( $dir . 'index.stale' );
		touch( $dir . 'news.stale' ); // Rebuilt on every request anyway.

		$row = $this->rows()['Sitemap pages to rebuild'];
		self::assertSame( 'info', $row['status'] );
		self::assertStringStartsWith( '2 sitemap pages changed', $row['detail'] );
	}

	public function testANewsRuleThatMatchesNothingIsAWarning(): void {
		$row = $this->rows()['Google News sitemap'];
		self::assertSame( 'warn', $row['status'], 'no "News" category or tag on this site' );
		self::assertStringContainsString( 'lists nothing', $row['detail'] );
		self::assertSame( [], WP_Query::$built, 'no query for a rule that selects nothing' );

		$this->store[ Options::OPTION ] = [ 'schema' => [ 'news_scope' => 'all' ] ];
		$row                            = $this->rows()['Google News sitemap'];
		self::assertSame( [ 'info', '0 posts from the last 48 hours are in /news-sitemap.xml.' ], [ $row['status'], $row['detail'] ] );
		self::assertSame( 'ids', WP_Query::$built[0]['fields'] );
		self::assertArrayHasKey( 'date_query', WP_Query::$built[0] );

		$this->store[ Options::OPTION ] = [ 'sitemaps' => [ 'news_enabled' => false ] ];
		self::assertArrayNotHasKey( 'Google News sitemap', $this->rows(), 'turned off: nothing to say' );
	}

	public function testANewsCategoryRenamedOrDeletedSinceIsAWarningThatNamesIt(): void {
		// The rule still builds a tax query for the saved slug, which matches no
		// post: that read as "0 posts in the last 48 hours", a quiet news day.
		$terms = [ 'category' => [], 'post_tag' => [] ];
		Functions\when( 'get_term_by' )->alias( static fn( $field, $value, $taxonomy ) => 'slug' === $field && isset( $terms[ $taxonomy ][ $value ] ) ? (object) [ 'term_id' => 3 ] : false );
		$this->store[ Options::OPTION ] = [ 'schema' => [ 'news_category' => 'news' ] ];

		$row = $this->rows()['Google News sitemap'];
		self::assertSame( 'warn', $row['status'] );
		self::assertStringContainsString( 'no longer exists (news)', $row['detail'] );
		self::assertSame( [], WP_Query::$built );

		$terms['category']['news'] = true;
		Functions\when( 'get_term_by' )->alias( static fn( $field, $value, $taxonomy ) => 'slug' === $field && isset( $terms[ $taxonomy ][ $value ] ) ? (object) [ 'term_id' => 3 ] : false );
		self::assertSame( 'info', $this->rows()['Google News sitemap']['status'], 'it exists: a count' );

		$this->store[ Options::OPTION ] = [ 'schema' => [ 'news_category' => 'news', 'news_tag' => 'gone' ] ];
		self::assertSame( 'info', $this->rows()['Google News sitemap']['status'], 'the category still selects posts' );
	}

	public function testTheRowsAreInTheConfigChecksWhileSitemapsAreServed(): void {
		$labels = array_column( ( new Audit( new Options() ) )->configChecks(), 'label' );
		self::assertContains( 'Sitemap cache', $labels );

		$this->store['blog_public'] = '0';
		$labels                     = array_column( ( new Audit( new Options() ) )->configChecks(), 'label' );
		self::assertNotContains( 'Sitemap cache', $labels, 'not served while search engines are discouraged' );
	}

	// --- wp heirloom-seo audit ------------------------------------------------------

	public function testTheExitCode(): void {
		$ok    = [ [ 'status' => 'ok' ], [ 'status' => 'info' ] ];
		$warn  = [ [ 'status' => 'ok' ], [ 'status' => 'warn' ] ];
		$error = [ [ 'status' => 'warn' ], [ 'status' => 'error' ] ];

		self::assertSame( [ 0, 0, 1 ], [ Commands::auditExitCode( $ok, false ), Commands::auditExitCode( $warn, false ), Commands::auditExitCode( $error, false ) ] );
		self::assertSame( [ 0, 1, 1 ], [ Commands::auditExitCode( $ok, true ), Commands::auditExitCode( $warn, true ), Commands::auditExitCode( $error, true ) ] );
	}

	public function testTheCommandHaltsWithItAndCanPrintJson(): void {
		Functions\when( 'get_term_by' )->justReturn( false ); // The News rule: a warning.

		$this->audit( [] );
		self::assertNotContains( [ 'halt', '1' ], \WP_CLI::$messages, 'warnings alone: exit 0' );

		\WP_CLI::$messages = [];
		$this->audit( [ 'strict' => true, 'format' => 'json' ] );
		self::assertSame( [ 'halt', '1' ], end( \WP_CLI::$messages ) );
		$json = json_decode( \WP_CLI::$messages[0][1], true );
		self::assertSame( 'line', \WP_CLI::$messages[0][0] );
		self::assertContains( 'Google News sitemap', array_column( $json, 'label' ) );

		chmod( $this->uploads . '/heirloom-seo-cache', 0555 );
		\WP_CLI::$messages = [];
		$this->audit( [] );
		self::assertSame( [ 'halt', '1' ], end( \WP_CLI::$messages ), 'an error: exit 1' );

		try {
			$this->audit( [ 'format' => 'yaml' ] );
			self::fail( 'expected an error' );
		} catch ( \RuntimeException $e ) {
			self::assertStringContainsString( '--format', $e->getMessage() );
		}
	}

	/** @param array<string,mixed> $assoc */
	private function audit( array $assoc ): void {
		try {
			( new Commands() )->audit( [], $assoc );
		} catch ( \RuntimeException $e ) {
			if ( ! str_starts_with( $e->getMessage(), 'halt ' ) ) {
				throw $e;
			}
		}
	}
}
