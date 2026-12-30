<?php
declare( strict_types=1 );

namespace OrchardGrove\HeirloomSeo\Audit;

use OrchardGrove\HeirloomSeo\Migration\Yoast;
use OrchardGrove\HeirloomSeo\Modules\Sitemaps\Sitemaps;
use OrchardGrove\HeirloomSeo\Settings\Options;
use OrchardGrove\HeirloomSeo\Support\FileCache;
use OrchardGrove\HeirloomSeo\Support\Visibility;
use WP_Post;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Practical SEO diagnostics — no score, no gimmicks. Cheap config checks run
 * anytime; HTTP and content checks are heavier and run on demand only.
 *
 * Each finding: [ status: ok|warn|error|info, label, detail ].
 */
final class Audit {

	public const CONTENT_LIMIT = 5000;

	public function __construct( private Options $options ) {}

	/** @return array<int,array{status:string,label:string,detail:string}> */
	public function configChecks(): array {
		$out = [];

		$discouraged = Visibility::discouraged();
		if ( $discouraged ) {
			// wp_get_environment_type() is 'production' unless the host or wp-config says otherwise.
			$env   = wp_get_environment_type();
			$out[] = 'production' === $env
				? [ 'status' => 'error', 'label' => __( 'Search engine visibility', 'heirloom-seo' ), 'detail' => __( 'Search engines are discouraged (Settings → Reading), so every page says noindex and Heirloom isn’t serving sitemaps or llms.txt or sending IndexNow pings. If this is the live site, untick “Discourage search engines from indexing this site” now.', 'heirloom-seo' ) ]
				: [ 'status' => 'info', 'label' => __( 'Search engine visibility', 'heirloom-seo' ), 'detail' => sprintf( /* translators: %s: environment type, e.g. staging. */ __( 'Search engines are discouraged (Settings → Reading), as expected on a %s site. Untick it when the site goes live.', 'heirloom-seo' ), $env ) ];
		}

		$conflicts = $this->conflictingPlugins();
		$out[]     = $conflicts
			? [ 'status' => 'error', 'label' => __( 'Conflicting SEO plugin', 'heirloom-seo' ), 'detail' => sprintf( /* translators: %s: plugin names. */ __( '%s is active alongside Heirloom — disable it to avoid duplicate tags.', 'heirloom-seo' ), implode( ', ', $conflicts ) ) ]
			: [ 'status' => 'ok', 'label' => __( 'No conflicting SEO plugin', 'heirloom-seo' ), 'detail' => __( 'Heirloom is the only active SEO plugin.', 'heirloom-seo' ) ];

		$out[] = file_exists( ABSPATH . 'robots.txt' )
			? [ 'status' => 'warn', 'label' => __( 'robots.txt', 'heirloom-seo' ), 'detail' => __( 'A physical robots.txt exists and overrides Heirloom’s virtual rules.', 'heirloom-seo' ) ]
			: [ 'status' => 'ok', 'label' => __( 'robots.txt', 'heirloom-seo' ), 'detail' => __( 'Heirloom manages the virtual robots.txt.', 'heirloom-seo' ) ];

		$has_logo = '' !== $this->options->str( 'schema.org_logo' ) || (int) get_option( 'site_icon' ) > 0;
		$out[]    = $has_logo
			? [ 'status' => 'ok', 'label' => __( 'Schema identity', 'heirloom-seo' ), 'detail' => __( 'A logo / site icon is set for the Organization or Person.', 'heirloom-seo' ) ]
			: [ 'status' => 'warn', 'label' => __( 'Schema identity', 'heirloom-seo' ), 'detail' => __( 'No logo or site icon — your schema identity is incomplete.', 'heirloom-seo' ) ];

		if ( ! $this->options->bool( 'sitemaps.enabled' ) ) {
			$out[] = [ 'status' => 'info', 'label' => __( 'XML sitemap', 'heirloom-seo' ), 'detail' => __( 'The sitemap is disabled.', 'heirloom-seo' ) ];
		} elseif ( $discouraged ) {
			$out[] = [ 'status' => 'info', 'label' => __( 'XML sitemap', 'heirloom-seo' ), 'detail' => __( 'Enabled, but not served while search engines are discouraged.', 'heirloom-seo' ) ];
		} else {
			$out[] = [ 'status' => 'ok', 'label' => __( 'XML sitemap', 'heirloom-seo' ), 'detail' => sprintf( /* translators: %s: URL. */ __( 'Enabled at %s', 'heirloom-seo' ), home_url( '/sitemap.xml' ) ) ];
		}

		if ( $this->options->bool( 'indexnow.enabled' ) ) {
			if ( '' === $this->options->str( 'indexnow.key' ) ) {
				$out[] = [ 'status' => 'warn', 'label' => __( 'IndexNow', 'heirloom-seo' ), 'detail' => __( 'Enabled, but no key has been generated.', 'heirloom-seo' ) ];
			} elseif ( $discouraged ) {
				$out[] = [ 'status' => 'info', 'label' => __( 'IndexNow', 'heirloom-seo' ), 'detail' => __( 'Enabled, but nothing is sent while search engines are discouraged.', 'heirloom-seo' ) ];
			} else {
				$out[] = [ 'status' => 'ok', 'label' => __( 'IndexNow', 'heirloom-seo' ), 'detail' => __( 'Enabled with a key.', 'heirloom-seo' ) ];
			}
		}

		// Yoast printed these on the home page; a search console verified by the
		// meta tag re-checks, finds none and eventually drops the site (0.7.32).
		$codes = Yoast::carryOverSettings( true, [ 'verification' ] );
		if ( $codes ) {
			$names = [
				'verification.google'    => 'Google',
				'verification.bing'      => 'Bing',
				'verification.pinterest' => 'Pinterest',
				'verification.baidu'     => 'Baidu',
			];
			$out[] = [
				'status' => 'warn',
				'label'  => __( 'Site verification', 'heirloom-seo' ),
				'detail' => sprintf(
					/* translators: %s: search engines, e.g. "Google, Bing". */
					__( 'Yoast SEO has site verification codes for %s that Heirloom SEO isn’t printing. A search console verified by its meta tag can drop the site’s verified ownership. Carry them over under Tools → Carry over Yoast SEO settings.', 'heirloom-seo' ),
					implode( ', ', array_intersect_key( $names, array_flip( $codes ) ) )
				),
			];
		}

		// Archive noindex settings Yoast had and Heirloom doesn't (0.7.34): the
		// archives' search visibility changed when Yoast was replaced.
		// A warning until the Robots tab has been saved: keeping Heirloom's
		// default is a choice too, and one a stored default can't tell apart.
		$robots = Yoast::carryOverSettings( true, [ 'robots' ] );
		if ( $robots ) {
			$saved = is_array( $this->options->raw()['robots'] ?? null );
			$names = [
				'robots.noindex_author' => __( 'author archives', 'heirloom-seo' ),
				'robots.noindex_date'   => __( 'date archives', 'heirloom-seo' ),
				'robots.noindex_tag'    => __( 'tag archives', 'heirloom-seo' ),
			];
			$out[] = [
				'status' => $saved ? 'info' : 'warn',
				'label'  => __( 'Archive indexing', 'heirloom-seo' ),
				'detail' => sprintf(
					/* translators: %s: archive types, e.g. "author archives, tag archives". */
					__( 'Yoast SEO’s noindex settings for %s differ from Heirloom SEO’s, so search engines now see those archives differently than under Yoast. Review them under Tools → Carry over Yoast SEO settings.', 'heirloom-seo' ),
					implode( ', ', array_intersect_key( $names, array_flip( $robots ) ) )
				),
			];
		}

		if ( $this->frontPageIsHome() ) {
			$out[] = [ 'status' => 'warn', 'label' => __( 'Front page title', 'heirloom-seo' ), 'detail' => __( 'Your front page’s title starts with “Home”, so that is the first thing people read in search results. Give the page an SEO title that says who you are, or take %title% out of the front page format on the Titles tab.', 'heirloom-seo' ) ];
		}

		if ( $this->options->bool( 'sitemaps.enabled' ) && ! $discouraged ) {
			$out = array_merge( $out, $this->sitemapChecks() );
		}

		$out[] = [ 'status' => 'ok', 'label' => __( 'AI export safety', 'heirloom-seo' ), 'detail' => __( 'Password-protected and noindex posts are excluded from AI exports.', 'heirloom-seo' ) ];

		return $out;
	}

