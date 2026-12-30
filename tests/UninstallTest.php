<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Tests;

use Brain\Monkey\Functions;
use OrchardGrove\HeirloomSeo\Assistant\Drafts;
use OrchardGrove\HeirloomSeo\Assistant\Merges;
use OrchardGrove\HeirloomSeo\Assistant\Models;
use OrchardGrove\HeirloomSeo\Assistant\Settings;
use OrchardGrove\HeirloomSeo\Assistant\Spend;

/**
 * uninstall.php runs with the plugin unloaded, so it is executed as a script
 * against a $wpdb double that records its queries.
 */
final class UninstallTest extends TestCase {

	/** The AI tools' spending counts, unsaved drafts and passed-over marks (0.7.46). */
	private const AI_PURGES = [
		"DELETE FROM wp_options WHERE option_name LIKE 'heirloom\\_seo\\_ai\\_spent\\_%'",
		"DELETE FROM wp_postmeta WHERE meta_key LIKE '\\_heirloom\\_seo\\_ai\\_draft\\_%' OR meta_key LIKE '\\_heirloom\\_seo\\_ai\\_passed\\_%'",
		"DELETE FROM wp_termmeta WHERE meta_key LIKE '\\_heirloom\\_seo\\_ai\\_draft\\_%' OR meta_key LIKE '\\_heirloom\\_seo\\_ai\\_passed\\_%'",
	];

	/** @var object{options:string,postmeta:string,queries:string[]} */
	private object $wpdb;

	/** @var array<string,mixed> */
	private array $store = [];

