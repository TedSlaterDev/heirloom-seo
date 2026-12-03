<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\HeirloomSeo\Admin\Metabox;
use OrchardGrove\HeirloomSeo\Modules\Meta\Meta;
use OrchardGrove\HeirloomSeo\Settings\Options;
use OrchardGrove\HeirloomSeo\Support\PostMeta;
use OrchardGrove\HeirloomSeo\Support\Text;
use ReflectionMethod;

/**
 * Emoji in a post's SEO title or description (0.7.32). On a site whose
 * postmeta table is utf8mb3, wpdb refuses a value holding a 4-byte character:
 * the save failed and the old value silently stayed. Such characters are now
 * stored as numeric entities there, as core stores emoji in post titles.
 */
final class EmojiStorageTest extends TestCase {

	private mixed $saved_wpdb;

	protected function setUp(): void {
		parent::setUp();
		$this->saved_wpdb = $GLOBALS['wpdb'] ?? null;
		Functions\when( 'sanitize_text_field' )->alias( [ TemplateTextTest::class, 'coreSanitizeTextField' ] );
		Functions\when( 'get_option' )->justReturn( [] );
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->saved_wpdb;
		parent::tearDown();
	}

	public function testOnAUtf8mb3SiteEmojiAreStoredAsEntities(): void {
		$this->charset( 'utf8mb3' );
		self::assertSame( 'Launch day &#x1f680; and &#x1f600;', Text::storable( 'Launch day 🚀 and 😀' ) );
		self::assertSame( 'Café – 50% off ✓', Text::storable( 'Café – 50% off ✓' ), '3-byte characters fit' );

		$this->charset( 'utf8' );
		self::assertSame( 'Hi &#x1f600;', Text::storable( 'Hi 😀' ), 'MySQL\'s older name for utf8mb3' );
	}

	public function testOnAUtf8mb4SiteTheyStayAsTyped(): void {
		$this->charset( 'utf8mb4' );
		self::assertSame( 'Launch day 🚀', Text::storable( 'Launch day 🚀' ) );

		$GLOBALS['wpdb'] = null;
		self::assertSame( 'Launch day 🚀', Text::storable( 'Launch day 🚀' ), 'no database to ask' );
	}

	public function testTheSaveGoesThroughIt(): void {
		$registered = [];
		Functions\when( 'register_post_meta' )->alias(
			static function ( $type, $key, $args ) use ( &$registered ) {
				$registered[ $key ] = $args;
				return true;
			}
		);
		Functions\when( 'get_option' )->justReturn( [] );
		PostMeta::register();
		$this->charset( 'utf8mb3' );

		foreach ( [ '_heirloom_seo_title', '_heirloom_seo_desc' ] as $key ) {
			self::assertSame( '%title% &#x1f600; %sep% %sitename%', ( $registered[ $key ]['sanitize_callback'] )( '%title% 😀 %sep% %sitename%' ), $key );
		}
	}

	public function testEditableTurnsStoredEmojiBackIntoTheCharacter(): void {
		self::assertSame( 'Hi 😀 and 🚀', Text::editable( 'Hi &#x1f600; and &#128640;' ) );
		self::assertSame( 'AT&T &#169; &#x00a9; &amp; &#x110000;', Text::editable( 'AT&T &#169; &#x00a9; &amp; &#x110000;' ), 'only what storable() wrote: 4-byte code points' );
	}

	/**
	 * The box showed a stored &#x1f600; in the description as the text
	 * "&#x1f600;" (esc_textarea() encodes the &), and the entity went back on
	 * the next save as typed text (0.7.33).
	 */
	public function testTheBoxShowsAStoredEmojiAsTheEmoji(): void {
		$stored = [
			'_heirloom_seo_title' => 'Launch &#x1f680; day',
			'_heirloom_seo_desc'  => 'Liftoff &#128640; at noon',
		];
		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key ) => $stored[ $key ] ?? '' );
		Functions\when( 'esc_attr' )->alias( static fn( $s ) => htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8', false ) );
		Functions\when( 'esc_html' )->alias( static fn( $s ) => htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8', false ) );
		Functions\when( 'esc_textarea' )->alias( static fn( $s ) => htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ) ); // Double-encodes, as core's does.
		Functions\when( 'esc_attr_e' )->echoArg( 1 );
		Functions\when( 'esc_html_e' )->echoArg( 1 );
		Functions\when( 'wp_nonce_field' )->justReturn( '' );
		Functions\when( 'get_permalink' )->justReturn( 'https://example.com/launch/' );
		Functions\when( 'get_the_post_thumbnail_url' )->justReturn( '' );
		Functions\when( 'get_the_title' )->justReturn( 'Launch' );
		Functions\when( 'get_the_terms' )->justReturn( false );
		Functions\when( 'is_object_in_taxonomy' )->justReturn( false );
		Functions\when( 'checked' )->justReturn( '' );
		Functions\when( 'selected' )->justReturn( '' );

		ob_start();
		( new Metabox( new Options() ) )->render( new \WP_Post( [ 'ID' => 5 ] ) );
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'value="Launch 🚀 day"', $html );
		self::assertStringContainsString( '>Liftoff 🚀 at noon</textarea>', $html );
	}

	public function testAShortenedDescriptionNeverEndsInHalfAnEntity(): void {
		$truncate = new ReflectionMethod( Meta::class, 'truncate' );
		$meta     = new Meta( new Options() );

		self::assertSame( 'Rocket&#x1f680;Launch…', $truncate->invoke( $meta, 'Rocket&#x1f680;Launch&#x1f680;Day', 26 ), 'no space to cut at' );
		self::assertSame( 'Rocket&#x1f680;Launch…', $truncate->invoke( $meta, 'Rocket&#x1f680;Launch&#128640;Day', 24 ) );
		self::assertSame( 'Deals from AT&T…', $truncate->invoke( $meta, 'Deals from AT&T and more', 16 ), 'a named-looking tail is left alone' );
	}

	private function charset( string $charset ): void {
		$GLOBALS['wpdb'] = new class( $charset ) {
			public string $postmeta = 'wp_postmeta';

			public function __construct( private string $charset ) {}

			public function get_col_charset( string $table, string $column ): string {
				return 'wp_postmeta' === $table && 'meta_value' === $column ? $this->charset : 'latin1';
			}
		};
	}
}
