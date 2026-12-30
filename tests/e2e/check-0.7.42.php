<?php
// phpcs:ignoreFile -- dev-only E2E script, never shipped (build.php leaves tests/ out).
// Heirloom SEO 0.7.42 (the physical-robots.txt warning on the AI tab) and what the
// virtual robots.txt can carry: crawl delays, extra sitemaps, folder rules, named
// bots. Real WordPress + MySQL 8.4, ONLY the throwaway site from tests/e2e/setup.sh:
// it saves settings and creates /robots.txt at the site root, then removes both.
//
//   (serve the site: php -S localhost:<port> -t <scratch>/wp tests/e2e/router.php)
//   wp --path=<scratch>/wp eval-file tests/e2e/check-0.7.42.php
// Ends with "E2E ALL PASS" or "E2E FAILED".
use OrchardGrove\HeirloomSeo\Settings\Options;
use OrchardGrove\HeirloomSeo\Settings\SettingsPage;

$fails = 0;
$check = static function ( string $name, bool $ok, string $detail = '' ) use ( &$fails ): void {
	$fails += $ok ? 0 : 1;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( $ok || '' === $detail ? '' : "  -- {$detail}" ) . "\n";
};
$get = static fn( string $url, string $cookie = '' ): string => (string) @file_get_contents( $url, false, stream_context_create( [ 'http' => [ 'timeout' => 30, 'ignore_errors' => true, 'header' => $cookie ? "Cookie: {$cookie}" : '' ] ] ) );

$file = ABSPATH . 'robots.txt';
if ( file_exists( $file ) ) {
	exit( "E2E FAILED: {$file} already exists\n" );
}

$rules = implode( "\n", [
	'Sitemap: ' . home_url( '/news-sitemap.xml' ),
	'# AI guide: ' . home_url( '/llms.txt' ),
	'',
	'User-agent: *',
	'Crawl-delay: 10',
	'Disallow: /wp-content/uploads/private/',
	'Disallow: /*?s=*',
	'Disallow: /*.pdf$',
	'',
	'User-agent: Googlebot-Image',
	'Disallow: /',
] );

// WordPress answers /robots.txt through a rewrite rule, so only with pretty permalinks.
global $wp_rewrite;
$wp_rewrite->set_permalink_structure( '/%postname%/' );
flush_rewrite_rules( false );

$before = get_option( Options::OPTION, [] );
$page   = new SettingsPage( new Options() );
$saved  = $page->sanitize( [ 'robots' => [ 'robots_txt' => str_replace( "\n", "\r\n", $rules ) ], 'ai' => [ 'blocked_bots' => [ 'gptbot', 'ccbot' ] ] ] );
update_option( Options::OPTION, $saved );

$body = $get( home_url( '/robots.txt' ) );
echo "----- /robots.txt as served\n" . substr( $body, 0, 1500 ) . "\n-----\n";
$lines = preg_split( '/\r\n|\r|\n/', $body );
foreach ( array_filter( explode( "\n", $rules ) ) as $line ) {
	$check( "served as typed: {$line}", in_array( $line, $lines, true ) );
}
$check( 'the main sitemap line is added by itself, once', 1 === count( array_keys( $lines, 'Sitemap: ' . home_url( '/sitemap.xml' ), true ) ) );
$check( 'the ticked AI crawlers follow', str_contains( $body, "User-agent: GPTBot\nDisallow: /" ) && str_contains( $body, "User-agent: CCBot\nDisallow: /" ) );

$cookies = json_decode( (string) file_get_contents( dirname( untrailingslashit( ABSPATH ) ) . '/cookies.json' ), true );
$cookie  = implode( '; ', array_map( static fn( array $c ): string => $c[0] . '=' . rawurlencode( $c[1] ), array_values( $cookies ) ) );
$tab     = static fn( string $t ): string => $get( admin_url( 'admin.php?page=heirloom-seo&tab=' . $t ), $cookie );

$ai = $tab( 'ai' );
$check( 'AI tab loads', str_contains( $ai, 'hseo_bot_gptbot' ), substr( wp_strip_all_tags( $ai ), 0, 200 ) );
$check( 'AI tab: no warning without a file', ! str_contains( $ai, 'hseo-inline-notice' ) );

file_put_contents( $file, "User-agent: *\nDisallow: /real-file/\n" );
$ai     = $tab( 'ai' );
$robots = $tab( 'robots' );
$check( 'the real file replaces everything', "User-agent: *\nDisallow: /real-file/\n" === $get( home_url( '/robots.txt' ) ) );
$check( 'AI tab: one warning', 1 === substr_count( $ai, 'hseo-inline-notice' ) );
$check( 'AI tab: between the heading and the boxes', strpos( $ai, 'AI crawler access (robots.txt)' ) < strpos( $ai, 'hseo-inline-notice' ) && strpos( $ai, 'hseo-inline-notice' ) < strpos( $ai, 'hseo_bot_gptbot' ) );
$check( 'Robots tab: one warning', 1 === substr_count( $robots, 'hseo-inline-notice' ) );

unlink( $file );
update_option( Options::OPTION, $before );
$check( 'cleaned up', ! file_exists( $file ) && ! str_contains( $get( home_url( '/robots.txt' ) ), 'Googlebot-Image' ) );
echo $fails ? "E2E FAILED ({$fails})\n" : "E2E ALL PASS\n";
