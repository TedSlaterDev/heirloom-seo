<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\HeirloomSeo\Modules\Robots\Robots;
use OrchardGrove\HeirloomSeo\Modules\Robots\UploadsBlock;
use OrchardGrove\HeirloomSeo\Settings\Options;
use OrchardGrove\HeirloomSeo\Settings\SettingsPage;

/**
 * "Keep bots away from images and other uploaded files" (0.7.44). may() reads the
 * result the way Google documents it, so these say what a bot can load, not how
 * the file is worded.
 */
final class UploadsBlockTest extends TestCase {

	private const CORE  = "User-agent: *\nDisallow: /wp-admin/\nAllow: /wp-admin/admin-ajax.php\n";
	private const PATH  = '/wp-content/uploads/';
	private const PHOTO = '/wp-content/uploads/2026/12/photo.jpg';

	private function block( string $robots ): string {
		return UploadsBlock::apply( $robots, self::PATH );
	}

	/** Google's rules: the groups naming the bot are combined, `*` only without one; the longest rule wins, Allow on a tie. */
	private function may( string $robots, string $agent, string $path ): bool {
		$groups = [];
		$agents = [];
		$naming = false;
		foreach ( explode( "\n", $robots ) as $line ) {
			if ( ! preg_match( '/^\s*(user-agent|allow|disallow)\s*:\s*([^#]*)/i', $line, $m ) ) {
				continue;
			}
			$value = trim( $m[2] );
			if ( 'user-agent' === strtolower( $m[1] ) ) {
				$agents                          = $naming ? $agents : [];
				$agents[]                        = strtolower( $value );
				$groups[ strtolower( $value ) ] ??= [];
				$naming                          = true;
				continue;
			}
			$naming = false;
			foreach ( $agents as $name ) {
				$groups[ $name ][] = [ 'allow' === strtolower( $m[1] ), $value ];
			}
		}
		$best = [ -1, true ];
		foreach ( $groups[ strtolower( $agent ) ] ?? $groups['*'] ?? [] as [ $allow, $value ] ) {
			$pattern = '#^' . str_replace( [ '\*', '\$' ], [ '.*', '$' ], preg_quote( $value, '#' ) ) . '#';
			if ( '' !== $value && preg_match( $pattern, $path ) && ( strlen( $value ) > $best[0] || ( strlen( $value ) === $best[0] && $allow ) ) ) {
				$best = [ strlen( $value ), $allow ];
			}
		}
		return $best[1];
	}

	public function test_default_robots_txt_hides_uploads_from_bots_but_not_from_link_previews(): void {
		$out = $this->block( self::CORE );

		foreach ( [ 'Googlebot', 'Googlebot-Image', 'bingbot', 'SomeScraper' ] as $bot ) {
			self::assertFalse( $this->may( $out, $bot, self::PHOTO ), "$bot: photo" );
			self::assertFalse( $this->may( $out, $bot, self::PATH . '2026/12/report.pdf' ), "$bot: PDF" );
		}
		foreach ( [ 'Googlebot', 'bingbot', 'SomeScraper' ] as $bot ) {
			self::assertTrue( $this->may( $out, $bot, '/2026/12/a-post/' ), "$bot: post" );
			self::assertTrue( $this->may( $out, $bot, self::PATH . 'builder/style-12.css?ver=3' ), "$bot: stylesheet" );
			self::assertTrue( $this->may( $out, $bot, self::PATH . 'builder/script.js' ), "$bot: script" );
			self::assertFalse( $this->may( $out, $bot, '/wp-admin/' ), "$bot: admin" );
		}
		foreach ( [ 'facebookexternalhit', 'Twitterbot', 'LinkedInBot', 'Slackbot', 'WhatsApp' ] as $bot ) {
			self::assertTrue( $this->may( $out, $bot, self::PHOTO ), "$bot: photo" );
			self::assertTrue( $this->may( $out, $bot, '/2026/12/a-post/' ), "$bot: post" );
			self::assertFalse( $this->may( $out, $bot, '/wp-admin/' ), "$bot keeps the rules it had under *" );
		}
		self::assertFalse( $this->may( $out, 'Googlebot-Image', '/wp-content/themes/x/logo.png' ), 'the image crawler is shut out of the whole site' );
	}

