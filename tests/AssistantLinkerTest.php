<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Tests;

use OrchardGrove\HeirloomSeo\Assistant\Linker;
use PHPUnit\Framework\TestCase as BaseTestCase;

final class AssistantLinkerTest extends BaseTestCase {

	private const URL = 'https://example.com/storm-damage/';

	public function testLinksTheWordsAndTakesThemOffAgain(): void {
		$html = "<!-- wp:paragraph -->\n<p>The city&#8217;s storm&nbsp;damage grew.</p>\n<!-- /wp:paragraph -->";
		$with = Linker::insert( $html, "city's storm damage", self::URL );
		$this->assertSame( "<!-- wp:paragraph -->\n<p>The <a href=\"" . self::URL . "\">city&#8217;s storm&nbsp;damage</a> grew.</p>\n<!-- /wp:paragraph -->", $with );
		$this->assertSame( $html, Linker::remove( $with, "city's storm damage", self::URL ) );
	}

	/** @return array<string,array{0:string}> */
	public static function closed(): array {
		return [
			'a link'         => [ '<p>See <a href="/x/">the storm damage</a>.</p>' ],
			'a heading'      => [ '<h2>The storm damage</h2><p>None.</p>' ],
			'a caption'      => [ '<figure><img src="a.jpg" alt="storm damage"><figcaption>storm damage</figcaption></figure>' ],
			'a quotation'    => [ '<blockquote><p>storm damage everywhere</p></blockquote>' ],
			'a shortcode'    => [ '<p>Look: [gallery title="storm damage"] there.</p>' ],
			'block settings' => [ '<!-- wp:thing {"text":"storm damage"} /-->' ],
			'part of a word' => [ '<p>brainstorm damaged</p>' ],
			'not there'      => [ '<p>Rain.</p>' ],
		];
	}

	/** @dataProvider closed */
	public function testLeavesTheseAlone( string $html ): void {
		$this->assertNull( Linker::insert( $html, 'storm damage', self::URL ) );
	}

	public function testGoesOnAfterAClosedElement(): void {
		$html = '<h2>storm damage</h2><p>The storm damage.</p>';
		$this->assertSame( '<h2>storm damage</h2><p>The <a href="' . self::URL . '">storm damage</a>.</p>', Linker::insert( $html, 'storm damage', self::URL ) );
	}

	public function testWordsWithMarkupInThemAreRefused(): void {
		$this->assertNull( Linker::insert( '<p>a <b>storm</b></p>', '<b>storm</b>', self::URL ) );
		$this->assertNull( Linker::insert( '<p>[x] ok</p>', '[x] ok', self::URL ) );
		$this->assertNull( Linker::insert( '<p>storm</p>', '', self::URL ) );
	}

	public function testUndoLeavesALinkSomebodyChanged(): void {
		$this->assertNull( Linker::remove( '<p><a href="' . self::URL . '" rel="x">storm damage</a></p>', 'storm damage', self::URL ) );
		$this->assertNull( Linker::remove( '<p><a href="https://example.com/other/">storm damage</a></p>', 'storm damage', self::URL ) );
	}

	public function testContextIsPlainText(): void {
		$this->assertSame( [ 'Crews saw the ', 'storm damage', ' & left.' ], Linker::context( '<p>Crews <em>saw</em> the storm damage &amp; left.</p>', 'storm damage' ) );
	}

	public function testContextIsCutBetweenWords(): void {
		[ $before, , $after ] = Linker::context( '<p>Everybody downtown remembers the storm damage because insurance covered nothing.</p>', 'storm damage', 20 );
		$this->assertSame( '…remembers the ', $before );
		$this->assertSame( ' because insurance…', $after );
	}

	public function testFindsLinksToTheSiteItself(): void {
		$html = '<a class="x" href="https://www.example.com/one/?utm=1">1</a> <a href="/two">2</a> <a href="//example.com/three/#top">3</a>'
			. '<a href="https://other.org/example.com/">no</a> <a href="https://example.com/wp-content/a.jpg">no</a> <a href="https://example.community/x">no</a>';
		$this->assertSame( [ 'example.com/one', 'example.com/two', 'example.com/three' ], Linker::internal( $html, 'https://example.com/' ) );
	}
}
