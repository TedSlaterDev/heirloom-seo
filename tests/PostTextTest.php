<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\HeirloomSeo\Context;
use OrchardGrove\HeirloomSeo\Modules\Meta\Meta;
use OrchardGrove\HeirloomSeo\Modules\Schema\Schema;
use OrchardGrove\HeirloomSeo\Settings\Options;
use OrchardGrove\HeirloomSeo\Support\Text;
use WP_Post;

/**
 * 0.7.46: descriptions come from the post's own text. get_the_excerpt() runs
 * a post's content through every plugin's filter, so a share button's label
 * landed in the meta description, and a removed plugin's shortcode printed as
 * written. An author's bio went into the JSON-LD with its HTML.
 */
final class PostTextTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Context::reset();
		Functions\when( 'get_option' )->justReturn( false );
	}

	protected function tearDown(): void {
		Context::reset();
		parent::tearDown();
	}

	public function testTheMetaDescriptionNeverRunsTheExcerptFilters(): void {
		Functions\when( 'get_the_excerpt' )->justReturn( 'Follow us on Telegram The story begins here.' ); // What a button plugin made of it.
		foreach ( [ 'is_404', 'is_search', 'is_front_page', 'is_home', 'is_author', 'is_post_type_archive', 'is_category', 'is_tag', 'is_tax', 'is_date', 'is_feed' ] as $fn ) {
			Functions\when( $fn )->justReturn( false );
		}
		Functions\when( 'is_singular' )->justReturn( true );
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'get_queried_object' )->justReturn( new WP_Post( [ 'ID' => 7, 'post_content' => '<p>The story begins here.</p><p>And goes on.</p>' ] ) );
		self::assertSame( 'The story begins here. And goes on.', ( new Meta( new Options() ) )->description( new Context() ) );
	}

	public function testAnExcerptWinsAndAProtectedPostSaysNothing(): void {
		self::assertSame( 'Written by hand.', Text::fromPost( new WP_Post( [ 'post_excerpt' => '<b>Written</b> by hand.', 'post_content' => 'Body.' ] ) ) );
		self::assertSame( '', Text::fromPost( new WP_Post( [ 'post_excerpt' => 'Secret.', 'post_content' => 'Secret.', 'post_password' => 'x' ] ) ) );
		self::assertSame( 'One two…', Text::fromPost( new WP_Post( [ 'post_content' => 'One two three' ] ), 2 ) );
	}

	/** @dataProvider leftovers */
	public function testLeftoverShortcodesAreDropped( string $html, string $expected ): void {
		self::assertSame( $expected, Text::plain( $html ) );
	}

	/** @return array<string,array{0:string,1:string}> */
	public static function leftovers(): array {
		return [
			'an underscore'         => [ 'Thanks. [simpay_payment_receipt]', 'Thanks.' ],
			'an attribute'          => [ 'Before [ad id="3"] after', 'Before after' ],
			'a pair, words kept'    => [ '[box]Read this[/box] now', 'Read this now' ],
			'nothing else'          => [ '<p>[donate]</p>', '' ],
			'an editor’s brackets'  => [ 'He said “[the president] is [sic] right” [emphasis added]', 'He said “[the president] is [sic] right” [emphasis added]' ],
			'one-word brackets'     => [ 'It was [re-elected] here', 'It was [re-elected] here' ],
			'an embed’s address'    => [ "Watch:\nhttps://x.com/a/status/1\nWow. See https://example.com now", 'Watch: Wow. See https://example.com now' ],
			'blocks end with space' => [ '<h2>One.</h2><p>Two.<br>Three</p>', 'One. Two. Three' ],
		];
	}

	public function testTheArticleSchemaNeverRunsTheExcerptFiltersEither(): void {
		Functions\when( 'get_the_excerpt' )->justReturn( 'Follow us on Telegram The story begins here.' );
		foreach ( [ 'get_post_datetime', 'get_the_terms', 'get_post_thumbnail_id', 'is_wp_error', 'is_404', 'is_search', 'is_front_page', 'is_home', 'is_author', 'is_post_type_archive', 'is_category', 'is_tag', 'is_tax', 'is_date', 'is_singular', 'is_feed' ] as $fn ) {
			Functions\when( $fn )->justReturn( false );
		}
		foreach ( [ 'get_post_meta', 'get_user_meta', 'get_bloginfo', 'get_theme_mod' ] as $fn ) {
			Functions\when( $fn )->justReturn( '' );
		}
		Functions\when( 'get_the_title' )->justReturn( 'Headline' );
		Functions\when( 'get_the_category' )->justReturn( [] );
		Functions\when( 'get_queried_object' )->justReturn( null );
		$post = new WP_Post( [ 'ID' => 7, 'post_author' => 3, 'post_content' => '<p>The story begins here.</p>' ] );
		$data = ( new \ReflectionMethod( Schema::class, 'article' ) )->invoke( new Schema( new Options() ), new Context(), $post, 'https://example.com/story/' );
		self::assertSame( 'The story begins here.', $data['description'] );
	}

	public function testAnAuthorsBioIsPlainTextInTheSchema(): void {
		Functions\when( 'get_the_author_meta' )->alias( static fn( $field ) => 'description' === $field ? 'Editor of <a href="https://example.com">the paper</a>.' : 'Pat' );
		Functions\when( 'get_author_posts_url' )->justReturn( 'https://example.com/author/pat/' );
		Functions\when( 'get_avatar_url' )->justReturn( '' );
		Functions\when( 'get_user_meta' )->justReturn( '' );
		$person = ( new \ReflectionMethod( Schema::class, 'authorPerson' ) )->invoke( new Schema( new Options() ), new WP_Post( [ 'ID' => 7, 'post_author' => 3 ] ) );
		self::assertSame( 'Editor of the paper.', $person['description'] );
	}
}