	public function test_bots_with_their_own_group_are_covered_too(): void {
		$own = self::CORE . "\nUser-agent: bingbot\nUser-agent: msnbot # old name\nCrawl-delay: 30\nDisallow: /search/\n\nUser-Agent:Yandex\nDisallow: /private/\n";
		$out = $this->block( $own );

		foreach ( [ 'bingbot', 'msnbot', 'Yandex' ] as $bot ) {
			self::assertTrue( $this->may( $own, $bot, self::PHOTO ), "$bot could before" );
			self::assertFalse( $this->may( $out, $bot, self::PHOTO ), $bot );
			self::assertTrue( $this->may( $out, $bot, '/2026/12/a-post/' ), $bot );
		}
		self::assertFalse( $this->may( $out, 'msnbot', '/search/x' ), 'its own rules stay' );
		self::assertStringContainsString( "User-agent: msnbot # old name\nAllow: /wp-content/uploads/*.css\nAllow: /wp-content/uploads/*.js\nDisallow: /wp-content/uploads/\nCrawl-delay: 30\n", $out );
	}

	public function test_every_line_of_the_original_stays_in_order(): void {
		$own = "# Mine\r\nUser-agent: *\r\n# junk\r\nCrawl-delay: 1\r\nDisallow: /*?s=*\r\n\r\nSitemap: https://example.com/sitemap.xml\r\n\r\nUser-agent: GPTBot\r\nDisallow: /\r\n";
		$out = explode( "\n", $this->block( $own ) );
		$at  = -1;
		foreach ( explode( "\r\n", rtrim( $own ) ) as $line ) {
			$found = array_search( $line, array_slice( $out, $at + 1, null, true ), true );
			self::assertNotFalse( $found, $line );
			$at = $found;
		}
	}

	public function test_bots_already_shut_out_of_the_site_get_no_extra_lines(): void {
		$out = $this->block( self::CORE . "\nUser-agent: GPTBot\nDisallow: /\n\nUser-agent: Googlebot-Image\nDisallow: /\n\nUser-agent: GPTBot\nDisallow: /\n" );

		self::assertSame( 2, substr_count( $out, "User-agent: GPTBot\nDisallow: /\n" ) );
		self::assertSame( 1, substr_count( $out, 'User-agent: Googlebot-Image' ) );
		self::assertSame( 1, substr_count( $out, "\nDisallow: " . self::PATH . "\n" ), 'only the * group gets the rule' );
	}

	public function test_a_shut_out_bot_with_an_opening_into_uploads_still_gets_the_rule(): void {
		$own = self::CORE . "\nUser-agent: Slurp\nDisallow: /\nAllow: /wp-content/\n";
		self::assertTrue( $this->may( $own, 'Slurp', self::PHOTO ) );
		self::assertFalse( $this->may( $this->block( $own ), 'Slurp', self::PHOTO ) );
	}

	public function test_a_link_preview_bot_with_its_own_rules_keeps_them(): void {
		$out = $this->block( self::CORE . "\nUser-agent: Twitterbot\nDisallow:\n\nUser-agent: Slackbot\nDisallow: /\n" );

		self::assertSame( 1, substr_count( $out, 'User-agent: Twitterbot' ) );
		self::assertTrue( $this->may( $out, 'Twitterbot', self::PHOTO ) );
		self::assertFalse( $this->may( $out, 'Slackbot', '/' ), 'blocked by the site itself' );
		self::assertStringNotContainsString( 'Slackbot-LinkExpanding', $out, 'a more specific name would undo that' );
		self::assertTrue( $this->may( $out, 'facebookexternalhit', self::PHOTO ) );
	}

	public function test_a_group_shared_with_a_link_preview_bot_blocks_only_the_others(): void {
		$out = $this->block( self::CORE . "\nUser-agent: Twitterbot\nUser-agent: Slurp\nDisallow: /search/\n" );

		self::assertTrue( $this->may( $out, 'Twitterbot', self::PHOTO ) );
		self::assertFalse( $this->may( $out, 'Slurp', self::PHOTO ) );
		self::assertFalse( $this->may( $out, 'Slurp', '/search/x' ) );
	}

	public function test_a_bot_the_site_lets_in_by_name_and_ad_checkers_are_left_alone(): void {
		$out = $this->block( self::CORE . "\nUser-agent: Pinterestbot\nAllow: /wp-content/uploads/\n\nUser-agent: Mediapartners-Google\nDisallow:\n" );

		self::assertTrue( $this->may( $out, 'Pinterestbot', self::PHOTO ) );
		self::assertStringContainsString( "User-agent: Pinterestbot\nAllow: /wp-content/uploads/\n", $out, 'no Disallow ahead of it, for parsers that stop at the first match' );
		self::assertTrue( $this->may( $out, 'Mediapartners-Google', self::PHOTO ) );
		self::assertFalse( $this->may( $out, 'Googlebot', self::PHOTO ) );
	}

	public function test_a_site_closed_to_every_bot_opens_nothing_for_link_previews(): void {
		$out = $this->block( "User-agent: *\nDisallow: /\n" );

		self::assertFalse( $this->may( $out, 'facebookexternalhit', self::PHOTO ) );
		self::assertFalse( $this->may( $out, 'facebookexternalhit', '/' ) );
	}

