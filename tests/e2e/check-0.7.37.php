<?php
// phpcs:ignoreFile -- dev-only E2E script, never shipped (build.php leaves tests/ out).
// Heirloom SEO 0.7.37 (sitemaps list viewable taxonomies only) against real
// WordPress + MySQL 8.4. ONLY against the throwaway site from tests/e2e/setup.sh:
// it writes a must-use plugin, creates terms and posts, and overwrites options.
//
// Three WP-CLI phases, with HTTP requests between them (a fresh process each,
// as an update is):
//   wp --path=<scratch>/wp eval-file tests/e2e/check-0.7.37.php seed
//     A taxonomy registered exactly as GenerateBlocks Pro 2.8 registers its
//     pattern collections, with a term in use.
//   wp … eval-file tests/e2e/check-0.7.37.php old
//     The index and that taxonomy's page cached the way 0.7.36 built them;
//     the stored version set back to 0.7.36. No WP-CLI call after this one
//     until the GETs below: any would run the version change first.
//   (logged out) GET /sitemap-tax_gblocks_pattern_collections-1.xml → 404 at once
//   (logged in) GET /wp-admin/ → the version change marks the index stale
//   (logged out) GET /sitemap.xml → rebuilt without it
//   wp … eval-file tests/e2e/check-0.7.37.php check
//   wp … eval-file tests/e2e/check-0.7.37.php cleanup
// Each phase ends with "E2E ALL PASS" or "E2E FAILED".
use OrchardGrove\HeirloomSeo\Modules\Sitemaps\Sitemaps;
use OrchardGrove\HeirloomSeo\Settings\Options;
use OrchardGrove\HeirloomSeo\Support\FileCache;

function e2e_check( string $name, bool $ok, string $detail = '' ): void {
	$GLOBALS['e2e_fails'] = ( $GLOBALS['e2e_fails'] ?? 0 ) + ( $ok ? 0 : 1 );
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( $ok || '' === $detail ? '' : "  -- {$detail}" ) . "\n";
}

const E2E_TAX = 'gblocks_pattern_collections';
const E2E_KEY = 'sub_tax_gblocks_pattern_collections_1';

function e2e_mu_file(): string {
	return WP_CONTENT_DIR . '/mu-plugins/e2e-gb-pattern-collections.php';
}

function e2e_seed(): void {
	// GenerateBlocks Pro 2.8's registration (includes/pattern-library/class-patterns-post-type.php).
	wp_mkdir_p( dirname( e2e_mu_file() ) );
	file_put_contents(
		e2e_mu_file(),
		"<?php\nadd_action( 'init', static function () {\n\tregister_taxonomy( 'gblocks_pattern_collections', [ 'wp_block' ], [ 'public' => true, 'publicly_queryable' => false, 'show_in_menu' => true, 'show_in_nav_menus' => false, 'show_in_rest' => true, 'show_admin_column' => true ] );\n} );\n"
	);
	register_taxonomy( E2E_TAX, [ 'wp_block' ], [ 'public' => true, 'publicly_queryable' => false, 'show_in_rest' => true ] );
	update_option( 'permalink_structure', '/%postname%/' );
	update_option( 'blog_public', '1' );
	flush_rewrite_rules( false );

	$term = wp_insert_term( 'Local Patterns', E2E_TAX, [ 'slug' => 'local-patterns' ] );
	$tid  = is_array( $term ) ? (int) $term['term_id'] : 0;
	$bid  = wp_insert_post( [ 'post_type' => 'wp_block', 'post_status' => 'publish', 'post_title' => 'Hero 737', 'post_content' => '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->' ] );
	wp_set_object_terms( $bid, [ $tid ], E2E_TAX );
	$cat = wp_insert_term( 'Places 737', 'category' );
	wp_insert_post( [ 'post_status' => 'publish', 'post_title' => 'Hello 737', 'post_category' => [ $cat['term_id'] ] ] );

	e2e_check( 'the taxonomy is public but not viewable', in_array( E2E_TAX, get_taxonomies( [ 'public' => true ] ), true ) && ! is_taxonomy_viewable( E2E_TAX ) );
	e2e_check( 'its term has a post (counted by the sitemap)', 1 === (int) get_term( $tid, E2E_TAX )->count );
}

