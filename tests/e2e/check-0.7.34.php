<?php
// phpcs:ignoreFile -- dev-only E2E script, never shipped (build.php leaves tests/ out).
// Heirloom SEO 0.7.34 (resumable import, front page description, sitemap health,
// more Yoast settings, Yoast breadcrumb stand-ins, term SEO fields), plus the
// 0.7.35 review fixes (marked 0.7.35), against real
// WordPress + MySQL 8.4, through WP-CLI only. ONLY against the throwaway site from
// tests/e2e/setup.sh: it fills wp_postmeta with 300,000 synthetic rows, ALTERs
// it, and overwrites options.
//   wp --path=<scratch>/wp eval-file tests/e2e/check-0.7.34.php | grep -E '^(PASS|FAIL|INFO|E2E)'
// Ends with "E2E ALL PASS" or "E2E FAILED".
use OrchardGrove\HeirloomSeo\Admin\TermFields;
use OrchardGrove\HeirloomSeo\Context;
use OrchardGrove\HeirloomSeo\Migration\Aioseo;
use OrchardGrove\HeirloomSeo\Migration\Importer;
use OrchardGrove\HeirloomSeo\Migration\Yoast;
use OrchardGrove\HeirloomSeo\Modules\Meta\Meta;
use OrchardGrove\HeirloomSeo\Modules\Robots\Robots;
use OrchardGrove\HeirloomSeo\Modules\Sitemaps\Sitemaps;
use OrchardGrove\HeirloomSeo\Plugin;
use OrchardGrove\HeirloomSeo\Settings\Options;
use OrchardGrove\HeirloomSeo\Support\TermMeta;

function e2e_check( string $name, bool $ok, string $detail = '' ): void {
	$GLOBALS['e2e_fails'] = ( $GLOBALS['e2e_fails'] ?? 0 ) + ( $ok ? 0 : 1 );
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( $ok || '' === $detail ? '' : "  -- {$detail}" ) . "\n";
}

function e2e_at( array $query ): void {
	$GLOBALS['wp']->main( $query );
	Context::reset();
}

