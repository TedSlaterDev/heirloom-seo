<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\HeirloomSeo\Context;
use OrchardGrove\HeirloomSeo\Modules\Ai\LlmsTxt;
use OrchardGrove\HeirloomSeo\Modules\Schema\Schema;
use OrchardGrove\HeirloomSeo\Settings\Options;

/**
 * 0.7.41: /llms.txt and the JSON-LD are plain text, but WordPress hands their
 * strings over HTML-escaped. The site name and tagline are stored through
 * esc_html() ("won&#039;t", "&amp;"), titles come back texturized (&#8217;),
 * term and display names keep &amp;. Both outputs decode them, once.
 */
final class PlainTextTest extends TestCase {

	/** @var array<string,mixed> */
	private array $store = [];

	/** @var array<string,string> */
	private array $bloginfo = [];

	protected function setUp(): void {
		parent::setUp();
		Context::reset();
		$this->store    = [];
		$this->bloginfo = [
			'name'        => 'Smith &amp; Co&#039;s Report',
			'description' => 'Covering the news the media won&#039;t cover.',
			'language'    => 'en-US',
		];
		Functions\when( 'get_option' )->alias( fn( $name, $fallback = false ) => $this->store[ $name ] ?? $fallback );
		Functions\when( 'get_bloginfo' )->alias( fn( $show = '' ) => $this->bloginfo[ $show ] ?? '' );
	}

	protected function tearDown(): void {
		Context::reset();
		parent::tearDown();
	}

	/** @param array<string,mixed> $ai */
	private function options( array $ai = [] ): Options {
		// No posts or pages listed: the heading and summary are what's under test.
		$this->store[ Options::OPTION ] = [ 'ai' => $ai + [ 'llms_max_posts' => 0, 'llms_pages_mode' => 'selected' ] ];
		return new Options();
	}

	private function llms( array $ai = [] ): string {
		$llms = new LlmsTxt( $this->options( $ai ) );
		return ( fn() => $this->buildIndex() )->call( $llms );
	}

	// /llms.txt --------------------------------------------------------------

	public function testTheHeadingAndSummaryAreDecoded(): void {
		$this->assertSame( "# Smith & Co's Report\n\n> Covering the news the media won't cover.\n", $this->llms() );
	}

	public function testASummaryTypedInTheSettingsIsDecodedToo(): void {
		$this->assertSame( "# Smith & Co's Report\n\n> Q&A, “quoted” …\n", $this->llms( [ 'llms_intro' => 'Q&amp;A, &ldquo;quoted&rdquo; &hellip;' ] ) );
	}

	public function testALiteralLessThanInTheNameSurvives(): void {
		// Stored as "I &lt;3 NY". Decoding before stripping tags would turn it into
		// "<3 NY", which strip_tags reads as the start of a tag and eats.
		$this->bloginfo['name'] = 'I &lt;3 NY';
		$this->assertStringStartsWith( "# I <3 NY\n\n", $this->llms() );
	}

	public function testADecodedLineBreakCannotSplitTheHeading(): void {
		$this->bloginfo['name'] = 'Smith&#10;&#10;Co';
		$this->assertStringStartsWith( "# Smith Co\n\n> ", $this->llms() );
	}

	public function testEachValueIsDecodedOnlyOnce(): void {
		$this->bloginfo['name'] = 'Writing &amp;amp; in HTML';
		$this->assertStringStartsWith( "# Writing &amp; in HTML\n\n", $this->llms() );
	}

	public function testManualContentIsServedAsWritten(): void {
		$content = "# Q&amp;A\n\nHand-written.";
		$this->assertSame( $content, $this->llms( [ 'llms_mode' => 'manual', 'llms_content' => $content ] ) );
	}

	// JSON-LD ----------------------------------------------------------------

	/** @return array{json:string,graph:array<int,array<string,mixed>>} */
	private function homeSchema(): array {
		foreach ( [ 'is_404', 'is_search', 'is_front_page', 'is_singular', 'is_author', 'is_post_type_archive', 'is_category', 'is_tag', 'is_tax', 'is_date', 'is_feed', 'is_paged' ] as $fn ) {
			Functions\when( $fn )->justReturn( false );
		}
		Functions\when( 'is_home' )->justReturn( true );
		Functions\when( 'get_queried_object' )->justReturn( null );
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'wp_json_encode' )->alias( static fn( $data, $flags = 0 ) => json_encode( $data, $flags ) );

		ob_start();
		( new Schema( $this->options() ) )->render();
		$html = (string) ob_get_clean();

		$this->assertSame( 1, preg_match( '#<script type="application/ld\+json">(.*)</script>#s', $html, $m ), $html );
		return [ 'json' => $m[1], 'graph' => json_decode( $m[1], true )['@graph'] ];
	}

	/** @param array<int,array<string,mixed>> $graph */
	private static function node( array $graph, string $type ): array {
		foreach ( $graph as $node ) {
			if ( in_array( $type, (array) $node['@type'], true ) ) {
				return $node;
			}
		}
		return [];
	}

	public function testTheSiteNameAndTaglineAreDecoded(): void {
		$graph = $this->homeSchema()['graph'];

		$this->assertSame( "Smith & Co's Report", self::node( $graph, 'WebSite' )['name'] );
		$this->assertSame( "Covering the news the media won't cover.", self::node( $graph, 'WebSite' )['description'] );
		$this->assertSame( "Smith & Co's Report", self::node( $graph, 'Organization' )['name'] );
		$this->assertSame( "Smith & Co's Report", self::node( $graph, 'WebPage' )['name'] );
	}

	public function testDecodedAngleBracketsAreWrittenAsUnicodeEscapes(): void {
		// A name typed as "&lt;!--&lt;script&gt;" decodes to "<!--<script>". Raw in
		// the script element, that makes the browser read past its closing tag and
		// swallow the rest of the page.
		$this->bloginfo['name'] = 'Club &lt;!--&lt;script&gt;';
		$schema                 = $this->homeSchema();

		$this->assertSame( 'Club <!--<script>', self::node( $schema['graph'], 'WebSite' )['name'] );
		$this->assertStringNotContainsString( '<', $schema['json'] );
		$this->assertStringContainsString( 'Club \\u003C!--\\u003Cscript\\u003E', $schema['json'] );
	}

	public function testDecodingWalksNestedNodesKeepsKeysAndLeavesOtherValuesAlone(): void {
		$decode = static fn( $value ) => ( static fn() => self::decodeStrings( $value ) )->bindTo( null, Schema::class )();
		$in     = [
			'name'   => 'JD Vance&#8217;s audition &#038; more',
			'nested' => [ [ 'name' => 'News &amp; Views', 'position' => 2 ] ],
			'url'    => 'https://example.com/?a=1&copy=2', // no semicolon: not an entity
			'twice'  => 'Writing &amp;amp; in HTML',
			'flag'   => true,
			'none'   => null,
		];

		$this->assertSame(
			[
				'name'   => 'JD Vance’s audition & more',
				'nested' => [ [ 'name' => 'News & Views', 'position' => 2 ] ],
				'url'    => 'https://example.com/?a=1&copy=2',
				'twice'  => 'Writing &amp; in HTML',
				'flag'   => true,
				'none'   => null,
			],
			$decode( $in )
		);
	}
}
