<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\HeirloomSeo\Settings\Brand;

/**
 * The admin screens' header and menu icon (0.7.30; the current artwork since 0.7.43).
 */
final class BrandTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'esc_html' )->alias( static fn( $s ) => htmlspecialchars( (string) $s, ENT_QUOTES ) );
		Functions\when( 'esc_attr_e' )->alias( static function ( $s ) { echo htmlspecialchars( (string) $s, ENT_QUOTES ); } );
	}

	public function test_header_names_the_plugin_and_the_screen_in_one_heading(): void {
		ob_start();
		Brand::header( 'SEO Health', 'Practical diagnostics — no score, no gimmicks.' );
		$html = (string) ob_get_clean();

		$this->assertSame( 1, substr_count( $html, '<h1' ), 'one h1 per screen' );
		$this->assertMatchesRegularExpression( '#<h1 class="hseo-title"><img [^>]*alt="Heirloom SEO"[^>]*> <span class="hseo-screen">SEO Health</span></h1>#', $html );
		// The kit asks for 224-240 px; the width/height attributes reserve the space.
		$this->assertStringContainsString( 'src="' . HEIRLOOM_SEO_URL . 'assets/admin/logo.svg?ver=' . HEIRLOOM_SEO_VERSION . '"', $html );
		$this->assertStringContainsString( 'width="224" height="41"', $html );
		$this->assertStringContainsString( '<p class="hseo-tagline">Practical diagnostics — no score, no gimmicks.</p>', $html );
		$this->assertStringContainsString( '<span class="hseo-version">v' . HEIRLOOM_SEO_VERSION . '</span>', $html );
		$this->assertStringContainsString( '<hr class="wp-header-end" />', $html, 'WordPress puts admin notices after this marker' );
	}

	public function test_header_escapes_the_screen_name_and_tagline(): void {
		ob_start();
		Brand::header( '<b>x</b>', 'a "quoted" <tag>' );
		$html = (string) ob_get_clean();

		$this->assertStringNotContainsString( '<b>x</b>', $html );
		$this->assertStringNotContainsString( '<tag>', $html );
	}

	public function test_logo_file_matches_the_size_the_header_reserves(): void {
		$svg = (string) file_get_contents( dirname( __DIR__ ) . '/assets/admin/logo.svg' );
		$this->assertMatchesRegularExpression( '#<svg [^>]*viewBox="0 0 661 122"#', $svg );
		$this->assertEqualsWithDelta( 224 / 41, 661 / 122, 0.05, 'the img width/height keep the logo\'s proportions' );
		$this->assertDoesNotMatchRegularExpression( '#<(image|text|script)\b#', $svg, 'outlined artwork only' );
		preg_match_all( '/fill="([^"]+)"/', $svg, $fills );
		$this->assertEqualsCanonicalizing( [ '#172D27', '#C33820' ], array_values( array_unique( $fills[1] ) ), 'the brand\'s Ink and Tomato, nothing left of an older logo' );
	}

	public function test_menu_icon_is_one_grey_tomato_wordpress_can_repaint(): void {
		$uri = Brand::menuIcon();
		$this->assertStringStartsWith( 'data:image/svg+xml;base64,', $uri );
		$svg = (string) base64_decode( substr( $uri, strlen( 'data:image/svg+xml;base64,' ) ), true );

		$this->assertStringStartsWith( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 128 128">', $svg );
		$this->assertSame( 2, substr_count( $svg, '<path ' ), 'fruit and foliage' );
		// svg-painter swaps exactly this grey for the colour scheme's; any other colour would stay put.
		preg_match_all( '/fill="([^"]+)"/', $svg, $fills );
		$this->assertSame( [ '#a7aaad', '#a7aaad' ], $fills[1] );
		// The braces and the seed are holes in the fruit, not light shapes.
		$this->assertStringContainsString( 'fill-rule="evenodd"', $svg );
		$this->assertNotFalse( simplexml_load_string( $svg ), 'well-formed SVG' );
	}
}
