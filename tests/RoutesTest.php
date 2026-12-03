<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\HeirloomSeo\Modules\Ai\LlmsTxt;
use OrchardGrove\HeirloomSeo\Modules\IndexNow\IndexNow;
use OrchardGrove\HeirloomSeo\Modules\Sitemaps\Sitemaps;
use OrchardGrove\HeirloomSeo\Settings\Options;

/**
 * WordPress takes public query vars from the query string on any path, ahead
 * of the matched rewrite rule's. So /?heirloom_sitemap=legacy answered the
 * home page with a cacheable 301 to /sitemap.xml (and =index / =news with a
 * sitemap, ?heirloom_llms=index with llms.txt …), which a page cache keyed by
 * path alone then served as the home page to everyone. Heirloom's routing vars
 * now count only as its rewrite rules set them (WP::$matched_query).
 */
final class RoutesTest extends TestCase {

	/** @var array<string,mixed> */
	private array $store = [];

	protected function setUp(): void {
		parent::setUp();
		$this->store = [ 'permalink_structure' => '/%year%/%monthnum%/%postname%/' ];
		Functions\when( 'get_option' )->alias( fn( $name, $fallback = false ) => $this->store[ $name ] ?? $fallback );
		$_GET  = [];
		$_POST = [];
	}

	protected function tearDown(): void {
		$_GET  = [];
		$_POST = [];
		unset( $GLOBALS['wp'] );
		parent::tearDown();
	}

	public function testAQueryStringCannotTurnAPageIntoARedirectToTheSitemap(): void {
		$this->request( '', [ 'heirloom_sitemap' => 'legacy' ] );

		self::assertSame( [ 'page' => '' ], $this->sitemaps()->routeVars( [ 'page' => '', 'heirloom_sitemap' => 'legacy' ] ) );
	}

	public function testAQueryStringCannotOverrideTheSitemapRuleItself(): void {
		// /sitemap.xml?heirloom_sitemap=legacy would answer /sitemap.xml with a 301 to itself.
		$this->request( 'heirloom_sitemap=index', [ 'heirloom_sitemap' => 'legacy' ] );
		self::assertSame( [ 'heirloom_sitemap' => 'index' ], $this->sitemaps()->routeVars( [ 'heirloom_sitemap' => 'legacy' ] ) );

		// /sitemap-pt_post-2.xml?heirloom_sm_page=999999 would cache a 404 under the real page's path.
		$this->request( 'heirloom_sitemap=sub&heirloom_sm_type=pt_post&heirloom_sm_page=2', [ 'heirloom_sm_page' => '999999' ] );
		self::assertSame(
			[ 'heirloom_sitemap' => 'sub', 'heirloom_sm_type' => 'pt_post', 'heirloom_sm_page' => '2' ],
			$this->sitemaps()->routeVars( [ 'heirloom_sitemap' => 'sub', 'heirloom_sm_type' => 'pt_post', 'heirloom_sm_page' => '999999' ] )
		);
	}

	public function testThePostedFormIsCheckedToo(): void {
		$this->request( '', [] );
		$_POST['heirloom_sitemap'] = 'news';

		self::assertSame( [], $this->sitemaps()->routeVars( [ 'heirloom_sitemap' => 'news' ] ) );
	}

	public function testRewrittenRequestsAreUntouched(): void {
		$this->request( 'heirloom_sitemap=legacy&heirloom_sm_type=post&heirloom_sm_page=', [ 'utm_source' => 'x' ] );
		$vars = [ 'heirloom_sitemap' => 'legacy', 'heirloom_sm_type' => 'post', 'heirloom_sm_page' => '' ];

		self::assertSame( $vars, $this->sitemaps()->routeVars( $vars ) );
	}

	public function testWithPlainPermalinksTheQueryStringIsTheRoute(): void {
		$this->store['permalink_structure'] = '';
		$this->request( '', [ 'heirloom_sitemap' => 'index' ] );

		self::assertSame( [ 'heirloom_sitemap' => 'index' ], $this->sitemaps()->routeVars( [ 'heirloom_sitemap' => 'index' ] ) );
	}

	public function testLlmsTxtAndTheIndexNowKeyOnlyThroughTheirRules(): void {
		$this->request( 'page=&pagename=about', [ 'heirloom_llms' => 'index', 'heirloom_indexnow_key' => '1' ] );

		self::assertSame( [ 'pagename' => 'about' ], LlmsTxt::routeVars( [ 'pagename' => 'about', 'heirloom_llms' => 'index' ] ) );
		self::assertSame( [ 'pagename' => 'about' ], ( new IndexNow( new Options() ) )->routeVars( [ 'pagename' => 'about', 'heirloom_indexnow_key' => '1' ] ) );

		$this->request( 'heirloom_llms=index', [ 'heirloom_llms' => '' ] );
		self::assertSame( [ 'heirloom_llms' => 'index' ], LlmsTxt::routeVars( [ 'heirloom_llms' => '' ] ), 'an empty value cannot switch /llms.txt off either' );
	}

	/** @param array<string,string> $get */
	private function request( string $matched_query, array $get ): void {
		$GLOBALS['wp'] = (object) [ 'matched_query' => $matched_query ];
		$_GET          = $get;
	}

	private function sitemaps(): Sitemaps {
		return new Sitemaps( new Options() );
	}
}
