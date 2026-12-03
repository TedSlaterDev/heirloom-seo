<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\HeirloomSeo\Migration\Importer;
use OrchardGrove\HeirloomSeo\Settings\Options;
use OrchardGrove\HeirloomSeo\Settings\SettingsPage;
use OrchardGrove\HeirloomSeo\Support\PostMeta;
use OrchardGrove\HeirloomSeo\Support\Text;
use ReflectionMethod;

/**
 * Core's sanitize_text_field() ends by deleting anything shaped like a
 * percent-encoded byte (%[a-f0-9]{2}). In a title format that turned
 * %category% into "tegory%", printed in every post's title: Yoast's
 * %%category%% / %%primary_category%% come over as %category%, and typing it
 * on the Titles tab did the same. Title formats and a post's own SEO title and
 * description now go through Text::template(): everything else core does,
 * without that step.
 */
final class TemplateTextTest extends TestCase {

	/** @var array<string,mixed> */
	private array $store = [];

	protected function setUp(): void {
		parent::setUp();
		$this->store = [];
		Functions\when( 'sanitize_text_field' )->alias( [ self::class, 'coreSanitizeTextField' ] );
		Functions\when( 'get_option' )->alias( fn( $name, $fallback = false ) => $this->store[ $name ] ?? $fallback );
		Functions\when( 'update_option' )->justReturn( true );
	}

	/** What core's sanitize_text_field() does to one line (formatting.php _sanitize_text_fields). */
	public static function coreSanitizeTextField( mixed $text ): string {
		$text = (string) $text;
		if ( str_contains( $text, '<' ) ) {
			$text = strip_tags( $text );
		}
		$text  = trim( (string) preg_replace( '/[\r\n\t ]+/', ' ', $text ) );
		$found = false;
		while ( preg_match( '/%[a-f0-9]{2}/i', $text, $match ) ) {
			$text  = str_replace( $match[0], '', $text );
			$found = true;
		}
		return $found ? trim( (string) preg_replace( '/ +/', ' ', $text ) ) : $text;
	}

	public function testTheStubDoesWhatCoreDoes(): void {
		self::assertSame( 'tegory%', self::coreSanitizeTextField( '%category%' ), 'the bug this test file is about' );
	}

	public function testATemplateKeepsItsVariablesAndLosesItsMarkup(): void {
		self::assertSame( '%title% %sep% %category% %sep% %sitename%', Text::template( "%title%  %sep%\n%category% %sep% %sitename%" ) );
		self::assertSame( '100%efficient, %excerpt%', Text::template( '100%efficient, <b>%excerpt%</b>' ) );
		self::assertSame( '', Text::template( [ 'not', 'text' ] ) );
	}

	public function testTheTitlesTabSavesCategory(): void {
		$saved = ( new SettingsPage( new Options() ) )->sanitize(
			[ 'titles' => [ 'post' => '%title% %sep% %category% %sep% %sitename%' ] ]
		);

		self::assertSame( '%title% %sep% %category% %sep% %sitename%', $saved['titles']['post'] );
	}

	public function testOtherSettingsStillGoThroughCoresSanitizer(): void {
		$saved = ( new SettingsPage( new Options() ) )->sanitize( [ 'schema' => [ 'org_name' => 'Acme %ab <i>Co</i>' ] ] );

		self::assertSame( 'Acme Co', $saved['schema']['org_name'] );
	}

	public function testTheImporterKeepsCategoryInAPostsTitleAndDescription(): void {
		$sanitize = new ReflectionMethod( Importer::class, 'sanitize' );

		self::assertSame( '%title% %sep% %category%', $sanitize->invoke( null, '_heirloom_seo_title', '%title% %sep% %category%' ) );
		self::assertSame( 'Up 100%efficient', $sanitize->invoke( null, '_heirloom_seo_desc', 'Up 100%efficient' ) );
	}

	public function testAPostsTitleAndDescriptionAreRegisteredWithTheTemplateSanitizer(): void {
		$registered = [];
		Functions\when( 'register_post_meta' )->alias(
			static function ( $type, $key, $args ) use ( &$registered ) {
				$registered[ $key ] = $args;
				return true;
			}
		);

		PostMeta::register();

		foreach ( [ '_heirloom_seo_title', '_heirloom_seo_desc' ] as $key ) {
			self::assertSame( '%category% – %sitename%', ( $registered[ $key ]['sanitize_callback'] )( '%category% – %sitename%' ), $key );
		}
		self::assertSame( 'tegory%', ( $registered['_heirloom_seo_schema_type']['sanitize_callback'] )( '%category%' ), 'other fields keep core\'s sanitizer' );
	}

	/**
	 * Registered on every request since 0.7.33, REST requests included; they
	 * stay out of /wp/v2/posts, where REST never had them before.
	 */
	public function testThePostMetaStaysOutOfTheRestApi(): void {
		$registered = [];
		Functions\when( 'register_post_meta' )->alias(
			static function ( $type, $key, $args ) use ( &$registered ) {
				$registered[ $key ] = $args;
				return true;
			}
		);

		PostMeta::register();

		self::assertCount( 10, $registered );
		self::assertSame( array_fill_keys( array_keys( $registered ), false ), array_map( static fn( $args ) => $args['show_in_rest'], $registered ) );
	}
}
