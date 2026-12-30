<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\HeirloomSeo\Admin\TermFields;
use OrchardGrove\HeirloomSeo\Context;
use OrchardGrove\HeirloomSeo\Migration\Yoast;
use OrchardGrove\HeirloomSeo\Modules\Meta\Meta;
use OrchardGrove\HeirloomSeo\Modules\Robots\Robots;
use OrchardGrove\HeirloomSeo\Modules\Sitemaps\Sitemaps;
use OrchardGrove\HeirloomSeo\Settings\Options;
use OrchardGrove\HeirloomSeo\Support\TermMeta;
use WP_Post;
use WP_Term;

/**
 * A category's or tag's own SEO description and noindex box (0.7.34): set on
 * its edit screen or by the Yoast import (`wpseo_taxonomy_meta`), printed on
 * its archive, and a noindexed term leaves the sitemap. Also the front page's
 * own description (Titles tab), filled from Yoast's home page description.
 */
final class TermSeoTest extends TestCase {

	/** @var array<string,mixed> */
	private array $store = [];

	/** @var array<int,array<string,mixed>> term ID => meta */
	private array $termMeta = [];

	private mixed $queried = null;

	private string $is = '';

	protected function setUp(): void {
		parent::setUp();
		$this->store    = [];
		$this->termMeta = [];
		$this->queried  = null;
		$this->is       = '';
		Context::reset();
		$_POST = [];

		Functions\when( 'get_option' )->alias( fn( $name, $fallback = false ) => $this->store[ $name ] ?? $fallback );
		Functions\when( 'get_term_meta' )->alias( fn( $id, $key ) => $this->termMeta[ $id ][ $key ] ?? '' );
		Functions\when( 'update_term_meta' )->alias(
			function ( $id, $key, $value ) {
				$this->termMeta[ $id ][ $key ] = is_int( $value ) ? (string) $value : $value;
				return true;
			}
		);
		Functions\when( 'delete_term_meta' )->alias(
			function ( $id, $key ) {
				unset( $this->termMeta[ $id ][ $key ] );
				return true;
			}
		);
		Functions\when( 'get_taxonomies' )->justReturn(
			[
				'category'    => (object) [ 'publicly_queryable' => true ],
				'post_tag'    => (object) [ 'publicly_queryable' => true ],
				'post_format' => (object) [ 'publicly_queryable' => true ],
			]
		);
		foreach ( [ 'is_404', 'is_search', 'is_front_page', 'is_home', 'is_singular', 'is_author', 'is_post_type_archive', 'is_category', 'is_tag', 'is_tax', 'is_date', 'is_feed' ] as $fn ) {
			Functions\when( $fn )->alias( fn() => $fn === $this->is );
		}
		Functions\when( 'get_queried_object' )->alias( fn() => $this->queried );
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'get_bloginfo' )->alias( static fn( $key ) => 'name' === $key ? 'Site' : 'Tagline' );
		Functions\when( 'strip_shortcodes' )->returnArg( 1 );
		Functions\when( 'term_description' )->justReturn( '<p>The category’s own Description.</p>' );
		Functions\when( 'get_the_excerpt' )->justReturn( 'The excerpt.' );
		Functions\when( 'get_the_title' )->alias( static fn( $post ) => $post->post_title );
		Functions\when( 'get_the_archive_title' )->justReturn( '' );
		Functions\when( 'get_search_query' )->justReturn( '' );
		Functions\when( 'get_the_terms' )->justReturn( false );
		Functions\when( 'get_the_author_meta' )->justReturn( '' );
	}

	protected function tearDown(): void {
		$_POST = [];
		Context::reset();
		parent::tearDown();
	}

	private function category( int $id = 5, string $taxonomy = 'category' ): WP_Term {
		return new WP_Term( [ 'term_id' => $id, 'name' => 'Politics', 'slug' => 'politics', 'taxonomy' => $taxonomy ] );
	}

	private function onArchive( WP_Term $term ): void {
		Context::reset();
		$this->queried = $term;
		$this->is      = 'post_tag' === $term->taxonomy ? 'is_tag' : 'is_category';
	}

	// --- The edit screen ---------------------------------------------------------

	private function save( array $post, int $term_id = 5, bool $can = true, bool $nonce_ok = true ): void {
		Functions\when( 'wp_unslash' )->returnArg( 1 );
		Functions\when( 'sanitize_text_field' )->alias( [ TemplateTextTest::class, 'coreSanitizeTextField' ] );
		Functions\when( 'wp_verify_nonce' )->alias( static fn( $nonce, $action ) => $nonce_ok && 'heirloom_seo_term_' . $term_id === $action ? 1 : false );
		Functions\when( 'current_user_can' )->alias( static fn( $cap, $id ) => $can && 'edit_term' === $cap && $term_id === $id );
		$_POST = $post;
		( new TermFields() )->save( $term_id, 50, 'category' );
	}

	public function testTheEditScreenSavesBothFields(): void {
		$this->save( [ TermFields::NONCE => 'n', 'heirloom_seo_term' => [ 'desc' => ' Everything on %term_title% at %sitename%. 100%efficient ', 'noindex' => '1' ] ] );

		self::assertSame( 'Everything on %term_title% at %sitename%. 100%efficient', $this->termMeta[5][ TermMeta::DESC ], 'variables survive (core\'s sanitizer would eat "%te" and "%ef")' );
		self::assertSame( '1', $this->termMeta[5][ TermMeta::NOINDEX ] );

		$this->save( [ TermFields::NONCE => 'n', 'heirloom_seo_term' => [ 'desc' => '' ] ] );
		self::assertSame( [], $this->termMeta[5], 'emptied and unticked: no rows left' );
	}

	public function testQuickEditAndOtherUpdatesLeaveThemAlone(): void {
		$this->termMeta[5] = [ TermMeta::DESC => 'Kept.', TermMeta::NOINDEX => '1' ];

		$this->save( [ 'name' => 'Politics', 'slug' => 'politics' ] ); // Quick Edit: no fields of ours.
		$this->save( [ TermFields::NONCE => 'n', 'heirloom_seo_term' => [ 'desc' => '' ] ], 5, false );
		$this->save( [ TermFields::NONCE => 'n', 'heirloom_seo_term' => [ 'desc' => '' ] ], 5, true, false );
		$this->save( [ TermFields::NONCE => 'n', 'heirloom_seo_term' => 'not-an-array' ] );

		self::assertSame( [ TermMeta::DESC => 'Kept.', TermMeta::NOINDEX => '1' ], $this->termMeta[5] );
	}

	public function testTheFieldsShowWhatIsStored(): void {
		$this->termMeta[5] = [ TermMeta::DESC => 'Hi &#x1f600;', TermMeta::NOINDEX => '1' ];
		Functions\when( 'wp_nonce_field' )->justReturn( '' );
		Functions\when( 'esc_html_e' )->alias( static function ( $s ) {
			echo htmlspecialchars( (string) $s );
		} );
		Functions\when( 'esc_textarea' )->alias( static fn( $s ) => htmlspecialchars( (string) $s ) );
		Functions\when( 'checked' )->alias( static function ( $on ) {
			echo $on ? 'checked="checked"' : '';
		} );

		ob_start();
		( new TermFields() )->render( $this->category() );
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '>Hi 😀</textarea>', $html, 'a stored emoji entity shows as the emoji' );
		self::assertStringContainsString( 'name="heirloom_seo_term[noindex]" value="1" checked="checked"', $html );
	}

	public function testOnlyPublicArchiveTaxonomiesGetTheFields(): void {
		self::assertSame( [ 'category', 'post_tag' ], TermMeta::taxonomies() );
	}

	public function testTheRegisteredSanitizerKeepsVariablesAndRegistersNoRestField(): void {
		$registered = [];
		Functions\when( 'register_term_meta' )->alias(
			static function ( $taxonomy, $key, $args ) use ( &$registered ) {
				$registered[ $key ] = $args;
				return true;
			}
		);
		TermMeta::register();

		self::assertSame( '%term_title% news', ( $registered[ TermMeta::DESC ]['sanitize_callback'] )( '%term_title% news' ) );
		self::assertFalse( $registered[ TermMeta::DESC ]['show_in_rest'] );
		self::assertFalse( $registered[ TermMeta::NOINDEX ]['show_in_rest'] );
		self::assertSame( [ false, false, true ], array_map( $registered[ TermMeta::NOINDEX ]['sanitize_callback'], [ 'false', '0', '1' ] ), '"false" is false' );
	}

	public function testAFalseNoindexWrittenFromElsewhereLeavesNoRow(): void {
		// `wp term meta update 5 _heirloom_seo_noindex 0`, or another plugin:
		// an empty row kept the term out of the sitemap (NOT EXISTS) while its
		// page said index. And "false" turned noindex on.
		Functions\when( 'register_term_meta' )->justReturn( true );
		TermMeta::register();
		self::assertSame( 10, has_action( 'added_term_meta', [ TermMeta::class, 'dropCleared' ] ) );
		self::assertSame( 10, has_action( 'updated_term_meta', [ TermMeta::class, 'dropCleared' ] ) );

		foreach ( [ '0', 'false', 'no', 'off', '', 0, false, null ] as $off ) {
			self::assertFalse( TermMeta::flag( $off ), var_export( $off, true ) );
		}
		foreach ( [ '1', 'true', 'yes', 'on', 1, true ] as $on ) {
			self::assertTrue( TermMeta::flag( $on ), var_export( $on, true ) );
		}

		$this->termMeta[5] = [ TermMeta::NOINDEX => '', TermMeta::DESC => 'Kept.' ];
		TermMeta::dropCleared( 1, 5, TermMeta::NOINDEX, false );
		self::assertSame( [ TermMeta::DESC => 'Kept.' ], $this->termMeta[5] );

		$this->termMeta[5][ TermMeta::NOINDEX ] = '1';
		TermMeta::dropCleared( 1, 5, TermMeta::NOINDEX, true );
		TermMeta::dropCleared( 1, 5, TermMeta::DESC, '' );
		self::assertSame( [ TermMeta::DESC => 'Kept.', TermMeta::NOINDEX => '1' ], $this->termMeta[5], 'set, or another key: untouched' );

		$this->termMeta[6][ TermMeta::NOINDEX ] = 'false'; // Written past the sanitizer.
		self::assertFalse( TermMeta::isNoindex( $this->category( 6 ) ) );
	}

	// --- The archive -------------------------------------------------------------

	public function testTheArchivePrintsItsOwnDescriptionWithVariablesFilled(): void {
		$this->onArchive( $this->category() );
		self::assertSame( 'The category’s own Description.', ( new Meta( new Options() ) )->description( new Context() ), 'none set: the Description field' );

		$this->termMeta[5][ TermMeta::DESC ] = 'All about %term_title% %sep% %sitename%';
		self::assertSame( 'All about Politics – Site', ( new Meta( new Options() ) )->description( new Context() ) );
	}

	public function testANoindexedTermSaysNoindex(): void {
		$this->onArchive( $this->category() );
		self::assertArrayNotHasKey( 'noindex', ( new Robots( new Options() ) )->filterRobots( [] ) );

		$this->termMeta[5][ TermMeta::NOINDEX ] = '1';
		Context::reset();
		$robots = ( new Robots( new Options() ) )->filterRobots( [] );
		self::assertTrue( $robots['noindex'] );
		self::assertTrue( $robots['follow'], 'its links are still followed' );
	}

	// --- The sitemap -------------------------------------------------------------

	public function testTheSitemapLeavesNoindexedTermsOut(): void {
		$seen = [];
		Functions\when( 'get_terms' )->alias(
			static function ( $args ) use ( &$seen ) {
				$seen[] = $args;
				return [];
			}
		);
		Functions\when( 'wp_count_terms' )->alias(
			static function ( $args ) use ( &$seen ) {
				$seen[] = $args;
				return '0';
			}
		);
		Functions\when( 'is_wp_error' )->justReturn( false );
		$sitemaps = new Sitemaps( new Options() );

		( new \ReflectionMethod( Sitemaps::class, 'termEntries' ) )->invoke( $sitemaps, 'category', 1 );
		( new \ReflectionMethod( Sitemaps::class, 'termCount' ) )->invoke( $sitemaps, 'category' );

		$exclusion = [ [ 'key' => TermMeta::NOINDEX, 'compare' => 'NOT EXISTS' ] ];
		self::assertSame( $exclusion, $seen[0]['meta_query'], 'the page' );
		self::assertSame( $exclusion, $seen[1]['meta_query'], 'and the count that pages it' );
	}

	public function testTickingTheBoxRebuildsTheTaxonomysSitemap(): void {
		Functions\when( 'get_term' )->alias( fn( $id ) => 5 === (int) $id ? $this->category() : null );
		Functions\when( 'get_taxonomies' )->justReturn( [ 'category' => 'category', 'post_tag' => 'post_tag' ] );
		Functions\when( 'ms_is_switched' )->justReturn( false );
		$hooks = [];
		Functions\when( 'add_action' )->alias(
			static function ( $hook ) use ( &$hooks ) {
				$hooks[] = $hook;
				return true;
			}
		);
		$sitemaps = new Sitemaps( new Options() );
		$stale    = new \ReflectionProperty( Sitemaps::class, 'staleTax' );

		$sitemaps->onTermMetaChanged( 1, 5, '_some_other_key' );
		self::assertSame( [], $stale->getValue( $sitemaps ) );

		$sitemaps->onTermMetaChanged( 1, 5, TermMeta::NOINDEX );
		self::assertSame( [ 'category' => true ], $stale->getValue( $sitemaps ) );
		self::assertContains( 'shutdown', $hooks, 'flushed at the end of the request' );
	}

	// --- The Yoast import ----------------------------------------------------------

	/** @param array<string,array<int,array<string,string>>> $yoast */
	private function importTerms( array $yoast, bool $overwrite = false, bool $dry_run = false ): int {
		$this->store['wpseo_taxonomy_meta'] = $yoast;
		Functions\when( 'get_terms' )->alias(
			fn( $args ) => array_map(
				fn( int $id ) => $this->category( $id, $args['taxonomy'] ),
				array_values( array_filter( $args['include'], static fn( int $id ): bool => 404 !== $id ) ) // 404: deleted since.
			)
		);
		return Yoast::importTerms( $overwrite, $dry_run );
	}

	public function testYoastsTermDescriptionsAndNoindexComeOver(): void {
		$count = $this->importTerms(
			[
				'category' => [
					5 => [ 'wpseo_desc' => 'Latest on %%term_title%% %%sep%% %%sitename%%', 'wpseo_noindex' => 'default', 'wpseo_title' => 'Ignored' ],
					6 => [ 'wpseo_noindex' => 'noindex' ],
					7 => [ 'wpseo_noindex' => 'index' ],
					404 => [ 'wpseo_desc' => 'A term deleted since' ],
				],
				'post_tag' => [ 9 => [ 'wpseo_desc' => 'Tagged.' ] ],
				'product_brand' => [ 11 => [ 'wpseo_desc' => 'Not a taxonomy here' ] ],
			]
		);

		self::assertSame( 3, $count );
		self::assertSame(
			[
				5 => [ TermMeta::DESC => 'Latest on %term_title% %sep% %sitename%' ],
				6 => [ TermMeta::NOINDEX => '1' ],
				9 => [ TermMeta::DESC => 'Tagged.' ],
			],
			$this->termMeta,
			'"index" has no Heirloom setting, so nothing is written for it'
		);
	}

	public function testItSkipsWhatHeirloomHasUnlessOverwriting(): void {
		$this->termMeta[5] = [ TermMeta::DESC => 'Written in Heirloom.' ];
		$yoast             = [ 'category' => [ 5 => [ 'wpseo_desc' => 'From Yoast.' ] ] ];

		self::assertSame( 0, $this->importTerms( $yoast ) );
		self::assertSame( 'Written in Heirloom.', $this->termMeta[5][ TermMeta::DESC ] );

		self::assertSame( 1, $this->importTerms( $yoast, true, true ), 'a dry run counts' );
		self::assertSame( 'Written in Heirloom.', $this->termMeta[5][ TermMeta::DESC ], 'and writes nothing' );

		self::assertSame( 1, $this->importTerms( $yoast, true ) );
		self::assertSame( 'From Yoast.', $this->termMeta[5][ TermMeta::DESC ] );
		self::assertSame( 0, $this->importTerms( $yoast, true ), 'nothing changes the second time' );
	}

	public function testNoYoastTermDataNoWork(): void {
		Functions\when( 'get_terms' )->alias( static fn() => self::fail( 'no query' ) );
		self::assertSame( 0, Yoast::importTerms( false, false ) );
	}

	// --- The front page's description -------------------------------------------------

	public function testALatestPostsFrontPageUsesItsDescriptionSetting(): void {
		$this->is = 'is_front_page';
		self::assertSame( 'Tagline', ( new Meta( new Options() ) )->description( new Context() ), 'not set: the tagline' );

		$this->store[ Options::OPTION ] = [ 'titles' => [ 'front_desc' => 'Daily news from %sitename%.' ] ];
		self::assertSame( 'Daily news from Site.', ( new Meta( new Options() ) )->description( new Context() ) );
	}

	public function testAStaticFrontPageUsesItWhenThePageHasNoneOfItsOwn(): void {
		$this->is                       = 'is_front_page';
		$this->queried                  = new WP_Post( [ 'ID' => 2, 'post_title' => 'Welcome', 'post_type' => 'page' ] );
		$this->store[ Options::OPTION ] = [ 'titles' => [ 'front_desc' => 'From the setting.' ] ];
		self::assertSame( 'From the setting.', ( new Meta( new Options() ) )->description( new Context() ) );

		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key ) => '_heirloom_seo_desc' === $key ? 'The page’s own.' : '' );
		self::assertSame( 'The page’s own.', ( new Meta( new Options() ) )->description( new Context() ), 'its own wins' );
	}

	public function testOtherPagesNeverUseIt(): void {
		$this->is                       = 'is_singular';
		$this->queried                  = new WP_Post( [ 'ID' => 3, 'post_title' => 'A post', 'post_excerpt' => 'The excerpt.' ] );
		$this->store[ Options::OPTION ] = [ 'titles' => [ 'front_desc' => 'From the setting.' ] ];
		self::assertSame( 'The excerpt.', ( new Meta( new Options() ) )->description( new Context() ) );

		$this->is      = 'is_home';
		$this->queried = null;
		self::assertSame( 'Tagline', ( new Meta( new Options() ) )->description( new Context() ), 'the posts page' );
	}
}