/** In its own process: the writes above mark cached sitemaps stale at shutdown. */
function e2e_old(): void {
	// What 0.7.36 built: the same code, with the taxonomy counted as viewable
	// (core has no filter on is_taxonomy_viewable(), so its flag is flipped).
	FileCache::forget( 'index', E2E_KEY );
	get_taxonomy( E2E_TAX )->publicly_queryable = true;
	$old   = new Sitemaps( new Options() );
	$index = (string) ( $old->respond( 'index', '', 0 )['body'] ?? '' );
	$page  = $old->respond( 'sub', 'tax_' . E2E_TAX, 1 );
	get_taxonomy( E2E_TAX )->publicly_queryable = false;
	e2e_check( 'as 0.7.36: the index listed it', str_contains( $index, '/sitemap-tax_gblocks_pattern_collections-1.xml' ), $index );
	e2e_check( 'as 0.7.36: its page held the redirecting term URL', 200 === ( $page['status'] ?? 0 ) && str_contains( (string) $page['body'], '/gblocks_pattern_collections/local-patterns/' ), wp_json_encode( $page ) );
	[ $copy, $fresh ] = FileCache::lookup( E2E_KEY, DAY_IN_SECONDS );
	e2e_check( 'both cached, fresh', $fresh && Sitemaps::isCurrent( $copy ) && FileCache::lookup( 'index', DAY_IN_SECONDS )[1] );

	update_option( 'heirloom_seo_version', '0.7.36' ); // The update: the next back-end request sees a new version.
}

function e2e_after(): void {
	e2e_check( 'the back-end request recorded the new version', HEIRLOOM_SEO_VERSION === get_option( 'heirloom_seo_version' ) );
	[ $index ] = FileCache::lookup( 'index', DAY_IN_SECONDS );
	e2e_check( 'the cached index no longer lists it', is_string( $index ) && ! str_contains( $index, 'gblocks' ) && str_contains( $index, 'sitemap-tax_category-1.xml' ), (string) $index );
	e2e_check( 'its cached page is gone', [ null, false ] === FileCache::lookup( E2E_KEY, 0 ) );
	$sm = new Sitemaps( new Options() );
	e2e_check( "Yoast's sitemap URL for it goes to the index", home_url( '/sitemap.xml' ) === ( $sm->redirect( E2E_TAX, 1 )['location'] ?? '' ) );
	e2e_check( 'core sitemaps stay off', ! wp_sitemaps_get_server()->sitemaps_enabled() );
}

function e2e_cleanup(): void {
	@unlink( e2e_mu_file() );
	foreach ( get_posts( [ 'post_type' => [ 'post', 'wp_block' ], 'post_status' => 'any', 's' => '737', 'numberposts' => -1, 'fields' => 'ids' ] ) as $id ) {
		wp_delete_post( (int) $id, true );
	}
	foreach ( [ [ 'local-patterns', E2E_TAX ], [ 'places-737', 'category' ] ] as [ $slug, $tax ] ) {
		$t = get_term_by( 'slug', $slug, taxonomy_exists( $tax ) ? $tax : 'category' );
		if ( $t ) {
			wp_delete_term( $t->term_id, $t->taxonomy );
		}
	}
	FileCache::purge();
	e2e_check( 'cleaned up', ! file_exists( e2e_mu_file() ) );
}

$phase = $args[0] ?? '';
match ( $phase ) {
	'seed'    => e2e_seed(),
	'old'     => e2e_old(),
	'check'   => e2e_after(),
	'cleanup' => e2e_cleanup(),
	default   => e2e_check( 'phase given (seed, old, check or cleanup)', false, $phase ),
};
echo ( $GLOBALS['e2e_fails'] ?? 0 ) ? "E2E FAILED\n" : "E2E ALL PASS\n";