	/**
	 * Sitemap health (0.7.34): whether built copies can be saved, pages
	 * waiting to rebuild, and whether the Google News sitemap lists anything.
	 *
	 * @return array<int,array{status:string,label:string,detail:string}>
	 */
	public function sitemapChecks(): array {
		$out = [];

		$out[] = FileCache::writable()
			? [ 'status' => 'ok', 'label' => __( 'Sitemap cache', 'heirloom-seo' ), 'detail' => __( 'Built sitemap pages are saved and served from the uploads folder.', 'heirloom-seo' ) ]
			: [ 'status' => 'error', 'label' => __( 'Sitemap cache', 'heirloom-seo' ), 'detail' => sprintf( /* translators: %s: folder path. */ __( 'WordPress can’t write to %s, so no built sitemap page is saved: each request builds it again (slow on a big site, and search engines get “being generated” while the build slots are busy). Make the folder writable by the web server.', 'heirloom-seo' ), FileCache::dir() ) ];

		$stale = count( FileCache::staleKeys( 'sub_' ) ) + count( FileCache::staleKeys( 'index' ) );
		if ( $stale > 0 ) {
			$out[] = [ 'status' => 'info', 'label' => __( 'Sitemap pages to rebuild', 'heirloom-seo' ), 'detail' => sprintf( /* translators: %d: number of sitemap pages. */ _n( '%d sitemap page changed and rebuilds when it’s next requested (search engines get the previous copy until then).', '%d sitemap pages changed and rebuild when they’re next requested (search engines get the previous copy until then).', $stale, 'heirloom-seo' ), $stale ) ];
		}

		if ( $this->options->bool( 'sitemaps.news_enabled' ) ) {
			$news = ( new Sitemaps( $this->options ) )->newsHealth();
			if ( ! $news['rule'] && $news['missing'] ) {
				$out[] = [ 'status' => 'warn', 'label' => __( 'Google News sitemap', 'heirloom-seo' ), 'detail' => sprintf( /* translators: %s: category or tag slugs. */ __( 'The News sitemap\'s rule names a category or tag that no longer exists (%s), renamed or deleted since, so /news-sitemap.xml lists nothing. Pick one on the Sitemaps tab (News category, News tag), or turn Google News off.', 'heirloom-seo' ), implode( ', ', $news['missing'] ) ) ];
			} elseif ( ! $news['rule'] ) {
				$out[] = [ 'status' => 'warn', 'label' => __( 'Google News sitemap', 'heirloom-seo' ), 'detail' => __( 'The News sitemap is on, but no category or tag matches its rule (Sitemaps tab: News category, News tag or Fallback term name), so /news-sitemap.xml lists nothing. Pick the category or tag there, or turn Google News off.', 'heirloom-seo' ) ];
			} else {
				$out[] = [ 'status' => $news['recent'] > 0 ? 'ok' : 'info', 'label' => __( 'Google News sitemap', 'heirloom-seo' ), 'detail' => sprintf( /* translators: %d: number of posts. */ _n( '%d post from the last 48 hours is in /news-sitemap.xml.', '%d posts from the last 48 hours are in /news-sitemap.xml.', $news['recent'], 'heirloom-seo' ), $news['recent'] ) ];
			}
		}

		return $out;
	}