	public function test_link_previews_get_in_past_the_sites_own_uploads_rule_but_not_past_a_private_subfolder(): void {
		$out = $this->block( "User-agent: *\nDisallow: /wp-content/uploads/\nDisallow: /wp-content/uploads/private/\n" );

		self::assertTrue( $this->may( $out, 'Twitterbot', self::PHOTO ) );
		self::assertFalse( $this->may( $out, 'Twitterbot', self::PATH . 'private/a.jpg' ) );
	}

	public function test_a_file_without_a_general_group_gets_one(): void {
		foreach ( [ '', "User-agent: bingbot\nDisallow: /search/\n" ] as $own ) {
			$out = $this->block( $own );
			self::assertFalse( $this->may( $out, 'SomeScraper', self::PHOTO ) );
			self::assertTrue( $this->may( $out, 'SomeScraper', '/2026/12/a-post/' ) );
		}
	}

	public function test_runs_last_and_only_when_ticked(): void {
		$stored = [];
		Functions\when( 'get_option' )->alias( static function () use ( &$stored ) {
			return $stored;
		} );
		Functions\when( 'wp_get_upload_dir' )->justReturn( [ 'baseurl' => 'https://example.com/wp-content/uploads' ] );

		self::assertSame( self::CORE, ( new Robots( new Options() ) )->blockUploads( self::CORE ) );

		$stored = [ 'robots' => [ 'block_uploads' => true ] ];
		$robots = new Robots( new Options() );
		self::assertSame( $this->block( self::CORE ), $robots->blockUploads( self::CORE ) );

		$robots->register();
		self::assertSame( PHP_INT_MAX, has_filter( 'robots_txt', [ $robots, 'blockUploads' ] ) );
	}

	public function test_the_folder_follows_the_sites_own_setup(): void {
		$base = '';
		Functions\when( 'wp_get_upload_dir' )->alias( static function () use ( &$base ): array {
			return [ 'baseurl' => $base ];
		} );
		Functions\when( 'content_url' )->alias( static fn( string $path = '' ): string => 'https://example.com/wp-content/' . $path );

		foreach ( [
			'https://example.com/wp-content/uploads'         => [ '/wp-content/uploads/', '' ],
			'http://www.example.com/wp-content/uploads'      => [ '/wp-content/uploads/', '' ],
			'https://example.com/files'                      => [ '/files/', '' ],
			'https://example.com/wp-content/uploads/sites/7' => [ '/wp-content/uploads/sites/7/', '' ],
			'https://cdn.example.net/media'                  => [ '/wp-content/uploads/', 'cdn.example.net' ],
			'https://example.com/'                           => [ '', '' ],
		] as $base => [ $path, $host ] ) {
			self::assertSame( [ $path, $host ], [ UploadsBlock::path(), UploadsBlock::otherHost() ], $base );
		}
		self::assertSame( self::CORE, UploadsBlock::apply( self::CORE, '' ), 'never "Disallow: /" by accident' );
	}

	public function test_the_robots_tab_offers_it_and_warns_when_uploads_load_from_elsewhere(): void {
		Functions\when( 'get_option' )->justReturn( [ 'robots' => [ 'block_uploads' => true ] ] );
		Functions\when( 'checked' )->alias( static fn( $a, $b = true ): string => $a === $b ? 'checked' : '' );
		Functions\when( 'selected' )->justReturn( '' );
		Functions\when( 'content_url' )->alias( static fn( string $path = '' ): string => 'https://example.com/wp-content/' . $path );
		foreach ( [ 'esc_html', 'esc_attr', 'esc_textarea', 'esc_html__', 'esc_attr__' ] as $escape ) {
			Functions\when( $escape )->returnArg( 1 );
		}
		$tab = static function ( string $base ): string {
			Functions\when( 'wp_get_upload_dir' )->justReturn( [ 'baseurl' => $base ] );
			ob_start();
			( new \ReflectionMethod( SettingsPage::class, 'renderTab' ) )->invoke( new SettingsPage( new Options() ), 'robots' );
			return (string) ob_get_clean();
		};

		$html = $tab( 'https://example.com/wp-content/uploads' );
		self::assertMatchesRegularExpression( '/name="heirloom_seo\[robots\]\[block_uploads\]" value="1"[^>]* checked/', $html );
		self::assertStringContainsString( 'stay out of /wp-content/uploads/.', $html );
		self::assertStringNotContainsString( 'hseo-inline-notice', $html );

		self::assertStringContainsString( 'Your uploads load from cdn.example.net.', $tab( 'https://cdn.example.net/media' ) );
	}
}
