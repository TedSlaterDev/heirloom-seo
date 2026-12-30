<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\HeirloomSeo\Assistant\Drafts;
use OrchardGrove\HeirloomSeo\Assistant\ExcerptTask;
use OrchardGrove\HeirloomSeo\Assistant\Merges;
use OrchardGrove\HeirloomSeo\Assistant\Runner;
use OrchardGrove\HeirloomSeo\Assistant\Settings;
use OrchardGrove\HeirloomSeo\Assistant\Task;
use WP_Error;
use WP_Post;
use WP_Term;

final class AssistantTasksTest extends AssistantTestCase {

	/** @var array<int,WP_Post> */
	private array $posts = [];

	/** @var array<int,array<string,string>> */
	private array $updates = [];

	private WP_Term $term;

	protected function setUp(): void {
		parent::setUp();
		$this->setUpKeys();
		$long        = str_repeat( 'The council voted on the new bridge after a long night. ', 5 );
		$this->posts = [ 7 => new WP_Post( [ 'ID' => 7, 'post_title' => 'Bridge vote &amp; more', 'post_content' => "<p>$long</p>" ] ) ];
		$this->term  = new WP_Term( [ 'term_id' => 3, 'name' => 'Bridges', 'count' => 9 ] );
		Functions\when( 'get_post' )->alias( fn( $id ) => $this->posts[ $id instanceof WP_Post ? $id->ID : (int) $id ] ?? null );
		Functions\when( 'get_term' )->alias( fn( $id ) => 3 === (int) $id ? $this->term : null );
		Functions\when( 'clean_post_cache' )->justReturn( true );
		Functions\when( 'is_post_type_viewable' )->justReturn( true );
		$test            = $this;
		$GLOBALS['wpdb'] = new class( $test ) {
			public string $posts   = 'wp_posts';
			public string $options = 'wp_options';
			public string $postmeta = 'wp_postmeta';
			public string $termmeta = 'wp_termmeta';
			public function __construct( private AssistantTasksTest $test ) {}
			public function update( string $table, array $data, array $where ): int {
				$this->test->wrote( $where['ID'], $data );
				return 1;
			}
			public function prepare( string $sql ): string {
				return $sql;
			}
			public function query(): int {
				return 1;
			}
			public function get_col_charset(): string {
				return 'utf8mb4';
			}
		};
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	/** @param array<string,string> $data */
	public function wrote( int $id, array $data ): void {
		$this->updates[] = $data;
		foreach ( $data as $key => $value ) {
			$this->posts[ $id ]->$key = $value;
		}
	}

	private function task( string $key ): Task {
		return Task::all( new Settings() )[ $key ];
	}

	public function testARunLeavesADraftAndSavesNothing(): void {
		$text            = 'After a long night, the council settles the fight over the bridge.';
		$this->answers[] = self::claude( [ 'excerpt' => "“{$text}”" ] );
		$runner          = new Runner( new Settings() );
		$this->assertSame( 'draft', $runner->run( $this->task( 'excerpt' ), 7 )['state'] );
		$this->assertSame( $text, Drafts::get( 'excerpt', 7 )['value'], 'Without the quotation marks around it.' );
		$this->assertSame( '', $this->posts[7]->post_excerpt );
		$this->assertSame( [], $this->updates );
		$this->assertSame( 250, $runner->cost, '2,000 tokens in at $0.10 and 100 out at $0.50 a million.' );
		$this->assertStringContainsString( 'Bridge vote & more', $this->sent()['messages'][0]['content'][0]['text'] );

		// Again, from another tab: the draft is there, so nothing is asked or paid.
		$runner->run( $this->task( 'excerpt' ), 7 );
		$this->assertCount( 1, $this->requests );
	}

	public function testHiddenAndPasswordedPostsAreNeverSent(): void {
		$this->posts[7]->post_password = 'x';
		$this->assertSame( 'nothing', ( new Runner( new Settings() ) )->run( $this->task( 'excerpt' ), 7 )['state'] );
		$this->posts[7]->post_password                   = '';
		$this->meta['post'][7]['_heirloom_seo_noindex'] = '1';
		$this->assertIsString( $this->task( 'excerpt' )->question( 7 ) );
		$this->assertSame( [], $this->requests );
	}

	public function testACategorysHeadlinesLeaveOutHiddenPosts(): void {
		$more = [];
		foreach ( range( 20, 45 ) as $id ) {
			$more[] = $this->posts[ $id ] = new WP_Post( [ 'ID' => $id, 'post_title' => "Story {$id}" ] );
		}
		$this->meta['post'][20]['_heirloom_seo_noindex']    = '1';
		$this->meta['post'][21]['_heirloom_seo_ai_exclude'] = '1';
		Functions\when( 'get_posts' )->alias( static fn( $args ) => array_slice( $more, 0, $args['numberposts'] ) );
		$text = $this->task( 'category' )->question( 3 )['text'];
		$this->assertStringNotContainsString( 'Story 20', $text );
		$this->assertStringNotContainsString( 'Story 21', $text );
		$this->assertStringContainsString( 'Story 22', $text );
		$this->assertSame( 20, substr_count( $text, 'Story' ), 'The next ones take their place.' );

		$more = array_slice( $more, 0, 2 );
		Functions\when( 'get_posts' )->alias( static fn() => $more );
		$this->assertIsString( $this->task( 'category' )->question( 3 ), 'Nothing left to tell the model.' );
	}

	public function testARefusalIsPassedOverButANetworkProblemIsNot(): void {
		$runner        = new Runner( new Settings() );
		$this->answers = [ new WP_Error( 'http', 'down' ) ];
		$this->assertSame( 'failed', $runner->run( $this->task( 'excerpt' ), 7 )['state'] );
		$this->assertArrayNotHasKey( Drafts::passedKey( 'excerpt' ), $this->meta['post'][7] ?? [] );
		$this->answers = [ self::claude( [], 'refusal' ) ];
		$runner->run( $this->task( 'excerpt' ), 7 );
		$this->assertSame( 'failed', $this->meta['post'][7][ Drafts::passedKey( 'excerpt' ) ] );
	}

	public function testAWrongKeyStopsTheRunAndPassesNothingOver(): void {
		$this->answers = [ [ 401, [ 'error' => [ 'message' => 'x' ] ] ] ];
		$this->assertInstanceOf( WP_Error::class, ( new Runner( new Settings() ) )->run( $this->task( 'excerpt' ), 7 ) );
		$this->assertSame( [], $this->meta );
	}

	public function testSavingAnExcerptWritesOnlyTheExcerptAndUndoTakesItBack(): void {
		$task = $this->task( 'excerpt' );
		$this->assertTrue( $task->save( 7, " The council's vote.\n" ) );
		$this->assertSame( [ [ 'post_excerpt' => "The council's vote." ] ], $this->updates, 'No modified date, no hooks.' );
		$this->assertSame( 'taken', $task->save( 7, 'Another.' )->get_error_code() );
		$this->assertTrue( $task->undo( Drafts::entries()[0] ) );
		$this->assertSame( '', $this->posts[7]->post_excerpt );
	}

	public function testUndoLeavesWhatWasChangedSince(): void {
		$task = $this->task( 'excerpt' );
		$task->save( 7, 'The vote.' );
		$this->posts[7]->post_excerpt = 'My own words.';
		$this->assertSame( 'changed', $task->undo( Drafts::entries()[0] )->get_error_code() );
		$this->assertSame( 'My own words.', $this->posts[7]->post_excerpt );
	}

	public function testAnEmptiedDraftIsNotSaved(): void {
		foreach ( [ 'excerpt' => 7, 'alt' => 7, 'category' => 3 ] as $key => $id ) {
			$this->assertSame( 'empty', $this->task( $key )->save( $id, '  ' )->get_error_code(), $key );
		}
		$this->assertSame( [], $this->updates );
	}

	public function testACategoryGetsItsSeoDescriptionUnlessTheOwnerWantsTheOther(): void {
		$this->assertTrue( $this->task( 'category' )->save( 3, 'Bridges, built and broken.' ) );
		$this->assertSame( 'Bridges, built and broken.', $this->meta['term'][3]['_heirloom_seo_desc'] );
		$this->assertTrue( $this->task( 'category' )->undo( Drafts::entries()[0] ) );
		$this->assertArrayNotHasKey( '_heirloom_seo_desc', $this->meta['term'][3] );

		$this->setUpKeys( [ 'category_target' => 'description' ] );
		$got = null;
		Functions\when( 'wp_update_term' )->alias(
			function ( $id, $tax, $args ) use ( &$got ) {
				$got                     = [ $id, $tax, $args ];
				$this->term->description = $args['description'];
				return [];
			}
		);
		$this->assertTrue( $this->task( 'category' )->save( 3, 'Bridges.' ) );
		$this->assertSame( [ 3, 'category', [ 'description' => 'Bridges.' ] ], $got );
		$this->assertArrayNotHasKey( '_heirloom_seo_desc', $this->meta['term'][3] );
	}

	public function testAltTextAlreadyThereIsLeftAlone(): void {
		$this->meta['post'][7]['_wp_attachment_image_alt'] = 'Mine';
		$this->assertSame( 'taken', $this->task( 'alt' )->save( 7, 'Theirs' )->get_error_code() );
		$this->assertSame( 'Mine', $this->meta['post'][7]['_wp_attachment_image_alt'] );
	}

	public function testLinksNeedATickAndTheRightToSaveHtml(): void {
		$this->posts[8]                                   = new WP_Post( [ 'ID' => 8, 'post_title' => 'Old bridge' ] );
		$this->meta['post'][7][ Drafts::draftKey( 'links' ) ] = [ 'value' => [ [ 'id' => 8, 'words' => 'new bridge', 'why' => '' ], [ 'id' => 8, 'words' => 'long night', 'why' => '' ] ] ];
		Functions\when( 'get_permalink' )->justReturn( 'https://example.com/old-bridge/' );
		Functions\when( 'get_post_status' )->justReturn( 'publish' );
		Functions\when( 'add_filter' )->justReturn( true );
		Functions\when( 'remove_filter' )->justReturn( true );
		$saved = [];
		Functions\when( 'wp_update_post' )->alias(
			static function ( $post ) use ( &$saved ) {
				$saved[] = $post;
				return $post['ID'];
			}
		);
		$task = $this->task( 'links' );
		$this->assertSame( 'empty', $task->save( 7, [ -1 ] )->get_error_code() );
		Functions\when( 'current_user_can' )->justReturn( false );
		$this->assertSame( 'rights', $task->save( 7, [ 0 ] )->get_error_code() );
		$this->assertSame( [], $saved );
		Functions\when( 'current_user_can' )->justReturn( true );
		$this->assertTrue( $task->save( 7, [ 0 ] ) );
		$this->assertSame( 1, substr_count( $saved[0]['post_content'], '<a ' ), 'Only the ticked one.' );
		$this->assertStringContainsString( '<a href="https://example.com/old-bridge/">new bridge</a>', $saved[0]['post_content'] );
	}

	public function testMergesKeepOnlyRealCategoriesEachOnce(): void {
		$answer = [
			'groups' => [
				[ 'keep' => 1, 'merge' => [ 2, 2, 1, 99 ], 'why' => '<b>Same thing</b>' ],
				[ 'keep' => 2, 'merge' => [ 3 ], 'why' => 'Used above' ],
				[ 'keep' => 77, 'merge' => [ 3 ], 'why' => 'Invented' ],
				[ 'keep' => 4, 'merge' => [ 4 ], 'why' => 'Itself' ],
				[ 'keep' => 4, 'merge' => [ 2, 5 ], 'why' => '' ],
			],
		];
		$this->assertSame(
			[ [ 'keep' => 1, 'merge' => [ 2 ], 'why' => 'Same thing' ], [ 'keep' => 4, 'merge' => [ 5 ], 'why' => '' ] ],
			Merges::read( $answer, [ 1, 2, 3, 4, 5 ] )
		);
		$this->assertSame( [], Merges::read( [], [ 1, 2 ] ) );
	}
}
