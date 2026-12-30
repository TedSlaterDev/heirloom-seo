<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo;

use OrchardGrove\HeirloomSeo\Assistant\Ajax as AssistantAjax;
use OrchardGrove\HeirloomSeo\Assistant\Screen as AssistantScreen;
use OrchardGrove\HeirloomSeo\Admin\AuthorFields;
use OrchardGrove\HeirloomSeo\Admin\Metabox;
use OrchardGrove\HeirloomSeo\Admin\TermFields;
use OrchardGrove\HeirloomSeo\Audit\Screen;
use OrchardGrove\HeirloomSeo\Cli\Commands;
use OrchardGrove\HeirloomSeo\Migration\Ajax;
use OrchardGrove\HeirloomSeo\Migration\Yoast;
use OrchardGrove\HeirloomSeo\Modules\Breadcrumbs\Breadcrumbs;
use OrchardGrove\HeirloomSeo\Modules\Cleanup\Cleanup;
use OrchardGrove\HeirloomSeo\Modules\Feed\RssAttribution;
use OrchardGrove\HeirloomSeo\Modules\Ai\Ai;
use OrchardGrove\HeirloomSeo\Modules\Ai\LlmsTxt;
use OrchardGrove\HeirloomSeo\Modules\Authors\Authors;
use OrchardGrove\HeirloomSeo\Modules\IndexNow\IndexNow;
use OrchardGrove\HeirloomSeo\Modules\Media\Media;
use OrchardGrove\HeirloomSeo\Modules\Meta\Meta;
use OrchardGrove\HeirloomSeo\Modules\Redirects\AttachmentRedirect;
use OrchardGrove\HeirloomSeo\Modules\Robots\Robots;
use OrchardGrove\HeirloomSeo\Modules\Schema\Schema;
use OrchardGrove\HeirloomSeo\Modules\Sitemaps\Sitemaps;
use OrchardGrove\HeirloomSeo\Settings\Options;
use OrchardGrove\HeirloomSeo\Settings\SettingsPage;
use OrchardGrove\HeirloomSeo\Support\FileCache;
use OrchardGrove\HeirloomSeo\Support\Images;
use OrchardGrove\HeirloomSeo\Support\PostMeta;
use OrchardGrove\HeirloomSeo\Support\PrimaryCategory;
use OrchardGrove\HeirloomSeo\Support\TermMeta;
use OrchardGrove\HeirloomSeo\Support\Visibility;

defined( 'ABSPATH' ) || exit;

/**
 * Plugin container. Boots the enabled modules; a disabled module is never
 * constructed and registers no hooks.
 */
final class Plugin {

	private static ?self $instance = null;

	private Options $options;
	private bool $booted = false;

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	private function __construct() {
		$this->options = new Options();
	}

	public function options(): Options {
		return $this->options;
	}

	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		load_plugin_textdomain( 'heirloom-seo', false, dirname( HEIRLOOM_SEO_BASENAME ) . '/languages' );

		$o = $this->options;

		/** @var ModuleInterface[] $modules */
		$modules = [
			new Media( $o ),
			new Meta( $o ),
			new Robots( $o ),
			new Schema( $o ),
			new Cleanup( $o ),
		];

		if ( $o->bool( 'breadcrumbs.enabled' ) ) {
			$modules[] = new Breadcrumbs( $o );
		}
		if ( $o->bool( 'sitemaps.enabled' ) ) {
			$modules[] = new Sitemaps( $o );
		}
		if ( $o->bool( 'indexnow.enabled' ) ) {
			$modules[] = new IndexNow( $o );
		}
		if ( $o->bool( 'redirects.attachments' ) ) {
			$modules[] = new AttachmentRedirect( $o );
		}
		if ( $o->bool( 'feed.rss_attribution' ) ) {
			$modules[] = new RssAttribution( $o );
		}
		$modules[] = new Ai( $o );
		$modules[] = new Authors( $o );

