<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Tests;

use OrchardGrove\HeirloomSeo\Assistant\Models;
use OrchardGrove\HeirloomSeo\Assistant\Settings;
use OrchardGrove\HeirloomSeo\Assistant\Spend;

final class AssistantModelsTest extends AssistantTestCase {

	public function testEveryPickIsOfferedAndPriced(): void {
		foreach ( Models::TASKS as $task ) {
			foreach ( Settings::allProviders() as $provider ) {
				$pick = Models::recommended( $task, $provider );
				$this->assertContains( $pick, Models::available( $provider ) );
				$this->assertNotNull( Models::price( $pick ), $pick );
				$this->assertNotSame( '', Models::reason( $task ) );
			}
		}
	}

	public function testAnUnknownModelHasNoPriceRatherThanAGuess(): void {
		$this->assertNull( Models::price( 'claude-opus-7' ) );
		$this->assertNull( Models::price( 'gpt-6.2-sol-turbo' ) );
		$this->assertNull( Models::estimate( 'excerpt', 100, null ) );
		// A dated copy is the same model.
		$this->assertSame( [ 1.0, 5.0 ], Models::price( 'claude-haiku-4-5-20251001' ) );
	}

	public function testUsableKeepsWhatTheJobsCanUseNewestFirst(): void {
		$got = Models::usable( 'openai', [ 'gpt-4o', 'gpt-6-luna', 'gpt-6.2-sol', 'gpt-6.2-sol-2026-11-02', 'gpt-5.4-2026-03-05', 'gpt-5.4-2026-01-02', 'gpt-6.2-codex', 'gpt-audio-2', 'dall-e-9', 'gpt-5.10', 'gpt-5.9', 'text-embedding-4', 'claude-opus-5-6' ] );
		$this->assertSame( [ 'gpt-6.2-sol', 'gpt-6-luna', 'gpt-5.10', 'gpt-5.9', 'gpt-5.4-2026-03-05' ], $got );

		$got = Models::usable( 'anthropic', [ 'claude-3-5-haiku-20241022', 'claude-haiku-4-5-20251001', 'claude-haiku-5-5', 'claude-opus-5-6', 'claude-opus-4-1-20250805' ] );
		$this->assertSame( [ 'claude-opus-5-6', 'claude-haiku-5-5', 'claude-haiku-4-5-20251001' ], $got );
	}

	public function testRefreshNamesOnlyWhatIsNewSinceTheLastRefresh(): void {
		$list            = static fn( string ...$ids ): array => [ 200, [ 'data' => array_map( static fn( $id ) => [ 'id' => $id ], $ids ) ] ];
		$this->answers[] = $list( 'claude-haiku-5-5', 'claude-opus-5' );
		$this->assertSame( [], Models::refresh( 'anthropic', 'k' ), 'The first refresh has nothing to compare with.' );
		$this->answers[] = $list( 'claude-haiku-6', 'claude-haiku-5-5', 'claude-opus-5' );
		$this->assertSame( [ 'claude-haiku-6' ], Models::refresh( 'anthropic', 'k' ) );
		$this->assertContains( 'claude-haiku-6', Models::available( 'anthropic' ) );
		$this->assertGreaterThan( 0, Models::refreshedAt( 'anthropic' ) );
		$this->assertSame( 0, Models::refreshedAt( 'openai' ) );
	}

	public function testAnEmptyListKeepsTheOneBefore(): void {
		$before          = Models::available( 'openai' );
		$this->answers[] = [ 200, [ 'data' => [ [ 'id' => 'whisper-9' ] ] ] ];
		$this->assertSame( 'none', Models::refresh( 'openai', 'k' )->get_error_code() );
		$this->assertSame( $before, Models::available( 'openai' ) );
	}

	public function testARetiredPickGivesWayToTheSameFamily(): void {
		$this->options[ Models::OPTION ] = [ 'anthropic' => [ 'ids' => [ 'claude-opus-7', 'claude-haiku-7' ], 'updated' => 1 ] ];
		$this->assertSame( 'claude-haiku-7', Models::recommended( 'excerpt', 'anthropic' ) );
		$this->assertSame( 'claude-opus-7', Models::recommended( 'merge', 'anthropic' ), 'No Sonnet left: the first there is.' );
	}

	public function testEffortOnlyWhereAModelTakesIt(): void {
		$this->assertSame( 'low', Models::effort( 'claude-haiku-5-5', 'low' ) );
		$this->assertSame( '', Models::effort( 'claude-haiku-4-5-20251001', 'low' ) );
		$this->assertSame( '', Models::effort( 'claude-sonnet-4-5', 'low' ) );
		$this->assertSame( 'low', Models::effort( 'claude-opus-4-5', 'low' ) );
		$this->assertSame( 'medium', Models::effort( 'gpt-6-luna', 'medium' ) );
	}

	public function testEstimatesAndTheirWording(): void {
		// 1,000 excerpts at 1,900 tokens in and 250 out.
		$this->assertEqualsWithDelta( 0.315, Models::estimate( 'excerpt', 1000, [ 0.1, 0.5 ] ), 0.0001 );
		// One request about 600 categories, not 600 requests.
		$this->assertLessThan( 0.1, Models::estimate( 'merge', 600, [ 2.0, 10.0 ] ) );
		$this->assertSame( 'less than $0.01', Spend::format( 0.004 ) );
		$this->assertSame( '$0.00', Spend::format( 0.0 ) );
		$this->assertSame( '$1.25', Spend::format( 1.25 ) );
	}
}
