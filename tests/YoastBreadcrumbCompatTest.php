<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\HeirloomSeo\Context;
use OrchardGrove\HeirloomSeo\Modules\Breadcrumbs\Breadcrumbs;
use OrchardGrove\HeirloomSeo\Plugin;
use OrchardGrove\HeirloomSeo\Settings\Options;

/**
 * yoast_breadcrumb() and [wpseo_breadcrumb] stand-ins (0.7.34): a theme or a
 * post still calling Yoast's breadcrumb shows Heirloom's trail once Yoast is
 * gone, where a theme calling it unguarded used to stop with a fatal error.
 * Yoast's own snippet wraps the call in a <p>, so the trail comes inline.
 * Since 0.7.36 the theme's call prints only with "Theme's Yoast breadcrumbs"
 * on, as Yoast's printed only with its breadcrumbs turned on; the shortcode
 * ignores that switch, as Yoast's did.
 */
final class YoastBreadcrumbCompatTest extends TestCase {

	/** @var callable|null the `init` callback the file registered */
	private static $init = null;

	/** @var array<string,mixed> */
	private array $store = [];

	private string $is = 'is_404';

	protected function setUp(): void {
		parent::setUp();
		$this->store = [ Options::OPTION => [ 'breadcrumbs' => [ 'theme_call' => true ] ] ];
		$this->is    = 'is_404';
		Context::reset();
		( new \ReflectionProperty( Plugin::class, 'instance' ) )->setValue( null, null );

		Functions\when( 'get_option' )->alias( fn( $name, $fallback = false ) => $this->store[ $name ] ?? $fallback );
		foreach ( [ 'is_404', 'is_search', 'is_front_page', 'is_home', 'is_singular', 'is_author', 'is_post_type_archive', 'is_category', 'is_tag', 'is_tax', 'is_date', 'is_feed' ] as $fn ) {
			Functions\when( $fn )->alias( fn() => $fn === $this->is );
		}
		Functions\when( 'get_queried_object' )->justReturn( null );
		Functions\when( 'esc_html' )->alias( static fn( $s ) => htmlspecialchars( (string) $s, ENT_QUOTES ) );
		Functions\when( 'esc_attr__' )->returnArg( 1 );
		Functions\when( 'wp_kses_post' )->returnArg( 1 );

		if ( null === self::$init ) {
			Functions\when( 'add_action' )->alias(
				static function ( $hook, $callback ) {
					if ( 'init' === $hook ) {
						self::$init = $callback;
					}
					return true;
				}
			);
			require_once dirname( __DIR__ ) . '/src/yoast-compat.php';
		}
	}

	protected function tearDown(): void {
		( new \ReflectionProperty( Plugin::class, 'instance' ) )->setValue( null, null );
		Context::reset();
		parent::tearDown();
	}

	public function testItPrintsHeirloomsTrailInsideTheThemesWrapper(): void {
		ob_start();
		$returned = yoast_breadcrumb( '<p id="breadcrumbs">', '</p>' );
		$printed  = (string) ob_get_clean();

		self::assertSame( '', $returned, 'printed, so nothing returned: as Yoast' );
		self::assertStringStartsWith( '<p id="breadcrumbs"><span class="hseo-breadcrumbs"><a href="https://example.com/">Home</a>', $printed );
		self::assertStringContainsString( '<span class="hseo-breadcrumb-current breadcrumb_last" aria-current="page">Page not found</span>', $printed, 'Yoast\'s class, for the theme\'s CSS' );
		self::assertStringEndsWith( '</span></p>', $printed );
		self::assertStringNotContainsString( '<nav', $printed, 'a <nav> would end the theme\'s <p> early' );
	}

	public function testAThemeThatEchoesTheCallGetsOneTrail(): void {
		// A theme template writing "echo yoast_breadcrumb( '<p id="breadcrumbs">', '</p>' );"
		// is common: Yoast prints and returns '' then.
		ob_start();
		echo yoast_breadcrumb( '<p id="breadcrumbs">', '</p>' ); // phpcs:ignore WordPress.Security.EscapeOutput
		$printed = (string) ob_get_clean();

		self::assertSame( 1, substr_count( $printed, '<p id="breadcrumbs">' ), $printed );
		self::assertSame( 1, substr_count( $printed, 'hseo-breadcrumbs' ) );
	}

