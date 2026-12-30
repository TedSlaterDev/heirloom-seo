<?php
// phpcs:ignoreFile -- dev-only E2E script, never shipped (build.php leaves tests/ out).
// Heirloom SEO 0.7.44 ("Keep bots away from images and other uploaded files"): the
// served robots.txt, the sitemap's image entries and the settings screen. Real
// WordPress + MySQL 8.4, ONLY the throwaway site from tests/e2e/setup.sh: it saves
// settings, adds a post with a picture, and puts the settings back.
//
//   (serve the site: php -S localhost:<port> -t <scratch>/wp tests/e2e/router.php)
//   wp --path=<scratch>/wp eval-file tests/e2e/check-0.7.44.php
// Ends with "E2E ALL PASS" or "E2E FAILED".
use OrchardGrove\HeirloomSeo\Settings\Options;
use OrchardGrove\HeirloomSeo\Settings\SettingsPage;

$fails = 0;
$check = static function ( string $name, bool $ok, string $detail = '' ) use ( &$fails ): void {
	$fails += $ok ? 0 : 1;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( $ok || '' === $detail ? '' : "  -- {$detail}" ) . "\n";
};
$get = static fn( string $url, string $cookie = '' ): string => (string) @file_get_contents( $url, false, stream_context_create( [ 'http' => [ 'timeout' => 30, 'ignore_errors' => true, 'header' => $cookie ? "Cookie: {$cookie}" : '' ] ] ) );

global $wp_rewrite;
$wp_rewrite->set_permalink_structure( '/%postname%/' );
flush_rewrite_rules( false );

require_once ABSPATH . 'wp-admin/includes/image.php';
$file = wp_upload_bits( 'uploads-check.png', null, base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==' ) );
$post = wp_insert_post( [ 'post_title' => 'Uploads check', 'post_content' => 'Text.', 'post_status' => 'publish' ] );
$pic  = wp_insert_attachment( [ 'post_mime_type' => 'image/png', 'post_title' => 'x', 'post_status' => 'inherit' ], $file['file'], $post );
set_post_thumbnail( $post, $pic );

$before = get_option( Options::OPTION, [] );
$save   = static function ( array $input ): void {
	update_option( Options::OPTION, ( new SettingsPage( new Options() ) )->sanitize( $input ) );
	update_option( 'heirloom_seo_needs_flush', '1' );
};
$rules  = "User-agent: *\r\nDisallow: /search/\r\n\r\nUser-agent: bingbot\r\nCrawl-delay: 30\r\nDisallow: /search/";
$block  = "Allow: /wp-content/uploads/*.css\nAllow: /wp-content/uploads/*.js\nDisallow: /wp-content/uploads/\n";
$images = static fn(): int => substr_count( $get( home_url( '/sitemap-pt_post-1.xml' ) ), '<image:loc>' );

$save( [ 'robots' => [ 'robots_txt' => $rules, 'block_uploads' => '0' ], 'ai' => [ 'blocked_bots' => [ 'gptbot' ] ] ] );
$off = $get( home_url( '/robots.txt' ) );
$check( 'unticked: robots.txt says nothing about uploads', '' !== $off && ! str_contains( $off, '/wp-content/uploads/' ) );
$get( home_url( '/' ) );
$check( 'unticked: the sitemap lists the picture', 1 <= $images() );

$save( [ 'robots' => [ 'block_uploads' => '1' ] ] );
$on = $get( home_url( '/robots.txt' ) );
echo "----- /robots.txt as served\n{$on}-----\n";
$check( 'both general groups have the rules', 2 === substr_count( $on, "User-agent: *\n{$block}" ) );
$check( 'the bot with its own group has them', str_contains( $on, "User-agent: bingbot\n{$block}Crawl-delay: 30\n" ) );
$check( "Google's image crawler is shut out", str_contains( $on, "User-agent: Googlebot-Image\nDisallow: /\n" ) );
$check( 'an AI crawler that was already shut out is unchanged', str_contains( $on, "User-agent: GPTBot\nDisallow: /\n" ) );
$check( 'link previews get in, with the general rules', (bool) preg_match( "~User-agent: Twitterbot\n(User-agent: \S+\n)+Allow: /wp-content/uploads/\nDisallow: /wp-admin/\nAllow: /wp-admin/admin-ajax.php\nDisallow: /search/\n~", $on ) );
$check( 'every line from before is still there', ! array_diff( explode( "\n", str_replace( "\r", '', $off ) ), explode( "\n", $on ) ) );
$xml = '';
for ( $i = 0; $i < 10 && ( '' === $xml || str_contains( $xml, '<image:loc>' ) ); $i++ ) { // The old copy may be served while the new one is built.
	$xml = $get( home_url( '/sitemap-pt_post-1.xml' ) );
	usleep( 300000 );
}
$check( 'the sitemap lists the post without its picture', str_contains( $xml, 'uploads-check' ) && ! str_contains( $xml, 'image' ) );
$check( 'the post keeps its share image', str_contains( $get( get_permalink( $post ) ), 'property="og:image" content="' . home_url( '/wp-content/uploads/' ) ) );

$cookies = json_decode( (string) file_get_contents( dirname( untrailingslashit( ABSPATH ) ) . '/cookies.json' ), true );
$cookie  = implode( '; ', array_map( static fn( array $c ): string => $c[0] . '=' . rawurlencode( $c[1] ), array_values( $cookies ) ) );
$tab     = $get( admin_url( 'admin.php?page=heirloom-seo&tab=robots' ), $cookie );
$check( 'the box is on the Robots tab, ticked', (bool) preg_match( '/id="[^"]*block_uploads"[^>]*checked/', $tab ) );
$check( 'the Sitemaps tab says its Images box has no effect now', str_contains( $get( admin_url( 'admin.php?page=heirloom-seo&tab=sitemaps' ), $cookie ), 'has no effect while the Robots tab' ) );

$save( [ 'robots' => [ 'block_uploads' => '0' ] ] );
$check( 'unticked again: the same robots.txt as before', $off === $get( home_url( '/robots.txt' ) ) );
for ( $i = 0; $i < 10 && 1 > $images(); $i++ ) {
	usleep( 300000 );
}
$check( 'unticked again: the picture is listed again', 1 <= $images() );

if ( '1' !== getenv( 'KEEP' ) ) {
	wp_delete_post( $post, true );
	wp_delete_attachment( $pic, true );
	update_option( Options::OPTION, $before );
}
echo $fails ? "E2E FAILED ({$fails})\n" : "E2E ALL PASS\n";