	protected function setUp(): void {
		parent::setUp();

		// Without this the script's own guard exit()s — silently ending the whole run.
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'heirloom-seo/heirloom-seo.php' );
		}

		$this->store = [];

		$this->wpdb      = $this->recordingWpdb();
		$GLOBALS['wpdb'] = $this->wpdb; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the double the script under test reads.

		Functions\when( 'get_option' )->alias( fn( $name, $fallback = false ) => $this->store[ $name ] ?? $fallback );
		Functions\when( 'delete_option' )->justReturn( true );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	public function testClearsRememberedImageLookupsWithoutTheDataOptIn(): void {
		// A cache, not user data: it goes even when the owner keeps their settings.
		$this->store['heirloom_seo'] = [ 'advanced' => [ 'delete_data_on_uninstall' => false ] ];

		$this->uninstall();

		$this->assertSame( [ $this->transientPurge(), ...self::AI_PURGES ], $this->wpdb->queries );
	}

	public function testApiKeysGoEvenWhenTheOwnerKeepsTheirSettings(): void {
		$deleted = [];
		Functions\when( 'delete_option' )->alias(
			static function ( $name ) use ( &$deleted ) {
				$deleted[] = $name;
				return true;
			}
		);
		$this->store['heirloom_seo'] = [ 'advanced' => [ 'delete_data_on_uninstall' => false ] ];

		$this->uninstall();

		foreach ( [ Settings::OPTION, Models::OPTION, Drafts::LOG, Merges::OPTION ] as $option ) {
			$this->assertContains( $option, $deleted );
		}
		$this->assertNotContains( 'heirloom_seo', $deleted );
		$this->assertStringContainsString( str_replace( '_', '\\_', Spend::PREFIX ), $this->wpdb->queries[1] );
		foreach ( [ Drafts::draftKey( '' ), Drafts::passedKey( '' ) ] as $key ) {
			$this->assertStringContainsString( str_replace( '_', '\\_', $key ) . '%', $this->wpdb->queries[2] );
		}
	}

	public function testClearsThemAlongsideTheDataWhenOptedIn(): void {
		$this->store['heirloom_seo'] = [ 'advanced' => [ 'delete_data_on_uninstall' => true ] ];
		Functions\when( 'delete_metadata' )->justReturn( true );
		Functions\when( 'wp_upload_dir' )->justReturn( [ 'basedir' => sys_get_temp_dir() . '/heirloom-uninstall-' . bin2hex( random_bytes( 4 ) ) ] );
		Functions\when( 'trailingslashit' )->alias( static fn( $path ) => rtrim( (string) $path, '/' ) . '/' );

		$this->uninstall();

		$this->assertSame( $this->transientPurge(), $this->wpdb->queries[0] ?? null );
		$this->assertSame( self::AI_PURGES, array_slice( $this->wpdb->queries, 1, 3 ) );
		$this->assertStringStartsWith( 'DELETE FROM wp_postmeta', $this->wpdb->queries[4] ?? '' );
		// Categories' and tags' own SEO fields (0.7.34).
		$this->assertStringStartsWith( 'DELETE FROM wp_termmeta', $this->wpdb->queries[5] ?? '' );
		$this->assertStringContainsString( '\\_heirloom\\_seo\\_%', $this->wpdb->queries[5] ?? '' );
		$this->assertCount( 6, $this->wpdb->queries );
	}

	public function testRemovesOnlyStaticFilesAtThisSitesOwnPaths(): void {
		$root  = sys_get_temp_dir() . '/heirloom-uninstall-files-' . bin2hex( random_bytes( 4 ) );
		$other = $root . '/other-site';
		mkdir( $other, 0777, true );
		$key = 'wdQgcISujjH1ZYq6PI21GXxtZgcpMa8g';
		Functions\when( 'apply_filters' )->alias(
			static fn( $hook, $value, ...$args ) => match ( $hook ) {
				'heirloom_seo/llms_static_path'     => $root . '/llms.txt',
				'heirloom_seo/indexnow_static_path' => $root . '/' . $args[0] . '.txt',
				default                             => $value,
			}
		);
		$files = [ "$root/llms.txt", "$root/$key.txt", "$other/llms.txt", "$other/$key.txt" ];
		foreach ( $files as $file ) {
			file_put_contents( $file, $key );
		}

		try {
			// A database copied from the other site on this server records its paths.
			$this->store['heirloom_seo_llms_static_path']     = "$other/llms.txt";
			$this->store['heirloom_seo_indexnow_static_path'] = "$other/$key.txt";
			$this->uninstall();
			$this->assertFileExists( "$other/llms.txt" );
			$this->assertFileExists( "$other/$key.txt" );

			$this->store['heirloom_seo_llms_static_path']     = "$root/llms.txt";
			$this->store['heirloom_seo_indexnow_static_path'] = "$root/$key.txt";
			$this->uninstall();
			$this->assertFileDoesNotExist( "$root/llms.txt" );
			$this->assertFileDoesNotExist( "$root/$key.txt" );
		} finally {
			foreach ( $files as $file ) {
				@unlink( $file );
			}
			@rmdir( $other );
			@rmdir( $root );
		}
	}

	/** Both the value rows and their timeout rows, with LIKE wildcards escaped. */
	private function transientPurge(): string {
		$like = static fn( string $prefix ): string => "'" . addcslashes( $prefix, '_%\\' ) . "%'";
		return 'DELETE FROM wp_options WHERE option_name LIKE ' . $like( '_transient_hseo_u2i_' )
			. ' OR option_name LIKE ' . $like( '_transient_timeout_hseo_u2i_' );
	}

	private function uninstall(): void {
		require dirname( __DIR__ ) . '/uninstall.php';
	}

	/** A $wpdb that records queries and implements just what uninstall.php calls. */
	private function recordingWpdb(): object {
		return new class() {
			public string $options  = 'wp_options';
			public string $postmeta = 'wp_postmeta';
			public string $termmeta = 'wp_termmeta';

			/** @var string[] */
			public array $queries = [];

			public function esc_like( string $text ): string {
				return addcslashes( $text, '_%\\' );
			}

			public function prepare( string $query, string ...$args ): string {
				return vsprintf( str_replace( '%s', "'%s'", $query ), $args );
			}

			public function query( string $query ): int {
				$this->queries[] = $query;
				return 0;
			}
		};
	}
}