	/** @return array<int,array{status:string,label:string,detail:string}> */
	public function httpChecks(): array {
		$out = [];

		// While search engines are discouraged the sitemap and the IndexNow key
		// file 404 on purpose, so fetching them would only report false errors.
		if ( Visibility::discouraged() ) {
			return $out;
		}

		if ( $this->options->bool( 'sitemaps.enabled' ) ) {
			$url      = home_url( '/sitemap.xml' );
			$response = wp_remote_get( $url, [ 'timeout' => 8 ] );
			if ( is_wp_error( $response ) ) {
				$out[] = [ 'status' => 'error', 'label' => __( 'Sitemap reachable', 'heirloom-seo' ), 'detail' => $response->get_error_message() ];
			} else {
				$code = (int) wp_remote_retrieve_response_code( $response );
				$body = (string) wp_remote_retrieve_body( $response );
				if ( 200 !== $code ) {
					$out[] = [ 'status' => 'error', 'label' => __( 'Sitemap reachable', 'heirloom-seo' ), 'detail' => sprintf( /* translators: 1: code, 2: url. */ __( 'Returned HTTP %1$d at %2$s', 'heirloom-seo' ), $code, $url ) ];
				} elseif ( $this->isWellFormedXml( $body ) ) {
					$out[] = [ 'status' => 'ok', 'label' => __( 'Sitemap valid', 'heirloom-seo' ), 'detail' => sprintf( /* translators: %d: count. */ __( 'Well-formed XML, %d sub-sitemaps in the index.', 'heirloom-seo' ), substr_count( $body, '<sitemap>' ) ) ];
				} else {
					$out[] = [ 'status' => 'error', 'label' => __( 'Sitemap valid', 'heirloom-seo' ), 'detail' => __( 'The sitemap XML is not well-formed.', 'heirloom-seo' ) ];
				}
			}
		}

		$out = array_merge( $out, $this->otherAddressCheck() );

		$key = $this->options->str( 'indexnow.key' );
		if ( $this->options->bool( 'indexnow.enabled' ) && '' !== $key ) {
			$key_url  = home_url( '/' . $key . '.txt' );
			$response = wp_remote_get( $key_url, [ 'timeout' => 8 ] );
			$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			$body     = is_wp_error( $response ) ? '' : trim( (string) wp_remote_retrieve_body( $response ) );
			$out[]    = ( 200 === $code && $body === $key )
				? [ 'status' => 'ok', 'label' => __( 'IndexNow key file', 'heirloom-seo' ), 'detail' => __( 'Reachable and correct.', 'heirloom-seo' ) ]
				: [ 'status' => 'warn', 'label' => __( 'IndexNow key file', 'heirloom-seo' ), 'detail' => sprintf( /* translators: %s: url. */ __( 'Not reachable at %s (flush permalinks?).', 'heirloom-seo' ), $key_url ) ];
		}

		return $out;
	}

