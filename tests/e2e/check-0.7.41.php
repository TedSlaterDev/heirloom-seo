<?php
// phpcs:ignoreFile -- dev-only E2E script, never shipped (build.php leaves tests/ out).
// Heirloom SEO 0.7.41 (plain text in /llms.txt and the JSON-LD: no HTML entities)
// against real WordPress + MySQL 8.4. ONLY against the throwaway site from
// tests/e2e/setup.sh: it renames the site, edits the admin's display name, creates
// posts and a category, and writes /llms.txt at the site root.
//
//   wp --path=<scratch>/wp eval-file tests/e2e/check-0.7.41.php seed
//   (serve the site: php -S localhost:<port> -t <scratch>/wp tests/e2e/router.php)
//   wp … eval-file tests/e2e/check-0.7.41.php check      GETs the pages, logged out
//   wp … eval-file tests/e2e/check-0.7.41.php upgrade    a file an older build wrote is
//                                                       rewritten by the first back-end request
//   wp … eval-file tests/e2e/check-0.7.41.php cleanup
// Each phase ends with "E2E ALL PASS" or "E2E FAILED".
use OrchardGrove\HeirloomSeo\Modules\Ai\LlmsTxt;
use OrchardGrove\HeirloomSeo\Settings\Options;

function e2e_check( string $name, bool $ok, string $detail = '' ): void {
	$GLOBALS['e2e_fails'] = ( $GLOBALS['e2e_fails'] ?? 0 ) + ( $ok ? 0 : 1 );
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( $ok || '' === $detail ? '' : "  -- {$detail}" ) . "\n";
}

const E2E_OPTION = 'e2e_741_state';
const E2E_ENTITY = '/&(?:#\d+|#x[0-9a-f]+|[a-z][a-z0-9]*);/i';

const E2E_NAME     = "Smith & Co's Report";
const E2E_TAGLINE  = "Covering the news the media won't cover.";
const E2E_HEADLINE = 'JD Vance’s 2028 audition & more';
const E2E_TRICKY   = 'I <3 NY <!–<script> x'; // wptexturize makes the title's "--" an en dash
const E2E_ZONE     = '<!--<script> zone';      // a category name keeps it

function e2e_get( string $url ): string {
	return (string) @file_get_contents( $url, false, stream_context_create( [ 'http' => [ 'timeout' => 30, 'ignore_errors' => true ] ] ) );
}

function e2e_set_llms( bool $on ): void {
	$all                       = (array) get_option( Options::OPTION, [] );
	$all['ai']                 = (array) ( $all['ai'] ?? [] );
	$all['ai']['llms_enabled'] = $on;
	$all['ai']['llms_intro']   = '';
	update_option( Options::OPTION, $all );
	LlmsTxt::forgetCachedBody();
	LlmsTxt::sync( new Options() );
}

