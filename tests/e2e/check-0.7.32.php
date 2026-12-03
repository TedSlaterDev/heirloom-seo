<?php
// phpcs:ignoreFile -- dev-only E2E script, never shipped (build.php leaves tests/ out).
// Heirloom SEO 0.7.32 against real WordPress + MySQL 8.4, through WP-CLI only.
// ONLY against the throwaway site from tests/e2e/setup.sh: it ALTERs wp_postmeta,
// overwrites the heirloom_seo option and writes Yoast options.
//   wp --path=<scratch>/wp eval-file tests/e2e/check-0.7.32.php | grep -E '^(PASS|FAIL|E2E)'
// Ends with "E2E ALL PASS" or "E2E FAILED". wpdb caches each column's charset
// for the whole process (its __set ignores resets), so this script only checks
// utf8mb3; on utf8mb4, emoji staying as typed is checked in a fresh process:
//   wp eval '( new OrchardGrove\HeirloomSeo\Admin\Metabox( new OrchardGrove\HeirloomSeo\Settings\Options() ) )->registerMeta(); $id = wp_insert_post( [ "post_title" => "mb4", "post_status" => "publish" ] ); update_post_meta( $id, "_heirloom_seo_title", "Hi 🚀" ); echo get_post_meta( $id, "_heirloom_seo_title", true );'
use OrchardGrove\HeirloomSeo\Admin\Metabox;
use OrchardGrove\HeirloomSeo\Audit\Audit;
use OrchardGrove\HeirloomSeo\Context;
use OrchardGrove\HeirloomSeo\Migration\Importer;
use OrchardGrove\HeirloomSeo\Migration\Yoast;
use OrchardGrove\HeirloomSeo\Modules\Sitemaps\Sitemaps;
use OrchardGrove\HeirloomSeo\Settings\Options;
use OrchardGrove\HeirloomSeo\Settings\SettingsPage;
use OrchardGrove\HeirloomSeo\Support\PrimaryCategory;
use OrchardGrove\HeirloomSeo\Support\Url;

function e2e_check( string $name, bool $ok, string $detail = '' ): void {
	$GLOBALS['e2e_fails'] = ( $GLOBALS['e2e_fails'] ?? 0 ) + ( $ok ? 0 : 1 );
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( $ok || '' === $detail ? '' : "  -- {$detail}" ) . "\n";
}