	public function testReturnOnlyAndNothingAtAll(): void {
		ob_start();
		$html = yoast_breadcrumb( '<div>', '</div>', false );
		self::assertSame( '', ob_get_clean(), 'display false: returned only' );
		self::assertStringStartsWith( '<div><span class="hseo-breadcrumbs">', $html );

		$this->is = 'is_front_page';
		Context::reset();
		self::assertSame( '', yoast_breadcrumb( '<p id="breadcrumbs">', '</p>', false ), 'the front page has no trail: not even the wrapper' );

		$this->is = 'is_404';
		$this->settings( [ 'enabled' => false, 'theme_call' => true ] );
		self::assertSame( '', yoast_breadcrumb( '<p>', '</p>', false ), 'breadcrumbs turned off in Heirloom SEO' );
	}

	public function testTheThemesCallPrintsOnlyWhereYoastsDid(): void {
		// Yoast's yoast_breadcrumb() printed nothing with its breadcrumbs off:
		// the theme's <p id="breadcrumbs"> wrapper must not appear either.
		$this->settings( [] );
		ob_start();
		$returned = yoast_breadcrumb( '<p id="breadcrumbs">', '</p>' );
		self::assertSame( [ '', '' ], [ (string) ob_get_clean(), $returned ], 'off by default: a site that never had Yoast\'s on' );
		self::assertSame( '', yoast_breadcrumb( '<p>', '</p>', false ) );

		$this->settings( [ 'theme_call' => true ] );
		self::assertStringStartsWith( '<p><span class="hseo-breadcrumbs">', yoast_breadcrumb( '<p>', '</p>', false ) );
	}

	public function testThePostsShortcodeIgnoresTheThemeSwitchAsYoastsDid(): void {
		$shortcode = $this->shortcode();

		$this->settings( [ 'theme_call' => false ] );
		self::assertStringStartsWith( '<span class="hseo-breadcrumbs">', $shortcode() );

		$this->settings( [ 'enabled' => false ] );
		self::assertSame( '', $shortcode(), 'breadcrumbs turned off in Heirloom SEO' );
	}

	public function testTheShortcodeIsAddedUnlessOneExists(): void {
		$added = [];
		Functions\when( 'add_shortcode' )->alias(
			static function ( $tag, $callback ) use ( &$added ) {
				$added[ $tag ] = $callback;
				return true;
			}
		);
		Functions\when( 'shortcode_exists' )->justReturn( true );
		( self::$init )();
		self::assertSame( [], $added );

		Functions\when( 'shortcode_exists' )->justReturn( false );
		( self::$init )();
		self::assertArrayHasKey( 'wpseo_breadcrumb', $added );
		self::assertStringStartsWith( '<span class="hseo-breadcrumbs">', ( $added['wpseo_breadcrumb'] )() );
	}

	/** @param array<string,mixed> $breadcrumbs */
	private function settings( array $breadcrumbs ): void {
		$this->store[ Options::OPTION ] = [ 'breadcrumbs' => $breadcrumbs ];
		( new \ReflectionProperty( Plugin::class, 'instance' ) )->setValue( null, null );
		Context::reset();
	}

	private function shortcode(): callable {
		$added = [];
		Functions\when( 'add_shortcode' )->alias(
			static function ( $tag, $callback ) use ( &$added ) {
				$added[ $tag ] = $callback;
				return true;
			}
		);
		Functions\when( 'shortcode_exists' )->justReturn( false );
		( self::$init )();
		return $added['wpseo_breadcrumb'];
	}

	public function testHeirloomsOwnTrailStaysANav(): void {
		self::assertStringStartsWith( '<nav class="hseo-breadcrumbs" aria-label="Breadcrumb">', Breadcrumbs::render( new Context(), new Options() ) );
	}
}