function e2e_run(): void {
	global $wpdb;
	wp_set_current_user( 1 );
	update_option( 'heirloom_seo', [] );
	// The term links below are plain (?cat=ID). wp core install turns pretty
	// permalinks on when its loopback request works (the server is running).
	$GLOBALS['wp_rewrite']->set_permalink_structure( '' ); // update_option() alone leaves $wp_rewrite pretty.
	update_option( 'blogname', 'E2E Site' );
	update_option( 'blogdescription', 'Just testing' );
	update_option( 'show_on_front', 'posts' );

	// --- #1 keyset paging on a big postmeta ----------------------------------
	$wpdb->query( 'SET SESSION cte_max_recursion_depth = 200000' );
	$base = 1000000;
	// 100,000 posts' worth: a Yoast title on every 4th, and the noise every post has.
	$wpdb->query( "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 100000) SELECT {$base} + i, '_edit_lock', '1700000000:1' FROM n" );
	$wpdb->query( "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 100000) SELECT {$base} + i, '_thumbnail_id', '5' FROM n" );
	$wpdb->query( "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 100000) SELECT {$base} + i * 4, '_yoast_wpseo_title', CONCAT('Synthetic ', i) FROM n WHERE i <= 25000" );
	$wpdb->query( "ANALYZE TABLE {$wpdb->postmeta}" );
	$rows = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta}" );
	e2e_check( 'premise: postmeta holds the synthetic rows', $rows >= 225000, (string) $rows );

	$yoast = new Yoast();
	$first = $yoast->postIdsAfter( $base, 3 );
	e2e_check( 'keyset: the first page is the lowest IDs, ascending', [ $base + 4, $base + 8, $base + 12 ] === $first, wp_json_encode( $first ) );
	$deep = $yoast->postIdsAfter( $base + 90000, 3 );
	e2e_check( 'keyset: a deep page starts right after the cursor', [ $base + 90004, $base + 90008, $base + 90012 ] === $deep, wp_json_encode( $deep ) );

	$keys  = "'_yoast_wpseo_title','_yoast_wpseo_metadesc','_yoast_wpseo_canonical','_yoast_wpseo_meta-robots-noindex','_yoast_wpseo_opengraph-image','_yoast_wpseo_primary_category'";
	$sql   = "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE post_id > %d AND meta_key IN ({$keys}) AND meta_value <> '' ORDER BY post_id ASC LIMIT 100";
	$plan  = $wpdb->get_row( $wpdb->prepare( 'EXPLAIN ' . $sql, $base + 90000 ), ARRAY_A );
	echo 'INFO keyset EXPLAIN: key=' . ( $plan['key'] ?? 'NULL' ) . ' type=' . ( $plan['type'] ?? '' ) . ' rows=' . ( $plan['rows'] ?? '' ) . ' extra=' . ( $plan['Extra'] ?? '' ) . "\n";
	e2e_check( 'keyset: the query uses an index (no full scan)', 'ALL' !== ( $plan['type'] ?? 'ALL' ) && null !== ( $plan['key'] ?? null ), wp_json_encode( $plan ) );

	$time = static function ( callable $fn ): float {
		$t = microtime( true );
		for ( $i = 0; $i < 5; $i++ ) {
			$fn();
		}
		return ( microtime( true ) - $t ) / 5 * 1000;
	};
	$keyset_start = $time( static fn() => $yoast->postIdsAfter( $base, 100 ) );
	$keyset_deep  = $time( static fn() => $yoast->postIdsAfter( $base + 99000, 100 ) );
	$offset_deep  = $time( static fn() => $wpdb->get_col( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key IN ({$keys}) AND meta_value <> '' ORDER BY post_id ASC LIMIT 24800, 100" ) );
	printf( "INFO batch query ms: keyset at start %.1f, keyset near the end %.1f, old OFFSET near the end %.1f\n", $keyset_start, $keyset_deep, $offset_deep );
	e2e_check( 'keyset: a batch near the end costs about what the first does', $keyset_deep < max( 5.0, $keyset_start * 4 ), sprintf( '%.1f vs %.1f ms', $keyset_deep, $keyset_start ) );
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE post_id > %d", $base ) );

	// --- #1 a run records its place, resumes, forgets it when done -------------
	$ids = [];
	for ( $i = 1; $i <= 5; $i++ ) {
		$ids[] = $id = wp_insert_post( [ 'post_title' => "Post {$i}", 'post_status' => 'publish', 'post_content' => 'x' ] );
		update_post_meta( $id, '_yoast_wpseo_title', "Yoast title {$i} %%sep%% %%sitename%%" );
	}
	$importer = new Importer();
	$step     = $importer->step( $yoast, 0, 2, false );
	e2e_check( 'step 1: two posts, not done', 2 === $step['ids'] && ! $step['done'] && 2 === $step['imported'], wp_json_encode( $step ) );
	$point = Importer::resumePoint( 'yoast' );
	e2e_check( 'the place is stored after the batch', $ids[1] === ( $point['after'] ?? 0 ) && 2 === $point['seen'], wp_json_encode( $point ) );
	$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", Importer::STATE_OPTION ) );
	e2e_check( 'the state option is not autoloaded', in_array( $autoload, [ 'no', 'off' ], true ), (string) $autoload );
	$step = $importer->step( $yoast, $point['after'], 2, false );
	$step = $importer->step( $yoast, $step['cursor'], 2, false );
	e2e_check( 'the last batch is done with all five counted', $step['done'] && 5 === $step['seen'] && 5 === $step['imported_total'], wp_json_encode( $step ) );
	e2e_check( 'done: the state option is gone', false === get_option( Importer::STATE_OPTION ) );
	e2e_check( 'the titles came over', 'Yoast title 5 %sep% %sitename%' === get_post_meta( $ids[4], '_heirloom_seo_title', true ), (string) get_post_meta( $ids[4], '_heirloom_seo_title', true ) );

	// --- #1 a write the database refuses is a failure ---------------------------
	// All in One SEO's own table holds an emoji; postmeta is utf8mb3 and the
	// sanitizer that would store it as an entity is taken away: wpdb refuses.
	$table = $wpdb->prefix . 'aioseo_posts';
	$wpdb->query( "CREATE TABLE {$table} (id BIGINT AUTO_INCREMENT PRIMARY KEY, post_id BIGINT NOT NULL, title TEXT, description TEXT, canonical_url TEXT, robots_default TINYINT DEFAULT 1, robots_noindex TINYINT DEFAULT 0, robots_nofollow TINYINT DEFAULT 0, og_image_custom_url TEXT) DEFAULT CHARSET=utf8mb4" );
	$wpdb->query( "ALTER TABLE {$wpdb->postmeta} MODIFY meta_value LONGTEXT CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci" );
	// wpdb remembers each column's charset for the whole process: forget it.
	foreach ( [ 'col_meta', 'table_charset' ] as $memo ) {
		$prop = new ReflectionProperty( $wpdb, $memo );
		$prop->setValue( $wpdb, [] );
	}
	e2e_check( 'premise: wpdb sees postmeta as utf8mb3', in_array( $wpdb->get_col_charset( $wpdb->postmeta, 'meta_value' ), [ 'utf8', 'utf8mb3' ], true ) );
	$wpdb->insert( $table, [ 'post_id' => $ids[0], 'title' => 'Plain title' ] );
	$wpdb->insert( $table, [ 'post_id' => $ids[1], 'title' => 'Launch 🚀 day' ] );
	remove_all_filters( 'sanitize_post_meta__heirloom_seo_title' );
	remove_all_filters( 'sanitize_post_meta__heirloom_seo_title_for_post' );
	$batch = $importer->importBatch( new Aioseo(), 0, 10, true, false );
	e2e_check( 'the refused post is reported, the other imported', [ $ids[1] ] === $batch['failed_ids'] && 1 === $batch['imported'], wp_json_encode( $batch ) );
	e2e_check( 'the refused value was not stored mangled', ! str_contains( (string) get_post_meta( $ids[1], '_heirloom_seo_title', true ), '?' ), (string) get_post_meta( $ids[1], '_heirloom_seo_title', true ) );
	$wpdb->query( "DROP TABLE {$table}" );
	$wpdb->query( "ALTER TABLE {$wpdb->postmeta} MODIFY meta_value LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci" );
	foreach ( [ 'col_meta', 'table_charset' ] as $memo ) {
		$prop = new ReflectionProperty( $wpdb, $memo );
		$prop->setValue( $wpdb, [] );
	}

	// --- #6 term fields ----------------------------------------------------------
	$cat  = wp_insert_term( 'Politics', 'category' )['term_id'];
	$tag  = wp_insert_term( 'Hidden tag', 'post_tag' )['term_id'];
	$cat2 = wp_insert_term( 'Sports', 'category' )['term_id'];
	foreach ( $ids as $id ) {
		wp_set_post_terms( $id, [ $cat, $cat2 ], 'category' );
		wp_set_post_terms( $id, [ $tag ], 'post_tag' );
	}
	e2e_check( 'term meta registered on a WP-CLI request', registered_meta_key_exists( 'term', TermMeta::DESC ) );
	$_POST = [
		TermFields::NONCE   => wp_create_nonce( 'heirloom_seo_term_' . $cat ),
		'heirloom_seo_term' => [ 'desc' => 'Everything on %term_title% at %sitename%', 'noindex' => '1' ],
	];
	( new TermFields() )->save( (int) $cat, 0, 'category' );
	$_POST = [];
	e2e_check( 'the edit screen saved the description with its variables', 'Everything on %term_title% at %sitename%' === get_term_meta( $cat, TermMeta::DESC, true ), (string) get_term_meta( $cat, TermMeta::DESC, true ) );
	e2e_check( 'and the noindex flag', '1' === get_term_meta( $cat, TermMeta::NOINDEX, true ) );
	wp_update_term( $cat, 'category', [ 'name' => 'Politics' ] ); // Quick Edit-like: no fields.
	e2e_check( 'an update without the fields leaves them', '1' === get_term_meta( $cat, TermMeta::NOINDEX, true ) );

	e2e_at( [ 'cat' => $cat ] );
	$robots = ( new Robots( new Options() ) )->filterRobots( [] );
	e2e_check( 'the archive says noindex', ! empty( $robots['noindex'] ), wp_json_encode( $robots ) );
	$desc = ( new Meta( new Options() ) )->description( Context::instance() );
	e2e_check( 'the archive prints its own description', 'Everything on Politics at E2E Site' === $desc, $desc );

	// What the page itself prints: wp_head() with every hook the site has.
	e2e_at( [ 'cat' => $cat ] );
	ob_start();
	wp_head();
	$head = (string) ob_get_clean();
	e2e_check( 'the archive\'s <head> has noindex, follow', (bool) preg_match( "/<meta name=['\"]robots['\"] content=['\"]noindex, follow/", $head ), substr( $head, 0, 300 ) );
	e2e_check( 'and its own meta description', str_contains( $head, 'content="Everything on Politics at E2E Site"' ) );

	$sitemaps = new Sitemaps( new Options() );
	$xml      = (string) ( $sitemaps->build( 'sub', 'tax_category', 1 )['body'] ?? '' );
	e2e_check( 'the built category sitemap XML leaves it out', str_contains( $xml, '<urlset' ) && ! str_contains( $xml, 'cat=' . $cat . '<' ) && str_contains( $xml, 'cat=' . $cat2 . '<' ), substr( $xml, 0, 600 ) );
	$entries  = ( new ReflectionMethod( Sitemaps::class, 'termEntries' ) )->invoke( $sitemaps, 'category', 1 );
	$locs     = implode( ' ', array_column( $entries, 'loc' ) );
	$politics = (string) get_term_link( (int) $cat, 'category' );
	$sports   = (string) get_term_link( (int) $cat2, 'category' );
	e2e_check( 'the category sitemap leaves the noindexed term out (real get_terms SQL)', ! in_array( $politics, array_column( $entries, 'loc' ), true ) && in_array( $sports, array_column( $entries, 'loc' ), true ), $locs );
	$count = ( new ReflectionMethod( Sitemaps::class, 'termCount' ) )->invoke( $sitemaps, 'category' );
	e2e_check( 'and its count agrees (Uncategorized + Sports)', count( $entries ) === $count && 2 === $count, (string) $count );
	TermMeta::setNoindex( (int) $cat, false );
	e2e_check( 'cleared: the row is gone', [] === get_term_meta( $cat, TermMeta::NOINDEX ) );
	foreach ( [ 0, '0', 'false', '' ] as $off ) {
		update_term_meta( (int) $cat, TermMeta::NOINDEX, $off );
		e2e_check( '0.7.35: update_term_meta( noindex, ' . var_export( $off, true ) . ' ) leaves no row (real meta API + hooks)', [] === get_term_meta( $cat, TermMeta::NOINDEX ), wp_json_encode( get_term_meta( $cat, TermMeta::NOINDEX ) ) );
	}
	update_term_meta( (int) $cat, TermMeta::NOINDEX, 'yes' );
	e2e_check( '0.7.35: "yes" stores the flag', '1' === get_term_meta( $cat, TermMeta::NOINDEX, true ) );
	add_term_meta( (int) $cat2, TermMeta::NOINDEX, false );
	e2e_check( '0.7.35: add_term_meta( false ) leaves no row either', [] === get_term_meta( $cat2, TermMeta::NOINDEX ) );
	TermMeta::setNoindex( (int) $cat, false );

	// --- #6 Yoast's term data ------------------------------------------------------
	update_option( 'wpseo_taxonomy_meta', [ 'post_tag' => [ $tag => [ 'wpseo_desc' => 'Tag %%term_title%%', 'wpseo_noindex' => 'noindex' ], 999999 => [ 'wpseo_desc' => 'gone' ] ] ] );
	e2e_check( 'Yoast term import: one term', 1 === Yoast::importTerms( false, false ) );
	e2e_check( 'its description and noindex', 'Tag %term_title%' === get_term_meta( $tag, TermMeta::DESC, true ) && '1' === get_term_meta( $tag, TermMeta::NOINDEX, true ) );
	e2e_check( 'a second run writes nothing', 0 === Yoast::importTerms( false, false ) );

	// --- #2 the front page's description ------------------------------------------
	$o                         = get_option( 'heirloom_seo' );
	$o['titles']['front_desc'] = 'Daily news from %sitename%.';
	update_option( 'heirloom_seo', $o );
	e2e_at( [] );
	$desc = ( new Meta( new Options() ) )->description( Context::instance() );
	e2e_check( 'the latest-posts front page prints its description setting', 'Daily news from E2E Site.' === $desc, $desc );

	// --- #4 + #2 first activation carries the new groups ------------------------
	delete_option( 'heirloom_seo' );
	// 0.7.36: Yoast's breadcrumbs on, so the theme's call prints (#5 below).
	update_option( 'wpseo_titles', [ 'noindex-author-wpseo' => true, 'noindex-tax-post_tag' => true, 'metadesc-home-wpseo' => 'Yoast home %%sep%% %%sitename%%', 'company_or_person' => 'company', 'company_name' => 'E2E Media', 'breadcrumbs-enable' => true ] );
	update_option( 'wpseo_social', [ 'og_default_image' => 'https://example.org/share.png', 'twitter_site' => 'e2esite', 'facebook_site' => 'https://facebook.com/e2e' ] );
	Plugin::activate();
	$o = new Options();
	e2e_check( 'activation: archive noindex', $o->bool( 'robots.noindex_author' ) && $o->bool( 'robots.noindex_tag' ) );
	e2e_check( 'activation: home description', 'Yoast home %sep% %sitename%' === $o->str( 'titles.front_desc' ), $o->str( 'titles.front_desc' ) );
	e2e_check( 'activation: share image and X', 'https://example.org/share.png' === $o->str( 'social.default_image' ) && '@e2esite' === $o->str( 'social.twitter_site' ) );
	e2e_check( 'activation: identity', 'E2E Media' === $o->str( 'schema.org_name' ) && "https://facebook.com/e2e\nhttps://x.com/e2esite" === $o->str( 'schema.sameas' ), $o->str( 'schema.sameas' ) );
	e2e_check( 'nothing left pending', [] === Yoast::pending(), wp_json_encode( Yoast::pending() ) );

	// --- #5 the breadcrumb stand-ins --------------------------------------------------
	// The plugin's Options were read before the activation above (one request
	// here, two on a real site): read them again.
	( new ReflectionProperty( Plugin::class, 'instance' ) )->setValue( null, null );
	e2e_check( 'yoast_breadcrumb() exists without Yoast', function_exists( 'yoast_breadcrumb' ) );
	e2e_check( '[wpseo_breadcrumb] is registered', shortcode_exists( 'wpseo_breadcrumb' ) );
	e2e_at( [ 'p' => $ids[0] ] );
	$GLOBALS['wp_query']->the_post();
	$html = yoast_breadcrumb( '<p id="breadcrumbs">', '</p>', false );
	wp_reset_postdata();
	e2e_check( 'it prints the trail inline in the theme\'s <p>', str_starts_with( $html, '<p id="breadcrumbs"><span class="hseo-breadcrumbs">' ) && str_contains( $html, 'breadcrumb_last' ) && ! str_contains( $html, '<nav' ), $html );
	e2e_at( [ 'p' => $ids[0] ] );
	$GLOBALS['wp_query']->the_post();
	ob_start();
	echo yoast_breadcrumb( '<p id="breadcrumbs">', '</p>' );
	$echoed = (string) ob_get_clean();
	wp_reset_postdata();
	e2e_check( '0.7.35: "echo yoast_breadcrumb( … )" prints one trail', 1 === substr_count( $echoed, '<p id="breadcrumbs">' ), $echoed );

	wp_update_post( [ 'ID' => $ids[0], 'post_content' => 'Before. [wpseo_breadcrumb] After.' ] );
	e2e_at( [ 'p' => $ids[0] ] );
	$GLOBALS['wp_query']->the_post();
	$content = apply_filters( 'the_content', get_the_content() );
	wp_reset_postdata();
	e2e_check( 'a post\'s [wpseo_breadcrumb] shows the trail inside its paragraph', (bool) preg_match( '#<p>Before\. <span class="hseo-breadcrumbs">.*</span> After\.</p>#s', $content ), $content );

	// --- 0.7.35: a renamed News category; a stopped overwrite run ------------------
	$o                            = get_option( 'heirloom_seo' );
	$o['schema']['news_category'] = 'no-such-category';
	update_option( 'heirloom_seo', $o );
	$health = ( new Sitemaps( new Options() ) )->newsHealth();
	e2e_check( '0.7.35: a News category that no longer exists is missing, rule false', false === $health['rule'] && [ 'no-such-category' ] === $health['missing'], wp_json_encode( $health ) );
	$o['schema']['news_category'] = 'sports';
	update_option( 'heirloom_seo', $o );
	$health = ( new Sitemaps( new Options() ) )->newsHealth();
	e2e_check( '0.7.35: one that exists is a rule', true === $health['rule'] && [] === $health['missing'], wp_json_encode( $health ) );

	$step = ( new Importer() )->step( new Yoast(), 0, 2, true );
	e2e_check( '0.7.35: the saved run records its overwrite mode', true === ( Importer::resumePoint( 'yoast' )['overwrite'] ?? null ), wp_json_encode( Importer::resumePoint( 'yoast' ) ) );
	delete_option( Importer::STATE_OPTION );

	echo ( $GLOBALS['e2e_fails'] ?? 0 ) ? "E2E FAILED\n" : "E2E ALL PASS\n";
}

e2e_run();
