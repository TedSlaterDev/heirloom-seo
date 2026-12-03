<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Cli;

use OrchardGrove\HeirloomSeo\Audit\Audit;
use OrchardGrove\HeirloomSeo\Migration\Importer;
use OrchardGrove\HeirloomSeo\Migration\Yoast;
use OrchardGrove\HeirloomSeo\Migration\YoastRobotsRepair;
use OrchardGrove\HeirloomSeo\Modules\Ai\LlmsTxt;
use OrchardGrove\HeirloomSeo\Modules\IndexNow\IndexNow;
use OrchardGrove\HeirloomSeo\Modules\Sitemaps\Sitemaps;
use OrchardGrove\HeirloomSeo\Settings\Options;
use OrchardGrove\HeirloomSeo\Support\FileCache;
use OrchardGrove\HeirloomSeo\Support\Visibility;

defined( 'ABSPATH' ) || exit;

/**
 * Heirloom SEO WP-CLI commands. Registered only when WP-CLI is loaded.
 */
final class Commands {

	public static function register(): void {
		\WP_CLI::add_command( 'heirloom-seo', self::class );
	}

	/**
	 * Purge the sitemap / AI output cache.
	 *
	 * ## EXAMPLES
	 *     wp heirloom-seo cache purge
	 *
	 * @param string[] $args
	 */
	public function cache( array $args ): void {
		if ( ( $args[0] ?? '' ) !== 'purge' ) {
			\WP_CLI::error( 'Usage: wp heirloom-seo cache purge' );
		}
		FileCache::purge();
		\WP_CLI::success( 'Sitemap / AI cache purged. To rebuild the sitemaps now: wp heirloom-seo sitemap regenerate' );
	}

	/**
	 * Rebuild every sitemap now, one at a time, the index last. Useful after
	 * clearing the sitemap cache, so crawlers find the pages already built; an
	 * update doesn't need it. Crawlers keep getting the previous copies
	 * meanwhile, and the rebuild takes turns with live requests for the build
	 * slots.
	 *
	 * ## EXAMPLES
	 *     wp heirloom-seo sitemap regenerate
	 *
	 * @param string[] $args
	 */
	public function sitemap( array $args ): void {
		if ( ( $args[0] ?? '' ) !== 'regenerate' ) {
			\WP_CLI::error( 'Usage: wp heirloom-seo sitemap regenerate' );
		}
		$options = new Options();
		if ( ! $options->bool( 'sitemaps.enabled' ) ) {
			\WP_CLI::error( 'Sitemaps are turned off (Heirloom SEO → Sitemaps).' );
		}
		FileCache::ensureDir();
		if ( ! wp_is_writable( FileCache::dir() ) ) {
			\WP_CLI::error( 'Can\'t write the sitemap cache (' . FileCache::dir() . '). Run this as the web server\'s user.' );
		}
		if ( Visibility::discouraged() ) {
			\WP_CLI::warning( 'Search engines are discouraged (Settings → Reading), so the sitemaps aren\'t served until that\'s unticked. Building the cache anyway.' );
		}

		$sitemaps = new Sitemaps( $options );
		$all      = $sitemaps->all();
		for ( $try = 1; null === $all && $try < 5; $try++ ) {
			sleep( 2 );
			self::flushRuntimeCache();
			$all = $sitemaps->all();
		}
		if ( null === $all ) {
			\WP_CLI::error( 'A sitemap count query kept failing, so nothing was changed. Try again shortly.' );
		}

		// Drop copies of pages that no longer exist; mark the rest stale so each is rebuilt.
		FileCache::forget( ...array_diff( FileCache::keys( 'sub_' ), array_keys( $all ) ) );
		FileCache::markStale( ...array_keys( $all ) );

		$progress = \WP_CLI\Utils\make_progress_bar( 'Building sitemaps', count( $all ) );
		$built    = 0;
		$missed   = [];
		foreach ( $all as $key => [ $which, $type, $page ] ) {
			// A live request may have rebuilt it since it was marked stale. (The
			// index, last, is stale again whenever a page build raised a lastmod.)
			$result = self::rebuiltSince( $key ) ? [ 'status' => 200, 'cached' => true ] : $sitemaps->build( $which, $type, $page );
			for ( $try = 1; null === $result && $try < 15; $try++ ) {
				sleep( 2 ); // Every build slot is busy with live requests, or a read failed.
				self::flushRuntimeCache(); // A failed read can leave its empty answer cached.
				$result = self::rebuiltSince( $key ) ? [ 'status' => 200, 'cached' => true ] : $sitemaps->build( $which, $type, $page );
			}
			if ( null === $result || ( 200 === $result['status'] && empty( $result['cached'] ) ) ) {
				$missed[] = $key; // Not built, or built but the file couldn't be written.
			} elseif ( 200 === $result['status'] ) {
				++$built;
			}
			self::flushRuntimeCache(); // Each page loads ~1,000 posts into memory.
			$progress->tick();
		}
		$progress->finish();

		if ( $missed ) {
			\WP_CLI::warning( sprintf( 'Not built (they rebuild on their next request): %s', implode( ', ', $missed ) ) );
		}
		\WP_CLI::success( "Built {$built} sitemaps." );
	}

