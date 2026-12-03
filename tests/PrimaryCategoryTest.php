<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\HeirloomSeo\Admin\Metabox;
use OrchardGrove\HeirloomSeo\Migration\Importer;
use OrchardGrove\HeirloomSeo\Migration\Yoast;
use OrchardGrove\HeirloomSeo\Modules\Breadcrumbs\Breadcrumbs;
use OrchardGrove\HeirloomSeo\Settings\Options;
use OrchardGrove\HeirloomSeo\Support\PrimaryCategory;
use ReflectionMethod;
use WP_Post;
use WP_Term;

/**
 * Yoast SEO's primary category (0.7.32). Yoast used it for the breadcrumb,
 * %%primary_category%% and, with %category% in the permalinks, the post's URL;
 * Heirloom took the post's first category by name. After a switch a post in
 * several categories changed its breadcrumb trail, article section and, on
 * such a site, its URL. The Yoast import now carries it over, the Heirloom box
 * can set it, and all of those use it while the post is still in it.
 */
final class PrimaryCategoryTest extends TestCase {

	private WP_Term $news;

	private WP_Term $politics;

	/** @var array<string,string> post 5's meta */
	private array $meta = [];

	/** @var array<int,int[]> post ID => its category IDs */
	private array $in = [ 5 => [ 3, 9 ] ];

	protected function setUp(): void {
		parent::setUp();
		$this->news     = new WP_Term( [ 'term_id' => 3, 'name' => 'News', 'slug' => 'news' ] );
		$this->politics = new WP_Term( [ 'term_id' => 9, 'name' => 'Politics', 'slug' => 'politics' ] );
		$this->meta     = [];

		Functions\when( 'get_the_terms' )->justReturn( [ $this->news, $this->politics ] ); // By name, as core orders them.
		Functions\when( 'get_post_meta' )->alias( fn( $id, $key ) => $this->meta[ $key ] ?? '' );
		Functions\when( 'has_term' )->alias( fn( $term, $tax, $post ) => in_array( (int) $term, $this->in[ (int) $post ] ?? [], true ) );
		Functions\when( 'is_object_in_term' )->alias( fn( $post, $tax, $term ) => in_array( (int) $term, $this->in[ (int) $post ] ?? [], true ) );
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
	}

	public function testThePickedCategoryWinsWhileThePostIsInIt(): void {
		self::assertSame( 'News', PrimaryCategory::name( $this->post() ), 'no pick: the first, as before' );

		$this->meta[ PrimaryCategory::META ] = '9';
		self::assertSame( $this->politics, PrimaryCategory::of( $this->post() ) );

		$this->meta[ PrimaryCategory::META ] = '12';
		self::assertSame( 'News', PrimaryCategory::name( $this->post() ), 'a category the post has left is ignored, as Yoast ignores it' );

		Functions\when( 'get_the_terms' )->justReturn( false );
		self::assertNull( PrimaryCategory::of( $this->post() ) );
	}

	public function testThePostsUrlUsesItUnderCategoryPermalinks(): void {
		$core_choice = $this->news; // Core passes the lowest term ID.

		self::assertSame( $core_choice, PrimaryCategory::linkCategory( $core_choice, [ $this->news, $this->politics ], $this->post() ), 'no pick' );

		$this->meta[ PrimaryCategory::META ] = '9';
		self::assertSame( $this->politics, PrimaryCategory::linkCategory( $core_choice, [ $this->news, $this->politics ], $this->post() ) );
		self::assertSame( $core_choice, PrimaryCategory::linkCategory( $core_choice, [ $this->news ], $this->post() ), 'not among the categories passed' );
		self::assertSame( $core_choice, PrimaryCategory::linkCategory( $core_choice, null, null ) );
	}

	public function testTheBreadcrumbFollowsIt(): void {
		Functions\when( 'get_option' )->alias( static fn( $name, $fallback = false ) => $fallback );
		Functions\when( 'is_post_type_hierarchical' )->justReturn( false );
		Functions\when( 'get_ancestors' )->justReturn( [] );
		Functions\when( 'get_term_link' )->alias( static fn( $term ) => 'https://example.com/c/' . $term->slug . '/' );
		Functions\when( 'get_the_title' )->justReturn( 'Hello' );
		Functions\when( 'get_permalink' )->justReturn( 'https://example.com/hello/' );
		$crumbs = new ReflectionMethod( Breadcrumbs::class, 'postCrumbs' );

		self::assertSame( 'News', $crumbs->invoke( null, $this->post() )[0]['name'] );

		$this->meta[ PrimaryCategory::META ] = '9';
		self::assertSame(
			[ [ 'name' => 'Politics', 'url' => 'https://example.com/c/politics/' ], [ 'name' => 'Hello', 'url' => 'https://example.com/hello/' ] ],
			$crumbs->invoke( null, $this->post() )
		);
	}