function e2e_seed(): void {
	update_option( E2E_OPTION, [ 'blogname' => get_option( 'blogname' ), 'blogdescription' => get_option( 'blogdescription' ), 'display_name' => get_userdata( 1 )->display_name, 'permalinks' => get_option( 'permalink_structure' ) ], false );
	update_option( 'permalink_structure', '/%postname%/' ); // so /llms.txt/ is the rewrite route, as on a real site
	flush_rewrite_rules( false );

	// WordPress stores all three HTML-escaped; that is the input this release handles.
	update_option( 'blogname', E2E_NAME );
	update_option( 'blogdescription', E2E_TAGLINE );
	wp_update_user( [ 'ID' => 1, 'display_name' => 'Pat & Sam' ] );
	clean_user_cache( 1 );
	e2e_check( 'the site name is stored escaped', 'Smith &amp; Co&#039;s Report' === get_option( 'blogname' ), (string) get_option( 'blogname' ) );
	e2e_check( 'the tagline is stored escaped', str_contains( (string) get_option( 'blogdescription' ), 'won&#039;t' ), (string) get_option( 'blogdescription' ) );
	e2e_check( 'the display name is stored escaped', 'Pat &amp; Sam' === get_userdata( 1 )->display_name, get_userdata( 1 )->display_name );

	$term = wp_insert_term( 'News & Views', 'category', [ 'slug' => 'e2e-741-news-views' ] );
	$cat  = is_wp_error( $term ) ? 0 : (int) $term['term_id'];
	e2e_check( 'the category name is stored escaped', 'News &amp; Views' === get_term( $cat )->name, (string) get_term( $cat )->name );

	$a = (int) wp_insert_post(
		wp_slash(
			[
				'post_status'   => 'publish',
				'post_author'   => 1,
				'post_title'    => "JD Vance's 2028 audition & more",
				'post_name'     => 'e2e-741-a',
				'post_excerpt'  => 'It\'s "fine" & dandy.',
				'post_content'  => '<p>Body.</p>',
				'post_category' => [ $cat ],
			]
		)
	);
	update_post_meta( $a, '_heirloom_seo_jsonld', wp_slash( '{"@type":"Thing","name":"AT&amp;T"}' ) );
	// A title typed as entities by someone without unfiltered_html: decoded, it holds
	// "<!--<script>", which must not reach the page as raw markup inside the JSON-LD.
	$zone = wp_insert_term( '&lt;!--&lt;script&gt; zone', 'category', [ 'slug' => 'e2e-741-zone' ] );
	$zone = is_wp_error( $zone ) ? 0 : (int) $zone['term_id'];
	e2e_check( 'the tricky category name is stored as entities', '&lt;!--&lt;script&gt; zone' === get_term( $zone )->name, (string) get_term( $zone )->name );
	$b = (int) wp_insert_post( wp_slash( [ 'post_status' => 'publish', 'post_author' => 1, 'post_title' => 'I &lt;3 NY &lt;!--&lt;script&gt; x', 'post_name' => 'e2e-741-b', 'post_content' => '<p>Body B.</p>', 'post_category' => [ $zone ] ] ) );
	e2e_check( 'the tricky title is stored as entities', str_contains( get_post( $b )->post_title, '&lt;script&gt;' ), get_post( $b )->post_title );

	e2e_set_llms( true );
	e2e_check( 'a static /llms.txt was written', is_file( ABSPATH . 'llms.txt' ) );

	$state          = get_option( E2E_OPTION );
	$state['posts'] = [ 'a' => $a, 'b' => $b ];
	$state['cats']  = [ $cat, $zone ];
	update_option( E2E_OPTION, $state, false );
}

function e2e_llms_checks( string $label, string $body ): void {
	$body = preg_replace( '/^\xEF\xBB\xBF/', '', $body );
	e2e_check( "{$label}: site name line", str_starts_with( $body, '# ' . E2E_NAME . "\n" ), strtok( $body, "\n" ) );
	e2e_check( "{$label}: tagline line", str_contains( $body, "\n> " . E2E_TAGLINE . "\n" ), (string) ( preg_match( '/^> .*$/m', $body, $m ) ? $m[0] : 'no > line' ) );
	e2e_check( "{$label}: post line", str_contains( $body, '- [' . E2E_HEADLINE . '](' ), (string) ( preg_match( '/^- \[JD.*$/m', $body, $m ) ? $m[0] : 'no post line' ) );
	e2e_check( "{$label}: no HTML entities anywhere", ! preg_match( E2E_ENTITY, $body, $m ), $m[0] ?? '' );
}

/** @return array{raw:string,nodes:array<int,array<string,mixed>>,html:string} */
function e2e_jsonld( string $url ): array {
	$html = e2e_get( $url );
	$raw  = preg_match( '#<script type="application/ld\+json"[^>]*>(.*?)</script>#s', $html, $m ) ? $m[1] : '';
	return [ 'raw' => $raw, 'nodes' => (array) ( json_decode( $raw, true )['@graph'] ?? [] ), 'html' => $html ];
}

/** @return array<string,mixed> the first node whose @type includes $type */
function e2e_node( array $nodes, string $type ): array {
	foreach ( $nodes as $node ) {
		if ( in_array( $type, (array) ( $node['@type'] ?? [] ), true ) ) {
			return $node;
		}
	}
	return [];
}

/** Every string in the nodes Heirloom generates (the custom Thing node left out). */
function e2e_strings( array $nodes ): array {
	$out = [];
	array_walk_recursive(
		$nodes,
		static function ( $value ) use ( &$out ): void {
			if ( is_string( $value ) ) {
				$out[] = $value;
			}
		}
	);
	return $out;
}

