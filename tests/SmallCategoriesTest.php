<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\HeirloomSeo\Context;
use OrchardGrove\HeirloomSeo\Modules\Robots\Robots;
use OrchardGrove\HeirloomSeo\Modules\Sitemaps\Sitemaps;
use OrchardGrove\HeirloomSeo\Settings\Options;
use WP_Term;

/** Robots tab → "Small categories" (0.7.46): noindex, and out of the sitemap. */
final class SmallCategoriesTest extends TestCase {

	/** @var array<string,mixed> */
	private array $store = [];

	/** @var int[] */
	private array $children = [];

	private ?WP_Term $queried = null;

	/** @var object|null */
	private $wpdbBefore;

	protected function setUp(): void {
		parent::setUp();
		Context::reset();
		$this->store      = [];
		$this->children   = [];
		$this->wpdbBefore = $GLOBALS['wpdb'] ?? null;
		Functions\when( 'get_option' )->alias( fn( $name, $fallback = false ) => $this->store[ $name ] ?? $fallback );
		foreach ( [ 'is_404', 'is_search', 'is_front_page', 'is_home', 'is_singular', 'is_author', 'is_post_type_archive', 'is_category', 'is_tag', 'is_tax', 'is_date', 'is_feed' ] as $fn ) {
			Functions\when( $fn )->alias( static fn() => 'is_category' === $fn );
		}
		Functions\when( 'get_queried_object' )->alias( fn() => $this->queried );
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_term_meta' )->justReturn( '' );
		Functions\when( 'get_term_children' )->alias( fn() => $this->children );
		Functions\when( 'is_wp_error' )->justReturn( false );
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->wpdbBefore;
		Context::reset();
		parent::tearDown();
	}

	private function noindexed( int $count, int $minimum, string $taxonomy = 'category' ): bool {
		Context::reset();
		$this->store[ Options::OPTION ] = [ 'robots' => [ 'small_categories' => $minimum ] ];
		$this->queried                  = new WP_Term( [ 'term_id' => 5, 'taxonomy' => $taxonomy, 'count' => $count ] );
		return ! empty( ( new Robots( new Options() ) )->filterRobots( [] )['noindex'] );
	}

	public function testOnlyCategoriesUnderTheLimitAreHidden(): void {
		self::assertTrue( $this->noindexed( 4, 5 ) );
		self::assertFalse( $this->noindexed( 5, 5 ) );
		self::assertFalse( $this->noindexed( 1, 0 ), 'off by default' );
		self::assertFalse( $this->noindexed( 1, 5, 'post_tag' ), 'tags have their own box' );
		$this->children = [ 9 ];
		self::assertFalse( $this->noindexed( 1, 5 ), 'its page lists its subcategories’ posts too' );
	}

	public function testTheSitemapLeavesThemOutOfThePagesAndTheCount(): void {
		$GLOBALS['wpdb'] = new class() {
			public string $term_taxonomy = 'wp_term_taxonomy';
			public int $asked            = 0;
			public function prepare( string $sql, int $n ): string {
				return str_replace( '%d', (string) $n, $sql );
			}
			/** @return string[] */
			public function get_col( string $sql ): array {
				++$this->asked;
				return str_contains( $sql, 'tt.count < 5' ) ? [ '11', '12' ] : [];
			}
		};
		$seen = [];
		foreach ( [ 'get_terms' => [], 'wp_count_terms' => '0' ] as $fn => $result ) {
			Functions\when( $fn )->alias(
				static function ( $args ) use ( &$seen, $result ) {
					$seen[] = $args['exclude'] ?? null;
					return $result;
				}
			);
		}
		$this->store[ Options::OPTION ] = [ 'robots' => [ 'small_categories' => 5 ] ];
		$sitemaps                       = new Sitemaps( new Options() );
		$pages                          = new \ReflectionMethod( Sitemaps::class, 'termEntries' );
		$count                          = new \ReflectionMethod( Sitemaps::class, 'termCount' );
		$pages->invoke( $sitemaps, 'category', 1 );
		$count->invoke( $sitemaps, 'category' );
		$pages->invoke( $sitemaps, 'post_tag', 1 );
		self::assertSame( [ [ 11, 12 ], [ 11, 12 ], null ], $seen );
		self::assertSame( 1, $GLOBALS['wpdb']->asked, 'read once per build' );
	}

	public function testARecountRebuildsTheCategorySitemap(): void {
		Functions\when( 'get_taxonomies' )->justReturn( [ 'category' => 'category', 'post_tag' => 'post_tag' ] );
		Functions\when( 'ms_is_switched' )->justReturn( false );
		Functions\when( 'add_action' )->justReturn( true );
		$sitemaps = new Sitemaps( new Options() );
		$stale    = new \ReflectionProperty( Sitemaps::class, 'staleTax' );
		$sitemaps->onTermCounted( 3, 'post_tag' );
		self::assertSame( [], $stale->getValue( $sitemaps ) );
		$sitemaps->onTermCounted( 3, 'category' );
		self::assertSame( [ 'category' => true ], $stale->getValue( $sitemaps ) );
	}
}