		if ( is_admin() ) {
			$modules[] = new SettingsPage( $o );
			$modules[] = new Metabox( $o );
			$modules[] = new AuthorFields();
			$modules[] = new TermFields();
			$modules[] = new Ajax();
			$modules[] = new Screen( $o );
			$modules[] = new AssistantAjax();
			$modules[] = new AssistantScreen( $o );
		}

		foreach ( $modules as $module ) {
			$module->register();
		}

		// Per-post meta keys and their sanitizers, on every request type: they are
		// written from the post box, but also from WP-CLI, cron and REST.
		add_action( 'init', [ PostMeta::class, 'register' ] );
		add_action( 'init', [ TermMeta::class, 'register' ] );

		// Share-image URL lookups are remembered across requests; forget an entry
		// when the attachment behind its URL is uploaded, re-filed or deleted.
		// Wired everywhere — uploads also arrive over REST, WP-CLI and cron.
		Images::registerCacheInvalidation();

		// With %category% in the permalink structure, a post's URL uses its
		// primary category, as under Yoast. Core applies this filter only for
		// such a structure; everywhere, so admin links match the front end.
		add_filter( 'post_link_category', [ PrimaryCategory::class, 'linkCategory' ], 10, 3 );

		// IndexNow key-file lifecycle — wired unconditionally (unlike the module
		// itself) so turning IndexNow off, or rotating the key, still reconciles
		// the physical {key}.txt. These hooks only fire when the settings option
		// is actually written, so the front end pays nothing.
		add_action( 'add_option_' . Options::OPTION, [ $this, 'syncIndexNowKeyFile' ] );
		add_action( 'update_option_' . Options::OPTION, [ $this, 'syncIndexNowKeyFile' ] );
		// Settings that change sitemap or llms.txt output refresh their caches
		// however they're written (settings page, WP-CLI, code).
		add_action( 'add_option_' . Options::OPTION, static fn( $name, $value ) => SettingsPage::onSettingsWritten( [], $value ), 10, 2 );
		add_action( 'update_option_' . Options::OPTION, [ SettingsPage::class, 'onSettingsWritten' ], 10, 2 );
		// Settings → Reading "Discourage search engines" ticked or unticked: remove
		// or restore the physical /llms.txt and IndexNow key file right away.
		add_action( 'add_option_blog_public', [ $this, 'onVisibilityChanged' ] );
		add_action( 'update_option_blog_public', [ $this, 'onVisibilityChanged' ] );
		// It can also change with no blog_public write (a database copied to a
		// staging site, a direct SQL update, a pre_option_blog_public filter), so
		// back-end requests catch up. Public sites pay one autoloaded option read.
		add_action( 'admin_init', [ $this, 'reconcileVisibility' ] );
		if ( is_admin() ) {
			add_action( 'admin_notices', [ IndexNow::class, 'maybeAdminNotice' ] );
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			Commands::register();
		}