function e2e_after(): void {
	$state = get_option( E2E_OPTION );

	e2e_llms_checks( 'static /llms.txt on disk', (string) file_get_contents( ABSPATH . 'llms.txt' ) );
	e2e_llms_checks( 'virtual /llms.txt/', e2e_get( home_url( '/llms.txt/' ) ) );

	$home = e2e_jsonld( home_url( '/' ) );
	e2e_check( 'home: WebSite name', E2E_NAME === ( e2e_node( $home['nodes'], 'WebSite' )['name'] ?? null ), (string) ( e2e_node( $home['nodes'], 'WebSite' )['name'] ?? '' ) );
	e2e_check( 'home: WebSite description', E2E_TAGLINE === ( e2e_node( $home['nodes'], 'WebSite' )['description'] ?? null ), (string) ( e2e_node( $home['nodes'], 'WebSite' )['description'] ?? '' ) );
	e2e_check( 'home: Organization name', E2E_NAME === ( e2e_node( $home['nodes'], 'Organization' )['name'] ?? null ), (string) ( e2e_node( $home['nodes'], 'Organization' )['name'] ?? '' ) );
	e2e_check( 'home: og:site_name is HTML-escaped once, not twice', str_contains( $home['html'], '<meta property="og:site_name" content="Smith &amp; Co&#039;s Report"' ) && ! str_contains( $home['html'], '&amp;amp;' ) );

	$a       = e2e_jsonld( (string) get_permalink( (int) $state['posts']['a'] ) );
	$article = e2e_node( $a['nodes'], 'Article' ) ?: e2e_node( $a['nodes'], 'NewsArticle' ) ?: e2e_node( $a['nodes'], 'BlogPosting' );
	e2e_check( 'post: Article headline', E2E_HEADLINE === ( $article['headline'] ?? null ), (string) ( $article['headline'] ?? 'no article node' ) );
	e2e_check( 'post: articleSection', 'News & Views' === ( $article['articleSection'] ?? null ), wp_json_encode( $article['articleSection'] ?? null ) );
	e2e_check( 'post: description', 'It\'s "fine" & dandy.' === ( $article['description'] ?? e2e_node( $a['nodes'], 'WebPage' )['description'] ?? null ), wp_json_encode( $article['description'] ?? e2e_node( $a['nodes'], 'WebPage' )['description'] ?? null ) );
	e2e_check( 'post: WebPage name', E2E_HEADLINE === ( e2e_node( $a['nodes'], 'WebPage' )['name'] ?? null ), (string) ( e2e_node( $a['nodes'], 'WebPage' )['name'] ?? '' ) );
	e2e_check( 'post: author Person name', 'Pat & Sam' === ( e2e_node( $a['nodes'], 'Person' )['name'] ?? null ), (string) ( e2e_node( $a['nodes'], 'Person' )['name'] ?? '' ) );
	$crumbs = array_column( (array) ( e2e_node( $a['nodes'], 'BreadcrumbList' )['itemListElement'] ?? [] ), 'name' );
	e2e_check( 'post: breadcrumb names', in_array( 'News & Views', $crumbs, true ) && in_array( E2E_HEADLINE, $crumbs, true ), wp_json_encode( $crumbs ) );
	$custom = e2e_node( $a['nodes'], 'Thing' );
	e2e_check( 'post: the custom JSON-LD node is left as written', 'AT&amp;T' === ( $custom['name'] ?? null ), wp_json_encode( $custom ) );
	$generated = array_values( array_filter( $a['nodes'], static fn( $n ) => ! in_array( 'Thing', (array) ( $n['@type'] ?? [] ), true ) ) );
	$entities  = array_values( array_filter( e2e_strings( $generated ), static fn( $s ) => (bool) preg_match( E2E_ENTITY, $s ) ) );
	e2e_check( 'post: no entities in any generated JSON-LD string', ! $entities, wp_json_encode( $entities ) );
	e2e_check( 'post: the HTML title is escaped once, not twice', ! str_contains( $a['html'], '&amp;amp;' ) && ! str_contains( $a['html'], '&amp;#' ) );

	$b = e2e_jsonld( (string) get_permalink( (int) $state['posts']['b'] ) );
	e2e_check( 'tricky post: JSON-LD parses', (bool) $b['nodes'], substr( $b['raw'], 0, 200 ) );
	e2e_check( 'tricky post: headline decoded', E2E_TRICKY === ( e2e_node( $b['nodes'], 'WebPage' )['name'] ?? null ), (string) ( e2e_node( $b['nodes'], 'WebPage' )['name'] ?? '' ) );
	$b_article = e2e_node( $b['nodes'], 'Article' ) ?: e2e_node( $b['nodes'], 'NewsArticle' ) ?: e2e_node( $b['nodes'], 'BlogPosting' );
	e2e_check( 'tricky post: category name decoded', E2E_ZONE === ( $b_article['articleSection'] ?? null ), wp_json_encode( $b_article['articleSection'] ?? null ) );
	e2e_check( 'tricky post: no raw "<" inside the JSON-LD script', '' !== $b['raw'] && ! str_contains( $b['raw'], '<' ), (string) strstr( $b['raw'], '<' ) );
	e2e_check( 'tricky post: the page after the JSON-LD still renders', 1 === substr_count( $b['html'], '</html>' ) && str_contains( (string) strstr( $b['html'], '</head>' ), '<body' ) );
}