	public function testTheYoastImportCarriesItOverWhileThePostIsInIt(): void {
		// has_term() loads the whole post row (content included) into the
		// object cache; a long import keeps every row it touched (0.7.33).
		Functions\when( 'has_term' )->alias(
			static function (): bool {
				throw new \LogicException( 'the import loaded the post row' );
			}
		);
		$this->meta['_yoast_wpseo_primary_category'] = '9';
		self::assertSame( '9', ( new Yoast() )->mapPost( 5 )[ PrimaryCategory::META ] ?? null );

		$this->meta['_yoast_wpseo_primary_category'] = '12';
		self::assertArrayNotHasKey( PrimaryCategory::META, ( new Yoast() )->mapPost( 5 ), 'Yoast ignored a category the post had left' );

		$sanitize = new ReflectionMethod( Importer::class, 'sanitize' );
		self::assertSame( '9', $sanitize->invoke( null, PrimaryCategory::META, '9' ) );
		self::assertSame( '', $sanitize->invoke( null, PrimaryCategory::META, 'x' ) );
	}

	public function testTheBoxSavesAPickOnlyWhenTheFieldWasShown(): void {
		$writes = [];
		Functions\when( 'wp_verify_nonce' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wp_unslash' )->returnArg( 1 );
		Functions\when( 'update_post_meta' )->alias( static function ( $id, $key, $value ) use ( &$writes ) {
			$writes[ $key ] = $value;
			return true;
		} );
		Functions\when( 'delete_post_meta' )->alias( static function ( $id, $key ) use ( &$writes ) {
			$writes[ $key ] = null;
			return true;
		} );
		$save = function ( array $post ) use ( &$writes ): array {
			$writes = [];
			$_POST  = [ 'heirloom_seo_nonce' => 'n' ] + $post;
			( new Metabox( new Options() ) )->save( 5, $this->post() );
			$_POST = [];
			return array_key_exists( PrimaryCategory::META, $writes ) ? [ $writes[ PrimaryCategory::META ] ] : [];
		};
		Functions\when( 'get_option' )->justReturn( [] );

		self::assertSame( [ 9 ], $save( [ PrimaryCategory::META => '9' ] ) );
		self::assertSame( [ null ], $save( [ PrimaryCategory::META => '0' ] ), 'Automatic' );
		self::assertSame( [ null ], $save( [ PrimaryCategory::META => '12' ] ), 'not one of the post’s categories' );
		self::assertSame( [], $save( [] ), 'field not shown (fewer than two categories): a stored pick stays' );
	}

	/**
	 * Core saves a revision (wp_after_insert_post) and Preview Changes an
	 * autosave, each firing save_post again with the box's $_POST; meta written
	 * for a revision lands on its parent. A revision has no categories, so the
	 * pick was deleted on every Classic-editor save that changed the content,
	 * and a preview wrote the box's unsaved values to the live post (0.7.33).
	 */
	public function testARevisionOrAutosaveSaveWritesNothing(): void {
		$writes = [];
		Functions\when( 'wp_verify_nonce' )->justReturn( 1 );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wp_unslash' )->returnArg( 1 );
		Functions\when( 'get_option' )->justReturn( [] );
		Functions\when( 'update_post_meta' )->alias( static function ( $id, $key, $value ) use ( &$writes ) {
			$writes[] = $key;
			return true;
		} );
		Functions\when( 'delete_post_meta' )->alias( static function ( $id, $key ) use ( &$writes ) {
			$writes[] = $key;
			return true;
		} );

		$_POST = [ 'heirloom_seo_nonce' => 'n', PrimaryCategory::META => '9', '_heirloom_seo_title' => 'Unsaved title' ];
		foreach ( [ 'revision' => 6, 'autosave' => 7 ] as $kind => $id ) {
			( new Metabox( new Options() ) )->save( $id, new WP_Post( [ 'ID' => $id, 'post_type' => 'revision', 'post_parent' => 5, 'post_name' => "5-{$kind}-v1" ] ) );
		}
		$_POST = [];

		self::assertSame( [], $writes );
	}

	private function post(): WP_Post {
		return new WP_Post( [ 'ID' => 5, 'post_type' => 'post', 'post_title' => 'Hello' ] );
	}
}
