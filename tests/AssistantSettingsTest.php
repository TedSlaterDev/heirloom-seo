<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\HeirloomSeo\Assistant\Screen;
use OrchardGrove\HeirloomSeo\Assistant\Settings;
use OrchardGrove\HeirloomSeo\Settings\Options;

final class AssistantSettingsTest extends AssistantTestCase {

	public function testAnEmptyKeyFieldKeepsTheSavedKeyAndRemoveTakesItOut(): void {
		$this->setUpKeys();
		( new Settings() )->save( [ 'keys' => [ 'anthropic' => '', 'openai' => " sk-proj-1234567890 \n" ] ] );
		$s = new Settings();
		$this->assertSame( 'sk-ant-secret-ABCD', $s->key( 'anthropic' ) );
		$this->assertSame( 'sk-proj-1234567890', $s->key( 'openai' ) );

		$s->save( [ 'remove' => [ 'anthropic' => '1' ] ] );
		$this->assertSame( [ 'openai' ], ( new Settings() )->providers() );
	}

	public function testWhatIsNotAKeyIsNotSaved(): void {
		$this->setUpKeys();
		( new Settings() )->save( [ 'keys' => [ 'anthropic' => 'clé' ] ] );
		$this->assertSame( 'sk-ant-secret-ABCD', ( new Settings() )->key( 'anthropic' ) );
	}

	public function testAChoiceFallsBackWhenItsProviderHasNoKey(): void {
		$this->setUpKeys( [ 'models' => [ 'excerpt' => 'openai:gpt-6-luna', 'alt' => 'anthropic:claude-opus-5-6' ] ] );
		$s = new Settings();
		$this->assertSame( [ 'provider' => 'anthropic', 'model' => 'claude-haiku-5-5' ], $s->choice( 'excerpt' ) );
		$this->assertSame( 'claude-opus-5-6', $s->choice( 'alt' )['model'] );
		$this->options = [];
		$this->assertNull( ( new Settings() )->choice( 'excerpt' ) );
	}

	public function testOwnPricesWinAndEmptyingThemGoesBack(): void {
		$this->setUpKeys();
		$s = new Settings();
		$s->save( [ 'prices' => [ 'claude-haiku-5-5' => [ 'in' => '0,2', 'out' => '1' ], 'claude-next-9' => [ 'in' => '3', 'out' => '' ], '<b>' => [ 'in' => '1', 'out' => '1' ] ] ] );
		$this->assertSame( [ 0.2, 1.0 ], $s->price( 'claude-haiku-5-5' ) );
		$this->assertNull( $s->price( 'claude-next-9' ), 'Half a price is none.' );
		$s->save( [ 'prices' => [ 'claude-haiku-5-5' => [ 'in' => '', 'out' => '' ] ] ] );
		$this->assertSame( [ 0.1, 0.5 ], $s->price( 'claude-haiku-5-5' ) );
	}

	public function testChoicesThatAreNotModelsAreDropped(): void {
		$this->setUpKeys();
		$s = new Settings();
		$s->save( [ 'models' => [ 'excerpt' => 'anthropic:claude-opus-5-6', 'alt' => 'https://evil.example/x' ], 'category_target' => 'elsewhere' ] );
		$this->assertSame( 'anthropic:claude-opus-5-6', $s->savedChoice( 'excerpt' ) );
		$this->assertSame( '', $s->savedChoice( 'alt' ) );
		$this->assertSame( 'seo', $s->categoryTarget() );
		$this->assertFalse( $s->linksOn() );
	}

	public function testTheSetupTabNeverPrintsAKey(): void {
		$this->setUpKeys( [ 'keys' => [ 'anthropic' => 'sk-ant-secret-ABCD', 'openai' => 'sk-proj-hidden-WXYZ' ], 'notes' => 'Plain words.' ] );
		$html = $this->render( 'setup' );
		$this->assertStringNotContainsString( 'sk-', $html );
		$this->assertStringNotContainsString( 'secret', $html );
		$this->assertStringContainsString( 'ends in ABCD', $html );
		$this->assertStringContainsString( 'ends in WXYZ', $html );
		$this->assertStringContainsString( 'Plain words.', $html );
		$this->assertStringContainsString( 'Recommended: claude-haiku-5-5', $html );
		$this->assertStringContainsString( '$0.10 in, $0.50 out per million tokens. Estimate for 1,000: $0.32.', $html );
	}

	public function testWithoutAKeyTheJobsPointToSetup(): void {
		$this->assertStringContainsString( 'Add a key to start', $this->render( 'excerpt' ) );
		$this->assertStringContainsString( 'Your API keys', $this->render( '' ), 'Setup opens first.' );
	}

	public function testLinksStayOffUntilTurnedOn(): void {
		$this->setUpKeys();
		$this->assertStringContainsString( 'Internal links are off', $this->render( 'links' ) );
	}

	private function render( string $tab ): string {
		$this->stubAdmin();
		$_GET['tab'] = $tab;
		ob_start();
		( new Screen( new Options() ) )->render();
		unset( $_GET['tab'] );
		return (string) ob_get_clean();
	}

	private function stubAdmin(): void {
		foreach ( [ 'esc_html', 'esc_attr', 'esc_textarea', 'esc_html__', 'esc_attr__', 'wp_unslash', 'sanitize_key', 'admin_url', 'number_format_i18n' ] as $same ) {
			Functions\when( $same )->alias( static fn( $s ) => (string) $s );
		}
		Functions\when( 'number_format_i18n' )->alias( static fn( $n, $d = 0 ) => number_format( (float) $n, (int) $d ) );
		foreach ( [ 'esc_html_e', 'esc_attr_e' ] as $echo ) {
			Functions\when( $echo )->alias( static function ( $s ): void {
				echo $s; // phpcs:ignore
			} );
		}
		foreach ( [ 'wp_nonce_field', 'submit_button' ] as $void ) {
			Functions\when( $void )->justReturn( '' );
		}
		foreach ( [ 'checked', 'selected' ] as $mark ) {
			Functions\when( $mark )->alias( static fn( $a, $b = true ) => (string) $a === (string) $b ? " $mark" : '' );
		}
		Functions\when( 'add_query_arg' )->alias( static fn( $args, $url ) => $url . '?' . http_build_query( $args ) );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'wp_count_terms' )->justReturn( 40 );
		Functions\when( 'date_i18n' )->alias( static fn( $f, $t ) => gmdate( $f, $t ) );
		$GLOBALS['wpdb'] = new class() {
			public string $postmeta = 'wp_postmeta';
			public string $termmeta = 'wp_termmeta';
			public function prepare( string $sql ): string {
				return $sql;
			}
			public function get_var(): string {
				return '0';
			}
		};
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}
}