/** A file an older build wrote, with entities in it, is rewritten by the first back-end request. */
function e2e_upgrade(): void {
	global $wpdb;
	$path  = ABSPATH . 'llms.txt';
	$stale = (string) file_get_contents( $path );
	e2e_check( 'before: the file on disk still has entities (an older build wrote it)', (bool) preg_match( E2E_ENTITY, $stale ) );

	$option = static fn( string $name ): string => (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
	update_option( 'heirloom_seo_version', '0.7.40' );
	delete_option( 'heirloom_seo_llms_dirty' );

	// A back-end request that stops before admin_init (admin-ajax.php with no
	// action dies first) still catches the version up and queues the rebuild.
	e2e_check( 'a bare admin-ajax.php request was answered', '' !== e2e_get( home_url( '/wp-admin/admin-ajax.php' ) ) );
	e2e_check( 'the stored version caught up', HEIRLOOM_SEO_VERSION === $option( 'heirloom_seo_version' ), $option( 'heirloom_seo_version' ) );
	e2e_check( 'the rebuild is queued, not lost', '1' === $option( 'heirloom_seo_llms_dirty' ) );
	clearstatcache();
	e2e_check( 'the file is untouched until then', $stale === (string) file_get_contents( $path ) );

	// The next request that reaches admin_init (any wp-admin page; here a
	// logged-out admin-ajax.php call with an action) writes the new file.
	e2e_get( home_url( '/wp-admin/admin-ajax.php?action=heirloom_e2e_probe' ) );
	e2e_check( 'the queued rebuild ran', '' === $option( 'heirloom_seo_llms_dirty' ) );
	clearstatcache();
	e2e_llms_checks( 'rewritten static /llms.txt', (string) file_get_contents( $path ) );
}

function e2e_cleanup(): void {
	$state = get_option( E2E_OPTION );
	foreach ( (array) ( $state['posts'] ?? [] ) as $id ) {
		wp_delete_post( (int) $id, true );
	}
	foreach ( (array) ( $state['cats'] ?? [] ) as $cat ) {
		wp_delete_term( (int) $cat, 'category' );
	}
	update_option( 'blogname', html_entity_decode( (string) ( $state['blogname'] ?? 'Heirloom E2E' ), ENT_QUOTES ) );
	update_option( 'blogdescription', html_entity_decode( (string) ( $state['blogdescription'] ?? '' ), ENT_QUOTES ) );
	wp_update_user( [ 'ID' => 1, 'display_name' => html_entity_decode( (string) ( $state['display_name'] ?? 'admin' ), ENT_QUOTES ) ] );
	e2e_set_llms( false );
	update_option( 'permalink_structure', (string) ( $state['permalinks'] ?? '' ) );
	flush_rewrite_rules( false );
	delete_option( E2E_OPTION );
	e2e_check( 'the static /llms.txt is gone', ! is_file( ABSPATH . 'llms.txt' ) );
	e2e_check( 'cleaned up', false === get_option( E2E_OPTION ) );
}

$phase = $args[0] ?? '';
match ( $phase ) {
	'seed'    => e2e_seed(),
	'check'   => e2e_after(),
	'upgrade' => e2e_upgrade(),
	'cleanup' => e2e_cleanup(),
	default   => e2e_check( 'phase given (seed, check, upgrade or cleanup)', false, $phase ),
};
echo ( $GLOBALS['e2e_fails'] ?? 0 ) ? "E2E FAILED\n" : "E2E ALL PASS\n";