function e2e_run(): void {
	global $wpdb, $wp_rewrite;
	wp_set_current_user( 1 );
	update_option( 'heirloom_seo', [] );
	delete_option( 'wpseo' );
	delete_option( 'wpseo_titles' );
	$run = substr( md5( uniqid( '', true ) ), 0, 6 );

	// --- #8 emoji on utf8mb3 ------------------------------------------------
	// The post box saves from post.php (admin), where Metabox registers its meta.
	( new Metabox( new Options() ) )->registerMeta();
	$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_value REGEXP '[\\x{10000}-\\x{10FFFF}]' OR meta_key IN ('_heirloom_seo_title','_heirloom_seo_desc','_e2e_raw')" );
	$ok = $wpdb->query( "ALTER TABLE {$wpdb->postmeta} MODIFY meta_value LONGTEXT CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci" );
	e2e_check( 'postmeta.meta_value is now utf8mb3', false !== $ok && in_array( $wpdb->get_col_charset( $wpdb->postmeta, 'meta_value' ), [ 'utf8', 'utf8mb3' ], true ), $wpdb->last_error . ' / ' . $wpdb->get_col_charset( $wpdb->postmeta, 'meta_value' ) );
	$p8 = wp_insert_post( [ 'post_title' => 'Emoji', 'post_status' => 'publish', 'post_content' => 'x' ] );
	update_post_meta( $p8, '_heirloom_seo_desc', 'Old text' );
	$raw = $wpdb->update( $wpdb->postmeta, [ 'meta_value' => 'New 😀' ], [ 'post_id' => $p8, 'meta_key' => '_heirloom_seo_desc' ] );
	e2e_check( 'utf8mb3 premise: wpdb refuses a 4-byte value, old text stays', false === $raw && 'Old text' === get_post_meta( $p8, '_heirloom_seo_desc', true ), var_export( $raw, true ) );
	update_post_meta( $p8, '_heirloom_seo_title', 'Launch 🚀 day %sep% %sitename%' );
	$stored = get_post_meta( $p8, '_heirloom_seo_title', true );
	e2e_check( 'utf8mb3: SEO title with an emoji saves as an entity', 'Launch &#x1f680; day %sep% %sitename%' === $stored, var_export( $stored, true ) );
	$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE post_id = {$p8}" );
	$wpdb->query( "ALTER TABLE {$wpdb->postmeta} MODIFY meta_value LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci" );

	// --- #10 primary category ------------------------------------------------
	update_option( 'permalink_structure', '/%category%/%postname%/' );
	$wp_rewrite->init();
	$alpha = wp_insert_term( 'Alpha', 'category', [ 'slug' => "alpha{$run}" ] )['term_id'];
	$zeta  = wp_insert_term( 'Zeta', 'category', [ 'slug' => "zeta{$run}" ] )['term_id'];
	$omega = wp_insert_term( 'Omega', 'category', [ 'slug' => "omega{$run}" ] )['term_id'];
	$p10   = wp_insert_post( [ 'post_title' => 'Two cats', 'post_name' => "two-cats{$run}", 'post_status' => 'publish', 'post_content' => 'x', 'post_category' => [ $zeta, $alpha ] ] );
	e2e_check( 'no pick: core URL uses the lowest term ID', str_contains( get_permalink( $p10 ), "/alpha{$run}/two-cats{$run}/" ), get_permalink( $p10 ) );
	update_post_meta( $p10, PrimaryCategory::META, $zeta );
	clean_post_cache( $p10 );
	e2e_check( 'pick Zeta: URL follows', str_contains( get_permalink( $p10 ), "/zeta{$run}/two-cats{$run}/" ), get_permalink( $p10 ) );
	e2e_check( 'pick Zeta: %category% / breadcrumb name', 'Zeta' === PrimaryCategory::name( get_post( $p10 ) ) );
	update_post_meta( $p10, PrimaryCategory::META, $omega );
	clean_post_cache( $p10 );
	e2e_check( 'pick a category the post left: core choice again', str_contains( get_permalink( $p10 ), "/alpha{$run}/two-cats{$run}/" ), get_permalink( $p10 ) );
	update_post_meta( $p10, PrimaryCategory::META, $zeta );

	ob_start();
	( new Metabox( new Options() ) )->render( get_post( $p10 ) );
	$box = (string) ob_get_clean();
	e2e_check( 'metabox shows the select with Zeta selected', 1 === preg_match( '/<option value="' . $zeta . '"\s+selected=.selected.>Zeta</', $box ) );
	e2e_check( 'metabox help mentions the URL under %category% permalinks', str_contains( $box, 'the post’s URL' ) );

	$p10b = wp_insert_post( [ 'post_title' => 'Yoast picked', 'post_status' => 'publish', 'post_content' => 'x', 'post_category' => [ $alpha, $zeta ] ] );
	add_post_meta( $p10b, '_yoast_wpseo_primary_category', (string) $zeta );
	$p10c = wp_insert_post( [ 'post_title' => 'Yoast stale', 'post_status' => 'publish', 'post_content' => 'x', 'post_category' => [ $alpha, $zeta ] ] );
	add_post_meta( $p10c, '_yoast_wpseo_primary_category', (string) $omega );
	$source = Importer::source( 'yoast' );
	( new Importer() )->importBatch( $source, 0, 100, false, false );
	e2e_check( 'Yoast import: primary category carried over', (string) $zeta === (string) get_post_meta( $p10b, PrimaryCategory::META, true ) );
	e2e_check( 'Yoast import: a stale pick is skipped', '' === get_post_meta( $p10c, PrimaryCategory::META, true ) );

	// --- #5 split posts ------------------------------------------------------
	update_option( 'permalink_structure', '/%postname%/' );
	$wp_rewrite->init();
	$p5 = wp_insert_post( [ 'post_title' => 'Split', 'post_name' => "split{$run}", 'post_status' => 'publish', 'post_content' => 'one<!--nextpage-->two<!--nextpage-->three' ] );
	foreach ( [ 1, 2, 3, 4 ] as $n ) {
		$GLOBALS['wp']->main( [ 'p' => $p5, 'page' => $n ] );
		if ( 4 === $n ) {
			e2e_check( 'split post page 4 of 3: WordPress answers 404', is_404() );
			continue;
		}
		$GLOBALS['wp_query']->the_post();
		Context::reset();
		$ours = Url::canonical( Context::instance() );
		$core = wp_get_canonical_url( $p5 );
		e2e_check( "split post page {$n}: canonical matches core's ({$core})", $ours === $core, $ours );
		wp_reset_postdata();
	}

	// --- #9 noindexed tag archives ------------------------------------------
	update_option( 'heirloom_seo', array_replace_recursive( (array) get_option( 'heirloom_seo', [] ), [ 'robots' => [ 'noindex_tag' => false ] ] ) );
	wp_set_post_tags( $p5, [ 'hello' ] );
	$sitemaps = new Sitemaps( new Options() );
	$index    = (string) ( $sitemaps->build( 'index', '', 1 )['body'] ?? '' );
	e2e_check( 'tags listed while indexable', str_contains( $index, 'sitemap-tax_post_tag-1.xml' ) );
	update_option( 'heirloom_seo', array_replace_recursive( (array) get_option( 'heirloom_seo', [] ), [ 'robots' => [ 'noindex_tag' => true ] ] ) );
	$index = (string) ( ( new Sitemaps( new Options() ) )->build( 'index', '', 1 )['body'] ?? '' );
	e2e_check( 'tags left out once noindexed', '' !== $index && ! str_contains( $index, 'tax_post_tag' ), substr( $index, 0, 300 ) );

	// --- #1 the Tools box ------------------------------------------------------
	update_option( 'wpseo', [ 'googleverify' => 'g-code_1', 'yandexverify' => 'abc123' ] );
	update_option( 'wpseo_titles', [ 'separator' => 'sc-pipe', 'rssbefore' => '', 'rssafter' => '', 'title-post' => '%%title%% %%sep%% %%sitename%%' ] );
	do_action( 'admin_init' ); // Registers the settings sanitizer, as admin-post does.

	$checks = ( new Audit( new Options() ) )->configChecks();
	$found  = array_values( array_filter( $checks, static fn( $c ) => 'Site verification' === $c['label'] ) );
	e2e_check( 'SEO Health warns about the Google code', 1 === count( $found ) && 'warn' === $found[0]['status'] && str_contains( $found[0]['detail'], 'Google' ) );

	ob_start();
	( new ReflectionMethod( SettingsPage::class, 'renderYoastSettings' ) )->invoke( new SettingsPage( new Options() ) );
	$html = (string) ob_get_clean();
	e2e_check( 'Tools box: three groups', 3 === substr_count( $html, 'name="hseo_groups[]"' ) );
	e2e_check( 'Tools box: only verification ticked', 1 === substr_count( $html, "checked='checked'" ) && 1 === preg_match( '/value="verification"\s+checked=/', $html ) );
	e2e_check( 'Tools box: separator preview', str_contains( $html, '<code>|</code>' ) );
	e2e_check( 'Tools box: Yandex warning', str_contains( $html, 'Yandex' ) );

	$_POST    = [ '_wpnonce' => wp_create_nonce( 'heirloom_seo_yoast_settings' ), 'hseo_groups' => [ 'feed', 'titles', 'evil' ] ];
	$_REQUEST = $_POST;
	$redirect = '';
	add_filter(
		'wp_redirect',
		static function ( $location ) use ( &$redirect ) {
			$redirect = $location;
			throw new RuntimeException( 'redirect' );
		}
	);
	try {
		( new SettingsPage( new Options() ) )->handleYoastSettings();
	} catch ( RuntimeException $e ) {
		// Stopped where it would exit.
	}
	$opt = get_option( 'heirloom_seo' );
	e2e_check( 'save: RSS line off', false === ( $opt['feed']['rss_attribution'] ?? null ), wp_json_encode( $opt['feed'] ?? null ) );
	e2e_check( 'save: separator |', '|' === ( $opt['general']['separator'] ?? null ) );
	e2e_check( 'save: post format carried', '%title% %sep% %sitename%' === ( $opt['titles']['post'] ?? null ), (string) ( $opt['titles']['post'] ?? '' ) );
	e2e_check( 'save: verification left alone (unticked)', '' === (string) ( $opt['verification']['google'] ?? '' ) );
	e2e_check( 'save: other settings kept', true === ( $opt['robots']['noindex_tag'] ?? null ) );
	e2e_check( 'save: redirect carries the count', str_contains( $redirect, 'hseo_notice=yoast' ) && 1 === preg_match( '/hseo_count=(\d+)/', $redirect, $m ) && (int) $m[1] >= 3, $redirect );
	e2e_check( 'pending: only verification left', [ 'verification' ] === array_keys( Yoast::pending() ) );

	echo ( $GLOBALS['e2e_fails'] ?? 0 ) ? "E2E FAILED\n" : "E2E ALL PASS\n";
}
e2e_run();