	/**
	 * www.example.com for a site at example.com, and the other way round
	 * (0.7.46): people type and link to both. '' when the site has no such twin:
	 * a subdomain, an IP address, a name that only works on one computer.
	 */
	public static function otherHost( string $host ): string {
		$host = strtolower( $host );
		if ( '' === $host || ! str_contains( $host, '.' ) || preg_match( '~^[\d.]+$|:|\.(?:local|localhost|test|example|invalid|internal)$~', $host ) ) {
			return '';
		}
		if ( str_starts_with( $host, 'www.' ) ) {
			return substr( $host, 4 );
		}
		$labels = explode( '.', $host );
		// example.com, or example.co.uk: a country's two-letter ending after a short second level.
		$bare = 2 === count( $labels ) || ( 3 === count( $labels ) && 2 === strlen( $labels[2] ) && strlen( $labels[1] ) <= 3 );
		return $bare ? 'www.' . $host : '';
	}

	/** @return array<int,array{status:string,label:string,detail:string}> */
	private function otherAddressCheck(): array {
		$home  = home_url( '/' );
		$host  = (string) wp_parse_url( $home, PHP_URL_HOST );
		$other = self::otherHost( $host );
		if ( '' === $other || wp_parse_url( $home, PHP_URL_PORT ) ) {
			return [];
		}
		$label    = __( 'The other address', 'heirloom-seo' );
		$response = wp_remote_get( ( (string) wp_parse_url( $home, PHP_URL_SCHEME ) ) . '://' . $other . '/', [ 'timeout' => 8, 'redirection' => 0 ] );
		if ( is_wp_error( $response ) ) {
			return [ [ 'status' => 'warn', 'label' => $label, 'detail' => sprintf( /* translators: 1: the other address, such as www.example.com, 2: the site's address, 3: the error. */ __( '%1$s didn’t answer, so anyone who types or links to it gets an error instead of your site. Add a DNS record for it, and have it redirect to %2$s. (%3$s)', 'heirloom-seo' ), $other, $host, $response->get_error_message() ) ] ];
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$to   = $code >= 300 && $code < 400 ? (string) wp_parse_url( (string) wp_remote_retrieve_header( $response, 'location' ), PHP_URL_HOST ) : '';
		if ( strtolower( $to ) === strtolower( $host ) ) {
			return [ [ 'status' => 'ok', 'label' => $label, 'detail' => sprintf( /* translators: 1: www.example.com, 2: example.com. */ __( '%1$s redirects to %2$s.', 'heirloom-seo' ), $other, $host ) ] ];
		}
		if ( in_array( $code, [ 401, 403, 429, 503 ], true ) ) {
			return [ [ 'status' => 'info', 'label' => $label, 'detail' => sprintf( /* translators: 1: www.example.com, 2: HTTP code. */ __( '%1$s answered HTTP %2$d to this check, which a firewall can cause. Open it in a browser: it should send you to your site.', 'heirloom-seo' ), $other, $code ) ] ];
		}
		return [ [ 'status' => 'warn', 'label' => $label, 'detail' => sprintf( /* translators: 1: www.example.com, 2: HTTP code, 3: example.com. */ __( '%1$s answers (HTTP %2$d) without redirecting to %3$s. Set up a 301 redirect, so readers and links end up at one address.', 'heirloom-seo' ), $other, $code, $host ) ] ];
	}

	/** Whether a static front page's title in search results begins with "Home" (0.7.46). */
	private function frontPageIsHome(): bool {
		$id   = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
		$page = $id > 0 ? get_post( $id ) : null;
		if ( ! $page instanceof WP_Post ) {
			return false;
		}
		$title = (string) get_post_meta( $id, '_heirloom_seo_title', true );
		$title = '' !== $title ? $title : $this->options->str( 'titles.front' );
		$title = str_replace( '%title%', $page->post_title, $title );
		return 1 === preg_match( '~^\s*home\s*(?:page)?\s*(?:%|[-–—|:·•»]|$)~iu', $title );
	}

	/**
	 * Published pages the sitemap lists that look like leftovers (0.7.46), each
	 * as “Title” (reason).
	 *
	 * @return string[]
	 */
	private function strayPages(): array {
		if ( ! $this->options->bool( 'sitemaps.enabled' ) || ! in_array( 'page', $this->options->arr( 'sitemaps.post_types' ) ?: [ 'page' ], true ) ) {
			return [];
		}
		global $wpdb;
		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- "Run full scan" and WP-CLI only.
			"SELECT p.ID, p.post_title, p.post_name, LEFT(p.post_content, 2000) AS post_content
			FROM {$wpdb->posts} p
			LEFT JOIN {$wpdb->postmeta} n ON n.post_id = p.ID AND n.meta_key = '_heirloom_seo_noindex' AND n.meta_value NOT IN ('', '0')
			LEFT JOIN {$wpdb->postmeta} t ON t.post_id = p.ID AND t.meta_key = '_wp_page_template' AND t.meta_value NOT IN ('', 'default')
			WHERE p.post_type = 'page' AND p.post_status = 'publish' AND p.post_password = '' AND n.meta_id IS NULL AND t.meta_id IS NULL
			ORDER BY p.ID LIMIT 1000"
		);
		$keep = [ (int) get_option( 'page_on_front' ), (int) get_option( 'page_for_posts' ), (int) get_option( 'wp_page_for_privacy_policy' ), (int) get_option( 'woocommerce_shop_page_id' ) ];
		$why  = [
			'test'    => __( 'a test page', 'heirloom-seo' ),
			'payment' => __( 'a payment or account page', 'heirloom-seo' ),
			'empty'   => __( 'almost empty', 'heirloom-seo' ),
		];
		$out  = [];
		foreach ( $rows as $row ) {
			$reason = in_array( (int) $row->ID, $keep, true ) ? '' : self::strayReason( (string) $row->post_title, (string) $row->post_name, (string) $row->post_content );
			if ( '' !== $reason ) {
				$out[] = '“' . ( '' !== trim( (string) $row->post_title ) ? wp_strip_all_tags( (string) $row->post_title ) : '/' . $row->post_name . '/' ) . '” (' . $why[ $reason ] . ')';
			}
		}
		return $out;
	}