	/** Fresh and written by this version: rebuilt since it was marked stale. */
	private static function rebuiltSince( string $key ): bool {
		[ $copy, $fresh ] = FileCache::lookup( $key, 0 );
		return $fresh && Sitemaps::isCurrent( $copy );
	}

	private static function flushRuntimeCache(): void {
		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		} elseif ( function_exists( 'WP_CLI\Utils\wp_clear_object_cache' ) ) {
			\WP_CLI\Utils\wp_clear_object_cache(); // An object cache without flush_runtime.
		}
	}

	/**
	 * Submit a post URL to IndexNow.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : Only "submit".
	 *
	 * [--post=<id>]
	 * : The post ID to submit.
	 *
	 * ## EXAMPLES
	 *     wp heirloom-seo indexnow submit --post=123
	 *
	 * @param string[]             $args
	 * @param array<string,string> $assoc
	 */
	public function indexnow( array $args, array $assoc ): void {
		if ( ( $args[0] ?? '' ) !== 'submit' ) {
			\WP_CLI::error( 'Usage: wp heirloom-seo indexnow submit --post=<id>' );
		}
		$post_id = (int) ( $assoc['post'] ?? 0 );
		if ( $post_id <= 0 ) {
			\WP_CLI::error( 'Provide --post=<id>.' );
		}
		$url = get_permalink( $post_id );
		if ( ! $url ) {
			\WP_CLI::error( 'No permalink for that post.' );
		}
		if ( Visibility::discouraged() ) {
			\WP_CLI::error( 'Search engines are discouraged (Settings → Reading), so nothing is sent to IndexNow.' );
		}
		$options = new Options();
		if ( ! $options->bool( 'indexnow.enabled' ) ) {
			\WP_CLI::error( 'IndexNow is turned off in Heirloom SEO, so nothing is sent.' );
		}
		$ok = ( new IndexNow( $options ) )->submitNow( [ (string) $url ] );
		if ( $ok ) {
			\WP_CLI::success( "Submitted to IndexNow: {$url}" );
		} else {
			\WP_CLI::error( 'Submit failed — is an IndexNow key set?' );
		}
	}

	/**
	 * Import per-post SEO data from another plugin, or Yoast's site settings.
	 *
	 * The post import doesn't change Heirloom SEO's settings; from Yoast it also
	 * brings categories' and tags' own SEO description and noindex. A stopped
	 * run (a killed process, a timeout) resumes where it stopped. With
	 * --settings-only, Yoast's site settings are carried over instead: the site
	 * verification codes, the RSS attribution line (turned off if Yoast's RSS
	 * text was empty), the title formats, separator and home page description,
	 * noindex for author, date and tag archives, the default share image and X
	 * username, and the site identity for structured data. A setting already
	 * edited in Heirloom SEO, or a field filled there, stays.
	 *
	 * ## OPTIONS
	 * <source>
	 * : One of: yoast, rankmath, aioseo, tsf.
	 *
	 * [--overwrite]
	 * : Overwrite existing Heirloom values (default: skip).
	 *
	 * [--settings-only]
	 * : Yoast only: carry over its site settings, and no post data.
	 *
	 * [--only=<groups>]
	 * : With --settings-only, a comma-separated subset of: verification, feed, titles, robots, social, identity, breadcrumbs.
	 *
	 * [--dry-run]
	 * : Report without writing.
	 *
	 * [--after=<post-id>]
	 * : Start after this post ID. By default a stopped run resumes where it stopped.
	 *
	 * [--restart]
	 * : Start from the first post, even if a run stopped partway.
	 *
	 * ## EXAMPLES
	 *     wp heirloom-seo import yoast
	 *     wp heirloom-seo import yoast --restart
	 *     wp heirloom-seo import yoast --settings-only --dry-run
	 *     wp heirloom-seo import yoast --settings-only --only=verification
	 *     wp heirloom-seo import rankmath --overwrite
	 *
	 * @param string[]             $args
	 * @param array<string,string> $assoc
	 */
	public function import( array $args, array $assoc ): void {
		$source = Importer::source( $args[0] ?? '' );
		if ( ! $source ) {
			\WP_CLI::error( 'Usage: wp heirloom-seo import <yoast|rankmath|aioseo|tsf> [--overwrite] [--dry-run], or: wp heirloom-seo import yoast --settings-only [--only=<groups>] [--dry-run]' );
		}

		$overwrite = isset( $assoc['overwrite'] );
		$dry_run   = isset( $assoc['dry-run'] );
		if ( isset( $assoc['settings-only'] ) ) {
			$this->importYoastSettings( $source, (string) ( $assoc['only'] ?? '' ), $dry_run );
			return;
		}
		if ( isset( $assoc['only'] ) ) {
			\WP_CLI::error( '--only goes with --settings-only.' );
		}

		$total = $source->total();
		if ( $total <= 0 ) {
			\WP_CLI::error( "No {$source->label()} data found." );
		}
		if ( isset( $assoc['after'] ) && isset( $assoc['restart'] ) ) {
			\WP_CLI::error( '--after and --restart don\'t go together.' );
		}

		// Where to start: --after, else where an unfinished run stopped (a real
		// run records its place after every batch; a dry run neither records
		// nor resumes), else the first post.
		$after  = 0;
		$resume = ( $dry_run || isset( $assoc['restart'] ) ) ? null : Importer::resumePoint( $source->key() );
		if ( isset( $assoc['after'] ) ) {
			$after = max( 0, (int) $assoc['after'] );
		} elseif ( $resume ) {
			if ( $resume['overwrite'] !== $overwrite ) {
				\WP_CLI::error(
					$resume['overwrite']
						? sprintf( 'The unfinished import after post %d was overwriting existing Heirloom values. Add --overwrite to resume it, or --restart to start over without it.', $resume['after'] )
						: sprintf( 'The unfinished import after post %d left existing Heirloom values alone. Run it without --overwrite to resume it, or add --restart to start over with --overwrite.', $resume['after'] )
				);
			}
			$after = $resume['after'];
			\WP_CLI::log( sprintf( 'Resuming an unfinished import after post %d (%d %s done). Start over with --restart.', $after, $resume['seen'], 1 === $resume['seen'] ? 'post' : 'posts' ) );
		}
		$done_before = $resume && $after === $resume['after'] ? $resume['seen'] : 0;

		$terms = 0;
		if ( 0 === $after && $source instanceof Yoast ) {
			// Categories' and tags' own SEO fields, once per run.
			$terms = Yoast::importTerms( $overwrite, $dry_run );
		}

		$importer = new Importer();
		$progress = \WP_CLI\Utils\make_progress_bar( "Importing from {$source->label()}", max( 1, $total - $done_before ) );

		$limit      = 200;
		$imported   = 0;
		$failed_ids = [];
		do {
			$result      = $dry_run
				? $importer->importBatch( $source, $after, $limit, $overwrite, true )
				: $importer->step( $source, $after, $limit, $overwrite );
			$imported   += $result['imported'];
			$failed_ids  = array_merge( $failed_ids, $result['failed_ids'] );
			$after       = $result['cursor'];
			$progress->tick( $result['ids'] );
			// One process walks every post: without this, each post, its meta and
			// its terms stay in memory until a big site's run hits the memory limit.
			self::flushRuntimeCache();
		} while ( $result['ids'] >= $limit );

		$progress->finish();
		$verb = $dry_run ? 'would import' : 'imported';
		if ( $terms > 0 ) {
			\WP_CLI::log( "Heirloom SEO {$verb} SEO descriptions or noindex for {$terms} categories and tags." );
		}
		if ( $failed_ids ) {
			$shown = implode( ', ', array_slice( $failed_ids, 0, 20 ) ) . ( count( $failed_ids ) > 20 ? ', …' : '' );
			\WP_CLI::warning( sprintf( 'The database refused a value for %d %s (%s). An emoji on a utf8mb3 table is the usual cause. Fix the value in the source plugin, then run the import again: posts already imported are skipped.', count( $failed_ids ), 1 === count( $failed_ids ) ? 'post' : 'posts', $shown ) );
		}
		\WP_CLI::success( "Heirloom SEO {$verb} data for {$imported} posts from {$source->label()}." );

		$pending = $source instanceof Yoast ? array_intersect_key( Yoast::groupLabels(), Yoast::pending() ) : [];
		if ( $pending ) {
			\WP_CLI::log( 'Some of Yoast\'s site settings differ from Heirloom SEO\'s (' . implode( ', ', $pending ) . '). This import doesn\'t change settings. Review them with: wp heirloom-seo import yoast --settings-only --dry-run' );
		}
	}

	/** `import yoast --settings-only [--only=…]`: Yoast's site settings, no post data. */
	private function importYoastSettings( object $source, string $only, bool $dry_run ): void {
		if ( ! $source instanceof Yoast ) {
			\WP_CLI::error( '--settings-only works with yoast only.' );
		}
		$groups  = '' === trim( $only ) ? Yoast::GROUPS : array_values( array_filter( array_map( 'trim', explode( ',', $only ) ) ) );
		$unknown = array_diff( $groups, Yoast::GROUPS );
		if ( $unknown || ! $groups ) {
			\WP_CLI::error( '--only takes any of: ' . implode( ', ', Yoast::GROUPS ) . '.' );
		}

		$changed = Yoast::carryOverSettings( $dry_run, $groups );
		$report  = Yoast::carryOverReport( $changed, $dry_run );
		foreach ( $report['notes'] as $note ) {
			\WP_CLI::log( $note );
		}
		foreach ( $report['warnings'] as $warning ) {
			\WP_CLI::warning( $warning );
		}
		if ( ! $changed ) {
			\WP_CLI::success( 'Nothing to carry over: Heirloom SEO\'s settings already match Yoast\'s, or were edited in Heirloom SEO.' );
			return;
		}
		$verb = $dry_run ? 'Would carry over' : 'Carried over';
		\WP_CLI::success( sprintf( '%s %d %s from Yoast SEO.', $verb, count( $changed ), 1 === count( $changed ) ? 'setting' : 'settings' ) );
	}

	/**
	 * Find, and optionally fix, noindex flags the Yoast importer got backwards.
	 *
	 * Heirloom SEO 0.7.18 and earlier read Yoast's per-post "Allow search engines
	 * to show this post in search results?" setting backwards. This compares each
	 * post's Yoast value with its Heirloom noindex flag and lists the ones that
	 * disagree. Nothing changes unless you pass --fix.
	 *
	 * ## OPTIONS
	 *
	 * <what>
	 * : What to repair. Only `yoast-noindex` for now.
	 *
	 * [--fix]
	 * : Apply the listed changes (asks first unless --yes).
	 *
	 * [--only=<which>]
	 * : `add`: posts Yoast marked noindex that were imported as indexable. `remove`: posts Yoast marked "index" that were imported as noindex.
	 *
	 * [--exclude=<ids>]
	 * : Comma-separated post IDs to leave alone, e.g. flags an editor has since set on purpose.
	 *
	 * [--format=<format>]
	 * : table, csv, json, ids or count.
	 * ---
	 * default: table
	 * ---
	 *
	 * [--yes]
	 * : Skip the confirmation prompt.
	 *
	 * ## EXAMPLES
	 *     wp heirloom-seo repair yoast-noindex
	 *     wp heirloom-seo repair yoast-noindex --format=csv > yoast-noindex.csv
	 *     wp heirloom-seo repair yoast-noindex --fix --exclude=123,456
	 *
	 * @param string[]             $args
	 * @param array<string,string> $assoc
	 */
	public function repair( array $args, array $assoc ): void {
		if ( 'yoast-noindex' !== ( $args[0] ?? '' ) ) {
			\WP_CLI::error( 'Usage: wp heirloom-seo repair yoast-noindex [--fix] [--only=add|remove] [--exclude=<ids>] [--format=<format>] [--yes]' );
		}
		$only = (string) ( $assoc['only'] ?? '' );
		if ( '' !== $only && ! in_array( $only, [ 'add', 'remove' ], true ) ) {
			\WP_CLI::error( '--only must be "add" or "remove".' );
		}

		$repair = new YoastRobotsRepair();
		if ( ! $repair->hasYoastData() ) {
			\WP_CLI::error( "No Yoast robots settings found in post meta, so there's nothing to compare against." );
		}

		$exclude = array_values( array_filter( array_map( 'intval', explode( ',', (string) ( $assoc['exclude'] ?? '' ) ) ) ) );
		$items   = YoastRobotsRepair::filter( $repair->findMismatches(), $only, $exclude );
		$format  = (string) ( $assoc['format'] ?? 'table' );
		$adds    = count( array_filter( $items, static fn( array $item ): bool => YoastRobotsRepair::ADD === $item['action'] ) );
		$removes = count( $items ) - $adds;

		if ( 'ids' === $format ) {
			\WP_CLI::line( implode( ' ', array_column( $items, 'id' ) ) );
		} elseif ( $items || 'table' !== $format ) {
			\WP_CLI\Utils\format_items( $format, $items, [ 'id', 'title', 'type', 'status', 'yoast', 'heirloom', 'action' ] );
		}

		if ( ! $items ) {
			if ( 'table' === $format ) {
				\WP_CLI::success( 'Every post with an explicit Yoast setting already matches its Heirloom flag. Nothing to repair.' );
			}
			return;
		}
		if ( ! isset( $assoc['fix'] ) ) {
			if ( 'table' === $format ) {
				\WP_CLI::log( "{$adds} to add noindex, {$removes} to remove it. Nothing was changed; run again with --fix to apply." );
			}
			return;
		}

		\WP_CLI::confirm( "Add noindex to {$adds} posts and remove it from {$removes}?", $assoc );
		$changed = $repair->apply( $items );
		// Sitemaps leave noindexed posts out: the flag's meta hooks mark the pages
		// holding these posts stale (at the end of this command). /llms.txt too:
		LlmsTxt::forgetCachedBody();
		LlmsTxt::markDirty();
		\WP_CLI::success( "Changed {$changed} posts: noindex added to {$adds}, removed from {$removes}. Their sitemap pages will rebuild." );
	}

	/**
	 * Run the SEO health audit.
	 *
	 * Exits with status 1 when a check reports an error (with --strict, a
	 * warning too), so a cron job or deploy script can alert on it.
	 *
	 * ## OPTIONS
	 * [--full]
	 * : Include reachability + content checks.
	 *
	 * [--strict]
	 * : Exit with status 1 on warnings as well as errors.
	 *
	 * [--format=<format>]
	 * : text or json.
	 * ---
	 * default: text
	 * ---
	 *
	 * ## EXAMPLES
	 *     wp heirloom-seo audit
	 *     wp heirloom-seo audit --full
	 *     wp heirloom-seo audit --strict --format=json
	 *
	 * @param string[]             $args
	 * @param array<string,string> $assoc
	 */
	public function audit( array $args, array $assoc ): void {
		$format = (string) ( $assoc['format'] ?? 'text' );
		if ( ! in_array( $format, [ 'text', 'json' ], true ) ) {
			\WP_CLI::error( '--format must be "text" or "json".' );
		}
		$audit    = new Audit( new Options() );
		$findings = $audit->configChecks();
		if ( isset( $assoc['full'] ) ) {
			$findings = array_merge( $findings, $audit->httpChecks(), $audit->contentChecks() );
		}

		if ( 'json' === $format ) {
			\WP_CLI::line( (string) wp_json_encode( array_values( $findings ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
		} else {
			$colors = [ 'ok' => '%g', 'warn' => '%y', 'error' => '%r', 'info' => '%c' ];
			foreach ( $findings as $finding ) {
				$color = $colors[ $finding['status'] ] ?? '%n';
				\WP_CLI::log( \WP_CLI::colorize( $color . str_pad( strtoupper( $finding['status'] ), 5 ) . '%n' ) . ' ' . $finding['label'] . ' — ' . $finding['detail'] );
			}
		}

		$code = self::auditExitCode( $findings, isset( $assoc['strict'] ) );
		if ( 0 !== $code ) {
			\WP_CLI::halt( $code );
		}
	}

	/**
	 * 1 when a finding is an error (or, strict, a warning), else 0.
	 *
	 * @param array<int,array{status:string}> $findings
	 */
	public static function auditExitCode( array $findings, bool $strict ): int {
		$failing = $strict ? [ 'error', 'warn' ] : [ 'error' ];
		foreach ( $findings as $finding ) {
			if ( in_array( $finding['status'] ?? '', $failing, true ) ) {
				return 1;
			}
		}
		return 0;
	}
}
