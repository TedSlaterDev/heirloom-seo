<?php
// phpcs:ignoreFile -- dev-only E2E script, never shipped (build.php leaves tests/ out).
// Heirloom SEO 0.7.33 (the /plugin-review fixes) against real WordPress + MySQL 8.4,
// through WP-CLI only. ONLY against the throwaway site from tests/e2e/setup.sh: it
// ALTERs wp_postmeta and overwrites the heirloom_seo option.
//   wp --path=<scratch>/wp eval-file tests/e2e/check-0.7.33.php | grep -E '^(PASS|FAIL|E2E)'
// Ends with "E2E ALL PASS" or "E2E FAILED". Run it in a fresh process on a fresh
// site: wpdb caches each column's charset for the whole process.
use OrchardGrove\HeirloomSeo\Admin\Metabox;
use OrchardGrove\HeirloomSeo\Cli\Commands;
use OrchardGrove\HeirloomSeo\Context;
use OrchardGrove\HeirloomSeo\Modules\Meta\Meta;
use OrchardGrove\HeirloomSeo\Modules\Sitemaps\Sitemaps;
use OrchardGrove\HeirloomSeo\Settings\Options;
use OrchardGrove\HeirloomSeo\Support\PrimaryCategory;

function e2e_check( string $name, bool $ok, string $detail = '' ): void {
	$GLOBALS['e2e_fails'] = ( $GLOBALS['e2e_fails'] ?? 0 ) + ( $ok ? 0 : 1 );
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( $ok || '' === $detail ? '' : "  -- {$detail}" ) . "\n";
}

function e2e_title( int $post_id ): string {
	$GLOBALS['wp']->main( [ 'p' => $post_id ] );
	$GLOBALS['wp_query']->the_post();
	Context::reset();
	$title = ( new Meta( new Options() ) )->title( Context::instance() );
	wp_reset_postdata();
	return $title;
}

