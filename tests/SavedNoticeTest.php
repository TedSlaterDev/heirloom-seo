<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\HeirloomSeo\Settings\Options;
use OrchardGrove\HeirloomSeo\Settings\SettingsPage;

/** The settings screen's own notices: "Settings saved." (0.7.45) and the Tools tab's. */
final class SavedNoticeTest extends TestCase {

	protected function tearDown(): void {
		$_GET = [];
		parent::tearDown();
	}

	/** @param array<string,string> $query */
	private function notice( array $query ): string {
		$_GET = $query;
		Functions\when( 'get_option' )->justReturn( [] );
		Functions\when( 'wp_unslash' )->returnArg( 1 );
		Functions\when( 'sanitize_key' )->returnArg( 1 );
		Functions\when( 'esc_html' )->returnArg( 1 );
		Functions\when( 'esc_html__' )->returnArg( 1 );
		Functions\when( 'settings_errors' )->alias( static function (): void {
			echo '[Settings saved.]';
		} );
		ob_start();
		( new \ReflectionMethod( SettingsPage::class, 'maybeNotice' ) )->invoke( new SettingsPage( new Options() ) );
		return (string) ob_get_clean();
	}

	public function test_says_so_after_a_save(): void {
		self::assertSame( '[Settings saved.]', $this->notice( [ 'settings-updated' => 'true' ] ) );
	}

	public function test_a_tools_older_notice_is_not_repeated_beside_it(): void {
		self::assertSame( '[Settings saved.]', $this->notice( [ 'hseo_notice' => 'import_error', 'settings-updated' => 'true' ] ) );
	}

	public function test_otherwise_nothing_or_the_tools_notice(): void {
		self::assertSame( '', $this->notice( [] ) );
		$html = $this->notice( [ 'hseo_notice' => 'import_error' ] );
		self::assertStringContainsString( 'not valid JSON', $html );
		self::assertStringNotContainsString( 'Settings saved.', $html );
	}
}