		// On version change, re-flush rewrites so new routes work without
		// reactivation. Gated to back-end requests so none of this (DB writes,
		// file ops) hits the front end.
		//
		// Sitemap pages are left alone (0.7.32): until then every update marked
		// them all stale, and on a big site crawlers then had hundreds rebuilt
		// through the build slots, getting old copies with a 60 s max-age
		// meanwhile. A page written by older code ends without the current
		// Sitemaps::FORMAT_MARK and is never served as fresh, so a release that
		// fills pages differently changes the mark instead. Only the index is
		// rebuilt: one cheap file, and it is where a release that changes which
		// sitemaps exist shows.
		if ( ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) )
			&& get_option( 'heirloom_seo_version' ) !== HEIRLOOM_SEO_VERSION ) {
			update_option( 'heirloom_seo_version', HEIRLOOM_SEO_VERSION );
			update_option( 'heirloom_seo_needs_flush', '1' );
			FileCache::markStale( 'index' );
			LlmsTxt::forgetCachedBody();
			$this->migrate();
			LlmsTxt::markDirty();                    // refresh the physical /llms.txt after an update
			IndexNow::sync( new Options() );         // (re)write the key file — installs upgrading from
													 // a rewrite-only build have never had one on disk
		}

		add_action( 'init', [ $this, 'maybeFlushRewrites' ], 99 );
	}

	/**
	 * Flush rewrite rules once after activation, after all modules have
	 * registered their rules on `init`.
	 */
	public function maybeFlushRewrites(): void {
		if ( get_option( 'heirloom_seo_needs_flush' ) ) {
			flush_rewrite_rules( false );
			delete_option( 'heirloom_seo_needs_flush' );
		}
	}

	/**
	 * One-time data migrations, run when the stored version changes. Each step
	 * is idempotent and no-ops once applied.
	 */
	private function migrate(): void {
		$opt = get_option( Options::OPTION, [] );
		if ( ! is_array( $opt ) ) {
			return;
		}
		$changed = false;

		// 0.7.4: fold the legacy schema.org_type subtype into schema.site_represents.
		if ( isset( $opt['schema'] ) && is_array( $opt['schema'] ) && array_key_exists( 'org_type', $opt['schema'] ) ) {
			if ( 'LocalBusiness' === $opt['schema']['org_type'] && 'person' !== ( $opt['schema']['site_represents'] ?? 'organization' ) ) {
				$opt['schema']['site_represents'] = 'localbusiness';
			}
			unset( $opt['schema']['org_type'] );
			$changed = true;
		}

		// 0.7.6: split the single titles.singular template into titles.post + titles.page.
		if ( isset( $opt['titles'] ) && is_array( $opt['titles'] ) && array_key_exists( 'singular', $opt['titles'] ) ) {
			foreach ( [ 'post', 'page' ] as $key ) {
				if ( ! array_key_exists( $key, $opt['titles'] ) ) {
					$opt['titles'][ $key ] = $opt['titles']['singular'];
				}
			}
			unset( $opt['titles']['singular'] );
			$changed = true;
		}

		if ( $changed ) {
			update_option( Options::OPTION, $opt );
		}
	}

	/** Reconcile the physical IndexNow key file after the settings option is written. */
	public function syncIndexNowKeyFile(): void {
		IndexNow::sync( new Options() );
	}

	/**
	 * Search engine visibility changed (blog_public written). Both static files
	 * follow it: removed while discouraged, rewritten when it is unticked. The
	 * llms.txt build needs post types (registered on `init`), so a write before
	 * that is deferred to the usual admin_init / wp-cron rebuild.
	 */
	public function onVisibilityChanged(): void {
		IndexNow::sync( new Options() );
		if ( did_action( 'init' ) ) {
			LlmsTxt::sync( new Options() );
		} else {
			LlmsTxt::markDirty();
		}
	}

	/** On back-end requests: while discouraged, a static file still on record goes. */
	public function reconcileVisibility(): void {
		if ( Visibility::discouraged() && ( IndexNow::ownsStaticFile() || LlmsTxt::ownsStaticFile() ) ) {
			$this->onVisibilityChanged();
		}
	}

	public static function activate(): void {
		if ( ( new Options() )->seedDefaults() ) {
			// First activation: the site keeps what Yoast printed (feed line,
			// verification codes, titles, and since 0.7.34 archive noindex,
			// share image, X username and structured-data identity). Nothing
			// is stored yet, so no choice made in Heirloom can be overwritten.
			Yoast::carryOverSettings();
		}
		FileCache::ensureDir();
		update_option( 'heirloom_seo_needs_flush', '1' );
		LlmsTxt::markDirty();
		IndexNow::sync( new Options() );
	}

	public static function deactivate(): void {
		flush_rewrite_rules( false );
		delete_option( 'heirloom_seo_needs_flush' );
		LlmsTxt::onDeactivate();
		IndexNow::onDeactivate();
	}
}