function e2e_run(): void {
	global $wpdb;
	wp_set_current_user( 1 );
	update_option( 'heirloom_seo', [] );
	update_option( 'blogname', 'E2E Site' );
	update_option( 'blogdescription', 'Just testing' );
	$run = substr( md5( uniqid( '', true ) ), 0, 6 );

	// --- #6 meta registered outside wp-admin --------------------------------
	e2e_check( 'WP-CLI request: not admin', ! is_admin() );
	e2e_check( 'post meta registered on a WP-CLI request', registered_meta_key_exists( 'post', '_heirloom_seo_title', 'post' ) || registered_meta_key_exists( 'post', '_heirloom_seo_title' ) );
	$wpdb->query( "ALTER TABLE {$wpdb->postmeta} MODIFY meta_value LONGTEXT CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci" );
	e2e_check( 'postmeta.meta_value is utf8mb3', in_array( $wpdb->get_col_charset( $wpdb->postmeta, 'meta_value' ), [ 'utf8', 'utf8mb3' ], true ) );
	$p1 = wp_insert_post( [ 'post_title' => 'Emoji', 'post_status' => 'publish', 'post_content' => 'x' ] );
	update_post_meta( $p1, '_heirloom_seo_title', 'Launch 🚀 day' );
	e2e_check( 'a WP-CLI write of an emoji is kept (stored as an entity)', 'Launch &#x1f680; day' === get_post_meta( $p1, '_heirloom_seo_title', true ), var_export( get_post_meta( $p1, '_heirloom_seo_title', true ), true ) );

	// Registered on REST requests now too, but kept out of the REST API.
	wp_set_current_user( 0 );
	$rest = rest_do_request( new WP_REST_Request( 'GET', "/wp/v2/posts/{$p1}" ) )->get_data();
	wp_set_current_user( 1 );
	e2e_check( 'premise: REST GET answers for the post', (int) ( $rest['id'] ?? 0 ) === $p1 );
	e2e_check( 'REST shows none of the SEO fields', [] === array_filter( array_keys( (array) ( $rest['meta'] ?? [] ) ), static fn( $k ) => str_starts_with( (string) $k, '_heirloom_seo' ) ), (string) wp_json_encode( $rest['meta'] ?? null ) );

	// --- #4 the box shows it as the emoji ------------------------------------
	update_post_meta( $p1, '_heirloom_seo_desc', 'Liftoff 🚀 at noon' );
	ob_start();
	( new Metabox( new Options() ) )->render( get_post( $p1 ) );
	$html = (string) ob_get_clean();
	e2e_check( 'box: title field holds the emoji', str_contains( $html, 'value="Launch 🚀 day"' ) );
	e2e_check( 'box: description field holds the emoji', str_contains( $html, '>Liftoff 🚀 at noon</textarea>' ) );

	// --- #1 a revision save leaves the post's box values alone --------------
	$a  = wp_insert_term( "Alpha {$run}", 'category' )['term_id'];
	$b  = wp_insert_term( "Beta {$run}", 'category' )['term_id'];
	$p2 = wp_insert_post( [ 'post_title' => 'Revisions', 'post_status' => 'publish', 'post_content' => 'first', 'post_category' => [ $a, $b ] ] );
	update_post_meta( $p2, PrimaryCategory::META, $b );
	update_post_meta( $p2, '_heirloom_seo_title', 'Kept title' );
	add_action( 'save_post', [ new Metabox( new Options() ), 'save' ], 10, 2 );
	$_POST = [
		'heirloom_seo_nonce'  => wp_create_nonce( 'heirloom_seo_meta' ),
		PrimaryCategory::META => (string) $b,
		'_heirloom_seo_title' => 'Kept title',
	];
	$before = count( wp_get_post_revisions( $p2 ) );
	wp_update_post( [ 'ID' => $p2, 'post_content' => 'second, edited' ] ); // The Classic editor's Update.
	e2e_check( 'premise: the update saved a revision', count( wp_get_post_revisions( $p2 ) ) > $before );
	e2e_check( 'primary category kept through the revision save', (int) get_post_meta( $p2, PrimaryCategory::META, true ) === $b, var_export( get_post_meta( $p2, PrimaryCategory::META, true ), true ) );

	$_POST['_heirloom_seo_title'] = 'Unsaved preview title';
	$_POST[ PrimaryCategory::META ] = (string) $a;
	$autosave = wp_create_post_autosave( [ 'post_ID' => $p2, 'post_title' => 'Revisions', 'content' => 'preview text', 'post_type' => 'post', 'excerpt' => '' ] );
	e2e_check( 'premise: Preview Changes saved an autosave', is_int( $autosave ) && $autosave > 0, var_export( $autosave, true ) );
	e2e_check( 'preview autosave left the live title alone', 'Kept title' === get_post_meta( $p2, '_heirloom_seo_title', true ), (string) get_post_meta( $p2, '_heirloom_seo_title', true ) );
	e2e_check( 'preview autosave left the primary category alone', (int) get_post_meta( $p2, PrimaryCategory::META, true ) === $b );
	$_POST = [];
	remove_all_actions( 'save_post' );

	// --- #3 Yoast import under WP-CLI ---------------------------------------
	$p3 = wp_insert_post( [ 'post_title' => 'From Yoast', 'post_status' => 'publish', 'post_content' => str_repeat( 'body ', 2000 ), 'post_category' => [ $a, $b ] ] );
	update_post_meta( $p3, '_yoast_wpseo_primary_category', (string) $b );
	update_post_meta( $p3, '_yoast_wpseo_title', '%%title%% %%sep%% %%sitename%%' );
	wp_cache_flush_runtime();
	( new Commands() )->import( [ 'yoast' ], [] );
	e2e_check( 'Yoast primary category imported', (int) get_post_meta( $p3, PrimaryCategory::META, true ) === $b );
	wp_cache_flush_runtime();
	( new Commands() )->import( [ 'yoast' ], [ 'overwrite' => '' ] );
	e2e_check( 'the import leaves no post row behind in the runtime cache', false === wp_cache_get( $p3, 'posts' ) );
	e2e_check( 'the import leaves no post meta behind in the runtime cache', false === wp_cache_get( $p3, 'post_meta' ) );

	// --- Rank Math variables -------------------------------------------------
	$p4 = wp_insert_post( [ 'post_title' => 'From Rank Math', 'post_status' => 'publish', 'post_content' => 'x' ] );
	update_post_meta( $p4, 'rank_math_title', '%title% %sep% %sitedesc% %currentyear% %focuskw%' );
	update_post_meta( $p4, 'rank_math_description', 'By %name% %customfield(subtitle)%' );
	( new Commands() )->import( [ 'rankmath' ], [] );
	$sep   = ( new Options() )->str( 'general.separator', '–' );
	$title = e2e_title( $p4 );
	e2e_check( 'Rank Math title prints with no raw variable', "From Rank Math {$sep} Just testing " . wp_date( 'Y' ) === $title, $title );

	// --- #5 News sitemap turned off ------------------------------------------
	$sm = new Sitemaps( new Options() );
	e2e_check( 'News sitemap served while on', 200 === ( $sm->respond( 'news', '', 0 )['status'] ?? 0 ) );
	update_option( 'heirloom_seo', array_replace_recursive( (array) get_option( 'heirloom_seo', [] ), [ 'sitemaps' => [ 'news_enabled' => false ] ] ) );
	$r = ( new Sitemaps( new Options() ) )->respond( 'news', '', 0 );
	e2e_check( 'News sitemap answers 404 once unticked', 404 === ( $r['status'] ?? 0 ) && '' === ( $r['body'] ?? 'x' ), var_export( $r, true ) );
	$index = (string) ( ( new Sitemaps( new Options() ) )->build( 'index', '', 1 )['body'] ?? '' );
	e2e_check( 'and the index leaves it out', '' !== $index && ! str_contains( $index, 'news-sitemap' ) );

	echo ( $GLOBALS['e2e_fails'] ?? 0 ) ? "E2E FAILED\n" : "E2E ALL PASS\n";
}
e2e_run();
