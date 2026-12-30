<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\HeirloomSeo\Settings\Options;
use OrchardGrove\HeirloomSeo\Settings\SettingsPage;

/**
 * The warning about a real robots.txt in the site root (0.7.42: on the AI tab
 * too). ABSPATH is this folder under PHPUnit (see bootstrap.php).
 */
final class PhysicalRobotsNoticeTest extends TestCase {

	private const FILE = ABSPATH . 'robots.txt';

	protected function setUp(): void {
		parent::setUp();
		self::assertFileDoesNotExist( self::FILE, 'a leftover test file' );

		Functions\when( 'get_option' )->justReturn( [] );
		Functions\when( 'checked' )->justReturn( '' );
		Functions\when( 'selected' )->justReturn( '' );
		Functions\when( 'wp_get_upload_dir' )->justReturn( [ 'baseurl' => 'https://example.com/wp-content/uploads' ] );
		foreach ( [ 'esc_html_e', 'esc_attr_e' ] as $echo ) {
			Functions\when( $echo )->echoArg( 1 );
		}
		foreach ( [ 'esc_html', 'esc_attr', 'esc_url', 'esc_textarea', 'esc_html__', 'esc_attr__' ] as $escape ) {
			Functions\when( $escape )->returnArg( 1 );
		}
	}

	protected function tearDown(): void {
		if ( is_file( self::FILE ) ) {
			unlink( self::FILE );
		}
		parent::tearDown();
	}

	private function tab( string $tab ): string {
		ob_start();
		( new \ReflectionMethod( SettingsPage::class, 'renderTab' ) )->invoke( new SettingsPage( new Options() ), $tab );
		return (string) ob_get_clean();
	}

	public function test_ai_tab_warns_above_the_crawler_boxes_while_a_physical_file_exists(): void {
		file_put_contents( self::FILE, "User-agent: *\n" );
		$html = $this->tab( 'ai' );

		self::assertSame( 1, substr_count( $html, 'hseo-inline-notice' ) );
		self::assertStringContainsString( 'the boxes checked below have no effect while it is there', $html );

		self::assertStringContainsString( 'some servers answer “Not Found” instead of asking WordPress', $html );

		$heading = strpos( $html, 'AI crawler access (robots.txt)' );
		$notice  = strpos( $html, 'hseo-inline-notice' );
		$boxes   = strpos( $html, 'hseo_bot_gptbot' );
		self::assertTrue( $heading < $notice && $notice < $boxes, 'between the heading and the boxes' );
	}

	public function test_ai_tab_has_no_warning_without_a_physical_file(): void {
		$html = $this->tab( 'ai' );

		self::assertStringNotContainsString( 'hseo-inline-notice', $html );
		self::assertStringContainsString( 'hseo_bot_gptbot', $html );
	}

	public function test_robots_tab_keeps_its_own_warning(): void {
		self::assertStringNotContainsString( 'hseo-inline-notice', $this->tab( 'robots' ) );

		file_put_contents( self::FILE, "User-agent: *\n" );
		$html = $this->tab( 'robots' );

		self::assertSame( 1, substr_count( $html, 'hseo-inline-notice' ) );
		self::assertStringContainsString( 'the additions below (and the automatic sitemap line) are ignored', $html );
	}
}
