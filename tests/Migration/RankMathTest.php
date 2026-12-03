<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Tests\Migration;

use Brain\Monkey\Functions;
use OrchardGrove\HeirloomSeo\Migration\RankMath;
use OrchardGrove\HeirloomSeo\Tests\TestCase;

/**
 * A post's own Rank Math title and description were copied as written
 * (0.7.33). Rank Math's %var% looks like Heirloom's, but several names differ
 * or mean something else, so %sitedesc%, %currentyear% or %focuskw% printed
 * as the text "%sitedesc%" in the title, and Rank Math's %page% (the "Page 2
 * of 5" text) became Heirloom's bare page number.
 */
final class RankMathTest extends TestCase {

	/**
	 * @return array<string,string> the post's mapped title and description
	 */
	private function map( string $title, string $desc = '' ): array {
		$data = [ 'rank_math_title' => $title, 'rank_math_description' => $desc ];
		Functions\when( 'get_post_meta' )->alias( static fn( $id, $key ) => $data[ $key ] ?? '' );
		$map = ( new RankMath() )->mapPost( 1 );
		return [ $map['_heirloom_seo_title'] ?? '', $map['_heirloom_seo_desc'] ?? '' ];
	}

	public function testSharedVariablesStayAsWritten(): void {
		self::assertSame( [ '%title% %sep% %sitename%', '%excerpt%' ], $this->map( '%title% %sep% %sitename%', '%excerpt%' ) );
	}

	public function testRenamedVariablesTakeHeirloomsName(): void {
		self::assertSame(
			[ '%title% %pagination% %sep% %tagline%', 'By %author% in %term_title%, page %page%, for %search%' ],
			$this->map( '%title% %page% %sep% %sitedesc%', 'By %name% in %term%, page %pagenumber%, for %search_query%' )
		);
	}

	public function testDateVariablesPrintTheWayTheYoastOnesDo(): void {
		self::assertSame( [ 'Best of %%currentyear%% (%%currentmonth%% %%currentday%%, %%currentdate%%)', '' ], $this->map( 'Best of %currentyear% (%currentmonth% %currentday%, %currentdate%)' ) );
	}

	public function testAnyOtherVariableIsMarkedForRemovalAtPrint(): void {
		self::assertSame(
			[ '%title% %%focuskw%% %%customfield%%', 'On %%date%% %%primary_taxonomy_terms%%' ],
			$this->map( '%title% %focuskw% %customfield(subtitle)%', 'On %date(F j, Y)% %primary_taxonomy_terms%' )
		);
	}

	public function testPlainPercentSignsAreLeftAlone(): void {
		self::assertSame( [ 'Save 50% on 20% of it', '100%' ], $this->map( 'Save 50% on 20% of it', '100%' ) );
	}
}
