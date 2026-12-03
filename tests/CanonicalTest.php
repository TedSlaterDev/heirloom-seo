<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\HeirloomSeo\Context;
use OrchardGrove\HeirloomSeo\Support\Url;
use WP_Post;

/**
 * Page 2 onward of a post split with <!--nextpage--> is its own canonical
 * (0.7.32), as in core's wp_get_canonical_url() and Yoast SEO. Before, every
 * page pointed at page 1, telling search engines the later pages were
 * duplicates of it; og:url and the schema @ids followed.
 */
final class CanonicalTest extends TestCase {

	/** @var array<string,mixed> */
	private array $store = [];

	private ?WP_Post $queried = null;

	private string $is = 'is_singular';

	private int $page = 0;

	protected function setUp(): void {
		parent::setUp();
		$this->store   = [ 'permalink_structure' => '/%year%/%monthnum%/%postname%/' ];
		$this->queried = new WP_Post( [ 'ID' => 7, 'post_content' => 'a<!--nextpage-->b<!--nextpage-->c' ] );
		$this->page    = 0;
		$GLOBALS['wp_rewrite'] = (object) [ 'pagination_base' => 'page' ];

		Functions\when( 'get_option' )->alias( fn( $name, $fallback = false ) => $this->store[ $name ] ?? $fallback );
		foreach ( [ 'is_404', 'is_search', 'is_front_page', 'is_home', 'is_singular', 'is_author', 'is_post_type_archive', 'is_category', 'is_tag', 'is_tax', 'is_date', 'is_feed' ] as $fn ) {
			Functions\when( $fn )->alias( fn() => $fn === $this->is );
		}
		Functions\when( 'get_queried_object' )->alias( fn() => $this->queried );
		Functions\when( 'get_query_var' )->alias( fn( $key ) => 'page' === $key ? $this->page : 0 );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'get_permalink' )->justReturn( 'https://example.com/2026/11/long-read/' );
		Functions\when( 'trailingslashit' )->alias( static fn( $s ) => rtrim( (string) $s, '/' ) . '/' );
		Functions\when( 'user_trailingslashit' )->alias( static fn( $s ) => rtrim( (string) $s, '/' ) . '/' );
		Functions\when( 'add_query_arg' )->alias( static fn( $key, $value, $url ) => $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . $key . '=' . $value );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wp_rewrite'] );
		parent::tearDown();
	}

	public function testEachPageOfASplitPostIsItsOwnCanonical(): void {
		self::assertSame( 'https://example.com/2026/11/long-read/', $this->canonical() );

		$this->page = 2;
		self::assertSame( 'https://example.com/2026/11/long-read/2/', $this->canonical() );
		self::assertSame( 'https://example.com/2026/11/long-read/2/', Url::permalink( new Context() ), 'og:url and the schema @ids follow' );

		$this->page = 3;
		self::assertSame( 'https://example.com/2026/11/long-read/3/', $this->canonical() );
	}

	public function testAPagePastTheEndOrAPostThatIsntSplitKeepsThePermalink(): void {
		$this->page = 4;
		self::assertSame( 'https://example.com/2026/11/long-read/', $this->canonical(), 'the post has 3 pages' );

		$this->queried = new WP_Post( [ 'ID' => 7, 'post_content' => 'one page' ] );
		$this->page    = 2;
		self::assertSame( 'https://example.com/2026/11/long-read/', $this->canonical() );
	}

	public function testPlainPermalinksUseThePageQueryArg(): void {
		$this->store['permalink_structure'] = '';
		Functions\when( 'get_permalink' )->justReturn( 'https://example.com/?p=7' );
		$this->page = 2;

		self::assertSame( 'https://example.com/?p=7&page=2', $this->canonical() );
	}

	public function testAStaticFrontPagesLaterPagesAreUnderPage(): void {
		$this->is   = 'is_front_page';
		$this->page = 2;

		self::assertSame( 'https://example.com/page/2/', $this->canonical() );

		$this->page = 0;
		self::assertSame( 'https://example.com/', $this->canonical() );
	}

	public function testThePostsOwnCanonicalStillWins(): void {
		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key ) => '_heirloom_seo_canonical' === $key ? 'https://source.example/story/' : '' );
		$this->page = 2;

		self::assertSame( 'https://source.example/story/', $this->canonical() );
	}

	private function canonical(): string {
		return Url::canonical( new Context() );
	}
}