	/** 'test', 'payment', 'empty', or '' for a page that looks meant to be found. */
	public static function strayReason( string $title, string $slug, string $content ): string {
		$name = strtolower( trim( $title ) );
		if ( preg_match( '~^(?:test(?:ing)?(?:[ -]?(?:page|post))?|sample page|hello world!?|untitled|lorem ipsum)(?:\s*\d+)?$~', $name )
			|| preg_match( '~^(?:test(?:ing)?(?:-page)?|sample-page|untitled|elementor-\d+)(?:-\d+)?$~', $slug ) ) {
			return 'test';
		}
		if ( preg_match( '~^(?:payment|purchase|order|donation|transaction|checkout)-(?:confirmation|confirmed|failed|failure|success|successful|received|receipt|complete|completed|cancell?ed)(?:-\d+)?$|^(?:checkout|cart|my-account|log-?in|register|lost-password|reset-password)(?:-\d+)?$~', $slug ) ) {
			return 'payment';
		}
		// A block, a shortcode, a form or a picture can be the whole page.
		$builds = preg_match( '~<!-- wp:(?!paragraph|heading|spacer|separator|freeform|group|columns?)|\[[a-z]|<(?:form|iframe|script|img|video|audio|object|embed)\b~i', $content );
		$text   = trim( (string) preg_replace( '~\s+~', ' ', wp_strip_all_tags( $content ) ) );
		return ! $builds && ( function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text ) ) < 25 ? 'empty' : '';
	}

	/** @return array<int,array{status:string,label:string,detail:string}> */
	public function contentChecks(): array {
		$out = [];

		$stray = $this->strayPages();
		$out[] = $stray
			? [
				'status' => 'warn',
				'label'  => __( 'Pages not meant for search', 'heirloom-seo' ),
				'detail' => sprintf(
					/* translators: 1: count, 2: page titles, each with a reason in brackets. */
					_n( '%1$d page in your sitemap doesn’t look meant for search engines: %2$s. Move it to drafts, or tick “noindex” in its Heirloom SEO box.', '%1$d pages in your sitemap don’t look meant for search engines: %2$s. Move them to drafts, or tick “noindex” in their Heirloom SEO box.', count( $stray ), 'heirloom-seo' ),
					count( $stray ),
					implode( ', ', array_slice( $stray, 0, 8 ) ) . ( count( $stray ) > 8 ? ' …' : '' )
				),
			]
			: [ 'status' => 'ok', 'label' => __( 'Pages not meant for search', 'heirloom-seo' ), 'detail' => __( 'No test, near-empty or payment pages found in the sitemap.', 'heirloom-seo' ) ];

		$dupes = $this->duplicateTitles();
		$out[] = $dupes
			? [ 'status' => 'warn', 'label' => __( 'Duplicate titles', 'heirloom-seo' ), 'detail' => sprintf( /* translators: 1: count, 2: example. */ __( '%1$d titles are shared by more than one post (e.g. “%2$s”).', 'heirloom-seo' ), count( $dupes ), $dupes[0] ) ]
			: [ 'status' => 'ok', 'label' => __( 'Duplicate titles', 'heirloom-seo' ), 'detail' => __( 'No duplicate post/page titles found.', 'heirloom-seo' ) ];

		$missing = $this->missingDescriptions();
		$out[]   = $missing['count'] > 0
			? [ 'status' => 'warn', 'label' => __( 'Deliberate descriptions', 'heirloom-seo' ), 'detail' => sprintf( /* translators: 1: count, 2: scanned. */ __( '%1$d of the %2$d most-recent posts/pages have no description or excerpt (they fall back to an auto-generated one).', 'heirloom-seo' ), $missing['count'], $missing['scanned'] ) ]
			: [ 'status' => 'ok', 'label' => __( 'Deliberate descriptions', 'heirloom-seo' ), 'detail' => __( 'Every scanned post has a description or excerpt.', 'heirloom-seo' ) ];

		return $out;
	}

	/** @return array{cache_built:string} */
	public function status(): array {
		$ts = $this->lastCacheBuild();
		return [
			'cache_built' => $ts ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts ) : __( 'never (built on demand)', 'heirloom-seo' ),
		];
	}

	/** @return string[] */
	private function conflictingPlugins(): array {
		$known  = [
			'wordpress-seo/wp-seo.php'                    => 'Yoast SEO',
			'seo-by-rank-math/rank-math.php'              => 'Rank Math',
			'all-in-one-seo-pack/all_in_one_seo_pack.php' => 'All in One SEO',
			'autodescription/autodescription.php'         => 'The SEO Framework',
			'wp-seopress/seopress.php'                    => 'SEOPress',
		];
		$active = (array) get_option( 'active_plugins', [] );
		$found  = [];
		foreach ( $known as $file => $label ) {
			if ( in_array( $file, $active, true ) ) {
				$found[] = $label;
			}
		}
		return $found;
	}

	/** @return string[] up to 20 duplicated titles. */
	private function duplicateTitles(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_col( "SELECT post_title FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ('post','page') AND post_title <> '' GROUP BY post_title HAVING COUNT(*) > 1 ORDER BY COUNT(*) DESC LIMIT 20" );
		return array_map( 'strval', $rows );
	}

	/** @return array{count:int,scanned:int} */
	private function missingDescriptions(): array {
		$query = new WP_Query(
			[
				'post_type'              => [ 'post', 'page' ],
				'post_status'            => 'publish',
				'posts_per_page'         => self::CONTENT_LIMIT,
				'orderby'                => 'modified',
				'order'                  => 'DESC',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'update_post_meta_cache' => true,
			]
		);

		$count   = 0;
		$scanned = 0;
		foreach ( $query->posts as $post ) {
			++$scanned;
			$manual = get_post_meta( $post->ID, '_heirloom_seo_desc', true );
			if ( is_string( $manual ) && '' !== $manual ) {
				continue;
			}
			if ( '' !== trim( (string) $post->post_excerpt ) ) {
				continue;
			}
			++$count;
		}

		return [ 'count' => $count, 'scanned' => $scanned ];
	}

	private function lastCacheBuild(): int {
		$dir = FileCache::dir();
		if ( ! is_dir( $dir ) ) {
			return 0;
		}
		$latest = 0;
		foreach ( glob( trailingslashit( $dir ) . '*.cache' ) ?: [] as $file ) {
			$latest = max( $latest, (int) filemtime( $file ) );
		}
		return $latest;
	}

	private function isWellFormedXml( string $xml ): bool {
		if ( '' === trim( $xml ) || ! class_exists( '\DOMDocument' ) ) {
			return false;
		}
		$doc = new \DOMDocument();
		libxml_use_internal_errors( true );
		$ok = $doc->loadXML( $xml );
		libxml_clear_errors();
		return (bool) $ok;
	}
}
