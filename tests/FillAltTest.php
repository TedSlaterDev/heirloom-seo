<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\HeirloomSeo\Modules\Media\Media;
use OrchardGrove\HeirloomSeo\Settings\Options;

final class FillAltTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'get_option' )->justReturn( [] );
		Functions\when( 'esc_attr' )->alias( static fn( $s ) => htmlspecialchars( (string) $s, ENT_QUOTES ) );
		Functions\when( 'get_post_meta' )->alias( static fn( $id ) => 6 === $id ? '' : 'A "red" barn, $1' );
	}

	private function fill( string $tag, int $id = 5 ): string {
		return ( new Media( new Options() ) )->fillAlt( $tag, 'the_content', $id );
	}

	public function testFillsAMissingOrEmptyAlt(): void {
		$with = ' alt="A &quot;red&quot; barn, $1"';
		$this->assertSame( "<img$with src=\"a.jpg\" />", $this->fill( '<img src="a.jpg" />' ) );
		$this->assertSame( "<img$with src=\"a.jpg\">", $this->fill( '<img src="a.jpg" alt="">' ) );
		$this->assertSame( "<img$with src=\"a.jpg\">", $this->fill( "<img alt=' ' src=\"a.jpg\">" ) );
		$this->assertSame( "<img$with src=\"a.jpg\">", $this->fill( '<img alt src="a.jpg">' ) );
		$this->assertSame( "<picture><source srcset=\"a.webp\"><img$with src=\"a.jpg\"></picture>", $this->fill( '<picture><source srcset="a.webp"><img src="a.jpg"></picture>' ) );
	}

	public function testLeavesTheseAlone(): void {
		foreach ( [ '<img alt="Mine" src="a.jpg">', "<img src=\"a.jpg\" alt='Mine'>", '<img alt=Mine src="a.jpg">', '<img alt="" role="presentation" src="a.jpg">', '<img alt="" aria-hidden="true" src="a.jpg">' ] as $tag ) {
			$this->assertSame( $tag, $this->fill( $tag ) );
		}
		$this->assertSame( '<img src="a.jpg">', $this->fill( '<img src="a.jpg">', 0 ), 'Not in the library.' );
		$this->assertSame( '<img src="a.jpg">', $this->fill( '<img src="a.jpg">', 6 ), 'No alt text there either.' );
	}

	public function testADataAltAttributeIsNotTheAlt(): void {
		$this->assertStringContainsString( 'alt="A &quot;red', $this->fill( '<img data-alt="x" src="a.jpg">' ) );
	}
}
