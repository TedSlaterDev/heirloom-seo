<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\HeirloomSeo\Context;
use OrchardGrove\HeirloomSeo\Modules\Breadcrumbs\Breadcrumbs;
use OrchardGrove\HeirloomSeo\Settings\Options;
use OrchardGrove\HeirloomSeo\Settings\SettingsPage;
use WP_Post;
use WP_Term;
use WP_User;

require_once __DIR__ . '/Support/WpUser.php';

/**
 * Breadcrumb settings for each of Yoast's (0.7.36), so a carried-over trail
 * reads as Yoast's did: a prefix before it, the last crumb in bold, no home
 * crumb for an empty home label, the posts page and (or not) the category in
 * a post's trail, and Yoast's wording on author, date, search and 404 pages.
 * Empty texts keep Heirloom's own wording.
 */
final class BreadcrumbSettingsTest extends TestCase {

	/** @var array<string,mixed> */
	private array $store = [];

	private string $is = 'is_404';

	private mixed $queried = null;

	protected function setUp(): void {
		parent::setUp();
		$this->store   = [];
		$this->is      = 'is_404';
		$this->queried = null;
		Context::reset();

		Functions\when( 'get_option' )->alias( fn( $name, $fallback = false ) => $this->store[ $name ] ?? $fallback );
		foreach ( [ 'is_404', 'is_search', 'is_front_page', 'is_home', 'is_singular', 'is_author', 'is_post_type_archive', 'is_category', 'is_tag', 'is_tax', 'is_date', 'is_feed', 'is_day', 'is_month', 'is_year' ] as $fn ) {
			Functions\when( $fn )->alias( fn() => $fn === $this->is || ( 'is_date' === $fn && 'is_month' === $this->is ) );
		}
		Functions\when( 'get_queried_object' )->alias( fn() => $this->queried );
		Functions\when( 'esc_html' )->alias( static fn( $s ) => htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8', false ) );
		Functions\when( 'esc_attr__' )->returnArg( 1 );
		Functions\when( 'get_search_query' )->justReturn( 'cats' );
		Functions\when( 'get_the_archive_title' )->justReturn( 'Month: <span>November 2026</span>' );
		Functions\when( 'single_month_title' )->alias( static fn( $prefix = '', $display = true ) => $prefix . 'November' . $prefix . '2026' );
		Functions\when( 'get_the_date' )->alias( static fn( $format = '' ) => 'Y' === $format ? '2026' : 'November 20, 2026' );
		Functions\when( 'get_author_posts_url' )->justReturn( 'https://example.com/author/pat/' );
		Functions\when( 'is_post_type_hierarchical' )->justReturn( false );
		Functions\when( 'get_the_terms' )->justReturn( [ new WP_Term( [ 'term_id' => 4, 'name' => 'News', 'slug' => 'news' ] ) ] );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'get_ancestors' )->justReturn( [] );
		Functions\when( 'get_term_link' )->alias( static fn( $term ) => 'https://example.com/c/' . $term->slug . '/' );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'get_the_title' )->alias( static fn( $post ) => 50 === ( is_object( $post ) ? $post->ID : (int) $post ) ? 'Blog' : 'Hello' );
		Functions\when( 'get_permalink' )->alias( static fn( $post ) => 50 === ( is_object( $post ) ? $post->ID : (int) $post ) ? 'https://example.com/blog/' : 'https://example.com/hello/' );
		Functions\when( 'get_post_status' )->justReturn( 'publish' );
	}

	protected function tearDown(): void {
		Context::reset();
		parent::tearDown();
	}

	/** @param array<string,mixed> $breadcrumbs */
	private function settings( array $breadcrumbs ): Options {
		$this->store[ Options::OPTION ] = [ 'breadcrumbs' => $breadcrumbs ];
		Context::reset();
		return new Options();
	}

	/** @return string[] the trail's crumb names */
	private function names( Options $options ): array {
		return array_column( Breadcrumbs::trail( Context::instance(), $options ), 'name' );
	}

	public function testThePrefixGoesBeforeTheTrailAndTheLastCrumbCanBeBold(): void {
		$plain = Breadcrumbs::render( Context::instance(), $this->settings( [] ) );
		self::assertStringStartsWith( '<nav class="hseo-breadcrumbs" aria-label="Breadcrumb"><a href="https://example.com/">Home</a>', $plain );
		self::assertStringContainsString( 'aria-current="page">Page not found</span>', $plain );
		self::assertStringNotContainsString( 'hseo-breadcrumb-prefix', $plain );

		$options = $this->settings( [ 'prefix' => 'You are <em>here</em>:', 'bold_last' => true ] );
		$html    = Breadcrumbs::render( Context::instance(), $options );
		self::assertStringStartsWith( '<nav class="hseo-breadcrumbs" aria-label="Breadcrumb"><span class="hseo-breadcrumb-prefix">You are <em>here</em>:</span> <a href="https://example.com/">Home</a>', $html );
		self::assertStringContainsString( 'aria-current="page"><strong>Page not found</strong></span></nav>', $html );
		self::assertStringStartsWith( '<span class="hseo-breadcrumbs"><span class="hseo-breadcrumb-prefix">', Breadcrumbs::render( Context::instance(), $options, true ), 'inline too' );

		self::assertSame( [ 'Home', 'Page not found' ], $this->names( $options ), 'the structured data trail has neither' );
	}

	public function testAnEmptyHomeLabelLeavesTheHomeCrumbOut(): void {
		$options = $this->settings( [ 'home_label' => '' ] );
		self::assertSame( [ 'Page not found' ], $this->names( $options ) );
		self::assertSame( '<nav class="hseo-breadcrumbs" aria-label="Breadcrumb"><span class="hseo-breadcrumb-current" aria-current="page">Page not found</span></nav>', Breadcrumbs::render( Context::instance(), $options ), 'one crumb, as Yoast printed it; no empty link' );

		$this->is = 'is_front_page';
		self::assertSame( [], $this->names( $this->settings( [ 'home_label' => '' ] ) ) );
		self::assertSame( '', Breadcrumbs::render( Context::instance(), $this->settings( [ 'home_label' => '' ] ) ) );
		self::assertSame( '', Breadcrumbs::render( Context::instance(), $this->settings( [] ) ), 'Home alone is still no trail' );
	}

	public function testAPostsTrailWithTheBlogPageAndWithoutTheCategory(): void {
		$this->is      = 'is_singular';
		$this->queried = new WP_Post( [ 'ID' => 7, 'post_type' => 'post' ] );
		$this->store  += [ 'show_on_front' => 'page', 'page_for_posts' => 50 ];

		self::assertSame( [ 'Home', 'News', 'Hello' ], $this->names( $this->settings( [] ) ), 'Heirloom\'s default, as before' );
		self::assertSame( [ 'Home', 'Blog', 'News', 'Hello' ], $this->names( $this->settings( [ 'blog_page' => true ] ) ) );
		self::assertSame( 'https://example.com/blog/', Breadcrumbs::trail( Context::instance(), $this->settings( [ 'blog_page' => true ] ) )[1]['url'] );
		self::assertSame( [ 'Home', 'Blog', 'Hello' ], $this->names( $this->settings( [ 'blog_page' => true, 'post_category' => false ] ) ), 'Yoast\'s default: no taxonomy for posts' );
		self::assertSame( [ 'Home', 'Hello' ], $this->names( $this->settings( [ 'post_category' => false ] ) ) );

		Functions\when( 'get_post_status' )->justReturn( 'draft' );
		self::assertSame( [ 'Home', 'News', 'Hello' ], $this->names( $this->settings( [ 'blog_page' => true ] ) ), 'not a posts page that isn\'t published' );

		Functions\when( 'get_post_status' )->justReturn( 'publish' );
		$this->store['show_on_front'] = 'posts';
		self::assertSame( [ 'Home', 'News', 'Hello' ], $this->names( $this->settings( [ 'blog_page' => true ] ) ), 'without a static front page, as Yoast' );

		$this->store['show_on_front'] = 'page';
		$this->queried                = new WP_Post( [ 'ID' => 8, 'post_type' => 'page' ] );
		self::assertSame( [ 'Home', 'Hello' ], $this->names( $this->settings( [ 'blog_page' => true ] ) ), 'posts only, not pages' );
	}

	public function testYoastsWordingOnAuthorDateSearchAnd404Pages(): void {
		$yoast = [ 'archive_prefix' => 'Archives for', 'search_prefix' => 'You searched for', 'notfound_label' => 'Error 404: Page not found' ];

		self::assertSame( [ 'Home', 'Error 404: Page not found' ], $this->names( $this->settings( $yoast ) ) );

		$this->is = 'is_search';
		self::assertSame( 'You searched for cats', $this->names( $this->settings( $yoast ) )[1] );
		self::assertSame( 'Search results for &ldquo;cats&rdquo;', $this->names( $this->settings( [] ) )[1], 'empty: Heirloom\'s own' );

		$this->is      = 'is_author';
		$this->queried = new WP_User( [ 'ID' => 3, 'display_name' => 'Pat Doe' ] );
		self::assertSame( 'Archives for Pat Doe', $this->names( $this->settings( $yoast ) )[1] );
		self::assertSame( 'Pat Doe', $this->names( $this->settings( [] ) )[1] );

		$this->queried = null;
		$this->is      = 'is_month';
		self::assertSame( 'Archives for November 2026', $this->names( $this->settings( $yoast ) )[1], 'the bare date, as Yoast' );
		self::assertSame( 'Month: November 2026', $this->names( $this->settings( [] ) )[1] );

		$this->is = 'is_404';
		self::assertSame( 'Page not found', $this->names( $this->settings( [ 'notfound_label' => '  ' ] ) )[1], 'blank: Heirloom\'s own' );
	}

	public function testTheSeparatorAndPrefixKeepHtml(): void {
		$schema = ( new \ReflectionMethod( SettingsPage::class, 'fieldSchema' ) )->invoke( ( new \ReflectionClass( SettingsPage::class ) )->newInstanceWithoutConstructor() );

		self::assertSame( [ 'kses', 'kses' ], [ $schema['breadcrumbs.separator'], $schema['breadcrumbs.prefix'] ], 'an icon separator, as Yoast allowed' );
		foreach ( [ 'theme_call', 'post_category', 'blog_page', 'bold_last' ] as $key ) {
			self::assertSame( 'bool', $schema[ "breadcrumbs.{$key}" ], $key );
		}
		foreach ( [ 'home_label', 'archive_prefix', 'search_prefix', 'notfound_label' ] as $key ) {
			self::assertSame( 'text', $schema[ "breadcrumbs.{$key}" ], $key . ': plain, it is a crumb\'s name in the structured data too' );
		}
	}
}
