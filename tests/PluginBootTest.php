<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Tests;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Mockery;
use OrchardGrove\HeirloomSeo\Plugin;
use OrchardGrove\HeirloomSeo\Settings\Options;
use OrchardGrove\HeirloomSeo\Settings\SettingsPage;
use OrchardGrove\HeirloomSeo\Support\FileCache;
use OrchardGrove\HeirloomSeo\Support\Images;
use OrchardGrove\HeirloomSeo\Support\PostMeta;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;

/**
 * Plugin::boot() wiring that no module test can see. The share-image cache is
 * only kept honest by hooks registered here, and uploads arrive on front-end,
 * REST, cron and WP-CLI requests as well as in wp-admin.
 */
final class PluginBootTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		self::resetSingleton();
	}

	protected function tearDown(): void {
		self::resetSingleton();
		$this->addToAssertionCount( Mockery::getContainer()->mockery_getExpectationCount() );
		parent::tearDown();
	}

	#[DataProvider( 'requests' )]
	public function testBootWiresTheImageCacheInvalidation( bool $admin ): void {
		// The installed version matches, so the upgrade branch (file and DB work) stays out.
		Functions\when( 'get_option' )->alias( static fn( $name, $fallback = false ) => 'heirloom_seo_version' === $name ? HEIRLOOM_SEO_VERSION : $fallback );
		Functions\when( 'is_admin' )->justReturn( $admin );
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		Functions\when( 'load_plugin_textdomain' )->justReturn( true );
		Functions\when( 'plugin_basename' )->justReturn( HEIRLOOM_SEO_BASENAME );
		Functions\when( 'add_shortcode' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( false );

		Actions\expectAdded( 'add_attachment' )->once()->with( [ Images::class, 'onAttachmentAdded' ], 10, 1 );
		Actions\expectAdded( 'delete_attachment' )->once()->with( [ Images::class, 'onAttachmentDeleted' ], 10, 1 );
		Actions\expectAdded( 'updated_post_meta' )->once()->with( [ Images::class, 'onAttachedFileArrived' ], 10, 4 );

		Plugin::instance()->boot();
	}

	/**
	 * The post meta keys and their sanitizers were registered by the post box,
	 * built only in wp-admin, so a title written by `wp heirloom-seo import`,
	 * cron or REST skipped the emoji encoding a utf8mb3 table needs and was
	 * dropped by MySQL (0.7.33).
	 */
	#[DataProvider( 'requests' )]
	public function testBootRegistersThePostMetaOnEveryRequest( bool $admin ): void {
		Functions\when( 'get_option' )->alias( static fn( $name, $fallback = false ) => 'heirloom_seo_version' === $name ? HEIRLOOM_SEO_VERSION : $fallback );
		Functions\when( 'is_admin' )->justReturn( $admin );
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		Functions\when( 'load_plugin_textdomain' )->justReturn( true );
		Functions\when( 'plugin_basename' )->justReturn( HEIRLOOM_SEO_BASENAME );
		Functions\when( 'add_shortcode' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( false );

		Plugin::instance()->boot();

		self::assertNotFalse( has_action( 'init', [ PostMeta::class, 'register' ] ) );
	}

	/**
	 * Sitemap-affecting settings refresh the cache however the option is
	 * written — the settings page's sanitize callback exists only in wp-admin,
	 * and `wp option update` or code skip it.
	 */
	#[DataProvider( 'requests' )]
	public function testBootWiresSettingsWritesToTheSitemapCache( bool $admin ): void {
		Functions\when( 'get_option' )->alias( static fn( $name, $fallback = false ) => 'heirloom_seo_version' === $name ? HEIRLOOM_SEO_VERSION : $fallback );
		Functions\when( 'is_admin' )->justReturn( $admin );
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		Functions\when( 'load_plugin_textdomain' )->justReturn( true );
		Functions\when( 'plugin_basename' )->justReturn( HEIRLOOM_SEO_BASENAME );
		Functions\when( 'add_shortcode' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( false );

		Actions\expectAdded( 'update_option_' . Options::OPTION )->once()->with( [ SettingsPage::class, 'onSettingsWritten' ], 10, 2 );
		Actions\expectAdded( 'update_option_' . Options::OPTION )->atLeast()->once()->with( Mockery::type( 'array' ), 10, 1 ); // IndexNow key file, AI module.
		Actions\expectAdded( 'add_option_' . Options::OPTION )->once()->with( Mockery::type( \Closure::class ), 10, 2 );
		Actions\expectAdded( 'add_option_' . Options::OPTION )->atLeast()->once()->with( Mockery::type( 'array' ), 10, 1 );

		Plugin::instance()->boot();
	}

	/**
	 * Settings → Reading saves blog_public in wp-admin, but `wp option update`
	 * and code can write it on any request; either way the static /llms.txt and
	 * IndexNow key file must follow it.
	 */
	#[DataProvider( 'requests' )]
	public function testBootWiresTheSearchEngineVisibilitySetting( bool $admin ): void {
		Functions\when( 'get_option' )->alias( static fn( $name, $fallback = false ) => 'heirloom_seo_version' === $name ? HEIRLOOM_SEO_VERSION : $fallback );
		Functions\when( 'is_admin' )->justReturn( $admin );
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		Functions\when( 'load_plugin_textdomain' )->justReturn( true );
		Functions\when( 'plugin_basename' )->justReturn( HEIRLOOM_SEO_BASENAME );
		Functions\when( 'add_shortcode' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( false );

		$plugin = Plugin::instance();
		Actions\expectAdded( 'update_option_blog_public' )->once()->with( [ $plugin, 'onVisibilityChanged' ] );
		Actions\expectAdded( 'add_option_blog_public' )->once()->with( [ $plugin, 'onVisibilityChanged' ] );

		$plugin->boot();

		// Changes made without a write (SQL, a copied database, a filter) are caught up on back-end requests.
		self::assertNotFalse( has_action( 'admin_init', [ $plugin, 'reconcileVisibility' ] ) );
	}

	/**
	 * The redirects for Yoast SEO's sitemap URLs are routes of the sitemap
	 * module itself, so the sitemap setting turns them off along with the
	 * sitemaps (a settings save flushes rewrite rules).
	 */
	#[DataProvider( 'sitemapSetting' )]
	public function testYoastSitemapRedirectsAreRoutedOnlyWhileSitemapsAreOn( bool $enabled ): void {
		Functions\when( 'get_option' )->alias(
			static fn( $name, $fallback = false ) => match ( $name ) {
				'heirloom_seo_version' => HEIRLOOM_SEO_VERSION,
				Options::OPTION        => [ 'sitemaps' => [ 'enabled' => $enabled ] ],
				default                => $fallback,
			}
		);
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		Functions\when( 'load_plugin_textdomain' )->justReturn( true );
		Functions\when( 'add_shortcode' )->justReturn( true );

		Plugin::instance()->boot();

		self::assertSame( $enabled, false !== has_action( 'init', 'OrchardGrove\HeirloomSeo\Modules\Sitemaps\Sitemaps->addRewriteRules()' ) );
	}

	/** @return array<string,array{bool}> */
	public static function sitemapSetting(): array {
		return [
			'sitemaps on'  => [ true ],
			'sitemaps off' => [ false ],
		];
	}

	/** A new version (the one adding the Yoast sitemap routes, say) flushes rewrite rules on the next back-end request. */
	public function testAnUpgradeFlushesRewriteRules(): void {
		$store = [ 'heirloom_seo_version' => '0.0.1' ];
		Functions\when( 'get_option' )->alias( static function ( $name, $fallback = false ) use ( &$store ) {
			return $store[ $name ] ?? $fallback;
		} );
		Functions\when( 'update_option' )->alias( static function ( $name, $value ) use ( &$store ) {
			$store[ $name ] = $value;
			return true;
		} );
		Functions\when( 'delete_option' )->alias( static function ( $name ) use ( &$store ) {
			unset( $store[ $name ] );
			return true;
		} );
		$flushed = 0;
		Functions\when( 'flush_rewrite_rules' )->alias( static function () use ( &$flushed ) {
			++$flushed;
		} );
		$uploads = sys_get_temp_dir() . '/heirloom-boot-' . bin2hex( random_bytes( 4 ) );
		Functions\when( 'wp_upload_dir' )->justReturn( [ 'basedir' => $uploads ] );
		Functions\when( 'trailingslashit' )->alias( static fn( $p ) => rtrim( (string) $p, '/' ) . '/' );
		Functions\when( 'wp_next_scheduled' )->justReturn( true );
		Functions\when( 'is_admin' )->justReturn( true );
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		Functions\when( 'load_plugin_textdomain' )->justReturn( true );
		Functions\when( 'plugin_basename' )->justReturn( HEIRLOOM_SEO_BASENAME );
		Functions\when( 'add_shortcode' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( false );

		$plugin = Plugin::instance();
		$plugin->boot();
		self::assertSame( HEIRLOOM_SEO_VERSION, $store['heirloom_seo_version'] );
		self::assertSame( 99, has_action( 'init', [ $plugin, 'maybeFlushRewrites' ] ), 'after the modules add their rules on init' );

		$plugin->maybeFlushRewrites();
		$plugin->maybeFlushRewrites();
		self::assertSame( 1, $flushed, 'once' );
		@rmdir( $uploads ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}

	/**
	 * 0.7.32: an update rebuilds the index (where a change to which sitemaps
	 * exist shows) and the llms.txt body, and leaves sitemap pages alone: a page
	 * written by older code ends without the current FORMAT_MARK and is
	 * rebuilt on its own.
	 */
	public function testAnUpgradeKeepsSitemapPagesAndRebuildsOnlyTheIndex(): void {
		$store = [ 'heirloom_seo_version' => '0.0.1' ];
		Functions\when( 'get_option' )->alias( static function ( $name, $fallback = false ) use ( &$store ) {
			return $store[ $name ] ?? $fallback;
		} );
		Functions\when( 'update_option' )->alias( static function ( $name, $value ) use ( &$store ) {
			$store[ $name ] = $value;
			return true;
		} );
		Functions\when( 'delete_option' )->alias( static function ( $name ) use ( &$store ) {
			unset( $store[ $name ] );
			return true;
		} );
		$uploads = sys_get_temp_dir() . '/heirloom-boot-' . bin2hex( random_bytes( 4 ) );
		Functions\when( 'wp_upload_dir' )->justReturn( [ 'basedir' => $uploads ] );
		Functions\when( 'trailingslashit' )->alias( static fn( $p ) => rtrim( (string) $p, '/' ) . '/' );
		Functions\when( 'wp_mkdir_p' )->alias( static fn( $dir ) => is_dir( $dir ) || mkdir( $dir, 0777, true ) );
		Functions\when( 'wp_generate_password' )->justReturn( 'abc123' );
		Functions\when( 'wp_next_scheduled' )->justReturn( true );
		Functions\when( 'is_admin' )->justReturn( true );
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		Functions\when( 'load_plugin_textdomain' )->justReturn( true );
		Functions\when( 'plugin_basename' )->justReturn( HEIRLOOM_SEO_BASENAME );
		Functions\when( 'add_shortcode' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( false );
		foreach ( [ 'index', 'news', 'sub_pt_post_1', 'sub_tax_category_1', 'llms' ] as $key ) {
			FileCache::put( $key, "<{$key}/>" );
		}

		Plugin::instance()->boot();

		$fresh = static function ( string $key ): ?bool {
			[ $contents, $fresh ] = FileCache::lookup( $key, 0 );
			return null === $contents ? null : $fresh;
		};
		self::assertFalse( $fresh( 'index' ), 'the index is rebuilt' );
		self::assertNull( $fresh( 'llms' ), 'the llms.txt body is dropped' );
		foreach ( [ 'news', 'sub_pt_post_1', 'sub_tax_category_1' ] as $key ) {
			self::assertTrue( $fresh( $key ), "{$key} is left alone" );
		}
		foreach ( (array) glob( $uploads . '/heirloom-seo-cache/*' ) as $file ) {
			@unlink( (string) $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		@rmdir( $uploads . '/heirloom-seo-cache' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		@rmdir( $uploads ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}

	/** @return array<string,array{bool}> */
	public static function requests(): array {
		return [
			'front end, REST, cron or WP-CLI' => [ false ],
			'wp-admin'                        => [ true ],
		];
	}

	private static function resetSingleton(): void {
		( new ReflectionProperty( Plugin::class, 'instance' ) )->setValue( null, null );
	}
}
